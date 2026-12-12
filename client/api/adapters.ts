/**
 * Explicit API boundary transformation adapters.
 *
 * Provides bidirectional mappings between the backend PHP HTTP JSON API
 * contract (snake_case) and internal TypeScript / React application models (camelCase).
 */

import type {
	ApiProfileUser,
	ApiUserCapabilities,
	ProfileUser,
	UserCapabilities,
} from "./types/users";
import type {
	ApiRoleCapability,
	ApiRoleDefinition,
	RoleCapability,
	RoleDefinition,
} from "./types/roles";
import type {
	ApiClearCronHistoryResponse,
	ApiCronJob,
	ApiCronJobScheduleResponse,
	ApiCronRun,
	ApiCronStatusResponse,
	ApiRunCronJobResponse,
	ApiRunDueJobsResponse,
	ClearCronHistoryResponse,
	CronExecutionStatus,
	CronJob,
	CronJobExecutionOutcome,
	CronJobScheduleResult,
	CronJobStatus,
	CronRun,
	CronRunStatus,
	CronStatusResponse,
	RunCronJobResult,
	RunDueJobsResult,
} from "./types/cron";

/**
 * Default internal user capability flags with all permissions disabled.
 */
export const DEFAULT_USER_CAPABILITIES: Readonly<UserCapabilities> =
	Object.freeze({
		manageUsers: false,
		manageSiteSettings: false,
		manageMailDelivery: false,
		manageLocationData: false,
		managePerformance: false,
		manageUpdates: false,
		manageApiKeys: false,
		manageIntegrations: false,
		manageMcp: false,
		viewLinks: false,
		createLinks: false,
		editLinks: false,
		editAnyLink: false,
		trashLinks: false,
		deleteLinks: false,
		deleteAnyLink: false,
		emptyTrash: false,
		viewAnalytics: false,
	});

/**
 * Map raw wire capability flags from the API response into the camelCase domain model.
 *
 * @param apiCapabilities - Raw snake_case capability flags returned by the backend.
 * @return Normalized UserCapabilities object.
 */
export function mapApiCapabilities(
	apiCapabilities?: ApiUserCapabilities | null
): UserCapabilities {
	if (!apiCapabilities) {
		return { ...DEFAULT_USER_CAPABILITIES };
	}

	return {
		manageUsers: Boolean(apiCapabilities.manage_users),
		manageSiteSettings: Boolean(apiCapabilities.manage_site_settings),
		manageMailDelivery: Boolean(apiCapabilities.manage_mail_delivery),
		manageLocationData: Boolean(apiCapabilities.manage_location_data),
		managePerformance: Boolean(apiCapabilities.manage_performance),
		manageUpdates: Boolean(apiCapabilities.manage_updates),
		manageApiKeys: Boolean(apiCapabilities.manage_api_keys),
		manageIntegrations: Boolean(apiCapabilities.manage_integrations),
		manageMcp: Boolean(apiCapabilities.manage_mcp),
		viewLinks: Boolean(apiCapabilities.view_links),
		createLinks: Boolean(apiCapabilities.create_links),
		editLinks: Boolean(apiCapabilities.edit_links),
		editAnyLink: Boolean(apiCapabilities.edit_any_link),
		trashLinks: Boolean(apiCapabilities.trash_links),
		deleteLinks: Boolean(apiCapabilities.delete_links),
		deleteAnyLink: Boolean(apiCapabilities.delete_any_link),
		emptyTrash: Boolean(apiCapabilities.empty_trash),
		viewAnalytics: Boolean(apiCapabilities.view_analytics),
	};
}

/**
 * Map internal camelCase capability flags to the snake_case API wire payload.
 *
 * @param capabilities - Internal capability flags.
 * @return Raw ApiUserCapabilities payload for the wire contract.
 */
export function mapUserCapabilitiesToApi(
	capabilities: Partial<UserCapabilities>
): ApiUserCapabilities {
	const apiCapabilitiesPayload: ApiUserCapabilities = {};

	if (undefined !== capabilities.manageUsers) {
		apiCapabilitiesPayload.manage_users = Boolean(capabilities.manageUsers);
	}
	if (undefined !== capabilities.manageSiteSettings) {
		apiCapabilitiesPayload.manage_site_settings = Boolean(
			capabilities.manageSiteSettings
		);
	}
	if (undefined !== capabilities.manageMailDelivery) {
		apiCapabilitiesPayload.manage_mail_delivery = Boolean(
			capabilities.manageMailDelivery
		);
	}
	if (undefined !== capabilities.manageLocationData) {
		apiCapabilitiesPayload.manage_location_data = Boolean(
			capabilities.manageLocationData
		);
	}
	if (undefined !== capabilities.managePerformance) {
		apiCapabilitiesPayload.manage_performance = Boolean(
			capabilities.managePerformance
		);
	}
	if (undefined !== capabilities.manageUpdates) {
		apiCapabilitiesPayload.manage_updates = Boolean(
			capabilities.manageUpdates
		);
	}
	if (undefined !== capabilities.manageApiKeys) {
		apiCapabilitiesPayload.manage_api_keys = Boolean(
			capabilities.manageApiKeys
		);
	}
	if (undefined !== capabilities.manageIntegrations) {
		apiCapabilitiesPayload.manage_integrations = Boolean(
			capabilities.manageIntegrations
		);
	}
	if (undefined !== capabilities.manageMcp) {
		apiCapabilitiesPayload.manage_mcp = Boolean(capabilities.manageMcp);
	}
	if (undefined !== capabilities.viewLinks) {
		apiCapabilitiesPayload.view_links = Boolean(capabilities.viewLinks);
	}
	if (undefined !== capabilities.createLinks) {
		apiCapabilitiesPayload.create_links = Boolean(capabilities.createLinks);
	}
	if (undefined !== capabilities.editLinks) {
		apiCapabilitiesPayload.edit_links = Boolean(capabilities.editLinks);
	}
	if (undefined !== capabilities.editAnyLink) {
		apiCapabilitiesPayload.edit_any_link = Boolean(
			capabilities.editAnyLink
		);
	}
	if (undefined !== capabilities.trashLinks) {
		apiCapabilitiesPayload.trash_links = Boolean(capabilities.trashLinks);
	}
	if (undefined !== capabilities.deleteLinks) {
		apiCapabilitiesPayload.delete_links = Boolean(capabilities.deleteLinks);
	}
	if (undefined !== capabilities.deleteAnyLink) {
		apiCapabilitiesPayload.delete_any_link = Boolean(
			capabilities.deleteAnyLink
		);
	}
	if (undefined !== capabilities.emptyTrash) {
		apiCapabilitiesPayload.empty_trash = Boolean(capabilities.emptyTrash);
	}
	if (undefined !== capabilities.viewAnalytics) {
		apiCapabilitiesPayload.view_analytics = Boolean(
			capabilities.viewAnalytics
		);
	}

	return apiCapabilitiesPayload;
}

/**
 * Normalize an API user profile into the internal application domain model.
 *
 * @param apiUser - Raw user payload from the API wire contract.
 * @return Fully normalized ProfileUser or null.
 */
export function mapApiUser(
	apiUser?: ApiProfileUser | null
): ProfileUser | null {
	if (!apiUser) {
		return null;
	}

	return {
		...apiUser,
		capabilities: mapApiCapabilities(apiUser.capabilities),
	};
}

/**
 * Map raw wire cron run history record into the internal camelCase domain model.
 *
 * @param apiRun - Raw cron run record from the API response.
 * @return Normalized CronRun model.
 */
export function mapApiCronRun(apiRun?: ApiCronRun | null): CronRun {
	if (!apiRun) {
		return {
			id: "",
			status: "unknown",
			attempt: 1,
			startedAt: "",
			finishedAt: null,
			durationMs: null,
			outputSummary: null,
			errorMessage: null,
		};
	}

	return {
		id: String(apiRun.id || ""),
		status: (apiRun.status as CronRunStatus) || "unknown",
		attempt: Number(apiRun.attempt || 1),
		startedAt: String(apiRun.started_at || ""),
		finishedAt: apiRun.finished_at ?? null,
		durationMs:
			typeof apiRun.duration_ms === "number" ? apiRun.duration_ms : null,
		outputSummary: apiRun.output_summary ?? null,
		errorMessage: apiRun.error_message ?? null,
	};
}

/**
 * Map raw wire cron job record into the internal camelCase domain model.
 *
 * @param apiJob - Raw cron job record from the API response.
 * @return Normalized CronJob model.
 */
export function mapApiCronJob(apiJob?: ApiCronJob | null): CronJob {
	if (!apiJob) {
		return {
			id: "",
			title: "",
			intervalSeconds: 0,
			recommendedIntervalSeconds: 0,
			preferredRunTime: null,
			isCustomized: false,
			status: "idle",
			isEnabled: false,
			retentionDays: null,
			retentionIsCustomized: false,
			effectiveRetentionDays: 0,
			nextRunAt: null,
			lastRunAt: null,
			lastFinishedAt: null,
			attempts: 0,
			maxAttempts: 3,
			lastError: null,
			recentRuns: [],
		};
	}

	const apiRuns = apiJob.recent_runs ?? [];
	const intervalSeconds = Number(apiJob.interval_seconds || 0);
	const recommendedIntervalSeconds = Number(
		apiJob.recommended_interval_seconds ?? intervalSeconds
	);
	const preferredRunTime =
		apiJob.preferred_run_time && "" !== apiJob.preferred_run_time.trim()
			? apiJob.preferred_run_time.trim()
			: null;
	const isEnabled = Boolean(apiJob.is_enabled);
	const retentionDays =
		null !== apiJob.retention_days ? Number(apiJob.retention_days) : null;
	const retentionIsCustomized = Boolean(apiJob.retention_is_customized);
	const effectiveRetentionDays = Number(apiJob.effective_retention_days);
	const isCustomized = Boolean(
		apiJob.is_customized ??
		(intervalSeconds !== recommendedIntervalSeconds ||
			Boolean(preferredRunTime) ||
			retentionIsCustomized)
	);

	return {
		id: String(apiJob.id || ""),
		title: String(apiJob.title || ""),
		intervalSeconds,
		recommendedIntervalSeconds,
		preferredRunTime,
		isCustomized,
		status: (apiJob.status as CronJobStatus) || "idle",
		isEnabled,
		retentionDays,
		retentionIsCustomized,
		effectiveRetentionDays,
		nextRunAt: apiJob.next_run_at ?? null,
		lastRunAt: apiJob.last_run_at ?? null,
		lastFinishedAt: apiJob.last_finished_at ?? null,
		attempts: Number(apiJob.attempts ?? 0),
		maxAttempts: Number(apiJob.max_attempts ?? 3),
		lastError: apiJob.last_error ?? null,
		recentRuns: Array.isArray(apiRuns)
			? apiRuns.map((apiRun) => mapApiCronRun(apiRun))
			: [],
	};
}

/**
 * Map raw cron status payload into the fully transformed CronStatusResponse.
 *
 * @param apiStatus - Raw payload returned by GET /api/v1/system/cron.
 * @return Normalized CronStatusResponse.
 */
export function mapApiCronStatus(
	apiStatus?: ApiCronStatusResponse | null
): CronStatusResponse {
	if (!apiStatus) {
		return {
			jobs: [],
			jobsCount: 0,
			retentionDays: 0,
			timezone: "UTC",
		};
	}

	const apiJobs = apiStatus.jobs ?? [];
	const jobs = Array.isArray(apiJobs)
		? apiJobs.map((apiJob) => mapApiCronJob(apiJob))
		: [];
	const jobsCount = Number(apiStatus.jobs_count ?? jobs.length);
	const retentionDays = Number(apiStatus.retention_days);
	const timezone = String(apiStatus.timezone || "UTC");

	return {
		jobs,
		jobsCount,
		retentionDays,
		timezone,
	};
}

/**
 * Map schedule update or reset response from wire to camelCase domain result.
 *
 * @param apiResponse - Raw response from POST/PATCH /api/v1/system/cron/jobs/:id.
 * @return Normalized CronJobScheduleResult.
 */
export function mapApiCronJobScheduleResult(
	apiResponse?: ApiCronJobScheduleResponse | null
): CronJobScheduleResult {
	return {
		job: mapApiCronJob(apiResponse?.job),
		success: Boolean(apiResponse?.success),
	};
}

/**
 * Map manual run outcome from wire to camelCase domain result.
 *
 * @param apiResponse - Raw manual run response from POST /api/v1/system/cron/run/:job_id.
 * @return Normalized RunCronJobResult.
 */
export function mapApiRunCronJobResult(
	apiResponse?: ApiRunCronJobResponse | null
): RunCronJobResult {
	return {
		jobId: String(apiResponse?.job_id || ""),
		status: (apiResponse?.status as CronExecutionStatus) || "unknown",
		summary: apiResponse?.summary ?? null,
		error: apiResponse?.error ?? null,
		success: Boolean(apiResponse?.success),
	};
}

/**
 * Map run-due-jobs outcome from wire to camelCase domain result.
 *
 * @param apiResponse - Raw run-due response from POST /api/v1/system/cron/run.
 * @return Normalized RunDueJobsResult.
 */
export function mapApiRunDueJobsResult(
	apiResponse?: ApiRunDueJobsResponse | null
): RunDueJobsResult {
	const apiResults = apiResponse?.results ?? {};
	const normalizedResults: Record<string, CronJobExecutionOutcome> = {};

	for (const [jobId, jobOutcome] of Object.entries(apiResults)) {
		normalizedResults[jobId] = {
			status: (jobOutcome?.status as CronExecutionStatus) || "unknown",
			summary: jobOutcome?.summary ?? null,
			error: jobOutcome?.error ?? null,
		};
	}

	return {
		runAll: Boolean(apiResponse?.run_all),
		results: normalizedResults,
		success: Boolean(apiResponse?.success),
	};
}

/**
 * Map clear-cron-history outcome from wire to camelCase domain result.
 *
 * @param apiResponse - Raw clear-cron-history response from POST /api/v1/system/cron/history/clear.
 * @return Normalized ClearCronHistoryResponse.
 */
export function mapApiClearCronHistory(
	apiResponse?: ApiClearCronHistoryResponse | null
): ClearCronHistoryResponse {
	return {
		deletedCount: Number(apiResponse?.deleted_count ?? 0),
		jobId: apiResponse?.job_id ?? apiResponse?.job_key ?? null,
		success: Boolean(apiResponse?.success),
	};
}

/**
 * Map raw wire capability item from the API response into the camelCase domain model.
 *
 * @param apiCapability - Raw snake_case capability item returned by the backend.
 * @return Normalized RoleCapability object.
 */
export function mapApiRoleCapability(
	apiCapability: ApiRoleCapability
): RoleCapability {
	return {
		id: apiCapability.id,
		label: apiCapability.label,
		description: apiCapability.description,
		group: apiCapability.group,
		groupLabel: apiCapability.group_label,
		requires: apiCapability.requires,
		enabled: Boolean(apiCapability.enabled),
		default: Boolean(apiCapability.default),
		protected: Boolean(apiCapability.protected),
		protectedReason: apiCapability.protected_reason ?? null,
		applicable: apiCapability.applicable !== false,
		applicableReason: apiCapability.applicable_reason ?? null,
	};
}

/**
 * Map raw wire role definition from the API response into the camelCase domain model.
 *
 * @param apiRole - Raw snake_case role definition returned by the backend.
 * @return Normalized RoleDefinition object.
 */
export function mapApiRoleDefinition(
	apiRole?: ApiRoleDefinition | null
): RoleDefinition {
	if (!apiRole) {
		return {
			id: "",
			name: "",
			description: "",
			isBuiltin: false,
			isConfigurable: true,
			isCustomized: false,
			capabilities: [],
			userCount: 0,
		};
	}

	return {
		id: apiRole.id,
		name: apiRole.name,
		description: apiRole.description,
		isBuiltin:
			apiRole.is_builtin ??
			("admin" === apiRole.id || "editor" === apiRole.id),
		isConfigurable: apiRole.is_configurable !== false,
		isCustomized: Boolean(apiRole.is_customized),
		capabilities: (apiRole.capabilities ?? []).map(mapApiRoleCapability),
		userCount: apiRole.user_count ?? 0,
	};
}
