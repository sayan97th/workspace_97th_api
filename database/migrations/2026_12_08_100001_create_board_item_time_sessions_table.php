<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Time Tracking Log, like monday.com: every stretch of time a Time Tracking cell counted is its own
 * record, so people can review, add, edit and delete single sessions. The cell value keeps its
 * `{seconds, running_since}` shape (filters, formulas, exports and automations read it), with
 * `seconds` always equal to the sum of the cell's sessions.
 *
 * Cells tracked before this table existed get one session each, ending when the cell was last
 * written, so their totals stay the same and still match the log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('board_item_time_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('item_id');
            $table->foreignId('column_id')->constrained('board_columns')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ended_at');
            $table->unsignedInteger('duration_seconds');
            // `timer` (Play/Stop) or `manual` ("Add session manually").
            $table->string('source', 16)->default('timer');
            // Set once anyone changes the session's times, the log shows it in red like monday.com.
            $table->timestamp('edited_at')->nullable();
            $table->foreignId('edited_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            // Idempotency key sent with "Add session manually", a repeated submit returns the first session.
            $table->string('client_request_id', 64)->nullable();
            $table->timestamps();

            $table->foreign('item_id')->references('id')->on('board_items')->cascadeOnDelete();
            $table->index(['item_id', 'column_id', 'started_at']);
            $table->unique(['item_id', 'column_id', 'client_request_id'], 'board_item_time_sessions_request_unique');
        });

        $this->backfillTrackedCells();
    }

    public function down(): void
    {
        Schema::dropIfExists('board_item_time_sessions');
    }

    private function backfillTrackedCells(): void
    {
        DB::table('board_item_values')
            ->join('board_columns', 'board_columns.id', '=', 'board_item_values.column_id')
            ->where('board_columns.type', 'time_tracking')
            ->select(['board_item_values.id', 'board_item_values.item_id', 'board_item_values.column_id', 'board_item_values.value', 'board_item_values.updated_at'])
            ->orderBy('board_item_values.id')
            ->chunk(500, function ($rows) {
                $now = Carbon::now();
                $inserts = [];

                foreach ($rows as $row) {
                    $value = json_decode((string) $row->value, true);
                    $seconds = is_array($value) ? (int) ($value['seconds'] ?? 0) : 0;
                    if ($seconds <= 0) {
                        continue;
                    }

                    $ended_at = $row->updated_at ? Carbon::parse($row->updated_at) : $now->copy();
                    $inserts[] = [
                        'item_id' => $row->item_id,
                        'column_id' => $row->column_id,
                        'user_id' => null,
                        'started_at' => $ended_at->copy()->subSeconds($seconds),
                        'ended_at' => $ended_at,
                        'duration_seconds' => $seconds,
                        'source' => 'timer',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($inserts !== []) {
                    DB::table('board_item_time_sessions')->insert($inserts);
                }
            });
    }
};
