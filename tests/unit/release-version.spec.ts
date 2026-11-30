import { readFileSync } from "node:fs";
import { expect, test } from "@playwright/test";

test("release readme version badge and generator match the canonical version", () => {
	const version = readFileSync(
		new URL("../../.version", import.meta.url),
		"utf8"
	).trim();
	const readme = readFileSync(
		new URL("../../readme.html", import.meta.url),
		"utf8"
	);
	expect(readme.match(/class="version-badge">v([^<]+)</)?.[1]).toBe(version);
	expect(
		readme.match(/name="generator" content="PeakURL ([^"]+)"/)?.[1]
	).toBe(version);
});
