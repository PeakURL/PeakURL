import { __ } from "@/i18n";

export type LicenseFeature =
	| "users"
	| "roles"
	| "health"
	| "import"
	| "api"
	| "webhooks"
	| "mcp"
	| "plugins"
	| "qr"
	| "expiration"
	| "restore";

export function getLicenseFeatureCopy(feature: LicenseFeature) {
	const copy = {
		users: [
			__("Unlock user management"),
			__("Register for free to add and manage additional user accounts."),
		],
		roles: [
			__("Unlock role management"),
			__(
				"Register for free to create roles and grant additional permissions."
			),
		],
		health: [
			__("Unlock link health monitoring"),
			__(
				"Register for free to check destinations and monitor your links on a schedule."
			),
		],
		import: [
			__("Unlock bulk imports"),
			__("Register for free to import multiple links at once."),
		],
		api: [
			__("Unlock API access"),
			__("Register for free to use the REST API and create API keys."),
		],
		webhooks: [
			__("Unlock webhooks"),
			__(
				"Register for free to send PeakURL events to webhook destinations."
			),
		],
		mcp: [
			__("Unlock MCP connections"),
			__("Register for free to use MCP and authorize clients."),
		],
		plugins: [
			__("Unlock plugin installation"),
			__(
				"Register for free to install new plugins from the official directory."
			),
		],
		qr: [
			__("Unlock QR codes"),
			__(
				"Register for free to generate, copy, and download QR codes for your short links."
			),
		],
		expiration: [
			__("Unlock link expiration"),
			__("Register for free to control when your short links expire."),
		],
		restore: [
			__("Unlock link restoration"),
			__("Register for free to restore previously deleted short links."),
		],
	};
	return copy[feature];
}
