import { LicenseFeaturePanel } from "@/components/license";
import { useGetLicenseQuery } from "@/state/slices/api";
import {
	Input,
	ReadOnlyValueBlock,
	Select,
	type SelectOption,
} from "@/components";
import { __ } from "@/i18n";
import { getLocalDateTimeValue } from "../../../lib";

import type { LinkStatus } from "../../types";

interface LinkDetailsTabProps {
	shortUrl: string;
	destinationUrl: string;
	setDestinationUrl: (value: string) => void;
	title: string;
	setTitle: (value: string) => void;
	expiresAt: string;
	setExpiresAt: (value: string) => void;
	status: LinkStatus;
	setStatus: (value: LinkStatus) => void;
	statusOptions: SelectOption<LinkStatus>[];
}

function LinkDetailsTab({
	shortUrl,
	destinationUrl,
	setDestinationUrl,
	title,
	setTitle,
	expiresAt,
	setExpiresAt,
	status,
	setStatus,
	statusOptions,
}: LinkDetailsTabProps) {
	const { data } = useGetLicenseQuery();
	return (
		<>
			<div className="links-edit-drawer-readonly-grid">
				<div className="links-edit-drawer-readonly-item">
					<span className="links-edit-drawer-readonly-label">
						{__("Short URL")}
					</span>
					<ReadOnlyValueBlock
						value={shortUrl}
						className="links-edit-drawer-readonly-value"
						valueClassName="links-short-url"
					/>
				</div>
			</div>
			<Input
				label={__("Destination URL")}
				type="url"
				value={destinationUrl}
				onChange={(event) => setDestinationUrl(event.target.value)}
				placeholder={__("https://example.com")}
				autoCapitalize="off"
				spellCheck={false}
				required
				className="form-control-compact"
			/>
			<Input
				label={__("Title (Optional)")}
				type="text"
				value={title}
				onChange={(event) => setTitle(event.target.value)}
				placeholder={__("Enter a title for this link")}
				className="form-control-compact"
			/>
			<div className="links-edit-drawer-field-grid">
				<div>
					<label className="links-modal-field-label">
						{__("Expiration Date (Optional)")}
					</label>
					<LicenseFeaturePanel feature="expiration">
						<Input
							type="datetime-local"
							value={expiresAt}
							onChange={(event) =>
								setExpiresAt(event.target.value)
							}
							min={getLocalDateTimeValue()}
							step="60"
							className="form-control-compact"
						/>
					</LicenseFeaturePanel>
					{data?.data?.registered === false && expiresAt && (
						<p className="mt-2">{expiresAt.replace("T", " ")}</p>
					)}
				</div>
				<div>
					<label className="links-modal-field-label">
						{__("Status")}
					</label>
					<Select
						value={status}
						onChange={setStatus}
						options={statusOptions}
						ariaLabel={__("Link status")}
						buttonClassName="form-control-compact"
					/>
				</div>
			</div>
		</>
	);
}

export default LinkDetailsTab;
