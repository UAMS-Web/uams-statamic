<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Statamic\RequestAwareSites;
use Statamic\Sites\Site;

class GlideContextCountingSites extends RequestAwareSites
{
    public int $matches = 0;

    #[\Override]
    public function findByUrl(mixed $url): ?Site
    {
        $this->matches++;

        $site = parent::findByUrl($url);

        return $site === null ? null : mustBe(Site::class, $site, 'the matched site');
    }
}
