import type { UserDetailsPayload } from "@/api/types/users";
import { LicenseRegistrationPrompt } from "@/components/license";
import { useGetLicenseQuery } from "@/state/slices/api";
import type { ChangeEvent, SubmitEvent } from "react";
import { useMemo, useState } from "react";
import {
	Dialog,
	DialogBackdrop,
	DialogPanel,
	DialogTitle,
} from "@headlessui/react";
import { UserRound, UserRoundPlus, X } from "lucide-react";

import { Button, Input, SelectField, type SelectOption } from "@/components";
import { __ } from "@/i18n";
import { isDocumentRtl } from "@/i18n/direction";
import { getErrorMessage } from "@/shared/errors";
import { useGetRolesQuery } from "@/state/slices/api";

import { getInitialFormState, getRoleMeta } from "../../lib";
import type {
	UserDialogFormState,
	UserDialogProps,
	UserRole,
} from "../../types";

export function UserDialog({
	open,
	mode,
	currentUser,
	initialUser,
	onClose,
	onSubmit,
	isSubmitting,
}: UserDialogProps) {
	const isRtl = isDocumentRtl();
	const { data: license, isLoading: licenseLoading } = useGetLicenseQuery(
		undefined,
		{ skip: !open }
	);
	const securityOnly = mode === "edit" && license?.data?.registered !== true;
	const roleMeta = getRoleMeta();
	const { data: roles = [] } = useGetRolesQuery(undefined, { skip: !open });

	const roleOptions = useMemo<SelectOption<UserRole>[]>(() => {
		if (roles.length > 0) {
			const currentRole = roles.find(
				(role) => role.id === initialUser?.role
			);
			const enabled = new Set(
				currentRole?.capabilities
					.filter((capability) => capability.enabled)
					.map((capability) => capability.id)
			);
			const choices = securityOnly
				? roles.filter(
						(role) =>
							role.id === initialUser?.role ||
							(role.id !== "admin" &&
								(initialUser?.role === "admin" ||
									(currentRole &&
										role.capabilities.filter(
											(capability) => capability.enabled
										).length < enabled.size &&
										role.capabilities.every(
											(capability) =>
												!capability.enabled ||
												enabled.has(capability.id)
										))))
					)
				: roles;
			return choices.map((r) => ({
				value: r.id,
				label: r.name,
			}));
		}
		const builtInRoles = [
			{ value: "admin", label: __("Admin") },
			{ value: "editor", label: __("Editor") },
		];
		if (!securityOnly || initialUser?.role === "admin") return builtInRoles;
		if (!initialUser?.role) return [];
		return [
			{
				value: initialUser.role,
				label: initialUser.roleName ?? initialUser.role,
			},
		];
	}, [initialUser, roles, securityOnly]);

	const [form, setForm] = useState<UserDialogFormState>(() =>
		getInitialFormState(mode, initialUser)
	);
	const [formError, setFormError] = useState("");

	const [prevSyncKey, setPrevSyncKey] = useState(() =>
		open ? `${mode}-${initialUser?.id ?? "new"}` : ""
	);

	const currentSyncKey = open ? `${mode}-${initialUser?.id ?? "new"}` : "";

	if (currentSyncKey !== prevSyncKey) {
		setPrevSyncKey(currentSyncKey);
		if (open) {
			setForm(getInitialFormState(mode, initialUser));
			setFormError("");
		}
	}

	const handleChange =
		(key: keyof UserDialogFormState) =>
		(event: ChangeEvent<HTMLInputElement | HTMLSelectElement>) => {
			const value =
				"username" === key
					? event.target.value.toLowerCase()
					: event.target.value;
			setForm((previous) => ({
				...previous,
				[key]: value,
			}));
		};

	const handleSubmit = async (event: SubmitEvent<HTMLFormElement>) => {
		event.preventDefault();
		setFormError("");

		const payload: UserDetailsPayload = {
			firstName: form.firstName.trim(),
			lastName: form.lastName.trim(),
			displayName: form.displayName.trim(),
			username: form.username.trim().toLowerCase(),
			email: form.email.trim(),
			role: form.role as UserRole,
		};

		if (
			!securityOnly &&
			("create" === mode || "" !== form.password.trim())
		) {
			if (form.password.length < 8) {
				setFormError(__("Use at least 8 characters."));
				return;
			}

			if (form.password !== form.confirmPassword) {
				setFormError(__("Passwords do not match."));
				return;
			}

			payload.password = form.password;
		}

		try {
			await onSubmit(securityOnly ? { role: payload.role } : payload);
			onClose();
		} catch (error) {
			setFormError(
				getErrorMessage(error, __("Unable to save the user."))
			);
		}
	};

	const isEditingSelf =
		"edit" === mode && initialUser?.id === currentUser?.id;

	return (
		<Dialog open={open} onClose={onClose} className="users-page-dialog">
			<DialogBackdrop transition className="dialog-backdrop" />
			<div className="users-page-dialog-wrapper">
				<DialogPanel
					transition
					className="users-page-dialog-panel dialog-transition"
				>
					<div className="users-page-dialog-header">
						<div className="users-page-dialog-heading">
							<span
								className="users-page-dialog-icon"
								aria-hidden="true"
							>
								{mode === "create" ? (
									<UserRoundPlus size={20} />
								) : (
									<UserRound size={20} />
								)}
							</span>
							<div>
								<DialogTitle className="users-page-dialog-title">
									{"create" === mode
										? __("Add User")
										: __("Edit User")}
								</DialogTitle>
								<p className="users-page-dialog-summary">
									{"create" === mode
										? __(
												"Create a new account with admin or editor access."
											)
										: __(
												"Update the account details and role for this user."
											)}
								</p>
							</div>
						</div>
						<button
							type="button"
							onClick={onClose}
							className="users-page-dialog-close"
							aria-label={__("Close dialog")}
						>
							<X size={17} />
						</button>
					</div>

					<form
						onSubmit={handleSubmit}
						className="users-page-dialog-form"
					>
						{formError && (
							<div className="users-page-dialog-error">
								{formError}
							</div>
						)}

						{securityOnly ? (
							<LicenseRegistrationPrompt feature="users" />
						) : (
							<>
								<div className="users-page-dialog-grid">
									<Input
										label={__("First Name")}
										value={form.firstName}
										onChange={handleChange("firstName")}
										required
									/>
									<Input
										label={__("Last Name")}
										value={form.lastName}
										onChange={handleChange("lastName")}
										required
									/>
								</div>

								<div className="users-page-dialog-row">
									<Input
										label={__("Display Name")}
										value={form.displayName}
										onChange={handleChange("displayName")}
										placeholder={`${form.firstName} ${form.lastName}`.trim()}
									/>
								</div>

								<div className="users-page-dialog-grid">
									<Input
										label={__("Username")}
										valueDirection="ltr"
										autoCapitalize="off"
										spellCheck={false}
										value={form.username}
										onChange={handleChange("username")}
										required
									/>
									<Input
										label={__("Email")}
										type="email"
										value={form.email}
										onChange={handleChange("email")}
										required
									/>
								</div>
								<div className="users-page-dialog-grid">
									<Input
										label={
											"create" === mode
												? __("Password")
												: __("New Password")
										}
										type="password"
										value={form.password}
										onChange={handleChange("password")}
										required={"create" === mode}
										autoComplete="new-password"
										helperText={
											"create" === mode
												? __(
														"Use at least 8 characters."
													)
												: __(
														"Leave blank to keep the current password."
													)
										}
									/>
									<Input
										label={
											"create" === mode
												? __("Confirm Password")
												: __("Confirm New Password")
										}
										type="password"
										value={form.confirmPassword}
										onChange={handleChange(
											"confirmPassword"
										)}
										required={
											"create" === mode ||
											"" !== form.password.trim()
										}
										autoComplete="new-password"
										helperText={
											"create" === mode
												? __(
														"Re-enter the password to confirm it."
													)
												: __(
														"Re-enter the new password to confirm it."
													)
										}
									/>
								</div>
							</>
						)}
						<div className="users-page-dialog-row">
							<SelectField
								label={__("Role")}
								value={form.role}
								onChange={(value) =>
									setForm((previous) => ({
										...previous,
										role: value,
									}))
								}
								options={roleOptions}
								disabled={isEditingSelf || licenseLoading}
								ariaLabel={__("User role")}
								helperText={
									(roles.find((role) => role.id === form.role)
										?.description ||
										roleMeta[form.role]?.description ||
										__(
											"User role with custom configured permissions."
										)) +
									(isEditingSelf
										? ` ${__("Your own role is locked here.")}`
										: "")
								}
							/>
						</div>

						<div
							className={`users-page-dialog-actions ${
								isRtl
									? "users-page-dialog-actions-start"
									: "users-page-dialog-actions-end"
							}`}
						>
							<Button
								type="button"
								variant="secondary"
								onClick={onClose}
							>
								{__("Cancel")}
							</Button>
							<Button type="submit" loading={isSubmitting}>
								{"create" === mode
									? __("Create User")
									: __("Save Changes")}
							</Button>
						</div>
					</form>
				</DialogPanel>
			</div>
		</Dialog>
	);
}
