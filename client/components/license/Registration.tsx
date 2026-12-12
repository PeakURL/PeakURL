import type { ReactNode } from "react";
import { Link } from "react-router";

import { Modal } from "@/components/ui";
import { __ } from "@/i18n";
import { useAdminAccess } from "@/hooks";

import { getLicenseFeatureCopy, type LicenseFeature } from "./features";

export const licenseRegistrationUrl = "https://peakurl.org/license";
export const licenseSettingsPath = "/dashboard/settings/license";

function RegistrationLinks({
	firstRun = false,
	onClose,
}: {
	firstRun?: boolean;
	onClose?: () => void;
}) {
	const { isAdmin } = useAdminAccess();
	if (!isAdmin) {
		return (
			<p className="text-sm text-text-muted">
				{__(
					"Contact your installation administrator to register PeakURL."
				)}
			</p>
		);
	}

	return (
		<div className="flex flex-wrap items-center gap-3">
			<a
				className="button button-primary button-sm"
				href={licenseRegistrationUrl}
				target="_blank"
				rel="noopener noreferrer"
			>
				{__("Get a free license key")}
			</a>
			<Link
				to={licenseSettingsPath}
				className="text-sm font-medium text-accent hover:underline"
				onClick={onClose}
			>
				{firstRun
					? __("Already have a key? Activate license")
					: __("Already have a key?")}
			</Link>
		</div>
	);
}

export function LicenseRegistrationPrompt({
	feature,
}: {
	feature: LicenseFeature;
}) {
	const [title, description] = getLicenseFeatureCopy(feature);
	return (
		<div className="space-y-3">
			<h3 className="font-semibold">{title}</h3>
			<p className="text-sm text-text-muted">{description}</p>
			<RegistrationLinks />
		</div>
	);
}

type RegistrationDialogProps = {
	open: boolean;
	onClose: () => void;
} & (
	| { firstRun: true; feature?: never; status?: never }
	| { firstRun?: false; feature: LicenseFeature; status?: ReactNode }
);

export function LicenseRegistrationDialog({
	open,
	onClose,
	firstRun,
	feature,
	status,
}: RegistrationDialogProps) {
	const [title, description] = firstRun
		? [
				__("Unlock more features for free"),
				__(
					"Register your Community Edition installation for advanced link management, user management, automation, and integrations."
				),
			]
		: getLicenseFeatureCopy(feature);
	return (
		<Modal isOpen={open} onClose={onClose} title={title} size="sm">
			{status ?? (
				<div className="space-y-4">
					{firstRun && (
						<p className="text-sm font-semibold">
							{__("PeakURL Community Edition")}
						</p>
					)}
					<p className="text-sm text-text-muted">{description}</p>
					{firstRun && (
						<p className="text-sm text-text-muted">
							{__(
								"Registration is free and your license never expires."
							)}
						</p>
					)}
					<RegistrationLinks firstRun={firstRun} onClose={onClose} />
					{firstRun && (
						<a
							className="text-sm text-accent hover:underline"
							href="https://peakurl.org/licensing#community-edition"
							target="_blank"
							rel="noopener noreferrer"
						>
							{__("Compare Community Edition features")}
						</a>
					)}
				</div>
			)}
		</Modal>
	);
}
