export type SettingChange = [string[], unknown];

function isPlainObject(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

// DataForm reports an edit as a partial settings object, for example
// { sender: { name: 'Jane' } }. The settings store sets one path at a time.
export function editsToSettingChanges(
  edits: Record<string, unknown>,
  parentPath: string[] = [],
): SettingChange[] {
  return Object.entries(edits).flatMap(([key, value]) => {
    const path = [...parentPath, key];
    return isPlainObject(value)
      ? editsToSettingChanges(value, path)
      : [[path, value] as SettingChange];
  });
}
