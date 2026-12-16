<?php

declare(strict_types=1);

namespace App\Support\Statamic;

use Illuminate\Http\Request;
use Statamic\Sites\Site;
use Statamic\Sites\Sites;
use UnexpectedValueException;

class RequestAwareSites extends Sites
{
    private ?Request $lookupRequest = null;

    /** @var array<string, Site|null> */
    private array $siteMatches = [];

    #[\Override]
    public function current(): ?Site
    {
        if ($this->current !== null || ! app()->bound('request')) {
            return $this->asSite(parent::current());
        }

        $request = request();

        if ($request !== $this->lookupRequest) {
            $this->lookupRequest = $request;
            $this->siteMatches = [];
        }

        // Evaluate a custom resolver on every call. It can change site context during a render.
        $url = $this->currentUrlCallback instanceof \Closure ? ($this->currentUrlCallback)() : $request->getUri();

        if (! \is_string($url)) {
            return $this->asSite($this->findByUrl($url) ?? $this->default());
        }

        if (! \array_key_exists($url, $this->siteMatches)) {
            $this->siteMatches[$url] = $this->asSite($this->findByUrl($url));
        }

        return $this->siteMatches[$url] ?? $this->asSite($this->default());
    }

    private function asSite(mixed $site): ?Site
    {
        if ($site !== null && ! $site instanceof Site) {
            throw new UnexpectedValueException('Expected a Statamic site.');
        }

        return $site;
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
