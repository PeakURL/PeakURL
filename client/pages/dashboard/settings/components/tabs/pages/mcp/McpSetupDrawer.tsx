import { useState } from "react";
import { DialogBackdrop, DialogPanel, DialogTitle } from "@headlessui/react";
import { AlertCircle, Check, Copy, X } from "lucide-react";

import { LicenseRegistrationPrompt } from "@/components/license";
import { DrawerDialog, Button } from "@/components";
import { useTemporaryState } from "@/hooks";
import { __ } from "@/i18n";
import { isDocumentRtl } from "@/i18n/direction";
import { copyToClipboard as writeToClipboard } from "@/shared/browser";
import { cn } from "@/shared/formatting";

interface McpSetupDrawerProps {
	isOpen: boolean;
	onClose: () => void;
	endpoint: string;
	isHttps: boolean;
	registrationRequired: boolean;
}

type GuideTab = "claude" | "chatgpt" | "gemini" | "custom";

export function McpSetupDrawer({
	isOpen,
	onClose,
	endpoint,
	isHttps,
	registrationRequired,
}: McpSetupDrawerProps) {
	const isRtl = isDocumentRtl();
	const [activeTab, setActiveTab] = useState<GuideTab>("claude");
	const [copiedKey, setCopiedKey] = useTemporaryState<string | null>(null);

	const handleCopy = async (key: string, text: string) => {
		try {
			await writeToClipboard(text);
			setCopiedKey(key, 2000);
		} catch {
			// Clipboard fallback handled by writeToClipboard.
		}
	};

	const tabs = {
		claude: __("Claude"),
		chatgpt: __("ChatGPT"),
		gemini: __("Gemini"),
		custom: __("Other clients"),
	};

	return (
		<DrawerDialog open={isOpen} onClose={onClose}>
			<DialogBackdrop transition className="dialog-backdrop" />

			<div className="fixed inset-0 overflow-hidden">
				<div className="absolute inset-0 overflow-hidden">
					<div
						className={cn(
							"mcp-drawer-layout",
							isRtl
								? "mcp-drawer-layout-rtl"
								: "mcp-drawer-layout-ltr"
						)}
					>
						<DialogPanel
							transition
							className={cn(
								"drawer-panel drawer-transition mcp-setup-drawer-panel",
								isRtl
									? "data-closed:-translate-x-full"
									: "data-closed:translate-x-full"
							)}
						>
							{/* Drawer Header */}
							<div className="drawer-header">
								<div className="drawer-heading-group">
									<div className="min-w-0 flex-1">
										<DialogTitle
											as="h3"
											className="drawer-title"
										>
											{__("PeakURL MCP Server Setup")}
										</DialogTitle>
										<p className="drawer-subtitle">
											{__(
												"Connect AI clients and development tools."
											)}
										</p>
									</div>
								</div>
								<button
									type="button"
									onClick={onClose}
									className="drawer-icon-button"
									aria-label={__("Close panel")}
								>
									<X className="h-4 w-4" />
								</button>
							</div>

							{/* Drawer Content */}
							<div className="drawer-content p-4 sm:p-6 space-y-5">
								{registrationRequired && (
									<LicenseRegistrationPrompt feature="mcp" />
								)}
								{!isHttps && (
									<div className="mcp-guide-banner mcp-guide-banner-warning">
										<AlertCircle
											size={16}
											className="shrink-0"
										/>
										<div className="text-xs">
											<strong>
												{__(
													"HTTP Connection Detected:"
												)}
											</strong>{" "}
											{__(
												"Local development works over plain HTTP. For production deployments and OAuth 2.0 PKCE integrations (such as ChatGPT), your PeakURL domain must use HTTPS."
											)}
										</div>
									</div>
								)}

								<div className="mcp-guide-nav">
									{(Object.keys(tabs) as GuideTab[]).map(
										(tab) => (
											<button
												type="button"
												key={tab}
												aria-pressed={activeTab === tab}
												onClick={() =>
													setActiveTab(tab)
												}
												className={cn(
													"mcp-guide-nav-tab",
													activeTab === tab &&
														"mcp-guide-nav-tab-active"
												)}
											>
												{tabs[tab]}
											</button>
										)
									)}
								</div>
								<div className="mcp-guide-code-box">
									<div className="mcp-guide-code-header">
										<span>{__("MCP Endpoint URL")}</span>
										<button
											type="button"
											disabled={!endpoint}
											className="mcp-guide-copy-btn"
											onClick={() =>
												handleCopy("endpoint", endpoint)
											}
										>
											{copiedKey === "endpoint" ? (
												<Check size={12} />
											) : (
												<Copy size={12} />
											)}
											{copiedKey === "endpoint"
												? __("Copied")
												: __("Copy")}
										</button>
									</div>
									<pre className="mcp-guide-pre">
										{endpoint}
									</pre>
								</div>
								<ol className="list-decimal space-y-2 ps-5 text-sm text-heading">
									{activeTab === "claude" && (
										<>
											<li>
												{__(
													"In Claude, open Customize → Connectors and add a custom web connector using this endpoint."
												)}
											</li>
											<li>
												{__(
													"Choose “Use your own OAuth client”, enter claude as the client ID, and leave the client secret empty."
												)}
											</li>
											<li>
												{__(
													"In PeakURL, check that client claude has the callback https://claude.ai/api/mcp/auth_callback. Connect in Claude and approve the requested permissions."
												)}
											</li>
										</>
									)}
									{activeTab === "chatgpt" && (
										<>
											<li>
												{__(
													"In ChatGPT Plugins, add a custom MCP server and enter this endpoint."
												)}
											</li>
											<li>
												{__(
													"Choose OAuth with a predefined public client. Enter chatgpt as the client ID, leave the secret empty, and register the callback URL shown by ChatGPT under that client ID in PeakURL."
												)}
											</li>
											<li>
												{__(
													"Create and install the plugin, sign in to PeakURL, and ask ChatGPT to list your links."
												)}
											</li>
										</>
									)}
									{activeTab === "gemini" && (
										<>
											<li>
												{__(
													"In Gemini web, open Settings → Connected Apps and add a custom app using this endpoint. For Gemini CLI, set httpUrl in the MCP server configuration."
												)}
											</li>
											<li>
												{__(
													"Use a pre-registered OAuth client ID such as gemini. Register that ID in PeakURL with each exact callback URL Google shows. For Gemini CLI, set a fixed oauth.redirectUri and register that URL."
												)}
											</li>
											<li>
												{__(
													"Select the public OAuth client in the host, sign in to PeakURL, and confirm the tools it discovers."
												)}
											</li>
										</>
									)}
									{activeTab === "custom" && (
										<>
											<li>
												{__(
													"Choose Streamable HTTP and enter this endpoint in your MCP client. Use a client that supports a pre-registered public OAuth client with S256 PKCE."
												)}
											</li>
											<li>
												{__(
													"Register a client ID and the exact callback URL in PeakURL. Enter the same ID in your client. Cursor uses auth.CLIENT_ID, and VS Code and DeepSeek Harness use oauth.clientId."
												)}
											</li>
											<li>
												{__(
													"Keep the secret empty, connect the server, and sign in to PeakURL."
												)}
											</li>
										</>
									)}
								</ol>
							</div>

							{/* Drawer Footer */}
							<div className="drawer-footer">
								<Button
									type="button"
									variant="secondary"
									onClick={onClose}
								>
									{__("Close")}
								</Button>
							</div>
						</DialogPanel>
					</div>
				</div>
			</div>
		</DrawerDialog>
	);
}

export default McpSetupDrawer;
