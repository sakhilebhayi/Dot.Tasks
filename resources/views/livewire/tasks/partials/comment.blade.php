<div @class(['comment', 'is-reply' => $reply, 'is-note' => $comment->internal]) wire:key="comment-{{ $comment->id }}">
    <div class="comment-who">
        <b>{{ $comment->authorName() }}</b>
        <span>{{ $comment->created_at->diffForHumans() }}</span>
        @if($comment->internal)<span class="chip wait">Internal</span>@endif
    </div>
    @if($comment->isRemoved())
        <p style="color:var(--muted)"><i>{{ \App\Models\TaskComment::REMOVED }}</i></p>
    @else
        <p>{!! $this->mentions->render($comment->body) !!}</p>
    @endif
    <div class="comment-acts">
        @can('comment', $task)
            <button type="button" class="link" wire:click="replyTo({{ $comment->id }})">Reply</button>
        @endcan
        @if(! $comment->isRemoved() && (auth()->user()->can('delete', $task) || ($comment->user_id === auth()->id() && auth()->user()->can('comment', $task))))
            <button type="button" class="link" wire:click="deleteComment({{ $comment->id }})" wire:confirm="Delete this comment? Replies from others stay.">Delete</button>
        @endif
    </div>
</div>
