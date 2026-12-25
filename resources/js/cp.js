// Control Panel entry point. Components, fieldtypes and Inertia pages register inside the
// booting callback so they run once Statamic has initialized.
import BrowseBynder from './pages/BrowseBynder.vue';
import BynderAssetFieldtype from './fieldtypes/BynderAssetFieldtype.vue';

Statamic.booting(() => {
    // The asset browser's test page, rendered by BrowserController::show()
    Statamic.$inertia.register('aether-bynder::BrowseBynder', BrowseBynder);

    // The Bynder asset field, for the `bynder_asset` fieldtype
    Statamic.$components.register('bynder_asset-fieldtype', BynderAssetFieldtype);
});
