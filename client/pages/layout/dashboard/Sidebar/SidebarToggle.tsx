import { useRef } from "react";
import { useGSAP } from "@gsap/react";
import { gsap } from "gsap";
import {
	PanelLeftClose,
	PanelLeftOpen,
	PanelRightClose,
	PanelRightOpen,
} from "lucide-react";

import { __ } from "@/i18n";

gsap.registerPlugin(useGSAP);

interface SidebarToggleProps {
	collapsed: boolean;
	isRtl: boolean;
	onToggle: () => void;
}

export function SidebarToggle({
	collapsed,
	isRtl,
	onToggle,
}: SidebarToggleProps) {
	const buttonRef = useRef<HTMLButtonElement>(null);
	const transition = useRef<gsap.core.Timeline | null>(null);
	const label = collapsed ? __("Expand sidebar") : __("Collapse sidebar");
	const CloseIcon = isRtl ? PanelRightClose : PanelLeftClose;
	const OpenIcon = isRtl ? PanelRightOpen : PanelLeftOpen;

	useGSAP(
		() => {
			const button = buttonRef.current;
			if (!button) return;

			const motion = gsap.matchMedia();
			motion.add("(prefers-reduced-motion: no-preference)", () => {
				const [closeIcon, openIcon] = button.querySelectorAll("svg");
				if (!closeIcon || !openIcon) return;

				const timeline = gsap.timeline({
					paused: true,
					defaults: { duration: 0.22, ease: "power2.inOut" },
				});
				timeline
					.fromTo(closeIcon, { opacity: 1 }, { opacity: 0 }, 0)
					.fromTo(openIcon, { opacity: 0 }, { opacity: 1 }, 0);
				timeline.progress(
					button.getAttribute("aria-expanded") === "true" ? 0 : 1
				);
				transition.current = timeline;
				return () => {
					transition.current = null;
				};
			});

			return () => motion.revert();
		},
		{ scope: buttonRef, dependencies: [isRtl], revertOnUpdate: true }
	);

	useGSAP(() => {
		if (collapsed) transition.current?.play();
		else transition.current?.reverse();
	}, [collapsed]);

	return (
		<button
			ref={buttonRef}
			type="button"
			onClick={onToggle}
			className="dashboard-sidebar-collapse-button"
			aria-expanded={!collapsed}
			title={label}
			aria-label={label}
		>
			<CloseIcon size={17} strokeWidth={1.9} aria-hidden="true" />
			<OpenIcon size={17} strokeWidth={1.9} aria-hidden="true" />
		</button>
	);
}
