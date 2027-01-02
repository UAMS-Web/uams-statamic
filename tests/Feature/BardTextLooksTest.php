<?php

declare(strict_types=1);

use Statamic\Fields\Field;
use Statamic\Fieldtypes\Bard;
use Tests\TestCase;

/*
 * The looks an editor, or the WordPress import, gives the text of a Bard field
 * (UAMS-Web/uams-statamic#2962, UAMS-Web/uams-statamic#2975, UAMS-Web/uams-statamic#2977), through the attributes of `config/statamic/bard_texstyle.php`.
 *
 * @command php artisan test --compact tests/Feature/BardTextLooksTest.php
 */
uses(TestCase::class);

it('prints the class of each look a node has', function (string $type, array $attributes, string $html): void {
    $bard = new Bard;
    $bard->setField(new Field('content', ['type' => 'bard']));

    $printed = $bard->augment([
        ['type' => $type, 'attrs' => $attributes, 'content' => [['type' => 'text', 'text' => 'Welcome aboard']]],
    ]);

    expect($printed)->toBe($html);
})->coversNothing()->with([
    'a centered heading' => ['heading', ['level' => 2, 'centered' => 'text-center'], '<h2 class="text-center">Welcome aboard</h2>'],
    'a centered heading below aligned elements' => ['heading', ['level' => 2, 'clearboth' => 'clearboth', 'centered' => 'text-center'], '<h2 class="clearboth text-center">Welcome aboard</h2>'],
    'a centered paragraph' => ['paragraph', ['centered' => 'text-center'], '<p class="text-center">Welcome aboard</p>'],
    'a lead paragraph' => ['paragraph', ['lead' => 'lead'], '<p class="lead">Welcome aboard</p>'],
    'a centered lead paragraph' => ['paragraph', ['centered' => 'text-center', 'lead' => 'lead'], '<p class="text-center lead">Welcome aboard</p>'],
    'an alert paragraph' => ['paragraph', ['alert' => 'danger'], '<p class="alert alert-danger">Welcome aboard</p>'],
    'a centered alert paragraph' => ['paragraph', ['centered' => 'text-center', 'alert' => 'danger'], '<p class="text-center alert alert-danger">Welcome aboard</p>'],
    'an alert of an unknown kind' => ['paragraph', ['alert' => 'btn btn-primary'], '<p>Welcome aboard</p>'],
    'a heading in the size of a smaller one' => ['heading', ['level' => 4, 'size' => 'h5'], '<h4 class="h5">Welcome aboard</h4>'],
    'a centered heading in another size' => ['heading', ['level' => 3, 'centered' => 'text-center', 'size' => 'h4'], '<h3 class="text-center h4">Welcome aboard</h3>'],
    'a heading in the size of a larger one' => ['heading', ['level' => 6, 'size' => 'h1'], '<h6 class="h1">Welcome aboard</h6>'],
    'a heading of an unknown size' => ['heading', ['level' => 2, 'size' => 'btn btn-primary'], '<h2>Welcome aboard</h2>'],
    'a heading of a size beyond the sixth' => ['heading', ['level' => 2, 'size' => 'h7'], '<h2>Welcome aboard</h2>'],
    'a heading with none' => ['heading', ['level' => 2, 'centered' => null, 'size' => null], '<h2>Welcome aboard</h2>'],
    'a paragraph with none' => ['paragraph', ['centered' => null, 'lead' => null, 'alert' => null], '<p>Welcome aboard</p>'],
]);
