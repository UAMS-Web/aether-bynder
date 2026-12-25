import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import BynderAssetFieldtype from './BynderAssetFieldtype.vue';
import BynderBrowser from '../components/BynderBrowser.vue';

// The Bynder asset field (UAMS-Web/aether-bynder#10): it imports each Bynder asset chosen and holds
// the Statamic asset ids the imports report.

function translate(key, replacements = {}) {
    return Object.entries(replacements).reduce((text, [name, value]) => text.replaceAll(`:${name}`, String(value)), key);
}

// The status an import reports once its asset is saved
function imported(bynderId) {
    const assetId = `bynder::${bynderId.toLowerCase()}.jpg`;

    return { state: 'imported', bynderId, assetId, path: `${bynderId.toLowerCase()}.jpg`, preview: { id: assetId, basename: `${bynderId.toLowerCase()}.jpg`, isImage: true, thumbnail: `/thumb/${bynderId}` } };
}

// Mount the field with an import route that answers each status poll from `statuses`
function mountField({ value = [], config = {}, assets = [], statuses = {}, post } = {}) {
    const polls = {};
    const get = vi.fn(async (url) => {
        if (url === '/cp/utilities/bynder/media') {
            return { data: { items: [{ id: 'A1', name: 'One', type: 'image' }, { id: 'A2', name: 'Two', type: 'image' }, { id: 'A3', name: 'Three', type: 'image' }], page: 1, limit: 24, total: 3 } };
        }

        const id = url.split('/').pop();
        polls[id] = (polls[id] ?? 0) + 1;
        const answers = statuses[id];

        return { data: answers[Math.min(polls[id], answers.length) - 1] };
    });
    const postImport = post ?? vi.fn(async (url, { id }) => ({ data: { id, status: `/cp/utilities/bynder/imports/${id}` } }));
    const wrapper = mount(BynderAssetFieldtype, {
        props: {
            handle: 'photo',
            value,
            config,
            meta: { assets, searchUrl: '/cp/utilities/bynder/media', importUrl: '/cp/utilities/bynder/imports', types: ['image'], pollInterval: 0 },
        },
        global: { config: { globalProperties: { __: translate, $axios: { get, post: postImport } } } },
    });

    return { wrapper, get, post: postImport };
}

// The buttons under `root` for an action; the harness's Button stub carries the passed attributes in `data-props`
function actions(root, action) {
    return root.findAll('[data-stub="Button"]').filter((node) => JSON.parse(node.attributes('data-props'))['data-action'] === action);
}

// The field's browse buttons: one, or none
function browseButtons(wrapper) {
    return actions(wrapper, 'browse');
}

// Choose Bynder ids through the browser, as its `select` event does, and wait for every import to settle
async function choose(wrapper, ids) {
    wrapper.findComponent(BynderBrowser).vm.$emit('select', ids);
    await vi.waitFor(() => expect(wrapper.vm.importing).toBe(0));
    await flushPromises();
}

// The values the field emitted, in order
function emitted(wrapper) {
    return (wrapper.emitted('update:value') ?? []).map(([value]) => value);
}

describe('BynderAssetFieldtype', () => {
    it('lists the assets it holds with their previews, from the metadata', () => {
        const { wrapper } = mountField({
            value: ['bynder::one.jpg', 'bynder::two.pdf'],
            assets: [
                { id: 'bynder::one.jpg', basename: 'one.jpg', isImage: true, thumbnail: '/thumb/one' },
                { id: 'bynder::two.pdf', basename: 'two.pdf', isImage: false, thumbnail: null },
            ],
        });

        const rows = wrapper.findAll('[data-asset]');
        expect(rows.map((row) => row.attributes('data-asset'))).toEqual(['bynder::one.jpg', 'bynder::two.pdf']);
        expect(rows[0].find('img').attributes('src')).toBe('/thumb/one');
        expect(rows[1].find('img').exists()).toBe(false);
        expect(rows[1].text()).toContain('two.pdf');
    });

    it('reads a single stored id as one asset', () => {
        const { wrapper } = mountField({ value: 'bynder::one.jpg', config: { max_files: 1 } });

        expect(wrapper.findAll('[data-asset]').map((row) => row.attributes('data-asset'))).toEqual(['bynder::one.jpg']);
        expect(browseButtons(wrapper)).toHaveLength(0);
    });

    it('opens the browser, single-select when one asset fits', async () => {
        const { wrapper } = mountField({ config: { max_files: 1 } });

        expect(wrapper.findComponent(BynderBrowser).props()).toMatchObject({ open: false, multiple: false, searchUrl: '/cp/utilities/bynder/media', types: ['image'] });
        expect(browseButtons(wrapper)).toHaveLength(1);
        await browseButtons(wrapper)[0].trigger('click');

        expect(wrapper.findComponent(BynderBrowser).props('open')).toBe(true);
    });

    it('imports each chosen asset and adds its id once the import reports it', async () => {
        const { wrapper, post, get } = mountField({
            value: ['bynder::held.jpg'],
            statuses: { A1: [{ state: 'queued' }, { state: 'running' }, imported('A1')], A2: [imported('A2')] },
        });

        await choose(wrapper, ['A1', 'A2']);

        expect(post.mock.calls.map(([url, body]) => [url, body])).toEqual([
            ['/cp/utilities/bynder/imports', { id: 'A1' }],
            ['/cp/utilities/bynder/imports', { id: 'A2' }],
        ]);
        expect(get.mock.calls.filter(([url]) => url.endsWith('/A1'))).toHaveLength(3);
        // A2 answers first; A1's later answer adds to it, though the parent has not passed the value back
        expect(emitted(wrapper)).toEqual([
            ['bynder::held.jpg', 'bynder::a2.jpg'],
            ['bynder::held.jpg', 'bynder::a2.jpg', 'bynder::a1.jpg'],
        ]);
    });

    it('shows the new asset with the preview its import reported', async () => {
        const { wrapper } = mountField({ statuses: { A1: [imported('A1')] } });

        await choose(wrapper, ['A1']);

        expect(wrapper.find('[data-asset="bynder::a1.jpg"] img').attributes('src')).toBe('/thumb/A1');
        expect(wrapper.find('[data-importing]').exists()).toBe(false);
    });

    it('imports only as many as fit under the maximum', async () => {
        const { wrapper, post } = mountField({ value: ['bynder::held.jpg'], config: { max_files: 2 }, statuses: { A1: [imported('A1')], A2: [imported('A2')] } });

        expect(wrapper.findComponent(BynderBrowser).props('multiple')).toBe(false);
        await choose(wrapper, ['A1', 'A2']);

        expect(post).toHaveBeenCalledTimes(1);
        expect(emitted(wrapper)).toEqual([['bynder::held.jpg', 'bynder::a1.jpg']]);
    });

    it('does not add an asset the field already holds', async () => {
        const { wrapper } = mountField({ value: ['bynder::a1.jpg'], statuses: { A1: [imported('A1')] } });

        await choose(wrapper, ['A1']);

        expect(emitted(wrapper)).toEqual([]);
    });

    it('shows a failed import and leaves the value as it was', async () => {
        const { wrapper } = mountField({ value: ['bynder::held.jpg'], statuses: { A1: [{ state: 'failed', message: 'Bynder has no asset with this id.' }] } });

        await choose(wrapper, ['A1']);

        expect(wrapper.findAll('[data-error]').map((node) => node.text())).toEqual(['Bynder has no asset with this id.']);
        expect(emitted(wrapper)).toEqual([]);
        expect(wrapper.find('[data-importing]').exists()).toBe(false);
    });

    it('shows the message of an import that could not start', async () => {
        const post = vi.fn().mockRejectedValue({ response: { data: { message: 'No asset container is set up for Bynder imports.' } } });
        const { wrapper } = mountField({ post });

        await choose(wrapper, ['A1']);

        expect(wrapper.find('[data-error]').text()).toBe('No asset container is set up for Bynder imports.');
        expect(emitted(wrapper)).toEqual([]);
    });

    it('falls back to a general message when a failure names none', async () => {
        const post = vi.fn().mockRejectedValue(new Error('Network Error'));
        const { wrapper } = mountField({ post, statuses: {} });

        await choose(wrapper, ['A1']);

        expect(wrapper.find('[data-error]').text()).toBe('The Bynder asset could not be imported.');
    });

    it('shows that an import is running, and disables browsing meanwhile', async () => {
        let finish;
        const post = vi.fn(() => new Promise((resolve) => { finish = resolve; }));
        const { wrapper } = mountField({ post, statuses: { A1: [imported('A1')] } });

        wrapper.findComponent(BynderBrowser).vm.$emit('select', ['A1']);
        await flushPromises();
        expect(wrapper.find('[data-importing]').exists()).toBe(true);
        expect(JSON.parse(browseButtons(wrapper)[0].attributes('data-props')).disabled).toBe(true);

        finish({ data: { id: 'A1', status: '/cp/utilities/bynder/imports/A1' } });
        await flushPromises();
        expect(wrapper.find('[data-importing]').exists()).toBe(false);
    });

    it('follows a value the parent passes in', async () => {
        const { wrapper } = mountField({ value: ['bynder::one.jpg'] });

        await wrapper.setProps({ value: 'bynder::two.jpg' });

        expect(wrapper.findAll('[data-asset]').map((row) => row.attributes('data-asset'))).toEqual(['bynder::two.jpg']);
    });

    it('removes an asset', async () => {
        const { wrapper } = mountField({ value: ['bynder::one.jpg', 'bynder::two.jpg'] });
        expect(actions(wrapper, 'remove')).toHaveLength(2);

        await actions(wrapper.find('[data-asset="bynder::one.jpg"]'), 'remove')[0].trigger('click');

        expect(emitted(wrapper)).toEqual([['bynder::two.jpg']]);
    });

    it('offers neither browsing nor removal when read only', () => {
        const { wrapper } = mountField({ value: ['bynder::one.jpg'], config: { read_only: true } });

        expect(browseButtons(wrapper)).toHaveLength(0);
        expect(actions(wrapper, 'remove')).toHaveLength(0);
    });
});
