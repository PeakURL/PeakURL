import { expect, test } from "@playwright/test";

import { mockDashboardSession } from "../fixtures/dashboard.fixture";

test("administrators can activate and deactivate a license", async ({
	page,
}) => {
	await mockDashboardSession(page);
	const key = "PeakURL-01234-56789-ABCDE-FGHJK-MNPQR-STVWZ";
	let registered = false;
	let maskedKey = "PeakURL-*****-12345";
	await page.route("**/api/v1/system/license**", async (route) => {
		const path = new URL(route.request().url()).pathname;
		if (path.endsWith("/activate")) {
			expect(route.request().method()).toBe("POST");
			expect(route.request().postDataJSON()).toEqual({
				licenseKey: key,
			});
			registered = true;
		}
		if (path.endsWith("/deactivate")) registered = false;
		await route.fulfill({
			json: {
				data: {
					registered,
					maskedKey: registered ? maskedKey : null,
					hostname: "links.example.test",
					validatedAt: "2026-01-02T12:00:00Z",
				},
			},
		});
	});
	await page.goto("/dashboard/settings/license");
	await expect(
		page.getByText("Not registered", { exact: true })
	).toBeVisible();
	await expect(
		page.getByRole("link", { name: "Get a free license key" })
	).toHaveAttribute("href", "https://peakurl.org/license");
	const input = page.getByLabel("License key");
	await expect(input).toHaveAttribute("placeholder", key);
	await input.fill(key);
	await page
		.getByRole("button", { name: "Activate license", exact: true })
		.click();
	await expect(page.getByText("PeakURL-*****-12345")).toBeVisible();
	maskedKey = "PeakURL-*****-ABCDE";
	await page.reload();
	await expect(page.getByText(maskedKey)).toBeVisible();
	await expect(page.getByText("No expiration")).toBeVisible();
	await page
		.locator(".settings-section")
		.getByRole("button", { name: "Deactivate", exact: true })
		.click();
	await expect(page.getByRole("dialog")).toContainText(
		"Deactivation pauses registered features and integrations."
	);
	await page
		.getByRole("dialog")
		.getByRole("button", { name: "Cancel" })
		.click();
	await expect(page.getByRole("dialog")).toBeHidden();
	expect(registered).toBe(true);
	await page
		.locator(".settings-section")
		.getByRole("button", { name: "Deactivate", exact: true })
		.click();
	await page
		.getByRole("dialog")
		.getByRole("button", { name: "Deactivate" })
		.click();
	await expect(
		page.getByText("Not registered", { exact: true })
	).toBeVisible();
});

test("editors cannot open license settings", async ({ page }) => {
	await mockDashboardSession(page, { role: "editor" });
	await page.goto("/dashboard/settings/license");
	await expect(page).toHaveURL(/\/dashboard\/settings\/general$/);
	await expect(
		page.getByRole("link", { name: "License", exact: true })
	).toHaveCount(0);
});

test("an unregistered administrator disables a webhook from a stale drawer", async ({
	page,
}) => {
	await mockDashboardSession(page, {
		capabilities: { manage_integrations: true },
	});
	await page.route("**/api/v1/system/license", (route) =>
		route.fulfill({ json: { data: { registered: false } } })
	);
	let webhook = {
		id: "existing-webhook",
		label: "Existing webhook",
		url: "https://links.example.test/original",
		events: ["link.created"],
		verifySsl: true,
		isActive: true,
		deliveryRetentionDays: 30,
	};
	await page.route("**/api/v1/webhooks", (route) =>
		route.fulfill({ json: { data: [webhook] } })
	);
	await page.route("**/api/v1/webhooks/events", (route) =>
		route.fulfill({ json: { data: [] } })
	);
	await page.route("**/api/v1/webhooks/existing-webhook", async (route) => {
		expect(route.request().method()).toBe("PUT");
		expect(route.request().postDataJSON()).toEqual({ isActive: false });
		webhook = { ...webhook, ...route.request().postDataJSON() };
		await route.fulfill({ json: { data: webhook } });
	});

	await page.goto("/dashboard/settings/integrations");
	await page.getByRole("button", { name: "Edit", exact: true }).click();
	const drawer = page.getByRole("dialog");
	await expect(drawer.getByLabel("Active Webhook Delivery")).toBeChecked();
	const concurrent = {
		url: "https://links.example.test/new",
		events: ["link.clicked"],
		verifySsl: false,
		deliveryRetentionDays: 7,
	};
	webhook = { ...webhook, ...concurrent };
	await drawer.getByLabel("Active Webhook Delivery").uncheck();
	const response = page.waitForResponse(
		(reply) =>
			reply.request().method() === "PUT" &&
			reply.url().endsWith("/webhooks/existing-webhook")
	);
	await drawer.getByRole("button", { name: "Save Changes" }).click();
	expect((await response).ok()).toBe(true);
	await expect(drawer).toBeHidden();
	expect(webhook).toMatchObject({ ...concurrent, isActive: false });
});

test("failed role lookup keeps reductions available and hides elevated roles without registration", async ({
	page,
}) => {
	await mockDashboardSession(page, { capabilities: { manage_users: true } });
	await page.route("**/api/v1/system/license", (route) =>
		route.fulfill({ json: { data: { registered: false } } })
	);
	await page.route("**/api/v1/roles", (route) =>
		route.fulfill({ status: 503, json: {} })
	);
	const editor = {
		id: "editor-user",
		role: "editor",
		username: "editor_user",
		displayName: "Existing Editor",
		email: "editor@example.test",
	};
	const admin = {
		id: "admin-user",
		role: "admin",
		username: "admin_user",
		displayName: "Another Admin",
		email: "admin@example.test",
	};
	await page.route("**/api/v1/users", (route) =>
		route.fulfill({ json: { data: [editor, admin] } })
	);
	await page.route("**/api/v1/users/admin_user", async (route) => {
		expect(route.request().method()).toBe("PUT");
		expect(route.request().postDataJSON()).toEqual({ role: "editor" });
		await route.fulfill({ json: { data: { ...admin, role: "editor" } } });
	});
	await page.goto("/dashboard/users");
	const dialog = page.getByRole("dialog", { name: "Edit User" });
	const picker = dialog.getByRole("button", { name: "User role" });
	await page.getByRole("button", { name: "Edit Existing Editor" }).click();
	await picker.click();
	await expect(page.getByRole("option", { name: "Editor" })).toBeVisible();
	await expect(
		page.getByRole("option", { name: "Admin", exact: true })
	).toHaveCount(0);
	await page.keyboard.press("Escape");
	await dialog.getByRole("button", { name: "Cancel" }).click();

	await page.getByRole("button", { name: "Edit Another Admin" }).click();
	await picker.click();
	await page.getByRole("option", { name: "Editor" }).click();
	const response = page.waitForResponse(
		(reply) =>
			reply.request().method() === "PUT" &&
			reply.url().endsWith("/users/admin_user")
	);
	await dialog.getByRole("button", { name: /save changes/i }).click();
	expect((await response).ok()).toBe(true);
	await expect(dialog).toBeHidden();
});

test("an administrator can dismiss the Overview invitation and register later", async ({
	page,
}) => {
	await mockDashboardSession(page);
	await page.route("**/api/v1/system/notices", (route) =>
		route.fulfill({
			json: {
				data: {
					items: [
						{
							id: "license_registration",
							title: "Unlock more features for free",
							type: "info",
							dismissible: true,
							action: {
								label: "Get a free license key",
								url: "/dashboard/settings/license",
							},
						},
					],
				},
			},
		})
	);
	await page.goto("/dashboard?welcome=license");
	const dialog = page.getByRole("dialog", {
		name: "Unlock more features for free",
	});
	await expect(dialog.getByRole("heading")).toBeVisible();
	await expect(
		dialog.getByRole("link", { name: "Get a free license key" })
	).toHaveAttribute("href", "https://peakurl.org/license");
	await expect(
		dialog.getByRole("link", {
			name: "Already have a key? Activate license",
		})
	).toHaveAttribute("href", "/dashboard/settings/license");
	await expect(page).toHaveURL(/\/dashboard$/);
	await page.reload();
	await expect(dialog).toHaveCount(0);

	const invitation = page
		.locator(".dashboard-notice")
		.filter({ hasText: "Unlock more features for free" });
	await expect(invitation.getByRole("link")).toHaveAttribute(
		"href",
		"/dashboard/settings/license"
	);
	await invitation.getByRole("button", { name: "Dismiss notice" }).click();
	await page.reload();
	await expect(page.locator(".dashboard-page-content")).toBeVisible();
	await expect(invitation).toHaveCount(0);
});
