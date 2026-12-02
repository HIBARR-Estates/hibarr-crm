<?php

namespace App\Services\Visibility;

use App\Models\DealFollowUp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * A derived (user_id -> meeting) index over the meetings' `participants` JSON,
 * so "meetings any of these teammates are in" is an indexed lookup instead of
 * a JSON scan per teammate. The JSON stays the source of truth.
 *
 * Kept in step by DealFollowUp's saved/deleted model events. Writers that skip
 * model events leave a row stale, which can only HIDE a meeting from a teammate
 * (never reveal one), and the backfill command rebuilds it. When the table
 * does not exist yet (before the migration) callers fall back to the JSON scan.
 */
final class MeetingParticipantIndex
{
    public const TABLE = 'deal_follow_up_participants';

    private static ?bool $available = null;

    public static function available(): bool
    {
        return self::$available ??= Schema::hasTable(self::TABLE);
    }

    public static function forgetAvailability(): void
    {
        self::$available = null;
    }

    public static function sync(DealFollowUp $followUp): void
    {
        if (! self::available()) {
            return;
        }

        try {
            $ids = collect($followUp->participants ?? [])
                ->filter(fn ($id) => is_numeric($id))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            DB::table(self::TABLE)->where('follow_up_id', $followUp->id)->delete();
            if ($ids->isNotEmpty()) {
                DB::table(self::TABLE)->insert(
                    $ids->map(fn ($userId) => ['follow_up_id' => $followUp->id, 'user_id' => $userId])->all()
                );
            }
        } catch (\Throwable $e) {
            Log::warning('MeetingParticipantIndex: could not sync', ['follow_up_id' => $followUp->id, 'error' => $e->getMessage()]);
        }
    }

    public static function forget(DealFollowUp $followUp): void
    {
        if (! self::available()) {
            return;
        }

        try {
            DB::table(self::TABLE)->where('follow_up_id', $followUp->id)->delete();
        } catch (\Throwable $e) {
            Log::warning('MeetingParticipantIndex: could not forget', ['follow_up_id' => $followUp->id, 'error' => $e->getMessage()]);
        }
    }
}
