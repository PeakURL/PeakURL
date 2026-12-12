import {
	QrCode,
	BarChart3,
	Pencil,
	Trash2,
	RotateCcw,
	Copy,
	Check,
	Lock,
	Clock,
	RefreshCw,
} from "lucide-react";

import { __, sprintf } from "@/i18n";
import { formatLocalizedDateTime, formatRelativeTime } from "@/shared/dates";
import {
	getLinkDisplayTitle,
	getLinkExpirationState,
	sanitizeUrl,
} from "@/shared/links";

import {
	formatHealthDuration,
	getHealthStatusDisplay,
} from "../../health-status";
import type { LinkRowProps } from "../types";

function LinkRow({
	link,
	selected,
	onSelectRow,
	onCopy,
	copiedId,
	onOpenStats,
	onOpenHealthModal,
	onCheckHealth,
	isCheckingHealth = false,
	historicalHealth = false,
	isAnyCheckingHealth = false,
	onEdit,
	onDelete,
	onRestore,
	onQRCode,
	formatNumber,
	isTrashTab = false,
	sortBy,
	canDeleteLinks = false,
	canDeleteAnyLink = false,
	canTrashLinks = false,
	canEditLinks = false,
	canEditAnyLink = false,
	canViewAnalytics = false,
	isAdmin = false,
	currentUserId,
}: LinkRowProps) {
	const isTrashed = isTrashTab || "trashed" === link.status;
	const isOwner = Boolean(
		link.userId &&
		currentUserId &&
		String(link.userId) === String(currentUserId)
	);
	const canTrashThisLink =
		Boolean(canTrashLinks) && (isOwner || Boolean(isAdmin));
	const canPermanentlyDeleteThisLink =
		Boolean(canDeleteLinks) &&
		(isOwner || Boolean(canDeleteAnyLink) || Boolean(isAdmin));
	const canDeleteThisLink = isTrashed
		? canPermanentlyDeleteThisLink
		: canTrashThisLink || canPermanentlyDeleteThisLink;
	const canRestoreThisLink =
		Boolean(canEditLinks) && (isOwner || Boolean(isAdmin));
	const canEdit =
		Boolean(canEditLinks) &&
		(isOwner || Boolean(canEditAnyLink) || Boolean(isAdmin));
	const canViewStats =
		Boolean(canViewAnalytics) && (isOwner || Boolean(isAdmin));
	const showPerformance =
		Boolean(canViewAnalytics) &&
		(isOwner || Boolean(isAdmin)) &&
		link.clicks !== null &&
		link.clicks !== undefined;
	const { isExpired: isExpiredLink, relativeTime: expirationRelativeTime } =
		getLinkExpirationState(link);
	const statusLabel = isTrashed
		? __("Trashed")
		: isExpiredLink
			? __("Expired")
			: "active" === link.status
				? __("Active")
				: "inactive" === link.status
					? __("Inactive")
					: __("Unknown");
	const statusColorClass = isTrashed
		? "text-warning"
		: isExpiredLink
			? "text-error"
			: "active" === link.status
				? "text-success"
				: "text-text-muted";
	const statusDotClass = isTrashed
		? "bg-warning"
		: isExpiredLink
			? "bg-error"
			: "active" === link.status
				? "bg-success"
				: "bg-stroke";

	const title = getLinkDisplayTitle(link.title, __("Untitled Link"));
	const shortCode = `/${link.alias || link.shortCode || ""}`;
	const destination = sanitizeUrl(link.destinationUrl);
	const health = link.health;
	const healthStatus = health?.status;
	const isHistorical = Boolean(
		healthStatus &&
		(historicalHealth ||
			(health?.checkedAt &&
				link.updatedAt &&
				Date.parse(health.checkedAt) < Date.parse(link.updatedAt)))
	);
	const healthStatusDisplay = getHealthStatusDisplay(
		isHistorical ? undefined : healthStatus
	);
	const healthStatusLabel = isHistorical
		? __("Historical result")
		: healthStatusDisplay.label;
	const healthStatusColorClass = healthStatusDisplay.textClass;
	const healthStatusDotClass = healthStatusDisplay.dotClass;

	const checkedRelativeTime = health?.checkedAt
		? formatRelativeTime(health.checkedAt, {
				style: "compact",
				numeric: "always",
			})
		: null;

	let healthSubline = "";
	if (health && checkedRelativeTime) {
		const durationText = formatHealthDuration(health.responseTimeMs);
		if (healthStatus === "slow" && durationText) {
			healthSubline = `${durationText} · ${checkedRelativeTime}`;
		} else if (healthStatus === "http_error" && health.responseCode) {
			healthSubline = `${health.responseCode} · ${checkedRelativeTime}`;
		} else {
			healthSubline = checkedRelativeTime;
		}
	}

	return (
		<tr
			className={`links-row group ${
				selected ? "links-row-selected" : ""
			}`}
		>
			<td className="links-row-cell-select">
				<input
					type="checkbox"
					checked={selected}
					onChange={() => onSelectRow(link.id)}
					className="links-checkbox"
					aria-label={sprintf(__("Select %s"), title)}
				/>
			</td>
			<td className="links-row-cell">
				<div className="links-row-link">
					<code
						className="links-row-short-link links-short-url preserve-ltr-value"
						title={shortCode}
					>
						{shortCode}
					</code>
					<button
						type="button"
						onClick={() => onCopy(link)}
						className="links-row-link-copy"
						aria-label={
							copiedId === link.id
								? __("Copied!")
								: __("Copy short URL")
						}
						title={
							copiedId === link.id ? __("Copied!") : __("Copy")
						}
					>
						{copiedId === link.id ? (
							<Check size={14} className="text-success" />
						) : (
							<Copy size={14} />
						)}
					</button>
				</div>
			</td>
			<td className="links-row-cell">
				<div className="links-row-title" title={title}>
					{title}
				</div>
			</td>
			<td className="links-row-cell">
				<div className="links-row-destination">
					{destination ? (
						<a
							href={destination}
							target="_blank"
							rel="noopener noreferrer"
							className="links-row-destination-value preserve-ltr-value"
							title={link.destinationUrl}
						>
							{link.destinationUrl}
						</a>
					) : (
						<span
							className="links-row-destination-value preserve-ltr-value"
							title={link.destinationUrl}
						>
							{link.destinationUrl}
						</span>
					)}
					<div className="links-row-meta">
						{link.hasPassword && (
							<div key="password" className="inline-flex">
								<span className="links-row-badge links-row-badge-warning">
									<Lock size={10} />
									{__("Protected")}
								</span>
							</div>
						)}
						{link.expiresAt && (
							<span
								key="expires"
								className={`links-row-badge ${
									isExpiredLink
										? "links-row-badge-error"
										: "links-row-badge-info"
								}`}
							>
								<Clock size={10} />
								<span
									className="links-row-badge-copy"
									dir="auto"
								>
									{isExpiredLink ? (
										__("Expired")
									) : (
										<>
											{__("Expires")}{" "}
											<bdi className="links-row-badge-time">
												{expirationRelativeTime}
											</bdi>
										</>
									)}
								</span>
							</span>
						)}
					</div>
				</div>
			</td>
			<td className="links-row-cell links-row-cell-health">
				<div className="links-row-health">
					<button
						type="button"
						className="links-row-health-info"
						onClick={() => onOpenHealthModal?.(link)}
						title={__("View health details")}
						aria-label={__("View destination health details")}
					>
						{healthStatus ? (
							<>
								<span className="links-row-health-badge">
									<span
										className={`links-row-health-dot ${healthStatusDotClass}`}
									/>
									<span
										className={`font-medium ${healthStatusColorClass}`}
									>
										{healthStatusLabel}
									</span>
								</span>
								{healthSubline ? (
									<span className="links-row-health-subline">
										{healthSubline}
									</span>
								) : null}
							</>
						) : (
							<span className="links-row-health-badge text-text-muted">
								<span>— {__("Not checked")}</span>
							</span>
						)}
					</button>
					{!isTrashed && onCheckHealth && (
						<button
							type="button"
							onClick={(e) => {
								e.stopPropagation();
								onCheckHealth(link.id);
							}}
							disabled={isCheckingHealth || isAnyCheckingHealth}
							className="links-row-health-check"
							title={__("Check Now")}
							aria-label={__("Check link health now")}
						>
							<RefreshCw
								size={12}
								className={`shrink-0 ${
									isCheckingHealth
										? "animate-spin text-accent"
										: ""
								}`}
							/>
						</button>
					)}
				</div>
			</td>
			<td className="links-row-cell links-row-cell-performance">
				{showPerformance ? (
					<div className="links-row-performance">
						<div className="links-row-performance-block">
							<div className="links-row-performance-value">
								{formatNumber(link.clicks || 0)}
							</div>
							<div className="links-row-performance-label">
								{__("Clicks")}
							</div>
						</div>
						<div className="links-row-performance-divider"></div>
						<div className="links-row-performance-block">
							<div className="links-row-performance-value-accent">
								{formatNumber(link.uniqueClicks || 0)}
							</div>
							<div className="links-row-performance-label">
								{__("Visitors")}
							</div>
						</div>
					</div>
				) : (
					<div className="links-row-performance text-text-muted text-xs">
						—
					</div>
				)}
			</td>
			<td className="links-row-cell links-row-cell-created">
				{(() => {
					const isSortByModified = "updatedAt" === sortBy;
					const activeDateString = isSortByModified
						? link.updatedAt || link.createdAt
						: link.createdAt;
					const displayDateText = activeDateString
						? formatRelativeTime(new Date(activeDateString), {
								style: "compact",
								numeric: "always",
							})
						: __("Unknown");
					const createdFormatted = link.createdAt
						? formatLocalizedDateTime(link.createdAt)
						: "";
					const updatedFormatted = link.updatedAt
						? formatLocalizedDateTime(link.updatedAt)
						: "";
					const dateTooltip = [
						createdFormatted
							? sprintf(__("Created: %s"), createdFormatted)
							: "",
						updatedFormatted &&
						updatedFormatted !== createdFormatted
							? sprintf(__("Modified: %s"), updatedFormatted)
							: "",
					]
						.filter(Boolean)
						.join("\n");

					return (
						<div
							className="links-row-created"
							title={dateTooltip || undefined}
						>
							{displayDateText}
						</div>
					);
				})()}
				<div className="links-row-status">
					<span
						className={`links-row-status-dot ${statusDotClass}`}
					></span>
					<span
						className={`links-row-status-label ${statusColorClass}`}
					>
						{statusLabel}
					</span>
				</div>
			</td>
			<td className="links-row-cell links-row-cell-actions">
				<div className="links-row-actions">
					{isTrashed ? (
						<>
							{canRestoreThisLink && (
								<button
									onClick={() => onRestore?.(link)}
									className="links-row-action links-row-action-restore text-primary-600 hover:text-primary-700"
									title={__("Restore Link")}
								>
									<RotateCcw size={14} />
								</button>
							)}
							{canPermanentlyDeleteThisLink && (
								<button
									onClick={() => onDelete(link)}
									className="links-row-action links-row-action-delete text-error hover:text-error"
									title={__("Delete Permanently")}
								>
									<Trash2 size={14} />
								</button>
							)}
						</>
					) : (
						<>
							<button
								onClick={() => onQRCode(link)}
								className="links-row-action links-row-action-qr"
								title={__("QR Code")}
							>
								<QrCode size={14} />
							</button>
							{canViewStats && (
								<button
									onClick={() => onOpenStats(link)}
									className="links-row-action links-row-action-stats"
									title={__("Analytics")}
								>
									<BarChart3 size={14} />
								</button>
							)}
							{canEdit && (
								<button
									onClick={() => onEdit(link)}
									className="links-row-action links-row-action-edit"
									title={__("Edit")}
								>
									<Pencil size={14} />
								</button>
							)}
							{canDeleteThisLink && (
								<button
									onClick={() => onDelete(link)}
									className="links-row-action links-row-action-delete"
									title={
										!canTrashThisLink &&
										canPermanentlyDeleteThisLink
											? __("Delete Permanently")
											: __("Delete")
									}
								>
									<Trash2 size={14} />
								</button>
							)}
						</>
					)}
				</div>
			</td>
		</tr>
	);
}

export default LinkRow;
