<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which service created the meeting's video link ('zoom' when OL created it
 * through the organizer's connected Zoom account; null for pasted or imported
 * links). Routes later saves and cancellation (HIB-2168).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('lead_follow_up', 'meeting_provider')) {
            return;
        }

        Schema::table('lead_follow_up', function (Blueprint $table) {
            $table->string('meeting_provider', 32)->nullable()->after('meeting_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('lead_follow_up', 'meeting_provider')) {
            return;
        }

        Schema::table('lead_follow_up', function (Blueprint $table) {
            $table->dropColumn('meeting_provider');
        });
    }
};
