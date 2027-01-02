<?php

declare(strict_types=1);

use App\Listeners\MarkNewPortrait;
use App\Rules\PortraitAnswer;
use App\Statamic\Eloquent\Assets\Asset;
use App\Support\Statamic\Assets\AssetValidationSatisfiedResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Validator as LaravelValidator;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Events\AssetUploaded;
use Statamic\Facades\Asset as AssetFacade;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Blueprint;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint as StatamicBlueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use Statamic\Fields\Validator as FieldsValidator;
use Tests\TestCase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;

uses(TestCase::class);

covers(PortraitAnswer::class, MarkNewPortrait::class, AssetValidationSatisfiedResolver::class);

/**
 * @command  php artisan test --compact tests/Feature/Assets/PortraitAnswerExemptionTest.php
 */
beforeEach(function (): void {
    Storage::fake('portraits');
    Storage::fake('portraits_wide');
    Queue::fake();

    $user = mustBe(FileStatamicUser::class, User::make(), 'the acting user');
    $user->id('portrait-answer-user');
    $user->email('portrait-answer@example.test');
    $user->makeSuper();
    actingAs($user);
});

/**
 * The four questions and the place, in the order the form asks them.
 *
 * @return list<string>
 */
function portraitQuestions(): array
{
    return ['date_taken', 'studio_query', 'background_query', 'direction_query', 'geographic_location'];
}

/**
 * Upload a portrait through Statamic, as the Control Panel and the importer both do, then store
 * what the importer stores afterward.
 *
 * @param  array<string, mixed>  $stored
 */
function uploadedPortrait(string $handle, array $stored = []): Asset
{
    $container = mustBe(StatamicAssetContainer::class, AssetContainer::find($handle), 'the container');
    $asset = mustBe(Asset::class, $container->makeAsset('person-'.uniqid().'.jpg'), 'the new asset');
    $asset->upload(UploadedFile::fake()->image('person.jpg', 1200, 1600));

    foreach ($stored as $key => $value) {
        $asset->set($key, $value);
    }

    $asset->save();

    return $asset;
}

/**
 * A portrait stored before uploads were marked, as the ones already on the site are.
 */
function earlierPortrait(string $handle): Asset
{
    $asset = uploadedPortrait($handle);
    $asset->remove(PortraitAnswer::NEW_UPLOAD);
    $asset->save();

    return $asset;
}

/**
 * The questions a validation of stored values alone refuses, which names no portrait.
 *
 * @return list<string>
 */
function refusedOfNoValues(): array
{
    $blueprint = mustBe(StatamicBlueprint::class, Blueprint::find('assets.portraits'), 'the portrait blueprint');
    $fields = mustBe(Fields::class, $blueprint->fields()->addValues([]), 'the fields');
    $validator = mustBe(FieldsValidator::class, $fields->validator(), 'the validator');
    $laravel = mustBe(LaravelValidator::class, $validator->validator(), 'the Laravel validator');

    return array_values(array_intersect(portraitQuestions(), array_map(strval(...), array_keys($laravel->errors()->toArray()))));
}

/**
 * Save a portrait through the Control Panel's own request, and return the questions it refused.
 *
 * Other required fields of the blueprint are not this rule's business, so only these five are read.
 *
 * @param  array<string, mixed>  $values
 * @return list<string>
 */
function refusedQuestions(Asset $asset, array $values = []): array
{
    $response = patchJson(
        mustBeString(cp_route('assets.update', base64_encode(mustBeString($asset->id(), 'the asset ID'))), 'the update route'),
        ['alt' => 'A changed alt text', 'exempt_from_alt' => false, ...$values],
    );

    expect($response->status())->toBeIn([200, 422]);
    $errors = $response->json('errors');

    return array_values(array_intersect(portraitQuestions(), \is_array($errors) ? array_map(strval(...), array_keys($errors)) : []));
}

it('asks nothing of an imported portrait', function (string $handle): void {
    $asset = uploadedPortrait($handle, ['original_wordpress_url' => 'https://example.test/person.jpg']);

    expect(refusedQuestions($asset))->toBe([])
        ->and(refusedQuestions($asset, ['studio_query' => true, 'background_query' => null]))->toBe([]);
})->with(['portraits', 'portraits_wide']);

it('saves an imported portrait with the values the edit form holds', function (string $handle): void {
    $asset = uploadedPortrait($handle, ['original_wordpress_url' => 'https://example.test/person.jpg', 'alt' => 'A person']);
    $encoded = base64_encode(mustBeString($asset->id(), 'the asset ID'));
    $values = getJson(mustBeString(cp_route('assets.show', $encoded), 'the show route'))->assertOk()->json('data.values');

    patchJson(
        mustBeString(cp_route('assets.update', $encoded), 'the update route'),
        [...(\is_array($values) ? $values : []), 'alt' => 'Another description'],
    )->assertOk();
})->with(['portraits', 'portraits_wide']);

it('asks nothing of a portrait stored before uploads were marked', function (string $handle): void {
    expect(refusedQuestions(earlierPortrait($handle)))->toBe([]);
})->with(['portraits', 'portraits_wide']);

it('asks a new upload every question that applies', function (string $handle): void {
    $asset = uploadedPortrait($handle);

    expect($asset->get(PortraitAnswer::NEW_UPLOAD))->toBeTrue()
        ->and(refusedQuestions($asset))->toBe(['date_taken', 'studio_query', 'direction_query', 'geographic_location'])
        ->and(refusedQuestions($asset, ['studio_query' => true, 'background_query' => null]))
        ->toBe(['date_taken', 'background_query', 'direction_query', 'geographic_location']);
})->with(['portraits', 'portraits_wide']);

it('takes "no" for an answer on a new upload', function (): void {
    expect(refusedQuestions(uploadedPortrait('portraits'), [
        'studio_query' => false,
        'direction_query' => false,
    ]))->toBe(['date_taken', 'geographic_location']);
});

it('does not let an answer be cleared, however the portrait came', function (): void {
    $asset = uploadedPortrait('portraits', [
        'original_wordpress_url' => 'https://example.test/person.jpg',
        'direction_query' => false,
        'geographic_location' => 'a-place',
    ]);

    expect(refusedQuestions($asset))->toBe(['direction_query', 'geographic_location']);
});

it('applies the same rule where a selected portrait is checked', function (): void {
    $imported = uploadedPortrait('portraits', ['original_wordpress_url' => 'https://example.test/person.jpg']);

    expect(PortraitAnswer::validating($imported, refusedOfNoValues(...)))->toBe([])
        ->and(PortraitAnswer::validating(uploadedPortrait('portraits'), refusedOfNoValues(...)))
        ->toBe(['date_taken', 'studio_query', 'direction_query', 'geographic_location']);
});

it('asks every question where it cannot tell which portrait it is', function (): void {
    expect(refusedOfNoValues())->toBe(['date_taken', 'studio_query', 'direction_query', 'geographic_location']);
});

it('asks the questions of an upload that takes the name of an imported portrait', function (string $handle): void {
    $imported = uploadedPortrait($handle, ['original_wordpress_url' => 'https://example.test/person.jpg']);

    $id = postJson(mustBeString(cp_route('assets.store'), 'the upload route'), [
        'container' => $handle,
        'folder' => '/',
        'option' => 'timestamp',
        'file' => UploadedFile::fake()->image($imported->basename(), 1200, 1600),
    ])->assertSuccessful()->json('data.id');

    $uploaded = mustBe(Asset::class, AssetFacade::find(mustBeString($id, 'the new asset ID')), 'the new portrait');
    $kept = mustBe(Asset::class, AssetFacade::find(mustBeString($imported->id(), 'the asset ID')), 'the imported portrait');

    expect($uploaded->path())->not->toBe($kept->path())
        ->and(refusedQuestions($uploaded))->toBe(['date_taken', 'studio_query', 'direction_query', 'geographic_location'])
        ->and($kept->get('original_wordpress_url'))->toBe('https://example.test/person.jpg')
        ->and(refusedQuestions($kept))->toBe([]);
})->with(['portraits', 'portraits_wide']);

it('says nothing about portraits on the form of another image', function (): void {
    $instructions = static function (string $name): mixed {
        $blueprint = mustBe(StatamicBlueprint::class, Blueprint::find('assets.'.$name), 'the blueprint');

        return mustBe(Field::class, $blueprint->field('date_taken'), 'the date field')->get('instructions');
    };

    expect($instructions('images'))->toBeNull()
        ->and($instructions('portraits'))->toContain('imported portrait');
});

it('stores the mark itself, without another save', function (string $handle): void {
    $container = mustBe(StatamicAssetContainer::class, AssetContainer::find($handle), 'the container');
    Storage::disk($handle)->put('person.jpg', 'x');
    $asset = mustBe(Asset::class, $container->makeAsset('person.jpg'), 'the new asset');
    $asset->saveQuietly();

    new MarkNewPortrait()->handle(new AssetUploaded($asset, 'person.jpg'));

    expect(mustBe(Asset::class, $container->makeAsset('person.jpg'), 'the stored asset')->get(PortraitAnswer::NEW_UPLOAD))->toBeTrue();
})->with(['portraits', 'portraits_wide']);

it('marks no upload outside the portrait containers', function (): void {
    Storage::fake('images');
    $container = mustBe(StatamicAssetContainer::class, AssetContainer::find('images'), 'the images container');
    $asset = mustBe(Asset::class, $container->makeAsset('scene.jpg'), 'the new asset');
    $asset->upload(UploadedFile::fake()->image('scene.jpg', 80, 60));

    $stored = mustBe(Asset::class, AssetFacade::find(mustBeString($asset->id(), 'the asset ID')), 'the stored asset');

    expect($stored->get(PortraitAnswer::NEW_UPLOAD))->toBeNull();
});
