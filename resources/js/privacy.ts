import { router } from '@inertiajs/react';

const BOUNDARY_KEY = 'tsl-privacy-boundary';
const RELOAD_KEY = 'tsl-privacy-boundary-reload';
const CHANNEL_NAME = 'tsl-privacy-boundaries';

let stopCurrentProtection: (() => void) | undefined;

/**
 * Synchronize authentication/company boundaries between tabs without sharing data.
 * The server encrypts Inertia history and sets clearHistory on each boundary.
 * Other tabs discard their own encryption keys and reload their current route so
 * the server rechecks authentication and company access. Offline reloads show the
 * public offline document instead of retaining the previous private application.
 */
export function startPrivacyBoundaryProtection(initialPage: { clearHistory?: boolean }): () => void {
  stopCurrentProtection?.();
  if (typeof window === 'undefined') return () => {};

  const readBoundary = (): string | null => {
    try { return localStorage.getItem(BOUNDARY_KEY); } catch { return null; }
  };
  let observed = readBoundary();
  let reloading = false;
  let channel: BroadcastChannel | undefined;
  try {
    if ('BroadcastChannel' in window) channel = new BroadcastChannel(CHANNEL_NAME);
  } catch { /* Storage events remain available when channels are unavailable. */ }

  const acceptBoundary = (nonce: unknown): void => {
    if (typeof nonce !== 'string' || !nonce || nonce.length > 128 || nonce === observed || reloading) return;
    observed = nonce;
    reloading = true;
    router.clearHistory();
    // The reload must not broadcast a second boundary and bounce other tabs.
    try { sessionStorage.setItem(RELOAD_KEY, nonce); } catch { /* No account data is stored here. */ }
    window.location.reload();
  };

  const publishBoundary = (): void => {
    const nonce = typeof crypto.randomUUID === 'function'
      ? crypto.randomUUID()
      : Date.now().toString(36) + '-' + Math.random().toString(36).slice(2);
    observed = nonce;
    try { localStorage.setItem(BOUNDARY_KEY, nonce); } catch { /* Fall back to the channel. */ }
    channel?.postMessage({ type: 'privacy-boundary', nonce });
  };

  const onStorage = (event: StorageEvent): void => {
    if (event.key === BOUNDARY_KEY) acceptBoundary(event.newValue);
  };
  const onMessage = (event: MessageEvent): void => {
    if (event.data?.type === 'privacy-boundary') acceptBoundary(event.data.nonce);
  };
  const checkCurrentBoundary = (): void => {
    if (document.visibilityState !== 'hidden') acceptBoundary(readBoundary());
  };
  window.addEventListener('storage', onStorage);
  window.addEventListener('focus', checkCurrentBoundary);
  window.addEventListener('pageshow', checkCurrentBoundary);
  document.addEventListener('visibilitychange', checkCurrentBoundary);
  channel?.addEventListener('message', onMessage);
  const removeSuccessListener = router.on('success', event => {
    if (event.detail.page.clearHistory) publishBoundary();
  });
  const removeExceptionListener = router.on('exception', event => {
    const failure = event.detail.exception as { code?: string; response?: unknown } | null;
    // Cleared encrypted history must refetch its route. When disconnected, use
    // the public offline page instead of an uncaught Inertia network rejection.
    // Online failures and response/programming errors retain normal handling.
    if (!window.navigator.onLine && failure?.code === 'ERR_NETWORK' && !failure.response) {
      event.preventDefault();
      router.clearHistory();
      window.location.replace('/offline.html');
    }
  });

  let suppressInitialBroadcast = false;
  try {
    suppressInitialBroadcast = sessionStorage.getItem(RELOAD_KEY) !== null;
    sessionStorage.removeItem(RELOAD_KEY);
  } catch { /* Initial server history invalidation still runs without storage. */ }
  if (initialPage.clearHistory && !suppressInitialBroadcast) publishBoundary();

  const stop = (): void => {
    window.removeEventListener('storage', onStorage);
    window.removeEventListener('focus', checkCurrentBoundary);
    window.removeEventListener('pageshow', checkCurrentBoundary);
    document.removeEventListener('visibilitychange', checkCurrentBoundary);
    channel?.removeEventListener('message', onMessage);
    channel?.close();
    removeSuccessListener();
    removeExceptionListener();
    if (stopCurrentProtection === stop) stopCurrentProtection = undefined;
  };
  stopCurrentProtection = stop;
  return stop;
}
