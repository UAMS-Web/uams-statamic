<?php

declare(strict_types=1);

// cspell:ignore AIMLTRAINING Addl xmpmeta

use App\Listeners\SetAssetMetadataFromUpload;
use App\Services\Assets\DigitalSourceTypeAnswers;
use App\Services\Assets\EmbeddedImageDetailsCopier;
use App\Statamic\Eloquent\Assets\Asset as AppAsset;
use App\Support\Statamic\Assets\Images\AugmentedAsset;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Statamic\Assets\Asset;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Assets\ReplacementFile;
use Statamic\Entries\Entry;
use Statamic\Facades\Antlers;
use Statamic\Facades\Asset as AssetFacade;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Fieldset as FieldsetFacade;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Fieldset;
use Statamic\Http\Resources\API\AssetResource;
use Tests\Support\EmbeddedMetadataFiles as Files;
use Tests\TestCase;
use UAMSWeb\Aether\Schema\Templates\Relationship\TargetTemplateContextBuilder;
use UAMSWeb\Aether\Shared\Iptc\IptcDigitalSourceValueResolver;

uses(TestCase::class);

covers(
    SetAssetMetadataFromUpload::class,
    EmbeddedImageDetailsCopier::class,
    DigitalSourceTypeAnswers::class,
    AugmentedAsset::class,
    AppAsset::class
);

/**
 * Each test uploads a real file through Statamic, and the registered listeners fill the asset.
 *
 * @command  php artisan test --compact tests/Feature/Assets/EmbeddedImageDetailsOnUploadTest.php
 */
beforeEach(function (): void {
    foreach (['images', 'portraits', 'portraits_wide', 'files'] as $disk) {
        Storage::fake($disk);
    }

    // Statamic queues its thumbnails from the same events, and they are no part of this
    Queue::fake();

    $this->directory = storage_path('framework/testing/image-details-'.uniqid());
    File::ensureDirectoryExists($this->directory);
});

afterEach(function (): void {
    File::deleteDirectory($this->directory);
});

/**
 * One of the site's asset containers.
 */
function detailsContainer(string $handle): StatamicAssetContainer
{
    return mustBe(StatamicAssetContainer::class, AssetContainer::find($handle), "the {$handle} container");
}

/**
 * The fields stored on an asset, without the focal point that Statamic sets.
 *
 * @param  list<string>|null  $only  The fields to return, or null for all of them.
 * @return array<array-key, mixed>
 */
function detailsData(Asset $asset, ?array $only = null): array
{
    $data = mustBe(Collection::class, $asset->data(), 'the asset data')->except('focus');

    return ($only === null ? $data : $data->only($only))->all();
}

/**
 * The handles of the fields a blueprint or fieldset has.
 *
 * @return list<string>
 */
function detailsHandles(mixed $source): array
{
    $source = $source instanceof Blueprint ? $source : mustBe(Fieldset::class, $source, 'the fieldset');

    return array_values(array_map(
        strval(...),
        mustBe(Collection::class, $source->fields()->all(), 'the fields')->keys()->all()
    ));
}

/**
 * Upload an image with the given contents, and read the asset back.
 *
 * @param  string  $contents  The file's contents.
 * @param  string  $name  The file's name.
 * @param  string  $container  The container to upload to.
 * @param  array<string, mixed>  $data  Fields set before the upload.
 */
function detailsUpload(string $contents, string $name = 'rose-garden.jpg', string $container = 'images', array $data = []): Asset
{
    $path = mustBeString(test()->directory, 'the directory').'/'.$name;
    File::put($path, $contents);

    $asset = detailsContainer($container)->makeAsset("details/{$name}");
    $asset->data($data);
    $asset->upload(new UploadedFile($path, $name, null, null, true));

    return mustBe(Asset::class, AssetFacade::find("{$container}::details/{$name}"), 'the stored asset');
}

/**
 * The properties of an XMP packet that carries every private detail.
 */
function detailsPrivateXmp(): string
{
    return '<exif:GPSLatitude>34,45.0N</exif:GPSLatitude><exif:GPSLongitude>92,19,30W</exif:GPSLongitude>'
        .Files::xmpList('Iptc4xmpExt:PersonInImage', ['Private Person'])
        .Files::xmpList('Iptc4xmpExt:ModelAge', ['Private Age'])
        .'<Iptc4xmpExt:AddlModelInfo>Private Facts</Iptc4xmpExt:AddlModelInfo>'
        .'<plus:MinorModelAgeDisclosure>http://ns.useplus.org/ldf/vocab/AG-U14</plus:MinorModelAgeDisclosure>'
        .'<plus:ModelReleaseStatus>http://ns.useplus.org/ldf/vocab/MR-UMR</plus:ModelReleaseStatus>'
        .Files::xmpList('plus:ModelReleaseID', ['Private Model Release'])
        .'<plus:PropertyReleaseStatus>http://ns.useplus.org/ldf/vocab/PR-LPR</plus:PropertyReleaseStatus>'
        .Files::xmpList('plus:PropertyReleaseID', ['Private Property Release']);
}

/**
 * The values those details are stored as.
 *
 * @return array<string, mixed>
 */
function detailsPrivateValues(): array
{
    return [
        'coordinates' => '34.750000, -92.325000',
        'people_shown' => ['Private Person'],
        'model_ages' => ['Private Age'],
        'model_information' => 'Private Facts',
        'minor_age' => 'AG-U14',
        'model_release_status' => 'MR-UMR',
        'model_release_numbers' => ['Private Model Release'],
        'property_release_status' => 'PR-LPR',
        'property_release_numbers' => ['Private Property Release'],
    ];
}

/**
 * Check that none of the private values is in some output.
 */
function detailsExpectNothingPrivate(mixed $output): void
{
    $text = json_encode($output, JSON_THROW_ON_ERROR);

    foreach (['34.75', '92.325', 'Private', 'AG-U14', 'MR-UMR', 'PR-LPR'] as $value) {
        expect($text)->not->toContain($value);
    }
}

it('copies every detail, in every format that can hold it', function (string $format): void {
    $xmp = Files::xmp(
        Files::xmpText('dc:title', 'Rose garden')
        .'<photoshop:Headline>Garden opens</photoshop:Headline>'
        .Files::xmpText('dc:description', 'Roses in bloom.')
        .Files::xmpText('Iptc4xmpCore:AltTextAccessibility', 'Red roses')
        .Files::xmpText('Iptc4xmpCore:ExtDescrAccessibility', 'Rows of red roses')
        .Files::xmpList('dc:creator', ['Ann Example', 'Bo Sample'])
        .'<photoshop:Credit>Example Photos</photoshop:Credit>'
        .'<photoshop:Source>Example Archive</photoshop:Source>'
        .Files::xmpText('dc:rights', '(c) 2026 Example')
        .Files::xmpList('xmpRights:Owner', ['Example Inc.'])
        .Files::xmpText('xmpRights:UsageTerms', 'One use only')
        .'<xmpRights:WebStatement>https://example.com/license</xmpRights:WebStatement>'
        .'<plus:Licensor><rdf:Seq><rdf:li plus:LicensorName="Example Stock" plus:LicensorURL="https://example.com/buy"/></rdf:Seq></plus:Licensor>'
        .'<plus:ImageSupplier><rdf:Seq><rdf:li plus:ImageSupplierName="Example Agency"/></rdf:Seq></plus:ImageSupplier>'
        .Files::xmpText('plus:OtherConstraints', 'Not on covers')
        .'<plus:DataMining>http://ns.useplus.org/ldf/vocab/DMI-PROHIBITED-AIMLTRAINING</plus:DataMining>'
        .'<Iptc4xmpExt:DigitalSourceType>http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia</Iptc4xmpExt:DigitalSourceType>'
        .'<Iptc4xmpExt:AISystemUsed>Example Image</Iptc4xmpExt:AISystemUsed>'
        .'<Iptc4xmpExt:AISystemVersionUsed>3.1</Iptc4xmpExt:AISystemVersionUsed>'
        .'<photoshop:DateCreated>2026-05-04T10:30:00</photoshop:DateCreated>'
        .Files::xmpList('dc:subject', ['garden'])
        .Files::xmpText('Iptc4xmpExt:Event', 'Spring Fair')
        .'<plus:ImageSupplierImageID>EX-1</plus:ImageSupplierImageID>'
        .'<Iptc4xmpExt:ArtworkOrObject><rdf:Bag><rdf:li rdf:parseType="Resource">'
        .Files::xmpText('Iptc4xmpExt:AOTitle', 'Untitled Blue')
        .'<Iptc4xmpExt:AOCreator><rdf:Seq><rdf:li>Cy Painter</rdf:li></rdf:Seq></Iptc4xmpExt:AOCreator>'
        .'<Iptc4xmpExt:AOCopyrightNotice>(c) Cy Painter</Iptc4xmpExt:AOCopyrightNotice>'
        .'</rdf:li></rdf:Bag></Iptc4xmpExt:ArtworkOrObject>'
        .detailsPrivateXmp()
    );

    $asset = detailsUpload(Files::build($format, $xmp), "rose-garden.{$format}");

    expect(detailsData($asset))->toEqualCanonicalizing([
        'title' => 'Rose garden',
        'caption' => 'Roses in bloom.',
        'alt' => 'Red roses',
        'exempt_from_alt' => false,
        'extended_description' => 'Rows of red roses',
        'creator' => 'Ann Example, Bo Sample',
        'credit_line' => 'Example Photos',
        'image_source' => 'Example Archive',
        'copyright_notice' => '(c) 2026 Example',
        'copyright_owner' => 'Example Inc.',
        'usage_terms' => 'One use only',
        'license_url' => 'https://example.com/license',
        'licensor' => 'Example Stock',
        'licensor_url' => 'https://example.com/buy',
        'supplier' => 'Example Agency',
        'other_restrictions' => 'Not on covers',
        'data_mining' => 'DMI-PROHIBITED-AIMLTRAINING',
        'digital_source_type' => ['preset' => 'trainedAlgorithmicMedia_image_ai_pure'],
        'ai_system' => 'Example Image',
        'ai_system_version' => '3.1',
        'date_taken' => '2026-05-04',
        'keywords' => ['garden', 'Spring Fair'],
        'stock_photo_number' => 'EX-1',
        'artwork' => [['title' => 'Untitled Blue', 'artist' => 'Cy Painter', 'copyright' => '(c) Cy Painter']],
        ...detailsPrivateValues(),
    ]);
})->with(['jpeg', 'png', 'webp', 'gif', 'avif']);

it('gives every field it fills a place in each image container', function (string $container): void {
    $constants = new ReflectionClass(EmbeddedImageDetailsCopier::class);
    $handles = [
        ...array_keys((array) $constants->getConstant('FIELDS')),
        ...array_keys((array) $constants->getConstant('NAME_FIELDS')),
        ...AugmentedAsset::PRIVATE_FIELDS,
        'alt', 'exempt_from_alt', 'digital_source_type', 'geographic_location',
    ];
    $fields = detailsHandles(detailsContainer($container)->blueprint());

    expect(array_diff($handles, $fields))->toBe([]);
})->with(AugmentedAsset::CONTAINERS);

it('hides every field of the editors-only fieldset', function (): void {
    $fields = detailsHandles(FieldsetFacade::find('uamsweb_image_editors_only'));

    expect($fields)->toBe(AugmentedAsset::PRIVATE_FIELDS);
});

it('shows embedded alt text on the page', function (): void {
    $asset = detailsUpload(Files::jpeg(Files::xmp(Files::xmpText('Iptc4xmpCore:AltTextAccessibility', 'Red roses'))));

    expect((string) Antlers::parse('{{ image }}<img alt="{{ alt }}">{{ /image }}', ['image' => $asset]))
        ->toBe('<img alt="Red roses">');
});

it('titles and describes an image from what it has', function (string $properties, string $title, ?string $alt): void {
    $asset = detailsUpload(Files::jpeg(Files::xmp($properties)));

    expect($asset->get('title'))->toBe($title)
        ->and($asset->get('alt'))->toBe($alt)
        ->and($asset->get('exempt_from_alt'))->toBe($alt === null ? null : false);
})->with([
    'a title, which is also the alt text' => [
        Files::xmpText('dc:title', 'Rose garden').'<photoshop:Headline>Garden opens</photoshop:Headline>', 'Rose garden', 'Rose garden',
    ],
    'a headline, which is never the alt text' => ['<photoshop:Headline>Garden opens</photoshop:Headline>', 'Garden opens', null],
    'nothing' => ['', 'rose garden', null],
]);

it('uses the title as alt text and marks no image exempt, in every image container', function (string $container): void {
    $asset = detailsUpload(
        Files::jpeg(Files::xmp(Files::xmpText('dc:title', 'Rose garden'))),
        container: $container
    );

    // The Alt Text field shows only while this is false, and an exempt image prints no alt text
    expect($asset->get('alt'))->toBe('Rose garden')
        ->and($asset->get('exempt_from_alt'))->toBeFalse();
})->with(AugmentedAsset::CONTAINERS);

it('adds no alt text to an image marked as needing none', function (): void {
    $asset = detailsUpload(
        Files::jpeg(Files::xmp(Files::xmpText('dc:title', 'Rose garden'))),
        data: ['exempt_from_alt' => true]
    );

    expect($asset->get('alt'))->toBeNull()->and($asset->get('exempt_from_alt'))->toBeTrue();
});

it('fills the digital source type only where one answer is clear', function (string $term, string $container, ?array $expected): void {
    $asset = detailsUpload(Files::jpeg(Files::xmp(
        "<Iptc4xmpExt:DigitalSourceType>http://cv.iptc.org/newscodes/digitalsourcetype/{$term}</Iptc4xmpExt:DigitalSourceType>"
    )), container: $container);

    expect($asset->get('digital_source_type'))->toBe($expected);
})->with([
    'one preset' => ['algorithmicallyEnhanced', 'images', ['preset' => 'algorithmicallyEnhanced_image_auto_batch']],
    'one portrait preset' => ['humanEdits', 'portraits', ['preset' => 'humanEdits_portrait_standard']],
    'a retired term' => ['minorHumanEdits', 'portraits_wide', ['preset' => 'humanEdits_portrait_standard']],
    'several presets and no clear answer' => ['humanEdits', 'images', null],
    'a term the field does not ask about' => ['screenCapture', 'images', null],
    'an unknown term' => ['somethingElse', 'images', null],
]);

it('answers the questions so that the same term comes back', function (string $term, string $expected): void {
    $answers = (new DigitalSourceTypeAnswers)->forTerm($term, ['digitalCapture_a', 'digitalCapture_b']);

    expect(IptcDigitalSourceValueResolver::resolve($answers ?? []))->toBe($expected);
})->with([
    ['digitalCapture', 'digitalCapture'],
    ['negativeFilm', 'negativeFilm'],
    ['positiveFilm', 'positiveFilm'],
    ['print', 'print'],
    ['digitalCreation', 'digitalCreation'],
    ['digitalArt', 'digitalCreation'],
    ['trainedAlgorithmicMedia', 'trainedAlgorithmicMedia'],
    ['compositeCapture', 'compositeCapture'],
    ['compositeSynthetic', 'compositeSynthetic'],
    ['composite', 'composite'],
]);

it('makes copied text safe to print', function (string $embedded, string $expected): void {
    $asset = detailsUpload(Files::jpeg(Files::xmp(
        Files::xmpText('dc:description', htmlspecialchars($embedded)).Files::xmpList('dc:subject', [htmlspecialchars($embedded)])
    )));

    expect($asset->get('caption'))->toBe($expected)->and($asset->get('keywords'))->toBe([$expected]);
})->with([
    'a tag' => ['Red <script src="x">roses</script>', 'Red roses'],
    'a split tag' => ['Red <<b>img src=x> roses', 'Red < img src=x> roses'],
    'a quote that would end an attribute' => ['Red" onload="x', 'Red” onload=”x'],
    'quotes around words' => ['"Red" ("roses")', '“Red” (“roses”)'],
    'a lone sign' => ['Kept < 40 degrees, I <3 roses', 'Kept < 40 degrees, I <3 roses'],
    'two lines' => ["Red\nroses", "Red\nroses"],
]);

it('leaves out a link that is not a web page', function (): void {
    $asset = detailsUpload(Files::jpeg(Files::xmp(
        '<xmpRights:WebStatement>javascript:alert(1)</xmpRights:WebStatement><photoshop:Credit>Credit</photoshop:Credit>'
    )));

    expect($asset->get('license_url'))->toBeNull()->and($asset->get('credit_line'))->toBe('Credit');
});

it('leaves out a code the field does not offer', function (string $property, string $handle): void {
    $asset = detailsUpload(Files::jpeg(Files::xmp("<{$property}>EX-SOMETHING</{$property}><photoshop:Credit>Credit</photoshop:Credit>")));

    expect($asset->get($handle))->toBeNull()->and($asset->get('credit_line'))->toBe('Credit');
})->with([
    ['plus:DataMining', 'data_mining'],
    ['plus:MinorModelAgeDisclosure', 'minor_age'],
    ['plus:ModelReleaseStatus', 'model_release_status'],
    ['plus:PropertyReleaseStatus', 'property_release_status'],
]);

it('links the place to its location, unless the country is another one', function (string $country, ?string $expected): void {
    $asset = detailsUpload(Files::jpeg(Files::xmp(
        "<photoshop:City>Little Rock</photoshop:City><photoshop:State>Arkansas</photoshop:State><photoshop:Country>{$country}</photoshop:Country>"
    )));

    $id = $asset->get('geographic_location');
    $location = is_string($id) ? mustBe(Entry::class, EntryFacade::find($id), 'the location')->get('title') : null;

    expect($location)->toBe($expected);
})->with([
    'the United States' => ['United States', 'Little Rock'],
    'another country' => ['Canada', null],
]);

it('takes the digital source type presets from the image\'s own field', function (array $fields, array $expected): void {
    $stream = Utils::tryFopen('php://memory', 'w+b');
    fwrite($stream, Files::jpeg(Files::xmp('<Iptc4xmpExt:DigitalSourceType>print</Iptc4xmpExt:DigitalSourceType>')));
    rewind($stream);

    $asset = Mockery::mock(Asset::class);
    $asset->shouldReceive('container')->andReturn(detailsContainer('images'));
    $asset->shouldReceive('stream')->andReturn($stream);
    $asset->shouldReceive('get')->andReturn(null);
    $asset->shouldReceive('blueprint')->andReturn(BlueprintFacade::makeFromFields($fields));

    expect(app(EmbeddedImageDetailsCopier::class)->updatesFor($asset))->toBe(['digital_source_type' => $expected]);
})->with([
    'a field with a preset, and an option without a key' => [
        ['digital_source_type' => ['type' => 'group', 'fields' => [['handle' => 'preset', 'field' => [
            'type' => 'select', 'options' => [['value' => 'Choose one'], ['key' => 'print_sample', 'value' => 'A scanned print']],
        ]]]]],
        ['preset' => 'print_sample'],
    ],
    'no such field' => [
        [],
        ['is_composite' => false, 'origin_type' => 'digitized', 'digitized_medium' => 'print', 'has_gen_ai_edits' => false, 'enhancement_type' => 'none'],
    ],
]);

it('keeps the values already set when a file is imported or replaced', function (): void {
    $set = [
        'title' => 'Set title',
        'alt' => 'Set alt',
        'exempt_from_alt' => false,
        'caption' => 'Set caption',
        'creator' => 'Set creator',
        'digital_source_type' => ['preset' => 'humanEdits_image_photo_edited'],
        'people_shown' => ['Set person'],
    ];
    $file = Files::jpeg(Files::xmp(
        Files::xmpText('dc:title', 'New title')
        .Files::xmpText('dc:description', 'New caption')
        .Files::xmpList('dc:creator', ['New creator'])
        .'<Iptc4xmpExt:DigitalSourceType>trainedAlgorithmicMedia</Iptc4xmpExt:DigitalSourceType>'
        .'<photoshop:Credit>New credit</photoshop:Credit>'
        .detailsPrivateXmp()
    ));

    $asset = detailsUpload(Files::jpeg(), data: $set);
    expect(detailsData($asset, array_keys($set)))->toEqual($set);

    // Replace the file, as the Control Panel does
    Storage::disk('local')->put('details/new.jpg', $file);
    $asset->reupload(new ReplacementFile('details/new.jpg'));
    $asset = mustBe(Asset::class, AssetFacade::find('images::details/rose-garden.jpg'), 'the stored asset');

    // The empty field is filled, which shows that the new file was read
    expect(detailsData($asset, array_keys($set)))->toEqual($set)
        ->and($asset->get('credit_line'))->toBe('New credit');
});

it('fills a field that holds only blanks, but not one with an answer', function (mixed $source, mixed $expected): void {
    $asset = detailsUpload(Files::jpeg(Files::xmp(
        '<photoshop:Credit>New credit</photoshop:Credit>'
        .'<Iptc4xmpExt:DigitalSourceType>trainedAlgorithmicMedia</Iptc4xmpExt:DigitalSourceType>'
    )), data: ['credit_line' => '  ', 'digital_source_type' => $source]);

    expect($asset->get('credit_line'))->toBe('New credit')
        ->and($asset->get('digital_source_type'))->toBe($expected);
})->with([
    'a group of blanks' => [['preset' => null, 'origin_type' => ''], ['preset' => 'trainedAlgorithmicMedia_image_ai_pure']],
    'a group with a no in it' => [['preset' => null, 'is_composite' => false], ['preset' => null, 'is_composite' => false]],
]);

it('uploads an image whose embedded details are absent or damaged as before', function (string $contents): void {
    Log::spy();

    $asset = detailsUpload($contents);

    expect(detailsData($asset))->toBe(['title' => 'rose garden'])
        ->and(Storage::disk('images')->exists('details/rose-garden.jpg'))->toBeTrue();
})->with([
    'none' => fn () => Files::jpeg(),
    'damaged XMP' => fn () => Files::jpeg('<x:xmpmeta><broken'),
    'damaged EXIF' => fn () => Files::jpeg(null, null, "MM\0*\0\0\xFF\xFF"),
    'a file that breaks off' => fn () => substr(Files::jpeg(Files::xmp(Files::xmpText('dc:title', 'Rose garden'))), 0, 300),
]);

it('copies nothing in another container', function (): void {
    $asset = detailsUpload(Files::jpeg(Files::xmp(detailsPrivateXmp())), container: 'files');

    expect(array_keys(detailsData($asset)))->toBe(['title'])
        ->and(app(EmbeddedImageDetailsCopier::class)->updatesFor($asset))->toBe([]);
});

it('gives a caller text that is already safe to print', function (): void {
    Storage::disk('images')->put('details/stored.jpg', Files::jpeg(Files::xmp('<photoshop:Credit>"Red" roses</photoshop:Credit>')));
    $asset = mustBe(Asset::class, detailsContainer('images')->makeAsset('details/stored.jpg'), 'the asset');

    expect(app(EmbeddedImageDetailsCopier::class)->updatesFor($asset))->toBe(['credit_line' => '“Red” roses']);
});

it('cleans text that XML could not carry', function (string $text, string $expected): void {
    expect(EmbeddedImageDetailsCopier::safeText($text))->toBe($expected);
})->with([
    'a control character' => ["Red\x07 roses", 'Red roses'],
    'spaces left by a tag' => ['<b></b> Red roses <br>', 'Red roses'],
    'text that is not UTF-8' => ["Red \xFF roses", ''],
]);

it('reports a stored file it cannot read, so that a caller does not take it for one without details', function (): void {
    $asset = detailsContainer('images')->makeAsset('details/none.jpg');

    expect(fn () => app(EmbeddedImageDetailsCopier::class)->updatesFor($asset))->toThrow(RuntimeException::class);
});

describe('details only editors may see', function (): void {
    beforeEach(function (): void {
        $this->asset = detailsUpload(Files::jpeg(Files::xmp(
            detailsPrivateXmp().'<photoshop:Credit>Public credit</photoshop:Credit>'
        )));

        // Show that they are stored, so that finding none below means something
        expect(detailsData($this->asset, AugmentedAsset::PRIVATE_FIELDS))->toEqualCanonicalizing(detailsPrivateValues());
    });

    it('keeps them off a page', function (): void {
        $template = '{{ image }}{{ credit_line }}|';

        foreach (AugmentedAsset::PRIVATE_FIELDS as $field) {
            $template .= "{{ {$field} }}{{ {$field} | raw }}{{ {$field} | to_json }}";
        }

        $output = (string) Antlers::parse($template.'{{ /image }}{{ image | to_json }}', ['image' => $this->asset]);

        expect($output)->toStartWith('Public credit|');
        detailsExpectNothingPrivate($output);
        detailsExpectNothingPrivate($this->asset->toArray());
    });

    it('keeps them out of structured data', function (): void {
        $context = app(TargetTemplateContextBuilder::class)
            ->prepareTargetTemplateContextForBuild($this->asset, [], false, null)['context'];

        expect($context['credit_line'])->toBe('Public credit');
        unset($context['asset']);
        detailsExpectNothingPrivate($context);
    });

    it('keeps them out of search', function (): void {
        expect($this->asset->getSearchValue('credit_line'))->toBe('Public credit');

        foreach (AugmentedAsset::PRIVATE_FIELDS as $field) {
            expect($this->asset->getSearchValue($field))->toBeNull();
        }

        // Another container may use the same handle for something public
        $other = detailsUpload('Some text', 'notes.txt', 'files');
        $other->set('coordinates', 'Public place');
        expect($other->getSearchValue('coordinates'))->toBe('Public place');
    });

    it('keeps them out of the REST API', function (): void {
        $response = (new AssetResource($this->asset))->resolve(request());

        expect($response['credit_line'])->toEqual('Public credit');
        detailsExpectNothingPrivate($response);
    });

    it('keeps them out of GraphQL', function (): void {
        expect($this->asset->resolveGqlValue('credit_line'))->toBe('Public credit');

        foreach (AugmentedAsset::PRIVATE_FIELDS as $field) {
            expect($this->asset->resolveGqlValue($field))->toBeNull();
        }
    });
});
