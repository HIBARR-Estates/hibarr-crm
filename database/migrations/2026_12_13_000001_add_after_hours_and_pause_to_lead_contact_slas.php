<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `after_hours`: set when the entry arrived outside the channel's contact window and the channel
     * has an after-hours rule. Holds `start_time` (the rule's time of day, or null) and `starts_at`
     * (the first moment the clock may run, worked out when the clock opened). `first_contact_seconds`
     * already holds the time that applies to this lead, the after-hours one when there is one.
     *
     * `paused_*`: a person stopped the clock by hand. It keeps the working time that was left, so
     * resuming puts the deadline that far ahead of the moment it resumes.
     */
    public function up(): void
    {
        Schema::table('lead_contact_slas', function (Blueprint $table) {
            $table->json('after_hours')->nullable()->after('window');
            $table->timestamp('paused_at')->nullable()->after('breached_at');
            $table->unsignedInteger('paused_by_user_id')->nullable()->after('paused_at');
            $table->string('pause_reason', 500)->nullable()->after('paused_by_user_id');
            $table->unsignedInteger('paused_remaining_seconds')->nullable()->after('pause_reason');
        });
    }

    public function down(): void
    {
        Schema::table('lead_contact_slas', function (Blueprint $table) {
            $table->dropColumn(['after_hours', 'paused_at', 'paused_by_user_id', 'pause_reason', 'paused_remaining_seconds']);
        });
    }
};
