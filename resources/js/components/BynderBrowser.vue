<script setup>
import { computed, getCurrentInstance, nextTick, ref, watch } from 'vue';
import { Button, Input, Stack } from '@statamic/cms/ui';

/**
 * The Bynder asset browser (UAMS-Web/aether-bynder#6): a stack that searches Bynder through
 * `searchUrl` and lists one page of assets as a grid. Its parent opens it with `v-model:open`; on
 * confirming, it emits `select` with the chosen Bynder ids and closes. It imports nothing.
 *
 * The search runs when the stack opens, when the search form is submitted and when a type is
 * ticked. Paging reuses the filters of the last search, so text typed and not yet searched does
 * not change the next page.
 *
 * The pager buttons are disabled only at the ends of the results, never while a page loads, since
 * a button disabled under focus drops the focus out of the stack.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    searchUrl: { type: String, required: true },
    // The asset types offered as filters, in order.
    types: { type: Array, default: () => [] },
    // Whether more than one asset may be chosen.
    multiple: { type: Boolean, default: true },
});

const emit = defineEmits(['update:open', 'select']);

const instance = getCurrentInstance().proxy;
const __ = (key, replacements) => instance.__(key, replacements);

// The filters as typed, and the filters of the search the grid shows
const keyword = ref('');
const tags = ref('');
const chosenTypes = ref([]);
const applied = ref({ keyword: '', tags: '', types: [] });

// The grid
const items = ref([]);
const page = ref(1);
const limit = ref(0);
const total = ref(null);
const loading = ref(false);
const error = ref(null);
const selection = ref([]);

// The pager buttons, to keep focus in the pager when one reaches its end
const previousButton = ref(null);
const nextButton = ref(null);

// The number of the last page, when Bynder sent a total
const lastPage = computed(() => (total.value === null || limit.value === 0 ? null : Math.max(1, Math.ceil(total.value / limit.value))));

// Whether another page follows: by the total when there is one, else by a full page
const hasNext = computed(() => (lastPage.value === null ? items.value.length === limit.value && limit.value > 0 : page.value < lastPage.value));

// Fetch a page of the applied search, keeping only the newest answer
let latest = 0;
async function load(target) {
    const request = ++latest;
    loading.value = true;
    error.value = null;

    try {
        const { data } = await instance.$axios.get(props.searchUrl, {
            params: { keyword: applied.value.keyword, tags: applied.value.tags, types: applied.value.types, page: target },
        });
        if (request !== latest) {
            return;
        }

        items.value = data.items;
        page.value = data.page;
        limit.value = data.limit;
        total.value = data.total;
    } catch (failure) {
        if (request !== latest) {
            return;
        }

        items.value = [];
        error.value = failure?.response?.data?.message ?? __('Bynder could not be searched. Try again shortly.');
    } finally {
        if (request === latest) {
            loading.value = false;
        }
    }
}

// Turn the page; a press while a page loads does nothing. When the button pressed reaches its end
// and disables, focus moves to the other one so it is not lost.
async function turn(step) {
    if (loading.value) {
        return;
    }

    await load(page.value + step);
    await nextTick();
    const atEnd = step > 0 ? !hasNext.value : page.value <= 1;
    if (atEnd) {
        (step > 0 ? previousButton : nextButton).value?.$el?.focus();
    }
}

// Apply the typed filters and show their first page
function search() {
    applied.value = { keyword: keyword.value.trim(), tags: tags.value.trim(), types: [...chosenTypes.value] };
    load(1);
}

// Tick a type or clear it, and search with the result
function toggleType(type) {
    chosenTypes.value = chosenTypes.value.includes(type)
        ? chosenTypes.value.filter((chosen) => chosen !== type)
        : [...chosenTypes.value, type];
    search();
}

// Choose an asset; with single selection, choosing replaces the choice
function toggle(id) {
    if (selection.value.includes(id)) {
        selection.value = selection.value.filter((chosen) => chosen !== id);
    } else {
        selection.value = props.multiple ? [...selection.value, id] : [id];
    }
}

// Hand the chosen ids to the parent and close
function confirm() {
    emit('select', [...selection.value]);
    close();
}

function close() {
    emit('update:open', false);
}

// The dimensions of an asset, when Bynder sent both
function dimensions(item) {
    return item.width && item.height ? `${item.width} × ${item.height}` : null;
}

// Start each opening from a clean choice and the current filters
watch(
    () => props.open,
    (open) => {
        if (open) {
            selection.value = [];
            search();
        }
    },
    { immediate: true },
);
</script>

<template>
    <Stack :open="open" :title="__('Browse Bynder')" size="full" @update:open="(value) => emit('update:open', value)">
        <div class="aether-bynder-browser" data-bynder-browser>
            <form class="aether-bynder-browser__search" role="search" @submit.prevent="search">
                <label class="aether-bynder-browser__field">
                    <span>{{ __('Search') }}</span>
                    <Input v-model="keyword" type="search" name="keyword" data-field="keyword" />
                </label>
                <label class="aether-bynder-browser__field">
                    <span>{{ __('Tags, separated by commas') }}</span>
                    <Input v-model="tags" name="tags" data-field="tags" />
                </label>
                <Button type="submit" variant="primary" data-action="search">{{ __('Search') }}</Button>
            </form>

            <fieldset v-if="types.length" class="aether-bynder-browser__types">
                <legend class="aether-bynder-browser__hidden">{{ __('Asset type') }}</legend>
                <label v-for="type in types" :key="type" class="aether-bynder-browser__type">
                    <input
                        type="checkbox"
                        :value="type"
                        :checked="chosenTypes.includes(type)"
                        :data-type="type"
                        @change="toggleType(type)"
                    />
                    <span>{{ type }}</span>
                </label>
            </fieldset>

            <p v-if="error" role="alert" class="aether-bynder-browser__state aether-bynder-browser__state--error" data-state="error">{{ error }}</p>
            <p v-else-if="loading" role="status" class="aether-bynder-browser__state" data-state="loading">{{ __('Loading assets…') }}</p>
            <p v-else-if="!items.length" role="status" class="aether-bynder-browser__state" data-state="empty">{{ __('No assets match this search.') }}</p>

            <ul v-if="items.length" class="aether-bynder-browser__grid" :aria-busy="loading">
                <li v-for="item in items" :key="item.id">
                    <button
                        type="button"
                        class="aether-bynder-browser__tile"
                        :aria-pressed="selection.includes(item.id) ? 'true' : 'false'"
                        :data-asset="item.id"
                        @click="toggle(item.id)"
                    >
                        <img v-if="item.thumbnail" :src="item.thumbnail" :alt="item.name" class="aether-bynder-browser__thumb" loading="lazy" />
                        <span v-else class="aether-bynder-browser__placeholder" aria-hidden="true">{{ item.type }}</span>
                        <span class="aether-bynder-browser__name">{{ item.name }}</span>
                        <span class="aether-bynder-browser__meta">
                            {{ item.type }}<template v-if="dimensions(item)">, {{ dimensions(item) }}</template>
                        </span>
                    </button>
                </li>
            </ul>

            <nav class="aether-bynder-browser__pages" :aria-label="__('Pages')">
                <Button ref="previousButton" :disabled="page <= 1" data-action="previous" @click="turn(-1)">{{ __('Previous page') }}</Button>
                <span data-page>{{ lastPage === null ? __('Page :page', { page }) : __('Page :page of :last', { page, last: lastPage }) }}</span>
                <Button ref="nextButton" :disabled="!hasNext" data-action="next" @click="turn(1)">{{ __('Next page') }}</Button>
            </nav>

            <div class="aether-bynder-browser__actions">
                <Button data-action="cancel" @click="close">{{ __('Cancel') }}</Button>
                <Button variant="primary" :disabled="!selection.length" data-action="select" @click="confirm">
                    {{ selection.length > 1 ? __('Select :count assets', { count: selection.length }) : __('Select') }}
                </Button>
            </div>
        </div>
    </Stack>
</template>
