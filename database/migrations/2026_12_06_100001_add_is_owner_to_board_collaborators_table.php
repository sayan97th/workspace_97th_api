<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard permissions, like monday.com: a person added to a dashboard can be made one of
 * its owners (the crown in "Invite team members & guests"), which lets them edit the
 * dashboard and manage who has access to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('board_collaborators', function (Blueprint $table) {
            $table->boolean('is_owner')->default(false)->after('invited_by');
        });
    }

    public function down(): void
    {
        Schema::table('board_collaborators', function (Blueprint $table) {
            $table->dropColumn('is_owner');
        });
    }
};
