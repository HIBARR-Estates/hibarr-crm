<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Telnyx serves SIP over WebSocket on port 7443 only; port 443 (and the
     * port-less URL, which means 443) refuses the upgrade, so lines stored
     * with it can never register. Moves exactly those Telnyx hosts, for the
     * global and the EU edge; any other custom endpoint is left alone.
     */
    private const MOVES = [
        'wss://sip.telnyx.com:443' => 'wss://sip.telnyx.com:7443',
        'wss://sip.telnyx.com' => 'wss://sip.telnyx.com:7443',
        'wss://sip.telnyx.eu:443' => 'wss://sip.telnyx.eu:7443',
        'wss://sip.telnyx.eu' => 'wss://sip.telnyx.eu:7443',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('softphone_devices')) {
            return;
        }

        foreach (self::MOVES as $from => $to) {
            DB::table('softphone_devices')
                ->where('wss_url', $from)
                ->update(['wss_url' => $to]);
        }
    }

    public function down(): void
    {
        // Not reversible: the old addresses never accepted a SIP WebSocket.
    }
};
