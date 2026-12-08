<?php

namespace App\Services\Board;

use App\Models\BoardColumn;
use App\Models\BoardItem;
use App\Models\BoardItemTimeSession;
use App\Models\BoardItemValue;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The one place a Time Tracking cell's time is written, so the cell and its Time Tracking Log
 * never disagree. The cell value keeps its `{seconds, running_since}` shape, and `seconds` is
 * always the sum of the cell's {@see BoardItemTimeSession} rows:
 *
 * - Play starts the timer (server clock), Stop turns the running stretch into a `timer` session.
 * - "Add session manually", editing and deleting a session, and Clear change the sessions and
 *   then recount `seconds`.
 *
 * Every write locks the cell's value row first, so two people pressing Stop at once, or a stop
 * landing while someone edits the log, cannot count the same time twice.
 */
class TimeTrackingSessionService
{
    /** Longest single session someone can type in or edit to, a guard against a wrong date. */
    public const MAX_MANUAL_SECONDS = 86400;

    /** Clock drift allowed between the browser and the server before a session counts as future. */
    private const FUTURE_GRACE_SECONDS = 60;

    /**
     * The value {@see BoardItemValueService::sync()} should store when a client (the cell's Play
     * button, an automation, the bulk editor) writes a Time Tracking value, with the value it
     * replaces, read under the lock. The client's own `seconds` is never trusted, the server
     * recounts it from the sessions:
     *
     * - `action: start` (or not running to running) starts the timer now, for `$actor`,
     * - `action: stop` (or running to not running) closes the running stretch as a session,
     * - a Play or Stop that finds the timer already in that state changes nothing, so a second
     *   tab or a retried request never counts the same time twice,
     * - null, or 0 while stopped, clears every session (the cell's Clear),
     * - a larger total while stopped (copying a value from another cell) adds the difference.
     *
     * @return array{0: mixed, 1: array<string, mixed>|null}
     */
    public function resolveWrite(BoardItem $board_item, BoardColumn $column, mixed $new_value, ?User $actor): array
    {
        return $this->locked($board_item, $column, function (BoardItemValue $row) use ($board_item, $column, $new_value, $actor) {
            $old_value = $row->value;
            $current = $this->normalize($old_value);
            $incoming = is_array($new_value) ? $new_value : null;
            $action = $incoming['action'] ?? null;
            $incoming_running = $action === 'start' || ($action === null && $incoming !== null && ! empty($incoming['running_since']));

            if ($incoming === null) {
                $this->sessionsQuery($board_item, $column)->delete();

                return [$old_value, $this->writeTotal($row, $board_item, $column, null, null, true)];
            }

            if ($incoming_running) {
                // Already running: keep the first start, never restart (two tabs pressing Play).
                $running_since = $current['running_since'] ?? Carbon::now()->toIso8601String();
                $running_user_id = $current['running_since'] !== null ? $current['running_user_id'] : $actor?->id;

                return [$old_value, $this->writeTotal($row, $board_item, $column, $running_since, $running_user_id)];
            }

            if ($current['running_since'] !== null) {
                $this->closeRunningStretch($board_item, $column, $current, $actor);

                return [$old_value, $this->writeTotal($row, $board_item, $column, null, null)];
            }

            if ($action === 'stop') {
                return [$old_value, $this->writeTotal($row, $board_item, $column, null, null)];
            }

            $incoming_seconds = max(0, (int) ($incoming['seconds'] ?? 0));
            $total = $this->sumSeconds($board_item, $column);
            if ($incoming_seconds === 0) {
                $this->sessionsQuery($board_item, $column)->delete();
            } elseif ($incoming_seconds > $total) {
                $ended_at = Carbon::now();
                $this->createSession($board_item, $column, [
                    'user_id' => $actor?->id,
                    'started_at' => $ended_at->copy()->subSeconds($incoming_seconds - $total),
                    'ended_at' => $ended_at,
                    'source' => BoardItemTimeSession::SOURCE_TIMER,
                    'created_by_id' => $actor?->id,
                ]);
            }

            return [$old_value, $this->writeTotal($row, $board_item, $column, null, null)];
        });
    }

    /**
     * Brings the log and the total back in line when the value was written some other way
     * (spreadsheet import, item duplication, undoing an automation): time the log does not know
     * about becomes one session ending when the value was written, and a total lower than the
     * log is recounted from it.
     *
     * @return array<string, mixed> the cell's value
     */
    public function reconcile(BoardItem $board_item, BoardColumn $column): array
    {
        $stored = BoardItemValue::where('item_id', $board_item->id)->where('column_id', $column->id)->first();
        if ($stored === null) {
            return $this->publicValue($this->normalize(null));
        }

        $stored_seconds = $this->normalize($stored->value)['seconds'];
        if ($stored_seconds === $this->sumSeconds($board_item, $column)) {
            return $this->publicValue($this->normalize($stored->value));
        }

        return $this->locked($board_item, $column, function (BoardItemValue $row) use ($board_item, $column) {
            $current = $this->normalize($row->value);
            $gap = $current['seconds'] - $this->sumSeconds($board_item, $column);
            if ($gap > 0) {
                $ended_at = $row->updated_at?->copy() ?? Carbon::now();
                $this->createSession($board_item, $column, [
                    'user_id' => null,
                    'started_at' => $ended_at->copy()->subSeconds($gap),
                    'ended_at' => $ended_at,
                    'source' => BoardItemTimeSession::SOURCE_TIMER,
                ]);
            }

            return $this->publicValue($this->normalize($this->keepRunning($row, $board_item, $column)));
        });
    }

    /**
     * The cell's sessions, newest first, with their person.
     *
     * @return Collection<int, BoardItemTimeSession>
     */
    public function sessions(BoardItem $board_item, BoardColumn $column): Collection
    {
        return $this->sessionsQuery($board_item, $column)
            ->with('user')
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * The cell's current value, `{seconds: 0, running_since: null}` when it was never written.
     *
     * @return array<string, mixed>
     */
    public function currentValue(BoardItem $board_item, BoardColumn $column): array
    {
        $value = BoardItemValue::where('item_id', $board_item->id)->where('column_id', $column->id)->value('value');
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return $this->publicValue($this->normalize($value));
    }

    /**
     * "Add session manually". A repeated submit with the same `$client_request_id` returns the
     * session the first one made instead of adding it twice.
     *
     * @return array{session: BoardItemTimeSession, value: array<string, mixed>, created: bool}
     */
    public function addManual(BoardItem $board_item, BoardColumn $column, User $owner, Carbon $started_at, Carbon $ended_at, User $actor, ?string $client_request_id): array
    {
        return $this->locked($board_item, $column, function (BoardItemValue $row) use ($board_item, $column, $owner, $started_at, $ended_at, $actor, $client_request_id) {
            if ($client_request_id !== null) {
                $existing = $this->sessionsQuery($board_item, $column)->where('client_request_id', $client_request_id)->first();
                if ($existing !== null) {
                    return ['session' => $existing, 'value' => $this->publicValue($this->normalize($row->value)), 'created' => false];
                }
            }

            $this->ensureValidRange($board_item, $column, $row, $owner->id, $started_at, $ended_at);

            $session = $this->createSession($board_item, $column, [
                'user_id' => $owner->id,
                'started_at' => $started_at,
                'ended_at' => $ended_at,
                'source' => BoardItemTimeSession::SOURCE_MANUAL,
                'created_by_id' => $actor->id,
                'client_request_id' => $client_request_id,
            ]);
            $value = $this->keepRunning($row, $board_item, $column);

            return ['session' => $session, 'value' => $value, 'created' => true];
        });
    }

    /**
     * Changes a session's start and end, recounting its duration and the cell's total. The
     * session is marked as edited, the log shows it in red.
     *
     * @return array<string, mixed> the cell's new value
     */
    public function update(BoardItemTimeSession $session, BoardItem $board_item, BoardColumn $column, Carbon $started_at, Carbon $ended_at, User $actor): array
    {
        return $this->locked($board_item, $column, function (BoardItemValue $row) use ($session, $board_item, $column, $started_at, $ended_at, $actor) {
            // Deleted or cleared by someone else since the log was opened.
            $session = $this->sessionsQuery($board_item, $column)->lockForUpdate()->find($session->id);
            if ($session === null) {
                throw ValidationException::withMessages(['session' => 'This session was already removed.']);
            }

            $this->ensureValidRange($board_item, $column, $row, $session->user_id, $started_at, $ended_at, $session->id);

            if (! $session->started_at->equalTo($started_at) || ! $session->ended_at->equalTo($ended_at)) {
                $session->fill([
                    'started_at' => $started_at,
                    'ended_at' => $ended_at,
                    'duration_seconds' => $started_at->diffInSeconds($ended_at, true),
                    'edited_at' => Carbon::now(),
                    'edited_by_id' => $actor->id,
                ])->save();
            }

            return $this->keepRunning($row, $board_item, $column);
        });
    }

    /**
     * Removes one session, the others stay as they are.
     *
     * @return array<string, mixed> the cell's new value
     */
    public function delete(BoardItemTimeSession $session, BoardItem $board_item, BoardColumn $column): array
    {
        return $this->locked($board_item, $column, function (BoardItemValue $row) use ($session, $board_item, $column) {
            $this->sessionsQuery($board_item, $column)->whereKey($session->id)->delete();

            return $this->keepRunning($row, $board_item, $column);
        });
    }

    /**
     * The log's "Clear": removes every session and stops a running timer without counting it.
     *
     * @return array<string, mixed> the cell's new value
     */
    public function clear(BoardItem $board_item, BoardColumn $column): array
    {
        return $this->locked($board_item, $column, function (BoardItemValue $row) use ($board_item, $column) {
            $this->sessionsQuery($board_item, $column)->delete();

            return $this->writeTotal($row, $board_item, $column, null, null);
        });
    }

    /**
     * Runs `$callback` in a transaction holding the cell's value row locked.
     *
     * @template T
     *
     * @param  callable(BoardItemValue): T  $callback
     * @return T
     */
    private function locked(BoardItem $board_item, BoardColumn $column, callable $callback): mixed
    {
        // Created outside the transaction, a unique key race must not abort it.
        BoardItemValue::createOrFirst(['item_id' => $board_item->id, 'column_id' => $column->id], ['value' => null]);

        return DB::transaction(function () use ($board_item, $column, $callback) {
            $row = BoardItemValue::where('item_id', $board_item->id)->where('column_id', $column->id)->lockForUpdate()->firstOrFail();

            return $callback($row);
        });
    }

    /**
     * End after start, not in the future, at most a day, and no overlap with the same person's
     * other sessions or running timer on this cell (that would count the same time twice).
     */
    private function ensureValidRange(BoardItem $board_item, BoardColumn $column, BoardItemValue $row, ?int $user_id, Carbon $started_at, Carbon $ended_at, ?int $ignore_session_id = null): void
    {
        if ($ended_at->lessThanOrEqualTo($started_at)) {
            throw ValidationException::withMessages(['ended_at' => 'The end time must be later than the start time.']);
        }

        if ($ended_at->greaterThan(Carbon::now()->addSeconds(self::FUTURE_GRACE_SECONDS))) {
            throw ValidationException::withMessages(['ended_at' => 'Sessions cannot end in the future.']);
        }

        if ($started_at->diffInSeconds($ended_at, true) > self::MAX_MANUAL_SECONDS) {
            throw ValidationException::withMessages(['ended_at' => 'A session cannot be longer than 24 hours.']);
        }

        if ($user_id === null) {
            return;
        }

        $overlaps = $this->sessionsQuery($board_item, $column)
            ->where('user_id', $user_id)
            ->when($ignore_session_id !== null, fn ($query) => $query->whereKeyNot($ignore_session_id))
            ->where('started_at', '<', $ended_at)
            ->where('ended_at', '>', $started_at)
            ->exists();
        if ($overlaps) {
            throw ValidationException::withMessages(['started_at' => 'This session overlaps another session of the same person.']);
        }

        $current = $this->normalize($row->value);
        if ($current['running_since'] !== null && $current['running_user_id'] === $user_id && $ended_at->greaterThan(Carbon::parse($current['running_since']))) {
            throw ValidationException::withMessages(['started_at' => 'This session overlaps the running timer.']);
        }
    }

    /**
     * Turns the running stretch into a session for whoever started it (the one stopping it when
     * that is unknown). Under a second counts as nothing.
     *
     * @param  array{seconds: int, running_since: string|null, running_user_id: int|null}  $current
     */
    private function closeRunningStretch(BoardItem $board_item, BoardColumn $column, array $current, ?User $actor): void
    {
        $started_at = Carbon::parse((string) $current['running_since']);
        $ended_at = Carbon::now();
        if ($ended_at->diffInSeconds($started_at, true) < 1 || $ended_at->lessThanOrEqualTo($started_at)) {
            return;
        }

        $this->createSession($board_item, $column, [
            'user_id' => $current['running_user_id'] ?? $actor?->id,
            'started_at' => $started_at,
            'ended_at' => $ended_at,
            'source' => BoardItemTimeSession::SOURCE_TIMER,
            'created_by_id' => $actor?->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createSession(BoardItem $board_item, BoardColumn $column, array $attributes): BoardItemTimeSession
    {
        $attributes['duration_seconds'] = (int) $attributes['started_at']->diffInSeconds($attributes['ended_at'], true);

        return BoardItemTimeSession::create([
            'item_id' => $board_item->id,
            'column_id' => $column->id,
            ...$attributes,
        ]);
    }

    /**
     * Recounts the total and keeps the timer state as it is.
     *
     * @return array<string, mixed>
     */
    private function keepRunning(BoardItemValue $row, BoardItem $board_item, BoardColumn $column): array
    {
        $current = $this->normalize($row->value);

        return $this->writeTotal($row, $board_item, $column, $current['running_since'], $current['running_user_id']);
    }

    /**
     * Stores the recounted value on the locked row and returns it, or null with `$as_null`.
     *
     * @return array<string, mixed>|null
     */
    private function writeTotal(BoardItemValue $row, BoardItem $board_item, BoardColumn $column, ?string $running_since, ?int $running_user_id, bool $as_null = false): ?array
    {
        $value = null;
        if (! $as_null) {
            $value = ['seconds' => $this->sumSeconds($board_item, $column), 'running_since' => $running_since];
            if ($running_since !== null && $running_user_id !== null) {
                $value['running_user_id'] = $running_user_id;
            }
        }

        $row->value = $value;
        $row->save();

        return $value;
    }

    private function sumSeconds(BoardItem $board_item, BoardColumn $column): int
    {
        return (int) $this->sessionsQuery($board_item, $column)->sum('duration_seconds');
    }

    /**
     * @return Builder<BoardItemTimeSession>
     */
    private function sessionsQuery(BoardItem $board_item, BoardColumn $column)
    {
        return BoardItemTimeSession::query()->where('item_id', $board_item->id)->where('column_id', $column->id);
    }

    /**
     * @return array{seconds: int, running_since: string|null, running_user_id: int|null}
     */
    private function normalize(mixed $value): array
    {
        $value = is_array($value) ? $value : [];

        return [
            'seconds' => max(0, (int) ($value['seconds'] ?? 0)),
            'running_since' => ! empty($value['running_since']) ? (string) $value['running_since'] : null,
            'running_user_id' => isset($value['running_user_id']) ? (int) $value['running_user_id'] : null,
        ];
    }

    /**
     * @param  array{seconds: int, running_since: string|null, running_user_id: int|null}  $value
     * @return array<string, mixed>
     */
    private function publicValue(array $value): array
    {
        return $value['running_since'] === null
            ? ['seconds' => $value['seconds'], 'running_since' => null]
            : $value;
    }
}
