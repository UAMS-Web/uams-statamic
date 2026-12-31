/**
 * When extending the control panel, be sure to uncomment the necessary code for your build process:
 * https://statamic.dev/extending/control-panel
 */

// ---------------------------------------
// Custom Fieldtypes
// ---------------------------------------

/**
 * CTDL class (CredentialRegistry chained selects)
 */

import CtdlClassFieldtype from './components/fieldtypes/CtdlClassFieldtype.vue';

Statamic.booting(() => {
    Statamic.$components.register('ctdl_class-fieldtype', CtdlClassFieldtype);
});

/**
 * Orphan Banner Fieldtype
 * (universal read-only CP warning when a routable + hierarchical collection
 * entry is orphaned by an unpublished ancestor and redirects on the live site —
 * see App\Fieldtypes\OrphanBanner, UAMS-Web/uams-statamic-archive#1429; folded knowledge_bases onto this in
 * UAMS-Web/uams-statamic-archive#1455, retiring the bespoke KbOrphanBanner)
 */

import OrphanBannerFieldtype from './components/fieldtypes/OrphanBannerFieldtype.vue';

Statamic.booting(() => {
    Statamic.$components.register('orphan_banner-fieldtype', OrphanBannerFieldtype);
});

/**
 * Publish Dependency Banner Fieldtype
 * (opt-in read-only CP warning when a dependent entry's declared
 * `publish_depends_on` source(s) are down, so the entry is redirected + hidden
 * from listings on the live site — see App\Fieldtypes\PublishDependencyBanner,
 * UAMS-Web/uams-statamic-archive#1593; mirrors the orphan_banner mechanism)
 */

import PublishDependencyBannerFieldtype from './components/fieldtypes/PublishDependencyBannerFieldtype.vue';

Statamic.booting(() => {
    Statamic.$components.register('publish_dependency_banner-fieldtype', PublishDependencyBannerFieldtype);
});

// ---------------------------------------
// Shared Fieldtype Components
// ---------------------------------------

/**
 * Group Fieldtype Shell
 * (`uams-web/aether-people` renders it by name, and `uams-web/aether-fieldtypes` ships it without
 * registering it. That add-on registers `custom-input`, `custom-text-input` and `has-subfields`
 * itself)
 */

import GroupFieldtypeShell from '../../vendor/uams-web/aether-fieldtypes/resources/js/components/fieldtypes/partials/GroupFieldtypeShell.vue';

Statamic.booting(() => {
    Statamic.$components.register('group-fieldtype-shell', GroupFieldtypeShell);
});

// ---------------------------------------
// Pages
// ---------------------------------------

/**
 * Link Health utility (UAMS-Web/uams-statamic#174)
 */

import LinkHealth from './pages/LinkHealth.vue';
import LinkHealthDismissals from './pages/LinkHealthDismissals.vue';

Statamic.booting(() => {
    Statamic.$inertia.register('uams::LinkHealth', LinkHealth);
    Statamic.$inertia.register('uams::LinkHealthDismissals', LinkHealthDismissals);
});

// ---------------------------------------
// Custom Field Conditions
// ---------------------------------------

/**
 * Custom Field Conditions
 */

import './conditions.js';
