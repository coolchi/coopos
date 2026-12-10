import { createApp, h } from 'vue';
import { createInertiaApp, Link, Head, router } from '@inertiajs/vue3';
import AppSelect from './Components/AppSelect.vue';
import ToastHost from './Components/ToastHost.vue';
import TenantLayout from './Layouts/TenantLayout.vue';
import PlatformLayout from './Layouts/PlatformLayout.vue';
import PortalLayout from './Layouts/PortalLayout.vue';
import { applyTheme } from './theme';

createInertiaApp({
    title: (title) => (title ? `${title} · CoopOS` : 'CoopOS'),
    resolve: async (name) => {
        const pages = import.meta.glob('./Pages/**/*.vue', { eager: false });
        const pageImport = pages[`./Pages/${name}.vue`];

        if (!pageImport) {
            throw new Error(`Inertia page not found: ${name}`);
        }

        const page = await pageImport();

        if (!page.default.layout) {
            if (name.startsWith('Tenant/')) {
                page.default.layout = TenantLayout;
            } else if (name.startsWith('Platform/')) {
                page.default.layout = PlatformLayout;
            } else if (name.startsWith('Portal/')) {
                page.default.layout = PortalLayout;
            }
        }

        return page;
    },
    setup({ el, App, props, plugin }) {
        applyTheme(props.initialPage?.props?.tenant?.theme);
        router.on('success', (event) => applyTheme(event.detail.page.props.tenant?.theme));
        // Prefetched pages must never survive a write; flush on any non-GET visit.
        router.on('finish', (event) => {
            const method = event.detail.visit?.method?.toLowerCase?.() || 'get';
            if (method !== 'get') {
                router.flushAll();
            }
        });

        const app = createApp({
            render: () => h('div', [h(App, props), h(ToastHost)]),
        });
        app.use(plugin);
        app.component('Link', Link);
        app.component('Head', Head);
        app.component('AppSelect', AppSelect);
        app.mount(el);
    },
    progress: {
        color: 'var(--coop-brand, #0f766e)',
        delay: 150,
    },
});
