import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import BynderBrowser from './BynderBrowser.vue';

// The Bynder asset browser (UAMS-Web/aether-bynder#6) against a fake search endpoint: what it asks
// for, what it lists, what it returns and how it fails. Statamic's own Stack, Input and Button are
// the harness's stubs, so how Statamic draws them is not pinned here.

const URL = '/cp/utilities/bynder/media';

// Statamic's translator: returns the key with `:name` replacements filled in
function translate(key, replacements = {}) {
    return Object.entries(replacements).reduce((text, [name, value]) => text.replaceAll(`:${name}`, String(value)), key);
}

// An asset as the endpoint lists it
function asset(id, extra = {}) {
    return { id, name: `Asset ${id}`, type: 'image', thumbnail: `https://cdn.example.test/${id}.jpg`, width: 800, height: 600, ...extra };
}

// One page of the endpoint's answer
function answer(items, page = 1, total = null, limit = 2) {
    return { data: { items, page, limit, total } };
}

// Mount the browser with a fake `$axios.get` that answers each call in turn
function mountBrowser(answers, props = {}, options = {}) {
    const get = vi.fn();
    for (const reply of answers) {
        if (reply instanceof Error) {
            get.mockRejectedValueOnce(reply);
        } else {
            get.mockResolvedValueOnce(reply);
        }
    }

    const wrapper = mount(BynderBrowser, {
        props: { open: true, searchUrl: URL, types: ['image', 'video'], ...props },
        global: { config: { globalProperties: { __: translate, $axios: { get } } } },
        ...options,
    });

    return { wrapper, get };
}

// The params of the nth search
function params(get, call) {
    expect(get.mock.calls[call][0]).toBe(URL);

    return get.mock.calls[call][1].params;
}

// A Statamic control by an attribute the browser passed it; the harness's stubs carry those in `data-props`
function control(wrapper, name, value) {
    const found = wrapper.findAll('[data-stub]').find((node) => JSON.parse(node.attributes('data-props') ?? '{}')[name] === value);
    if (!found) {
        throw new Error(`No control with ${name}="${value}"`);
    }

    return found;
}

// A failure as axios raises it
function failure(message) {
    return Object.assign(new Error('Request failed'), message === undefined ? {} : { response: { data: { message } } });
}

describe('BynderBrowser', () => {
    it('searches when it opens and lists each asset with its name, type, dimensions and thumbnail', async () => {
        const { wrapper, get } = mountBrowser([answer([asset('A1'), asset('A2', { width: null, thumbnail: null, type: 'document' })])]);
        await flushPromises();

        expect(get).toHaveBeenCalledTimes(1);
        expect(params(get, 0)).toEqual({ keyword: '', tags: '', types: [], page: 1 });

        const tiles = wrapper.findAll('[data-asset]');
        expect(tiles.map((tile) => tile.attributes('data-asset'))).toEqual(['A1', 'A2']);
        expect(tiles[0].find('img').attributes()).toMatchObject({ src: 'https://cdn.example.test/A1.jpg', alt: 'Asset A1' });
        expect(tiles[0].text()).toContain('Asset A1');
        expect(tiles[0].text()).toContain('image, 800 × 600');
        expect(tiles[1].find('img').exists()).toBe(false);
        expect(tiles[1].text()).toContain('document');
        expect(tiles[1].text()).not.toContain('×');
        expect(wrapper.find('[data-state]').exists()).toBe(false);
    });

    it('does not search while it is closed, and searches each time it opens', async () => {
        const { wrapper, get } = mountBrowser([answer([asset('A1')]), answer([asset('A1')])], { open: false });
        await flushPromises();
        expect(get).not.toHaveBeenCalled();
        expect(wrapper.find('[data-bynder-browser]').exists()).toBe(false);

        await wrapper.setProps({ open: true });
        await flushPromises();
        await wrapper.find('[data-asset="A1"]').trigger('click');
        await wrapper.setProps({ open: false });
        await wrapper.setProps({ open: true });
        await flushPromises();

        expect(get).toHaveBeenCalledTimes(2);
        expect(wrapper.find('[data-asset="A1"]').attributes('aria-pressed')).toBe('false');
    });

    it('searches the typed keyword and tags, trimmed, from the first page', async () => {
        const { wrapper, get } = mountBrowser([answer([asset('A1')], 1, 9), answer([asset('A9')])]);
        await flushPromises();

        await control(wrapper, 'data-field', 'keyword').setValue('  campus  ');
        await control(wrapper, 'data-field', 'tags').setValue(' aerial, north ');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(params(get, 1)).toEqual({ keyword: 'campus', tags: 'aerial, north', types: [], page: 1 });
        expect(wrapper.findAll('[data-asset]').map((tile) => tile.attributes('data-asset'))).toEqual(['A9']);
    });

    it('searches again when a type is ticked or unticked, keeping the other ticked types', async () => {
        const { wrapper, get } = mountBrowser([answer([]), answer([]), answer([]), answer([])]);
        await flushPromises();

        await wrapper.find('[data-type="image"]').trigger('change');
        await wrapper.find('[data-type="video"]').trigger('change');
        await wrapper.find('[data-type="image"]').trigger('change');
        await flushPromises();

        expect(params(get, 1).types).toEqual(['image']);
        expect(params(get, 2).types).toEqual(['image', 'video']);
        expect(params(get, 3).types).toEqual(['video']);
        expect(wrapper.find('[data-type="video"]').element.checked).toBe(true);
        expect(wrapper.find('[data-type="image"]').element.checked).toBe(false);
    });

    it('offers no type filter when no types are given', async () => {
        const { wrapper } = mountBrowser([answer([])], { types: [] });
        await flushPromises();

        expect(wrapper.find('fieldset').exists()).toBe(false);
    });

    it('pages with the filters of the last search, not text typed since', async () => {
        const { wrapper, get } = mountBrowser([answer([asset('A1'), asset('A2')], 1, 5), answer([asset('A3'), asset('A4')], 1, 5), answer([asset('A5')], 2, 5), answer([asset('A3')], 1, 5)]);
        await flushPromises();

        await control(wrapper, 'data-field', 'keyword').setValue('campus');
        await wrapper.find('[data-type="video"]').trigger('change');
        await flushPromises();
        await control(wrapper, 'data-field', 'keyword').setValue('typed but not searched');

        expect(wrapper.find('[data-page]').text()).toBe('Page 1 of 3');
        await control(wrapper, 'data-action', 'next').trigger('click');
        await flushPromises();
        expect(params(get, 2)).toEqual({ keyword: 'campus', tags: '', types: ['video'], page: 2 });
        expect(wrapper.find('[data-page]').text()).toBe('Page 2 of 3');

        await control(wrapper, 'data-action', 'previous').trigger('click');
        await flushPromises();
        expect(params(get, 3)).toEqual({ keyword: 'campus', tags: '', types: ['video'], page: 1 });
    });

    it('enables paging by the total, or by a full page when there is none', async () => {
        const disabled = (wrapper, action) => JSON.parse(control(wrapper, 'data-action', action).attributes('data-props')).disabled;

        const last = mountBrowser([answer([asset('A1'), asset('A2')], 2, 4)]);
        await flushPromises();
        expect(disabled(last.wrapper, 'next')).toBe(true);
        expect(disabled(last.wrapper, 'previous')).toBe(false);

        const full = mountBrowser([answer([asset('A1'), asset('A2')])]);
        await flushPromises();
        expect(full.wrapper.find('[data-page]').text()).toBe('Page 1');
        expect(disabled(full.wrapper, 'next')).toBe(false);
        expect(disabled(full.wrapper, 'previous')).toBe(true);

        const short = mountBrowser([answer([asset('A1')])]);
        await flushPromises();
        expect(disabled(short.wrapper, 'next')).toBe(true);

        const none = mountBrowser([answer([], 1, null, 0)]);
        await flushPromises();
        expect(disabled(none.wrapper, 'next')).toBe(true);
        expect(none.wrapper.find('[data-page]').text()).toBe('Page 1');

        const empty = mountBrowser([answer([], 1, 0)]);
        await flushPromises();
        expect(empty.wrapper.find('[data-page]').text()).toBe('Page 1 of 1');
    });

    it('shows a loading state, and ignores paging while a page loads without disabling the pager', async () => {
        let resolve;
        const { wrapper, get } = mountBrowser([answer([asset('A1'), asset('A2')], 1, 6), new Promise((done) => { resolve = done; })]);
        await flushPromises();

        await control(wrapper, 'data-action', 'next').trigger('click');
        await wrapper.vm.$nextTick();
        expect(wrapper.find('[data-state="loading"]').attributes('role')).toBe('status');
        expect(wrapper.find('[data-state="loading"]').text()).toBe('Loading assets…');
        expect(JSON.parse(control(wrapper, 'data-action', 'next').attributes('data-props')).disabled).toBe(false);

        await control(wrapper, 'data-action', 'next').trigger('click');
        expect(get).toHaveBeenCalledTimes(2);

        resolve(answer([asset('A3'), asset('A4')], 2, 6));
        await flushPromises();
        expect(wrapper.find('[data-state="loading"]').exists()).toBe(false);
        expect(wrapper.find('[data-page]').text()).toBe('Page 2 of 3');
    });

    it('moves focus to the other pager button when the one pressed reaches its end', async () => {
        const { wrapper } = mountBrowser(
            [answer([asset('A1'), asset('A2')], 1, 6), answer([asset('A3'), asset('A4')], 2, 6), answer([asset('A5'), asset('A6')], 3, 6), answer([asset('A3'), asset('A4')], 2, 6), answer([asset('A1'), asset('A2')], 1, 6)],
            {},
            { attachTo: document.body },
        );
        await flushPromises();
        const next = control(wrapper, 'data-action', 'next');
        const previous = control(wrapper, 'data-action', 'previous');

        // Short of the end, focus stays on the button pressed
        next.element.focus();
        await next.trigger('click');
        await flushPromises();
        expect(document.activeElement).toBe(next.element);

        // At the last page, focus moves to Previous
        await next.trigger('click');
        await flushPromises();
        expect(document.activeElement).toBe(previous.element);

        // Back at the first page, focus moves to Next
        await previous.trigger('click');
        await flushPromises();
        expect(document.activeElement).toBe(previous.element);
        await previous.trigger('click');
        await flushPromises();
        expect(document.activeElement).toBe(next.element);

        wrapper.unmount();
    });

    it('shows an empty state when nothing matches', async () => {
        const { wrapper } = mountBrowser([answer([])]);
        await flushPromises();

        expect(wrapper.find('[data-state="empty"]').text()).toBe('No assets match this search.');
        expect(wrapper.find('ul').exists()).toBe(false);
    });

    it('shows the message the endpoint sends when a search fails, and clears the grid', async () => {
        const { wrapper } = mountBrowser([answer([asset('A1')]), failure('Bynder could not be reached. Try again shortly.')]);
        await flushPromises();

        await wrapper.find('form').trigger('submit');
        await flushPromises();

        const alert = wrapper.find('[data-state="error"]');
        expect(alert.attributes('role')).toBe('alert');
        expect(alert.text()).toBe('Bynder could not be reached. Try again shortly.');
        expect(wrapper.findAll('[data-asset]')).toHaveLength(0);
    });

    it('shows its own message when a failure carries none', async () => {
        const { wrapper } = mountBrowser([failure()]);
        await flushPromises();

        expect(wrapper.find('[data-state="error"]').text()).toBe('Bynder could not be searched. Try again shortly.');
    });

    it('clears an earlier error once a search succeeds', async () => {
        const { wrapper } = mountBrowser([failure('Down.'), answer([asset('A1')])]);
        await flushPromises();

        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(wrapper.find('[data-state="error"]').exists()).toBe(false);
        expect(wrapper.findAll('[data-asset]')).toHaveLength(1);
    });

    it('shows only the newest search when answers arrive out of order', async () => {
        let first;
        let firstFail;
        const get = vi.fn()
            .mockReturnValueOnce(new Promise((done) => { first = done; }))
            .mockResolvedValueOnce(answer([asset('NEW')]))
            .mockReturnValueOnce(new Promise((done, fail) => { firstFail = fail; }))
            .mockResolvedValueOnce(answer([asset('NEWER')]));
        const wrapper = mount(BynderBrowser, {
            props: { open: true, searchUrl: URL },
            global: { config: { globalProperties: { __: translate, $axios: { get } } } },
        });

        await wrapper.find('form').trigger('submit');
        await flushPromises();
        first(answer([asset('OLD')]));
        await flushPromises();
        expect(wrapper.findAll('[data-asset]').map((tile) => tile.attributes('data-asset'))).toEqual(['NEW']);

        await wrapper.find('form').trigger('submit');
        await wrapper.find('form').trigger('submit');
        await flushPromises();
        firstFail(failure('Stale failure.'));
        await flushPromises();
        expect(wrapper.find('[data-state="error"]').exists()).toBe(false);
        expect(wrapper.find('[data-state="loading"]').exists()).toBe(false);
        expect(wrapper.findAll('[data-asset]').map((tile) => tile.attributes('data-asset'))).toEqual(['NEWER']);
    });

    it('chooses several assets, returns their ids in order and closes', async () => {
        const { wrapper } = mountBrowser([answer([asset('A1'), asset('A2'), asset('A3')])]);
        await flushPromises();
        const select = control(wrapper, 'data-action', 'select');
        expect(JSON.parse(select.attributes('data-props')).disabled).toBe(true);

        await wrapper.find('[data-asset="A3"]').trigger('click');
        expect(select.text()).toBe('Select');
        await wrapper.find('[data-asset="A1"]').trigger('click');
        await wrapper.find('[data-asset="A2"]').trigger('click');
        await wrapper.find('[data-asset="A2"]').trigger('click');

        expect(wrapper.find('[data-asset="A1"]').attributes('aria-pressed')).toBe('true');
        expect(wrapper.find('[data-asset="A2"]').attributes('aria-pressed')).toBe('false');
        expect(JSON.parse(select.attributes('data-props')).disabled).toBe(false);
        expect(select.text()).toBe('Select 2 assets');

        await select.trigger('click');
        expect(wrapper.emitted('select')).toEqual([[['A3', 'A1']]]);
        expect(wrapper.emitted('update:open')).toEqual([[false]]);
    });

    it('keeps one asset when only one may be chosen', async () => {
        const { wrapper } = mountBrowser([answer([asset('A1'), asset('A2')])], { multiple: false });
        await flushPromises();

        await wrapper.find('[data-asset="A1"]').trigger('click');
        await wrapper.find('[data-asset="A2"]').trigger('click');
        await control(wrapper, 'data-action', 'select').trigger('click');

        expect(wrapper.emitted('select')).toEqual([[['A2']]]);
    });

    it('closes without choosing on cancel or when the stack closes', async () => {
        const { wrapper } = mountBrowser([answer([asset('A1')])]);
        await flushPromises();
        await wrapper.find('[data-asset="A1"]').trigger('click');

        await control(wrapper, 'data-action', 'cancel').trigger('click');
        await wrapper.find('[data-stack-close]').trigger('click');

        expect(wrapper.emitted('update:open')).toEqual([[false], [false]]);
        expect(wrapper.emitted('select')).toBeUndefined();
    });

    it('names every control for a screen reader and keeps them in the tab order', async () => {
        const { wrapper } = mountBrowser([answer([asset('A1')], 1, 3)]);
        await flushPromises();

        expect(JSON.parse(wrapper.find('[data-stub="Stack"]').attributes('data-props'))).toMatchObject({ title: 'Browse Bynder', size: 'full' });
        expect(wrapper.find('form').attributes('role')).toBe('search');
        expect(control(wrapper, 'data-field', 'keyword').element.closest('label').textContent).toContain('Search');
        expect(control(wrapper, 'data-field', 'tags').element.closest('label').textContent).toContain('Tags, separated by commas');
        expect(wrapper.find('[data-type="video"]').element.closest('label').textContent).toContain('video');
        expect(wrapper.find('legend').text()).toBe('Asset type');
        expect(wrapper.find('nav').attributes('aria-label')).toBe('Pages');
        expect(wrapper.find('[data-asset="A1"]').element.tagName).toBe('BUTTON');
        expect(wrapper.find('[data-asset="A1"]').attributes('type')).toBe('button');
        for (const action of ['search', 'previous', 'next', 'cancel', 'select']) {
            expect(control(wrapper, 'data-action', action).text()).not.toBe('');
        }
        expect(wrapper.findAll('[tabindex="-1"]')).toHaveLength(0);
        expect(JSON.parse(control(wrapper, 'data-action', 'search').attributes('data-props'))).toMatchObject({ type: 'submit', variant: 'primary' });
    });
});
