import { useLicenseAction } from "@/components/license";
import { useMemo, useState } from "react";
import { DialogBackdrop, DialogPanel } from "@headlessui/react";
import { ShieldAlert } from "lucide-react";

import type {
	RoleCapability,
	RoleDefinition,
	UpdateRoleCapabilitiesPayload,
} from "@/api";
import {
	DrawerDialog,
	Button,
	ConfirmDialog,
	LoadingSpinner,
	useNotification,
} from "@/components";
import { __, sprintf } from "@/i18n";
import { isDocumentRtl } from "@/i18n/direction";
import { getErrorMessage } from "@/shared/errors";
import {
	useCreateRoleMutation,
	useDeleteRoleMutation,
	useGetRolesQuery,
	useResetRoleCapabilitiesMutation,
	useUpdateRoleCapabilitiesMutation,
} from "@/state/slices/api";

import {
	CapabilityGroupCard,
	CreateRoleDialog,
	DrawerFooter,
	EditRoleDialog,
	RoleMetadataCard,
	RolesHeader,
	RolesTabs,
} from "./components";
import { getRoleDraft } from "./draft";

export interface ManageRolesDrawerProps {
	isOpen: boolean;
	onClose: () => void;
}

const GROUP_ORDER = [
	"user_access",
	"site_integrations",
	"links",
	"analytics",
] as const;

export function ManageRolesDrawer({ isOpen, onClose }: ManageRolesDrawerProps) {
	const license = useLicenseAction("roles");
	const isRtl = isDocumentRtl();
	const direction = isRtl ? "rtl" : "ltr";
	const notification = useNotification();

	const {
		data: roles = [],
		isLoading: isRolesLoading,
		error: rolesError,
		refetch: refetchRoles,
	} = useGetRolesQuery(undefined, { skip: !isOpen });

	const [updateRole, { isLoading: isUpdating }] =
		useUpdateRoleCapabilitiesMutation();
	const [resetRole, { isLoading: isResetting }] =
		useResetRoleCapabilitiesMutation();
	const [createRole, { isLoading: isCreating }] = useCreateRoleMutation();
	const [deleteRole, { isLoading: isDeleting }] = useDeleteRoleMutation();

	const isSaving = isUpdating || isResetting || isCreating || isDeleting;

	// Redesign: Administrator is an immutable superuser.
	// Only Editor and independent custom roles are configurable in this drawer.
	const configurableRoles = useMemo(() => {
		return roles.filter(
			(r) => r.isConfigurable !== false && r.id !== "admin"
		);
	}, [roles]);

	const [selectedRoleId, setSelectedRoleId] = useState<string>("editor");
	const [roleDrafts, setRoleDrafts] = useState<
		Record<string, Record<string, boolean>>
	>({});
	const [resetRoleId, setResetRoleId] = useState<string | null>(null);
	const [confirmDiscardOpen, setConfirmDiscardOpen] = useState(false);
	const [deleteRoleId, setDeleteRoleId] = useState<string | null>(null);
	const [createDialogOpen, setCreateDialogOpen] = useState(false);
	const [editingRole, setEditingRole] = useState<RoleDefinition | null>(null);

	const activeRole: RoleDefinition | undefined = useMemo(() => {
		if (!configurableRoles.length) return undefined;
		return (
			configurableRoles.find((r) => r.id === selectedRoleId) ||
			configurableRoles.find((r) => r.id === "editor") ||
			configurableRoles[0]
		);
	}, [configurableRoles, selectedRoleId]);

	const drafts = new Map(
		configurableRoles.map((role) => [
			role.id,
			getRoleDraft(role, roleDrafts[role.id]),
		])
	);
	const activeDraft = activeRole && drafts.get(activeRole.id);
	const dirtyRoles = new Set(
		configurableRoles
			.filter((role) => drafts.get(role.id)?.isDirty)
			.map((role) => role.id)
	);

	const handleToggleCapability = (capId: string, nextValue: boolean) => {
		if (!activeRole || isSaving || (nextValue && !license.allow())) return;
		const roleId = activeRole.id;
		const capability = activeRole.capabilities.find(
			(cap) => cap.id === capId
		);
		if (!capability) return;
		setRoleDrafts((prev) => {
			const edits = { ...prev[roleId] };
			if (nextValue === capability.enabled) delete edits[capId];
			else edits[capId] = nextValue;
			return { ...prev, [roleId]: edits };
		});
	};

	const handleSaveChanges = async () => {
		if (!activeRole || !activeDraft?.isDirty || isSaving) return;

		const targetRoleId = activeRole.id;
		const targetRoleName = activeRole.name;

		try {
			await updateRole({
				role: targetRoleId,
				capabilities: activeDraft.changes,
			}).unwrap();

			setRoleDrafts((prev) => {
				const next = { ...prev };
				delete next[targetRoleId];
				return next;
			});

			notification.success(
				__("Role capabilities updated"),
				sprintf(
					/* translators: %s is the role display name */
					__("Capabilities for %s have been saved successfully."),
					targetRoleName
				)
			);
		} catch (error) {
			notification.error(
				__("Failed to save capabilities"),
				getErrorMessage(
					error,
					__("An error occurred while updating role capabilities.")
				)
			);
		}
	};

	const handleConfirmReset = async () => {
		if (!activeRole || activeRole.id !== resetRoleId || isSaving) return;

		const targetRoleId = activeRole.id;
		const targetRoleName = activeRole.name;
		const isBuiltin = activeRole.isBuiltin;

		try {
			await resetRole({ role: targetRoleId }).unwrap();

			setRoleDrafts((prev) => {
				const next = { ...prev };
				delete next[targetRoleId];
				return next;
			});

			setResetRoleId(null);

			notification.success(
				isBuiltin
					? __("Role reset to defaults")
					: __("Role reset to snapshot"),
				sprintf(
					/* translators: %s is the role display name */
					isBuiltin
						? __(
								"Capabilities for %s have been restored to shipped defaults."
							)
						: __(
								"Capabilities for %s have been restored to its creation snapshot."
							),
					targetRoleName
				)
			);
		} catch (error) {
			notification.error(
				__("Failed to reset role"),
				getErrorMessage(
					error,
					__("An error occurred while resetting role capabilities.")
				)
			);
		}
	};

	const handleCreateRole = async (payload: {
		id: string;
		name: string;
		description: string;
	}) => {
		const created = await createRole(payload).unwrap();
		setSelectedRoleId(created.id);
		setCreateDialogOpen(false);
		notification.success(
			__("Custom role created"),
			sprintf(__("Custom role '%s' created."), created.name)
		);
	};

	const handleEditRole = async (
		payload: Pick<
			UpdateRoleCapabilitiesPayload,
			"role" | "name" | "description"
		>
	) => {
		const updated = await updateRole(payload).unwrap();
		setEditingRole(null);
		notification.success(
			__("Role updated"),
			sprintf(
				__("Custom role '%s' details updated successfully."),
				updated.name
			)
		);
	};

	const handleConfirmDelete = async () => {
		if (
			!activeRole ||
			activeRole.id !== deleteRoleId ||
			activeRole.isBuiltin ||
			isSaving
		)
			return;

		if (activeRole.userCount > 0) {
			notification.error(
				__("Cannot delete role"),
				sprintf(
					/* translators: %d is user count */
					__(
						"Cannot delete role: %d user(s) currently have this role assigned. Reassign all users first."
					),
					activeRole.userCount
				)
			);
			setDeleteRoleId(null);
			return;
		}

		const deletedName = activeRole.name;
		const deletedId = activeRole.id;

		try {
			await deleteRole({ role: deletedId }).unwrap();

			setRoleDrafts((prev) => {
				const next = { ...prev };
				delete next[deletedId];
				return next;
			});

			setSelectedRoleId("editor");
			setDeleteRoleId(null);

			notification.success(
				__("Role deleted"),
				sprintf(
					/* translators: %s is the role display name */
					__("Custom role '%s' has been deleted successfully."),
					deletedName
				)
			);
		} catch (error) {
			notification.error(
				__("Failed to delete role"),
				getErrorMessage(error, __("Could not delete custom role."))
			);
		}
	};

	const handleAttemptClose = () => {
		if (isSaving) return;
		if (dirtyRoles.size > 0) {
			setConfirmDiscardOpen(true);
		} else {
			setRoleDrafts({});
			onClose();
		}
	};

	const handleConfirmDiscard = () => {
		setRoleDrafts({});
		setConfirmDiscardOpen(false);
		onClose();
	};

	const groupedCapabilities = useMemo(() => {
		if (!activeRole) return [];

		const groupsMap = new Map<string, RoleCapability[]>();
		for (const cap of activeRole.capabilities) {
			const groupKey = cap.group || "other";
			if (!groupsMap.has(groupKey)) {
				groupsMap.set(groupKey, []);
			}
			groupsMap.get(groupKey)!.push(cap);
		}

		const sortedGroups: {
			key: string;
			label: string;
			capabilities: RoleCapability[];
		}[] = [];

		for (const key of GROUP_ORDER) {
			if (groupsMap.has(key)) {
				const caps = groupsMap.get(key)!;
				sortedGroups.push({
					key,
					label: caps[0]?.groupLabel || key,
					capabilities: caps,
				});
				groupsMap.delete(key);
			}
		}

		for (const [key, caps] of groupsMap.entries()) {
			sortedGroups.push({
				key,
				label: caps[0]?.groupLabel || key,
				capabilities: caps,
			});
		}

		return sortedGroups;
	}, [activeRole]);

	return (
		<>
			<DrawerDialog open={isOpen} onClose={handleAttemptClose}>
				<DialogBackdrop transition className="dialog-backdrop" />

				<div className="fixed inset-0 overflow-hidden">
					<div
						className={`users-roles-drawer-layout ${
							isRtl
								? "users-roles-drawer-layout-rtl"
								: "users-roles-drawer-layout-ltr"
						}`}
					>
						<DialogPanel
							dir={direction}
							transition
							className={`drawer-panel drawer-transition users-roles-drawer-panel ${
								isRtl
									? "data-closed:-translate-x-full"
									: "data-closed:translate-x-full"
							}`}
						>
							{/* Drawer Header */}
							<RolesHeader
								onClose={handleAttemptClose}
								disabled={isSaving}
							/>

							{/* Drawer Body */}
							<div className="drawer-content users-roles-drawer-content">
								{isRolesLoading ? (
									<div className="flex flex-col items-center justify-center py-16 space-y-3">
										<LoadingSpinner size="lg" />
										<p className="text-xs text-text-muted">
											{__("Loading role definitions...")}
										</p>
									</div>
								) : rolesError ? (
									<div className="rounded-lg border border-rose-500/20 bg-rose-500/10 p-4 text-start space-y-2">
										<div className="flex items-center gap-2 text-sm font-semibold text-rose-600 dark:text-rose-400">
											<ShieldAlert size={16} />
											<span>
												{__("Error Loading Roles")}
											</span>
										</div>
										<p className="text-xs text-rose-600/90 dark:text-rose-300">
											{getErrorMessage(
												rolesError,
												__(
													"Could not load role definitions."
												)
											)}
										</p>
										<Button
											size="xs"
											variant="outline"
											onClick={() => refetchRoles()}
										>
											{__("Retry")}
										</Button>
									</div>
								) : (
									<div className="space-y-5">
										{/* Role Selection Tabs */}
										<RolesTabs
											roles={configurableRoles}
											selectedRoleId={
												activeRole?.id ?? "editor"
											}
											onSelectRole={setSelectedRoleId}
											dirtyRoles={dirtyRoles}
											onCreateRoleClick={() =>
												license.allow() &&
												setCreateDialogOpen(true)
											}
											disabled={isSaving}
										/>

										{/* Active Role Meta Card */}
										{activeRole ? (
											<RoleMetadataCard
												role={activeRole}
												onEditRoleClick={() =>
													license.allow() &&
													setEditingRole(activeRole)
												}
												onDeleteRoleClick={() =>
													setDeleteRoleId(
														activeRole.id
													)
												}
												disabled={isSaving}
											/>
										) : null}

										{/* Grouped Capabilities Matrix */}
										<div className="space-y-5">
											{groupedCapabilities.map(
												(group) => (
													<CapabilityGroupCard
														key={group.key}
														groupKey={group.key}
														groupLabel={group.label}
														capabilities={
															group.capabilities
														}
														draftValues={
															activeDraft?.values ??
															{}
														}
														onToggleCapability={
															handleToggleCapability
														}
														disabled={isSaving}
													/>
												)
											)}
										</div>
									</div>
								)}
							</div>

							{license.dialog}
							{/* Drawer Footer */}
							<DrawerFooter
								activeRole={activeRole}
								isDirty={Boolean(activeDraft?.isDirty)}
								isSaving={isSaving}
								onResetClick={() =>
									license.allow() &&
									setResetRoleId(activeRole?.id ?? null)
								}
								onCancelClick={handleAttemptClose}
								onSaveClick={handleSaveChanges}
							/>
						</DialogPanel>
					</div>
				</div>
			</DrawerDialog>

			{/* Create Role Modal */}
			{createDialogOpen && (
				<CreateRoleDialog
					onClose={() => setCreateDialogOpen(false)}
					onSubmit={handleCreateRole}
					isSubmitting={isCreating}
				/>
			)}

			{editingRole && activeRole?.id === editingRole.id && (
				<EditRoleDialog
					role={editingRole}
					onClose={() => setEditingRole(null)}
					onSubmit={handleEditRole}
					isSubmitting={isUpdating}
				/>
			)}

			{/* Confirm Reset Dialog */}
			<ConfirmDialog
				open={!!activeRole && activeRole.id === resetRoleId}
				title={
					activeRole
						? sprintf(
								/* translators: %s is the role display name */
								__("Reset %s capabilities?"),
								activeRole.name
							)
						: __("Reset role capabilities?")
				}
				description={
					activeRole
						? activeRole.isBuiltin
							? sprintf(
									/* translators: %s is the role display name */
									__(
										"This will restore the shipped default permissions for the %s role. Any custom capabilities assigned to this role will be reverted. Other roles will remain unaffected."
									),
									activeRole.name
								)
							: sprintf(
									/* translators: %s is the role display name */
									__(
										"This will restore the creation-time snapshot for the %s role. Any capability modifications made since this role was created will be reverted."
									),
									activeRole.name
								)
						: __(
								"This will restore default capabilities for the selected role."
							)
				}
				confirmText={
					activeRole?.isBuiltin
						? __("Reset to Defaults")
						: __("Reset to Snapshot")
				}
				cancelText={__("Cancel")}
				confirmVariant="danger"
				onConfirm={handleConfirmReset}
				onClose={() => setResetRoleId(null)}
			/>

			{/* Confirm Delete Dialog */}
			<ConfirmDialog
				open={!!activeRole && activeRole.id === deleteRoleId}
				title={
					activeRole
						? sprintf(
								/* translators: %s is role name */
								__("Delete %s role?"),
								activeRole.name
							)
						: __("Delete role?")
				}
				description={
					activeRole
						? sprintf(
								/* translators: %s is role name */
								__(
									"Are you sure you want to delete the custom role '%s'? This action cannot be undone."
								),
								activeRole.name
							)
						: __(
								"Are you sure you want to delete this custom role?"
							)
				}
				confirmText={__("Delete Role")}
				cancelText={__("Cancel")}
				confirmVariant="danger"
				onConfirm={handleConfirmDelete}
				onClose={() => setDeleteRoleId(null)}
			/>

			{/* Confirm Discard Dialog */}
			<ConfirmDialog
				open={confirmDiscardOpen}
				title={__("Discard unsaved changes?")}
				description={__(
					"You have unsaved changes to role capabilities. If you close now, your modifications will be discarded."
				)}
				confirmText={__("Discard changes")}
				cancelText={__("Keep editing")}
				confirmVariant="danger"
				onConfirm={handleConfirmDiscard}
				onClose={() => setConfirmDiscardOpen(false)}
			/>
		</>
	);
}
