import { useLayoutEffect, useRef, type RefObject } from "react";
import { gsap } from "gsap";

const motionQuery =
	"(min-width: 1024px) and (prefers-reduced-motion: no-preference)";

const labelSelector =
	".dashboard-sidebar-link-label, .dashboard-sidebar-section-label";

function snapshot(sidebar: HTMLElement) {
	const style = getComputedStyle(sidebar);
	const value = (property: string) =>
		Number(style.getPropertyValue(property));
	return {
		sidebar,
		rail: value("--sidebar-rail"),
		groups: value("--sidebar-groups"),
		brand: value("--sidebar-brand"),
		wordmark: value("--sidebar-wordmark"),
		headings: value("--sidebar-headings"),
		badges: value("--sidebar-badges"),
		dots: value("--sidebar-dots"),
		labels: Array.from(
			sidebar.querySelectorAll<HTMLElement>(labelSelector),
			(node) => ({
				node,
				visibility: Number(
					getComputedStyle(node).getPropertyValue("--sidebar-label")
				),
			})
		),
		submenus: Array.from(
			sidebar.querySelectorAll<HTMLElement>(
				".dashboard-sidebar-submenu-slot"
			),
			(node) => ({
				node,
				height: node.getBoundingClientRect().height,
			})
		),
	};
}

/** Capture the visible frame before React changes the desktop navigation layout. */
export function useSidebarCollapseMotion(
	trackRef: RefObject<HTMLDivElement | null>,
	collapsed: boolean,
	indicatorPosition: RefObject<(() => void) | null>
) {
	const previous = useRef<ReturnType<typeof snapshot> | null>(null);

	useLayoutEffect(() => {
		const from = previous.current;
		previous.current = null;
		if (!from) return;
		const { sidebar } = from;
		const media = window.matchMedia(motionQuery);
		if (!media.matches) return;

		const open = collapsed ? 0 : 1;
		const folding = from.submenus
			.map(({ node, height }) => ({
				node,
				height,
				targetHeight: node.getBoundingClientRect().height,
			}))
			.filter(({ height, targetHeight }) => height !== targetHeight);
		let frame: number;
		const context = gsap.context((ctx) => {
			// The indicator owns its position after the rail timeline is reverted.
			const syncIndicator = () => indicatorPosition.current?.();
			const tl = gsap.timeline({
				paused: true,
				onComplete: () => ctx.revert(),
				onUpdate: () => ctx.ignore(syncIndicator),
				defaults: { ease: "power2.inOut" },
			});
			const phase = (
				property: string,
				start: number,
				end: number,
				duration: number,
				at = 0,
				ease = "power2.inOut"
			) => {
				tl.fromTo(
					sidebar,
					{ [property]: start },
					{ [property]: end, duration, ease },
					at
				);
			};
			phase("--sidebar-rail", from.rail, open, 0.36);
			phase("--sidebar-groups", from.groups, open, 0.34);
			phase(
				"--sidebar-brand",
				from.brand,
				open,
				collapsed ? 0.26 : 0.27,
				collapsed ? 0 : 0.09
			);
			phase(
				"--sidebar-wordmark",
				from.wordmark,
				open,
				collapsed ? 0.12 : 0.18,
				collapsed ? 0 : 0.18,
				"power2.out"
			);
			phase(
				"--sidebar-headings",
				from.headings,
				open,
				collapsed ? 0.12 : 0.2,
				collapsed ? 0 : 0.14,
				"power2.out"
			);
			phase(
				"--sidebar-badges",
				from.badges,
				open,
				collapsed ? 0.11 : 0.17,
				collapsed ? 0 : 0.19,
				"power2.out"
			);
			phase(
				"--sidebar-dots",
				from.dots,
				1 - open,
				collapsed ? 0.16 : 0.09,
				collapsed ? 0.2 : 0,
				"power2.out"
			);
			from.labels.forEach(({ node, visibility }, index) => {
				tl.fromTo(
					node,
					{ "--sidebar-label": visibility },
					{
						"--sidebar-label": open,
						duration: collapsed ? 0.14 : 0.22,
						ease: "power2.out",
					},
					collapsed ? 0 : 0.12 + 0.01 * index
				);
			});
			for (const { node, height, targetHeight } of folding) {
				node.setAttribute("data-sidebar-folding", "");
				tl.fromTo(
					node,
					{ height },
					{ height: targetHeight, duration: 0.36 },
					0
				);
			}
			frame = requestAnimationFrame(() => tl.play(0));
			return () => {
				for (const { node } of folding)
					node.removeAttribute("data-sidebar-folding");
			};
		}, sidebar);
		const finish = () => {
			cancelAnimationFrame(frame);
			context.revert();
		};
		media.addEventListener("change", finish, { once: true });
		return () => {
			media.removeEventListener("change", finish);
			finish();
		};
	}, [collapsed, indicatorPosition]);

	return () => {
		const sidebar =
			trackRef.current?.closest<HTMLElement>(".dashboard-sidebar");
		previous.current =
			sidebar && window.matchMedia(motionQuery).matches
				? snapshot(sidebar)
				: null;
	};
}
