import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { DataViews, type Action, type View } from '@wordpress/dataviews';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import {
  Button,
  Dropdown,
  MenuGroup,
  MenuItem,
  Modal,
} from '@wordpress/components';
import { EmptyState, Notice } from '@wordpress/ui';
import { Categories } from 'common/categories/categories';
import {
  filterToExtraParams,
  getDataViewsPreference,
  getSingleFilterValue,
  groupsToTabs,
  usePersistedDataViewsPreference,
  useDataViewsQuery,
  type ListingQueryParams,
} from 'common/dataviews';
import { PageHeader } from 'common/page-header';
import { TopBarWithBoundary } from 'common/top-bar/top-bar';
import {
  createPreset,
  deletePreset,
  duplicateBuiltInPreset,
  duplicatePreset,
  getPresets,
  getTrashedPresetIds,
  isSavedPreset,
  renamePreset,
  restorePreset,
  trashPreset,
  type ListedPreset,
  type PresetsGroup,
  type SavedPreset,
} from './api';
import {
  createClassicTemplate,
  getClassicTemplateEditUrl,
  getClassicTemplates,
  importClassicTemplate,
  type ClassicTemplate,
} from './classic-api';
import { ClassicTemplates } from './classic-templates';
import { presetFields, SOURCE_FIELD } from './fields';
import { PresetNameForm, PresetPreviewModal } from './modals';

const PREFERENCE_KEY = 'email-templates-presets';

const DEFAULT_VIEW: View = {
  type: 'grid',
  perPage: 20,
  page: 1,
  sort: { field: 'updated_at', direction: 'desc' },
  fields: ['source', 'category', 'author', 'updated_at'],
  titleField: 'title',
  mediaField: 'thumbnail',
  descriptionField: 'description',
  showTitle: true,
  showMedia: true,
  showDescription: true,
  layout: { previewSize: 240 },
};

type NoticeState = {
  status: 'success' | 'error';
  message: string;
  // Presets that can be restored from the notice.
  undoIds?: number[];
};

function errorMessage(error: unknown): string {
  return (
    (error as Error)?.message ||
    __('The action could not be completed. Please try again.', 'mailpoet')
  );
}

// Waits for every request, then throws the first failure.
async function settleAll(requests: Promise<void>[]): Promise<void> {
  const results = await Promise.allSettled(requests);
  const failed = results.find(
    (result): result is PromiseRejectedResult => result.status === 'rejected',
  );
  if (failed) throw failed.reason;
}

type Tab = PresetsGroup | 'classic';

// Both sources selected is the same as no filter.
function sourceToFilter(filters: View['filters']): Record<string, unknown> {
  const source = getSingleFilterValue(filters, SOURCE_FIELD);
  return source ? { source } : {};
}

// Users who always pick the classic editor see their templates first.
const isClassicFirst = !!window.mailpoet_email_templates_classic_first;

export function EmailTemplatesPage() {
  const [tab, setTab] = useState<Tab>(isClassicFirst ? 'classic' : 'all');
  const group: PresetsGroup = tab === 'trash' ? 'trash' : 'all';
  const [classicTemplates, setClassicTemplates] = useState<ClassicTemplate[]>(
    [],
  );
  const [isLoadingClassic, setIsLoadingClassic] = useState(true);
  const [isEmptyingTrash, setIsEmptyingTrash] = useState(false);
  const [notice, setNotice] = useState<NoticeState | null>(null);
  const [previewTarget, setPreviewTarget] = useState<ListedPreset | null>(null);
  const [addModal, setAddModal] = useState<'preset' | 'classic' | null>(null);
  const importInput = useRef<HTMLInputElement>(null);
  const [initialView] = useState<View>(() =>
    getDataViewsPreference(PREFERENCE_KEY, DEFAULT_VIEW, presetFields),
  );

  const load = useCallback(
    (params: ListingQueryParams, signal?: AbortSignal) =>
      getPresets({ ...params, group }, signal),
    [group],
  );

  const {
    view,
    setView,
    items,
    meta,
    groups,
    isLoading,
    error: loadError,
    onChangeView,
    clearError,
    refresh,
  } = useDataViewsQuery<ListedPreset>({
    initialView,
    load,
    extraParams: (currentView) =>
      filterToExtraParams(sourceToFilter(currentView.filters)),
  });
  const handleViewChange = usePersistedDataViewsPreference(
    PREFERENCE_KEY,
    view,
    onChangeView,
  );

  // An older load can finish after a newer one, so only the latest one counts.
  const latestClassicLoad = useRef(0);
  const loadClassicTemplates = useCallback(() => {
    latestClassicLoad.current += 1;
    const loadId = latestClassicLoad.current;
    const isLatest = () => loadId === latestClassicLoad.current;
    setIsLoadingClassic(true);
    getClassicTemplates()
      .then((templates) => {
        if (isLatest()) setClassicTemplates(templates);
      })
      .catch((error) => {
        if (isLatest()) {
          setNotice({ status: 'error', message: errorMessage(error) });
        }
      })
      .finally(() => {
        if (isLatest()) setIsLoadingClassic(false);
      });
  }, []);

  useEffect(loadClassicTemplates, [loadClassicTemplates]);

  const showClassicNotice = useCallback(
    (status: NoticeState['status'], message: string) =>
      setNotice({ status, message }),
    [],
  );

  const counts = useMemo(() => {
    const result: Record<PresetsGroup, number> = { all: 0, trash: 0 };
    (groups ?? []).forEach(({ name, count }) => {
      if (name === 'all' || name === 'trash') result[name] = count;
    });
    return result;
  }, [groups]);

  const tabs = useMemo(() => {
    const labels: Record<string, string> = {
      all: __('Presets', 'mailpoet'),
      trash: __('Trash', 'mailpoet'),
    };
    const presetTabs = groupsToTabs(
      (groups ?? []).map((item) => ({
        ...item,
        label: labels[item.name] ?? item.name,
      })),
      tab,
    );
    const classicTab = {
      name: 'classic',
      label: __('Classic templates', 'mailpoet'),
      count: classicTemplates.length,
      automationId: 'filters_classic',
      className: 'mailpoet-dataviews-group-classic',
    };
    if (isClassicFirst) return [classicTab, ...presetTabs];
    // Trash stays last, next to the presets it belongs to.
    const trashIndex = presetTabs.findIndex((item) => item.name === 'trash');
    return trashIndex === -1
      ? [...presetTabs, classicTab]
      : [
          ...presetTabs.slice(0, trashIndex),
          classicTab,
          ...presetTabs.slice(trashIndex),
        ];
  }, [tab, groups, classicTemplates.length]);

  const switchTab = (next: string) => {
    if (next !== 'all' && next !== 'trash' && next !== 'classic') return;
    if (next === tab) return;
    setTab(next);
    if (next !== 'classic') {
      setView((current) => ({ ...current, page: 1 }));
    }
  };

  const runForEach = useCallback(
    async (
      presets: SavedPreset[],
      run: (id: number) => Promise<void>,
    ): Promise<boolean> => {
      try {
        await settleAll(presets.map((preset) => run(preset.id)));
        return true;
      } catch (error) {
        setNotice({ status: 'error', message: errorMessage(error) });
        return false;
      } finally {
        refresh();
      }
    },
    [refresh],
  );

  const handleTrash = useCallback(
    async (presets: SavedPreset[]) => {
      if (!(await runForEach(presets, trashPreset))) return;
      setNotice({
        status: 'success',
        message:
          presets.length === 1
            ? sprintf(
                /* translators: %s is the preset name */
                __('"%s" moved to the Trash.', 'mailpoet'),
                presets[0].title,
              )
            : sprintf(
                /* translators: %d is the number of presets */
                _n(
                  '%d preset moved to the Trash.',
                  '%d presets moved to the Trash.',
                  presets.length,
                  'mailpoet',
                ),
                presets.length,
              ),
        undoIds: presets.map((preset) => preset.id),
      });
    },
    [runForEach],
  );

  const handleUndoTrash = async (ids: number[]) => {
    setNotice(null);
    try {
      await settleAll(ids.map((id) => restorePreset(id)));
    } catch (error) {
      setNotice({ status: 'error', message: errorMessage(error) });
    } finally {
      refresh();
    }
  };

  const handleRestore = useCallback(
    async (presets: SavedPreset[]) => {
      if (!(await runForEach(presets, restorePreset))) return;
      setNotice({
        status: 'success',
        message: sprintf(
          /* translators: %d is the number of presets */
          _n(
            '%d preset restored from the Trash.',
            '%d presets restored from the Trash.',
            presets.length,
            'mailpoet',
          ),
          presets.length,
        ),
      });
    },
    [runForEach],
  );

  const handleDelete = useCallback(
    async (presets: SavedPreset[]) => {
      if (
        // eslint-disable-next-line no-alert -- the same confirm as the other listings
        !window.confirm(
          sprintf(
            /* translators: %d is the number of presets */
            _n(
              'Delete %d preset permanently? This cannot be undone.',
              'Delete %d presets permanently? This cannot be undone.',
              presets.length,
              'mailpoet',
            ),
            presets.length,
          ),
        )
      ) {
        return;
      }
      if (!(await runForEach(presets, deletePreset))) return;
      setNotice({
        status: 'success',
        message: sprintf(
          /* translators: %d is the number of presets */
          _n(
            '%d preset permanently deleted.',
            '%d presets permanently deleted.',
            presets.length,
            'mailpoet',
          ),
          presets.length,
        ),
      });
    },
    [runForEach],
  );

  const handleEmptyTrash = async () => {
    if (
      // eslint-disable-next-line no-alert -- the same confirm as the other listings
      !window.confirm(
        __(
          'Delete all presets in the Trash permanently? This cannot be undone.',
          'mailpoet',
        ),
      )
    ) {
      return;
    }
    // Undo during the delete would restore presets that are about to go.
    setNotice(null);
    setIsEmptyingTrash(true);
    try {
      const ids = await getTrashedPresetIds();
      await settleAll(ids.map((id) => deletePreset(id)));
      setNotice({
        status: 'success',
        message: __('The Trash was emptied.', 'mailpoet'),
      });
    } catch (error) {
      setNotice({ status: 'error', message: errorMessage(error) });
    } finally {
      setIsEmptyingTrash(false);
      refresh();
    }
  };

  // Resolves to false when the copy could not be made.
  const handleDuplicate = useCallback(
    async (preset: ListedPreset, openEditor = false): Promise<boolean> => {
      try {
        const copy = isSavedPreset(preset)
          ? await duplicatePreset(preset.id)
          : await duplicateBuiltInPreset(preset.id);
        if (openEditor) {
          window.location.href = copy.edit_url;
          return true;
        }
        setNotice({
          status: 'success',
          message: sprintf(
            /* translators: %s is the name of the new preset */
            __('Preset duplicated as "%s".', 'mailpoet'),
            copy.title,
          ),
        });
        return true;
      } catch (error) {
        setNotice({ status: 'error', message: errorMessage(error) });
        return false;
      } finally {
        refresh();
      }
    },
    [refresh],
  );

  const handleCreate = useCallback(async (title: string): Promise<boolean> => {
    try {
      const preset = await createPreset(title);
      window.location.href = preset.edit_url;
      return true;
    } catch (error) {
      setNotice({ status: 'error', message: errorMessage(error) });
      return false;
    }
  }, []);

  const handleCreateClassic = useCallback(
    async (name: string): Promise<boolean> => {
      let template: ClassicTemplate;
      try {
        template = await createClassicTemplate(name);
      } catch (error) {
        setNotice({ status: 'error', message: errorMessage(error) });
        return false;
      }
      try {
        window.location.href = await getClassicTemplateEditUrl(template.id);
      } catch {
        setNotice({
          status: 'error',
          message: __(
            'The template was created, but the editor could not be opened. You can find it in Classic templates.',
            'mailpoet',
          ),
        });
        loadClassicTemplates();
      }
      return true;
    },
    [loadClassicTemplates],
  );

  const handleImportClassic = async (file: File) => {
    try {
      const template = await importClassicTemplate(file);
      setNotice({
        status: 'success',
        message: sprintf(
          /* translators: %s is the name of the imported template */
          __('Template "%s" imported.', 'mailpoet'),
          template.name,
        ),
      });
      setTab('classic');
    } catch (error) {
      setNotice({ status: 'error', message: errorMessage(error) });
    } finally {
      loadClassicTemplates();
    }
  };

  const handleRename = useCallback(
    async (preset: SavedPreset, title: string): Promise<boolean> => {
      try {
        await renamePreset(preset.id, title);
        setNotice({
          status: 'success',
          message: __('Preset renamed.', 'mailpoet'),
        });
        refresh();
        return true;
      } catch (error) {
        setNotice({ status: 'error', message: errorMessage(error) });
        return false;
      }
    },
    [refresh],
  );

  // Eligibility follows the row, so rows left from the previous tab while
  // the next one loads never offer the wrong actions.
  const actions = useMemo<Action<ListedPreset>[]>(() => {
    const isTrashed = (preset: ListedPreset) =>
      isSavedPreset(preset) && preset.status === 'trash';
    const isActive = (preset: ListedPreset) => !isTrashed(preset);
    const isActiveSaved = (preset: ListedPreset) =>
      isSavedPreset(preset) && isActive(preset);
    const isBuiltIn = (preset: ListedPreset) => !isSavedPreset(preset);
    return [
      {
        id: 'edit',
        label: __('Edit', 'mailpoet'),
        isPrimary: true,
        icon: 'edit',
        supportsBulk: false,
        isEligible: isActiveSaved,
        callback: ([preset]) => {
          if (isSavedPreset(preset)) window.location.href = preset.edit_url;
        },
      },
      {
        id: 'duplicate-and-edit',
        label: __('Duplicate and edit', 'mailpoet'),
        isPrimary: true,
        icon: 'edit',
        supportsBulk: false,
        isEligible: isBuiltIn,
        callback: ([preset]) => void handleDuplicate(preset, true),
      },
      {
        id: 'preview',
        label: __('Preview', 'mailpoet'),
        supportsBulk: false,
        isEligible: isActive,
        callback: ([preset]) => setPreviewTarget(preset),
      },
      {
        id: 'duplicate',
        label: __('Duplicate', 'mailpoet'),
        supportsBulk: false,
        isEligible: isActive,
        callback: ([preset]) => void handleDuplicate(preset),
      },
      {
        id: 'rename',
        label: __('Rename', 'mailpoet'),
        supportsBulk: false,
        isEligible: isActiveSaved,
        modalHeader: __('Rename preset', 'mailpoet'),
        modalFocusOnMount: 'firstContentElement',
        RenderModal: ({ items: [preset], closeModal }) =>
          isSavedPreset(preset) ? (
            <PresetNameForm
              defaultTitle={preset.title}
              submitLabel={__('Save', 'mailpoet')}
              onSubmit={(title) => handleRename(preset, title)}
              onClose={() => closeModal?.()}
            />
          ) : null,
      },
      {
        id: 'trash',
        label: _x('Trash', 'verb', 'mailpoet'),
        isPrimary: true,
        isDestructive: true,
        supportsBulk: false,
        isEligible: isActiveSaved,
        callback: (presets) => void handleTrash(presets.filter(isSavedPreset)),
      },
      {
        id: 'restore',
        label: __('Restore', 'mailpoet'),
        isPrimary: true,
        icon: 'backup',
        supportsBulk: false,
        isEligible: isTrashed,
        callback: (presets) =>
          void handleRestore(presets.filter(isSavedPreset)),
      },
      {
        id: 'delete',
        label: __('Delete permanently', 'mailpoet'),
        isDestructive: true,
        supportsBulk: false,
        isEligible: isTrashed,
        callback: (presets) => void handleDelete(presets.filter(isSavedPreset)),
      },
    ];
  }, [handleDelete, handleDuplicate, handleRename, handleRestore, handleTrash]);

  let emptyMessage: string = __(
    'No presets yet. Save an email as a preset from the email editor or the Emails page.',
    'mailpoet',
  );
  // The Trash ignores the Source filter, so only a search narrows it.
  if (group === 'trash') {
    emptyMessage = view.search
      ? __('No presets found.', 'mailpoet')
      : __('The Trash is empty.', 'mailpoet');
  } else if (view.search || view.filters?.length) {
    emptyMessage = __('No presets found.', 'mailpoet');
  }

  const paginationInfo = useMemo(
    () => ({ totalItems: meta.count, totalPages: meta.pages }),
    [meta],
  );

  return (
    <>
      <TopBarWithBoundary />
      <PageHeader heading={__('Email templates', 'mailpoet')}>
        <Dropdown
          popoverProps={{ placement: 'bottom-end' }}
          renderToggle={({ isOpen, onToggle }) => (
            <Button
              className="page-title-action"
              size="compact"
              onClick={onToggle}
              aria-expanded={isOpen}
              data-automation-id="email_templates_add_new"
            >
              {__('Add new', 'mailpoet')}
            </Button>
          )}
          renderContent={({ onClose }) => (
            <>
              <MenuGroup label={__('Block editor', 'mailpoet')}>
                <MenuItem
                  onClick={() => {
                    onClose();
                    setAddModal('preset');
                  }}
                  data-automation-id="email_templates_add_preset"
                >
                  {__('Add preset', 'mailpoet')}
                </MenuItem>
              </MenuGroup>
              <MenuGroup label={__('Classic editor', 'mailpoet')}>
                <MenuItem
                  onClick={() => {
                    onClose();
                    setAddModal('classic');
                  }}
                  data-automation-id="email_templates_add_classic_template"
                >
                  {__('Add classic template', 'mailpoet')}
                </MenuItem>
                <MenuItem
                  onClick={() => {
                    onClose();
                    importInput.current?.click();
                  }}
                  data-automation-id="email_templates_import_classic_template"
                >
                  {__('Import classic template', 'mailpoet')}
                </MenuItem>
              </MenuGroup>
            </>
          )}
        />
      </PageHeader>
      <input
        ref={importInput}
        type="file"
        accept=".json,application/json"
        hidden
        onChange={(event) => {
          const input = event.target;
          const file = input.files?.[0];
          // Lets the same file be picked again.
          input.value = '';
          if (file) void handleImportClassic(file);
        }}
      />

      {loadError && (
        <Notice.Root intent="error">
          <Notice.Description>{loadError}</Notice.Description>
          <Notice.CloseIconButton onClick={clearError} />
        </Notice.Root>
      )}
      {notice && (
        <Notice.Root intent={notice.status}>
          <Notice.Description>{notice.message}</Notice.Description>
          {notice.undoIds && (
            <Notice.Actions>
              <Notice.ActionButton
                onClick={() => void handleUndoTrash(notice.undoIds ?? [])}
              >
                {__('Undo', 'mailpoet')}
              </Notice.ActionButton>
            </Notice.Actions>
          )}
          <Notice.CloseIconButton onClick={() => setNotice(null)} />
        </Notice.Root>
      )}

      <Categories
        className="mailpoet-dataviews__tabs mailpoet-email-templates-dataviews__tabs"
        categories={tabs}
        active={tab}
        onSelect={switchTab}
      />

      {tab === 'classic' ? (
        <ClassicTemplates
          templates={classicTemplates}
          isLoading={isLoadingClassic}
          refresh={loadClassicTemplates}
          onNotice={showClassicNotice}
        />
      ) : (
        <div
          className="mailpoet-dataviews mailpoet-email-templates-dataviews"
          data-automation-id="email_templates_listing"
        >
          <DataViews<ListedPreset>
            data={items}
            fields={presetFields}
            view={view}
            onChangeView={handleViewChange}
            actions={actions}
            paginationInfo={paginationInfo}
            defaultLayouts={{ grid: {} }}
            getItemId={(item) => String(item.id)}
            onClickItem={(preset) => {
              if (isSavedPreset(preset)) {
                window.location.href = preset.edit_url;
              } else {
                setPreviewTarget(preset);
              }
            }}
            isItemClickable={(preset) =>
              !isSavedPreset(preset) || preset.status !== 'trash'
            }
            isLoading={isLoading}
            empty={
              <EmptyState.Root>
                <EmptyState.Description>{emptyMessage}</EmptyState.Description>
              </EmptyState.Root>
            }
          >
            <div className="mailpoet-dataviews__toolbar">
              {/* The Source filter is primary, so it is always shown here. */}
              {group !== 'trash' && <DataViews.FiltersToggled />}
              <div className="mailpoet-dataviews__toolbar-end">
                {group === 'trash' && counts.trash > 0 && (
                  <Button
                    size="compact"
                    variant="secondary"
                    isDestructive
                    isBusy={isEmptyingTrash}
                    disabled={isEmptyingTrash}
                    onClick={() => void handleEmptyTrash()}
                  >
                    {__('Empty Trash', 'mailpoet')}
                  </Button>
                )}
                <DataViews.Search label={__('Search presets', 'mailpoet')} />
                <DataViews.ViewConfig />
              </div>
            </div>

            <DataViews.Layout />
            <DataViews.Footer />
          </DataViews>
        </div>
      )}

      {addModal === 'preset' && (
        <Modal
          title={__('Add preset', 'mailpoet')}
          onRequestClose={() => setAddModal(null)}
          focusOnMount="firstContentElement"
        >
          <PresetNameForm
            defaultTitle=""
            submitLabel={__('Add preset', 'mailpoet')}
            onSubmit={handleCreate}
            onClose={() => setAddModal(null)}
          />
        </Modal>
      )}
      {addModal === 'classic' && (
        <Modal
          title={__('Add classic template', 'mailpoet')}
          onRequestClose={() => setAddModal(null)}
          focusOnMount="firstContentElement"
        >
          <PresetNameForm
            label={__('Template name', 'mailpoet')}
            defaultTitle=""
            submitLabel={__('Add template', 'mailpoet')}
            onSubmit={handleCreateClassic}
            onClose={() => setAddModal(null)}
          />
        </Modal>
      )}
      {previewTarget && (
        <PresetPreviewModal
          preset={previewTarget}
          onClose={() => setPreviewTarget(null)}
          onDuplicateAndEdit={
            isSavedPreset(previewTarget)
              ? undefined
              : async () => {
                  // On success the editor opens; on failure the notice must not stay behind the modal.
                  if (!(await handleDuplicate(previewTarget, true))) {
                    setPreviewTarget(null);
                  }
                }
          }
        />
      )}
    </>
  );
}
