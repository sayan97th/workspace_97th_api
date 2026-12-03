<?php

namespace App\Services\Notification;

use App\Concerns\HasCommentThread;
use App\Events\NewNotification;
use App\Jobs\SendEmailJob;
use App\Mail\Notifications\AssignedNotificationEmail;
use App\Mail\Notifications\NotificationEmail;
use App\Models\BoardComment;
use App\Models\BoardItem;
use App\Models\BoardItemComment;
use App\Models\BoardItemCommentMentionsOnly;
use App\Models\BoardItemNotificationMute;
use App\Models\BoardNotificationMute;
use App\Models\Notification;
use App\Models\User;
use App\Models\WorkspaceNavigationItem;
use App\Services\Slack\SlackNotifier;
use App\Support\VisibleBoards;

/**
 * Single entry point for creating and delivering notifications, both in-app
 * and by email. Every trigger (a mention, a reply, a reaction, an assignment)
 * funnels through {@see self::notify()}, so a new trigger point is always a
 * one-line addition rather than duplicated "create row + broadcast + email"
 * logic.
 */
class NotificationService
{
    /**
     * Thread activity a "Notify me only when mentioned" update silences, see
     * {@see BoardItemCommentMentionsOnly}. Mentions and direct "Notify" pings
     * are left out on purpose, they are aimed at the person.
     */
    private const THREAD_ACTIVITY_TYPES = [
        Notification::TYPE_REPLIED_THREAD,
        Notification::TYPE_REPLIED_UPDATE,
        Notification::TYPE_REACTIONS,
    ];

    public function __construct(private readonly SlackNotifier $slack_notifier) {}

    /**
     * Creates a notification for `$recipient`, broadcasts it over the
     * `notifications.{user_id}` private channel, and queues an email for it,
     * each gated by `$recipient`'s own `notification_preferences` for this
     * `$type` (the `_app` and `_email` channel keys). No-ops entirely when
     * `$actor` is notifying themselves, or when `$recipient` has muted `$board`
     * (see {@see BoardNotificationMute}) or the item the notification is about
     * (see {@see BoardItemNotificationMute}), checked ahead of the per-type gate,
     * since muting is meant to silence every notification type for it.
     *
     * While the recipient's quiet hours are active ({@see User::isInQuietHours()})
     * only the in-app notification is created, no email or Slack message goes out.
     *
     * A Slack direct message is sent as a third channel, gated by the recipient's
     * `<type>_slack` preference and by whether they linked their Slack account, see
     * {@see SlackNotifier::deliverNotification()}.
     *
     * `$allow_self` lets the actor be notified of their own action, for an explicit ask such
     * as an automation button pressed to notify the presser. Otherwise self notifications are skipped.
     *
     * `$actor` is nullable to support system-generated notifications (e.g.
     * the websocket test broadcast); those never send email, since there's
     * no one to attribute the email to and they're diagnostic, not activity.
     *
     * `$board_item` links the notification back to the exact row that
     * triggered it (currently only passed for {@see Notification::TYPE_ASSIGNED}),
     * so its email can render the item/table/view/workspace breadcrumb — see
     * {@see AssignedNotificationEmail}.
     *
     * `$comment` is the comment that triggered it, when there is one. The
     * notification keeps a reference to it so the bell can reply to that thread
     * inline, and an item comment also ties the notification to its item, which
     * is what muting an item silences.
     *
     * Like a monday.com notification the row is self-contained: it stores its
     * target and a snapshot of the message preview and the item and board names
     * (see {@see Notification::snapshotAttributes()}), so the bell never has to
     * join comments to render it. Editing or deleting the comment refreshes or
     * clears the preview, see {@see HasCommentThread}.
     *
     * `$message` is text written for the notification itself, an automation's
     * "notify" message. The bell shows it under "Automations" instead of the
     * sentence, while email and Slack keep using `$action_label` and
     * `$action_target`.
     */
    public function notify(
        User $recipient,
        ?User $actor,
        string $type,
        ?WorkspaceNavigationItem $board,
        string $action_label,
        string $action_target,
        ?string $link,
        ?BoardItem $board_item = null,
        BoardItemComment|BoardComment|null $comment = null,
        bool $allow_self = false,
        ?string $message = null,
    ): ?Notification {
        if (! $allow_self && $actor !== null && $recipient->id === $actor->id) {
            return null;
        }

        if ($board !== null && BoardNotificationMute::where('user_id', $recipient->id)->where('board_id', $board->id)->exists()) {
            return null;
        }

        $board_item ??= $comment instanceof BoardItemComment ? $comment->item : null;

        if (! $this->canReach($recipient, $board, $board_item, $comment)) {
            return null;
        }

        if ($board_item !== null && BoardItemNotificationMute::where('user_id', $recipient->id)->where('board_item_id', $board_item->id)->exists()) {
            return null;
        }

        // "Notify me only when mentioned" on the update: its replies and reactions stay quiet, mentions still reach.
        if ($comment !== null && in_array($type, self::THREAD_ACTIVITY_TYPES, true) && $comment->isMentionsOnlyFor($recipient->id)) {
            return null;
        }

        $preferences = $recipient->notification_preferences ?? [];
        if (($preferences["{$type}_app"] ?? true) === false) {
            return null;
        }

        // An update an automation posted reaches people as "Automations", the way monday credits it.
        $sender_type = $comment?->isFromAutomations() ? Notification::SENDER_AUTOMATIONS : Notification::senderTypeOf($type);
        $sender_name = $sender_type === Notification::SENDER_AUTOMATIONS ? 'Automations' : ($actor?->full_name ?? __('Deleted user'));

        $notification = Notification::create([
            'user_id' => $recipient->id,
            'actor_id' => $actor?->id,
            'sender_type' => $sender_type,
            'type' => $type,
            'title' => Notification::titleFor($sender_name, $action_label, $action_target),
            'board_id' => $board?->id,
            'board_item_id' => $board_item?->id,
            'comment_id' => $comment?->id,
            'comment_kind' => match (true) {
                $comment instanceof BoardItemComment => 'item',
                $comment instanceof BoardComment => 'board',
                default => null,
            },
            'action_label' => $action_label,
            'action_target' => $action_target,
            'link' => $link,
            ...Notification::snapshotAttributes($board, $board_item, $comment, $message),
        ]);

        $notification->load(['actor', 'board']);

        broadcast(new NewNotification($notification));

        // Do Not Disturb keeps the notification in the bell, but stops every
        // channel that would interrupt the recipient (email, Slack, and the
        // toast/desktop push the websocket payload's `is_silenced` flag gates).
        if ($recipient->isInQuietHours()) {
            return $notification;
        }

        if ($actor !== null && ($preferences["{$type}_email"] ?? true) !== false) {
            $notification->load(['boardItem.group.boardView', 'boardItem.board.workspace']);

            $mailable = $type === Notification::TYPE_ASSIGNED && $notification->boardItem !== null
                ? new AssignedNotificationEmail($notification)
                : new NotificationEmail($notification);

            SendEmailJob::dispatch($mailable, $recipient->email);
        }

        $this->slack_notifier->deliverNotification($notification, $recipient);

        return $notification;
    }

    /**
     * Whether a notification about this board may reach `$recipient` at all. Like monday.com, a
     * private board is completely private: someone who was not added to it never hears about it,
     * not in the bell, by email, on Slack or as a toast, even when they were assigned or
     * `@mentioned` by mistake. Disabled accounts never receive anything either.
     *
     * The board is taken from the item or the comment when the caller did not pass it, so no
     * trigger can skip this check by leaving `$board` out.
     */
    private function canReach(User $recipient, ?WorkspaceNavigationItem $board, ?BoardItem $board_item, BoardItemComment|BoardComment|null $comment): bool
    {
        if ($recipient->is_active === false) {
            return false;
        }

        $board ??= $board_item?->board ?? ($comment instanceof BoardComment ? $comment->board : null);

        return $board === null || VisibleBoards::canView($recipient, $board);
    }

    /**
     * Brings back every snoozed notification whose time has come: clears the
     * snooze, flags it unread again and broadcasts it like a fresh one, so an
     * open bell shows it right away. Run every minute by
     * `notifications:wake-snoozed` (see routes/console.php). It keeps its
     * original `created_at`, so after a reload it sits where it always did in
     * the list, only the live push and the unread dot resurface it.
     */
    public function wakeSnoozed(): int
    {
        $due = Notification::query()
            ->whereNull('dismissed_at')
            ->whereNotNull('snoozed_until')
            ->where('snoozed_until', '<=', now())
            ->tap(fn ($query) => VisibleBoards::notificationsOnVisibleBoards($query))
            ->with(['actor', 'board', 'user'])
            ->get();

        foreach ($due as $notification) {
            $notification->update(['snoozed_until' => null, 'is_read' => false, 'read_at' => null]);

            broadcast(new NewNotification($notification));
        }

        return $due->count();
    }
}
