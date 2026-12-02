<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Saved views shared with "team" always meant everyone in the company. That is
 * now called 'global'; 'team' is reserved for sharing with the viewer's agent
 * team. Existing shares are renamed so nothing narrows. Must ship with the
 * code that understands both values.
 */
return new class extends Migration
{
    private const TABLES = ['lead_saved_views', 'task_saved_views', 'meeting_saved_views', 'project_saved_views'];

    private const TEAM_TABLES = ['lead_saved_views', 'task_saved_views', 'meeting_saved_views', 'project_saved_views'];

    public function up(): void
    {
        foreach (self::TEAM_TABLES as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'team_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->unsignedBigInteger('team_id')->nullable()->index();
                });
            }
        }

        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->where('visibility', 'team')->update(['visibility' => 'global']);
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table)) {
                // Team-scoped views have no equivalent before this change; they become private to their owner.
                if (Schema::hasColumn($table, 'team_id')) {
                    DB::table($table)->where('visibility', 'team')->update(['visibility' => 'private']);
                }
                DB::table($table)->where('visibility', 'global')->update(['visibility' => 'team']);
            }
        }

        foreach (self::TEAM_TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'team_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('team_id');
                });
            }
        }
    }
};
