{{-- One-click update checks: the message, and the fix for one that fails. --}}
<ul class="divide-y divide-line-soft text-[13px] leading-5">
    @foreach ($checks as $check)
        <li class="flex gap-3 py-2.5" data-testid="check-{{ $check['key'] }}" data-ok="{{ $check['ok'] ? 'true' : 'false' }}">
            <span @class([
                    'mt-0.5 inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[11px] font-extrabold',
                    'bg-[oklch(0.7_0.13_150_/_0.15)] text-[oklch(0.4_0.12_150)]' => $check['ok'],
                    'bg-koma-soft text-[#8a2f25]' => ! $check['ok'],
                ])>{{ $check['ok'] ? '✓' : '✕' }}<span class="sr-only">{{ $check['ok'] ? 'Passes:' : 'Fails:' }}</span></span>
            <div class="min-w-0">
                <p class="break-words">{{ $check['message'] }}</p>
                @if ($check['fix'])
                    <p class="mt-1 break-words text-muted"><span class="font-bold">Fix:</span> {{ $check['fix'] }}</p>
                @endif
            </div>
        </li>
    @endforeach
</ul>
