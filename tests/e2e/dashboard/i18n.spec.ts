import { expect, test } from "@playwright/test";

import {
	mockDashboardBootstrap,
	mockDashboardSession,
} from "../fixtures/dashboard.fixture";

test("renders a localized dashboard with Arabic document language and direction", async ({
	page,
}) => {
	await mockDashboardSession(page, { direction: "rtl" });
	await mockDashboardBootstrap(page, {
		locale: "ar",
		htmlLang: "ar",
		i18n: {
			locale_data: {
				messages: { Links: ["الروابط"] },
			},
		},
	});

	await page.goto("/dashboard/links");
	await expect(page.locator("html")).toHaveAttribute("lang", "ar");
	await expect(page.locator("html")).toHaveAttribute("dir", "rtl");
	await expect(page.locator("body")).toHaveAttribute("dir", "rtl");
	await expect(
		page.getByRole("navigation", { name: "Dashboard" }).getByRole("link", {
			name: "الروابط",
			exact: true,
		})
	).toBeVisible();
});

test("renders English and LTR if the dashboard translation endpoint fails", async ({
	page,
}) => {
	await mockDashboardSession(page);
	await mockDashboardBootstrap(page, { i18n: undefined });
	await page.route("**/api/v1/system/i18n", (route) =>
		route.fulfill({ status: 503 })
	);

	const translationResponse = page.waitForResponse("**/api/v1/system/i18n");
	await page.goto("/dashboard/links");
	expect((await translationResponse).status()).toBe(503);
	await expect(page.locator("html")).toHaveAttribute("lang", "en-us");
	await expect(page.locator("html")).toHaveAttribute("dir", "ltr");
	await expect(
		page.getByRole("heading", { name: "All Links", exact: true })
	).toBeVisible();
});
