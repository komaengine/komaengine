{{-- Shown to administrators when the optional update check found a newer
     stable release; with Update now when this site can install it itself. --}}
@if ($update['update_available'])
    <div role="status" data-testid="update-notice" class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-koma/25 bg-koma-soft/50 px-5 py-4">
        <p class="text-[13.5px] font-semibold text-[#6d3329]">
            KomaEngine {{ $update['latest']['version'] }} is available. This site runs {{ $update['current'] }}.
        </p>
        <p class="flex flex-wrap items-center gap-3 text-[13px] font-bold">
            @if (! empty($canUpdate))
                <a href="{{ route('admin.updates') }}#update-now" class="rounded-[9px] bg-koma px-4 py-2 text-white no-underline hover:bg-koma-hover" data-testid="update-notice-update-now">Update now</a>
            @endif
            <a href="{{ $update['latest']['release_url'] }}" target="_blank" rel="noopener noreferrer" class="text-[#6d3329] underline">Release notes</a>
            <a href="{{ $updateGuideUrl }}" target="_blank" rel="noopener noreferrer" class="text-[#6d3329] underline">How to update</a>
        </p>
    </div>
@endif
