import { ArrowUpRight } from "lucide-react";
import { Logo, Wordmark } from "@/components";
import { getPeakURLData } from "@/data";
import { __ } from "@/i18n";
import { getBrandTagline } from "@/shared/branding";

export function AboutHeader() {
	const { version } = getPeakURLData();
	return (
		<header className="about-header">
			<div className="about-identity">
				<Logo size="xl" showName={false} loop />
				<div className="about-identity-copy">
					<h1>
						<Wordmark className="about-wordmark" />
						<span className="sr-only">PeakURL</span>
					</h1>
					<p>
						<span>{__("Community Edition")}</span>
						{" · "}
						<span>{getBrandTagline()}</span>
					</p>
					<span className="about-version">
						{__("Version")} <bdi>{version}</bdi>
					</span>
				</div>
				<a
					href="https://peakurl.org"
					target="_blank"
					rel="noopener noreferrer"
					className="about-website"
				>
					peakurl.org <ArrowUpRight size={15} aria-hidden="true" />
				</a>
			</div>
		</header>
	);
}
