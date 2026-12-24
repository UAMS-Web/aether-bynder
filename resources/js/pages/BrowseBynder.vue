<script setup>
import { getCurrentInstance, ref } from 'vue';
import { Head } from '@statamic/cms/inertia';
import { Button, Header, Panel } from '@statamic/cms/ui';
import BynderBrowser from '../components/BynderBrowser.vue';

/**
 * The asset browser's test page (UAMS-Web/aether-bynder#6), under the Bynder utility: opens the
 * browser and lists the Bynder ids it returns, so the browser can be tried before a fieldtype
 * embeds it.
 */
defineProps({
    searchUrl: { type: String, required: true },
    types: { type: Array, default: () => [] },
});

const instance = getCurrentInstance().proxy;
const __ = (key) => instance.__(key);

const open = ref(false);
const multiple = ref(true);
const chosen = ref([]);
</script>

<template>
    <Head :title="__('Browse Bynder')" />

    <div class="max-w-4xl mx-auto" data-max-width-wrapper>
        <Header :title="__('Browse Bynder')" icon="assets" />

        <Panel>
            <div class="aether-bynder-browse-page">
                <label class="aether-bynder-browse-page__option">
                    <input v-model="multiple" type="checkbox" data-field="multiple" />
                    <span>{{ __('Allow more than one asset') }}</span>
                </label>

                <Button variant="primary" data-action="open" @click="open = true">{{ __('Browse Bynder') }}</Button>

                <div aria-live="polite">
                    <ul v-if="chosen.length" data-chosen>
                        <li v-for="id in chosen" :key="id"><code>{{ id }}</code></li>
                    </ul>
                    <p v-else data-chosen-none>{{ __('No asset chosen yet.') }}</p>
                </div>
            </div>
        </Panel>

        <BynderBrowser v-model:open="open" :search-url="searchUrl" :types="types" :multiple="multiple" @select="(ids) => (chosen = ids)" />
    </div>
</template>
