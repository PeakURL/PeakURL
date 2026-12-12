import { useLicenseAction } from "@/components/license";
import { useDispatch } from "react-redux";
import { Trash2 } from "lucide-react";

import { useNotification } from "@/components";
import { __, sprintf } from "@/i18n";
import type { AppDispatch } from "@/state";
import {
	urlsApi,
	useBulkRestoreUrlsMutation,
	useEmptyTrashMutation,
	useGetGeneralSettingsQuery,
	useGetUrlQuery,
	useGetUrlsQuery,
	useRestoreUrlMutation,
} from "@/state/slices/api";
import { formatCount, formatNumber } from "@/shared/formatting";
import { getErrorMessage } from "@/shared/errors";
import { useAdminAccess } from "@/hooks";
import { StatCard } from "@/pages/dashboard/components/StatsCards";

import {
	Header,
	UrlShorteningForm,
	LinksTable,
	TableFooter,
	Pagination,
} from "./components";
import { computeFilterContextKey } from "./components/LinksTable/lib";
import { useLinksFilter } from "./hooks";
import type { LinkRecord, LinksDateRange, LinksMeta } from "./types";

type LinkStatChangeType = "positive" | "negative";

interface LinkStatChange {
	text: string;
	type: LinkStatChangeType;
}

interface LinkStatCardData {
	title: string;
	value: number;
	change: LinkStatChange | null;
	note: string;
}

function getPeriodChange(
	current: number,
	last?: number
): LinkStatChange | null {
	if (last === undefined) {
		return null;
	}

	const delta = current - last;
	if (current === 0 && last === 0) {
		return null;
	}

	let formatted: string;
	if (last === 0) {
		formatted = "100%";
	} else if (current === 0) {
		formatted = "100%";
	} else {
		const rawPercent = (delta / last) * 100;
		formatted = `${Math.abs(rawPercent).toFixed(1)}%`;
	}

	return {
		text: `${delta >= 0 ? "+" : "-"}${formatted}`,
		type: delta >= 0 ? "positive" : "negative",
	};
}

function getPeriodNote(range: LinksDateRange): string {
	switch (range) {
		case "24h":
			return __("vs previous day");
		case "7d":
			return __("vs last week");
		case "30d":
			return __("vs last month");
		default:
			return __("vs last period");
	}
}

function LinksPage() {
	const license = useLicenseAction("restore");
	const dispatch = useDispatch<AppDispatch>();
	const notifications = useNotification();

	const {
		canCreateLinks,
		canViewLinks,
		canViewAnalytics,
		isAdmin,
		isLoading: isAuthLoading,
		user,
	} = useAdminAccess();

	const {
		sortBy,
		setSortBy,
		sortOrder,
		setSortOrder,
		statusFilter,
		setStatusFilter,
		isTrashTab,
		limit,
		setLimit,
		currentPage,
		setCurrentPage,
		clickRange,
		setClickRange,
		customClickRange,
		setCustomClickRange,
		searchQuery,
		setSearchQuery,
		statsShortId,
		urlsQueryArgs,
	} = useLinksFilter({ isAdmin, isAuthLoading });

	const filterContextKey = computeFilterContextKey({
		currentPage,
		statusFilter,
		isTrashTab,
		searchQuery,
		sortBy,
		sortOrder,
		clickRange,
		customClickRange,
		userId: user?.id,
	});
	const [restoreUrl] = useRestoreUrlMutation();
	const [bulkRestoreUrls] = useBulkRestoreUrlsMutation();
	const [emptyTrash] = useEmptyTrashMutation();

	const {
		currentData: urlsRes,
		refetch: refetchUrls,
		isError: isUrlsError,
		isFetching: isRefreshing,
	} = useGetUrlsQuery(urlsQueryArgs, { skip: !canViewLinks });

	const isUrlsLoading = isRefreshing && !urlsRes;
	const linksUnavailable = isUrlsError && !urlsRes;
	const apiItems: LinkRecord[] = urlsRes?.data?.items ?? [];
	const apiMeta: LinksMeta = {
		page: urlsRes?.data?.meta?.page ?? currentPage,
		limit: urlsRes?.data?.meta?.limit ?? limit,
		totalItems: urlsRes?.data?.meta?.totalItems ?? apiItems.length,
		totalPages: urlsRes?.data?.meta?.totalPages ?? 1,
		totalClicks: urlsRes?.data?.meta?.totalClicks ?? 0,
		uniqueClicks: urlsRes?.data?.meta?.uniqueClicks ?? 0,
		activeLinks: urlsRes?.data?.meta?.activeLinks ?? 0,
		trashedLinks: urlsRes?.data?.meta?.trashedLinks ?? 0,
		expiredLinks: urlsRes?.data?.meta?.expiredLinks ?? 0,
		lastPeriodTotalClicks: urlsRes?.data?.meta?.lastPeriodTotalClicks,
		lastPeriodUniqueClicks: urlsRes?.data?.meta?.lastPeriodUniqueClicks,
	};
	const {
		currentData: statsLinkRes,
		isFetching: isStatsLookupPending,
		refetch: refetchStatsLookup,
	} = useGetUrlQuery(statsShortId || "", {
		skip: !statsShortId || isTrashTab || !canViewLinks || !canViewAnalytics,
	});
	const statsLink = statsLinkRes?.data ?? null;
	const { data: siteSettingsRes } = useGetGeneralSettingsQuery();
	const trashRetentionDays = siteSettingsRes?.data?.trashRetentionDays ?? 30;
	const handleRefresh = async () => {
		await Promise.allSettled([
			canViewLinks ? refetchUrls() : Promise.resolve(),
			canViewLinks
				? dispatch(
						urlsApi.endpoints.getUrls.initiate(undefined, {
							subscribe: false,
							forceRefetch: true,
						})
					)
				: Promise.resolve(),
			statsShortId && canViewLinks && canViewAnalytics
				? refetchStatsLookup()
				: Promise.resolve(),
		]);
	};

	const handleRestoreLink = async (link: LinkRecord) => {
		if (!license.allow()) return;
		try {
			await restoreUrl(link.id).unwrap();
			notifications.success(
				__("Link restored"),
				__("The link has been restored to active status.")
			);
		} catch (err) {
			if (license.handleRejection(err)) return;
			notifications.error(
				__("Unable to restore link"),
				getErrorMessage(err, __("Failed to restore link."))
			);
		}
	};

	const handleBulkRestoreLinks = async (ids: string[]) => {
		if (!license.allow()) return;
		try {
			await bulkRestoreUrls(ids).unwrap();
			notifications.success(
				__("Links restored"),
				__("Selected links have been restored to active status.")
			);
		} catch (err) {
			if (license.handleRejection(err)) return;
			notifications.error(
				__("Unable to restore links"),
				getErrorMessage(err, __("Failed to restore selected links."))
			);
		}
	};

	const handleEmptyTrash = async () => {
		try {
			await emptyTrash().unwrap();
			notifications.success(
				__("Trash emptied"),
				__("All trashed links have been permanently deleted.")
			);
		} catch (err) {
			notifications.error(
				__("Unable to empty trash"),
				getErrorMessage(err, __("Failed to empty trash."))
			);
		}
	};

	const filteredLinks = apiItems;
	const sortedLinks = filteredLinks;
	const totalItems = apiMeta.totalItems;
	const totalPages = apiMeta.totalPages;
	const startItem = (apiMeta.page - 1) * apiMeta.limit + 1;
	const endItem = Math.min(apiMeta.page * apiMeta.limit, totalItems);
	const paginatedLinks = sortedLinks;

	const isLoading = canViewLinks && isUrlsLoading;

	if (!canCreateLinks && !canViewLinks) {
		return (
			<div className="links-page">
				<Header
					onRefresh={handleRefresh}
					isRefreshing={false}
					clickRange={clickRange}
					customClickRange={customClickRange}
					onClickRangeChange={setClickRange}
					onCustomClickRangeChange={setCustomClickRange}
					canViewLinks={false}
					canViewAnalytics={false}
				/>
				<div className="rounded-lg border border-stroke bg-surface p-8 text-center max-w-lg mx-auto my-12">
					<h2 className="text-base font-semibold text-heading mb-2">
						{__("Access Restricted")}
					</h2>
					<p className="text-sm text-text-muted">
						{__(
							"You do not have permission to create or view links."
						)}
					</p>
				</div>
			</div>
		);
	}

	const totalClicks = apiMeta.totalClicks ?? 0;
	const totalUniqueClicks = apiMeta.uniqueClicks ?? 0;
	const activeLinks = apiMeta.activeLinks ?? 0;
	const trashedLinksCount = apiMeta.trashedLinks ?? 0;
	const expiredLinksCount = apiMeta.expiredLinks ?? 0;

	const clicksChange = getPeriodChange(
		totalClicks,
		apiMeta.lastPeriodTotalClicks
	);
	const visitorsChange = getPeriodChange(
		totalUniqueClicks,
		apiMeta.lastPeriodUniqueClicks
	);
	const periodNote = getPeriodNote(clickRange);

	const getClicksFallbackNote = () => {
		if (clickRange === "all") {
			return __("All-time clicks");
		}
		if (clickRange === "custom") {
			return __("Selected date range");
		}
		return __("No activity recorded");
	};

	const getVisitorsFallbackNote = () => {
		if (clickRange === "all") {
			return __("All-time visitors");
		}
		if (clickRange === "custom") {
			return __("Selected date range");
		}
		return __("No visitors recorded");
	};

	const statsData: LinkStatCardData[] = [];

	if (canViewAnalytics) {
		statsData.push(
			{
				title: __("Total Clicks"),
				value: totalClicks,
				change: clicksChange,
				note: getClicksFallbackNote(),
			},
			{
				title: __("Visitors"),
				value: totalUniqueClicks,
				change: visitorsChange,
				note: getVisitorsFallbackNote(),
			}
		);
	}

	if (canViewLinks) {
		statsData.push(
			{
				title: __("Total Links"),
				value: totalItems,
				change: null,
				note: __("Total created links"),
			},
			{
				title: __("Active Links"),
				value: activeLinks,
				change: null,
				note: __("Currently active"),
			}
		);
	}

	return (
		<div className="links-page">
			<Header
				onRefresh={handleRefresh}
				isRefreshing={isRefreshing}
				clickRange={clickRange}
				customClickRange={customClickRange}
				onClickRangeChange={setClickRange}
				onCustomClickRangeChange={setCustomClickRange}
				canViewLinks={canViewLinks}
				canViewAnalytics={canViewAnalytics}
			/>

			{statsData.length > 0 && (
				<dl
					className="dashboard-stats-grid links-page-stats"
					aria-busy={isLoading}
				>
					{statsData.map(({ title, value, change, note }) => (
						<StatCard
							key={title}
							label={title}
							value={linksUnavailable ? "—" : formatNumber(value)}
							valueTitle={
								isLoading || linksUnavailable
									? undefined
									: formatCount(value)
							}
							change={
								change
									? { text: change.text, tone: change.type }
									: undefined
							}
							note={
								linksUnavailable
									? null
									: change
										? periodNote
										: note
							}
							isLoading={isLoading}
						/>
					))}
				</dl>
			)}

			{canCreateLinks && <UrlShorteningForm />}

			{canViewLinks ? (
				<>
					{/* Trash Info Notice - clean informational notice without redundant buttons */}
					{isTrashTab && trashedLinksCount > 0 && (
						<div className="links-trash-banner">
							<div className="links-trash-banner-content">
								<Trash2 size={16} />
								<span>
									{trashRetentionDays === 0
										? __(
												"Items in the trash are retained indefinitely until emptied."
											)
										: sprintf(
												__(
													"Items in the trash will be automatically deleted after %d days."
												),
												trashRetentionDays
											)}
								</span>
							</div>
						</div>
					)}

					{license.dialog}
					<LinksTable
						filterContextKey={filterContextKey}
						isLoading={isLoading}
						isRefreshing={isRefreshing}
						hasError={linksUnavailable}
						onRetry={() => void refetchUrls()}
						links={paginatedLinks}
						totalCount={totalItems}
						searchQuery={searchQuery}
						onSearchChange={setSearchQuery}
						statsShortId={statsShortId}
						statsLink={statsLink}
						isStatsLookupPending={isStatsLookupPending}
						sortBy={sortBy}
						sortOrder={sortOrder}
						onSortChange={(newSortBy, newSortOrder) => {
							setSortBy(newSortBy);
							setSortOrder(newSortOrder);
						}}
						statusFilter={statusFilter}
						clickRange={clickRange}
						customClickRange={customClickRange}
						isTrashTab={isTrashTab}
						trashedCount={trashedLinksCount}
						onRestore={handleRestoreLink}
						onBulkRestore={handleBulkRestoreLinks}
						onEmptyTrash={isAdmin ? handleEmptyTrash : undefined}
						currentPage={currentPage}
						isAdmin={isAdmin}
					/>

					{!isLoading && !linksUnavailable && (
						<TableFooter
							totalLinks={totalItems}
							totalClicks={totalClicks}
							sortBy={sortBy}
							setSortBy={setSortBy}
							sortOrder={sortOrder}
							setSortOrder={setSortOrder}
							limit={limit}
							setLimit={setLimit}
							statusFilter={statusFilter}
							setStatusFilter={setStatusFilter}
							trashedCount={trashedLinksCount}
							expiredCount={expiredLinksCount}
							canViewAnalytics={canViewAnalytics}
							isAdmin={isAdmin}
						/>
					)}

					{totalPages > 1 && (
						<Pagination
							currentPage={currentPage}
							totalPages={totalPages}
							onPageChange={setCurrentPage}
							startItem={startItem}
							endItem={endItem}
							totalItems={totalItems}
						/>
					)}
				</>
			) : (
				canCreateLinks && (
					<div className="rounded-lg border border-stroke bg-surface p-6 text-center max-w-lg mx-auto my-6">
						<h2 className="text-sm font-semibold text-heading mb-1">
							{__("Link Inventory Hidden")}
						</h2>
						<p className="text-xs text-text-muted">
							{__(
								"You have permission to create links, but viewing the link table is disabled for your role."
							)}
						</p>
					</div>
				)
			)}
		</div>
	);
}

export default LinksPage;
