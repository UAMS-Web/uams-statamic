@php use function Statamic\trans as __; @endphp

{{-- Emulates Statamic v6 UI Panel + Header (Panel.vue, Header.vue), as the sibling widgets do.
     `v-pre` on the root: the dashboard compiles widget HTML as a Vue template, and an entry's
     title is written by an editor, so a `{{ ... }}` in one would run. --}}
<div
    v-pre
    class="@container/panel relative bg-gray-150 dark:bg-gray-950/35 dark:inset-shadow-2xs dark:inset-shadow-black w-full rounded-2xl max-[600px]:p-1.25 p-1.75 focus-none starting-style-transition h-full flex flex-col overflow-hidden [&:has(>[data-ui-panel-header])]:pt-0"
    data-ui-panel
>
    <header class="px-4.5 py-3 flex items-center justify-between gap-3" data-ui-panel-header>
        <div data-ui-heading class="font-medium antialiased flex items-center gap-2 text-sm tracking-tight text-gray-700 dark:text-white">
            @cp_svg('icons/link', 'size-4 shrink-0 text-gray-500 dark:text-gray-500')
            <span>{{ __($title) }}: {{ $site }}</span>
        </div>
        <a href="{{ $url }}" class="text-sm underline" data-link-health-all>{{ __('View all') }}</a>
    </header>
    <div class="flex-1 overflow-auto min-h-0 px-4.5 pb-3 text-sm text-gray-700 dark:text-gray-300">
        {{-- No scan has finished: its own state, never "no broken links" --}}
        @if ($findings === null)
            <p role="status" data-link-health-state="not-run">
                {{ __('No full link scan has finished yet, so nothing is known about this site\'s links.') }}
            </p>
        @else
            @if ($stale)
                <p class="mb-2 rounded-lg bg-amber-50 dark:bg-amber-950/40 px-3 py-2 text-amber-900 dark:text-amber-200" role="status" data-link-health-state="stale">
                    {{ __('The last scan is more than :days days old, so these counts may be wrong.', ['days' => $stale_after]) }}
                </p>
            @endif
            <p data-link-health-counts>
                {{ __(':broken broken, :new of them since the scan before.', ['broken' => $findings['broken'], 'new' => $findings['newly_broken']]) }}
            </p>
            <p class="mt-1 text-gray-600 dark:text-gray-400" data-link-health-completed>
                {{ __('Last scan finished :ago.', ['ago' => $completed_at->diffForHumans()]) }}
            </p>
            @if ($findings['items'] !== [])
                <p class="mt-2 font-medium">{{ __('Most broken links') }}</p>
                <ul class="list-disc ps-5" data-link-health-items>
                    @foreach ($findings['items'] as $item)
                        <li>
                            @if ($item['edit_url'] === null)
                                {{ $item['title'] }}
                            @else
                                <a href="{{ $item['edit_url'] }}" class="underline">{{ $item['title'] }}</a>
                            @endif
                            <span class="text-gray-600 dark:text-gray-400">({{ $item['links'] }})</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        @endif
    </div>
</div>
