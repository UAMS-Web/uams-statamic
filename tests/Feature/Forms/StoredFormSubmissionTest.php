<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ViewErrorBag;
use Statamic\Events\FormSubmitted;
use Statamic\Facades\Form as FormFacade;
use Statamic\Facades\Site as SiteFacade;
use Statamic\Facades\Stache;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Forms\Form;
use Statamic\Forms\Submission;
use Statamic\Sites\Site;
use Statamic\Stache\Stores\Store;
use Tests\Support\FormsSubmodule;
use Tests\TestCase;

use function Pest\Laravel\from;
use function Pest\Laravel\post;
use function Pest\Laravel\withServerVariables;

/**
 * Proves each form of this site takes a submission with the fields that are stored beside its
 * settings (#2890).
 *
 * The subject is the stored forms and the setting that finds their fields, which have no class to
 * cover, so the test declares `coversNothing()`.
 *
 * @command  php artisan test --compact tests/Feature/Forms/StoredFormSubmissionTest.php
 */
uses(TestCase::class);

/**
 * Per-test submissions directory, so no submission reaches the site's own.
 *
 * @var string Filesystem path to the per-test submissions directory.
 */
$storedFormSubsDir = '';

beforeEach(function () use (&$storedFormSubsDir): void {
    FormsSubmodule::skipUnlessInitialized();

    // Send no notification, and keep the uploads off the real disk
    Queue::fake();
    Storage::fake('local');

    // Point stored submissions at a throwaway directory
    $storedFormSubsDir = storage_path('framework/testing/subs-'.uniqid('', true));
    File::ensureDirectoryExists($storedFormSubsDir);
    Config::set('statamic.forms.submissions', $storedFormSubsDir);
    /** @var Store $submissionsStore */
    $submissionsStore = Stache::store('form-submissions');
    $submissionsStore->directory($storedFormSubsDir);
});

afterEach(function () use (&$storedFormSubsDir): void {
    // Remove the throwaway directory
    if ($storedFormSubsDir !== '' && File::isDirectory($storedFormSubsDir)) {
        File::deleteDirectory($storedFormSubsDir);
    }
});

/**
 * A value the field accepts.
 *
 * @param  Field  $field  A required field of a stored form.
 */
function storedFormFieldValue(Field $field): mixed
{
    $handle = mustBeString($field->handle(), 'field handle');
    $options = $field->get('options');

    // Choose the first option, which is either a key and a label or the key alone
    if (is_array($options) && $options !== []) {
        $first = $options[array_key_first($options)];
        $key = is_array($first) ? ($first['key'] ?? '') : (array_is_list($options) ? $first : array_key_first($options));

        return $field->type() === 'checkboxes' ? [$key] : $key;
    }

    return match (true) {
        $field->type() === 'files' => [UploadedFile::fake()->create('assessment.mp4', 10, 'video/mp4')],
        $field->type() === 'integer' => '100',
        $field->get('input_type') === 'date' => '2027-03-04',
        $field->get('input_type') === 'time' => '10:30',
        str_contains($handle, 'email') => 'visitor@example.com',
        str_contains($handle, 'phone') => '+15016867000',
        str_contains($handle, 'zip') => '72205',
        default => 'Sample',
    };
}

it('takes a submission of every stored form', function (): void {
    /** @var Collection<int, Submission> $submitted */
    $submitted = new Collection;
    Event::listen(FormSubmitted::class, function (FormSubmitted $event) use ($submitted): void {
        $submitted->push(mustBe(Submission::class, $event->submission, 'submission'));
    });

    $forms = FormFacade::all();

    // Guard against a vacuous pass over no forms
    expect($forms->count())->toBeGreaterThan(0);

    foreach ($forms as $form) {
        // Give each form its own form-submit rate-limit bucket
        withServerVariables(['REMOTE_ADDR' => '198.51.'.random_int(0, 255).'.'.random_int(1, 254)]);

        // Leave nothing of the form before
        $submitted->forget($submitted->keys()->all());
        session()->flush();

        $form = mustBe(Form::class, $form, 'stored form');
        $handle = mustBeString($form->handle(), 'form handle');

        // Submit from a page of the form's own site, since another site's page is refused
        $sites = mustBeArray($form->get('sites'), "the sites of {$handle}");
        $site = mustBe(Site::class, SiteFacade::get(mustBeString($sites[0] ?? null, "the site of {$handle}")), 'site');
        from(mustBeString($site->absoluteUrl(), 'site address'));

        // Fill in each field the form always requires. A `sometimes` field is asked for on a condition
        $values = [];
        foreach (mustBe(Blueprint::class, $form->blueprint(), "the fields of {$handle}")->fields()->all() as $field) {
            $field = mustBe(Field::class, $field, 'field');

            if ($field->isRequired() && ! in_array('sometimes', Arr::wrap($field->get('validate')), true)) {
                $values[mustBeString($field->handle(), 'field handle')] = storedFormFieldValue($field);
            }
        }

        expect($values)->not->toBeEmpty("[{$handle}] requires nothing.");

        // Refuse the form with nothing filled in, naming each required field
        post('/!/forms/'.$handle)->assertSessionHasErrors(array_keys($values), null, 'form.'.$handle);
        expect($submitted)->toBeEmpty();

        // Fill them in
        $response = post('/!/forms/'.$handle, $values);

        // The video form's upload rule refuses every video, until #2667 asks for a link instead
        if ($handle === 'innovation_video_assessment_upload_form') {
            $errors = mustBe(ViewErrorBag::class, session('errors'), 'errors')->getBag('form.'.$handle);
            expect($errors->keys())->toBe(['files_field'])->and($submitted)->toBeEmpty();

            continue;
        }

        // Expect the form to take it, with each value under its field
        $response->assertSessionHasNoErrors();
        expect($submitted)->toHaveCount(1, "[{$handle}] was not submitted.")
            ->and(array_keys(mustBeArray($submitted->firstOrFail()->data()->all(), 'submitted values')))->toContain(...array_keys($values));
    }
})->coversNothing();
