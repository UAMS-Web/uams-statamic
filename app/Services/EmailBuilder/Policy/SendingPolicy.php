<?php

declare(strict_types=1);

namespace App\Services\EmailBuilder\Policy;

/**
 * The site's health-privacy policy for campaign email, read from `campaign-email-policy` (#2418).
 *
 * Every question answers with the stricter side when its value is missing or is not in the
 * shape the config file describes, so a gap in the policy blocks a send and never allows one.
 */
final readonly class SendingPolicy
{
    /**
     * The purpose whose campaigns carry the fundraising opt-out.
     */
    public const string FUNDRAISING = 'fundraising';

    /**
     * Hold the policy's values, as configured.
     *
     * @param  array<array-key, mixed>  $values  The `campaign-email-policy` config.
     */
    public function __construct(private array $values) {}

    /**
     * Read the policy from the config.
     */
    public static function fromConfig(): self
    {
        $values = config('campaign-email-policy');

        return new self(\is_array($values) ? $values : []);
    }

    /**
     * The provenances an editor picks from, by handle.
     *
     * @return array<string, string> Each one's label.
     */
    public function provenances(): array
    {
        $labels = [];
        foreach ($this->section('provenances') as $handle => $provenance) {
            $label = \is_array($provenance) ? ($provenance['label'] ?? null) : null;
            if (\is_string($label)) {
                $labels[(string) $handle] = $label;
            }
        }

        return $labels;
    }

    /**
     * The purposes an editor picks from, by handle.
     *
     * @return array<string, string> Each one's label.
     */
    public function purposes(): array
    {
        $labels = [];
        foreach ($this->section('purposes') as $handle => $label) {
            if (\is_string($label)) {
                $labels[(string) $handle] = $label;
            }
        }

        return $labels;
    }

    /**
     * Whether addresses of a provenance need a recorded authorization basis.
     *
     * @param  string  $provenance  The provenance's handle.
     */
    public function needsAuthorization(string $provenance): bool
    {
        // Only a provenance recorded as not patient-derived is excused
        return data_get($this->section('provenances'), [$provenance, 'patient_derived']) !== false;
    }

    /**
     * Whether a campaign of a purpose may go to addresses of a provenance.
     *
     * @param  string  $purpose  The purpose's handle.
     * @param  string  $provenance  The provenance's handle.
     */
    public function permits(string $purpose, string $provenance): bool
    {
        $permitted = $this->section('permitted')[$purpose] ?? null;

        return isset($this->purposes()[$purpose], $this->provenances()[$provenance])
            && \is_array($permitted)
            && \in_array($provenance, $permitted, true);
    }

    /**
     * The fundraising opt-out paragraphs, leaving out a blank one.
     *
     * @return list<string>
     */
    public function fundraisingNotices(): array
    {
        return array_values(array_filter(
            $this->section('fundraising_notices'),
            static fn (mixed $notice): bool => \is_string($notice) && trim($notice) !== '',
        ));
    }

    /**
     * Whether a template is patient-facing: every one the policy does not name as not so.
     *
     * @param  string  $template  The template's handle.
     */
    public function isPatientFacing(string $template): bool
    {
        return ! \in_array($template, $this->section('not_patient_facing_templates'), true);
    }

    /**
     * One section of the config, empty when it is missing or is not a list.
     *
     * @param  string  $key  The section's key.
     * @return array<array-key, mixed>
     */
    private function section(string $key): array
    {
        $section = $this->values[$key] ?? null;

        return \is_array($section) ? $section : [];
    }
}
