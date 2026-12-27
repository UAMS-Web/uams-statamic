<?php

declare(strict_types=1);

namespace App\Services\LinkHealth;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Statamic\Facades\Cascade;

/**
 * Render a page this install serves and read its anchors, without an outbound request
 * (UAMS-Web/uams-statamic#176).
 *
 * An anchor comes from a template, not from the entry, so the page has to be rendered. The request
 * goes through the HTTP kernel, so the page is the one a signed-out visitor gets, its cached copy
 * included.
 */
final class PageRenderer
{
    /**
     * Anchors already read this run, by address.
     *
     * @var array<string, PageAnchors>
     */
    private array $pages = [];

    /**
     * @param  Kernel  $kernel  The kernel that answers the site's own requests.
     */
    public function __construct(private readonly Kernel $kernel) {}

    /**
     * The anchors on one page, rendered once however many links point at it.
     *
     * @param  string  $url  The page's absolute address, without a fragment.
     * @return PageAnchors The anchors, or why the page was not read.
     */
    public function anchors(string $url): PageAnchors
    {
        return $this->pages[$url] ??= $this->render($url);
    }

    /**
     * Render one page, and put the scan's own request back afterwards.
     *
     * @param  string  $url  The page's absolute address.
     * @return PageAnchors The anchors, or why the page was not read.
     */
    private function render(string $url): PageAnchors
    {
        $original = request();
        $request = Request::create($url);

        // Statamic keeps one cascade, which would otherwise describe the first request it saw
        Cascade::withRequest($request);

        try {
            $response = $this->kernel->handle($request);
        } finally {
            app()->instance('request', $original);
            Facade::clearResolvedInstance('request');
            Cascade::withRequest($original);
        }

        return PageAnchors::fromAnswer(
            $response->getStatusCode(),
            (string) $response->headers->get('Content-Type'),
            (string) $response->getContent(),
        );
    }
}
