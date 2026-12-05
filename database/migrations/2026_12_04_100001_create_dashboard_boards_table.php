<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * "Connect boards" on a dashboard (a navigation leaf with `view_key = dashboard`), like
     * monday.com: the boards it shows, in the order they are stacked on the page. Each row
     * only links two navigation items, the board's own data stays on the board.
     *
     * The dashboard's shared filter (the "Type to filter" text and the People filter) lives in
     * `dashboard_settings`, so everyone who opens the dashboard sees the same saved filter.
     */
    public function up(): void
    {
        Schema::create('dashboard_boards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dashboard_id')->constrained('workspace_navigation_items')->cascadeOnDelete();
            $table->foreignId('board_id')->constrained('workspace_navigation_items')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['dashboard_id', 'board_id']);
            $table->index(['dashboard_id', 'position']);
        });

        Schema::table('workspace_navigation_items', function (Blueprint $table) {
            $table->json('dashboard_settings')->nullable()->after('sub_item_column_width');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('workspace_navigation_items', function (Blueprint $table) {
            $table->dropColumn('dashboard_settings');
        });

        Schema::dropIfExists('dashboard_boards');
    }
};
