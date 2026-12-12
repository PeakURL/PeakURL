import type { ReactNode } from "react";

import { Button } from "@/components/ui";
import { __ } from "@/i18n";
import { useGetLicenseQuery } from "@/state/slices/api";

import { LicenseRegistrationPrompt } from "./Registration";

import type { LicenseFeature } from "./features";

export function RegistrationStatus({ retry }: { retry?: () => void }) {
	return retry ? (
		<div className="space-y-2">
			<p role="status">
				{__("Could not check installation registration.")}
			</p>
			<Button size="sm" onClick={retry}>
				{__("Try again")}
			</Button>
		</div>
	) : (
		<p role="status">{__("Checking installation registration…")}</p>
	);
}

/** Replace an advanced feature panel while its installation has no confirmed registration. */
export function LicenseFeaturePanel({
	feature,
	children,
}: {
	feature: LicenseFeature;
	children: ReactNode;
}) {
	const { data, isError, refetch } = useGetLicenseQuery();
	const registered = data?.data?.registered;

	if (isError) return <RegistrationStatus retry={refetch} />;
	if (registered === true) return children;
	if (registered === false)
		return <LicenseRegistrationPrompt feature={feature} />;
	return <RegistrationStatus />;
}
