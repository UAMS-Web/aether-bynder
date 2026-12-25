import { assetIds, maxFiles, tryImportBynderAsset } from '../imports.js';

/**
 * The Browse Bynder action of Statamic's standard assets field (UAMS-Web/aether-bynder#51),
 * registered with `Statamic.$fieldActions.add('assets-fieldtype', ...)`: the field-action API of
 * `statamic/cms` 6.43.2, which shows a quick action as a button in the field's header.
 *
 * The action shows only where the field's container is the one Bynder imports into, the user may
 * upload to it, the field allows uploads and has no dynamic folder, and the field has room for
 * another asset. The add-on provides the container and the routes as `aetherBynder` in the Control
 * Panel's script variables, and only to a user with the `access bynder utility` permission. Choosing
 * assets imports each one that fits, into the import folder rather than the field's own `folder`,
 * then adds the imported assets to the field's value at once; each failed import shows its message
 * as an error toast and adds nothing.
 */

/** The name the Bynder browser's stack is registered under, for `Statamic.$components.append()`. */
export const STACK = 'aether-bynder-browse-stack';

// The container and routes the add-on provides, or null when the user may not use Bynder
function settings() {
    return Statamic.$config.get('aetherBynder') ?? null;
}

// How many more assets the field holds
function room(config, value) {
    const max = maxFiles(config);

    return max === null ? Infinity : Math.max(0, max - assetIds(value).length);
}

// Open the Bynder browser and wait for the ids chosen in it: none when it closes without a choice
function choose({ searchUrl, types }, multiple) {
    return new Promise((resolve) => {
        const stack = Statamic.$components.append(STACK, { props: { searchUrl, types: types ?? [], multiple } });
        let settled = false;
        const finish = (ids) => {
            if (!settled) {
                settled = true;
                Statamic.$components.destroy(stack.id);
                resolve(ids);
            }
        };
        stack.on('select', finish);
        stack.on('close', () => finish([]));
    });
}

/**
 * Choose Bynder assets, import those that fit, and add the imported assets to the field.
 *
 * @param {object} payload The field-action payload: the fieldtype `vm`, its `config`, `update`, `handle` and `fieldPathPrefix`.
 * @returns {Promise<void>} Settles once the imports finish and the value is updated.
 */
export async function browse({ vm, config, update, fieldPathPrefix, handle }) {
    const progressName = `aether-bynder-${fieldPathPrefix ?? handle}`;
    const routes = settings();
    const chosen = await choose(routes, room(config, vm.value) > 1);
    const fitting = chosen.slice(0, room(config, vm.value));
    if (fitting.length === 0) {
        return;
    }

    // Show the field as loading while the imports run, not while the browser is open
    const fallback = vm.__('The Bynder asset could not be imported.');
    vm.$progress.loading(progressName, true);
    const results = await Promise.all(fitting.map((bynderId) => tryImportBynderAsset(vm.$axios, routes, bynderId, fallback)));
    vm.$progress.loading(progressName, false);

    // Show each failure, and add each imported asset the field does not hold, as far as the field has room
    const ids = assetIds(vm.value);
    const max = maxFiles(config);
    for (const { status, error } of results) {
        if (status === null) {
            vm.$toast.error(error);
        } else if (!ids.includes(status.assetId) && (max === null || ids.length < max)) {
            ids.push(status.assetId);
        }
    }

    if (ids.length !== assetIds(vm.value).length) {
        update(ids);
    }
}

/**
 * The action, as `Statamic.$fieldActions.add()` takes it.
 *
 * @param {(key: string) => string} translate The Control Panel's `__`.
 * @returns {object} The field action.
 */
export function browseBynderAction(translate) {
    return {
        title: translate('Browse Bynder'),
        icon: 'download',
        quick: true,
        visible: ({ config, meta, value }) => {
            const routes = settings();

            return routes !== null
                && meta?.container?.id === routes.container
                && meta.container.can_upload === true
                && config?.allow_uploads !== false
                && !config?.dynamic
                && room(config, value) > 0;
        },
        // Return nothing, so Statamic shows no progress while the browser is open; `browse` shows its own
        run: (payload) => {
            browse(payload);
        },
    };
}
