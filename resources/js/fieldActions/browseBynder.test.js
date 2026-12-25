import { flushPromises } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { browse, browseBynderAction, STACK } from './browseBynder.js';

// The Browse Bynder action of the standard assets field (UAMS-Web/aether-bynder#51): where it shows,
// and what choosing assets in it adds to the field.

const SETTINGS = { container: 'bynder', searchUrl: '/cp/utilities/bynder/media', importUrl: '/cp/utilities/bynder/imports', types: ['image'], pollInterval: 0 };

// The meta of an assets field on a container, with the user's upload permission
function metaFor(container, canUpload = true) {
    return { container: { id: container, can_upload: canUpload } };
}

// The status an import reports once its asset is saved
function imported(bynderId) {
    return { state: 'imported', bynderId, assetId: `bynder::${bynderId.toLowerCase()}.jpg`, path: `${bynderId.toLowerCase()}.jpg` };
}

let settings;
let appended;

// A Control Panel whose appended components record their props and listeners
beforeEach(() => {
    settings = SETTINGS;
    appended = [];
    globalThis.Statamic = {
        $config: { get: (key) => (key === 'aetherBynder' ? settings : undefined) },
        $components: {
            append: vi.fn((name, { props }) => {
                const component = { id: `appended-${appended.length}`, name, props, handlers: {}, destroyed: false, on(event, handler) { this.handlers[event] = handler; } };
                appended.push(component);

                return component;
            }),
            destroy: vi.fn((id) => { appended.find((component) => component.id === id).destroyed = true; }),
        },
    };
});

afterEach(() => {
    delete globalThis.Statamic;
});

// Run the action on a field holding `value`, whose imports answer from `statuses`
function runOn({ value = [], config = {}, statuses = {}, post } = {}) {
    const vm = {
        value,
        __: (key) => key,
        $toast: { error: vi.fn() },
        $progress: { loading: vi.fn() },
        $axios: {
            post: post ?? vi.fn(async (url, { id }) => ({ data: { id, status: `/cp/utilities/bynder/imports/${id}` } })),
            get: vi.fn(async (url) => ({ data: statuses[url.split('/').pop()] })),
        },
    };
    const update = vi.fn((ids) => { vm.value = ids; });
    const done = browse({ vm, config, value, meta: metaFor('bynder'), update, handle: 'photos' });

    return { vm, update, done };
}

// Visibility as the field-action API asks it, with the payload an assets field passes
function visible({ container = 'bynder', canUpload = true, config = {}, value = [] } = {}) {
    return browseBynderAction((key) => key).visible({ config, value, meta: metaFor(container, canUpload) });
}

describe('browseBynderAction', () => {
    it('is a quick action titled Browse Bynder', () => {
        expect(browseBynderAction((key) => `t:${key}`)).toMatchObject({ title: 't:Browse Bynder', quick: true, icon: 'download' });
    });

    it('shows on an assets field whose container Bynder imports into', () => {
        expect(visible()).toBe(true);
    });

    it('shows on no other container', () => {
        expect(visible({ container: 'images' })).toBe(false);
    });

    it('shows nowhere when the add-on provides no settings', () => {
        settings = undefined;

        expect(visible()).toBe(false);
    });

    it('shows nowhere the user may not upload', () => {
        expect(visible({ canUpload: false })).toBe(false);
    });

    it('shows on no field that disallows uploads or files by a dynamic folder', () => {
        expect(visible({ config: { allow_uploads: true } })).toBe(true);
        expect(visible({ config: { allow_uploads: false } })).toBe(false);
        expect(visible({ config: { dynamic: 'id' } })).toBe(false);
    });

    it('runs without handing Statamic a promise, so no progress shows while the browser is open', () => {
        const vm = { value: [], __: (key) => key, $progress: { loading: vi.fn() } };

        expect(browseBynderAction((key) => key).run({ vm, config: {}, update: vi.fn(), handle: 'photos' })).toBeUndefined();
        expect(appended).toHaveLength(1);
        expect(vm.$progress.loading).not.toHaveBeenCalled();
    });

    it('shows the field as loading while the imports run', async () => {
        let finish;
        const post = vi.fn(() => new Promise((resolve) => { finish = resolve; }));
        const { vm, done } = runOn({ post, statuses: { A1: imported('A1') } });

        appended[0].handlers.select(['A1']);
        await flushPromises();
        expect(vm.$progress.loading.mock.calls).toEqual([['aether-bynder-photos', true]]);

        finish({ data: { id: 'A1', status: '/cp/utilities/bynder/imports/A1' } });
        await done;
        expect(vm.$progress.loading.mock.calls).toEqual([['aether-bynder-photos', true], ['aether-bynder-photos', false]]);
    });

    it('shows only while the field has room', () => {
        expect(visible({ config: { max_files: 2 }, value: ['bynder::one.jpg'] })).toBe(true);
        expect(visible({ config: { max_files: 1 }, value: ['bynder::one.jpg'] })).toBe(false);
    });

    it('opens the Bynder browser, multiple-select while more than one asset fits', async () => {
        runOn({ value: ['bynder::held.jpg'], config: { max_files: 3 } });

        expect(appended).toHaveLength(1);
        expect(appended[0]).toMatchObject({ name: STACK, props: { searchUrl: SETTINGS.searchUrl, types: ['image'], multiple: true } });
    });

    it('opens the Bynder browser single-select when one asset fits', () => {
        runOn({ value: ['bynder::held.jpg'], config: { max_files: 2 } });

        expect(appended[0].props.multiple).toBe(false);
    });

    it('imports each chosen asset and adds them all to the value', async () => {
        const { vm, update, done } = runOn({ value: ['bynder::held.jpg'], statuses: { A1: imported('A1'), A2: imported('A2') } });

        appended[0].handlers.select(['A1', 'A2']);
        appended[0].handlers.close();
        await done;

        expect(vm.$axios.post.mock.calls.map(([url, body]) => [url, body])).toEqual([[SETTINGS.importUrl, { id: 'A1' }], [SETTINGS.importUrl, { id: 'A2' }]]);
        expect(update.mock.calls).toEqual([[['bynder::held.jpg', 'bynder::a1.jpg', 'bynder::a2.jpg']]]);
        expect(appended[0].destroyed).toBe(true);
    });

    it('imports only as many as fit under max_files', async () => {
        const { vm, update, done } = runOn({ value: ['bynder::held.jpg'], config: { max_files: 2 }, statuses: { A1: imported('A1'), A2: imported('A2') } });

        appended[0].handlers.select(['A1', 'A2']);
        await done;

        expect(vm.$axios.post).toHaveBeenCalledTimes(1);
        expect(update.mock.calls).toEqual([[['bynder::held.jpg', 'bynder::a1.jpg']]]);
    });

    it('does not add an asset the field already holds', async () => {
        const { update, done } = runOn({ value: ['bynder::a1.jpg'], statuses: { A1: imported('A1') } });

        appended[0].handlers.select(['A1']);
        await done;

        expect(update).not.toHaveBeenCalled();
    });

    it('shows a failed import and leaves the value unchanged', async () => {
        const { vm, update, done } = runOn({ value: ['bynder::held.jpg'], statuses: { A1: { state: 'failed', message: 'Bynder has no asset with this id.' } } });

        appended[0].handlers.select(['A1']);
        await done;

        expect(vm.$toast.error.mock.calls).toEqual([['Bynder has no asset with this id.']]);
        expect(update).not.toHaveBeenCalled();
    });

    it('shows the message of an import that could not start', async () => {
        const post = vi.fn().mockRejectedValue({ response: { data: { message: 'No asset container is set up for Bynder imports.' } } });
        const { vm, update, done } = runOn({ post });

        appended[0].handlers.select(['A1']);
        await done;

        expect(vm.$toast.error.mock.calls).toEqual([['No asset container is set up for Bynder imports.']]);
        expect(update).not.toHaveBeenCalled();
    });

    it('adds the imports that succeeded when another fails', async () => {
        const { vm, update, done } = runOn({ statuses: { A1: imported('A1'), A2: { state: 'failed' } } });

        appended[0].handlers.select(['A1', 'A2']);
        await done;

        expect(vm.$toast.error.mock.calls).toEqual([['The Bynder asset could not be imported.']]);
        expect(update.mock.calls).toEqual([[['bynder::a1.jpg']]]);
    });

    it('imports nothing when the browser closes without a choice', async () => {
        const { vm, update, done } = runOn();

        appended[0].handlers.close();
        await done;
        await flushPromises();

        expect(vm.$axios.post).not.toHaveBeenCalled();
        expect(vm.$progress.loading).not.toHaveBeenCalled();
        expect(update).not.toHaveBeenCalled();
        expect(appended[0].destroyed).toBe(true);
    });
});
