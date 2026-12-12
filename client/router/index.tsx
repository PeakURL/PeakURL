import { useEffect } from "react";
import { Navigate, Outlet, Route, Routes, useLocation } from "react-router";

import { useScrollToTop, useAdminAccess } from "@/hooks";
import {
	ActivityPage,
	AboutPage,
	AppLayout,
	DashboardPage,
	ExportPage,
	ForgotPasswordPage,
	ImportLayout,
	ImportTabPage,
	LinksPage,
	LoginPage,
	NotFoundPage,
	PluginAdminPageView,
	PluginsPage,
	ResetPasswordPage,
	ScheduledJobsPage,
	SettingsLayout,
	SettingsTabPage,
	SystemStatusPage,
	UsersPage,
} from "@/pages";

import {
	applyBodyClassNames,
	clearBodyClassNames,
	getBodyClassNames,
} from "./bodyClasses";
import { getPageTitle } from "./pageTitle";
import { isValidSettingsTab } from "./tabs";

function RouteEffects() {
	useScrollToTop();
	const location = useLocation();

	useEffect(() => {
		document.title = getPageTitle(location.pathname);
	}, [location.pathname]);

	useEffect(() => {
		applyBodyClassNames(getBodyClassNames(location.pathname));
	}, [location.pathname]);

	useEffect(() => clearBodyClassNames, []);

	return null;
}

function OAuthConsentRoute() {
	useEffect(() => {
		window.location.reload();
	}, []);

	return null;
}

function AppLayoutRoute() {
	return (
		<AppLayout>
			<Outlet />
		</AppLayout>
	);
}

function SettingsLayoutRoute() {
	const location = useLocation();
	const segments = location.pathname
		.replace(/^\/dashboard\/settings\/?/, "")
		.split("/")
		.filter(Boolean);

	if (segments.length === 0) {
		return (
			<SettingsLayout>
				<Outlet />
			</SettingsLayout>
		);
	}

	if (segments.length === 1 && isValidSettingsTab(segments[0])) {
		return (
			<SettingsLayout>
				<Outlet />
			</SettingsLayout>
		);
	}

	return <NotFoundPage />;
}

function ImportLayoutRoute() {
	return (
		<ImportLayout>
			<ImportTabPage />
		</ImportLayout>
	);
}

function ToolsLayoutRoute() {
	return <Outlet />;
}

function ToolsIndexRoute() {
	const { canManageUsers, isLoading } = useAdminAccess();

	if (isLoading) {
		return null;
	}

	return (
		<Navigate
			replace
			to={
				canManageUsers
					? "/dashboard/tools/import/file"
					: "/dashboard/tools/export"
			}
		/>
	);
}

function AdminOnlyRoute() {
	const { canManageUsers, isLoading } = useAdminAccess();

	if (isLoading) {
		return null;
	}

	if (!canManageUsers) {
		return <Navigate replace to="/dashboard/links" />;
	}

	return <Outlet />;
}

function PluginsManageRoute() {
	const { canManagePlugins, isLoading } = useAdminAccess();

	if (isLoading) {
		return null;
	}

	if (!canManagePlugins) {
		return <Navigate replace to="/dashboard/links" />;
	}

	return <Outlet />;
}

function AppRouter() {
	return (
		<>
			<RouteEffects />
			<Routes>
				<Route
					path="/"
					element={<Navigate replace to="/dashboard" />}
				/>
				<Route path="/login" element={<LoginPage />} />
				<Route
					path="/oauth/authorize"
					element={<OAuthConsentRoute />}
				/>
				<Route
					path="/forgot-password"
					element={<ForgotPasswordPage />}
				/>
				<Route
					path="/reset-password/:token"
					element={<ResetPasswordPage />}
				/>
				<Route path="/dashboard" element={<AppLayoutRoute />}>
					<Route index element={<DashboardPage />} />
					<Route path="about" element={<AboutPage />} />
					<Route path="links" element={<LinksPage />} />
					<Route path="tools" element={<ToolsLayoutRoute />}>
						<Route index element={<ToolsIndexRoute />} />
						<Route path="export" element={<ExportPage />} />
						<Route element={<AdminOnlyRoute />}>
							<Route
								path="import"
								element={
									<Navigate
										replace
										to="/dashboard/tools/import/file"
									/>
								}
							/>
							<Route
								path="import/file"
								element={<ImportLayoutRoute />}
							/>
							<Route
								path="import/api"
								element={<ImportLayoutRoute />}
							/>
							<Route
								path="import/paste"
								element={<ImportLayoutRoute />}
							/>
							<Route
								path="scheduled-jobs"
								element={<ScheduledJobsPage />}
							/>
							<Route
								path="activity"
								element={
									<Navigate
										replace
										to="/dashboard/activity"
									/>
								}
							/>
							<Route
								path="system-status"
								element={<SystemStatusPage />}
							/>
						</Route>
						<Route path="*" element={<NotFoundPage />} />
					</Route>
					<Route element={<PluginsManageRoute />}>
						<Route path="plugins" element={<PluginsPage />} />
						<Route path="plugins/add" element={<PluginsPage />} />
					</Route>
					<Route
						path="plugins/page/:slug/:pageId"
						element={<PluginAdminPageView />}
					/>
					<Route element={<AdminOnlyRoute />}>
						<Route path="activity" element={<ActivityPage />} />
						<Route path="users" element={<UsersPage />} />
					</Route>
					<Route
						path="team"
						element={<Navigate replace to="/dashboard/users" />}
					/>
					<Route path="settings" element={<SettingsLayoutRoute />}>
						<Route
							index
							element={
								<Navigate
									replace
									to="/dashboard/settings/general"
								/>
							}
						/>
						<Route path=":tab" element={<SettingsTabPage />} />
						<Route path="*" element={<NotFoundPage />} />
					</Route>
					<Route path="*" element={<NotFoundPage />} />
				</Route>
				<Route
					path="*"
					element={<Navigate replace to="/dashboard" />}
				/>
			</Routes>
		</>
	);
}

export default AppRouter;
