import React from 'react';
import { createRoot } from 'react-dom/client';
import { createInertiaApp } from '@inertiajs/react';
import { startPrivacyBoundaryProtection } from './privacy';
import { startInstallPromptCapture } from './pwa';
import '../css/app.css';

const pages = import.meta.glob('./Pages/**/*.tsx');
startInstallPromptCapture();

createInertiaApp({
    title: (title) => {
        const pageTitle = title.replace(/(?:\s*[—–·|\-]\s*TSL Business)+\s*$/i, '').trim();
        return pageTitle ? `${pageTitle} · TSL Business` : 'TSL Business';
    },
    resolve: async (name) => {
        const page = (await (pages[`./Pages/${name}.tsx`] as any)()).default;
        return page;
    },
    setup({ el, App, props }) {
        startPrivacyBoundaryProtection(props.initialPage);
        createRoot(el).render(<App {...props} />);
    },
    progress: {
        color: '#1769ff',
    },
});

// PWA Service Worker Registration
if (typeof window !== 'undefined' && 'serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        // Register SW in production or localhost
        if (window.location.protocol === 'https:' || window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1') {
            navigator.serviceWorker.register('/sw.js', { updateViaCache: 'none' }).catch(() => {
                // Ignore service worker registration failures in unsupported dev environments
            });
        }
    });
}
