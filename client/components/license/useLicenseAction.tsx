import { useState } from "react";

import { useGetLicenseQuery } from "@/state/slices/api";

import { RegistrationStatus } from "./Feature";
import { LicenseRegistrationDialog } from "./Registration";
import type { LicenseFeature } from "./features";

/** Gate an action while allowing its page and maintenance controls to remain accessible. */
export function useLicenseAction(feature: LicenseFeature) {
	const { data, isError, refetch } = useGetLicenseQuery();
	const registered = isError ? undefined : data?.data?.registered;
	const [open, setOpen] = useState(false);
	const [rejected, setRejected] = useState(false);

	function allow() {
		if (registered === true) return true;
		setRejected(false);
		setOpen(true);
		return false;
	}

	function handleRejection(error: unknown) {
		const response = error as {
			status?: unknown;
			data?: { data?: { code?: unknown } };
		} | null;
		if (
			response?.status !== 403 ||
			response.data?.data?.code !== "registration_required"
		)
			return false;
		setRejected(true);
		setOpen(true);
		void refetch();
		return true;
	}

	const dialog = (
		<LicenseRegistrationDialog
			open={open}
			onClose={() => setOpen(false)}
			feature={feature}
			status={
				registered === undefined && !rejected ? (
					<RegistrationStatus retry={isError ? refetch : undefined} />
				) : undefined
			}
		/>
	);
	return { allow, dialog, handleRejection, registered };
}
