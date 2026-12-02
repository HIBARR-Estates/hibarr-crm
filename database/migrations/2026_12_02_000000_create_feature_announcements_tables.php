<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What's New: one row per user-facing feature announcement (global, not per
 * company; features ship to everyone) and one row per user the first time they
 * open an announcement or start its tour. Copy is not stored here; it lives in
 * resources/lang/{eng,de,tr,ru}/whats_new.php under entries.<slug>.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feature_announcements', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 100)->unique();
            $table->string('category', 40)->default('general');
            $table->string('kind', 20)->default('new');
            $table->string('tour_id', 100)->nullable();
            $table->string('target_url')->nullable();
            $table->string('feature_flag', 100)->nullable();
            $table->string('permission', 100)->nullable();
            $table->string('audience', 20)->default('staff');
            $table->string('nav_key', 60)->nullable();
            $table->date('nav_badge_until')->nullable();
            $table->unsignedSmallInteger('new_for_days')->nullable();
            $table->unsignedTinyInteger('guide_steps')->default(0);
            $table->boolean('is_highlighted')->default(false);
            $table->timestamp('published_at')->index();
            $table->timestamps();
        });

        Schema::create('user_feature_announcements', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->unsignedBigInteger('feature_announcement_id');
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('tour_started_at')->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('feature_announcement_id')->references('id')->on('feature_announcements')->onDelete('cascade');
            $table->unique(['user_id', 'feature_announcement_id'], 'user_feature_announcement_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_feature_announcements');
        Schema::dropIfExists('feature_announcements');
    }
};
