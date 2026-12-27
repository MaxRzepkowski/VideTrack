import prettier from 'eslint-config-prettier';
import vue from 'eslint-plugin-vue';

import { defineConfigWithVueTs, vueTsConfigs } from '@vue/eslint-config-typescript';

export default defineConfigWithVueTs(
    vue.configs['flat/recommended'],
    vueTsConfigs.recommended,
    {
        // docs holds documentation and the API spec, not app code; coverage is the report
        // Vitest writes and storage the files Pest does, both deleted while the gate lints beside them.
        ignores: ['vendor', 'node_modules', 'public', 'bootstrap/ssr', 'resources/js/components/ui/*', 'docs', 'coverage', 'storage'],
    },
    {
        rules: {
            'vue/multi-word-component-names': 'off',
            // An optional prop typed `?:` already defaults to undefined, and
            // the type makes every reader handle it.
            'vue/require-default-prop': 'off',
        },
    },
    {
        // jsonFetch() carries the XSRF token and the JSON headers; a bare
        // fetch() would repeat that boilerplate.
        files: ['resources/js/**/*.{ts,vue}'],
        ignores: ['resources/js/lib/http.ts'],
        rules: {
            'no-restricted-globals': ['error', { name: 'fetch', message: 'Use jsonFetch() from @/lib/http.' }],
        },
    },
    {
        // A visit fired from code every page carries repaints the page under an
        // open <select>. Background work talks to a 204 endpoint through
        // jsonFetch() instead. That is the layouts, what they mount on every
        // page, and the modules any of it may call.
        files: [
            'resources/js/layouts/**/*.vue',
            'resources/js/composables/**/*.ts',
            'resources/js/directives/**/*.ts',
            'resources/js/lib/**/*.ts',
            'resources/js/stores/**/*.ts',
            'resources/js/components/*.vue',
            'resources/js/components/{command,header,modal,notifications}/**/*.vue',
            'resources/js/components/media/*Modal.vue',
            'resources/js/components/media/watched/**/*.vue',
            'resources/js/components/lists/ListPicker.vue',
            'resources/js/components/events/LiveBadge.vue',
            'resources/js/components/users/UserAvatar.vue',
        ],
        ignores: [
            'resources/js/**/*.test.ts',
            // Each visits once the user has acted: a list they created or
            // copied, "Send a test message", signing out, a command, a hit of
            // the palette, a word of the menu, a notification.
            'resources/js/composables/useListActions.ts',
            'resources/js/composables/useTestMessage.ts',
            'resources/js/lib/signOut.ts',
            'resources/js/lib/commands.ts',
            'resources/js/components/command/CommandPalette.vue',
            'resources/js/components/header/MainMenu.vue',
            'resources/js/components/AppHeader.vue',
            // The store: one reload after a write, and off a page whose list was deleted.
            'resources/js/stores/library.ts',
            'resources/js/stores/pageReloads.ts',
            // Listens to visits and stamps the history entry; starts none.
            'resources/js/stores/historyReturn.ts',
        ],
        rules: {
            'no-restricted-imports': [
                'error',
                {
                    paths: [
                        {
                            name: '@inertiajs/vue3',
                            importNames: ['router'],
                            message: 'No router.* in the background: jsonFetch() against a 204 endpoint.',
                        },
                    ],
                },
            ],
        },
    },
    prettier,
);
