import { useState, type ReactNode } from "react";
import {
	AlertCircle,
	AlertTriangle,
	ExternalLink,
	Layers,
	Package,
	RefreshCw,
} from "lucide-react";

import { Button, ConfirmDialog, Skeleton, useNotification } from "@/components";
import { SUBMIT_PLUGIN_URL } from "@/constants";
import { __ } from "@/i18n";
import { isDocumentRtl } from "@/i18n/direction";
import { cn } from "@/shared/formatting";
import { getErrorStatus } from "@/shared/errors";
import {
	useActivatePluginMutation,
	useDeactivatePluginMutation,
	useDeletePluginMutation,
} from "@/state/slices/api/system";

import type { InstalledPlugin } from "../../types";

export interface InstalledPluginsTableProps {
	/** Discovered plugin records. */
	plugins: readonly InstalledPlugin[];

	/** Current tab category. */
	type: "regular" | "must_use";

	/** Loading indicator. */
	isLoading?: boolean;

	/** Error indicator. */
	isError?: boolean;

	/** Raw API error object. */
	error?: unknown;

	/** Optional retry callback when query fails. */
	onRetry?: () => void;
}

export function InstalledPluginsTable({
	plugins = [],
	type,
	isLoading = false,
	isError = false,
	error,
	onRetry,
}: InstalledPluginsTableProps) {
	const direction = isDocumentRtl() ? "rtl" : "ltr";
	const notification = useNotification();

	const [activatePlugin, { isLoading: isActivating }] =
		useActivatePluginMutation();
	const [deactivatePlugin, { isLoading: isDeactivating }] =
		useDeactivatePluginMutation();
	const [deletePlugin, { isLoading: isDeleting }] = useDeletePluginMutation();

	const [pluginToDelete, setPluginToDelete] =
		useState<InstalledPlugin | null>(null);
	const [expandedIssues, setExpandedIssues] = useState<
		Record<string, boolean>
	>({});
	const [busyPluginId, setBusyPluginId] = useState<string | null>(null);

	const handleActivate = async (plugin: InstalledPlugin) => {
		setBusyPluginId(plugin.id);
		try {
			await activatePlugin({ id: plugin.id }).unwrap();
			notification.success(__("Plugin activated."));
		} catch (err: unknown) {
			const apiErr = err as { data?: { message?: string } };
			notification.error(
				apiErr?.data?.message ?? __("Failed to activate plugin.")
			);
		} finally {
			setBusyPluginId(null);
		}
	};

	const handleDeactivate = async (plugin: InstalledPlugin) => {
		setBusyPluginId(plugin.id);
		try {
			await deactivatePlugin({ id: plugin.id }).unwrap();
			notification.success(__("Plugin deactivated."));
		} catch (err: unknown) {
			const apiErr = err as { data?: { message?: string } };
			notification.error(
				apiErr?.data?.message ?? __("Failed to deactivate plugin.")
			);
		} finally {
			setBusyPluginId(null);
		}
	};

	const handleConfirmDelete = async () => {
		if (!pluginToDelete) {
			return;
		}
		const id = pluginToDelete.id;
		try {
			await deletePlugin({ id }).unwrap();
			notification.success(__("Plugin deleted."));
			setPluginToDelete(null);
		} catch (err: unknown) {
			const apiErr = err as { data?: { message?: string } };
			notification.error(
				apiErr?.data?.message ?? __("Failed to delete plugin.")
			);
		}
	};

	if (isLoading) {
		return (
			<InstalledPluginsSkeleton
				direction={direction}
				showActions={type === "regular"}
			/>
		);
	}

	if (isError) {
		const status = getErrorStatus(error);
		let errorTitle: React.ReactNode = __(
			"We couldn't load your plugins. Please try again."
		);
		let errorCopy: React.ReactNode = __(
			"Unable to retrieve installed plugins from the server. Check the server connection and try again."
		);
		let allowRetry = true;

		if (status === 401) {
			errorTitle = __("Authentication required");
			errorCopy = __("Please sign in to view installed plugins.");
			allowRetry = false;
		} else if (status === 403) {
			errorTitle = __("Insufficient permission");
			errorCopy = __(
				"You do not have permission to view installed plugins on this server."
			);
			allowRetry = false;
		} else if (status === 404) {
			errorTitle = __("Endpoint unavailable");
			errorCopy = __(
				"The plugin inventory service is currently unavailable."
			);
			allowRetry = true;
		}

		return (
			<div className="plugins-table-empty">
				<div
					className="plugins-table-empty-icon text-red-500"
					aria-hidden="true"
				>
					<AlertCircle size={18} />
				</div>
				<h3 className="plugins-table-empty-title">{errorTitle}</h3>
				<p className="plugins-table-empty-copy">{errorCopy}</p>
				{allowRetry && onRetry && (
					<div className="mt-4">
						<Button variant="secondary" size="sm" onClick={onRetry}>
							<RefreshCw size={14} className="mr-1.5" />
							{__("Retry")}
						</Button>
					</div>
				)}
			</div>
		);
	}

	if (plugins.length === 0) {
		return (
			<div className="plugins-table-empty">
				<div className="plugins-table-empty-icon" aria-hidden="true">
					<Layers size={18} />
				</div>
				<h3 className="plugins-table-empty-title">
					{type === "must_use"
						? __("No must-use plugins installed.")
						: __("No plugins installed.")}
				</h3>
				<p className="plugins-table-empty-copy">
					{type === "must_use"
						? __(
								"Must-use plugins load automatically on every request and are configured directly on the server."
							)
						: __(
								"Browse available plugins or upload a ZIP file to get started."
							)}
				</p>
				{type === "regular" && (
					<div className="mt-4 flex flex-wrap items-center justify-center gap-2.5">
						<a
							href={SUBMIT_PLUGIN_URL}
							target="_blank"
							rel="noopener noreferrer"
							className="button button-outline button-sm inline-flex items-center gap-1.5"
						>
							<ExternalLink size={14} />
							<span>{__("Submit a Plugin")}</span>
						</a>
					</div>
				)}
			</div>
		);
	}

	const renderPlugins = (mobile: boolean) =>
		plugins.map((plugin) => {
			const isInvalid = !plugin.valid || !plugin.compatible;
			const isBusy =
				busyPluginId === plugin.id && (isActivating || isDeactivating);
			const showIssue = expandedIssues[plugin.id] ?? !plugin.valid;
			const hasDiagnostics = Boolean(
				plugin.errors?.length || plugin.warnings?.length
			);
			const status = isInvalid
				? { label: __("Not available"), tone: "badge-warning" }
				: plugin.active
					? { label: __("Active"), tone: "badge-success" }
					: {
							label: __("Inactive"),
							tone: "bg-surface-alt text-text-muted",
						};

			const actions = (type === "regular" || hasDiagnostics) && (
				<div className="plugins-table-actions">
					{type === "regular" && !isInvalid && (
						<button
							type="button"
							className="plugins-table-action"
							disabled={isBusy}
							onClick={() =>
								plugin.active
									? handleDeactivate(plugin)
									: handleActivate(plugin)
							}
						>
							{plugin.active
								? isBusy
									? __("Deactivating…")
									: __("Deactivate")
								: isBusy
									? __("Activating…")
									: __("Activate")}
						</button>
					)}
					{hasDiagnostics && (
						<button
							type="button"
							className="plugins-table-action"
							aria-expanded={showIssue}
							onClick={() =>
								setExpandedIssues((current) => ({
									...current,
									[plugin.id]: !showIssue,
								}))
							}
						>
							{showIssue ? __("Hide issue") : __("View issue")}
						</button>
					)}
					{type === "regular" && (isInvalid || !plugin.active) && (
						<button
							type="button"
							className="plugins-table-action plugins-table-action-delete"
							disabled={isBusy}
							onClick={() => setPluginToDelete(plugin)}
						>
							{__("Delete")}
						</button>
					)}
				</div>
			);
			const identity = (
				<div className="plugins-table-main">
					<div className="plugins-table-icon" aria-hidden="true">
						<Package size={18} />
					</div>
					<div className="min-w-0 space-y-1.5">
						<p className="text-sm font-semibold text-heading wrap-anywhere">
							{plugin.name}
						</p>
						<div className="flex flex-wrap items-center gap-x-2 gap-y-1">
							<span className={cn("badge py-0", status.tone)}>
								{status.label}
							</span>
							<span>
								{__("Version")} {plugin.version || "1.0.0"}
							</span>
						</div>
						{actions}
					</div>
				</div>
			);
			const details = (
				<div className="space-y-2 wrap-anywhere">
					<p className="text-text leading-relaxed">
						{plugin.description || __("No description available.")}
					</p>
					{(plugin.author ||
						plugin.pluginUri ||
						plugin.documentation) && (
						<div className="plugins-table-resources">
							{plugin.author && (
								<span>
									{__("By")}{" "}
									{plugin.authorUri ? (
										<PluginResourceLink
											href={plugin.authorUri}
										>
											{plugin.author}
										</PluginResourceLink>
									) : (
										<span className="font-medium text-heading">
											{plugin.author}
										</span>
									)}
								</span>
							)}
							{plugin.pluginUri && (
								<PluginResourceLink href={plugin.pluginUri}>
									{__("Visit plugin site")}
								</PluginResourceLink>
							)}
							{plugin.documentation && (
								<PluginResourceLink href={plugin.documentation}>
									{__("Docs")}
								</PluginResourceLink>
							)}
						</div>
					)}
					{hasDiagnostics && showIssue && (
						<ul className="plugins-table-diagnostics">
							{plugin.errors?.map((error, index) => (
								<li
									key={`error-${index}`}
									className="text-error"
								>
									<AlertCircle size={14} aria-hidden="true" />
									<span>{error}</span>
								</li>
							))}
							{plugin.warnings?.map((warning, index) => (
								<li
									key={`warning-${index}`}
									className="text-warning"
								>
									<AlertTriangle
										size={14}
										aria-hidden="true"
									/>
									<span>{warning}</span>
								</li>
							))}
						</ul>
					)}
				</div>
			);
			if (mobile) {
				return (
					<li
						key={plugin.id}
						className="plugins-table-row plugins-table-cell space-y-3"
					>
						{identity}
						{details}
					</li>
				);
			}

			return (
				<tr key={plugin.id} className="plugins-table-row">
					<td className="plugins-table-cell">{identity}</td>
					<td className="plugins-table-cell">{details}</td>
				</tr>
			);
		});

	return (
		<div className="plugins-table" dir={direction}>
			<div className="plugins-table-wrap">
				<table className="plugins-table-grid">
					<InstalledPluginsTableHead />
					<tbody className="divide-y divide-stroke">
						{renderPlugins(false)}
					</tbody>
				</table>
			</div>
			<ul className="plugins-table-list divide-y divide-stroke">
				{renderPlugins(true)}
			</ul>

			{/* Safe Plugin Deletion Confirmation Dialog */}
			<ConfirmDialog
				open={Boolean(pluginToDelete)}
				onClose={() => setPluginToDelete(null)}
				title={__("Delete Plugin")}
				description={
					pluginToDelete
						? sprintf(
								// translators: %s: Plugin display name.
								__(
									'Are you sure you want to delete "%s" and its files from the server? This action cannot be undone.'
								),
								pluginToDelete.name
							)
						: ""
				}
				confirmText={__("Delete Plugin")}
				cancelText={__("Cancel")}
				confirmVariant="danger"
				loading={isDeleting}
				onConfirm={handleConfirmDelete}
			/>
		</div>
	);
}

function sprintf(format: string, ...args: string[]): string {
	let index = 0;
	return format.replace(/%s|%1\$s/g, () => args[index++] ?? "");
}

export default InstalledPluginsTable;

function PluginResourceLink({
	href,
	children,
}: {
	href: string;
	children: ReactNode;
}) {
	return (
		<a
			href={href}
			target="_blank"
			rel="noopener noreferrer"
			className="plugins-table-resource"
		>
			{children}
			<ExternalLink size={12} aria-hidden="true" />
		</a>
	);
}

function InstalledPluginsTableHead() {
	return (
		<thead>
			<tr className="plugins-table-head-row">
				<th scope="col" className="plugins-table-head-cell w-1/3">
					{__("Plugin")}
				</th>
				<th scope="col" className="plugins-table-head-cell">
					{__("Description")}
				</th>
			</tr>
		</thead>
	);
}

function InstalledPluginsSkeleton({
	direction,
	showActions,
}: {
	direction: "ltr" | "rtl";
	showActions: boolean;
}) {
	const rows = [1, 2, 3];

	return (
		<div className="plugins-table" dir={direction} aria-busy="true">
			<span className="sr-only" role="status">
				{__("Loading plugins…")}
			</span>
			<div className="plugins-table-wrap">
				<table className="plugins-table-grid">
					<InstalledPluginsTableHead />
					<tbody
						className="divide-y divide-stroke"
						aria-hidden="true"
					>
						{rows.map((row) => (
							<tr className="plugins-table-row" key={row}>
								<td className="plugins-table-cell py-4 ps-4">
									<div className="flex items-start gap-3">
										<Skeleton className="h-8 w-8 shrink-0" />
										<div className="grow space-y-2">
											<Skeleton className="h-4 w-32 max-w-full" />
											<Skeleton className="h-3 w-24" />
											{showActions && (
												<Skeleton className="h-3 w-14" />
											)}
										</div>
									</div>
								</td>
								<td className="plugins-table-cell space-y-2 py-4 pe-4">
									<Skeleton className="h-4 w-3/4" />
									<Skeleton className="h-3 w-20" />
								</td>
							</tr>
						))}
					</tbody>
				</table>
			</div>
			<div
				className="plugins-table-list divide-y divide-stroke"
				aria-hidden="true"
			>
				{rows.map((row) => (
					<div className="space-y-2.5 p-4" key={row}>
						<div className="flex items-center gap-3">
							<Skeleton className="h-8 w-8" />
							<Skeleton className="h-4 w-36" />
						</div>
						<Skeleton className="h-4 w-3/4" />
						<Skeleton className="h-3 w-24" />
					</div>
				))}
			</div>
		</div>
	);
}
