<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Telnyx lines saved before the registry pointed at the SIP-over-WebSocket
     * endpoint still store the old `rtc.telnyx.com` address, which does not
     * carry SIP. Only that exact old default is moved; a custom endpoint stays.
     */
    public function up(): void
    {
        if (! Schema::hasTable('softphone_devices') || ! Schema::hasColumn('softphone_devices', 'provider')) {
            return;
        }

        DB::table('softphone_devices')
            ->where('provider', 'telnyx')
            ->where('wss_url', 'wss://rtc.telnyx.com')
            ->update(['wss_url' => 'wss://sip.telnyx.com:443']);
    }

    public function down(): void
    {
        // Not reversible: the old address was never a working SIP endpoint.
    }
};
