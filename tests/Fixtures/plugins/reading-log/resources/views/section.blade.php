<ul class="reading-log">
    @forelse ($entries as $entry)
        <li>{{ $entry }}</li>
    @empty
        <li>Nothing read yet.</li>
    @endforelse
</ul>
