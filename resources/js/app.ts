import '@fontsource-variable/roboto-flex';
import '../css/app.css';

import { holdVisit, installHistoryGuard } from '@/composables/useHistoryGuard';
import { closeDialogsWithPage } from '@/composables/useMediaModals';
import { vAutofocus } from '@/directives/autofocus';
import { vBusy } from '@/directives/busy';
import { vTooltip } from '@/directives/tooltip';
import { registerMediaTypes } from '@/lib/mediaTypes';
import { focusContent, pageFocus } from '@/lib/pageFocus';
import { registerServiceWorker, removeServiceWorker } from '@/lib/pwa';
import { pageTranslations, rememberLanguage, switchLanguage, textsOf } from '@/lib/translations';
import { followPage } from '@/stores/library';
import { createInertiaApp, router } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { getActiveLanguage, I18n, i18nVue } from 'laravel-vue-i18n';
import type { DefineComponent } from 'vue';
import { createApp, h } from 'vue';
import { route, ZiggyVue } from '../../vendor/tightenco/ziggy';

const appName = import.meta.env.VITE_APP_NAME || 'VideTrack';

// The lib modules and composables call `route()` outside any component; the
// page's @routes carries only the route map, so the bundled function stands in
// as the global.
globalThis.route = route;

// The reader's language first, so the first paint already reads in it
// instead of showing keys until it lands.
const firstTexts = await pageTranslations();

// Ahead of Inertia's own listener: Back from an open dialog closes it before
// Inertia could repaint the page from the history.
installHistoryGuard();

createInertiaApp({
    title: (title) => `${title} – ${appName}`,
    resolve: (name) => resolvePageComponent(`./pages/${name}.vue`, import.meta.glob<DefineComponent>('./pages/**/*.vue')),
    setup({ el, App, props, plugin }) {
        // Shared with every page and fixed for the session: what each media
        // type can do, read by the lib functions without a page context.
        registerMediaTypes(props.initialPage.props.mediaTypes);
        rememberLanguage(props.initialPage.props.locale, firstTexts);

        const app = createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(ZiggyVue)
            .use(i18nVue, {
                lang: props.initialPage.props.locale,
                resolve: textsOf,
            })
            .directive('tooltip', vTooltip)
            .directive('autofocus', vAutofocus)
            .directive('busy', vBusy);

        // In place before the first render: the plugin alone would apply the
        // language a tick later, and a text read in a component's setup would
        // keep its key.
        I18n.getSharedInstance().loadLanguage(props.initialPage.props.locale);
        app.mount(el);

        // The library store takes in each page's states as it arrives, and the
        // dialogs opened on a page close with it.
        followPage();
        closeDialogsWithPage();
    },
    progress: {
        // The brand accent — the top loading bar reads as ours, not a neutral
        // gray. Inertia needs a concrete color at init, so it is read from the
        // token instead of copied out of it.
        color: getComputedStyle(document.documentElement).getPropertyValue('--color-brand').trim() || 'currentColor',
    },
});

// Installable app and cached covers in a production build only: the development server's hot reload must not
// sit behind a service worker.
if (import.meta.env.PROD) {
    registerServiceWorker();
} else {
    removeServiceWorker();
}

// A modal radix overlay (dropdown, dialog) parks `pointer-events: none` on
// <body> and takes it back when it closes. An Inertia visit started from
// inside one unmounts the whole layout mid-close, and that undo never runs —
// the page paints normally and ignores every click, which reads as a hung app.
// Once no dismissable layer is left in the DOM, nothing may keep the body
// deaf, so the navigation itself clears it.
router.on('navigate', () => {
    requestAnimationFrame(() => {
        if (!document.querySelector('[data-dismissable-layer]')) {
            document.body.style.pointerEvents = '';
        }
    });
});

const newPage = pageFocus(window.location.pathname, () => requestAnimationFrame(focusContent));

router.on('navigate', (event) => newPage(event.detail.page.url));

// A visit leaving the page while a dialog or a draft holds a history entry
// waits for the entries to come off (and for the draft's yes), then goes.
router.on('before', (event) => {
    if (holdVisit(event.detail.visit, (url, options) => router.visit(url, options))) {
        event.preventDefault();
    }
});

// A locale changed in the settings comes back in the shared page props,
// with where its texts are: they are fetched once and swapped in live.
router.on('success', (event) => {
    const { locale, translations } = event.detail.page.props;

    if (locale && locale !== getActiveLanguage()) {
        void switchLanguage(locale, translations);
    }
});
