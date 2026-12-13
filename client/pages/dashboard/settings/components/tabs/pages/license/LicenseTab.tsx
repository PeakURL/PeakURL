import { useState, type FormEvent } from "react";
import { useDispatch } from "react-redux";

import { API_ROUTES, getApiRequestUrl } from "@/api";
import { Button, ConfirmDialog, Input, useNotification } from "@/components";
import { licenseRegistrationUrl } from "@/components/license";
import { __ } from "@/i18n";
import { getErrorMessage } from "@/shared/errors";
import { formatRelativeTime } from "@/shared/dates";
import { formatDateTimeValue } from "@/shared/formatting";
import {
	systemApi,
	useDeactivateLicenseMutation,
	useGetLicenseQuery,
} from "@/state/slices/api";

const managementUrl = "https://peakurl.org/account/licenses";

export default function LicenseTab() {
	const { data, error, isLoading } = useGetLicenseQuery();
	const dispatch = useDispatch();
	const [deactivate, deactivation] = useDeactivateLicenseMutation();
	const [activating, setActivating] = useState(false);
	const [confirming, setConfirming] = useState(false);
	const notification = useNotification();
	const license = data?.data;

	if (!license) {
		return (
			<p role="status">
				{isLoading
					? __("Loading...")
					: getErrorMessage(
							error,
							__("Could not load license details.")
						)}
			</p>
		);
	}

	async function submit(event: FormEvent<HTMLFormElement>) {
		event.preventDefault();
		const form = event.currentTarget;
		const licenseKey = String(
			new FormData(form).get("licenseKey") ?? ""
		).trim();
		if (!licenseKey || activating) return;
		setActivating(true);
		form.reset();
		try {
			// Keep the key out of Redux actions and developer tools.
			const response = await fetch(
				getApiRequestUrl(API_ROUTES.system.activateLicense),
				{
					method: "POST",
					credentials: "include",
					cache: "no-store",
					headers: { "Content-Type": "application/json" },
					body: JSON.stringify({ licenseKey }),
				}
			);
			const result = await response.json();
			if (!response.ok || result?.data?.registered !== true) {
				const message = getErrorMessage(
					{ status: response.status, data: result },
					__("Activation failed.")
				);
				notification.error(__("License"), message);
				return;
			}
			dispatch(
				systemApi.util.invalidateTags(["License", "AdminNotices"])
			);
			notification.success(__("License"), __("Registered"));
		} catch {
			notification.error(__("License"), __("Activation failed."));
		} finally {
			setActivating(false);
		}
	}

	async function releaseAssignment() {
		try {
			await deactivate().unwrap();
			setConfirming(false);
			notification.success(__("License"), __("License deactivated."));
		} catch (failure) {
			notification.error(
				__("License"),
				getErrorMessage(failure, __("Deactivation failed."))
			);
		}
	}

	return (
		<section className="settings-section">
			<p className="settings-group-description">
				{__("Community Edition")}
			</p>
			<header className="settings-section-header">
				<h2 className="settings-section-title">
					{license.registered
						? __("License")
						: __("Unlock more features for free")}
				</h2>
				<strong>
					{license.registered
						? __("Registered")
						: __("Not registered")}
				</strong>
			</header>
			{license.registered ? (
				<>
					<dl className="settings-grid">
						{[
							[__("License key"), license.maskedKey],
							[__("Expiration"), __("No expiration")],
							[__("Hostname"), license.hostname || __("Unknown")],
							[
								__("Activated"),
								formatRelativeTime(license.activatedAt) ||
									__("Unknown"),
								formatDateTimeValue(license.activatedAt),
							],
							[
								__("Last verified"),
								formatRelativeTime(license.validatedAt) ||
									__("Unknown"),
								formatDateTimeValue(license.validatedAt),
							],
						].map(([label, value, title]) => (
							<div key={label} className="settings-statistic">
								<dt className="settings-stat-label">{label}</dt>
								<dd>
									<bdi title={title || undefined}>
										{value}
									</bdi>
								</dd>
							</div>
						))}
					</dl>
					<div className="settings-section-tools">
						<a
							className="settings-documentation-link"
							href={managementUrl}
							target="_blank"
							rel="noopener noreferrer"
						>
							{__("Manage licenses")}
						</a>
						<Button
							variant="outline"
							onClick={() => setConfirming(true)}
						>
							{__("Deactivate")}
						</Button>
					</div>
					<ConfirmDialog
						open={confirming}
						onClose={() => setConfirming(false)}
						onConfirm={releaseAssignment}
						loading={deactivation.isLoading}
						title={__("Deactivate license?")}
						description={__(
							"Deactivation pauses registered features and integrations. Your links, updates, and installed plugins remain available."
						)}
						confirmText={__("Deactivate")}
					/>
				</>
			) : (
				<>
					<div className="settings-section-copy">
						<p className="settings-group-description">
							{__(
								"Register for free to use advanced link management, user management, automation, and integrations. Your license never expires."
							)}
						</p>
					</div>
					<div className="settings-section-tools">
						<a
							className="button button-primary button-md"
							href={licenseRegistrationUrl}
							target="_blank"
							rel="noopener noreferrer"
						>
							{__("Get a free license key")}
						</a>
					</div>
					<form onSubmit={submit} className="settings-form">
						<Input
							label={__("License key")}
							placeholder="PeakURL-01234-56789-ABCDE-FGHJK-MNPQR-STVWZ"
							type="password"
							valueDirection="ltr"
							autoComplete="off"
							spellCheck={false}
							maxLength={128}
							required
							name="licenseKey"
						/>
						<div className="settings-section-tools">
							<Button
								type="submit"
								variant="secondary"
								loading={activating}
							>
								{__("Activate license")}
							</Button>
						</div>
					</form>
					<a
						className="settings-documentation-link"
						href={managementUrl}
						target="_blank"
						rel="noopener noreferrer"
					>
						{__("Manage licenses")}
					</a>
				</>
			)}
		</section>
	);
}
