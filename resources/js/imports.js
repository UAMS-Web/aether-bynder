// The import of a chosen Bynder asset, shared by the Bynder asset field and the Browse Bynder action
// of the standard assets field (UAMS-Web/aether-bynder#51).

/**
 * The asset ids in a field's value: one id, a list of ids, or nothing.
 *
 * @param {unknown} value The value.
 * @returns {string[]} The ids, in order.
 */
export function assetIds(value) {
    if (Array.isArray(value)) {
        return value.filter((id) => typeof id === 'string' && id !== '');
    }

    return typeof value === 'string' && value !== '' ? [value] : [];
}

/**
 * The most assets a field holds, from its `max_files` setting.
 *
 * @param {object} config The field's config.
 * @returns {number|null} The maximum, or null for no limit.
 */
export function maxFiles(config) {
    const max = Number.parseInt(config?.max_files, 10);

    return Number.isInteger(max) && max > 0 ? max : null;
}

/**
 * Queue the import of one Bynder asset through the utility's import route, then poll its status
 * until it is imported or failed. A request that fails throws, as axios does.
 *
 * @param {object} axios The Control Panel's axios.
 * @param {{ importUrl: string, pollInterval?: number }} routes The import route, and the wait between polls in milliseconds.
 * @param {string} bynderId The Bynder asset's id.
 * @returns {Promise<object>} The final status: `state` is `imported`, with `assetId`, or `failed`, with `message`.
 */
export async function importBynderAsset(axios, { importUrl, pollInterval = 1000 }, bynderId) {
    const { data } = await axios.post(importUrl, { id: bynderId });
    for (;;) {
        const { data: status } = await axios.get(data.status);
        if (status.state === 'imported' || status.state === 'failed') {
            return status;
        }

        await new Promise((resolve) => setTimeout(resolve, pollInterval));
    }
}

/**
 * Import one Bynder asset and report the outcome rather than throw.
 *
 * @param {object} axios The Control Panel's axios.
 * @param {{ importUrl: string, pollInterval?: number }} routes The import route and the wait between polls.
 * @param {string} bynderId The Bynder asset's id.
 * @param {string} fallback The message for a failure that names none.
 * @returns {Promise<{ status: object|null, error: string|null }>} The imported status, or the failure's message.
 */
export async function tryImportBynderAsset(axios, routes, bynderId, fallback) {
    try {
        const status = await importBynderAsset(axios, routes, bynderId);

        return status.state === 'imported'
            ? { status, error: null }
            : { status: null, error: status.message ?? fallback };
    } catch (failure) {
        return { status: null, error: failure?.response?.data?.message ?? fallback };
    }
}
