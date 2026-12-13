import {
	BookOpen,
	FileWarning,
	RotateCw,
	Sparkles,
	TextAlignJustify,
} from "lucide-react";
import { Modal } from "@/components";
import { getPeakURLData } from "@/data";
import { __, sprintf } from "@/i18n";
import { formatRelativeTime } from "@/shared/dates";
import { useGetReleaseNotesQuery } from "@/state/slices/api/system";

export interface UpdateDetailsModalProps {
	open: boolean;
	setOpen: (open: boolean) => void;
}

function UpdateDetailsModal({ open, setOpen }: UpdateDetailsModalProps) {
	const { version: currentVersion } = getPeakURLData();
	const {
		data: releaseNotesData,
		isFetching,
		isError,
		refetch,
	} = useGetReleaseNotesQuery(undefined, {
		skip: !open,
	});
	const releases = releaseNotesData?.data?.releases ?? [];

	return (
		<Modal
			isOpen={open}
			onClose={() => setOpen(false)}
			title={__("Update Details")}
			size="md"
		>
			<div className="update-details-modal">
				{isFetching ? (
					<div className="update-details-modal-loading" role="status">
						<div className="update-details-modal-spinner" />
					</div>
				) : isError ? (
					<div className="update-details-modal-state" role="alert">
						<FileWarning size={24} aria-hidden="true" />
						<p>{__("Release notes could not be loaded.")}</p>
						<button
							type="button"
							className="update-details-modal-retry"
							onClick={() => void refetch()}
						>
							<RotateCw size={14} aria-hidden="true" />
							{__("Try again")}
						</button>
					</div>
				) : releases.length === 0 ? (
					<div className="update-details-modal-state">
						<p>{__("Release notes are not available yet.")}</p>
					</div>
				) : (
					<div className="update-details-modal-list">
						{releases.map((releaseNote) => (
							<article
								key={releaseNote.version}
								className="update-details-modal-release"
							>
								<div>
									<div className="update-details-modal-meta">
										<Sparkles
											className="update-details-modal-meta-icon"
											aria-hidden="true"
										/>
										<span>
											{__("Version")}{" "}
											{releaseNote.version}
										</span>
										{releaseNote.version ===
											currentVersion && (
											<span className="update-details-modal-badge">
												{__("Installed")}
											</span>
										)}
										{releaseNote.releaseDate && (
											<>
												<span className="update-details-modal-meta-separator">
													•
												</span>
												<span className="update-details-modal-meta-date">
													{sprintf(
														__("Released %s"),
														formatRelativeTime(
															releaseNote.releaseDate
														)
													)}
												</span>
											</>
										)}
									</div>
									<h3 className="update-details-modal-title">
										{releaseNote.title}
									</h3>
									<p className="update-details-modal-summary">
										{releaseNote.summary}
									</p>
								</div>

								{Array.isArray(releaseNote.highlights) &&
									releaseNote.highlights.length > 0 && (
										<div className="update-details-modal-highlights">
											{releaseNote.highlights.map(
												(
													highlight: string,
													idx: number
												) => (
													<div
														key={idx}
														className="update-details-modal-highlight-item"
													>
														<span className="update-details-modal-highlight-bullet">
															•
														</span>
														<span className="update-details-modal-highlight-text">
															{highlight}
														</span>
													</div>
												)
											)}
										</div>
									)}
							</article>
						))}
					</div>
				)}

				<div className="update-details-modal-footer">
					<a
						href="https://go.peakurl.org/release-notes"
						target="_blank"
						rel="noopener noreferrer"
						className="update-details-modal-footer-link update-details-modal-footer-link-primary"
					>
						<BookOpen className="update-details-modal-footer-link-icon" />
						{__("For all release notes see the main page")}
					</a>
					<a
						href="https://go.peakurl.org/release-notes.txt"
						target="_blank"
						rel="noopener noreferrer"
						className="update-details-modal-footer-link update-details-modal-footer-link-secondary"
					>
						<TextAlignJustify className="update-details-modal-footer-link-icon" />
						{__("Plain text format")}
					</a>
				</div>
			</div>
		</Modal>
	);
}

export default UpdateDetailsModal;
