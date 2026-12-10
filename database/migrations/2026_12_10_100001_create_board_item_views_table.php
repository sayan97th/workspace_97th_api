<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The views a board adds to its item drawer with "Add view" (Item Card,
 * Item description, File gallery, ...), next to the built in Updates,
 * Activity Log and Files tabs. Shared by every item of the board, like
 * monday.com's item views.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('board_item_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('board_id')->constrained('workspace_navigation_items')->cascadeOnDelete();
            $table->string('kind', 40);
            $table->string('label', 80);
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['board_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('board_item_views');
    }
};
