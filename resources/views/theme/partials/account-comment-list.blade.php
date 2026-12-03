{{-- A reader's own comments, as rows from App\Community\AccountComments. --}}
@if ($comments->isEmpty())
    <p class="account-empty">You have not posted any comments yet.</p>
@else
    <ol class="account-comments">
        @foreach ($comments as $comment)
            <li class="account-comment">
                <p class="account-comment-body">{{ $comment['excerpt'] }}</p>
                <p class="account-comment-meta">
                    @if ($comment['url'])
                        <a class="koma-link" href="{{ $comment['url'] }}">{{ $comment['where'] }}</a>
                    @elseif ($comment['where'])
                        <span>{{ $comment['where'] }}</span>
                    @else
                        <span>A page that is no longer available</span>
                    @endif
                    <span aria-hidden="true">·</span>
                    <time datetime="{{ $comment['posted_at']->toIso8601String() }}" title="{{ \App\Support\Koma::formatDateTime($comment['posted_at']) }}">{{ \App\Support\Koma::timeAgo($comment['posted_at']) }}</time>
                    <span aria-hidden="true">·</span>
                    <span @class(['account-comment-status', 'is-pending' => $comment['status'] === 'Pending review', 'is-rejected' => $comment['status'] === 'Not approved'])>{{ $comment['status'] }}</span>
                </p>
            </li>
        @endforeach
    </ol>
@endif
