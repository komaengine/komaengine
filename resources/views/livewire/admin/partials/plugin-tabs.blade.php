{{-- Plugins screens' tabs: Installed, Add new and Upload (unless installs are off), Hooks. --}}
@php
    $pluginTabs = array_filter([
        'plugins' => ['label' => 'Installed', 'route' => 'admin.plugins', 'count' => $pluginCount ?? null],
        'add' => $allowed ? ['label' => 'Add new', 'route' => 'admin.plugins.add', 'count' => null] : null,
        'upload' => $allowed ? ['label' => 'Upload', 'route' => 'admin.plugins.upload', 'count' => null] : null,
        'hooks' => ['label' => 'Hooks', 'route' => 'admin.plugins.hooks', 'count' => $hookCount ?? null],
    ]);
@endphp
<nav class="flex flex-wrap items-center gap-x-4 gap-y-1 border-b border-line" aria-label="Plugins">
    @foreach ($pluginTabs as $key => $item)
        <a href="{{ route($item['route']) }}"
            @if ($current === $key) aria-current="page" @endif
            @class([
                'flex h-11 items-center gap-2 border-b-2 px-1 text-[13.5px] font-bold',
                'border-koma text-koma' => $current === $key,
                'border-transparent text-muted hover:text-ink' => $current !== $key,
            ])>
            {{ $item['label'] }}
            @if ($item['count'] !== null)
                <span @class([
                    'rounded px-1.5 py-0.5 font-mono text-[10px]',
                    'bg-koma-soft text-koma' => $current === $key,
                    'bg-line-soft text-faint' => $current !== $key,
                ])>{{ $item['count'] }}</span>
            @endif
        </a>
    @endforeach
    <span class="ml-auto pb-3 font-mono text-[11px] text-faint">Koma {{ $komaVersion }} / PHP {{ PHP_VERSION }}</span>
</nav>
@unless ($allowed)
    <p class="border-l-2 border-line bg-white px-4 py-3 text-[12.5px] leading-5 text-muted" data-testid="installs-off">
        Installing, updating, and deleting plugins is turned off on this server (<code class="font-mono">KOMA_EXTENSION_INSTALLS=false</code>). Enabling and disabling still work.
    </p>
@endunless
