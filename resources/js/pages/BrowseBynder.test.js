import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import BrowseBynder from './BrowseBynder.vue';
import BynderBrowser from '../components/BynderBrowser.vue';

// The asset browser's test page (UAMS-Web/aether-bynder#6): it opens the browser and lists the ids
// the browser returns.

function translate(key, replacements = {}) {
    return Object.entries(replacements).reduce((text, [name, value]) => text.replaceAll(`:${name}`, String(value)), key);
}

// Mount the page with a fake search that lists two assets
function mountPage() {
    const get = vi.fn().mockResolvedValue({ data: { items: [{ id: 'A1', name: 'One', type: 'image' }, { id: 'A2', name: 'Two', type: 'image' }], page: 1, limit: 24, total: 2 } });
    const wrapper = mount(BrowseBynder, {
        props: { searchUrl: '/cp/utilities/bynder/media', types: ['image', 'video'] },
        global: { config: { globalProperties: { __: translate, $axios: { get } } } },
    });

    return { wrapper, get };
}

// The page's open button; the harness's Button stub carries the passed attributes in `data-props`
function openButton(wrapper) {
    return wrapper.findAll('[data-stub="Button"]').find((node) => JSON.parse(node.attributes('data-props')).variant === 'primary' && node.text() === 'Browse Bynder');
}

describe('BrowseBynder', () => {
    it('starts with the browser closed and nothing chosen', () => {
        const { wrapper, get } = mountPage();

        expect(wrapper.findComponent(BynderBrowser).props()).toMatchObject({ open: false, searchUrl: '/cp/utilities/bynder/media', types: ['image', 'video'], multiple: true });
        expect(wrapper.find('[data-chosen-none]').text()).toBe('No asset chosen yet.');
        expect(JSON.parse(wrapper.find('[data-stub="Header"]').attributes('data-props'))).toMatchObject({ title: 'Browse Bynder', icon: 'assets' });
        expect(get).not.toHaveBeenCalled();
    });

    it('opens the browser and lists the ids it returns', async () => {
        const { wrapper, get } = mountPage();

        await openButton(wrapper).trigger('click');
        await flushPromises();
        expect(get).toHaveBeenCalledTimes(1);

        await wrapper.find('[data-asset="A2"]').trigger('click');
        await wrapper.find('[data-asset="A1"]').trigger('click');
        await wrapper.findAll('[data-stub="Button"]').find((node) => node.text() === 'Select 2 assets').trigger('click');

        expect(wrapper.findComponent(BynderBrowser).props('open')).toBe(false);
        expect(wrapper.findAll('[data-chosen] code').map((node) => node.text())).toEqual(['A2', 'A1']);
        expect(wrapper.find('[data-chosen-none]').exists()).toBe(false);
    });

    it('passes single selection to the browser when the box is cleared', async () => {
        const { wrapper } = mountPage();

        await wrapper.find('[data-field="multiple"]').setValue(false);

        expect(wrapper.findComponent(BynderBrowser).props('multiple')).toBe(false);
        expect(wrapper.find('[data-field="multiple"]').element.closest('label').textContent).toContain('Allow more than one asset');
    });
});
