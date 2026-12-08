import compilePluralForm from "@tannin/plural-forms";
import Tannin from "tannin";
import type { TanninLocaleDomain } from "tannin";

const catalogs = new Tannin(Object.create(null));
catalogs.pluralForms = Object.create(null);

// Bound work when compiling a header supplied by a plugin.
const MAX_PLURAL_EXPRESSION_LENGTH = 1024;
const defaultPluralIndex = (count: number) => (count === 1 ? 0 : 1);

// Tannin's tokenizer can accept malformed expressions and return an index.
const pluralOperand = /(?:[(!]\s*)*(?:n|\d+)(?:\s*\))*/.source;
const pluralOperator = /(?:\|\||&&|==|!=|[<>]=?|[-+*/%?:])/.source;
const pluralExpressionPattern = new RegExp(
	`^${pluralOperand}(?:\\s*${pluralOperator}\\s*${pluralOperand})*$`
);

export function isCatalogRecord(
	value: unknown
): value is Record<string, unknown> {
	return typeof value === "object" && value !== null && !Array.isArray(value);
}

function hasBalancedPluralDelimiters(expression: string): boolean {
	const openDelimiters: string[] = [];
	for (const delimiter of expression.match(/[()?:]/g) ?? []) {
		if (delimiter === "(" || delimiter === "?") {
			openDelimiters.push(delimiter);
		} else if (openDelimiters.pop() !== (delimiter === ")" ? "(" : "?")) {
			return false;
		}
	}
	return openDelimiters.length === 0;
}

function getPluralIndex(metadata: unknown): (count: number) => number {
	if (!isCatalogRecord(metadata)) {
		return defaultPluralIndex;
	}

	const header =
		metadata["Plural-Forms"] ??
		metadata["plural-forms"] ??
		metadata.plural_forms;
	if (typeof header !== "string") {
		return defaultPluralIndex;
	}

	const forms = /(?:^|;)\s*nplurals\s*=\s*(\d+)\s*(?:;|$)/.exec(header);
	const expression = /(?:^|;)\s*plural\s*=\s*([^;]+)/
		.exec(header)?.[1]
		?.trim();
	const formCount = Number(forms?.[1]);
	if (
		!expression ||
		expression.length > MAX_PLURAL_EXPRESSION_LENGTH ||
		!Number.isSafeInteger(formCount) ||
		formCount < 1 ||
		!pluralExpressionPattern.test(expression) ||
		!hasBalancedPluralDelimiters(expression)
	) {
		return defaultPluralIndex;
	}

	let evaluate: (count: number) => number;
	try {
		// Tannin's tokenizer expects a character after a ternary separator.
		evaluate = compilePluralForm(expression.replace(/:\s*/g, ": ")) as (
			count: number
		) => number;
	} catch {
		return defaultPluralIndex;
	}

	return (count) => {
		try {
			const index = evaluate(count);
			return Number.isInteger(index) && index >= 0 && index < formCount
				? index
				: defaultPluralIndex(count);
		} catch {
			return defaultPluralIndex(count);
		}
	};
}

export function registerCatalog(
	domain: string,
	messages: Record<string, unknown>
): void {
	// Tannin's declaration models translations as pairs, but its lookup supports
	// any number of forms, including the six forms in PeakURL's Arabic catalog.
	const entries = Object.create(null) as TanninLocaleDomain;
	for (const [key, entry] of Object.entries(messages)) {
		if (Array.isArray(entry)) {
			entries[key] = entry as [string, string];
		} else if (isCatalogRecord(entry)) {
			entries[key] = Object.assign(Object.create(null), entry);
		}
	}
	entries[""] = { plural_forms: getPluralIndex(messages[""]) };
	catalogs.data[domain] = entries;
	delete catalogs.pluralForms[domain];
}

export function lookupTranslation(
	domain: string,
	text: string,
	context?: string,
	plural?: string,
	count?: number
): string {
	if (text === "") {
		return text;
	}

	if (!Object.hasOwn(catalogs.data, domain)) {
		return count !== undefined && count !== 1 ? (plural ?? text) : text;
	}

	const translation = catalogs.dcnpgettext(
		domain,
		context,
		text,
		plural,
		count
	);
	if (typeof translation === "string") {
		return translation;
	}

	return count !== undefined && catalogs.getPluralForm(domain, count) !== 0
		? (plural ?? text)
		: text;
}
