<?php

declare(strict_types=1);

namespace App\Services\LinkHealth;

/**
 * What became of an EXTERNAL target when it was probed over HTTP (UAMS-Web/uams-statamic-archive#1766).
 *
 * `MissingAnchor` and `Unverifiable` can also describe a page this install serves, when the scan
 * looks for the section a link names (#176).
 *
 * Deliberately separate from {@see ResolutionState}, which UAMS-Web/uams-statamic-archive#1765 scoped to internal targets
 * resolved by lookup. The two answer different questions with different vocabularies — a status
 * class is not a repository miss — and {@see Resolution::isBroken()} enumerates internal states
 * explicitly, so extending that enum would silently require editing a second file. A new case
 * nobody added to that list would report as NOT broken, which is a false green in the one place
 * the report is read.
 */
enum ProbeOutcome: string
{
    /** The URL answered with a success status. */
    case Healthy = 'healthy';

    /**
     * The URL answered with a success status, but only after redirecting to another address (#172).
     *
     * Advisory and **not broken**: the link works today, and should be repointed before the
     * redirect behind it is retired. It carries the value {@see ResolutionState::Redirected}
     * carries, so one filter finds both.
     */
    case Redirected = 'redirected';

    /**
     * The URL answered, and the status says the target is not there or is failing, or its
     * redirects never reached an answer within the hop limit (#172).
     */
    case Broken = 'broken';

    /**
     * `OutboundUrlGuard` refused the request — the host resolves to private, loopback or
     * link-local space, or a redirect hop pivoted into it.
     *
     * **A refusal is not a broken link**, and collapsing the two is the mistake this slice exists
     * to avoid: it would report an internal-only host as broken to an editor who cannot fix it,
     * while hiding that the checker never actually reached anything. UAMS-Web/uams-statamic-archive#1768 names it for the
     * Control Panel; this slice only has to keep it distinct.
     */
    case Refused = 'refused';

    /** The request never completed — DNS failure, connection reset, timeout. */
    case Unreachable = 'unreachable';

    /**
     * The link points at a configured intranet host (`link_health.intranet_hosts`) that this
     * scan could not reach — refused by the guard or never answered (UAMS-Web/uams-statamic-archive#1768).
     *
     * **Not broken**, because the failure is a fact about where the scan ran rather than about
     * the link: `inside.uams.edu` answers on the UAMS network and nowhere else, so a scan run
     * off-network would otherwise report every link to it as broken. A listed host that answers
     * with a failing status is still `Broken`.
     *
     * A host that answers `429 Too Many Requests` also produces this outcome (#2258): it asked
     * the checker to slow down and said nothing about the link. So does a link to a section of
     * something that is not a web page, or of a page that could not be read (#176).
     */
    case Unverifiable = 'unverifiable';

    /**
     * The page works, and it has no section with the name the link's `#fragment` gives (#176).
     *
     * **Broken**, because the reader is left at the top of the page with no sign that the section is
     * missing. It is found in the HTML the server sends, so a section a script adds is not seen.
     */
    case MissingAnchor = 'missing_anchor';

    /** Whether this outcome is something an editor should be shown as a broken link. */
    public function isBroken(): bool
    {
        return match ($this) {
            self::Broken, self::Unreachable, self::MissingAnchor => true,
            default => false,
        };
    }

    /**
     * One sentence telling an editor what this outcome means, so a link that could not be
     * checked does not read as a defect in the tool or as a link to fix.
     */
    public function explanation(): string
    {
        return match ($this) {
            self::Healthy => 'The link answered successfully.',
            self::Redirected => 'The link works, but only because its old address redirects. Point it at the new address before the redirect is removed.',
            self::Broken => 'The link answered, but with an error status or with redirects that never reach a page: the page is missing or failing.',
            self::Refused => 'The link checker is not permitted to fetch this address, because it points into a private or internal network. It was not checked.',
            self::Unreachable => 'The link did not answer: its host could not be found, or the connection failed or timed out.',
            self::Unverifiable => 'The link could not be checked: its intranet host could not be reached from where the link checker ran, its host asked the checker to slow down, or the section it names could not be looked for. It is not reported as broken.',
            self::MissingAnchor => 'The page opens, but it has no section with the name the link gives, so readers land at the top. The checker cannot see a section that a script adds after the page loads, so open the link before changing it.',
        };
    }
}
