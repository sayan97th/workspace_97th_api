<?php

namespace App\Events;

use App\Services\Feed\FeedUnreadCounter;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The viewer's Update Feed (Inbox) unread count changed, see
 * {@see FeedUnreadCounter::broadcastTo()}. Delivered on the same private
 * `feed.{user_id}` channel as {@see NewFeedUpdate}, so every open tab and
 * device sets its red bubble to the server's number at once, the monday.com
 * behavior where clearing the inbox clears the bubble everywhere.
 *
 * Sent right away rather than through the queue: the bubble must follow the
 * click that changed it, a busy or stopped queue worker must not delay it.
 */
class FeedUnreadCountChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public int $user_id,
        public int $unread_count,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('feed.'.$this->user_id)];
    }

    public function broadcastAs(): string
    {
        return 'feed_unread_count';
    }

    /**
     * @return array{unread_count: int}
     */
    public function broadcastWith(): array
    {
        return ['unread_count' => $this->unread_count];
    }
}
