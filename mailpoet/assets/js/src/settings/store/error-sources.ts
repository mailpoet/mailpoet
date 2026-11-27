// Every card stays mounted on the one-page settings, so each setting that
// validates its input reports under its own name. One valid setting must
// not clear an error another setting reported.
export type ErrorSources = Record<string, boolean>;

export function setErrorSource(
  sources: ErrorSources,
  source: string,
  value: boolean,
): ErrorSources {
  return { ...sources, [source]: value };
}
