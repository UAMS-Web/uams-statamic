<?php

declare(strict_types=1);

namespace App\Support\Statamic;

use Illuminate\Http\Request;
use Statamic\Sites\Sites;

class RequestAwareSites extends Sites
{
    private ?Request $lookupRequest = null;

    /** @var array<string, mixed> */
    private array $siteMatches = [];

    #[\Override]
    public function current(): mixed
    {
        if ($this->current !== null || ! app()->bound('request')) {
            return parent::current();
        }

        $request = request();

        if ($request !== $this->lookupRequest) {
            $this->lookupRequest = $request;
            $this->siteMatches = [];
        }

        // Evaluate a custom resolver on every call. It can change site context during a render.
        $url = $this->currentUrlCallback instanceof \Closure ? ($this->currentUrlCallback)() : $request->getUri();

        if (! \is_string($url)) {
            return $this->findByUrl($url) ?? $this->default();
        }

        if (! \array_key_exists($url, $this->siteMatches)) {
            $this->siteMatches[$url] = $this->findByUrl($url);
        }

        return $this->siteMatches[$url] ?? $this->default();
    }

    #[\Override]
    public function setSites(mixed $sites = null): self
    {
        parent::setSites($sites);
        $this->siteMatches = [];

        return $this;
    }

    #[\Override]
    public function setSiteValue(string $site, string $key, mixed $value): self
    {
        parent::setSiteValue($site, $key, $value);
        $this->siteMatches = [];

        return $this;
    }
}
