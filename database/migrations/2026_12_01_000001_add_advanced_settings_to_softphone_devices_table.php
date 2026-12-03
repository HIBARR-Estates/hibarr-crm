<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('softphone_devices', 'advanced_settings')) {
            return;
        }

        Schema::table('softphone_devices', function (Blueprint $table) {
            // Per-line SIP overrides (custom headers, identity, dial rules…);
            // see App\Support\SipAdvancedSettings. Null = provider defaults.
            $table->json('advanced_settings')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('softphone_devices', 'advanced_settings')) {
            return;
        }

        Schema::table('softphone_devices', function (Blueprint $table) {
            $table->dropColumn('advanced_settings');
        });
    }
};
