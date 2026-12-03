@props(['labels' => []])
{{-- Plugin badges for one chapter in a list; labels are plain text. --}}
@if ($labels !== [])<span class="chapter-badges">@foreach ($labels as $label)<span class="chapter-badge">{{ $label }}</span>@endforeach</span>@endif
