// Stubs for the `@statamic/cms/ui` components this add-on uses beyond the harness's defaults
// (the `testing-statamic-cp-components` skill). Loaded after the harness as a setup file, so the
// stubs exist before any component is imported.
import { defineComponent, h } from 'vue';
import { builders, stubUi } from './statamic-harness.js';

// A stack renders its slot only while open, and hands its own close up as `update:open`
stubUi('Stack', defineComponent({
    name: 'StubStack',
    inheritAttrs: false,
    props: { open: { type: Boolean, default: false } },
    emits: ['update:open'],
    render() {
        if (!this.open) {
            return null;
        }

        return h('section', { 'data-stub': 'Stack', 'data-props': JSON.stringify(this.$attrs) }, [
            h('button', { type: 'button', 'data-stack-close': '', onClick: () => this.$emit('update:open', false) }, 'Close'),
            this.$slots.default?.(),
        ]);
    },
}));
stubUi('Header', builders.plain('Header', 'header'));
stubUi('Panel', builders.plain('Panel'));
