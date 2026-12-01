<x-app-layout title="Notifications">
    <div class="page narrow">
        <div class="page-head">
            <div>
                <h1>Notifications</h1>
                <p>Task assignments, comments, and due-date reminders.</p>
            </div>
            <div class="page-actions">
                @if(auth()->user()->unreadNotifications()->exists())
                    <form method="POST" action="{{ route('notifications.read-all') }}">
                        @csrf
                        <button type="submit" class="btn quiet">Mark all read</button>
                    </form>
                @endif
                <a class="btn" href="{{ route('notifications.settings') }}">Settings</a>
            </div>
        </div>

        @if($notifications->isEmpty())
            <div class="empty">
                <p>No notifications yet</p>
                <p>Task assignments and due-soon reminders will show up here.</p>
            </div>
        @else
            <div class="rows">
                @foreach($notifications as $notification)
                    <div class="row">
                        @if(!$notification->read_at)
                            <span class="swatch" style="background:var(--go);border-radius:50%" role="img" aria-label="Unread"></span>
                        @endif
                        <a class="row-main" style="color:inherit;text-decoration:none" href="{{ route('notifications.open', $notification->id) }}">
                            <b>{{ $notification->data['title'] ?? 'Notification' }}</b>
                            <span>{{ $notification->data['message'] ?? '' }}</span>
                        </a>
                        <span class="row-end">
                            {{ $notification->created_at->diffForHumans() }}
                            @if(!$notification->read_at)
                                <form method="POST" action="{{ route('notifications.read', $notification->id) }}" style="display:inline">
                                    @csrf
                                    <button type="submit" class="link" style="font-size:var(--dot-text-caption-size)">Mark read</button>
                                </form>
                            @endif
                        </span>
                    </div>
                @endforeach
            </div>
            <div style="margin-top:12px">{{ $notifications->links() }}</div>
        @endif
    </div>
</x-app-layout>
