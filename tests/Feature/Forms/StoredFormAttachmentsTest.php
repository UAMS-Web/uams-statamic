<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Statamic\Facades\Form as FormFacade;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Forms\Form;
use Statamic\Sites\Site as SiteObject;
use Statamic\Stache\Stores\Store;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Tests\Support\FormsSubmodule;
use Tests\TestCase;

use function Pest\Laravel\from;
use function Pest\Laravel\withServerVariables;

/**
 * A file a visitor attaches to a stored form reaches the office that reads it (#2528).
 *
 * Statamic treats a `files` upload as temporary: once the notifications are sent it deletes the
 * file and removes the answer from the stored submission. An email row without `attachments`
 * therefore loses the file for good.
 *
 * @command  php artisan test --compact tests/Feature/Forms/StoredFormAttachmentsTest.php
 */
uses(TestCase::class);

/**
 * Per-test submissions directory, so a submission never lands in storage/forms.
 *
 * @var string Filesystem path to the per-test submissions directory.
 */
$attachmentSubsDir = '';

beforeEach(function () use (&$attachmentSubsDir): void {
    FormsSubmodule::skipUnlessInitialized();

    // Give each test its own form-submit rate-limit bucket
    withServerVariables(['REMOTE_ADDR' => '198.51.'.random_int(0, 255).'.'.random_int(1, 254)]);

    // Point stored submissions and uploads at throwaway places
    $attachmentSubsDir = storage_path('framework/testing/subs-'.uniqid('', true));
    File::ensureDirectoryExists($attachmentSubsDir);
    Config::set('statamic.forms.submissions', $attachmentSubsDir);
    /** @var Store $submissionsStore */
    $submissionsStore = Stache::store('form-submissions');
    $submissionsStore->directory($attachmentSubsDir);
    Storage::fake(Config::string('statamic.system.file_uploads_disk', 'local'));

    Config::set('forms.recipients.institutional_relations', 'relations@example.test');
});

afterEach(function () use (&$attachmentSubsDir): void {
    if ($attachmentSubsDir !== '' && File::isDirectory($attachmentSubsDir)) {
        File::deleteDirectory($attachmentSubsDir);
    }
});

/**
 * A stored form's handle.
 */
function storedFormHandle(Form $form): string
{
    return mustBeString($form->handle(), 'form handle');
}

/**
 * A stored form's questions.
 *
 * @return list<Field>
 */
function storedFormQuestions(Form $form): array
{
    $blueprint = mustBe(Blueprint::class, $form->blueprint(), 'form blueprint');

    return array_values(array_map(
        static fn (mixed $field): Field => mustBe(Field::class, $field, 'form field'),
        $blueprint->fields()->all()->all()
    ));
}

/**
 * The handles of a form's `files` questions.
 *
 * @return list<string>
 */
function storedFormFileQuestions(Form $form): array
{
    $handles = [];

    foreach (storedFormQuestions($form) as $field) {
        if ($field->type() === 'files') {
            $handles[] = mustBeString($field->handle(), 'field handle');
        }
    }

    return $handles;
}

/**
 * An answer for every question of a form except its file questions.
 *
 * @return array<string, string>
 */
function storedFormAnswers(Form $form): array
{
    $answers = [];

    foreach (storedFormQuestions($form) as $field) {
        $handle = mustBeString($field->handle(), 'field handle');

        if ($field->type() === 'files') {
            continue;
        }

        $answers[$handle] = match (true) {
            str_contains($handle, 'email') => 'pat.rivera@example.test',
            str_contains($handle, 'phone') => '501-555-0100',
            $handle === 'zip' => '72205',
            $handle === 'state' => 'AR',
            $field->type() === 'radio' => 'No',
            default => 'Sample answer',
        };
    }

    return $answers;
}

/**
 * Submit a stored form from its own site and return the one notification it sends.
 *
 * @param  array<string, mixed>  $payload
 */
function storedFormNotification(Form $form, array $payload): Email
{
    $siteUrl = mustBeString(
        mustBe(SiteObject::class, Site::get('institutional_relations'), 'site')->absoluteUrl(),
        'site URL'
    );

    $handle = storedFormHandle($form);

    from($siteUrl)->post('/!/forms/'.$handle, $payload, ['Content-Type' => 'multipart/form-data'])
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('form.'.$handle.'.submission_created', true);

    $transport = mustBe(ArrayTransport::class, Mail::getSymfonyTransport(), 'transport');
    expect($transport->messages())->toHaveCount(1);

    return mustBe(
        Email::class,
        mustBe(SentMessage::class, $transport->messages()->first(), 'sent')->getOriginalMessage(),
        'message'
    );
}

dataset('institutional relations forms with a file question', [
    'institutional_relations_proclamation_request',
    'institutional_relations_scheduling_request',
    'institutional_relations_uams_in_your_community',
]);

it('sends the attached file with the notification', function (string $handle): void {
    $form = mustBe(Form::class, FormFacade::find($handle), 'stored form');
    $questions = storedFormFileQuestions($form);
    expect($questions)->toHaveCount(1);

    $content = "%PDF-1.4\n%%EOF\n";

    $email = storedFormNotification($form, [
        ...storedFormAnswers($form),
        $questions[0] => [UploadedFile::fake()->createWithContent('brief.pdf', $content)],
    ]);

    $attachments = $email->getAttachments();
    expect($attachments)->toHaveCount(1);

    $attachment = mustBe(DataPart::class, $attachments[0], 'attachment');
    expect($attachment->getFilename())->toContain('brief')
        ->and($attachment->getBody())->toBe($content);
})->with('institutional relations forms with a file question')->coversNothing();

it('sends the notification when no file is attached', function (string $handle): void {
    $form = mustBe(Form::class, FormFacade::find($handle), 'stored form');

    $email = storedFormNotification($form, storedFormAnswers($form));

    expect($email->getAttachments())->toBe([]);
})->with('institutional relations forms with a file question')->coversNothing();

it('attaches the upload on every email row of a stored form with a file question', function (): void {
    $rows = 0;
    $unattached = [];

    foreach (FormFacade::all() as $form) {
        $form = mustBe(Form::class, $form, 'stored form');

        if (storedFormFileQuestions($form) === []) {
            continue;
        }

        // A site's override row replaces the form's own rows, so it needs the setting too
        $emails = [
            ...array_values((array) $form->email()),
            ...array_merge(...array_values(array_map(
                static fn (mixed $override): array => array_values((array) data_get($override, 'email')),
                (array) $form->get('site_overrides')
            )) ?: [[]]),
        ];

        foreach ($emails as $index => $row) {
            $rows++;

            if (data_get($row, 'attachments') !== true) {
                $unattached[] = storedFormHandle($form).' row '.$index;
            }
        }
    }

    expect($unattached)->toBe([]);

    // Forms with a file question and an email row were there, so the loop checked something
    expect($rows)->toBeGreaterThan(0);
})->coversNothing();
