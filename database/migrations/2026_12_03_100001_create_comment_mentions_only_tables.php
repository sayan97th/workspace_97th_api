<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Notify me only when mentioned" on an update, per user, for item updates
 * and board discussion updates alike. A row silences replies and reactions
 * on that update's thread for its user, a mention still gets through.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('board_item_comment_mentions_only', function (Blueprint $table) {
            $table->id();
            $table->foreignId('comment_id')->constrained('board_item_comments')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['comment_id', 'user_id']);
        });

        Schema::create('board_comment_mentions_only', function (Blueprint $table) {
            $table->id();
            $table->foreignId('comment_id')->constrained('board_comments')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['comment_id', 'user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('board_comment_mentions_only');
        Schema::dropIfExists('board_item_comment_mentions_only');
    }
};
