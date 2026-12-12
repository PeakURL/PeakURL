import { readFileSync } from "node:fs";
import { expect, test } from "@playwright/test";

import {
	__,
	_n,
	_x,
	getLocaleDirection,
	initializeI18n,
	sprintf,
	translate,
	translatePlural,
	translateWithContext,
} from "../../client/i18n";
import { lookupTranslation, registerCatalog } from "../../client/i18n/catalogs";

function pluralHeader(locale: string): string {
	const po = readFileSync(
		new URL(
			`../../content/languages/peakurl-${locale}.po`,
			import.meta.url
		),
		"utf-8"
	);
	const header = po.match(/^"Plural-Forms: (.+)\\n"$/m)?.[1];
	if (!header) {
		throw new Error(`Missing Plural-Forms header for ${locale}`);
	}
	return header;
}

test("uses the plural indices from PeakURL's existing gettext catalogs", () => {
	const cases = [
		{
			locale: "ar",
			counts: [0, 1, 2, 3, 11, 100, 103],
			indices: [0, 1, 2, 3, 4, 5, 3],
		},
		{
			locale: "ru_RU",
			counts: [0, 1, 2, 5, 11, 21, 22],
			indices: [2, 0, 1, 2, 2, 0, 1],
		},
		{ locale: "es_ES", counts: [0, 1, 2, 1000000], indices: [2, 0, 2, 1] },
		{ locale: "ja", counts: [0, 1, 22], indices: [0, 0, 0] },
		{ locale: "ur_PK", counts: [0, 1, 22], indices: [1, 0, 1] },
	];
	const forms = ["zero", "one", "two", "three", "four", "five"];
	for (const { locale, counts, indices } of cases) {
		registerCatalog(locale, {
			"": { "plural-forms": pluralHeader(locale) },
			item: forms,
		});
		expect(
			counts.map((count) => _n("item", "items", count, locale))
		).toEqual(indices.map((index) => forms[index]));
	}
	expect(getLocaleDirection("ar")).toBe("rtl");
	expect(getLocaleDirection("ur_PK")).toBe("rtl");
	expect(getLocaleDirection("es_ES")).toBe("ltr");
});

test("falls back for malformed entries and invalid plural rules", () => {
	for (const header of [
		null,
		"nplurals=2; plural=n !=;",
		"nplurals=2; plural=globalThis.alert(n);",
		"nplurals=2; plural=99;",
	]) {
		registerCatalog("malformed", {
			"": { "plural-forms": header },
			item: ["translated item", "translated items"],
			broken: [42, null],
			string: "unusable",
			partial: ["a translation", ""],
		});
		expect(_n("item", "items", 2, "malformed")).toBe("translated items");
		expect(_n("broken", "broken items", 2, "malformed")).toBe(
			"broken items"
		);
		expect(__("string", "malformed")).toBe("string");
		expect(_n("partial", "partial items", 2, "malformed")).toBe(
			"partial items"
		);
		expect(__("constructor", "malformed")).toBe("constructor");
	}

	registerCatalog("__proto__", {
		"": { "Plural-Forms": "nplurals = 3; plural = n == 1?0:n == 2?1:2;" },
		item: { "0": "first", "1": "second", "2": "third" },
	});
	expect(
		[1, 2, 3].map((count) => _n("item", "items", count, "__proto__"))
	).toEqual(["first", "second", "third"]);
	expect(lookupTranslation("missing", "item", undefined, "items", 2)).toBe(
		"items"
	);
});

test("falls back for malformed plural syntax and invalid numeric results", () => {
	const expressions = {
		"missing closing parenthesis": "(n == 1 ? 1 : 0",
		"unmatched closing parenthesis": "n == 1 ? 1 : 0)",
		"incomplete ternary": "n == 1 ? 0",
		"ternary missing an operand": "n == 1 ? : 0",
		"invalid operator sequence": "n === 1",
		"adjacent operators": "n + * 1",
		"empty grouped operand": "n != ()",
		"missing right operand": "n !=",
		"division by zero": "n / 0",
		"modulo by zero": "n % 0",
		"expression exceeds the length limit": "0 + ".repeat(260) + "0",
		"negative result": "0 - 1",
		"out-of-range result": "2",
	};

	for (const [description, expression] of Object.entries(expressions)) {
		registerCatalog("malformed-rule", {
			"": { "plural-forms": `nplurals=2; plural=${expression};` },
			item: ["translated item", "translated items"],
		});
		expect(
			[0, 1, 2].map((count) =>
				_n("item", "items", count, "malformed-rule")
			),
			description
		).toEqual(["translated items", "translated item", "translated items"]);
	}

	registerCatalog("fractional-rule", {
		"": { "plural-forms": "nplurals=2; plural=n / 2;" },
		item: ["translated item", "translated items"],
	});
	expect(_n("item", "items", 1, "fractional-rule")).toBe("translated item");
});

test("preserves printf placeholders, array arguments and translated format types", () => {
	registerCatalog("format", {
		"%s: %d": ["%2$d — %1$s"],
	});
	expect(sprintf(__("%s: %d", "format"), "روابط", 2)).toBe("2 — روابط");
	expect(sprintf("%2$s, %1$s", ["A", "B"])).toBe("B, A");
	expect(sprintf("Hello %(name)s", { name: "Value" })).toBe("Hello Value");
	expect(sprintf("%.*f%%", 2, 12.345)).toBe("12.35%");
});

test("shares initialization and registers API-provided core and plugin domains", async () => {
	await initializeI18n(); // Server-side calls leave browser initialization available.
	const previousFetch = globalThis.fetch;
	const browser = {};
	Object.defineProperty(globalThis, "window", {
		configurable: true,
		value: browser,
	});
	let requests = 0;
	globalThis.fetch = async () => {
		requests++;
		return Response.json({
			data: {
				locale: "ar",
				htmlLang: "ar",
				textDomain: "test-core",
				i18n: {
					locale_data: {
						messages: {
							Links: ["الروابط"],
							"menu\u0004Open": ["افتح"],
						},
						"test-plugin": {
							Links: ["روابط المكوّن"],
							item: ["plugin item", "plugin items"],
						},
						"bad-plugin": ["invalid catalog"],
						"bad-plural-plugin": {
							"": {
								"plural-forms":
									"nplurals=2; plural=n == 1 ? 0;",
							},
							item: ["plugin item", "plugin items"],
						},
					},
				},
			},
		});
	};

	try {
		const first = initializeI18n();
		expect(initializeI18n()).toBe(first);
		await first;
		await initializeI18n();
		expect(requests).toBe(1);
		expect(window.__PEAKURL__).toMatchObject({
			locale: "ar",
			textDirection: "rtl",
		});
		expect(translate("Links")).toBe("الروابط");
		expect(translateWithContext("Open", "menu")).toBe("افتح");
		expect(_x("Open", "verb")).toBe("Open");
		expect(__("Links", "test-plugin")).toBe("روابط المكوّن");
		expect(translatePlural("item", "items", 2, "test-plugin")).toBe(
			"plugin items"
		);
		expect(_n("item", "items", 0)).toBe("items");
		expect(__("Links", "bad-plugin")).toBe("Links");
		expect(_n("item", "items", 1, "bad-plural-plugin")).toBe("plugin item");
		expect(_n("item", "items", 2, "bad-plural-plugin")).toBe(
			"plugin items"
		);
	} finally {
		Reflect.deleteProperty(globalThis, "window");
		globalThis.fetch = previousFetch;
	}
});
