import { isEqual, isPlainObject } from 'lodash';

// Dotted names of the settings whose value differs, e.g. "sender.name".
// Lists count as one setting.
export function changedSettingPaths(
  original: unknown,
  current: unknown,
  prefix = '',
): string[] {
  if (isEqual(original, current)) {
    return [];
  }
  // A group of settings that was added or removed counts as each setting in it.
  const before = original === undefined ? {} : original;
  const after = current === undefined ? {} : current;
  if (!isPlainObject(before) || !isPlainObject(after)) {
    return [prefix];
  }
  const keys = [...new Set([...Object.keys(before), ...Object.keys(after)])];
  return keys
    .flatMap((key) =>
      changedSettingPaths(
        (before as Record<string, unknown>)[key],
        (after as Record<string, unknown>)[key],
        prefix ? `${prefix}.${key}` : key,
      ),
    )
    .sort();
}
