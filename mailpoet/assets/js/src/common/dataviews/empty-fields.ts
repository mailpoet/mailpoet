import type { Filter, View } from '@wordpress/dataviews';
import { dispatch, select } from '@wordpress/data';
import { store as preferencesStore } from '@wordpress/preferences';
import { useCallback, useMemo, useRef, useState } from 'react';

import { getPreloadedPreference } from '../preferences';
import { getDataViewsPreferenceKey } from './preferences';

// Columns such as Tags or Lists are hidden by default while no row in the
// filtered result would show anything in them. The hidden column stays in the
// saved view, so it comes back as soon as it has content, and a column the
// merchant turns on while it is empty is remembered separately.

const PREFERENCES_SCOPE = 'core/views';

function getShownFieldsKey(name: string): string {
  return `${getDataViewsPreferenceKey(name)}-shown-empty-fields`;
}

function readShownFieldIds(name: string): string[] {
  const key = getShownFieldsKey(name);
  const stored: unknown =
    select(preferencesStore).get(PREFERENCES_SCOPE, key) ??
    getPreloadedPreference<unknown>(PREFERENCES_SCOPE, key);
  return Array.isArray(stored)
    ? stored.filter((id): id is string => typeof id === 'string')
    : [];
}

// Whether a filter on `field` is set. Ignored values don't count when the
// filter includes them ("is any of"); excluding them still filters.
export function hasActiveFilter(
  filters: Filter[] | undefined,
  field: string,
  ignoredValues: readonly string[] = [],
): boolean {
  return (filters ?? []).some((filter) => {
    if (filter.field !== field) return false;
    const ignored = filter.operator === 'isAny' ? ignoredValues : [];
    const values: unknown[] = Array.isArray(filter.value)
      ? filter.value
      : [filter.value];
    return values.some(
      (value) =>
        value !== undefined && value !== '' && !ignored.includes(String(value)),
    );
  });
}

// Whether more than one list appears across the rows.
export function hasSeveralLists(
  listIdsByRow: ReadonlyArray<ReadonlyArray<number | string>>,
): boolean {
  return new Set(listIdsByRow.flat().map(String)).size > 1;
}

export function getHiddenEmptyFieldIds(
  fields: readonly string[],
  emptyFieldIds: readonly string[],
  shownFieldIds: readonly string[],
): string[] {
  return emptyFieldIds.filter(
    (id) => fields.includes(id) && !shownFieldIds.includes(id),
  );
}

type FieldsChange = {
  storedFields: readonly string[];
  nextFields: readonly string[];
  emptyFieldIds: readonly string[];
  shownFieldIds: readonly string[];
};

export function applyFieldsChange({
  storedFields,
  nextFields,
  emptyFieldIds,
  shownFieldIds,
}: FieldsChange): { fields: string[]; shownFieldIds: string[] } {
  const hiddenIds = getHiddenEmptyFieldIds(
    storedFields,
    emptyFieldIds,
    shownFieldIds,
  );
  const displayedFields = storedFields.filter((id) => !hiddenIds.includes(id));
  const turnedOn = emptyFieldIds.filter(
    (id) => nextFields.includes(id) && !displayedFields.includes(id),
  );

  // The merchant never saw the hidden columns, so a view change can't have
  // removed them, and one turned on again belongs where it was, not at the
  // end where DataViews adds it: put each after the column it followed.
  const fields = nextFields.filter((id) => !hiddenIds.includes(id));
  hiddenIds.forEach((id) => {
    const index = storedFields.indexOf(id);
    const previous = storedFields
      .slice(0, index)
      .reverse()
      .find((field) => fields.includes(field));
    fields.splice(previous ? fields.indexOf(previous) + 1 : 0, 0, id);
  });

  return {
    fields,
    shownFieldIds: [...shownFieldIds, ...turnedOn].filter((id) =>
      nextFields.includes(id),
    ),
  };
}

/**
 * Wraps a listing's view so empty columns are hidden from DataViews without
 * changing the saved view. Pass the view and change handler the listing
 * already persists; render DataViews with the returned pair.
 */
export function useHiddenEmptyFields(
  name: string,
  view: View,
  onChangeView: (view: View) => void,
  emptyFieldIds: readonly string[],
): { view: View; onChangeView: (view: View) => void } {
  const [shownFieldIds, setShownFieldIds] = useState(() =>
    readShownFieldIds(name),
  );
  const state = useRef({ view, emptyFieldIds, shownFieldIds });
  state.current = { view, emptyFieldIds, shownFieldIds };

  const displayedView = useMemo(() => {
    const hiddenIds = getHiddenEmptyFieldIds(
      view.fields ?? [],
      emptyFieldIds,
      shownFieldIds,
    );
    return hiddenIds.length
      ? {
          ...view,
          fields: (view.fields ?? []).filter((id) => !hiddenIds.includes(id)),
        }
      : view;
  }, [view, emptyFieldIds, shownFieldIds]);

  const handleChangeView = useCallback(
    (nextView: View) => {
      const current = state.current;
      const result = applyFieldsChange({
        storedFields: current.view.fields ?? [],
        nextFields: nextView.fields ?? [],
        emptyFieldIds: current.emptyFieldIds,
        shownFieldIds: current.shownFieldIds,
      });
      if (
        JSON.stringify(result.shownFieldIds) !==
        JSON.stringify(current.shownFieldIds)
      ) {
        setShownFieldIds(result.shownFieldIds);
        void dispatch(preferencesStore).set(
          PREFERENCES_SCOPE,
          getShownFieldsKey(name),
          result.shownFieldIds,
        );
      }
      onChangeView({ ...nextView, fields: result.fields });
    },
    [name, onChangeView],
  );

  return { view: displayedView, onChangeView: handleChangeView };
}
