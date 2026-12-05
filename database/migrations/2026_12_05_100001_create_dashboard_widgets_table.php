<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dashboard widgets, like monday.com's "Add widget": the cards a dashboard (a navigation
     * leaf with `view_key = dashboard`) lays out on its grid. A widget never stores board data,
     * it reads the dashboard's connected boards; `settings` keeps only how it reads them
     * (chart type, columns, which boards) and `layout` keeps where it sits on the 12 column grid.
     */
    public function up(): void
    {
        Schema::create('dashboard_widgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dashboard_id')->constrained('workspace_navigation_items')->cascadeOnDelete();
            $table->string('kind', 40);
            $table->string('title', 120);
            $table->json('layout');
            $table->json('settings')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('dashboard_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dashboard_widgets');
    }
};
