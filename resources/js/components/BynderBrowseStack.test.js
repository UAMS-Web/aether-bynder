import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import BynderBrowseStack from './BynderBrowseStack.vue';
import BynderBrowser from './BynderBrowser.vue';

// The Bynder browser as the Browse Bynder action of an assets field opens it (UAMS-Web/aether-bynder#51).

function mountStack(props = {}) {
    const get = vi.fn(async () => ({ data: { items: [], page: 1, limit: 24, total: 0 } }));

    return mount(BynderBrowseStack, {
        props: { searchUrl: '/cp/utilities/bynder/media', types: ['image'], multiple: false, ...props },
        global: { config: { globalProperties: { __: (key) => key, $axios: { get } } } },
    });
}

describe('BynderBrowseStack', () => {
    it('opens the browser at once with its props', async () => {
        const wrapper = mountStack();
        await flushPromises();

        expect(wrapper.findComponent(BynderBrowser).props()).toMatchObject({ open: true, searchUrl: '/cp/utilities/bynder/media', types: ['image'], multiple: false });
    });

    it('hands on the chosen ids', () => {
        const wrapper = mountStack();

        wrapper.findComponent(BynderBrowser).vm.$emit('select', ['A1']);

        expect(wrapper.emitted('select')).toEqual([[['A1']]]);
    });

    it('reports a close, and nothing for an opening', () => {
        const wrapper = mountStack();

        wrapper.findComponent(BynderBrowser).vm.$emit('update:open', true);
        expect(wrapper.emitted('close')).toBeUndefined();

        wrapper.findComponent(BynderBrowser).vm.$emit('update:open', false);
        expect(wrapper.emitted('close')).toEqual([[]]);
    });
});
