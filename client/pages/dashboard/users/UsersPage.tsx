import { useLicenseAction } from "@/components/license";
import { ShieldCheck } from "lucide-react";

import { __ } from "@/i18n";

import {
	DeleteUserModal,
	ManageRolesDrawer,
	UserDialog,
	UsersOverview,
	UsersTable,
} from "./components";
import { useUsersManager } from "./hooks";

function UsersPage() {
	const license = useLicenseAction("users");
	const {
		users,
		currentUser,
		canManageUsers,
		isAdmin,
		isUsersLoading,
		usersError,
		overviewItems,
		dialogMode,
		activeUser,
		isDialogOpen,
		isRolesDrawerOpen,
		isSubmitting,
		openCreateDialog,
		openEditDialog,
		closeDialog,
		openRolesDrawer,
		closeRolesDrawer,
		handleSaveUser,
		userPendingDelete,
		isDeleting,
		openDeleteDialog,
		closeDeleteDialog,
		handleDeleteUser,
	} = useUsersManager();

	if (!canManageUsers) {
		return (
			<div className="users-page-access-state">
				<div className="users-page-access-icon">
					<ShieldCheck size={28} />
				</div>
				<h2 className="users-page-access-title">
					{__("Admin access required")}
				</h2>
				<p className="users-page-access-summary">
					{__(
						"Only admin accounts can manage other users and their roles."
					)}
				</p>
			</div>
		);
	}

	return (
		<div className="users-page">
			<UsersOverview
				items={overviewItems}
				isLoading={isUsersLoading}
				onAddUserClick={() => {
					if (license.allow()) openCreateDialog();
				}}
				onManageRolesClick={isAdmin ? openRolesDrawer : undefined}
			/>

			<UsersTable
				users={users}
				currentUser={currentUser}
				onEditUser={openEditDialog}
				onDeleteUser={openDeleteDialog}
				isDeleting={isDeleting}
				isLoading={isUsersLoading}
				usersError={usersError}
			/>

			<UserDialog
				open={isDialogOpen}
				mode={dialogMode}
				currentUser={currentUser}
				initialUser={activeUser}
				onClose={closeDialog}
				onSubmit={handleSaveUser}
				isSubmitting={isSubmitting}
			/>

			<DeleteUserModal
				user={userPendingDelete}
				currentUser={currentUser}
				onClose={closeDeleteDialog}
				onConfirm={handleDeleteUser}
				isDeleting={isDeleting}
			/>

			{license.dialog}
			<ManageRolesDrawer
				isOpen={isRolesDrawerOpen}
				onClose={closeRolesDrawer}
			/>
		</div>
	);
}

export default UsersPage;
