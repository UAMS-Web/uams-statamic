<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Facades\Entry;
use Tests\TestCase;

uses(TestCase::class)->group('probe');

// Writes the pages the browser compares, with the site's own templates. Prints counts only.
it('writes the pages', function (): void {
    $out = base_path('.probe/pages');
    @mkdir($out, 0777, true);

    $calculators = Entry::query()->where('collection', 'calculators')->where('published', true)->get();
    $set = '{{ partial:sets/calculator }}';
    $chunks = $calculators->chunk(4)->values();
    foreach ($chunks as $i => $chunk) {
        $html = $chunk->map(fn ($entry): string => (string) Antlers::parse($set, ['calculator_entry' => [$entry->toAugmentedArray()]], true))->implode("\n");
        file_put_contents("$out/calculators-$i.html", $html);
    }
    echo "\ncalculators: {$calculators->count()} entries, {$chunks->count()} pages, ".substr_count(implode('', array_map(file_get_contents(...), glob("$out/calculators-*.html"))), 'data-calculation-type')." calculated fields\n";

    $pixel = 'data:image/svg+xml,'.rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="1435" height="768"><rect width="100%" height="100%" fill="#789"/></svg>');
    $slides = array_map(fn (int $n): array => [
        'heading' => "Slide $n", 'body' => "Body $n", 'button_text' => 'Learn more', 'button_url' => '/x',
        'image_desktop' => ['url' => $pixel, 'alt' => "Alt $n"], 'image_tablet' => ['url' => $pixel, 'alt' => "Alt $n"], 'image_mobile' => ['url' => $pixel, 'alt' => "Alt $n"],
    ], [1, 2, 3]);
    file_put_contents("$out/hero.html", (string) Antlers::parse('{{ partial:layout/page-header/hero-content }}', ['header_hero' => $slides], true));

    // Real pages: the home page and the first published pages, whole
    $uris = Entry::query()->where('collection', 'pages')->where('published', true)->get()
        ->map(fn ($entry) => $entry->uri())->filter()->unique()->prepend('/')->unique()->take(14)->values();
    $kept = 0;
    foreach ($uris as $i => $uri) {
        $response = $this->get($uri);
        if ($response->status() === 200) {
            file_put_contents("$out/page-$i.html", (string) $response->getContent());
            $kept++;
        }
    }
    echo "site pages: {$kept} of {$uris->count()}\n";
    expect($kept)->toBeGreaterThan(0)->and($calculators->count())->toBeGreaterThan(0);
});
