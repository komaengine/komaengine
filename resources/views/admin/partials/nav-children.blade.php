{{-- Sub-menu links. $inline: indented under the parent (open section or
     expanded drawer item); otherwise a pop-out panel. --}}
@foreach ($children as $child)
    @php
        $childActive = request()->routeIs(...\Illuminate\Support\Arr::wrap($child['match']));
        // Children that share a route but differ by a route parameter
        // (e.g. the Settings tabs) resolve active state by that param.
        if ($childActive && isset($child['active_tab'])) {
            $childActive = (request()->route('tab') ?? 'general') === $child['active_tab'];
        }
        // A plugin's item may have links of its own. In the wide sidebar they pop
        // out beside it; there is no room for that in the narrow drawer, and no
        // need while one of them is the current page, so there they are listed.
        $below = collect($child['children'] ?? [])->filter(fn (array $link): bool => auth()->user()?->can($link['can']) ?? false);
        $popsOut = $below->isNotEmpty() && ! $childActive;
    @endphp
    <li @class(['group/below relative' => $popsOut])>
        <a href="{{ route($child['route'], $child['params'] ?? []) }}"
           @if ($childActive) aria-current="{{ $below->isEmpty() ? 'page' : 'true' }}" @endif
           @class([
               'relative rounded-md py-1.5 text-[12.5px] font-semibold transition',
               $below->isEmpty() ? 'block' : 'flex items-center justify-between gap-2',
               'pl-9 pr-3' => $inline,
               'px-3' => ! $inline,
               'text-white' => $childActive,
               'before:absolute before:left-[18px] before:top-1/2 before:h-1.5 before:w-1.5 before:-translate-y-1/2 before:rounded-full before:bg-koma' => $childActive && $below->isEmpty(),
               'text-[#8f8893] hover:bg-white/5 hover:text-white' => ! $childActive,
           ])>
            {{ $child['label'] }}
            @if ($below->isNotEmpty())
                <svg aria-hidden="true" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" @class(['shrink-0 rotate-90', 'lg:rotate-0' => $popsOut])><path d="m9 18 6-6-6-6"/></svg>
            @endif
        </a>
        @if ($below->isNotEmpty())
            <ul data-nav-below="{{ \Illuminate\Support\Str::slug($child['label']) }}"
                aria-label="{{ $child['label'] }} submenu"
                @class([
                    'pb-1 pl-3',
                    'lg:invisible lg:absolute lg:left-full lg:top-0 lg:z-50 lg:w-44 lg:translate-x-1 lg:rounded-[10px] lg:border lg:border-white/10 lg:bg-ink lg:py-1 lg:pl-0 lg:opacity-0 lg:shadow-2xl lg:transition lg:duration-150 lg:before:absolute lg:before:top-0 lg:before:h-full lg:group-hover/below:visible lg:group-hover/below:translate-x-0 lg:group-hover/below:opacity-100 lg:group-focus-within/below:visible lg:group-focus-within/below:translate-x-0 lg:group-focus-within/below:opacity-100' => $popsOut,
                    'lg:ml-4 lg:before:-left-[17px] lg:before:w-[17px]' => $popsOut && $inline,
                    'lg:ml-2 lg:before:-left-[9px] lg:before:w-[9px]' => $popsOut && ! $inline,
                ])>
                @foreach ($below as $link)
                    @php($linkActive = request()->routeIs(...\Illuminate\Support\Arr::wrap($link['match'])))
                    <li>
                        <a href="{{ route($link['route']) }}"
                           @if ($linkActive) aria-current="page" @endif
                           @class([
                               'relative block rounded-md py-1.5 pr-3 text-[12.5px] font-semibold transition',
                               'pl-9' => $inline,
                               'pl-5' => ! $inline,
                               'lg:pl-3' => $popsOut,
                               'text-white before:absolute before:left-[18px] before:top-1/2 before:h-1.5 before:w-1.5 before:-translate-y-1/2 before:rounded-full before:bg-koma' => $linkActive,
                               'text-[#8f8893] hover:bg-white/5 hover:text-white' => ! $linkActive,
                           ])>
                            {{ $link['label'] }}
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </li>
@endforeach
