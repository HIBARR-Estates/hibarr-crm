<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `paused_total_seconds`: working time the clock has spent held by hand and since resumed. A contact
     * made after a resume subtracts it from the time since the clock started, so the recorded time to
     * first contact is the time actually used, not the time including the hold.
     */
    public function up(): void
    {
        Schema::table('lead_contact_slas', function (Blueprint $table) {
            $table->unsignedInteger('paused_total_seconds')->default(0)->after('paused_remaining_seconds');
        });
    }

    public function down(): void
    {
        Schema::table('lead_contact_slas', function (Blueprint $table) {
            $table->dropColumn('paused_total_seconds');
        });
    }
};
