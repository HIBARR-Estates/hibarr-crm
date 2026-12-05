<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deal_automations', function (Blueprint $table) {
            // Free-text label the automations list filters by, beyond
            // active/paused (e.g. "Meta", "Onboarding"). NULL = uncategorised,
            // so every existing automation is untouched.
            $table->string('category', 100)->nullable()->after('name');
            $table->index('category');
        });
    }

    public function down(): void
    {
        Schema::table('deal_automations', function (Blueprint $table) {
            $table->dropIndex(['category']);
            $table->dropColumn('category');
        });
    }
};
