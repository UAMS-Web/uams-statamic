<?php

declare(strict_types=1);

namespace App\Services\EmailBuilder\Content;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Statamic\Sites\Site;
use Throwable;
use UAMSWeb\Aether\EmailBuilder\Content\ContentItem;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSelection;
use UAMSWeb\Aether\EmailBuilder\Content\ContentSource;

/**
 * Lists upcoming events of one calendar group from the UAMS LiveWhale calendar (#2427).
 *
 * The page builder's LiveWhale block embeds a widget by its number, and the visitor's browser
 * draws it, which an email cannot do. The calendar's JSON feed takes no widget number, only a
 * group's name, so the editor names the group whose events the sending site shows.
 *
 * A feed that cannot be read lists nothing: the campaign still compiles, and preflight warns
 * that the block is empty.
 */
final readonly class LiveWhaleEventsSource implements ContentSource
{
    /**
     * The calendar's JSON events feed.
     */
    private const string FEED = 'https://calendar.uams.edu/live/json/events';

    /**
     * How many feed rows are read. The feed repeats an event for each day it runs, so this is
     * well above the most events a set lists.
     */
    private const int ROWS = 100;

    /**
     * How long a feed that was read is kept, in seconds: live preview compiles on every edit.
     */
    private const int CACHE_SECONDS = 300;

    #[\Override]
    public function available(): bool
    {
        return true;
    }

    #[\Override]
    public function fields(): array
    {
        return [['handle' => 'calendar_group', 'field' => [
            'type' => 'text',
            'display' => 'Calendar Group',
            'instructions' => "The group's name exactly as calendar.uams.edu shows it, e.g., Brain Injury Program. Its next events are listed.",
            'validate' => ['required'],
        ]]];
    }

    #[\Override]
    public function select(array $values, Site $site): ContentSelection
    {
        $group = $values['calendar_group'] ?? null;
        $group = \is_string($group) ? trim($group) : '';

        // The feed answers with every group's events when it is given no group
        if ($group === '') {
            return new ContentSelection;
        }

        // List each event once, at the first of its days
        $items = [];
        foreach ($this->rows($group) as $row) {
            $item = \is_array($row) ? $this->item($row) : null;
            if ($item instanceof ContentItem) {
                $items[$item->url] ??= $item;
            }
        }

        return new ContentSelection(\array_slice(array_values($items), 0, ItemText::limit($values['limit'] ?? null)));
    }

    /**
     * The feed's rows for a group, soonest first, or none when the feed cannot be read.
     *
     * @param  string  $group  The group's name.
     * @return array<array-key, mixed>
     */
    private function rows(string $group): array
    {
        $key = 'email_builder.livewhale.'.hash('sha256', $group);
        $cached = Cache::get($key);
        if (\is_array($cached)) {
            return $cached;
        }

        // Only a feed that was read is kept, so the next compile tries a failed one again
        try {
            $response = Http::acceptJson()->connectTimeout(3)->timeout(8)
                ->get(self::FEED.'/group/'.rawurlencode($group).'/max/'.self::ROWS);
            $rows = $response->successful() ? $response->json() : null;
            $reason = 'HTTP '.$response->status();
        } catch (ConnectionException $connectionException) {
            $rows = null;
            $reason = $connectionException->getMessage();
        }

        if (! \is_array($rows)) {
            Log::warning('The LiveWhale events feed could not be read, so a campaign lists no events.', ['group' => $group, 'reason' => $reason]);

            return [];
        }

        Cache::put($key, $rows, self::CACHE_SECONDS);

        return $rows;
    }

    /**
     * A feed row as an item, or null for a canceled event or one with no title, address or date.
     *
     * @param  array<array-key, mixed>  $row  The row.
     */
    private function item(array $row): ?ContentItem
    {
        $title = ItemText::plain($row['title'] ?? null);
        $url = ItemText::webAddress($row['url'] ?? null);
        $when = $this->when($row);
        if ($title === '' || $url === null || $when === null || ($row['is_canceled'] ?? null)) {
            return null;
        }

        $place = ItemText::plain($row['location_title'] ?? null) ?: ItemText::plain($row['location'] ?? null);

        return new ContentItem($title, $url, ItemText::summary($row['description'] ?? null), $place === '' ? $when : "{$when}, {$place}");
    }

    /**
     * When an event starts, in the calendar's own timezone, or null when the row names no date.
     *
     * @param  array<array-key, mixed>  $row  The row.
     */
    private function when(array $row): ?string
    {
        $start = $row['date_iso'] ?? null;
        if (! \is_string($start) || $start === '') {
            return null;
        }

        // The feed's date carries its own offset, so it needs no conversion
        try {
            $date = Carbon::parse($start);
        } catch (Throwable) {
            return null;
        }

        return $date->format(($row['is_all_day'] ?? null) ? 'F j, Y' : 'F j, Y, g:i A');
    }
}
