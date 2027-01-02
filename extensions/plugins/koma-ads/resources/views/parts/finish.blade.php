<label class="flex cursor-pointer items-center justify-between gap-4 rounded-[10px] border border-line bg-[#faf8f6] px-4 py-3">
    <span>
        <span class="block text-[13.5px] font-bold">Show on mature series</span>
        <span class="mt-0.5 block text-[12px] leading-5 text-muted">{{ $matureNote }} While this is off, the {{ $thing }} also stays off the home and browse pages for anyone who can see mature series there.</span>
    </span>
    <input type="checkbox" wire:model="onMature" class="h-5 w-5 shrink-0 rounded accent-koma">
</label>

<label class="flex cursor-pointer items-center justify-between gap-4 rounded-[10px] border border-line bg-[#faf8f6] px-4 py-3">
    <span class="block text-[13.5px] font-bold">This {{ $thing }} is on</span>
    <input type="checkbox" wire:model="enabled" class="h-5 w-5 shrink-0 rounded accent-koma">
</label>

<div>
    <div role="alert">
        @if ($errors->any())
            <p class="mb-3 rounded-[9px] bg-koma-soft px-3 py-2 text-[12.5px] font-semibold text-[#6d3329]">Something above needs a change first. It is marked in red.</p>
        @endif
    </div>
    <div class="flex flex-wrap gap-2">
        <button type="submit" wire:loading.attr="disabled" class="rounded-[8px] bg-koma px-3.5 py-2 text-[12.5px] font-bold text-white hover:bg-koma-hover disabled:opacity-60">Save {{ $thing }}</button>
        <a href="{{ route('admin.plugin.koma-ads.ads') }}" class="rounded-[8px] border border-line bg-white px-3.5 py-2 text-[12.5px] font-semibold hover:border-koma">Cancel</a>
    </div>
</div>
