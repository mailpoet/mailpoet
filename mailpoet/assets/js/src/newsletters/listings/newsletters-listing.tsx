import jQuery from 'jquery';
import { Button, Notice } from '@wordpress/components';
import {
  DataViews,
  type Action,
  type Field,
  type View,
} from '@wordpress/dataviews';
import {
  useCallback,
  useEffect,
  useMemo,
  useRef,
  useState,
  type ReactNode,
  type SetStateAction,
} from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { __, _x } from '@wordpress/i18n';

import { MailPoet } from 'mailpoet';
import { MailerError } from 'notices/mailer-error';
import {
  filterToExtraParams,
  getActiveStatusTab,
  getTabChange,
  groupsToTabs,
  getDataViewsPreference,
  hasActiveFilter,
  hasSeveralLists,
  useHiddenEmptyFields,
  usePersistedDataViewsPreference,
  useDataViewsQuery,
  type ListingGroup,
  type ListingQueryParams,
} from 'common/dataviews';
import { Categories } from 'common/categories/categories';
import { pollExportStatus } from 'newsletters/statistics-export/poll-export-status';
import {
  bulkAction,
  getNewsletters,
  onNewslettersListingExtras,
  type NewsletterApiError,
  type NewsletterListingItem,
  type NewslettersBulkAction,
  type NewslettersBulkResult,
  type NewslettersBulkScope,
  type NewslettersListingParams,
  type NewsletterType,
} from '../api';
import { checkCronStatus, checkMailerStatus } from './utils.jsx';
import { buildHash, parseHash } from './hash-state';
import {
  SEGMENTS_FIELD,
  STATUS_FIELD,
  getAllowedStatuses,
  hashFilterToRequestFilter,
  requestFilterToHashFilter,
  requestFilterToViewFilters,
  sanitizeSort,
  viewFiltersToRequestFilter,
} from './filters';
import { pruneUnknownIds, shouldPruneAfterResponse } from './filter-sync';
import { applyFilterConfig, buildSegmentElements } from './listing-fields';

const listingPerPage = Number(window.mailpoet_listing_per_page);

type Group = string;

function formatCount(count: number): string {
  return count.toLocaleString();
}

const SUPPORTED_GROUPS = ['all', 'trash'];

export type NewsletterMailerLog = {
  status: string;
  error?: unknown;
  [key: string]: unknown;
};

export function toNewsletterMailerLog(value: unknown): NewsletterMailerLog {
  if (value && typeof value === 'object') {
    const record = value as Record<string, unknown>;
    return {
      ...record,
      status: typeof record.status === 'string' ? record.status : '',
    };
  }
  return { status: '' };
}

export type NewslettersListingProps = {
  type: NewsletterType;
  baseUrl: string;
  parentId?: number;
  fields: Field<NewsletterListingItem>[];
  defaultFields: string[];
  itemActions?: (
    helpers: ListingActionHelpers,
  ) => Action<NewsletterListingItem>[];
  defaultSort: { field: string; direction: 'asc' | 'desc' };
  emptyState?: (count: number) => ReactNode;
  supportsExportStats?: boolean;
  // Small listings (a few emails per site) don't need row checkboxes.
  supportsBulkActions?: boolean;
  // Optional custom row id resolver (defaults to item.id).
  getItemId?: (item: NewsletterListingItem) => string;
  // Called whenever the listing data reloads, so callers can reconcile
  // optimistic UI state (e.g. status toggles) against the server response.
  onItemsLoaded?: (items: NewsletterListingItem[]) => void;
};

export type ListingActionHelpers = {
  refresh: () => void;
  navigate: (path: string) => void;
  location: { pathname: string };
};

const trashLabels = {
  one: __('1 email was moved to the trash.', 'mailpoet'),
  many: __('%1$d emails were moved to the trash.', 'mailpoet'),
};
const deleteLabels = {
  one: __('1 email was permanently deleted.', 'mailpoet'),
  many: __('%1$d emails were permanently deleted.', 'mailpoet'),
};
const restoreLabels = {
  one: __('1 email has been restored from the Trash.', 'mailpoet'),
  many: __('%1$d emails have been restored from the Trash.', 'mailpoet'),
};

// `export_stats` is async: the endpoint only queues a task. Mirror the legacy
// listing — tell the user the export is queued, then poll the task and trigger
// the download once the file is ready.
function handleExportStatsResult(
  result: NewslettersBulkResult,
  format: string,
): void {
  if (!result.task_id) {
    MailPoet.Notice.error(__('Could not start the export.', 'mailpoet'), {
      scroll: true,
    });
    return;
  }
  MailPoet.Notice.success(
    __(
      'Export queued. The download will start automatically when it is ready.',
      'mailpoet',
    ),
    { timeout: 6000 },
  );
  pollExportStatus(result.task_id, {
    onComplete: (status) => {
      if (!status.exportFileURL) {
        MailPoet.Notice.error(
          __('The export file could not be generated.', 'mailpoet'),
          { scroll: true },
        );
        return;
      }
      MailPoet.trackEvent('Email statistics export completed', {
        'File Format': format,
        'Export Type': 'bulk',
      });
      window.location.href = status.exportFileURL;
    },
    onError: (message) => {
      MailPoet.Notice.error(message, { scroll: true });
    },
  });
}

function actionSuccessNotice(
  action: NewslettersBulkAction,
  count: number,
): void {
  const formatted = formatCount(count);
  if (action === 'trash') {
    MailPoet.Notice.success(
      count === 1
        ? trashLabels.one
        : trashLabels.many.replace('%1$d', formatted),
    );
  } else if (action === 'delete') {
    MailPoet.Notice.success(
      count === 1
        ? deleteLabels.one
        : deleteLabels.many.replace('%1$d', formatted),
    );
  } else if (action === 'restore') {
    MailPoet.Notice.success(
      count === 1
        ? restoreLabels.one
        : restoreLabels.many.replace('%1$d', formatted),
    );
  }
}

export function NewslettersListing({
  type,
  baseUrl,
  parentId,
  fields,
  defaultFields,
  itemActions,
  defaultSort,
  emptyState,
  supportsExportStats = false,
  supportsBulkActions = true,
  getItemId,
  onItemsLoaded,
}: NewslettersListingProps) {
  const location = useLocation();
  const navigate = useNavigate();
  const allowedStatuses = useMemo(() => getAllowedStatuses(type), [type]);
  const legacyGroupFilter = useMemo(
    () => ({ key: 'status', values: allowedStatuses }),
    [allowedStatuses],
  );
  const hashState = useMemo(
    () =>
      parseHash(
        window.location.hash,
        baseUrl,
        SUPPORTED_GROUPS,
        legacyGroupFilter,
      ),
    [baseUrl, legacyGroupFilter],
  );
  const [group, setGroup] = useState<Group>(hashState.group ?? 'all');
  const [selection, setSelection] = useState<string[]>([]);
  const [mailerExtras, setMailerExtras] = useState<{
    method: string | null;
    log: NewsletterMailerLog;
  }>({ method: null, log: { status: '' } });

  const sortableFieldIds = useMemo(
    () => fields.filter((field) => field.enableSorting).map(({ id }) => id),
    [fields],
  );

  const [defaultViewBase] = useState<View>(() => ({
    type: 'table',
    perPage: listingPerPage,
    page: 1,
    sort: defaultSort,
    fields: defaultFields,
    // `fields` always leads with the subject/name column; that is the row
    // title. `defaultFields` lists only the *other* visible columns, so the
    // title renders once and is never duplicated as a regular column.
    titleField: fields[0]?.id,
    showTitle: true,
  }));
  const getPreferredView = useCallback(
    () =>
      getDataViewsPreference(`newsletters-${type}`, defaultViewBase, fields),
    [defaultViewBase, fields, type],
  );
  const [initialView] = useState<View>(() => {
    const preferredView = getPreferredView();
    return {
      ...preferredView,
      perPage: hashState.perPage ?? preferredView.perPage,
      page: hashState.page ?? 1,
      search: hashState.search,
      sort: sanitizeSort(
        {
          field:
            hashState.orderby ?? preferredView.sort?.field ?? defaultSort.field,
          direction:
            hashState.order ??
            preferredView.sort?.direction ??
            defaultSort.direction,
        },
        sortableFieldIds,
        defaultSort,
      ),
      filters: requestFilterToViewFilters(
        hashFilterToRequestFilter(hashState.filter ?? {}, allowedStatuses),
      ),
    };
  });

  const load = useCallback(
    (params: ListingQueryParams, signal?: AbortSignal) => {
      const listingParams: NewslettersListingParams = {
        ...params,
        group,
        type,
      };
      if (parentId !== undefined) listingParams.parent_id = parentId;
      return getNewsletters(listingParams, signal);
    },
    [group, parentId, type],
  );

  const toRequestFilter = useCallback(
    (viewFilters: View['filters']) =>
      viewFiltersToRequestFilter(viewFilters, allowedStatuses),
    [allowedStatuses],
  );

  const {
    view,
    setView,
    onChangeView,
    items,
    meta,
    filters,
    groups,
    responseVersion,
    isLoading,
    error: loadError,
    clearError: clearLoadError,
    refresh,
  } = useDataViewsQuery<NewsletterListingItem>({
    initialView,
    load,
    columnMeta: (rows) => ({
      has_several_lists: hasSeveralLists(
        rows.map((row) => row.segments.map(({ id }) => id)),
      ),
    }),
    extraParams: (currentView) =>
      filterToExtraParams(toRequestFilter(currentView.filters)),
  });

  const requestFilter = useMemo(
    () => toRequestFilter(view.filters),
    [toRequestFilter, view.filters],
  );

  const pruneArmedAfterRef = useRef(0);
  const responseVersionRef = useRef(responseVersion);
  responseVersionRef.current = responseVersion;
  const viewRef = useRef(view);
  viewRef.current = view;

  // Mailer + cron envelope info is dispatched through `checkMailerStatus` /
  // `checkCronStatus` every time the listing reloads. The REST endpoint
  // exposes those values through a module-level subscription so we keep the
  // side-effect wiring identical from the UI's perspective.
  useEffect(
    () =>
      onNewslettersListingExtras((extras) => {
        const mtaLog = toNewsletterMailerLog(extras.mta_log);
        const adapted = { meta: { ...extras, mta_log: mtaLog } };
        checkMailerStatus(adapted);
        checkCronStatus(adapted);
        setMailerExtras({ method: extras.mta_method ?? null, log: mtaLog });
      }),
    [],
  );

  useEffect(() => {
    onItemsLoaded?.(items);
  }, [items, onItemsLoaded]);

  // Auto-refresh on WP heartbeat tick, but skip refreshes while the user has
  // an active selection so we don't yank rows out from under a bulk action.
  useEffect(() => {
    const handler = (): void => {
      if (selection.length === 0) refresh();
    };
    jQuery(document).on('heartbeat-tick.mailpoet-listing', handler);
    return () => {
      jQuery(document).off('heartbeat-tick.mailpoet-listing', handler);
    };
  }, [refresh, selection.length]);

  useEffect(() => {
    // Compare against the preference-merged defaults, resolved at write time
    // (not the hardcoded ones, not a mount-time snapshot), so reloading a URL
    // without explicit params resolves to the same view it was written from.
    const preferredView = getPreferredView();
    const hash = buildHash(
      baseUrl,
      group,
      view,
      requestFilterToHashFilter(requestFilter),
      {
        sort: preferredView.sort?.field ?? defaultSort.field,
        order: preferredView.sort?.direction ?? defaultSort.direction,
        perPage: preferredView.perPage ?? listingPerPage,
      },
    );
    if (window.location.hash !== hash) {
      window.history.replaceState(null, '', hash);
    }
  }, [
    baseUrl,
    defaultSort.direction,
    defaultSort.field,
    getPreferredView,
    group,
    requestFilter,
    view,
  ]);

  useEffect(() => {
    const applyHash = (): void => {
      const next = parseHash(
        window.location.hash,
        baseUrl,
        SUPPORTED_GROUPS,
        legacyGroupFilter,
      );
      setGroup(next.group ?? 'all');
      setSelection([]);
      clearLoadError();
      pruneArmedAfterRef.current = responseVersionRef.current;
      // Fill hash segments the URL omits from the preference-merged defaults
      // (not the in-memory view) so back/forward resolves a URL exactly like
      // reopening it.
      const preferredView = getPreferredView();
      setView((currentView) => ({
        ...currentView,
        page: next.page ?? 1,
        perPage: next.perPage ?? preferredView.perPage,
        search: next.search ?? '',
        sort: sanitizeSort(
          {
            field:
              next.orderby ?? preferredView.sort?.field ?? defaultSort.field,
            direction:
              next.order ??
              preferredView.sort?.direction ??
              defaultSort.direction,
          },
          sortableFieldIds,
          { field: defaultSort.field, direction: defaultSort.direction },
        ),
        filters: requestFilterToViewFilters(
          hashFilterToRequestFilter(next.filter ?? {}, allowedStatuses),
        ),
      }));
    };
    window.addEventListener('hashchange', applyHash);
    return () => window.removeEventListener('hashchange', applyHash);
  }, [
    allowedStatuses,
    baseUrl,
    clearLoadError,
    defaultSort.direction,
    defaultSort.field,
    getPreferredView,
    legacyGroupFilter,
    setView,
    sortableFieldIds,
  ]);

  const listingParams = useMemo<NewslettersBulkScope>(
    () => ({
      type,
      group,
      filter: requestFilter,
      search: view.search ?? '',
      parent_id: parentId,
    }),
    [group, parentId, requestFilter, type, view.search],
  );

  const handleApiError = useCallback((error: NewsletterApiError) => {
    MailPoet.Notice.error(
      error.message ||
        __('The action could not be completed. Please try again.', 'mailpoet'),
      { scroll: true },
    );
  }, []);

  const executeBulkAction = useCallback(
    async (
      action: NewslettersBulkAction,
      selectedIds: number[],
      selectAll = false,
      extra: Record<string, unknown> = {},
      scope: NewslettersBulkScope = listingParams,
    ): Promise<void> => {
      if (selectedIds.length === 0 && !selectAll) return;
      try {
        const response = await bulkAction(
          action,
          { ...scope, selection: selectedIds, select_all: selectAll },
          extra,
        );
        setSelection([]);
        if (action === 'export_stats') {
          const format =
            typeof extra.format === 'string' ? extra.format : 'csv';
          handleExportStatsResult(response.data, format);
          return;
        }
        actionSuccessNotice(action, response.data.count);
        refresh();
      } catch (error) {
        handleApiError(error as NewsletterApiError);
      }
    },
    [handleApiError, listingParams, refresh],
  );

  const runBulkAction = useCallback(
    async (
      action: NewslettersBulkAction,
      targets: NewsletterListingItem[],
      extra: Record<string, unknown> = {},
    ): Promise<void> => {
      const selectedIds = targets
        .map((item) => Number(item.id))
        .filter((id) => Number.isFinite(id));
      await executeBulkAction(action, selectedIds, false, extra);
    },
    [executeBulkAction],
  );

  const handleViewChange = useCallback(
    (nextView: View) => {
      setSelection([]);
      onChangeView(nextView);
    },
    [onChangeView],
  );
  const persistedViewChange = usePersistedDataViewsPreference(
    `newsletters-${type}`,
    view,
    handleViewChange,
  );
  const isListFilterActive = hasActiveFilter(view.filters, SEGMENTS_FIELD);
  const emptyFieldIds = useMemo(
    () =>
      meta.has_several_lists || isListFilterActive ? [] : [SEGMENTS_FIELD],
    [meta.has_several_lists, isListFilterActive],
  );
  const displayed = useHiddenEmptyFields(
    `newsletters-${type}`,
    view,
    persistedViewChange,
    emptyFieldIds,
  );

  const handleSelectionChange = useCallback(
    (nextSelection: SetStateAction<string[]>): void => {
      setSelection(nextSelection);
    },
    [],
  );

  const activeTab = getActiveStatusTab(
    group,
    view.filters,
    STATUS_FIELD,
    allowedStatuses,
  );

  const handleTabSelect = useCallback(
    (tab: string): void => {
      const change = getTabChange(tab, group, view.filters, STATUS_FIELD);
      if (!change) return;
      setGroup(change.group);
      setSelection([]);
      clearLoadError();
      setView((currentView) => ({
        ...currentView,
        page: 1,
        filters: change.filters,
      }));
    },
    [clearLoadError, group, setView, view.filters],
  );

  const groupCounts = useMemo(() => {
    const counts: Record<string, number | null> = { all: null, trash: null };
    (groups ?? []).forEach((entry: ListingGroup) => {
      if (entry.name in counts) {
        counts[entry.name] = entry.count;
      }
    });
    return counts;
  }, [groups]);

  // If the user is in trash with no items and no filters/search active, bounce
  // them back to All.
  useEffect(() => {
    if (
      group === 'trash' &&
      !isLoading &&
      !loadError &&
      groupCounts.trash === 0 &&
      !view.search &&
      Object.keys(requestFilter).length === 0
    ) {
      setGroup('all');
      setSelection([]);
      setView((currentView) => ({ ...currentView, page: 1 }));
    }
  }, [
    group,
    groupCounts.trash,
    isLoading,
    loadError,
    requestFilter,
    setView,
    view.search,
  ]);

  const tabs = useMemo(
    () => groupsToTabs(groups ?? [], group),
    [group, groups],
  );

  const actionHelpers = useMemo<ListingActionHelpers>(
    () => ({
      refresh,
      navigate: (path) => navigate(path),
      location: { pathname: location.pathname },
    }),
    [location.pathname, navigate, refresh],
  );

  const baseBulkActions = useMemo<Action<NewsletterListingItem>[]>(() => {
    const list: Action<NewsletterListingItem>[] = [
      {
        id: 'trash',
        label: _x('Trash', 'verb', 'mailpoet'),
        isPrimary: true,
        context: 'list',
        supportsBulk: supportsBulkActions,
        isEligible: () => group !== 'trash',
        callback: (targets) => {
          void runBulkAction('trash', targets);
        },
      },
      {
        id: 'restore',
        label: __('Restore', 'mailpoet'),
        isPrimary: true,
        context: 'list',
        supportsBulk: supportsBulkActions,
        isEligible: () => group === 'trash',
        callback: (targets) => {
          void runBulkAction('restore', targets);
        },
      },
      {
        id: 'delete',
        label: __('Delete permanently', 'mailpoet'),
        context: 'list',
        supportsBulk: supportsBulkActions,
        isEligible: () => group === 'trash',
        callback: (targets) => {
          void runBulkAction('delete', targets);
        },
      },
    ];
    if (supportsExportStats) {
      list.push({
        id: 'export_stats',
        label: __('Export statistics', 'mailpoet'),
        context: 'list',
        supportsBulk: supportsBulkActions,
        // Only sent emails have statistics to export.
        isEligible: (item) => group !== 'trash' && item.status === 'sent',
        callback: (targets) => {
          void runBulkAction('export_stats', targets, { format: 'csv' });
        },
      });
    }
    return list;
  }, [group, runBulkAction, supportsBulkActions, supportsExportStats]);

  const actions = useMemo<Action<NewsletterListingItem>[]>(() => {
    const extra = itemActions ? itemActions(actionHelpers) : [];
    return [...extra, ...baseBulkActions];
  }, [actionHelpers, baseBulkActions, itemActions]);

  const paginationInfo = useMemo(
    () => ({ totalItems: meta.count, totalPages: meta.pages }),
    [meta],
  );

  const handleEmptyTrash = useCallback(() => {
    // Empty Trash clears the whole trash for this email type, ignoring any
    // active search term or list filter that scopes the current view.
    void executeBulkAction(
      'delete',
      [],
      true,
      {},
      {
        type,
        group: 'trash',
        parent_id: parentId,
      },
    );
  }, [executeBulkAction, parentId, type]);

  // Memoise on the option content so a reload that returns the same lists
  // does not hand DataViews a new field set.
  const segmentOptions = filters.segment;
  const segmentElementsKey = JSON.stringify(segmentOptions ?? []);
  const segmentElements = useMemo(
    () => buildSegmentElements(segmentOptions),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [segmentElementsKey],
  );

  // Status labels carry the global per-status counts from the latest response.
  const [statusLabels, setStatusLabels] = useState<Record<string, string>>({});
  useEffect(() => {
    const next = (filters.status ?? []).reduce<Record<string, string>>(
      (labels, option) =>
        option.value
          ? { ...labels, [String(option.value)]: option.label }
          : labels,
      {},
    );
    if (Object.keys(next).length === 0) return;
    setStatusLabels((current) =>
      JSON.stringify(current) === JSON.stringify(next) ? current : next,
    );
  }, [filters.status]);

  const listingFields = useMemo(
    () => applyFilterConfig(fields, { segmentElements, statusLabels }),
    [fields, segmentElements, statusLabels],
  );

  // List ids from the URL that are no longer selectable (a deleted list) are
  // dropped once a listing response has arrived, because the options are only
  // known from it.
  useEffect(() => {
    if (
      !shouldPruneAfterResponse(responseVersion, pruneArmedAfterRef.current)
    ) {
      return;
    }
    pruneArmedAfterRef.current = Infinity;
    const pruned = pruneUnknownIds(toRequestFilter(viewRef.current.filters), {
      segments: segmentElements.map((element) => element.value),
    });
    if (!pruned) return;
    setSelection([]);
    setView((currentView) => ({
      ...currentView,
      filters: requestFilterToViewFilters(pruned),
      page: 1,
    }));
  }, [responseVersion, segmentElements, setView, toRequestFilter]);

  // The `all` group already aggregates every non-trash status, so summing all
  // groups would double-count. The listing is empty only when both `all` and
  // `trash` are known and report zero.
  const isEmpty = useMemo(() => {
    const { all, trash } = groupCounts;
    if (all === null || trash === null) return false;
    return all === 0 && trash === 0;
  }, [groupCounts]);

  if (isEmpty && emptyState) {
    return <>{emptyState(0)}</>;
  }

  return (
    <div>
      {mailerExtras.method && (
        <MailerError
          mtaMethod={mailerExtras.method}
          mtaLog={mailerExtras.log as unknown as MtaLog}
        />
      )}

      {loadError && (
        <Notice status="error" onRemove={clearLoadError}>
          {loadError === 'Failed to load data.'
            ? __('Failed to load emails.', 'mailpoet')
            : loadError}
        </Notice>
      )}

      <Categories
        className="mailpoet-dataviews__tabs mailpoet-newsletters-dataviews__tabs"
        categories={tabs}
        active={activeTab}
        onSelect={handleTabSelect}
      />

      <div
        className="mailpoet-dataviews mailpoet-newsletters-dataviews mailpoet-listing"
        data-automation-id={`newsletters_listing_${type}`}
      >
        <DataViews<NewsletterListingItem>
          data={items}
          fields={listingFields}
          view={displayed.view}
          onChangeView={displayed.onChangeView}
          actions={actions}
          paginationInfo={paginationInfo}
          defaultLayouts={{ table: {} }}
          getItemId={(item) => (getItemId ? getItemId(item) : String(item.id))}
          selection={selection}
          onChangeSelection={handleSelectionChange}
          isLoading={isLoading}
          empty={
            <p>
              {view.search || Object.keys(requestFilter).length > 0
                ? __('No emails found.', 'mailpoet')
                : __(
                    "Nothing here yet! But, don't fret - there's no reason to get upset. Pretty soon, you’ll be sending emails faster than a turbo-jet.",
                    'mailpoet',
                  )}
            </p>
          }
        >
          <div className="mailpoet-dataviews__toolbar mailpoet-newsletters-dataviews__toolbar">
            <DataViews.Search label={__('Search', 'mailpoet')} />
            <DataViews.FiltersToggle />
            {group === 'trash' && (
              <Button
                variant="secondary"
                size="compact"
                data-automation-id="empty_trash"
                onClick={handleEmptyTrash}
              >
                {__('Empty Trash', 'mailpoet')}
              </Button>
            )}
            <div className="mailpoet-dataviews__toolbar-end">
              <DataViews.ViewConfig />
            </div>
          </div>
          <DataViews.FiltersToggled className="mailpoet-dataviews__filters" />
          <DataViews.Layout />
          <DataViews.Footer />
        </DataViews>
      </div>
    </div>
  );
}
