/** Native install eligibility belongs to the browser. Retain its event across Inertia visits. */
export interface InstallPrompt extends Event {
    prompt(): Promise<void>;
    userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
}

let installPrompt: InstallPrompt | null = null;
export const getInstallPrompt = () => installPrompt;
export function startInstallPromptCapture() {
    window.addEventListener('beforeinstallprompt', event => {
        event.preventDefault();
        installPrompt = event as InstallPrompt;
        window.dispatchEvent(new Event('tsl:install-readiness'));
    });
    window.addEventListener('appinstalled', () => {
        installPrompt = null;
        window.dispatchEvent(new Event('tsl:install-readiness'));
    });
}
export function clearInstallPrompt() { installPrompt = null; }

export async function workerCacheName(registration?: ServiceWorkerRegistration): Promise<string | null> {
    const worker = registration?.active;
    if (!worker) return null;
    return new Promise(resolve => {
        const channel = new MessageChannel();
        const timeout = window.setTimeout(() => { channel.port1.close(); resolve(null); }, 2000);
        channel.port1.onmessage = event => {
            window.clearTimeout(timeout);
            channel.port1.close();
            const name = event.data?.cache_name;
            resolve(typeof name === 'string' && /^tsl-business-public-v\d+$/.test(name) ? name : null);
        };
        worker.postMessage({ type: 'PUBLIC_CACHE_STATUS' }, [channel.port2]);
    });
}

/** Never touch session/local storage, private caches, IndexedDB or Inertia history. */
export async function cleanSupersededPublicCaches(current: string) {
    let removed = 0;
    for (const name of await caches.keys()) {
        if (/^tsl-business-(?:public-v\d+|static-v1)$/.test(name) && name !== current) {
            if (await caches.delete(name)) removed++;
        }
    }
    return removed;
}
