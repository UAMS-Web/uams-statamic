@php use function Statamic\trans as __; @endphp

{{-- Emulates Statamic v6 UI Panel + Header (Panel.vue, Header.vue), as the sibling widgets do.
     `v-pre` on the root: the dashboard compiles widget HTML as a Vue template, and a tag name
     is text from the repository, so a `{{ ... }}` in one would run. --}}
<div
    v-pre
    class="@container/panel relative bg-gray-150 dark:bg-gray-950/35 dark:inset-shadow-2xs dark:inset-shadow-black w-full rounded-2xl max-[600px]:p-1.25 p-1.75 focus-none starting-style-transition h-full flex flex-col overflow-hidden [&:has(>[data-ui-panel-header])]:pt-0"
    data-ui-panel
>
    <header class="px-4.5 py-3 flex items-center justify-between gap-3" data-ui-panel-header>
        <div data-ui-heading class="font-medium antialiased flex items-center gap-2 text-sm tracking-tight text-gray-700 dark:text-white">
            <span>{{ __($title) }}</span>
        </div>
    </header>
    <div class="flex-1 overflow-auto min-h-0 px-4.5 pb-3 text-sm text-gray-700 dark:text-gray-300">
        @if ($version === null)
            <p role="status" data-running-version-state="unknown">
                {{ __('The running version is unknown: git could not read this checkout.') }}
            </p>
        @elseif ($version->tag === null)
            <p data-running-version-state="commit-only">
                {{ __('Commit :commit. No release tag is reachable from it.', ['commit' => $version->commit]) }}
            </p>
        @elseif ($version->isOnRelease())
            <p data-running-version-state="on-release">
                {{ __('Release :tag, commit :commit.', ['tag' => $version->tag, 'commit' => $version->commit]) }}
            </p>
        @else
            <p data-running-version-state="past-release">
                {{ trans_choice('Commit :commit, :count commit past :tag.|Commit :commit, :count commits past :tag.', $version->ahead, ['commit' => $version->commit, 'count' => $version->ahead, 'tag' => $version->tag]) }}
            </p>
        @endif
    </div>
</div>
