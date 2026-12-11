<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('softphone_audio_configs')) {
            return;
        }

        $isMysql = Schema::getConnection()->getDriverName() === 'mysql';

        Schema::create('softphone_audio_configs', function (Blueprint $table) use ($isMysql) {
            $table->id();
            $table->unsignedInteger('company_id');
            // Null = the config applies to every line of the company.
            $table->unsignedBigInteger('softphone_device_id')->nullable();
            // Only the keys an admin overrode; see App\Support\SoftphoneAudioSettings.
            $table->json('settings');
            $table->unsignedInteger('updated_by')->nullable();
            $table->timestamps();

            // NULL is distinct in a plain UNIQUE index, so "all lines" (null) is
            // normalised to 0. MySQL refuses a STORED column on a cascading FK
            // column (#1215), hence VIRTUAL there; sqlite/pgsql store it.
            $scopeKey = $table->unsignedBigInteger('scope_key');
            $isMysql
                ? $scopeKey->virtualAs('COALESCE(softphone_device_id, 0)')
                : $scopeKey->storedAs('COALESCE(softphone_device_id, 0)');

            $table->unique(['company_id', 'scope_key'], 'softphone_audio_configs_scope_unique');

            $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            $table->foreign('softphone_device_id')->references('id')->on('softphone_devices')->onDelete('cascade');
            $table->foreign('updated_by')->references('id')->on('users')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('softphone_audio_configs');
    }
};
