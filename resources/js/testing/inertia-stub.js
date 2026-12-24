// Stand-in for `@statamic/cms/inertia` under Vitest. The stubs plugin covers `@statamic/cms` and
// `@statamic/cms/ui` only; the pages also import `Head`, which sets the document title in the
// Control Panel and renders nothing here.
import { defineComponent } from 'vue';

export const Head = defineComponent({ name: 'StubHead', render: () => null });
