{{-- An update's journal in plain words, oldest first, with UTC times. --}}
@php
    $steps = collect($state['journal'] ?? [])->reject(fn ($entry) => ($entry['step'] ?? null) === 'resumed')->values();
@endphp
<ol class="mt-2 space-y-1.5 border-l-2 border-line pl-4 text-[13px] leading-5" data-testid="update-steps">
    @foreach ($steps as $entry)
        <li class="flex gap-x-3" data-step="{{ $entry['step'] ?? '' }}">
            <time datetime="{{ $entry['at'] ?? '' }}" class="w-[4.5rem] shrink-0 font-mono text-[12px] text-faint">{{ isset($entry['at']) ? \Carbon\CarbonImmutable::parse($entry['at'])->utc()->format('H:i:s') : '' }}</time>
            <span class="min-w-0">{{ \App\Engine\Updates\UpdateProgress::step((string) ($entry['step'] ?? '')) }}</span>
        </li>
    @endforeach
</ol>
<p class="mt-2 text-[11.5px] text-faint">Times are UTC.</p>
