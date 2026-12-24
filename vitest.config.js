import { fileURLToPath } from 'node:url';
import vue from '@vitejs/plugin-vue';
import { configDefaults, defineConfig } from 'vitest/config';
import statamicStubs from './resources/js/testing/statamic-stubs-plugin.js';

// Standalone Vitest config: the repository's own Node scripts (the guards in `scripts/`), and the
// Control Panel components in `resources/js` under jsdom. The add-on's PHP tests run under Pest,
// not here. The components follow the `testing-statamic-cp-components` skill; use `vue()` there, not
// the `statamic()` plugin, which rewrites `vue` to `window.Vue`.

// `.claude/worktrees/` holds full checkouts of other branches, each carrying its own copy of every
// test file; without the exclude the primary collects them all.
const exclude = [...configDefaults.exclude, '.claude/worktrees/**'];

export default defineConfig({
    test: {
        projects: [
            {
                test: {
                    name: 'scripts',
                    include: ['scripts/**/*.test.mjs'],
                    exclude,
                    environment: 'node',
                },
            },
            {
                plugins: [vue(), statamicStubs({ sources: ['resources/js'] })],
                resolve: {
                    // The stubs plugin resolves `@statamic/cms` and `@statamic/cms/ui` only
                    alias: { '@statamic/cms/inertia': fileURLToPath(new URL('./resources/js/testing/inertia-stub.js', import.meta.url)) },
                },
                test: {
                    name: 'components',
                    include: ['resources/js/**/*.test.js'],
                    exclude,
                    environment: 'jsdom',
                    setupFiles: ['resources/js/testing/statamic-harness.js', 'resources/js/testing/bynder-stubs.js'],
                },
            },
        ],
    },
});
