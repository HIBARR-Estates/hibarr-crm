<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Derived index of lead_follow_up.participants (JSON) by user, for team
 * visibility. The JSON column stays authoritative; this is rebuilt from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('deal_follow_up_participants')) {
            Schema::create('deal_follow_up_participants', function (Blueprint $table) {
                $table->unsignedInteger('follow_up_id');
                $table->unsignedInteger('user_id');
                $table->primary(['follow_up_id', 'user_id']);
                $table->index('user_id');
            });
        }

        // Backfill from the JSON column, in chunks.
        DB::table('lead_follow_up')
            ->whereNotNull('participants')
            ->orderBy('id')
            ->select('id', 'participants')
            ->chunkById(500, function ($rows) {
                $insert = [];
                foreach ($rows as $row) {
                    $ids = json_decode((string) $row->participants, true);
                    if (! is_array($ids)) {
                        continue;
                    }
                    foreach (array_unique(array_filter($ids, 'is_numeric')) as $userId) {
                        $insert[] = ['follow_up_id' => (int) $row->id, 'user_id' => (int) $userId];
                    }
                }
                if ($insert !== []) {
                    DB::table('deal_follow_up_participants')->insertOrIgnore($insert);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('deal_follow_up_participants');
    }
};
