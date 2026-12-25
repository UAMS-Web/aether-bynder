<script>
import { FieldtypeMixin } from '@statamic/cms';
import { Button } from '@statamic/cms/ui';
import BynderBrowser from '../components/BynderBrowser.vue';

/**
 * The Bynder asset field (UAMS-Web/aether-bynder#10): lists the assets the field holds, each with a
 * preview and a remove control, and opens the Bynder browser to add more. Each Bynder asset chosen
 * is imported through the utility's import route, which reuses an asset already imported, and the
 * field's value gains the Statamic asset's id once its import reports `imported`. A failed import
 * shows its message and leaves the value as it was.
 *
 * The value is always a list of asset ids here; the fieldtype stores one id for a field whose
 * `max_files` is 1. A field at its maximum hides the browse button, and a choice past the maximum
 * is cut to what fits. The metadata carries the previews of the assets already held, and the
 * search and import routes.
 */
// The asset ids in a value: one id, a list of ids, or nothing
function idsOf(value) {
    if (Array.isArray(value)) {
        return value.filter((id) => typeof id === 'string' && id !== '');
    }

    return typeof value === 'string' && value !== '' ? [value] : [];
}

export default {
    components: { BynderBrowser, Button },

    mixins: [FieldtypeMixin],

    data() {
        return {
            open: false,
            importing: 0,
            errors: [],
            previews: Object.fromEntries((this.meta.assets ?? []).map((asset) => [asset.id, asset])),
            // The asset ids the field holds, kept here so imports that finish together each add to the last
            ids: idsOf(this.value),
        };
    },

    watch: {
        value(value) {
            this.ids = idsOf(value);
        },
    },

    computed: {

        // The most assets the field holds, or null for no limit
        max() {
            const max = Number.parseInt(this.config.max_files, 10);

            return Number.isInteger(max) && max > 0 ? max : null;
        },

        // How many more assets fit
        room() {
            return this.max === null ? Infinity : Math.max(0, this.max - this.ids.length);
        },
    },

    methods: {
        // Import each chosen Bynder asset that fits, adding each asset as its import finishes
        async choose(bynderIds) {
            this.errors = [];
            const fitting = bynderIds.slice(0, this.room);
            this.importing += fitting.length;
            await Promise.all(fitting.map((bynderId) => this.importOne(bynderId)));
        },

        // Queue one import and wait for it, adding its asset or recording its failure
        async importOne(bynderId) {
            try {
                const { data } = await this.$axios.post(this.meta.importUrl, { id: bynderId });
                const status = await this.wait(data.status);
                if (status.state === 'imported') {
                    this.add(status);
                } else {
                    this.errors.push(status.message ?? this.__('The Bynder asset could not be imported.'));
                }
            } catch (failure) {
                this.errors.push(failure?.response?.data?.message ?? this.__('The Bynder asset could not be imported.'));
            } finally {
                this.importing -= 1;
            }
        },

        // Poll an import's status until it is imported or failed
        async wait(url) {
            for (;;) {
                const { data } = await this.$axios.get(url);
                if (data.state === 'imported' || data.state === 'failed') {
                    return data;
                }

                await new Promise((resolve) => setTimeout(resolve, this.meta.pollInterval ?? 1000));
            }
        },

        // Add an imported asset, unless the field already holds it or is full
        add(status) {
            this.previews = { ...this.previews, [status.assetId]: status.preview ?? { id: status.assetId, basename: status.path, isImage: false, thumbnail: null } };
            if (this.ids.includes(status.assetId) || this.room === 0) {
                return;
            }

            this.ids = [...this.ids, status.assetId];
            this.update(this.ids);
        },

        // Remove an asset from the field
        remove(id) {
            this.ids = this.ids.filter((held) => held !== id);
            this.update(this.ids);
        },
    },
};
</script>

<template>
    <div class="aether-bynder-field">
        <ul v-if="ids.length" class="aether-bynder-field__assets" data-assets>
            <li v-for="id in ids" :key="id" class="aether-bynder-field__asset" :data-asset="id">
                <img v-if="previews[id]?.thumbnail" :src="previews[id].thumbnail" alt="" class="aether-bynder-field__thumbnail" />
                <span class="aether-bynder-field__name">{{ previews[id]?.basename ?? id }}</span>
                <Button v-if="!isReadOnly" size="sm" variant="ghost" data-action="remove" :aria-label="__('Remove')" @click="remove(id)">{{ __('Remove') }}</Button>
            </li>
        </ul>

        <p v-if="importing > 0" role="status" data-importing>{{ __('Importing from Bynder…') }}</p>
        <p v-for="(error, index) in errors" :key="index" role="alert" class="aether-bynder-field__error" data-error>{{ error }}</p>

        <Button v-if="!isReadOnly && room > 0" data-action="browse" :disabled="importing > 0" @click="open = true">{{ __('Browse Bynder') }}</Button>

        <BynderBrowser v-model:open="open" :search-url="meta.searchUrl" :types="meta.types ?? []" :multiple="room > 1" @select="choose" />
    </div>
</template>
