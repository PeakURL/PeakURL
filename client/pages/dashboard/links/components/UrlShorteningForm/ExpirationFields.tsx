import { Calendar, Clock } from "lucide-react";

import { Input } from "@/components";
import { __ } from "@/i18n";
import { isDocumentRtl } from "@/i18n/direction";
import { getLocalDateValue } from "../../lib";

import { LicenseFeaturePanel } from "@/components/license";
import type { ExpirationFieldsProps } from "../types";

const ExpirationFields = ({
	expirationDate,
	setExpirationDate,
	expirationTime,
	setExpirationTime,
}: ExpirationFieldsProps) => {
	const direction = isDocumentRtl() ? "rtl" : "ltr";
	return (
		<div>
			<label className="links-form-section-label">
				<span
					dir={direction}
					className="links-form-section-label-content"
				>
					<Calendar className="links-form-section-label-icon" />
					{__("Expiration Date (Optional)")}
				</span>
			</label>
			<LicenseFeaturePanel feature="expiration">
				<div className="links-form-expiration-grid">
					<Input
						type="date"
						icon={Calendar}
						value={expirationDate}
						onChange={(e) => setExpirationDate(e.target.value)}
						min={getLocalDateValue()}
					/>
					<Input
						type="time"
						icon={Clock}
						value={expirationTime}
						onChange={(e) => setExpirationTime(e.target.value)}
					/>
				</div>
			</LicenseFeaturePanel>
		</div>
	);
};

export default ExpirationFields;
