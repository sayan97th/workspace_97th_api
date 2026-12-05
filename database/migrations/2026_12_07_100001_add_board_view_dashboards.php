<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dashboard tabs on a board ("+ > Dashboard" in the board views menu, like monday.com).
     * A widget now belongs either to a dashboard leaf (`dashboard_id`) or to a board's
     * Dashboard tab (`board_view_id`). The tab keeps its saved filter and the "widgets seeded"
     * flag in `board_views.dashboard_config`, the way a dashboard leaf uses `dashboard_settings`.
     */
    public function up(): void
    {
        Schema::table('dashboard_widgets', function (Blueprint $table) {
            $table->unsignedBigInteger('dashboard_id')->nullable()->change();
            $table->unsignedBigInteger('board_view_id')->nullable()->after('dashboard_id');

            $table->foreign('board_view_id')->references('id')->on('board_views')->cascadeOnDelete();
            $table->index('board_view_id');
        });

        Schema::table('board_views', function (Blueprint $table) {
            $table->json('dashboard_config')->nullable()->after('gantt_config');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('board_views', function (Blueprint $table) {
            $table->dropColumn('dashboard_config');
        });

        Schema::table('dashboard_widgets', function (Blueprint $table) {
            $table->dropForeign(['board_view_id']);
            $table->dropIndex(['board_view_id']);
            $table->dropColumn('board_view_id');
        });
    }
};
