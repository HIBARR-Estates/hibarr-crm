<?php

namespace App\Services\Meetings;

/**
 * Which record a meeting edit is saved through. A meeting on a deal goes
 * through that deal (and its follow-up restriction), whether or not the
 * request names it; a meeting booked on a lead alone goes through that lead,
 * and only through the lead it belongs to.
 */
final class MeetingUpdateRoute
{
    public const DEAL = 'deal';

    public const LEAD = 'lead';

    /** The request names a lead the meeting does not belong to. */
    public const MISMATCH = 'mismatch';

    /**
     * @return array{0: string, 1: int|null} [route, record id]
     */
    public static function resolve(
        ?int $requestDealId,
        ?int $requestLeadId,
        ?int $meetingDealId,
        ?int $meetingLeadId,
    ): array {
        $dealId = $requestDealId ?: $meetingDealId;
        if ($dealId) {
            return [self::DEAL, $dealId];
        }

        if (! $requestLeadId || $requestLeadId !== $meetingLeadId) {
            return [self::MISMATCH, null];
        }

        return [self::LEAD, $requestLeadId];
    }
}
