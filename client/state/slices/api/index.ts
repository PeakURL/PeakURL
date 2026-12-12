/**
 * Dashboard RTK Query API exports.
 *
 * Domain slices stay in separate files, while app code imports generated hooks
 * and shared DTO types from this single API barrel.
 */

export { analyticsApi } from "./analytics";
export {
	useBulkDeleteActivityLogsMutation,
	useClearActivityLogsMutation,
	useDeleteActivityLogMutation,
	useGetActivityQuery,
	useGetActivityHistoryQuery,
	useGetAnalyticsQuery,
	useGetRecentClicksQuery,
	useGetLinkLocationQuery,
	useGetLinkStatsQuery,
	useRestoreActivityLinkMutation,
} from "./analytics";
export { default as baseApi } from "./base";
export { rolesApi } from "./roles";
export {
	useGetRolesQuery,
	useCreateRoleMutation,
	useUpdateRoleCapabilitiesMutation,
	useResetRoleCapabilitiesMutation,
	useDeleteRoleMutation,
} from "./roles";
export { systemApi } from "./system";
export {
	useApplyUpdateMutation,
	useCheckForUpdatesMutation,
	useDownloadGeoipDatabaseMutation,
	useGetAdminNoticesQuery,
	useGetGeneralSettingsQuery,
	useGetLicenseQuery,
	useDeactivateLicenseMutation,
	useGetGeoipStatusQuery,
	useGetCaptchaStatusQuery,
	useGetCacheStatusQuery,
	useGetMailStatusQuery,
	useGetSystemStatusQuery,
	useGetUpdateStatusQuery,
	useReinstallUpdateMutation,
	useSaveGeneralSettingsMutation,
	useSaveCacheConfigurationMutation,
	useClearCacheMutation,
	useSaveGeoipConfigurationMutation,
	useSaveCaptchaConfigurationMutation,
	useSaveMailConfigurationMutation,
	useSendTestEmailMutation,
	useUpgradeDatabaseSchemaMutation,
	useGetCronStatusQuery,
	useRunDueJobsMutation,
	useRunCronJobMutation,
	useClearCronHistoryMutation,
	useUpdateCronJobScheduleMutation,
	useResetCronJobScheduleMutation,
	useUpdateCronSettingsMutation,
	useGetMcpSettingsQuery,
	useUpdateMcpSettingsMutation,
	useGetMcpConnectionsQuery,
	useRevokeMcpConnectionMutation,
	useRevokeAllMcpConnectionsMutation,
	useGetMcpToolsQuery,
} from "./system";
export * from "./types";
export { urlsApi } from "./urls";
export {
	useBulkCreateUrlMutation,
	useBulkDeleteUrlMutation,
	useBulkRestoreUrlsMutation,
	useCheckLinkHealthMutation,
	useDeleteAllUrlsMutation,
	useCreateUrlMutation,
	useDeleteUrlMutation,
	useEmptyTrashMutation,
	useGetUrlQuery,
	useGetUrlsQuery,
	useLazyGetUrlsExportQuery,
	useRestoreUrlMutation,
	useUpdateUrlMutation,
} from "./urls";
export { userApi } from "./user";
export {
	selectSessionUser,
	useAuthCheckQuery,
	useCheckPasswordResetTokenQuery,
	useCreateUserMutation,
	useDeleteApiKeyMutation,
	useDeleteUserMutation,
	useDisableTwoFactorMutation,
	useDownloadBackupCodesMutation,
	useForgotPasswordMutation,
	useGenerateApiKeyMutation,
	useGetAllUsersQuery,
	useGetSecuritySettingsQuery,
	useGetUserProfileQuery,
	useLoginMutation,
	useLogoutMutation,
	useRegenerateBackupCodesMutation,
	useResetPasswordMutation,
	useRevokeOtherSessionsMutation,
	useRevokeSessionMutation,
	useResendVerificationEmailMutation,
	useRegisterMutation,
	useStartTwoFactorSetupMutation,
	useUpdateUserMutation,
	useUpdateUserProfileMutation,
	useVerifyEmailMutation,
	useVerifyTwoFactorLoginMutation,
	useVerifyTwoFactorMutation,
} from "./user";
export { webhookApi } from "./webhook";
export {
	useCreateWebhookMutation,
	useDeleteWebhookMutation,
	useGetWebhookDeliveriesQuery,
	useGetWebhookEventsQuery,
	useGetWebhooksQuery,
	useRetryWebhookDeliveryMutation,
	useDeleteWebhookDeliveryMutation,
	useClearWebhookDeliveriesMutation,
	useRotateWebhookSecretMutation,
	useTestWebhookMutation,
	useUpdateWebhookMutation,
} from "./webhook";
