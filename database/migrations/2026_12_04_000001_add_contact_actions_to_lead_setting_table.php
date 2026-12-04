<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the call-to-action on the lead table does for each recommended contact method
     * (call, WhatsApp, email): `{"call": "call", "whatsapp": "open_whatsapp", "email": "compose_email"}`.
     * Null = the defaults in App\Support\ContactCtaActions.
     */
    public function up(): void
    {
        Schema::table('lead_setting', function (Blueprint $table) {
            $table->json('contact_cta_actions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lead_setting', function (Blueprint $table) {
            $table->dropColumn('contact_cta_actions');
        });
    }
};
