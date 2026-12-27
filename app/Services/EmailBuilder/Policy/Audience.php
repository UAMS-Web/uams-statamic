<?php

declare(strict_types=1);

namespace App\Services\EmailBuilder\Policy;

use Statamic\Entries\Entry;
use UAMSWeb\Aether\EmailBuilder\Lists\CampaignList;
use UAMSWeb\Aether\EmailBuilder\Preflight\PreflightCampaign;
use UAMSWeb\Aether\EmailBuilder\Sending\CampaignSending;

/**
 * A group of addresses a campaign goes to, with where they came from (#2418).
 *
 * That is a list of the registry, or the addresses pasted for a one-off. A one-off names no
 * list, so the campaign itself records where its addresses came from.
 */
final readonly class Audience
{
    /**
     * Hold one group of addresses.
     *
     * @param  string  $name  What an editor knows it as, to follow "for" in a message.
     * @param  string  $provenance  The provenance's handle, or an empty string when none is recorded.
     * @param  string  $authorizationBasis  The recorded authorization basis, or an empty string.
     */
    public function __construct(
        public string $name,
        public string $provenance,
        public string $authorizationBasis,
    ) {}

    /**
     * Every group of addresses a campaign goes to.
     *
     * @param  PreflightCampaign  $campaign  The campaign.
     * @return list<self>
     */
    public static function of(PreflightCampaign $campaign): array
    {
        // A one-off records its own addresses' provenance; compared untrimmed, as the add-on decides it
        if (self::raw($campaign->entry, CampaignSending::AUDIENCE_FIELD) === CampaignSending::TO_ADDRESSES) {
            return [new self(
                'the pasted addresses',
                self::field($campaign->entry, PolicyFields::PASTED_PROVENANCE),
                self::field($campaign->entry, PolicyFields::PASTED_AUTHORIZATION_BASIS),
            )];
        }

        // Any other campaign goes to its lists, each with its own
        return array_map(static fn (CampaignList $list): self => new self(
            "the list '{$list->title}'",
            self::text($list->value(PolicyFields::PROVENANCE)),
            self::text($list->value(PolicyFields::AUTHORIZATION_BASIS)),
        ), $campaign->lists());
    }

    /**
     * A field of a campaign as text, read from the editor's unsaved value in live preview.
     *
     * @param  ?Entry  $entry  The campaign, or null when it was checked without an entry.
     * @param  string  $field  The field's handle.
     */
    public static function field(?Entry $entry, string $field): string
    {
        return self::text(self::raw($entry, $field));
    }

    /**
     * A field of a campaign as stored, or the editor's unsaved value in live preview.
     *
     * @param  ?Entry  $entry  The campaign, or null when it was checked without an entry.
     * @param  string  $field  The field's handle.
     */
    private static function raw(?Entry $entry, string $field): mixed
    {
        return $entry?->hasSupplement($field) === true ? $entry->getSupplement($field) : $entry?->value($field);
    }

    /**
     * A stored value as trimmed text, or an empty string when it is not text.
     *
     * @param  mixed  $value  The value.
     */
    private static function text(mixed $value): string
    {
        return \is_string($value) ? trim($value) : '';
    }
}
