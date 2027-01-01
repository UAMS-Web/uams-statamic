<?php

declare(strict_types=1);

use App\Http\Middleware\NormalizeFormLineBreaks;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Stache;
use Statamic\Facades\YAML;
use Statamic\Fields\BlueprintRepository;
use Statamic\Stache\Stores\Store;
use Tests\TestCase;

use function Pest\Laravel\post;
use function Pest\Laravel\withServerVariables;

/**
 * A line break in a form answer counts as one character, as it does on the page (#2894).
 *
 * @command php artisan test --compact tests/Feature/Http/Middleware/NormalizeFormLineBreaksTest.php
 */
uses(TestCase::class);

covers(NormalizeFormLineBreaks::class);

$lineBreakDirs = [];
$lineBreakHandle = '';

beforeEach(function () use (&$lineBreakDirs, &$lineBreakHandle): void {
    // Give each test its own form-submit rate-limit bucket
    withServerVariables(['REMOTE_ADDR' => '198.51.'.random_int(0, 255).'.'.random_int(1, 254)]);

    // Keep the form and its submissions in throwaway directories
    $lineBreakHandle = 'line_break_probe_'.str_replace('.', '', uniqid('', true));
    $lineBreakDirs = [
        storage_path('framework/testing/forms-'.uniqid('', true)),
        storage_path('framework/testing/subs-'.uniqid('', true)),
    ];
    array_map(File::ensureDirectoryExists(...), $lineBreakDirs);
    Config::set('statamic.forms.forms', $lineBreakDirs[0]);
    Config::set('statamic.forms.submissions', $lineBreakDirs[1]);
    /** @var Store $submissionsStore */
    $submissionsStore = Stache::store('form-submissions');
    $submissionsStore->directory($lineBreakDirs[1]);

    // A textarea whose page limit and server rule are the same five characters
    app(BlueprintRepository::class)->setFallback('forms.'.$lineBreakHandle, fn () => Blueprint::makeFromFields([
        'comments' => ['type' => 'textarea', 'display' => 'Comments', 'character_limit' => 5, 'validate' => ['required', 'max:5']],
    ]));
    $form = makeForm($lineBreakHandle);
    $form->store(true);
    $form->save();
});

afterEach(function () use (&$lineBreakDirs): void {
    array_map(File::deleteDirectory(...), $lineBreakDirs);
});

/**
 * Pass a request through the middleware, as the named route, and give back what follows it.
 */
function lineBreakRequestAfter(Request $request, string $route): Request
{
    $request->setRouteResolver(fn (): Route => (new Route('POST', 'probe', []))->name($route));

    $after = null;
    (new NormalizeFormLineBreaks)->handle($request, function (Request $request) use (&$after): Response {
        $after = $request;

        return new Response;
    });

    return mustBe(Request::class, $after, 'request');
}

it('accepts an answer that is within its limit as the browser counts it, and stores its line break', function () use (&$lineBreakDirs, &$lineBreakHandle): void {
    post('/!/forms/'.$lineBreakHandle, ['comments' => "ab\r\ncd"])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $files = File::files($lineBreakDirs[1].'/'.$lineBreakHandle);
    expect($files)->toHaveCount(1)
        ->and(YAML::parse(File::get($files[0]->getPathname())))->toHaveKey('comments', "ab\ncd");
});

it('still refuses an answer that is over its limit as the browser counts it', function () use (&$lineBreakDirs, &$lineBreakHandle): void {
    post('/!/forms/'.$lineBreakHandle, ['comments' => "ab\r\ncde"])
        ->assertSessionHasErrors(['comments'], null, 'form.'.$lineBreakHandle);

    expect(File::isDirectory($lineBreakDirs[1].'/'.$lineBreakHandle))->toBeFalse();
});

it('changes the answers inside a repeated field, and leaves a file and a number alone', function (): void {
    $file = UploadedFile::fake()->create('notes.txt', 1);
    $request = Request::create('/probe', 'POST', [
        'rows' => [['note' => "a\r\nb"], ['note' => "c\r\n\r\nd"]], 'count' => 3, 'single' => "e\nf",
    ], [], ['upload' => $file]);

    $after = lineBreakRequestAfter($request, 'statamic.forms.submit');

    expect($after->input('rows'))->toBe([['note' => "a\nb"], ['note' => "c\n\nd"]])
        ->and($after->input('count'))->toBe(3)
        ->and($after->input('single'))->toBe("e\nf")
        ->and($after->file('upload'))->toBe($file);
});

it('leaves a request to another route alone', function (): void {
    $after = lineBreakRequestAfter(Request::create('/probe', 'POST', ['note' => "a\r\nb"]), 'statamic.login');

    expect($after->input('note'))->toBe("a\r\nb");
});
