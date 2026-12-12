import { API_ROUTES, getApiRequestUrl } from "@/api";
import {
	getPeakURLData,
	toPeakURLData,
	updatePeakURLData,
	type PeakURLData,
} from "@/data";
import { applyDocumentFavicon, setDocumentLocale } from "@/shared/browser";

import {
	isCatalogRecord,
	lookupTranslation,
	registerCatalog,
} from "./catalogs";
import { getLocaleDirection } from "./direction";
import type { LocalizedText } from "./format";

const DEFAULT_TEXT_DOMAIN = "peakurl";
const DEFAULT_LOCALE = "en_US";
let initialized = false;
let initializationPromise: Promise<void> | null = null;

/**
 * Default translation domain used across the dashboard UI.
 */
export let TEXT_DOMAIN = getPeakURLData().textDomain || DEFAULT_TEXT_DOMAIN;

/**
 * Fetches the dashboard translation payload from the dashboard API.
 */
async function fetchPeakURLData(): Promise<PeakURLData | null> {
	try {
		const response = await fetch(getApiRequestUrl(API_ROUTES.system.i18n), {
			credentials: "include",
			headers: {
				Accept: "application/json",
			},
		});

		if (!response.ok) {
			return null;
		}

		return toPeakURLData(await response.json());
	} catch {
		return null;
	}
}

/**
 * Initializes the client-side translations before the app renders.
 */
export function initializeI18n(): Promise<void> {
	if ("undefined" === typeof window) {
		return Promise.resolve();
	}

	if (initialized) {
		return Promise.resolve();
	}

	if (initializationPromise) {
		return initializationPromise;
	}

	initializationPromise = (async () => {
		const currentData = getPeakURLData();
		const fetchedData = isCatalogRecord(currentData.i18n?.locale_data)
			? null
			: await fetchPeakURLData();
		const data = {
			...currentData,
			...(fetchedData || {}),
			favicon:
				undefined !== fetchedData?.favicon
					? fetchedData.favicon
					: currentData.favicon,
			i18n: fetchedData?.i18n || currentData.i18n,
		};
		const localeData = data.i18n?.locale_data;
		const domain = data.textDomain || TEXT_DOMAIN;
		const locale = data.locale || DEFAULT_LOCALE;
		const textDirection = data.textDirection || getLocaleDirection(locale);

		TEXT_DOMAIN = domain;
		if (isCatalogRecord(localeData?.messages)) {
			registerCatalog(domain, localeData.messages);
		}

		// Register all domain catalogs provided by active plugins in locale_data
		if (isCatalogRecord(localeData)) {
			for (const [domainKey, messages] of Object.entries(localeData)) {
				if (
					domainKey !== "messages" &&
					domainKey !== domain &&
					isCatalogRecord(messages)
				) {
					registerCatalog(domainKey, messages);
				}
			}
		}

		const nextData = updatePeakURLData({
			...data,
			locale,
			textDomain: domain,
			textDirection: setDocumentLocale(
				locale,
				data.htmlLang,
				textDirection
			),
		});

		applyDocumentFavicon(nextData.favicon);
		initialized = true;
	})().finally(() => {
		initializationPromise = null;
	});

	return initializationPromise;
}

/**
 * Translation helpers bound to PeakURL's active text domain by default,
 * with support for independent plugin text domains.
 */
export const translate = <Text extends string>(
	text: Text,
	domain: string = TEXT_DOMAIN
): LocalizedText<Text> =>
	lookupTranslation(domain, text) as LocalizedText<Text>;
export const translateWithContext = <Text extends string>(
	text: Text,
	context: string,
	domain: string = TEXT_DOMAIN
): LocalizedText<Text> =>
	lookupTranslation(domain, text, context) as LocalizedText<Text>;
export const translatePlural = <Single extends string, Plural extends string>(
	single: Single,
	plural: Plural,
	count: number,
	domain: string = TEXT_DOMAIN
): LocalizedText<Single | Plural> =>
	lookupTranslation(
		domain,
		single,
		undefined,
		plural,
		count
	) as LocalizedText<Single | Plural>;

export { translate as __, translatePlural as _n, translateWithContext as _x };
export { sprintf } from "./format";

export {
	getBaseLocale,
	getDocumentDirection,
	getFieldDirection,
	getLocaleDirection,
	isDocumentRtl,
	isRtlLocale,
	normalizeLocale,
} from "./direction";
export { getInstalledLanguageLabel } from "./languages";
export type * from "./types";
