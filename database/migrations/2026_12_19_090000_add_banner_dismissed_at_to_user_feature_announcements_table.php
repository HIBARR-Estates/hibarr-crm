<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What's New banner: when a user closed the top-of-page banner for an entry.
 * Closing the banner is not reading the entry, so it is stored apart from
 * opened_at and the entry stays "new" in the sidebar count and on the page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_feature_announcements', function (Blueprint $table) {
            $table->timestamp('banner_dismissed_at')->nullable()->after('tour_started_at');
        });
    }

    public function down(): void
    {
        Schema::table('user_feature_announcements', function (Blueprint $table) {
            $table->dropColumn('banner_dismissed_at');
        });
    }
};
