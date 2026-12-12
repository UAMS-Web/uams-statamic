<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Asset;
use UAMSWeb\Aether\Schema\Contracts\AssetPathIndex;

/**
 * Resolves a bare asset path using the site's asset metadata index.
 */
final class SchemaAssetPathIndex implements AssetPathIndex
{
    public function containerForPath(string $path): ?string
    {
        $container = Asset::query()->where('path', $path)->value('container');

        return \is_string($container) && $container !== '' ? $container : null;
    }
}
