import { useState, useCallback, useEffect, useRef } from "react";
import { Link, useMatch, useSearchParams } from "react-router";
import {
	AlertCircle,
	CheckCircle2,
	Info,
	TriangleAlert,
	X,
} from "lucide-react";

import { LicenseRegistrationDialog } from "@/components/license";
import { PEAKURL_BASENAME } from "@/constants";
import { useAdminAccess } from "@/hooks";
import { __ } from "@/i18n";
import { useGetAdminNoticesQuery } from "@/state/slices/api";
import { isDocumentRtl } from "@/i18n/direction";
import { cn } from "@/shared/formatting";
import { isRelativeUrl, sanitizeUrl } from "@/shared/links";

import type { AdminNoticeItem, NoticeActionProps, NoticeTone } from "../types";
import UpdateDetailsModal from "./UpdateDetailsModal";

const NOTICE_STYLES = {
	error: {
		containerClassName: "dashboard-notice-error",
		actionClassName: "dashboard-notice-action-error",
		icon: AlertCircle,
	},
	warning: {
		containerClassName: "dashboard-notice-warning",
		actionClassName: "dashboard-notice-action-warning",
		icon: TriangleAlert,
	},
	success: {
		containerClassName: "dashboard-notice-success",
		actionClassName: "dashboard-notice-action-success",
		icon: CheckCircle2,
	},
	info: {
		containerClassName: "dashboard-notice-info",
		actionClassName: "dashboard-notice-action-info",
		icon: Info,
	},
};

function isNoticeTone(value: unknown): value is NoticeTone {
	return (
		value === "error" ||
		value === "warning" ||
		value === "success" ||
		value === "info"
	);
}

function NoticeAction({ action, actionClassName }: NoticeActionProps) {
	const url = sanitizeUrl(action?.url);

	if (!action?.label || !url) {
		return null;
	}

	const actionClasses = cn("dashboard-notice-action", actionClassName);

	if (isRelativeUrl(url)) {
		return (
			<Link to={url} className={actionClasses}>
				{action.label}
			</Link>
		);
	}

	return (
		<a
			href={url}
			className={actionClasses}
			target="_blank"
			rel="noopener noreferrer"
		>
			{action.label}
		</a>
	);
}

export const AdminNotices = () => {
	const [updateModalOpen, setUpdateModalOpen] = useState(false);
	const isRtl = isDocumentRtl();
	const direction = isRtl ? "rtl" : "ltr";
	const { data } = useGetAdminNoticesQuery(undefined);
	const items = data?.data?.items;
	const overview = useMatch("/dashboard");
	const [searchParams, setSearchParams] = useSearchParams();
	const [firstRun, setFirstRun] = useState(
		() => searchParams.get("welcome") === "license"
	);

	const { user, isAdmin } = useAdminAccess();
	const invitation = items?.find((notice) =>
		notice.id?.startsWith("license_registration")
	);
	const [dismissed, setDismissed] = useState<string[]>([]);
	const noticeKeyFor = (id?: string | null) =>
		`peakurl_notice:${PEAKURL_BASENAME}:${user?.id}:${id}`;
	function isDismissed(id?: string | null) {
		const key = noticeKeyFor(id);
		if (dismissed.includes(key)) return true;
		try {
			return localStorage.getItem(key) === "1";
		} catch {
			return false;
		}
	}
	const showInvitation =
		overview && isAdmin && invitation && !isDismissed(invitation.id);
	const showFirstRun = Boolean(
		firstRun && showInvitation && invitation?.id === "license_registration"
	);
	const notices = (items ?? []).filter((notice) =>
		notice === invitation
			? showInvitation && !showFirstRun
			: !notice.dismissible || !isDismissed(notice.id)
	);
	useEffect(() => {
		if (!items || searchParams.get("welcome") !== "license") return;
		const params = new URLSearchParams(searchParams);
		params.delete("welcome");
		setSearchParams(params, { replace: true });
	}, [items, searchParams, setSearchParams]);

	function dismissNotice(id?: string | null) {
		if (id === invitation?.id) setFirstRun(false);
		const dismissalKey = noticeKeyFor(id);
		setDismissed((keys) => [...keys, dismissalKey]);
		try {
			localStorage.setItem(dismissalKey, "1");
		} catch {
			// In private browsing the choice lasts for the current dashboard session.
		}
	}

	const handleNoticeClick = useCallback(
		(e: React.MouseEvent<HTMLDivElement>) => {
			const target = e.target as HTMLElement;
			// Handle legacy <a> tags from older translations or cached responses
			const anchor = target.closest("a");
			if (
				anchor &&
				anchor.href &&
				anchor.href.includes("peakurl.org/release-notes")
			) {
				e.preventDefault();
				setUpdateModalOpen(true);
				return;
			}

			// Handle the new <button> element
			const button = target.closest("button.js-update-details-trigger");
			if (button) {
				e.preventDefault();
				setUpdateModalOpen(true);
			}
		},
		[]
	);

	const noticesRef = useRef<HTMLDivElement | null>(null);

	useEffect(() => {
		const element = noticesRef.current;
		if (!element) {
			document.documentElement.style.setProperty(
				"--admin-notices-height",
				"0px"
			);
			return;
		}

		const updateHeight = () => {
			const rect = element.getBoundingClientRect();
			document.documentElement.style.setProperty(
				"--admin-notices-height",
				`${rect.height}px`
			);
		};

		updateHeight();

		const observer = new ResizeObserver(updateHeight);
		observer.observe(element);

		return () => {
			observer.disconnect();
			document.documentElement.style.setProperty(
				"--admin-notices-height",
				"0px"
			);
		};
	}, [items, showInvitation, showFirstRun]);

	if (!notices.length && !showFirstRun) {
		return null;
	}

	return (
		<>
			{notices.length > 0 && (
				<div ref={noticesRef} className="dashboard-notices">
					{notices.map((notice: AdminNoticeItem, index: number) => {
						const toneKey = isNoticeTone(notice?.type)
							? notice.type
							: "info";
						const tone = NOTICE_STYLES[toneKey];
						const Icon = tone.icon;

						const noticeKey = notice?.id ?? `notice-${index}`;

						return (
							<div
								key={noticeKey}
								className={cn(
									"dashboard-notice",
									tone.containerClassName
								)}
							>
								<div
									dir={direction}
									className="dashboard-notice-layout"
								>
									<div className="dashboard-notice-content">
										<div className="dashboard-notice-icon">
											<Icon size={18} />
										</div>
										<div
											role="presentation"
											className="dashboard-notice-copy"
											onClick={handleNoticeClick}
											onKeyDown={(event) => {
												if (
													"Enter" === event.key ||
													" " === event.key
												) {
													const target =
														event.target as HTMLElement;
													const anchor =
														target.closest("a");
													const isReleaseNotesAnchor =
														anchor &&
														anchor.href &&
														anchor.href.includes(
															"peakurl.org/release-notes"
														);
													if (
														isReleaseNotesAnchor ||
														target.closest(
															"button.js-update-details-trigger"
														)
													) {
														event.preventDefault();
														setUpdateModalOpen(
															true
														);
													}
												}
											}}
										>
											{notice?.title ? (
												<p className="dashboard-notice-title">
													{notice.title}
												</p>
											) : null}
											{notice?.message ? (
												<div
													className="dashboard-notice-message"
													dangerouslySetInnerHTML={{
														__html: notice.message,
													}}
												/>
											) : null}
										</div>
									</div>

									<div className="dashboard-notice-actions">
										<NoticeAction
											action={notice?.action}
											actionClassName={
												tone.actionClassName
											}
										/>
										{notice.dismissible && notice.id && (
											<button
												type="button"
												className="dashboard-notice-dismiss"
												aria-label={__(
													"Dismiss notice"
												)}
												onClick={() =>
													dismissNotice(notice.id)
												}
											>
												<X
													size={16}
													aria-hidden="true"
												/>
											</button>
										)}
									</div>
								</div>
							</div>
						);
					})}
				</div>
			)}

			<LicenseRegistrationDialog
				open={showFirstRun}
				onClose={() => dismissNotice(invitation?.id)}
				firstRun
			/>
			<UpdateDetailsModal
				open={updateModalOpen}
				setOpen={setUpdateModalOpen}
			/>
		</>
	);
};

export default AdminNotices;
