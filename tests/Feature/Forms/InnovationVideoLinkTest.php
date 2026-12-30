<?php

declare(strict_types=1);

use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Statamic\Facades\Form as FormFacade;
use Statamic\Fields\Blueprint;
use Statamic\Forms\Form;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\Support\ThrowawayRoot;
use Tests\TestCase;

use function Pest\Laravel\withServerVariables;

uses(TestCase::class);

/**
 * The innovation video form asks for a link to a video hosted elsewhere and notifies staff of it
 * (UAMS-Web/uams-statamic#2667).
 *
 * The blueprint is the committed one. The form definition is a throwaway with a made-up recipient,
 * since the real one is in the private `resources/forms` submodule.
 *
 * @command  php artisan test --compact tests/Feature/Forms/InnovationVideoLinkTest.php
 */
const VIDEO_FORM_HANDLE = 'innovation_video_assessment_upload_form';

/**
 * The throwaway forms directory for this process.
 */
function videoFormsPath(): string
{
    return storage_path('framework/testing/innovation-video/'.ThrowawayRoot::segment());
}

beforeEach(function (): void {
    // An address of its own, so no other form test shares the rate-limit bucket
    withServerVariables(['REMOTE_ADDR' => '198.51.100.91']);

    File::deleteDirectory(videoFormsPath());
    File::ensureDirectoryExists(videoFormsPath());
    Config::set('statamic.forms.forms', videoFormsPath());

    $form = makeForm(VIDEO_FORM_HANDLE);
    $form->store(false);
    $form->email([[
        'name' => 'Staff',
        'to' => 'video-staff@example.test',
        'subject' => 'Video probe',
        'message' => [[
            'type' => 'paragraph',
            'content' => [['type' => 'text', 'text' => '{{ all_fields }}']],
        ]],
    ]]);
    $form->save();
});

afterEach(function (): void {
    File::deleteDirectory(videoFormsPath());
});

/**
 * A complete submission.
 *
 * @param  array<string, string>  $values  Values to use in place of the complete ones.
 * @return array<string, string>
 */
function videoSubmission(array $values = []): array
{
    return [
        'first_name' => 'Pat',
        'last_name' => 'Example',
        'request_date' => '2026-12-30',
        'email_address' => 'pat@example.test',
        'phone' => '5015550100',
        'video_link' => 'https://videos.example.test/watch/abc123',
        ...$values,
    ];
}

/**
 * The notifications the array mailer captured.
 *
 * @return list<Email>
 */
function videoNotifications(): array
{
    $transport = mustBe(ArrayTransport::class, Mail::getSymfonyTransport(), 'the transport');

    /** @var list<Email> $messages */
    $messages = $transport->messages()
        ->map(fn ($sent): Email => mustBe(Email::class, mustBe(SentMessage::class, $sent, 'sent')->getOriginalMessage(), 'message'))
        ->values()
        ->all();

    return $messages;
}

it('asks for a required link and offers no upload', function (): void {
    $blueprint = mustBe(Blueprint::class, mustBe(Form::class, FormFacade::find(VIDEO_FORM_HANDLE), 'form')->blueprint(), 'blueprint');
    $types = $blueprint->fields()->all()->map->type()->all();

    expect($types)->toHaveKey('video_link')
        ->and(array_values($types))->not->toContain('files', 'assets');
})->coversNothing();

it('sends staff the link', function (): void {
    $this->post('/!/forms/'.VIDEO_FORM_HANDLE, videoSubmission())->assertSessionHasNoErrors();

    $sent = videoNotifications();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getTo()[0]->getAddress())->toBe('video-staff@example.test')
        ->and((string) $sent[0]->getHtmlBody())->toContain('https://videos.example.test/watch/abc123');
})->coversNothing();

it('refuses what is not a web address', function (string $value): void {
    $this->post('/!/forms/'.VIDEO_FORM_HANDLE, videoSubmission(['video_link' => $value]))
        ->assertSessionHasErrors('video_link', errorBag: 'form.'.VIDEO_FORM_HANDLE);

    expect(videoNotifications())->toBe([]);
})->with([
    'nothing' => [''],
    'words' => ['my video'],
    'a file path' => ['C:\\videos\\mine.mp4'],
    'another scheme' => ['ftp://videos.example.test/mine.mp4'],
])->coversNothing();
