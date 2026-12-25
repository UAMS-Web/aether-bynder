// Control Panel entry point. Components, fieldtypes and Inertia pages register inside the
// booting callback so they run once Statamic has initialized.
import BrowseBynder from './pages/BrowseBynder.vue';
import BynderAssetFieldtype from './fieldtypes/BynderAssetFieldtype.vue';
import BynderBrowseStack from './components/BynderBrowseStack.vue';
import { browseBynderAction, STACK } from './fieldActions/browseBynder.js';

Statamic.booting(() => {
    // The asset browser's test page, rendered by BrowserController::show()
    Statamic.$inertia.register('aether-bynder::BrowseBynder', BrowseBynder);

    // The Bynder asset field, for the `bynder_asset` fieldtype
    Statamic.$components.register('bynder_asset-fieldtype', BynderAssetFieldtype);

    // The Browse Bynder action of the standard assets field, and the browser it opens
    Statamic.$components.register(STACK, BynderBrowseStack);
    Statamic.$fieldActions.add('assets-fieldtype', browseBynderAction(__));
});
