import type { ChangeEvent } from "react";
import type {
	LinkRecord,
	LinksCustomDateRange,
	LinksDateRange,
	LinksSortBy,
	LinksSortOrder,
	LinksStatusFilter,
} from "../types";

/**
 * Props for the links table container component.
 */
export interface LinksTableProps {
	filterContextKey?: string;
	isLoading?: boolean;
	isRefreshing?: boolean;
	hasError?: boolean;
	onRetry?: () => void;
	links: LinkRecord[];
	totalCount: number;
	searchQuery: string;
	onSearchChange: (query: string) => void;
	statsShortId: string | null;
	statsLink: LinkRecord | null;
	isStatsLookupPending: boolean;
	sortBy?: LinksSortBy;
	sortOrder?: LinksSortOrder;
	onSortChange?: (sortBy: LinksSortBy, sortOrder: LinksSortOrder) => void;
	statusFilter?: LinksStatusFilter;
	clickRange?: LinksDateRange;
	customClickRange?: LinksCustomDateRange;
	isTrashTab?: boolean;
	trashedCount?: number;
	onRestore?: (link: LinkRecord) => Promise<void> | void;
	onBulkRestore?: (ids: string[]) => Promise<void> | void;
	onEmptyTrash?: () => Promise<void> | void;
	currentPage?: number;
	isAdmin?: boolean;
}

/**
 * Props for a single rendered link row.
 */
export interface LinkRowProps {
	link: LinkRecord;
	selected: boolean;
	onSelectRow: (id: string) => void;
	onCopy: (link: LinkRecord) => Promise<void> | void;
	copiedId: string | null;
	onOpenStats: (link: LinkRecord) => void;
	onOpenHealthModal?: (link: LinkRecord) => void;
	onCheckHealth?: (id: string) => Promise<void> | void;
	isCheckingHealth?: boolean;
	historicalHealth?: boolean;
	isAnyCheckingHealth?: boolean;
	onEdit: (link: LinkRecord) => void;
	onDelete: (link: LinkRecord) => void;
	onRestore?: (link: LinkRecord) => void;
	onQRCode: (link: LinkRecord) => void;
	formatNumber: (value: number) => string;
	isTrashTab?: boolean;
	sortBy?: LinksSortBy;
	canDeleteLinks: boolean;
	canDeleteAnyLink?: boolean;
	canTrashLinks: boolean;
	canEditLinks?: boolean;
	canEditAnyLink?: boolean;
	canViewAnalytics?: boolean;
	isAdmin?: boolean;
	currentUserId?: string | null;
}

/**
 * Props for the links table header row.
 */
export interface TableHeaderRowProps {
	selectedCount?: number;
	onSelectAll?: (event: ChangeEvent<HTMLInputElement>) => void;
	onBulkDelete?: () => void;
	onDeleteAll?: () => void;
	onBulkRestore?: () => void;
	onEmptyTrash?: () => void;
	isTrashTab?: boolean;
	trashedCount?: number;
	sortBy?: LinksSortBy;
	sortOrder?: LinksSortOrder;
	onSortChange?: (sortBy: LinksSortBy, sortOrder: LinksSortOrder) => void;
	canTrashSelected?: boolean;
	canViewAnalytics?: boolean;
	isAdmin?: boolean;
}
