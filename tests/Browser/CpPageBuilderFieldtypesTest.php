<?php

declare(strict_types=1);

use Statamic\Auth\User;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Stache;

/*
 * The page builder and article-with-sets fieldtypes come from
 * uams-web/aether-page-builder. Neither registers a Control Panel component of
 * its own, so each must name a stock one (replicator and Bard), or the entry
 * editor shows "Component ... does not exist" in place of the field
 * (UAMS-Web/aether-page-builder#19, fixed in v0.1.1).
 *
 * Isolation: a throwaway super user, collection and blueprint are created in
 * setUp and removed in tearDown, as in CpFieldtypeSmokeTest.
 */

$collectionHandle = 'page_builder_smoke';

beforeEach(function () use ($collectionHandle) {
    $this->cpEmail = 'smoke-'.uniqid().'@example.test';
    $this->cpPassword = 'smoke-password-'.uniqid();
    $this->cpUser = seedCpSuperUser($this->cpEmail, $this->cpPassword);

    $collection = Collection::make($collectionHandle);
    $collection->title('Page Builder Smoke');
    $collection->save();

    $blueprint = Blueprint::makeFromFields([
        'smoke_page_builder' => [
            'type' => 'aether_page_builder',
            'display' => 'Smoke Page Builder',
            'button_label' => 'Add smoke block',
        ],
        'smoke_article' => [
            'type' => 'aether_article_with_sets',
            'display' => 'Smoke Article',
        ],
    ]);
    $blueprint->setHandle($collectionHandle);
    $blueprint->setNamespace('collections.'.$collectionHandle);
    $blueprint->save();

    Stache::refresh();
});

afterEach(function () use ($collectionHandle) {
    Collection::find($collectionHandle)?->delete();
    /** @var Statamic\Fields\Blueprint|null $smokeBlueprint */
    $smokeBlueprint = Blueprint::find('collections.'.$collectionHandle.'.'.$collectionHandle);
    $smokeBlueprint?->delete();
    /** @var User|null $cpUser */
    $cpUser = $this->cpUser;
    $cpUser?->delete();
    Stache::refresh();
});

it('renders the page builder and article-with-sets editors in the CP entry editor', function () use ($collectionHandle) {
    /** @var string $email */
    $email = $this->cpEmail;
    /** @var string $password */
    $password = $this->cpPassword;
    $loggedIn = loginToCp($email, $password);
    $page = $loggedIn->navigate('/cp/collections/'.$collectionHandle.'/entries/create/default');

    // Wait for the publish form to mount before asserting on its fields.
    waitToSee($page, 'Smoke Article');

    // The replicator editor renders the field's add button; Bard renders its editable area.
    $page->assertSee('Add smoke block');
    $page->assertPresent('.ProseMirror');
    $page->assertDontSee('does not exist');

    assertNoAppJavaScriptErrors($page);
});
