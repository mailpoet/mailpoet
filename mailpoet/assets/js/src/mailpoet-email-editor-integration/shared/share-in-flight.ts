const pendingRequests = new Map<string, Promise<unknown>>();

/**
 * Runs a request once while it is pending: callers with the same key get the
 * same promise. A later call, after it settles, starts a new request.
 */
export function shareInFlight<T>(
  key: string,
  request: () => Promise<T>,
): Promise<T> {
  const pending = pendingRequests.get(key) as Promise<T> | undefined;
  if (pending !== undefined) {
    return pending;
  }
  const promise = request().finally(() => {
    pendingRequests.delete(key);
  });
  pendingRequests.set(key, promise);
  return promise;
}
