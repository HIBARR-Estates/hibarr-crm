<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadContactSla;
use App\Models\LeadEntry;
use App\Models\User;
use App\Support\BusinessHours;
use App\Support\FeatureFlags;
use App\Traits\RecordsCrmEvents;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The first-contact clock of a lead entry.
 *
 * A channel can carry an SLA: a time the assigned agent has to reach a new lead, counted in the
 * channel's working hours only. OL sends it with the entry. Here it:
 *  - opens when the entry arrives, and *starts* once the lead has an owner (until then it waits);
 *  - follows the lead if it is reassigned while running;
 *  - ends at the first outbound call, email or WhatsApp message after it opened, whoever sends it,
 *    recording who, how, how long it took, and whether that was in time;
 *  - is flagged as breached at the moment its deadline passes without contact.
 * Everything is also written to the lead's timeline.
 */
class LeadContactSlaService
{
    use RecordsCrmEvents;

    public const FLAG = 'crm.lead-contact-sla';

    /** Event slug => the contact method it counts as. Only agent-originated, outbound events. */
    public const CONTACT_EVENT_METHODS = [
        'email_sent' => 'email',
        'whatsapp_message_sent' => 'whatsapp',
        'call_started' => 'call',
        'phone_call' => 'call',
    ];

    public static function enabled(): bool
    {
        return FeatureFlags::enabled(self::FLAG);
    }

    /**
     * Opens the clock for an entry that carries an SLA. Idempotent: an entry has at most one clock.
     * Starts it right away when the lead already has an owner (routing has just run, so that is the
     * usual case), else it waits for one.
     */
    public function openForEntry(LeadEntry $entry): ?LeadContactSla
    {
        $sla = $entry->sla;
        if (! self::enabled() || ! is_array($sla) || empty($sla['first_contact_seconds'])) {
            return null;
        }

        $existing = LeadContactSla::withoutGlobalScopes()->where('lead_entry_id', $entry->id)->first();
        if ($existing) {
            // A replay finishes what a failed first attempt left: a clock still waiting on a lead that
            // has an owner starts now. Running and ended clocks are left alone.
            if ($existing->status === LeadContactSla::STATUS_AWAITING_OWNER) {
                $lead = Lead::withoutGlobalScopes()->find($entry->lead_id);
                if ($lead && $lead->lead_owner) {
                    $this->start($existing, (int) $lead->lead_owner, $lead);
                }
            }

            return $existing->fresh();
        }

        $afterHours = $this->afterHoursFor($entry, $sla);

        $row = LeadContactSla::withoutGlobalScopes()->create([
            'company_id' => $entry->company_id,
            'lead_id' => $entry->lead_id,
            'lead_entry_id' => $entry->id,
            'status' => LeadContactSla::STATUS_AWAITING_OWNER,
            // The time that applies to this lead: the after-hours one when it arrived out of hours.
            'first_contact_seconds' => $afterHours['first_contact_seconds'] ?? (int) $sla['first_contact_seconds'],
            'recommended_method' => $sla['recommended_method'] ?? null,
            'window' => $sla['window'] ?? null,
            'after_hours' => $afterHours === null ? null : [
                'start_time' => $afterHours['start_time'],
                'starts_at' => $afterHours['starts_at'],
                'normal_first_contact_seconds' => (int) $sla['first_contact_seconds'],
            ],
        ]);

        $lead = Lead::withoutGlobalScopes()->find($entry->lead_id);
        if ($lead && $lead->lead_owner) {
            $this->start($row, (int) $lead->lead_owner, $lead);
        }

        return $row->fresh();
    }

    /**
     * How an entry that arrived outside the channel's contact window is handled, or null when it is
     * handled like any other lead (it arrived in hours, the SLA has no window, or no rule is set).
     * Out of hours is judged on when the entry arrived, not on when an owner is assigned.
     *
     * @param  array<string, mixed>  $sla
     * @return array{start_time: ?string, starts_at: ?string, first_contact_seconds: ?int}|null
     */
    private function afterHoursFor(LeadEntry $entry, array $sla): ?array
    {
        $rule = $sla['after_hours'] ?? null;
        $window = $sla['window'] ?? null;
        if (! is_array($rule) || ! is_array($window) || ! $entry->occurred_at) {
            return null;
        }

        $arrived = CarbonImmutable::instance($entry->occurred_at);
        if (BusinessHours::isOpen($arrived, $window)) {
            return null;
        }

        $startTime = is_string($rule['start_time'] ?? null) ? $rule['start_time'] : null;
        $seconds = ! empty($rule['first_contact_seconds']) ? (int) $rule['first_contact_seconds'] : null;
        if ($startTime === null && $seconds === null) {
            return null;
        }

        return [
            'start_time' => $startTime,
            'starts_at' => $startTime === null
                ? null
                : CarbonImmutable::instance(BusinessHours::nextTimeOfDay($arrived, $startTime, $window))->toIso8601String(),
            'first_contact_seconds' => $seconds,
        ];
    }

    /**
     * The lead has (a new) owner. Clocks that were waiting for one start now; clocks already running
     * move to the new owner and keep their deadline.
     */
    public function ownerAssigned(Lead $lead): void
    {
        // Off means off: no clock starts or moves while the feature is disabled.
        if (! self::enabled() || ! $lead->lead_owner) {
            return;
        }

        $open = LeadContactSla::withoutGlobalScopes()
            ->where('lead_id', $lead->id)
            ->whereIn('status', [LeadContactSla::STATUS_AWAITING_OWNER, LeadContactSla::STATUS_RUNNING])
            ->get();

        foreach ($open as $row) {
            if ($row->status === LeadContactSla::STATUS_AWAITING_OWNER) {
                $this->start($row, (int) $lead->lead_owner, $lead);
            } elseif ((int) $row->owner_user_id !== (int) $lead->lead_owner) {
                // Only while still running: a contact that ended the clock in the meantime wins.
                LeadContactSla::withoutGlobalScopes()
                    ->whereKey($row->id)
                    ->where('status', LeadContactSla::STATUS_RUNNING)
                    ->update(['owner_user_id' => $lead->lead_owner]);
            }
        }
    }

    public function start(LeadContactSla $row, int $ownerId, ?Lead $lead = null, ?CarbonImmutable $at = null): void
    {
        $at = $this->storageTime($at ?? CarbonImmutable::now());
        $assignedAt = $at;
        // An out-of-hours lead with an after-hours start time does not start before it: owner assignment
        // overnight must not start a clock the channel meant to start at, say, 10:00.
        $startsAt = $row->after_hours['starts_at'] ?? null;
        if (is_string($startsAt) && ($floor = $this->storageTime(CarbonImmutable::parse($startsAt))) && $floor->gt($at)) {
            $at = $floor;
        }
        $due = $this->storageTime(CarbonImmutable::instance(
            BusinessHours::addWorkingSeconds($at, (int) $row->first_contact_seconds, $row->window)
        ));

        // Atomic: only a clock that is still waiting starts. A contact that ended it a moment ago, or
        // another worker that already started it, leaves this a no-op, with no second timeline event.
        $started = LeadContactSla::withoutGlobalScopes()
            ->whereKey($row->id)
            ->where('status', LeadContactSla::STATUS_AWAITING_OWNER)
            ->update([
                'status' => LeadContactSla::STATUS_RUNNING,
                'owner_user_id' => $ownerId,
                'started_at' => $at,
                'due_at' => $due,
            ]);
        if (! $started) {
            return;
        }
        $row->refresh();

        $lead ??= Lead::withoutGlobalScopes()->find($row->lead_id);
        if ($lead) {
            $this->recordCrmEvent('lead_contact_sla_started', $lead, [
                'generation_type' => 'system_generated',
                'occurred_at' => $assignedAt,
                'metadata' => [
                    'comment' => 'Contact clock started',
                    'owner_id' => $ownerId,
                    'due_at' => $row->due_at?->toIso8601String(),
                    'limit_seconds' => (int) $row->first_contact_seconds,
                    'recommended_method' => $row->recommended_method,
                    // Set when the lead arrived out of hours: the clock starts at `clock_starts_at`, not on assignment.
                    'after_hours' => $row->after_hours !== null,
                    'clock_starts_at' => $at->gt($assignedAt) ? $at->toIso8601String() : null,
                ],
            ]);
        }
    }

    /**
     * Timestamps are stored without an offset, in the application's timezone. A moment that carries
     * another zone (a deadline worked out in the channel's, a contact time with an offset) is
     * converted first, or it would read back as a different instant.
     */
    private function storageTime(CarbonImmutable $moment): CarbonImmutable
    {
        return $moment->setTimezone((string) config('app.timezone', 'UTC'));
    }

    /**
     * A contact was made. Ends every clock still open on the lead (one contact answers them all),
     * recording who, how, how long it took in working time, and whether it was inside the limit.
     * Contact from before the entry arrived does not count.
     */
    public function registerContact(int $leadId, string $method, ?int $userId, CarbonImmutable $at): int
    {
        $at = $this->storageTime($at);
        $openIds = LeadContactSla::withoutGlobalScopes()
            ->where('lead_id', $leadId)
            ->whereIn('status', [LeadContactSla::STATUS_AWAITING_OWNER, LeadContactSla::STATUS_RUNNING])
            ->pluck('id');

        $ended = 0;
        foreach ($openIds as $id) {
            // The outcome is decided on the row as it is when it is closed, under a lock: a start that
            // commits a moment before would otherwise leave this recording "in time" against no deadline.
            $closed = DB::transaction(function () use ($id, $method, $userId, $at) {
                $row = LeadContactSla::withoutGlobalScopes()->lockForUpdate()->find($id);
                if (! $row || ! in_array($row->status, [LeadContactSla::STATUS_AWAITING_OWNER, LeadContactSla::STATUS_RUNNING], true)) {
                    return null;
                }
                if ($row->created_at && $at->lt(CarbonImmutable::instance($row->created_at)->subSeconds(5))) {
                    return null;
                }

                $started = $row->started_at ? CarbonImmutable::instance($row->started_at) : null;
                $due = $row->due_at ? CarbonImmutable::instance($row->due_at) : null;
                $paused = $row->paused_at !== null;
                // A clock that never started (nobody owned the lead) cannot have been missed, and neither
                // can one a person stopped: it was not running.
                $inTime = $paused || $due === null || $at->lte($due);
                $elapsed = $paused
                    ? max(0, (int) $row->first_contact_seconds - (int) $row->paused_remaining_seconds)
                    : ($started
                        // Time the clock was held by hand (and resumed since) was not time spent reaching out.
                        ? max(0, BusinessHours::workingSecondsBetween($started, $at->lt($started) ? $started : $at, $row->window) - (int) $row->paused_total_seconds)
                        : 0);

                $row->forceFill([
                    'status' => LeadContactSla::STATUS_MET,
                    'contacted_at' => $at,
                    'contact_method' => $method,
                    'contacted_by_user_id' => $userId,
                    'used_recommended_method' => $row->recommended_method ? $row->recommended_method === $method : null,
                    'elapsed_working_seconds' => $elapsed,
                    'met_in_time' => $inTime,
                    'paused_at' => null,
                    'paused_by_user_id' => null,
                    'pause_reason' => null,
                    'paused_remaining_seconds' => null,
                    // A late contact is also a breach, even if the scan had not flagged it yet.
                    'breached_at' => $row->breached_at ?? ($inTime ? null : $due),
                ])->save();

                return [$row, $inTime, $elapsed];
            });
            if ($closed === null) {
                continue;
            }

            [$row, $inTime, $elapsed] = $closed;
            $lead = Lead::withoutGlobalScopes()->find($leadId);
            if ($lead) {
                $this->recordCrmEvent($inTime ? 'lead_contact_sla_met' : 'lead_contact_sla_missed', $lead, [
                    'generation_type' => 'system_generated',
                    'user_id' => $userId,
                    'occurred_at' => $at,
                    'metadata' => [
                        'comment' => $inTime ? 'Contacted within the time limit' : 'Contacted after the time limit',
                        'method' => $method,
                        'recommended_method' => $row->recommended_method,
                        'limit_seconds' => (int) $row->first_contact_seconds,
                        'elapsed_working_seconds' => $elapsed,
                        'contacted_by_owner' => $userId !== null && (int) $row->owner_user_id === $userId,
                    ],
                ]);
            }
            $ended++;
        }

        return $ended;
    }

    /**
     * Flags every running clock whose deadline has passed, once. Meant for a scheduler run every
     * minute. Returns how many were flagged.
     */
    public function flagBreaches(?CarbonImmutable $now = null): int
    {
        $now = $this->storageTime($now ?? CarbonImmutable::now());

        $late = LeadContactSla::withoutGlobalScopes()
            ->where('status', LeadContactSla::STATUS_RUNNING)
            ->whereNull('breached_at')
            ->whereNull('paused_at')
            ->where('due_at', '<=', $now)
            ->get();

        $flagged = 0;
        foreach ($late as $row) {
            try {
                // The claim and its timeline event commit together: if the event cannot be written the
                // claim rolls back, and the next run picks the clock up again.
                $flagged += DB::transaction(function () use ($row) {
                    $claimed = LeadContactSla::withoutGlobalScopes()
                        ->whereKey($row->id)
                        ->where('status', LeadContactSla::STATUS_RUNNING)
                        ->whereNull('breached_at')
                        ->update(['breached_at' => $row->due_at]);
                    if (! $claimed) {
                        // Contacted in time, or flagged elsewhere, since it was read.
                        return 0;
                    }

                    $lead = Lead::withoutGlobalScopes()->find($row->lead_id);
                    if ($lead) {
                        $this->recordCrmEvent('lead_contact_sla_breached', $lead, [
                            'generation_type' => 'system_generated',
                            'occurred_at' => $row->due_at,
                            'metadata' => [
                                'comment' => 'Time limit to contact the lead passed',
                                'owner_id' => $row->owner_user_id,
                                'limit_seconds' => (int) $row->first_contact_seconds,
                                'recommended_method' => $row->recommended_method,
                            ],
                        ]);

                        // Relationship managers are told alongside the owner.
                        app(\App\Services\LeadRelationshipManagerService::class)->notifyManagers(
                            $lead,
                            \App\Notifications\LeadRelationshipManagerAssigned::EVENT_SLA_BREACHED,
                        );
                        app(\App\Services\TeamLeadNotificationService::class)->notifyForOwner(
                            $lead,
                            $row->owner_user_id !== null ? (int) $row->owner_user_id : null,
                            \App\Notifications\LeadRelationshipManagerAssigned::EVENT_SLA_BREACHED,
                        );
                    }

                    return 1;
                });
            } catch (\Throwable $e) {
                Log::error('LeadContactSlaService: could not flag a breach; it is retried on the next run', [
                    'sla_id' => $row->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return $flagged;
    }

    /**
     * Maps an outbound-contact event to the method it counts as, or null when it is not one (an
     * inbound call, a note, anything else).
     *
     * @param  array<string, mixed>  $eventData
     */
    public function contactMethodOf(string $slug, array $eventData): ?string
    {
        $method = self::CONTACT_EVENT_METHODS[$slug] ?? null;
        if ($method === null) {
            return null;
        }

        $direction = strtolower((string) ($eventData['direction'] ?? ($eventData['metadata']['direction'] ?? '')));

        return $direction === 'inbound' ? null : $method;
    }

    /**
     * The clock to show on a lead: the running (or waiting) one due first, else the latest ended one.
     *
     * @return array<string, mixed>|null
     */
    public function currentFor(int $leadId): ?array
    {
        $open = LeadContactSla::withoutGlobalScopes()
            ->where('lead_id', $leadId)
            ->whereIn('status', [LeadContactSla::STATUS_AWAITING_OWNER, LeadContactSla::STATUS_RUNNING])
            ->orderByRaw('due_at IS NULL')
            ->orderBy('due_at')
            ->first();

        $row = $open ?? LeadContactSla::withoutGlobalScopes()
            ->where('lead_id', $leadId)
            ->orderByDesc('id')
            ->first();

        return $row ? $this->present($row) : null;
    }

    /**
     * The clock to show for each of many leads (the lead table), in two queries rather than one per
     * row. Same pick as currentFor(): the open clock due first, else the latest ended one. Leads
     * with no clock are absent from the result.
     *
     * @param  list<int>  $leadIds
     * @return array<int, array<string, mixed>>  keyed by lead id
     */
    public function currentForMany(array $leadIds, ?CarbonImmutable $now = null): array
    {
        $leadIds = array_values(array_unique(array_map('intval', $leadIds)));
        if ($leadIds === [] || ! self::enabled()) {
            return [];
        }

        $rows = LeadContactSla::withoutGlobalScopes()
            ->whereIn('lead_id', $leadIds)
            ->get()
            ->groupBy('lead_id');

        $picked = [];
        foreach ($rows as $leadId => $group) {
            $open = $group
                ->whereIn('status', [LeadContactSla::STATUS_AWAITING_OWNER, LeadContactSla::STATUS_RUNNING])
                // A clock with no deadline yet (waiting for an owner) sorts after those with one.
                ->sortBy(fn (LeadContactSla $row) => $row->due_at?->getTimestamp() ?? PHP_INT_MAX)
                ->first();
            $picked[(int) $leadId] = $open ?? $group->sortByDesc('id')->first();
        }

        // One lookup of every name the page shows, not one per row.
        $userIds = collect($picked)->flatMap(fn ($row) => [$row->owner_user_id, $row->contacted_by_user_id])->filter()->unique()->all();
        $names = $userIds === [] ? collect() : User::withoutGlobalScopes()->whereIn('id', $userIds)->pluck('name', 'id');

        return collect($picked)
            ->map(fn (LeadContactSla $row) => $this->present($row, $now, $names))
            ->all();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, string>|null  $names  user id => name, to skip the lookup
     * @return array<string, mixed>
     */
    public function present(LeadContactSla $row, ?CarbonImmutable $now = null, ?\Illuminate\Support\Collection $names = null): array
    {
        $now ??= CarbonImmutable::now();
        $running = $row->status === LeadContactSla::STATUS_RUNNING;
        $window = $row->window;
        $open = $window === null || BusinessHours::isOpen($now, $window);
        $manuallyPaused = $running && $row->paused_at !== null;
        // An out-of-hours lead's clock can start later than it is assigned (the after-hours start time).
        $startsInFuture = $running && $row->started_at !== null && $row->started_at->gt($now);
        $countFrom = $startsInFuture ? CarbonImmutable::instance($row->started_at) : $now;

        $names ??= User::withoutGlobalScopes()
            ->whereIn('id', array_filter([$row->owner_user_id, $row->contacted_by_user_id, $row->paused_by_user_id]))
            ->pluck('name', 'id');

        return [
            'id' => $row->id,
            'lead_entry_id' => $row->lead_entry_id,
            'status' => $row->status,
            'first_contact_seconds' => (int) $row->first_contact_seconds,
            'recommended_method' => $row->recommended_method,
            'window' => $window,
            'owner' => $row->owner_user_id ? ['id' => $row->owner_user_id, 'name' => $names[$row->owner_user_id] ?? null] : null,
            'started_at' => $row->started_at?->toIso8601String(),
            'due_at' => $row->due_at?->toIso8601String(),
            // Running outside the channel's hours: the deadline is waiting for the window to reopen.
            'paused' => $running && ! $manuallyPaused && ! $open,
            'resumes_at' => $running && ! $manuallyPaused && ! $open
                ? CarbonImmutable::instance(BusinessHours::nextOpening($now, $window))->toIso8601String()
                : null,
            'breached' => $row->breached_at !== null || ($running && ! $manuallyPaused && $row->due_at !== null && $row->due_at->lte($now)),
            'breached_at' => $row->breached_at?->toIso8601String(),
            'contacted_at' => $row->contacted_at?->toIso8601String(),
            'contact_method' => $row->contact_method,
            'contacted_by' => $row->contacted_by_user_id
                ? ['id' => $row->contacted_by_user_id, 'name' => $names[$row->contacted_by_user_id] ?? null]
                : null,
            'used_recommended_method' => $row->used_recommended_method,
            'elapsed_working_seconds' => $row->elapsed_working_seconds,
            'met_in_time' => $row->met_in_time,
            // Working time left, which the countdown shows: with a window, the wall-clock distance to the
            // deadline would count the hours the channel is closed.
            'remaining_working_seconds' => $manuallyPaused
                ? (int) $row->paused_remaining_seconds
                : ($running && $row->due_at !== null && $window !== null
                    ? BusinessHours::workingSecondsBetween($countFrom, CarbonImmutable::instance($row->due_at), $window)
                    : null),
            // When the current working period ends, so the countdown stops deducting there rather than
            // running on through the closed hours until the next refresh says "paused".
            'window_closes_at' => $running && ! $manuallyPaused && $window !== null && ($closes = BusinessHours::closingAt($now, $window))
                ? CarbonImmutable::instance($closes)->toIso8601String()
                : null,
            // A person stopped this clock by hand; it keeps `remaining_working_seconds` until resumed.
            'manually_paused' => $manuallyPaused,
            'paused_at' => $manuallyPaused ? $row->paused_at?->toIso8601String() : null,
            'paused_by' => $manuallyPaused && $row->paused_by_user_id
                ? ['id' => $row->paused_by_user_id, 'name' => $names[$row->paused_by_user_id] ?? null]
                : null,
            'pause_reason' => $manuallyPaused ? $row->pause_reason : null,
            // The lead arrived outside the channel's hours and the channel has an after-hours rule.
            'after_hours' => $row->after_hours !== null,
            // The clock has not started counting yet: it starts at the after-hours start time.
            'starts_at' => $startsInFuture ? $row->started_at->toIso8601String() : null,
            // Lets the browser tick against the server's clock rather than its own.
            'server_now' => $now->toIso8601String(),
        ];
    }

    public const PAUSE_OK = 'ok';

    public const PAUSE_NOT_RUNNING = 'not_running';

    public const PAUSE_ALREADY = 'already_paused';

    public const PAUSE_OVERDUE = 'overdue';

    /**
     * A person stops a running clock. It keeps the working time that was left, so resuming puts the
     * deadline that much ahead of the moment it resumes; while it is stopped it cannot be breached.
     * A clock that is not running, already stopped, or already past its deadline cannot be stopped:
     * pausing a late clock would hide the breach.
     *
     * @return string One of the PAUSE_* constants.
     */
    public function pause(LeadContactSla $row, int $userId, ?string $reason = null, ?CarbonImmutable $now = null): string
    {
        $now = $this->storageTime($now ?? CarbonImmutable::now());

        $result = DB::transaction(function () use ($row, $userId, $reason, $now) {
            $locked = LeadContactSla::withoutGlobalScopes()->lockForUpdate()->find($row->id);
            if (! $locked || $locked->status !== LeadContactSla::STATUS_RUNNING || $locked->due_at === null) {
                return [self::PAUSE_NOT_RUNNING, null];
            }
            if ($locked->paused_at !== null) {
                return [self::PAUSE_ALREADY, null];
            }
            if ($locked->breached_at !== null || $locked->due_at->lte($now)) {
                return [self::PAUSE_OVERDUE, null];
            }

            $from = $locked->started_at && $locked->started_at->gt($now) ? CarbonImmutable::instance($locked->started_at) : $now;
            $remaining = BusinessHours::workingSecondsBetween($from, CarbonImmutable::instance($locked->due_at), $locked->window);

            $locked->forceFill([
                'paused_at' => $now,
                'paused_by_user_id' => $userId,
                'pause_reason' => $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 500) : null,
                'paused_remaining_seconds' => $remaining,
            ])->save();

            return [self::PAUSE_OK, $locked];
        });

        [$status, $locked] = $result;
        if ($status === self::PAUSE_OK) {
            $row->refresh();
            $this->recordClockEvent($row, 'lead_contact_sla_paused', 'Contact clock paused', $userId, $now, [
                'reason' => $row->pause_reason,
                'remaining_working_seconds' => (int) $row->paused_remaining_seconds,
            ]);
        }

        return $status;
    }

    /**
     * Resumes a clock a person stopped: the deadline becomes the working time that was left, counted
     * from now (or from the after-hours start time when that is still ahead).
     */
    public function resume(LeadContactSla $row, int $userId, ?CarbonImmutable $now = null): string
    {
        $now = $this->storageTime($now ?? CarbonImmutable::now());

        $status = DB::transaction(function () use ($row, $now) {
            $locked = LeadContactSla::withoutGlobalScopes()->lockForUpdate()->find($row->id);
            if (! $locked || $locked->status !== LeadContactSla::STATUS_RUNNING) {
                return self::PAUSE_NOT_RUNNING;
            }
            if ($locked->paused_at === null) {
                return self::PAUSE_NOT_RUNNING;
            }

            $from = $locked->started_at && $locked->started_at->gt($now) ? CarbonImmutable::instance($locked->started_at) : $now;
            $due = $this->storageTime(CarbonImmutable::instance(
                BusinessHours::addWorkingSeconds($from, (int) $locked->paused_remaining_seconds, $locked->window)
            ));
            // The working time the hold lasted, kept so a later contact does not count it as time used.
            // Counted from the clock's start when the hold began before it (an after-hours start that was
            // still ahead): that time was never part of the elapsed figure, so it must not be subtracted.
            $pausedAt = CarbonImmutable::instance($locked->paused_at);
            $holdFrom = $locked->started_at && $locked->started_at->gt($pausedAt) ? CarbonImmutable::instance($locked->started_at) : $pausedAt;
            $held = BusinessHours::workingSecondsBetween($holdFrom, $now, $locked->window);

            $locked->forceFill([
                'paused_total_seconds' => (int) $locked->paused_total_seconds + $held,
                'due_at' => $due,
                'paused_at' => null,
                'paused_by_user_id' => null,
                'pause_reason' => null,
                'paused_remaining_seconds' => null,
            ])->save();

            return self::PAUSE_OK;
        });

        if ($status === self::PAUSE_OK) {
            $row->refresh();
            $this->recordClockEvent($row, 'lead_contact_sla_resumed', 'Contact clock resumed', $userId, $now, [
                'due_at' => $row->due_at?->toIso8601String(),
            ]);
        }

        return $status;
    }

    /** @param  array<string, mixed>  $metadata */
    private function recordClockEvent(LeadContactSla $row, string $event, string $comment, int $userId, CarbonImmutable $at, array $metadata): void
    {
        $lead = Lead::withoutGlobalScopes()->find($row->lead_id);
        if (! $lead) {
            return;
        }

        $this->recordCrmEvent($event, $lead, [
            'generation_type' => 'user_generated',
            'user_id' => $userId,
            'occurred_at' => $at,
            'metadata' => array_merge(['comment' => $comment, 'sla_id' => $row->id], $metadata),
        ]);
    }

    /** Logs a failure without letting a broken clock break the work it is attached to. */
    public function safely(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (\Throwable $e) {
            Log::error('LeadContactSlaService: '.$e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return null;
        }
    }
}
