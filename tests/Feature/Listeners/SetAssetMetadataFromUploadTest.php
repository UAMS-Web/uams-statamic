<?php

declare(strict_types=1);

use App\Listeners\SetAssetMetadataFromUpload;
use App\Services\Assets\AssetUploadMetadataMapper;
use App\Services\Assets\AssetUploadTitleResolver;
use App\Services\Assets\EmbeddedImageDetailsCopier;
use App\Services\Assets\PdfDocumentMetadataReader;
use Illuminate\Support\Facades\Log;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Assets\Asset as StatamicAsset;
use Statamic\Assets\AssetContainer;
use Statamic\Events\AssetReuploaded;
use Statamic\Events\AssetUploaded;
use Tests\TestCase;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

covers(SetAssetMetadataFromUpload::class, AssetUploadMetadataMapper::class);

/**
 * @covers \App\Listeners\SetAssetMetadataFromUpload
 *
 * Mutation: 100% on App\Listeners\SetAssetMetadataFromUpload (30 mutants), measured on macOS on 2026-10-08, serial, --covered-only, with every test file that names the class.
 *
 * @command  php artisan test --compact tests/Feature/Listeners/SetAssetMetadataFromUploadTest.php
 */
it('sets the title from embedded metadata and saves', function () {
    $titleResolver = Mockery::mock(AssetUploadTitleResolver::class);
    $titleResolver->shouldReceive('resolveEmbeddedTitle')
        ->once()
        ->andReturn('Embedded Title');
    $titleResolver->shouldReceive('titleFromOriginalFilename')->never();
    $titleResolver->shouldReceive('titleFromAssetFilenameStem')->never();

    $pdfReader = Mockery::mock(PdfDocumentMetadataReader::class);
    $pdfReader->shouldReceive('loadDetails')->never();

    $mapper = Mockery::mock(AssetUploadMetadataMapper::class);
    $mapper->shouldReceive('resolveMetaUpdates')
        ->once()
        ->andReturn([]);

    $asset = Mockery::mock(StatamicAsset::class);
    $asset->shouldReceive('extension')
        ->once()
        ->andReturn('png');
    $asset->shouldReceive('set')
        ->once()
        ->with('title', 'Embedded Title');
    $asset->shouldReceive('save')->once();

    $copier = Mockery::mock(EmbeddedImageDetailsCopier::class);
    $copier->shouldReceive('covers')->andReturn(false);

    $listener = new SetAssetMetadataFromUpload($titleResolver, $pdfReader, $mapper, $copier);
    $listener->handle(new AssetUploaded($asset, null));
});

/**
 * The collaborators the listener is built from, as mocks keyed by role, for a file outside the
 * image containers. `EmbeddedImageDetailsOnUploadTest` covers images, with real files.
 *
 * @return array{titles: AssetUploadTitleResolver&MockInterface, pdf: PdfDocumentMetadataReader&MockInterface, mapper: AssetUploadMetadataMapper&MockInterface, copier: EmbeddedImageDetailsCopier&MockInterface}
 */
function uploadMetadataCollaborators(): array
{
    $copier = Mockery::mock(EmbeddedImageDetailsCopier::class);
    $copier->shouldReceive('covers')->andReturn(false);
    $copier->shouldReceive('updatesFor')->never();

    return [
        'titles' => Mockery::mock(AssetUploadTitleResolver::class),
        'pdf' => Mockery::mock(PdfDocumentMetadataReader::class),
        'mapper' => Mockery::mock(AssetUploadMetadataMapper::class),
        'copier' => $copier,
    ];
}

/**
 * Build the listener from the collaborators.
 *
 * @param  array{titles: AssetUploadTitleResolver, pdf: PdfDocumentMetadataReader, mapper: AssetUploadMetadataMapper, copier: EmbeddedImageDetailsCopier}  $collaborators
 */
function uploadMetadataListener(array $collaborators): SetAssetMetadataFromUpload
{
    return new SetAssetMetadataFromUpload($collaborators['titles'], $collaborators['pdf'], $collaborators['mapper'], $collaborators['copier']);
}

/**
 * A mock asset with the given extension.
 */
function uploadMetadataAsset(string $extension): StatamicAsset&MockInterface
{
    $asset = Mockery::mock(StatamicAsset::class);
    $asset->shouldReceive('extension')->andReturn($extension);

    return $asset;
}

/**
 * A mock PDF asset in the given container that already holds the given details.
 *
 * @param  array<string, mixed>  $details  Stored values by field handle
 */
function uploadMetadataReplacedAsset(string $containerHandle, array $details): StatamicAsset&MockInterface
{
    $container = Mockery::mock(AssetContainer::class);
    $container->shouldReceive('handle')->andReturn($containerHandle);

    $asset = uploadMetadataAsset('pdf');
    $asset->shouldReceive('container')->andReturn($container);
    $asset->shouldReceive('get')->andReturnUsing(fn (string $handle): mixed => $details[$handle] ?? null);

    return $asset;
}

it('reads PDF details once, whatever the extension case, and hands them to both resolvers', function (string $extension): void {
    $details = ['Title' => 'Annual Report', 'Subject' => 'Finances'];
    $asset = uploadMetadataAsset($extension);

    $c = uploadMetadataCollaborators();
    $c['pdf']->shouldReceive('loadDetails')->once()->with($asset)->andReturn($details);
    $c['titles']->shouldReceive('resolveEmbeddedTitle')->once()->with($asset, $details)->andReturn('Annual Report');
    $c['mapper']->shouldReceive('resolveMetaUpdates')->once()->with($asset, $details)->andReturn([]);

    $asset->shouldReceive('set')->once()->with('title', 'Annual Report');
    $asset->shouldReceive('save')->once();

    uploadMetadataListener($c)->handle(new AssetUploaded($asset, 'annual-report.pdf'));
})->with(['lower case' => ['pdf'], 'upper case' => ['PDF']]);

it('passes no PDF details for a file that is not a PDF', function (): void {
    $asset = uploadMetadataAsset('jpg');

    $c = uploadMetadataCollaborators();
    $c['pdf']->shouldReceive('loadDetails')->never();
    $c['titles']->shouldReceive('resolveEmbeddedTitle')->once()->with($asset, null)->andReturn('Sunrise');
    $c['mapper']->shouldReceive('resolveMetaUpdates')->once()->with($asset, null)->andReturn([]);

    $asset->shouldReceive('set')->once()->with('title', 'Sunrise');
    $asset->shouldReceive('save')->once();

    uploadMetadataListener($c)->handle(new AssetUploaded($asset, 'sunrise.jpg'));
});

it('titles the asset from the original filename when nothing is embedded', function (?string $embedded): void {
    $asset = uploadMetadataAsset('jpg');

    $c = uploadMetadataCollaborators();
    $c['titles']->shouldReceive('resolveEmbeddedTitle')->once()->andReturn($embedded);
    $c['titles']->shouldReceive('titleFromOriginalFilename')->once()->with('Campus Map.jpg')->andReturn('Campus Map');
    $c['titles']->shouldReceive('titleFromAssetFilenameStem')->never();
    $c['mapper']->shouldReceive('resolveMetaUpdates')->once()->andReturn([]);

    $asset->shouldReceive('set')->once()->with('title', 'Campus Map');
    $asset->shouldReceive('save')->once();

    uploadMetadataListener($c)->handle(new AssetUploaded($asset, 'Campus Map.jpg'));
})->with(['no embedded title' => [null], 'an empty embedded title' => ['']]);

it('titles a re-upload from the stored filename stem when the event has no original name', function (mixed $original): void {
    $asset = uploadMetadataReplacedAsset('files', []);
    $asset->shouldReceive('filename')->once()->andReturn('campus-map');

    $c = uploadMetadataCollaborators();
    $c['pdf']->shouldReceive('loadDetails')->once()->andReturn(null);
    $c['titles']->shouldReceive('resolveEmbeddedTitle')->once()->andReturn(null);
    $c['titles']->shouldReceive('titleFromOriginalFilename')->never();
    $c['titles']->shouldReceive('titleFromAssetFilenameStem')->once()->with('campus-map')->andReturn('Campus Map');
    $c['mapper']->shouldReceive('resolveMetaUpdates')->once()->andReturn([]);

    $asset->shouldReceive('set')->once()->with('title', 'Campus Map');
    $asset->shouldReceive('save')->once();

    uploadMetadataListener($c)->handle(new AssetReuploaded($asset, $original));
})->with(['null' => [null], 'empty' => [''], 'not text' => [['campus-map.jpg']]]);

it('does not save when there is no title and nothing to map', function (): void {
    $asset = uploadMetadataAsset('jpg');
    $asset->shouldReceive('filename')->andReturn('');

    $c = uploadMetadataCollaborators();
    $c['titles']->shouldReceive('resolveEmbeddedTitle')->once()->andReturn(null);
    $c['titles']->shouldReceive('titleFromAssetFilenameStem')->once()->andReturn('');
    $c['mapper']->shouldReceive('resolveMetaUpdates')->once()->andReturn([]);

    $asset->shouldReceive('set')->never();
    $asset->shouldReceive('save')->never();

    uploadMetadataListener($c)->handle(new AssetUploaded($asset, null));
});

it('writes each mapped field and saves, even with no title', function (): void {
    $asset = uploadMetadataAsset('jpg');
    $asset->shouldReceive('filename')->andReturn('');

    $c = uploadMetadataCollaborators();
    $c['titles']->shouldReceive('resolveEmbeddedTitle')->once()->andReturn(null);
    $c['titles']->shouldReceive('titleFromAssetFilenameStem')->once()->andReturn('');
    $c['mapper']->shouldReceive('resolveMetaUpdates')->once()->andReturn([
        'alt' => 'A campus map',
        'exempt_from_alt' => false,
    ]);

    $asset->shouldReceive('set')->once()->with('alt', 'A campus map');
    $asset->shouldReceive('set')->once()->with('exempt_from_alt', false);
    $asset->shouldReceive('set')->with('title', Mockery::any())->never();
    $asset->shouldReceive('save')->once();

    uploadMetadataListener($c)->handle(new AssetUploaded($asset, null));
});

it('reads an asset with no extension as not a PDF', function (): void {
    // Statamic types extension() loosely, and a file with no extension has none; the listener
    // casts before lower-casing, which strict types would otherwise reject.
    $asset = Mockery::mock(StatamicAsset::class);
    $asset->shouldReceive('extension')->andReturn(null);
    $asset->shouldReceive('filename')->andReturn('');

    $c = uploadMetadataCollaborators();
    $c['pdf']->shouldReceive('loadDetails')->never();
    $c['titles']->shouldReceive('resolveEmbeddedTitle')->once()->with($asset, null)->andReturn('Readme');
    $c['mapper']->shouldReceive('resolveMetaUpdates')->once()->with($asset, null)->andReturn([]);

    $asset->shouldReceive('set')->once()->with('title', 'Readme');
    $asset->shouldReceive('save')->once();

    uploadMetadataListener($c)->handle(new AssetUploaded($asset, 'README'));
});

it('still titles an image whose embedded details cannot be read, and logs which one', function (): void {
    $log = Log::spy();
    $asset = uploadMetadataAsset('jpg');
    $asset->shouldReceive('id')->andReturn('images::campus-map.jpg');
    $asset->shouldReceive('get')->with('title')->andReturn(null);

    $c = uploadMetadataCollaborators();
    $c['copier'] = Mockery::mock(EmbeddedImageDetailsCopier::class);
    $c['copier']->shouldReceive('covers')->andReturn(true);
    $c['copier']->shouldReceive('updatesFor')->once()->andThrow(new RuntimeException('unreadable'));
    $c['titles']->shouldReceive('resolveEmbeddedTitle')->once()->andReturn(null);
    $c['titles']->shouldReceive('titleFromOriginalFilename')->once()->andReturn('Campus Map');
    $c['mapper']->shouldReceive('resolveMetaUpdates')->once()->andReturn([]);

    $asset->shouldReceive('set')->once()->with('title', 'Campus Map');
    $asset->shouldReceive('save')->once();

    uploadMetadataListener($c)->handle(new AssetUploaded($asset, 'Campus Map.jpg'));

    $log->shouldHaveReceived('warning')->once()->with(Mockery::type('string'), [
        'asset' => 'images::campus-map.jpg',
        'error' => 'unreadable',
    ]);
});

it('adds a mapped field to an image only where nothing is set, and makes its text safe to print', function (): void {
    $asset = uploadMetadataAsset('jpg');
    $asset->shouldReceive('get')->andReturnUsing(
        static fn (string $handle): ?string => $handle === 'alt' ? 'Alt text an editor wrote' : null
    );

    $c = uploadMetadataCollaborators();
    $c['copier'] = Mockery::mock(EmbeddedImageDetailsCopier::class);
    $c['copier']->shouldReceive('covers')->andReturn(true);
    $c['copier']->shouldReceive('updatesFor')->once()->andReturn(['title' => 'Rose garden', 'caption' => 'From the file']);
    $c['mapper']->shouldReceive('resolveMetaUpdates')->once()->andReturn([
        'alt' => 'Mapped alt text',
        'caption' => 'Mapped caption',
        'excerpt' => 'Red <b>roses</b>',
    ]);

    $asset->shouldReceive('set')->once()->with('title', 'Rose garden');
    $asset->shouldReceive('set')->once()->with('caption', 'From the file');
    $asset->shouldReceive('set')->once()->with('excerpt', 'Red roses');
    $asset->shouldReceive('save')->once();

    uploadMetadataListener($c)->handle(new AssetUploaded($asset, 'rose-garden.jpg'));
});

it('leaves mapped text as it is for a file outside the image containers', function (): void {
    $asset = uploadMetadataAsset('pdf');

    $c = uploadMetadataCollaborators();
    $c['pdf']->shouldReceive('loadDetails')->once()->andReturn([]);
    $c['titles']->shouldReceive('resolveEmbeddedTitle')->once()->andReturn('Report');
    $c['mapper']->shouldReceive('resolveMetaUpdates')->once()->andReturn(['excerpt' => 'Pressure <b>below</b> 40']);

    $asset->shouldReceive('set')->once()->with('title', 'Report');
    $asset->shouldReceive('set')->once()->with('excerpt', 'Pressure <b>below</b> 40');
    $asset->shouldReceive('save')->once();

    uploadMetadataListener($c)->handle(new AssetUploaded($asset, 'report.pdf'));
});

it('keeps the details an editor wrote when a document is replaced, and fills the blank ones', function (): void {
    $asset = uploadMetadataReplacedAsset('files', ['title' => 'Duty roster', 'excerpt' => '']);

    $c = uploadMetadataCollaborators();
    $c['pdf']->shouldReceive('loadDetails')->once()->andReturn(['Title' => 'Scan 1701']);
    $c['titles']->shouldReceive('resolveEmbeddedTitle')->never();
    $c['mapper']->shouldReceive('resolveMetaUpdates')->once()->andReturn(['excerpt' => 'Shifts for the bridge crew']);

    // Only the blank excerpt is filled; Mockery refuses any other `set()`
    $asset->shouldReceive('set')->once()->with('excerpt', 'Shifts for the bridge crew');
    $asset->shouldReceive('save')->once();

    uploadMetadataListener($c)->handle(new AssetReuploaded($asset, 'scan-1701.pdf'));
});

it('does not save a replaced document whose details are all set', function (): void {
    $asset = uploadMetadataReplacedAsset('files', ['title' => 'Duty roster', 'excerpt' => 'Shifts for the bridge crew']);

    $c = uploadMetadataCollaborators();
    $c['pdf']->shouldReceive('loadDetails')->once()->andReturn(['Title' => 'Scan 1701']);
    $c['titles']->shouldReceive('resolveEmbeddedTitle')->never();
    $c['mapper']->shouldReceive('resolveMetaUpdates')->once()->andReturn(['excerpt' => 'Scanned page']);

    $asset->shouldReceive('set')->never();
    $asset->shouldReceive('save')->never();

    uploadMetadataListener($c)->handle(new AssetReuploaded($asset, 'scan-1701.pdf'));
});

it('takes the details of a regenerated news release from its file', function (): void {
    $asset = uploadMetadataReplacedAsset('news_releases', ['title' => 'Old headline', 'excerpt' => 'Old summary']);

    $c = uploadMetadataCollaborators();
    $c['pdf']->shouldReceive('loadDetails')->once()->andReturn(['Title' => 'New headline']);
    $c['titles']->shouldReceive('resolveEmbeddedTitle')->once()->andReturn('New headline');
    $c['mapper']->shouldReceive('resolveMetaUpdates')->once()->andReturn(['excerpt' => 'New summary']);

    $asset->shouldReceive('set')->once()->with('title', 'New headline');
    $asset->shouldReceive('set')->once()->with('excerpt', 'New summary');
    $asset->shouldReceive('save')->once();

    uploadMetadataListener($c)->handle(new AssetReuploaded($asset, '2026-12-27_new-headline.pdf'));
});
