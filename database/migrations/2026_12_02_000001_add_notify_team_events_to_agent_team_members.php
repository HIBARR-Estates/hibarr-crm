<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('agent_team_members') && ! Schema::hasColumn('agent_team_members', 'notify_team_events')) {
            Schema::table('agent_team_members', function (Blueprint $table) {
                // Team leads opt in to hear about members' new leads and SLA breaches (off by default).
                $table->boolean('notify_team_events')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('agent_team_members', 'notify_team_events')) {
            Schema::table('agent_team_members', function (Blueprint $table) {
                $table->dropColumn('notify_team_events');
            });
        }
    }
};
