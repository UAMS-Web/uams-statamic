<?php

declare(strict_types=1);

namespace App\Services\LinkHealth\Report;

use App\Services\LinkHealth\LinkKind;

/**
 * The classifications the Link Health report filters by (#174).
 */
enum ReportKind: string
{
    /** An address on another organization's site. */
    case External = 'external';

    /** An address on one of our own hosts that this application does not serve. */
    case FirstPartyOther = 'first_party_other';

    /** A path this application serves. */
    case Internal = 'internal';

    /** A stored reference to an entry, a term or a file. */
    case Reference = 'reference';

    /** An entry chosen in a relationship field. */
    case Relation = 'relation';

    /**
     * The stored kinds this covers.
     *
     * @return list<string>
     */
    public function stored(): array
    {
        return array_map(static fn (LinkKind $kind): string => $kind->value, match ($this) {
            self::External => [LinkKind::External],
            self::FirstPartyOther => [LinkKind::FirstPartyOther],
            self::Internal => [LinkKind::Internal],
            self::Reference => [LinkKind::EntryReference, LinkKind::TermReference, LinkKind::AssetReference],
            self::Relation => [LinkKind::EntryRelation],
        });
    }
}
