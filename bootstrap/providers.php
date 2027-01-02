<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use App\Providers\BardContentSanitizerServiceProvider;
use App\Providers\BardMutatorServiceProvider;
use App\Providers\CampaignEmailPolicyServiceProvider;
use App\Providers\ComputedPropertiesProvider;
use App\Providers\CustomEntryServiceProvider;
use App\Providers\CustomFieldComposerServiceProvider;
use App\Providers\EmailBuilderServiceProvider;
use App\Providers\EventServiceProvider;
use App\Providers\FrontEndAccountsServiceProvider;
use App\Providers\KnowledgeBaseServiceProvider;
use App\Providers\ListingsManagementServiceProvider;
use App\Providers\MapsServiceProvider;
use App\Providers\PeopleCollectionServiceProvider;
use App\Providers\RequestAwareSitesServiceProvider;
use App\Providers\SchemaServiceProvider;
use App\Providers\SearchServiceProvider;
use App\Providers\SecurityDefaultsServiceProvider;
use App\Providers\SiteClearGuardServiceProvider;
use App\Providers\StaticCachingServiceProvider;
use App\Providers\StillatRelationshipsServiceProvider;
use App\Providers\ValidationServiceProvider;

return [
    RequestAwareSitesServiceProvider::class,
    AppServiceProvider::class,
    PeopleCollectionServiceProvider::class,
    KnowledgeBaseServiceProvider::class,
    ComputedPropertiesProvider::class,
    BardMutatorServiceProvider::class,
    BardContentSanitizerServiceProvider::class,
    EventServiceProvider::class,
    FrontEndAccountsServiceProvider::class,
    CustomEntryServiceProvider::class,
    ListingsManagementServiceProvider::class,
    MapsServiceProvider::class,
    EmailBuilderServiceProvider::class,
    ValidationServiceProvider::class,
    CustomFieldComposerServiceProvider::class,
    SchemaServiceProvider::class,
    SearchServiceProvider::class,
    StaticCachingServiceProvider::class,
    StillatRelationshipsServiceProvider::class,
    SecurityDefaultsServiceProvider::class,
    SiteClearGuardServiceProvider::class,
    CampaignEmailPolicyServiceProvider::class,
];
