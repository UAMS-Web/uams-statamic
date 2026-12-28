<?php

declare(strict_types=1);

use App\Services\LinkHealth\PageRenderer;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Request as RequestFacade;
use Illuminate\Support\Facades\View;
use Statamic\Entries\Collection;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry;
use Statamic\View\Cascade;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\StacheIsolatedTestCase;

/**
 * Coverage for reading the sections of a page this install serves (UAMS-Web/uams-statamic#176).
 *
 * @command  php artisan test --compact tests/Feature/Services/LinkHealth/PageRendererTest.php
 */
uses(StacheIsolatedTestCase::class);

covers(PageRenderer::class);

/**
 * A kernel that gives one answer, and records the addresses asked for and the cascade's request.
 */
function prKernel(Response|Throwable $answer): Kernel
{
    return new class($answer) implements Kernel
    {
        /** @var list<string> */
        public array $asked = [];

        /** @var list<string> */
        public array $cascade = [];

        public function __construct(private readonly Response|Throwable $answer) {}

        public function bootstrap(): void {}

        public function handle($request): Response
        {
            // Bind the request and read it through the facade, as the real kernel and a page do
            app()->instance('request', $request);
            RequestFacade::clearResolvedInstance('request');

            $this->asked[] = RequestFacade::fullUrl();
            $this->cascade[] = prCascadeUrl();

            if ($this->answer instanceof Throwable) {
                throw $this->answer;
            }

            return $this->answer;
        }

        public function terminate($request, $response): void {}

        public function getApplication()
        {
            return app();
        }
    };
}

/** The address of the request Statamic's cascade describes. */
function prCascadeUrl(): string
{
    /** @var Request $request */
    $request = (new ReflectionProperty(Cascade::class, 'request'))->getValue(app(Cascade::class));

    return $request->fullUrl();
}

it('renders a page through the site and finds its sections, one page after another', function (): void {
    $views = sys_get_temp_dir().'/page-renderer-views-'.bin2hex(random_bytes(8));
    File::ensureDirectoryExists($views.'/page_renderer');
    File::put($views.'/page_renderer/show.antlers.html', '<h2 id="section-{{ slug }}">{{ current_uri }}</h2>');
    File::put($views.'/page_renderer/layout.antlers.html', '<main id="main">{{ template_content }}</main>');
    View::addLocation($views);

    /** @var Collection $collection */
    $collection = CollectionFacade::make('pr_pages');
    $collection->title('PR Pages');
    $collection->routes('/pr/{slug}');
    $collection->template('page_renderer/show');
    $collection->layout('page_renderer/layout');
    $collection->save();

    foreach (['one', 'two'] as $slug) {
        /** @var Statamic\Entries\Entry $entry */
        $entry = Entry::make();
        $entry->collection('pr_pages');
        $entry->id('pr-'.$slug);
        $entry->slug($slug);
        $entry->data(['title' => $slug]);
        $entry->saveQuietly();
    }

    try {
        $renderer = app(PageRenderer::class);
        $base = rtrim(config()->string('app.url'), '/');
        $one = $renderer->anchors($base.'/pr/one');
        $two = $renderer->anchors($base.'/pr/two');

        expect($one->problem)->toBeNull()
            ->and($one->has('main'))->toBeTrue()
            ->and($one->has('section-one'))->toBeTrue()
            ->and($one->has('section-two'))->toBeFalse()
            ->and($two->problem)->toBeNull()
            ->and($two->has('section-two'))->toBeTrue()
            ->and($renderer->anchors($base.'/pr/three')->problem)->not->toBeNull();
    } finally {
        File::deleteDirectory($views);
    }
});

it('renders each page once, and gives the scan its own request back', function (): void {
    $before = request();
    $kernel = prKernel(new Response('<h2 id="hours"></h2>', 200, ['Content-Type' => 'text/html']));
    $renderer = new PageRenderer($kernel);

    expect($renderer->anchors('https://enterprise.example/bridge')->has('hours'))->toBeTrue()
        ->and($renderer->anchors('https://enterprise.example/bridge')->has('hours'))->toBeTrue()
        ->and($renderer->anchors('https://enterprise.example/sickbay')->has('hours'))->toBeTrue();

    $asked = ['https://enterprise.example/bridge', 'https://enterprise.example/sickbay'];

    expect($kernel)->asked->toBe($asked)
        ->cascade->toBe($asked)
        ->and(request())->toBe($before)
        ->and(RequestFacade::fullUrl())->toBe($before->fullUrl())
        ->and(prCascadeUrl())->toBe($before->fullUrl());
});

it('gives the request back when a page cannot be rendered at all', function (): void {
    $before = request();
    $renderer = new PageRenderer(prKernel(new RuntimeException('no warp power')));

    expect(fn () => $renderer->anchors('https://enterprise.example/bridge'))->toThrow(RuntimeException::class, 'no warp power')
        ->and(request())->toBe($before)
        ->and(prCascadeUrl())->toBe($before->fullUrl());
});

it('reads no section from an answer with no type or no text', function (): void {
    $untyped = new Response('<h2 id="hours"></h2>');
    $streamed = new StreamedResponse(static function (): void {}, 200, ['Content-Type' => 'text/html']);

    expect((new PageRenderer(prKernel($untyped)))->anchors('https://enterprise.example/a')->problem)
        ->toBe('The address is not a web page (), so it has no section to check')
        ->and((new PageRenderer(prKernel($streamed)))->anchors('https://enterprise.example/b')->has('hours'))->toBeFalse();
});
