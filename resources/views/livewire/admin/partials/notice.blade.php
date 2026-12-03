{{-- The result of the last action on a screen that handles it in place. --}}
@if ($notice)
    <div @class([
            'rounded-xl border px-4 py-3 text-[13.5px] font-semibold',
            'border-[oklch(0.7_0.13_150_/_0.3)] bg-[oklch(0.7_0.13_150_/_0.12)] text-[oklch(0.4_0.12_150)]' => $notice['type'] === 'status',
            'border-koma/30 bg-koma-soft text-[#6d3329]' => $notice['type'] !== 'status',
        ])
        role="{{ $notice['type'] === 'status' ? 'status' : 'alert' }}" data-testid="screen-notice">
        {{ $notice['message'] }}
    </div>
@endif
