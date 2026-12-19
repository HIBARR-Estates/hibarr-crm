<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per CRM meeting the CRM has asked OL to create a Zoom meeting for
 * (HIB-2168). Recorded before the OL call and kept apart from the follow-up
 * row, so the duty to remove that Zoom meeting survives the row being
 * deleted, its link being replaced, or a race with the sync job. Cleared once
 * OL confirms the delete.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('zoom_meeting_obligations')) {
            return;
        }

        Schema::create('zoom_meeting_obligations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('follow_up_id')->unique();
            $table->unsignedBigInteger('organizer_user_id');
            $table->timestamp('requested_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zoom_meeting_obligations');
    }
};
