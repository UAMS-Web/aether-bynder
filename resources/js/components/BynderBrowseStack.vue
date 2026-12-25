<script setup>
import BynderBrowser from './BynderBrowser.vue';

/**
 * The Bynder browser as the Browse Bynder action of an assets field opens it
 * (UAMS-Web/aether-bynder#51). The action appends this component to the Control Panel with
 * `Statamic.$components.append()`, so it opens at once; it emits `select` with the chosen Bynder
 * ids, and `close` whenever the browser closes, chosen or not.
 */
defineProps({
    searchUrl: { type: String, required: true },
    // The asset types offered as filters, in order.
    types: { type: Array, default: () => [] },
    // Whether more than one asset may be chosen.
    multiple: { type: Boolean, default: true },
});

const emit = defineEmits(['select', 'close']);

// Report a close; the browser never reopens itself
function changed(open) {
    if (!open) {
        emit('close');
    }
}
</script>

<template>
    <BynderBrowser :open="true" :search-url="searchUrl" :types="types" :multiple="multiple" @select="(ids) => emit('select', ids)" @update:open="changed" />
</template>
