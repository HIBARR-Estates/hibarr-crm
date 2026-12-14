<?php

namespace App\Http\Controllers\Api;

use App\Enums\PreferredContactTime;
use App\Enums\Salutation;
use App\Helper\Reply;
use App\Http\Controllers\Controller;
use App\Http\Requests\Contact\CreateOrUpdateContactRequest;
use App\Http\Requests\Deal\CreateDealRequest;
use App\Jobs\ProcessDealRequestJob;
use App\Models\CustomField;
use App\Models\CustomFieldGroup;
use App\Models\Deal;
use App\Models\DealAutomation;
use App\Models\DealHistory;
use App\Models\Lead;
use App\Models\LeadMarketing;
use App\Models\LeadSource;
use App\Models\PipelineStage;
use App\Notifications\LeadOwnerAssigned;
use App\Observers\LeadObserver;
use App\Services\DealAgentAssignmentService;
use App\Services\DealAutomationService;
use App\Services\LeadApiChangeRecorder;
use App\Services\LeadApiFieldMerger;
use App\Services\LeadCoreFieldsService;
use App\Services\LeadEntryIntakeService;
use App\Services\LeadFieldWriter;
use App\Services\LeadLifecycleStatusService;
use App\Services\LeadUtmService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class DealContactApiController extends Controller
{
    /**
     * How long an identical deal request is treated as a duplicate, in seconds.
     *
     * A caller that repeats the same payload inside this window gets a silent
     * 200 with the contact id instead of a second round of deal processing.
     */
    private const DUPLICATE_REQUEST_WINDOW = 60;

    /**
     * Create a new controller instance.
     */
    public function __construct()
    {
        // Authentication is route middleware (api.token in routes/api.php). Kept
        // empty so Controller::__construct's web-session setup doesn't run here.
    }

    /**
     * Change the stage of a deal.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function changeStage(Request $request)
    {
        try {
            $dealId = $request->input('deal_id');
            $newStageId = $request->input('new_stage_id');
            // Set by ApiTokenAuth from the token's own company.
            $companyId = $request->header('X-COMPANY-ID');

            // Debug logging
            Log::info('API Request Data:', [
                'deal_id' => $dealId,
                'new_stage_id' => $newStageId,
            ]);

            // Check if deal exists (within the token's company)
            $deal = Deal::where('company_id', $companyId)->find($dealId);
            if (! $deal) {
                return Reply::error("Deal with ID {$dealId} not found.");
            }

            // The stage must sit in a pipeline owned by the deal's company. Token
            // requests get no CompanyScope, so the pipeline's company is checked here.
            $newStage = PipelineStage::whereHas('pipeline', function ($query) use ($deal) {
                $query->where('company_id', $deal->company_id);
            })->find($newStageId);
            if (! $newStage) {
                return Reply::error("Pipeline stage with ID {$newStageId} not found.");
            }

            // Check if the stage is 'win' or 'lost' - don't allow changes
            if (in_array($newStage->slug, ['win', 'lost'])) {
                return Reply::error('Cannot change to win or lost stage directly. Use the proper win/lost process.');
            }

            // Store the old stage for comparison
            $oldStageId = $deal->pipeline_stage_id;

            // Get the responsible agent's user ID for proper tracking
            $responsibleUserId = null;
            if ($deal->agent_id) {
                $leadAgent = \App\Models\LeadAgent::find($deal->agent_id);
                if ($leadAgent && $leadAgent->user) {
                    $responsibleUserId = $leadAgent->user->id;
                }
            }

            // Use the same approach as the existing changeStage method
            // Update the deal stage directly without triggering observers.
            //
            // stage_entered_at is normally stamped by DealObserver; set it here
            // because the bypass skips it, and without it the deal reports the
            // dwell time of whatever stage it was in before this one.
            //
            // ponytail: this path still emits no deal_stage_changed crm_event,
            // so its transitions are invisible to the funnel's closed-dwell
            // half (the DealHistory row below is a separate, barely-read
            // trail). Add the event here if this endpoint sees real traffic.
            DB::table('deals')
                ->where('id', $dealId)
                ->update([
                    'pipeline_stage_id' => $newStageId,
                    'stage_entered_at' => now(),
                ]);

            // Create deal history manually with the responsible agent's user ID (if available)
            \App\Models\DealHistory::create([
                'deal_id' => $dealId,
                'event_type' => 'stage-updated',
                'created_by' => $responsibleUserId, // Can be null if no responsible user
                'deal_stage_from_id' => $oldStageId,
                'deal_stage_to_id' => $newStageId,
            ]);

            // Reload the deal
            $deal = Deal::find($dealId);
            $deal->load(['leadStage', 'pipeline', 'contact', 'leadAgent.user']);

            // Get stage and pipeline names safely
            $stageName = 'Unknown';
            $pipelineName = 'Unknown';

            if ($deal->leadStage) {
                $stageName = $deal->leadStage->name;
            }

            if ($deal->pipeline) {
                $pipelineName = $deal->pipeline->name;
            }

            return Reply::successWithData('Deal stage changed successfully', [
                'deal' => $deal,
                'old_stage_id' => $oldStageId,
                'new_stage_id' => $newStageId,
                'stage_name' => $stageName,
                'pipeline_name' => $pipelineName,
                'responsible_user_id' => $responsibleUserId,
                'responsible_user_name' => $deal->leadAgent && $deal->leadAgent->user ? $deal->leadAgent->user->name : 'Unknown',
            ]);

        } catch (\Exception $e) {
            Log::error('Deal Stage Change Error:', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'deal_id' => $request->input('deal_id'),
                'new_stage_id' => $request->input('new_stage_id'),
            ]);

            return Reply::error('An error occurred while changing deal stage: ');
        }
    }

    /**
     * Create or update the most recent deal for a contact.
     * If a deal exists for the contact, updates the most recent one.
     * Otherwise, creates a new deal.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function createDeal(CreateDealRequest $request)
    {
        // LeadApiChangeRecorder records this request's lead events; LeadObserver's own are suppressed.
        return LeadObserver::withoutTimelineEvents(fn () => $this->processCreateDeal($request));
    }

    private function processCreateDeal(CreateDealRequest $request)
    {
        $duplicateKey = null;

        try {
            $companyId = $request->header('X-COMPANY-ID');

            if (! $companyId) {
                return Reply::error(__('messages.missingCompanyId'));
            }

            // Validate that company ID is a valid positive integer
            if (! is_numeric($companyId) || (int) $companyId <= 0) {
                return Reply::error(__('messages.invalidCompanyId'));
            }

            $companyId = (int) $companyId;

            // Idempotency window. A caller repeating the same payload within
            // DUPLICATE_REQUEST_WINDOW seconds is a duplicate: answer with the contact id
            // and do no work, rather than re-running deal processing. This runs before any
            // lead writes so a duplicate cannot mutate the lead or emit CRM events either.
            //
            // The fingerprint covers only the fields that decide what gets written
            // (contact, deal name, owner, meeting, packages), so a genuinely different
            // follow-up push - the one carrying the meeting, typically - is never blocked.
            $duplicateKey = $this->duplicateRequestKey($request, $companyId);

            if ($duplicateKey !== null && ! $this->reserveRequest($duplicateKey)) {
                $duplicateContactId = $this->duplicateRequestContactId($duplicateKey, $request, $companyId);

                Log::info('DealContactApiController: Duplicate deal request ignored', [
                    'company_id' => $companyId,
                    'contact_id' => $duplicateContactId,
                    'email' => $request->input('email'),
                    'window_seconds' => self::DUPLICATE_REQUEST_WINDOW,
                ]);

                // Fail silently: the caller gets a success shape and the contact id.
                return response()->json([
                    'status' => 'accepted',
                    'duplicate' => true,
                    'message' => 'Duplicate request ignored; an identical request was received in the last '.self::DUPLICATE_REQUEST_WINDOW.' seconds.',
                    'contact_id' => $duplicateContactId,
                    'company_id' => $companyId,
                    'referred_by_agent_id' => $this->leadReferrerIdForCompany((int) $duplicateContactId, $companyId),
                ], 200);
            }

            // Resolve contact ID (this is fast and doesn't need to be queued).
            // Do not fire lead_created_api/lead_updated_api here — marketing and
            // the deal job (which may set lead_owner from deal_owner_id) still
            // have to run, and the trigger must see that final state.
            $leadWasCreated = false;
            $shouldFireLeadTrigger = false;
            $changeRecorder = app(LeadApiChangeRecorder::class);
            $before = [];
            $contactId = $request->input('lead_id') ?? null;
            if (! $contactId) {
                $resolved = $this->resolveContact($request, $companyId);
                $contactId = $resolved['id'];
                $leadWasCreated = $resolved['was_created'];
                $shouldFireLeadTrigger = $resolved['should_fire'];
                $before = $resolved['before'];
                if ($leadWasCreated) {
                    $changeRecorder->recordCreated((int) $contactId, LeadApiChangeRecorder::CHANNEL_DEAL_CREATE);
                    // Baseline for what the deal job then writes to the new lead (e.g. lead_owner).
                    $before = $changeRecorder->snapshot((int) $contactId);
                }
            } else {
                $contactId = (int) $contactId;
                // lead_id bypasses resolveContact — still fill optional lead fields / CFs
                $existingLead = Lead::where('company_id', $companyId)->find($contactId);
                if ($existingLead) {
                    $before = $changeRecorder->snapshot($contactId);
                    $fieldsChanged = $this->applyLeadOptionalFields($existingLead, $request);
                    if ($fieldsChanged) {
                        $existingLead->saveQuietly();
                    }
                    $customFieldsChanged = $this->applyLeadCustomFields($existingLead, $request);
                    $shouldFireLeadTrigger = $fieldsChanged || $customFieldsChanged;
                }
            }

            // Park the resolved contact id on the reservation so a duplicate arriving
            // later in the window can be answered with it.
            $this->rememberRequestContactId($duplicateKey, (int) $contactId);

            // Save UTM information if provided (also fast)
            $this->saveUtmInfo((int) $contactId, $request);

            // Process synchronously in the web request so assignment uses current app code.
            // Async queue workers can run stale code until restarted, which skipped
            // lead owner and participant assignment even after service fixes.
            $dealJobSucceeded = false;
            try {
                ProcessDealRequestJob::dispatchSync((int) $contactId, $companyId, $request->all());
                $dealJobSucceeded = true;
            } finally {
                // After the deal job too: it may fill lead_owner (quietly, on new and
                // existing leads), and the mirror event then also lands on the deal
                // this request created.
                $changeRecorder->recordUpdated((int) $contactId, $before, LeadApiChangeRecorder::CHANNEL_DEAL_CREATE);
                // After marketing + the deal job, even if the job failed — the
                // lead row already exists and a retry may look like an update.
                try {
                    if ($shouldFireLeadTrigger) {
                        $this->fireLeadApiTrigger((int) $contactId, $leadWasCreated);
                    }
                } finally {
                    // Last, so lead_*_api automations see the state they always did. Even when the
                    // deal job failed, or one of those automations threw: the lead exists and did come
                    // in through this channel, so the entry and its clock are recorded. Routing waits for
                    // the deal job though: it fills lead_owner and the deal the routing rules act on, and
                    // the caller's retry of this request (same entry uuid) runs it once the job succeeds.
                    $this->receiveLeadEntry($request, (int) $contactId, $companyId, $dealJobSucceeded);
                }
            }

            $savedReferrerId = $this->leadReferrerIdForCompany((int) $contactId, $companyId);

            Log::info('Deal creation request processed synchronously', [
                'contact_id' => $contactId,
                'company_id' => $companyId,
                'email' => $request->input('email'),
            ]);

            // Return 200 OK - request accepted for processing
            return response()->json([
                'status' => 'accepted',
                'message' => 'Deal creation request is being processed.',
                'contact_id' => $contactId,
                'company_id' => $companyId,
                'referred_by_agent_id' => $savedReferrerId,
            ], 200);

        } catch (\Exception $e) {
            // This attempt did no usable work, so drop the reservation: the caller's
            // retry must be processed rather than silently swallowed as a duplicate.
            $this->releaseRequest($duplicateKey);

            Log::error('Failed to process deal creation request', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'email' => $request->input('email'),
                'name' => $request->input('name'),
            ]);

            // Return generic error message to avoid exposing sensitive information
            // Exception details are logged above for debugging
            return Reply::error('Failed to process deal creation request');
        } catch (\Throwable $e) {
            // A TypeError or other Error would otherwise leave the reservation in place
            // for the full window, silently swallowing the caller's retry. Release it and
            // let the error surface as before.
            $this->releaseRequest($duplicateKey);

            throw $e;
        }
    }

    /**
     * Build the idempotency cache key for a deal request.
     *
     * The whole payload is fingerprinted, not just the deal-shaping fields. A push
     * writes far more than the deal: resolveContact() persists phone, gender, address,
     * date of birth, source and the lead's optional and custom fields, and saveUtmInfo()
     * stores the UTM block. Fingerprinting a subset would make a follow-up that corrects
     * any of those look identical to the first push and be silently dropped.
     *
     * Only a byte-identical repeat is a duplicate; anything the caller actually changed
     * is a new request and goes through.
     *
     * @return string|null Null when the payload cannot be encoded to key against.
     */
    private function duplicateRequestKey(Request $request, int $companyId): ?string
    {
        $payload = $request->all();

        // Never part of what gets persisted (mirrors config/api.php 'excludes').
        unset($payload['_token']);

        // Callers vary the casing of the contact's email; that is the same request.
        if (isset($payload['email']) && is_string($payload['email'])) {
            $payload['email'] = mb_strtolower(trim($payload['email']));
        }

        $this->ksortRecursive($payload);

        $encoded = json_encode($payload);

        if ($encoded === false) {
            return null;
        }

        return 'deal_request:'.$companyId.':'.hash('sha256', $encoded);
    }

    /**
     * Sort an array by key, recursively, so key order in the payload cannot change
     * the fingerprint.
     */
    private function ksortRecursive(array &$data): void
    {
        ksort($data);

        foreach ($data as &$value) {
            if (is_array($value)) {
                $this->ksortRecursive($value);
            }
        }
    }

    /**
     * Atomically claim the idempotency window for this request.
     *
     * @return bool True when this request owns the window and should be processed.
     */
    private function reserveRequest(string $key): bool
    {
        try {
            return Cache::add($key, true, self::DUPLICATE_REQUEST_WINDOW);
        } catch (\Exception $e) {
            // Fail open: a cache outage must not stop deals from being created.
            Log::warning('DealContactApiController: Duplicate check unavailable, processing request', [
                'error' => $e->getMessage(),
            ]);

            return true;
        }
    }

    /**
     * Store the resolved contact id against the reservation, keeping the window open
     * for the remainder of its duration.
     */
    private function rememberRequestContactId(?string $key, int $contactId): void
    {
        if ($key === null) {
            return;
        }

        try {
            Cache::put($key, $contactId, self::DUPLICATE_REQUEST_WINDOW);
        } catch (\Exception $e) {
            Log::warning('DealContactApiController: Failed to record duplicate-check contact id', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Release the idempotency window so a retry is not treated as a duplicate.
     */
    private function releaseRequest(?string $key): void
    {
        if ($key === null) {
            return;
        }

        try {
            Cache::forget($key);
        } catch (\Exception $e) {
            Log::warning('DealContactApiController: Failed to release duplicate-check key', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Resolve the contact id to hand back for a request rejected as a duplicate.
     *
     * Falls back to a read-only lookup when the original request is still in flight
     * and has not recorded its contact id yet.
     */
    private function duplicateRequestContactId(string $key, Request $request, int $companyId): ?int
    {
        try {
            $cached = Cache::get($key);
        } catch (\Exception $e) {
            $cached = null;
        }

        if (is_int($cached) && $cached > 0) {
            return $cached;
        }

        $leadId = $request->input('lead_id');

        if (is_numeric($leadId) && (int) $leadId > 0) {
            return (int) $leadId;
        }

        $email = $request->input('email');

        if (empty($email)) {
            return null;
        }

        $existingId = Lead::where('company_id', $companyId)
            ->where('client_email', $email)
            ->value('id');

        return $existingId !== null ? (int) $existingId : null;
    }

    /**
     * Create or update a contact.
     * If a contact exists by email, updates it. Otherwise, creates a new contact.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function createOrUpdateContact(CreateOrUpdateContactRequest $request)
    {
        try {
            return LeadObserver::withoutTimelineEvents(fn () => DB::transaction(function () use ($request) {
                $companyId = $request->header('X-COMPANY-ID');

                if (! $companyId) {
                    return Reply::error(__('messages.missingCompanyId'));
                }

                $companyId = (int) $companyId;
                $updateAgentIfExists = $request->boolean('update_agent_if_exists', false);
                $notify = $request->boolean('notify', false);

                // Check if contact already exists by email (most reliable identifier)
                $existingContact = null;
                if ($request->has('email') && ! empty($request->email)) {
                    $existingContact = Lead::where('company_id', $companyId)
                        ->where('client_email', $request->email)
                        ->first();
                }

                // If not found by email, check by name and email combination
                if (! $existingContact && $request->has('name') && $request->has('email') && ! empty($request->name) && ! empty($request->email)) {
                    $existingContact = Lead::where('company_id', $companyId)
                        ->where('client_name', $request->name)
                        ->where('client_email', $request->email)
                        ->first();
                }

                $isNewContact = ! $existingContact;
                $shouldFireLeadTrigger = false;
                $changeRecorder = app(LeadApiChangeRecorder::class);
                $before = $existingContact ? $changeRecorder->snapshot((int) $existingContact->id) : [];

                if ($isNewContact) {
                    // Create new contact
                    $contact = new Lead;
                    $contact->company_id = $companyId;
                    $contact->added_by = 1;
                    $contact->client_name = $request->name;
                    $contact->client_email = $request->email;
                    $contact->mobile = $request->phone;
                    $contact->gender = ($request->has('gender') && in_array($request->gender, ['male', 'female'])) ? $request->gender : null;

                    $sourceId = $this->companyLeadSourceId($request, $companyId);
                    if ($sourceId) {
                        $contact->source_id = $sourceId;
                    }

                    // Set lead_owner if provided (user_id directly, not agent_id)
                    if ($request->has('lead_owner_id') && ! empty($request->lead_owner_id)) {
                        $contact->lead_owner = $request->lead_owner_id;
                    }

                    $this->applyAddressAndDobToLead($contact, $request);
                    $this->applyLeadOptionalFields($contact, $request);
                    $this->applyLeadFields($contact, $request);
                    $this->applyReferralAgentToLead($contact, $request);
                    $this->saveContact($contact, $request, $notify);
                    $this->flushAssessmentFields($contact);
                    $this->applyLeadCategories($contact, $request);
                    $this->applyLeadCustomFields($contact, $request);
                    $contactId = $contact->id;
                    $this->logSkippedLeadFields($contactId);
                    $shouldFireLeadTrigger = true;
                } else {
                    // Existing contact: fill what is empty, never overwrite (see fillExistingContactBasics)
                    $updated = $this->fillExistingContactBasics($existingContact, $request, $this->companyLeadSourceId($request, $companyId));
                    // Fill lead_owner only when the lead has none (user_id directly, not agent_id)
                    if ($request->has('lead_owner_id') && ! empty($request->lead_owner_id)) {
                        if (! $existingContact->lead_owner && $updateAgentIfExists) {
                            $existingContact->lead_owner = $request->lead_owner_id;
                            $updated = true;
                        }
                    }
                    if ($this->applyLeadCategories($existingContact, $request)) {
                        $updated = true;
                    }
                    if ($this->applyAddressAndDobToLead($existingContact, $request)) {
                        $updated = true;
                    }
                    if ($this->applyLeadOptionalFields($existingContact, $request)) {
                        $updated = true;
                    }
                    if ($this->applyLeadFields($existingContact, $request)) {
                        $updated = true;
                    }
                    if ($updated) {
                        $this->saveContact($existingContact, $request, $notify);
                    }
                    $this->flushAssessmentFields($existingContact);
                    $customFieldsChanged = $this->applyLeadCustomFields($existingContact, $request);
                    $contactId = $existingContact->id;
                    $this->logSkippedLeadFields($contactId);
                    // A custom-field-only change (no core field touched) still
                    // counts as an update — otherwise lead_updated_api would
                    // never fire for it at all. Marketing-only writes do not.
                    $shouldFireLeadTrigger = $updated || $customFieldsChanged;
                }

                // Save UTM information if provided, then fire so a condition on
                // lead_marketing_* (or a merge tag) sees this request's final state.
                $this->saveUtmInfo($contactId, $request);

                // Timeline: LeadObserver's own events are suppressed for this request,
                // so these are the only lead events it records, observed save or not.
                $updatedFields = [];
                if ($isNewContact) {
                    $changeRecorder->recordCreated((int) $contactId, LeadApiChangeRecorder::CHANNEL_CONTACT_CREATE);
                } else {
                    $updatedFields = $changeRecorder->recordUpdated((int) $contactId, $before, LeadApiChangeRecorder::CHANNEL_CONTACT_CREATE);
                }

                try {
                    if ($shouldFireLeadTrigger) {
                        $this->fireLeadApiTrigger((int) $contactId, $isNewContact);
                    }
                } finally {
                    // An entry counts even when nothing on the lead changed: a returning lead coming
                    // back through a new channel is exactly what routing has to see. And even when a
                    // lead_*_api automation threw: the lead did come in through this channel.
                    $this->receiveLeadEntry($request, (int) $contactId, $companyId);
                }

                $savedContact = Lead::query()->find($contactId);
                $preferredContactTimes = $savedContact?->resolvedPreferredContactTimes() ?? [];

                return Reply::successWithData($isNewContact ? 'Contact created successfully' : 'Contact updated successfully', [
                    'contact_id' => $contactId,
                    'is_new' => $isNewContact,
                    'updated_fields' => $updatedFields,
                    'referred_by_agent_id' => $savedContact?->referred_by_agent_id,
                    'preferred_contact_times' => $preferredContactTimes,
                    'preferred_contact_time' => $preferredContactTimes[0] ?? null,
                    'skipped_lead_fields' => $this->skippedLeadFields,
                ]);
            }));
        } catch (\Exception $e) {
            Log::error('Error creating/updating contact via API', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'email' => $request->input('email'),
            ]);

            return Reply::error('Failed to create/update contact: ');
        }
    }

    /**
     * Checks if contact already exists by email, otherwise creates a new contact.
     *
     * Does not fire the via-API lead trigger — the caller fires once after
     * marketing (and on deal/create, the deal job) have been written.
     *
     * @return array{id: int, was_created: bool, should_fire: bool, before: array<string, mixed>}
     */
    private function resolveContact(Request $request, int $companyId): array
    {
        // Check if contact already exists by email (most reliable identifier)
        if ($request->has('email') && ! empty($request->email)) {
            $existingContact = Lead::where('company_id', $companyId)
                ->where('client_email', $request->email)
                ->first();

            if ($existingContact) {
                return $this->fillResolvedContact($existingContact, $request, $companyId);
            }
        }

        // Check by name and email combination as fallback
        if ($request->has('name') && $request->has('email') && ! empty($request->name) && ! empty($request->email)) {
            $existingContact = Lead::where('company_id', $companyId)
                ->where('client_name', $request->name)
                ->where('client_email', $request->email)
                ->first();

            if ($existingContact) {
                return $this->fillResolvedContact($existingContact, $request, $companyId);
            }
        }

        // Create new contact if not found
        $contact = new Lead;
        $contact->company_id = $companyId;
        $contact->added_by = 1;
        $contact->client_name = $request->name;
        $contact->client_email = $request->email;
        $contact->mobile = $request->phone;
        $contact->gender = ($request->has('gender') && in_array($request->gender, ['male', 'female'])) ? $request->gender : null;

        // Resolve and set source_id if provided
        $sourceId = $this->resolveSourceId($request, $companyId);
        if ($sourceId) {
            $contact->source_id = $sourceId;
        }
        $this->applyAddressAndDobToLead($contact, $request);
        $this->applyLeadOptionalFields($contact, $request);
        $this->applyReferralAgentToLead($contact, $request);
        app(LeadLifecycleStatusService::class)->applyDefaultIfMissing($contact);
        $contact->saveQuietly();
        $this->applyLeadCustomFields($contact, $request);

        return [
            'id' => (int) $contact->id,
            'was_created' => true,
            'should_fire' => true,
            'before' => [],
        ];
    }

    /**
     * Fill an existing contact matched by resolveContact(). Only empty fields are
     * filled; nothing already on the lead is overwritten.
     *
     * @return array{id: int, was_created: bool, should_fire: bool, before: array<string, mixed>}
     */
    private function fillResolvedContact(Lead $existingContact, Request $request, int $companyId): array
    {
        $before = app(LeadApiChangeRecorder::class)->snapshot((int) $existingContact->id);

        $updated = $this->fillExistingContactBasics($existingContact, $request, $this->resolveSourceId($request, $companyId));
        if ($this->applyAddressAndDobToLead($existingContact, $request)) {
            $updated = true;
        }
        if ($this->applyLeadOptionalFields($existingContact, $request)) {
            $updated = true;
        }
        if ($updated) {
            $existingContact->saveQuietly();
        }
        $customFieldsChanged = $this->applyLeadCustomFields($existingContact, $request);

        return [
            'id' => (int) $existingContact->id,
            'was_created' => false,
            'should_fire' => $updated || $customFieldsChanged,
            'before' => $before,
        ];
    }

    /**
     * Name, phone, gender and source on a contact the API matched: each is only
     * set when the lead has none, so a value already in the CRM always wins.
     *
     * @return bool True when an attribute was set on the in-memory lead (caller saves).
     */
    private function fillExistingContactBasics(Lead $contact, Request $request, ?int $sourceId): bool
    {
        $updated = false;

        if ($request->filled('name') && blank($contact->client_name)) {
            $contact->client_name = $request->name;
            $updated = true;
        }
        if ($request->filled('phone') && blank($contact->mobile)) {
            $contact->mobile = $request->phone;
            $updated = true;
        }
        if (! $contact->gender && in_array($request->input('gender'), ['male', 'female'], true)) {
            $contact->gender = $request->input('gender');
            $updated = true;
        }
        if ($sourceId && ! $contact->source_id) {
            $contact->source_id = $sourceId;
            $updated = true;
        }

        return $updated;
    }

    /**
     * lead_source_id from the request when it is one of this company's sources.
     */
    private function companyLeadSourceId(Request $request, int $companyId): ?int
    {
        if (! $request->filled('lead_source_id')) {
            return null;
        }

        $id = LeadSource::where('company_id', $companyId)
            ->where('id', $request->lead_source_id)
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Save a lead contact, optionally firing model observers for notifications.
     * Does not fire the "via API" automation trigger itself — callers fire it
     * (via fireLeadApiTrigger()) only after every write for this request
     * (categories, custom fields, marketing, and on deal/create the deal job)
     * has completed, so a condition evaluated from that trigger sees the
     * lead's final state rather than a partial one caught mid-write.
     */
    private function saveContact(Lead $contact, Request $request, bool $notify): void
    {
        if (! $contact->exists) {
            app(LeadLifecycleStatusService::class)->applyDefaultIfMissing($contact);
        }

        if (! $notify) {
            $contact->saveQuietly();

            return;
        }

        // LeadObserver::creating overwrites added_by when no authenticated user is present.
        if ($contact->added_by) {
            $request->merge(['added_by' => $contact->added_by]);
        }

        $contact->save();

        if ($contact->wasRecentlyCreated && $contact->lead_owner) {
            $this->notifyLeadOwnerOnCreate($contact);
        }
    }

    /**
     * Fire lead_created_api/lead_updated_api for a lead this controller just
     * wrote via the external API — independent of whether the write above
     * was quiet (saveQuietly() never fires LeadObserver, so the normal
     * lead_created/lead_updated triggers never see API writes at all) or a
     * real save() (which already fired those normal triggers separately;
     * this fires alongside them, not instead).
     *
     * Reloads the lead so related rows written on a different instance
     * (marketing) or after this object was last saved (lead_owner from the
     * deal job) are visible to conditions and merge tags. $wasCreated must
     * be captured before that reload — a fresh find() always has
     * wasRecentlyCreated = false.
     */
    private function fireLeadApiTrigger(int $leadId, bool $wasCreated): void
    {
        $lead = Lead::withoutGlobalScopes()->find($leadId);
        if (! $lead) {
            return;
        }

        $trigger = $wasCreated
            ? DealAutomation::TRIGGER_LEAD_CREATED_API
            : DealAutomation::TRIGGER_LEAD_UPDATED_API;

        app(DealAutomationService::class)->processLead($lead, $trigger);
    }

    /**
     * POST contact/entry: delivers an `entry` block for a contact the CRM already has, without touching
     * the contact. This is how OL re-sends an entry whose first delivery failed (the contact/create it
     * rode on was refused, or went without the block). Idempotent on `entry.uuid`: a re-send stores
     * nothing twice, and still finishes routing and the contact clock an earlier delivery could not.
     *
     * 404 when the contact is not in the company, 422 when the entry is malformed or could not be stored,
     * so OL records the reason instead of marking the entry delivered.
     */
    public function receiveEntry(Request $request)
    {
        $companyId = (int) $request->header('X-COMPANY-ID');
        if ($companyId <= 0) {
            return response()->json(['status' => 'error', 'message' => __('messages.missingCompanyId')], 400);
        }

        // Validated before the cast: (int) turns [99], "1oops" and 1.9 into a valid-looking id.
        $rawContactId = $request->input('contact_id');
        $contactId = (is_int($rawContactId) || (is_string($rawContactId) && ctype_digit($rawContactId)))
            ? (int) $rawContactId
            : 0;
        $entry = $request->input('entry');
        if ($contactId <= 0 || ! is_array($entry)) {
            return response()->json([
                'status' => 'error',
                'message' => 'contact_id and an entry block are required.',
            ], 422);
        }

        $contactExists = Lead::withoutGlobalScopes()->where('company_id', $companyId)->whereKey($contactId)->exists();
        if (! $contactExists) {
            return response()->json([
                'status' => 'error',
                'message' => "Contact {$contactId} was not found in this company.",
            ], 404);
        }

        $stored = app(LeadEntryIntakeService::class)->receive($contactId, $companyId, $entry);
        if (! $stored) {
            return response()->json([
                'status' => 'error',
                'message' => 'The entry is malformed or could not be stored.',
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'contact_id' => $contactId,
            'entry_id' => $stored->id,
            'entry_uuid' => $stored->ol_entry_uuid,
            'routed' => $stored->fresh()?->routed_at !== null,
        ], 200);
    }

    /**
     * Stores the `entry` block OL sent with this request (the channel the lead came in through) and
     * runs the automations it triggers. Never throws, and does nothing without an `entry`.
     */
    private function receiveLeadEntry(Request $request, int $leadId, int $companyId, bool $route = true): void
    {
        $entry = $request->input('entry');
        if (! is_array($entry)) {
            return;
        }

        app(LeadEntryIntakeService::class)->receive($leadId, $companyId, $entry, $route);
    }

    /**
     * Notify the assigned owner when a new lead is created via the API.
     */
    private function notifyLeadOwnerOnCreate(Lead $contact): void
    {
        $owner = $contact->leadOwner;
        if (! $owner) {
            return;
        }

        DB::afterCommit(function () use ($owner, $contact) {
            try {
                Notification::send($owner, new LeadOwnerAssigned($contact));
            } catch (\Throwable $e) {
                Log::error('Failed to notify lead owner after contact creation', [
                    'lead_id' => $contact->id,
                    'owner_id' => $owner->id,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    /**
     * Apply address fields, date_of_birth and the other core fields from the
     * request. Fill-only: a value is written only when the lead has none, so
     * the same helper is a plain "set" for a new lead and never overwrites an
     * existing one. Languages (the list or the single `language`) are
     * additive — incoming codes are added to the lead's list, none removed.
     * Returns true if any attribute was changed.
     */
    private function applyAddressAndDobToLead(Lead $lead, Request $request): bool
    {
        $updated = false;
        $fields = [
            'address' => 'address',
            'city' => 'city',
            'state' => 'state',
            'country' => 'country',
            'postal_code' => 'postal_code',
        ];
        foreach ($fields as $requestKey => $attribute) {
            if ($request->filled($requestKey) && blank($lead->getAttribute($attribute))) {
                $lead->setAttribute($attribute, $request->input($requestKey));
                $updated = true;
            }
        }

        $coreFieldsService = app(LeadCoreFieldsService::class);
        $corePayload = [];

        foreach (['date_of_birth', 'nationality', 'occupation'] as $field) {
            if ($request->filled($field) && blank($lead->getAttribute($field))) {
                $corePayload[$field] = $request->input($field);
            }
        }

        if ($request->filled('languages')) {
            $incoming = $request->input('languages');
            $incoming = is_array($incoming) ? $incoming : preg_split('/\s*,\s*/', (string) $incoming);
            $corePayload['languages'] = array_merge($lead->languages ?? [], $incoming);
        } elseif ($request->filled('language')) {
            // The website/backend send the visitor's single `language`. It is added
            // to the contact's languages; none already there are removed. Only a
            // configured language is stored, an unsupported code is ignored rather
            // than rejected so contact creation never fails over it.
            $languageCode = $coreFieldsService->supportedLanguageCode($request->input('language'));
            $languages = $lead->languages ?? [];
            if ($languageCode !== null && ! in_array($languageCode, $languages, true)) {
                $corePayload['languages'] = array_merge($languages, [$languageCode]);
            }
        }

        if ($corePayload !== []) {
            $before = $coreFieldsService->read($lead);
            $coreFieldsService->write($lead, $corePayload);

            if ($coreFieldsService->read($lead) !== $before) {
                $updated = true;
            }
        }

        return $updated;
    }

    /**
     * Apply optional lead classification fields (temperature, salutation,
     * preferred contact times, lifecycle status). Salutation and lifecycle
     * status are fill-only like applyAddressAndDobToLead(): set when the lead
     * has no value, never overwritten. Temperature refreshes on any new value.
     * Preferred contact times are additive — incoming slots are added to the
     * lead's list.
     * Returns true if any attribute was changed.
     * WhatsApp group membership is applied via saveUtmInfo (marketing record).
     */
    private function applyLeadOptionalFields(Lead $lead, Request $request): bool
    {
        $updated = false;

        // Temperature is recalculated by the backend, so it refreshes whenever a
        // different value arrives (the change lands on the timeline).
        if ($request->filled('temperature')) {
            $temperature = $request->input('temperature');
            $current = $lead->temperature?->value ?? $lead->temperature;
            if ((string) $current !== (string) $temperature) {
                $lead->temperature = $temperature;
                $updated = true;
            }
        }

        // How the visitor asked to be addressed. Only ever set from a non-empty,
        // valid value, and only when the contact has none yet.
        if ($request->filled('salutation') && blank($lead->salutation)) {
            $salutation = Salutation::tryFrom((string) $request->input('salutation'));
            if ($salutation) {
                $lead->salutation = $salutation;
                $updated = true;
            }
        }

        if ($this->addPreferredContactTimes($lead, $request)) {
            $updated = true;
        }

        if ($request->filled('lead_lifecycle_status_id') && ! $lead->lead_lifecycle_status_id) {
            $lead->lead_lifecycle_status_id = (int) $request->input('lead_lifecycle_status_id');
            $updated = true;
        }

        return $updated;
    }

    /** Fields from `lead_fields` the last request could not write, key => reason. */
    private array $skippedLeadFields = [];

    /**
     * Financial assessment writes from `lead_fields`, held until the lead is saved (a new contact has no
     * id when the fields are applied) and then stored in its draft by {@see flushAssessmentFields()}.
     *
     * @var array<string, array{type_key: string, value: float, mode: string, companions: array<string, mixed>}>
     */
    private array $pendingAssessmentFields = [];

    /**
     * Write `lead_fields` (native lead columns chosen in the backoffice) onto the lead, validated
     * against the live LeadFieldCatalog. Anything the catalog no longer offers, or a value of the
     * wrong type, is skipped and logged rather than failing the contact request.
     *
     * @return bool True when a field was set on the in-memory lead (caller saves).
     */
    private function applyLeadFields(Lead $lead, Request $request): bool
    {
        $this->skippedLeadFields = [];
        $this->pendingAssessmentFields = [];
        $input = $request->input('lead_fields');
        if (! is_array($input) || $input === []) {
            return false;
        }

        $result = app(LeadFieldWriter::class)->apply($lead, $input);
        $this->skippedLeadFields = $result['skipped'];
        $this->pendingAssessmentFields = $result['assessment'];

        return $result['changed'];
    }

    /**
     * Store the held `assessment.*` writes in the saved lead's open draft and report what could not
     * be written alongside the other skipped `lead_fields`. Never fails the contact request.
     */
    private function flushAssessmentFields(Lead $lead): void
    {
        if ($this->pendingAssessmentFields === []) {
            return;
        }

        $skipped = app(LeadFieldWriter::class)->applyAssessment($lead, $this->pendingAssessmentFields);
        $this->pendingAssessmentFields = [];

        if ($skipped !== []) {
            $this->skippedLeadFields = array_merge($this->skippedLeadFields, $skipped);
            Log::warning('DealContactApi: assessment fields skipped', ['lead_id' => $lead->id, 'skipped' => $skipped]);
        }
    }

    /**
     * Log what applyLeadFields() skipped. Called once the lead is saved: for a
     * newly created contact applyLeadFields() runs before the insert, so the
     * lead has no id yet and a warning logged there couldn't be correlated.
     */
    private function logSkippedLeadFields(int|string|null $leadId): void
    {
        if ($this->skippedLeadFields === []) {
            return;
        }

        Log::warning('DealContactApi: lead_fields skipped', [
            'lead_id' => $leadId,
            'skipped' => $this->skippedLeadFields,
        ]);
    }

    /**
     * Add preferred_contact_times (or the single preferred_contact_time) to the
     * lead's existing slots. Never removes a slot, so an empty value is a no-op.
     */
    private function addPreferredContactTimes(Lead $lead, Request $request): bool
    {
        $key = $request->exists('preferred_contact_times') ? 'preferred_contact_times' : 'preferred_contact_time';
        $incoming = PreferredContactTime::normalizeList($request->input($key));
        if ($incoming === []) {
            return false;
        }

        $current = $lead->resolvedPreferredContactTimes();
        $merged = PreferredContactTime::normalizeList(array_merge($current, $incoming));
        if ($merged === $current) {
            return false;
        }

        $lead->syncPreferredContactTimes($merged);

        return true;
    }

    /**
     * @return bool True when referred_by_agent_id was set on the in-memory lead (caller saves).
     */
    private function applyReferralAgentToLead(Lead $lead, Request $request): bool
    {
        if ($lead->referred_by_agent_id !== null) {
            return false;
        }

        $raw = $request->input('referral_agent_id');
        if ($raw === null || $raw === '' || ! is_numeric($raw)) {
            return false;
        }

        $agentId = app(DealAgentAssignmentService::class)->findLeadAgentIdForUser((int) $raw);
        if ($agentId === null) {
            return false;
        }

        $lead->referred_by_agent_id = $agentId;

        return true;
    }

    private function leadReferrerIdForCompany(int $contactId, int $companyId): ?int
    {
        $referrerId = Lead::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereKey($contactId)
            ->value('referred_by_agent_id');

        return $referrerId !== null ? (int) $referrerId : null;
    }

    /**
     * Upsert lead custom fields from lead_custom_fields (and custom_fields alias on contact create).
     * Format: {"131": "value", "132": ["a","b"]} — keys are custom field IDs.
     * Only Lead-group fields for the contact's company are accepted.
     *
     * @return bool True when a custom field value was actually written —
     *              lets callers decide whether a custom-field-only change
     *              (no core field touched) still counts as an update for
     *              firing lead_updated_api.
     */
    private function applyLeadCustomFields(Lead $lead, Request $request): bool
    {
        if (! $lead->id) {
            return false;
        }

        $payload = [];

        if ($request->has('lead_custom_fields') && is_array($request->input('lead_custom_fields'))) {
            $payload = $request->input('lead_custom_fields');
        }

        // Contact-only alias — deal create keeps custom_fields for deal CFs
        if ($request instanceof CreateOrUpdateContactRequest
            && $request->has('custom_fields')
            && is_array($request->input('custom_fields'))
        ) {
            $payload = array_replace($payload, $request->input('custom_fields'));
        }

        if ($payload === []) {
            return false;
        }

        $leadGroup = CustomFieldGroup::where('company_id', $lead->company_id)
            ->where('model', Lead::CUSTOM_FIELD_MODEL)
            ->first();

        if (! $leadGroup) {
            return false;
        }

        $allowedIds = CustomField::where('custom_field_group_id', $leadGroup->id)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $customFieldsData = [];
        foreach ($payload as $fieldId => $value) {
            $fieldId = (string) $fieldId;
            if ($value === null || ! in_array($fieldId, $allowedIds, true)) {
                continue;
            }
            $customFieldsData['field_'.$fieldId] = $value;
        }

        if ($customFieldsData === []) {
            return false;
        }

        $coreFieldsService = app(LeadCoreFieldsService::class);
        $filtered = $coreFieldsService->filterCustomFieldsFromPayload(
            ['custom_fields_data' => $customFieldsData],
            (int) $lead->company_id
        );
        $customFieldsData = app(LeadApiFieldMerger::class)->customFieldValues($lead, $filtered['custom_fields_data'] ?? []);

        if ($customFieldsData === []) {
            return false;
        }

        try {
            $lead->updateCustomFieldData($customFieldsData, $lead->company_id);

            return true;
        } catch (\Exception $e) {
            Log::error('DealContactApi: Error updating lead custom fields', [
                'lead_id' => $lead->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Save UTM information and marketing data to the contact's marketing record.
     */
    private function saveUtmInfo(int $contactId, Request $request): void
    {
        $contact = Lead::find($contactId);

        if (! $contact) {
            return;
        }

        $marketingPayload = [];

        // Extract UTM data from utmInfo object if present
        if ($request->has('utmInfo') && is_array($request->utmInfo)) {
            $utmInfo = $request->utmInfo;
            $marketingPayload = [
                'utm_source' => Arr::get($utmInfo, 'source') ?? Arr::get($utmInfo, 'utmSource'),
                'utm_medium' => Arr::get($utmInfo, 'medium') ?? Arr::get($utmInfo, 'utmMedium'),
                'utm_campaign' => Arr::get($utmInfo, 'utm_campaign')
                    ?? Arr::get($utmInfo, 'campaign')
                    ?? Arr::get($utmInfo, 'utmCampaign'),
                'utm_term' => Arr::get($utmInfo, 'term') ?? Arr::get($utmInfo, 'utmTerm'),
                'utm_content' => Arr::get($utmInfo, 'content') ?? Arr::get($utmInfo, 'utmContent'),
            ];
        }

        // Get Facebook and lead source tracking fields from root level only
        $rootLevelFields = [
            'facebook_click_id' => $request->input('facebook_click_id') ?? $request->input('facebookClickId'),
            'facebook_lead_id' => $request->input('facebook_lead_id') ?? $request->input('facebookLeadId'),
            'facebook_browser_id' => $request->input('facebook_browser_id') ?? $request->input('facebookBrowserId'),
            'user_agent' => $request->input('user_agent'),
            'ip_address' => $request->input('ip_address'),
        ];

        // Merge root level fields into marketing payload
        foreach ($rootLevelFields as $key => $value) {
            if ($value !== null) {
                $marketingPayload[$key] = $value;
            }
        }

        // Get engagement tracking fields
        $engagementFields = [
            'has_registered_for_the_webinar' => $request->input('has_registered_for_the_webinar'),
            'has_joined_the_facebook_group' => $request->input('has_joined_the_facebook_group'),
            'has_downloaded_the_ebook' => $request->input('has_downloaded_the_ebook'),
            'has_attended_the_webinar' => $request->input('has_attended_the_webinar'),
            'has_joined_the_whatsapp_group' => $request->input('has_joined_the_whatsapp_group'),
            'registered_for_zoom_meeting' => $request->input('registered_for_zoom_meeting'),
            'last_webinar_date' => $request->input('last_webinar_date'),
            'contact_score' => $request->input('contact_score'),
        ];

        // Merge engagement fields into marketing payload
        foreach ($engagementFields as $key => $value) {
            if ($value !== null) {
                // Convert boolean strings to actual booleans
                if (in_array($key, [
                    'has_registered_for_the_webinar',
                    'has_joined_the_facebook_group',
                    'has_downloaded_the_ebook',
                    'has_attended_the_webinar',
                    'has_joined_the_whatsapp_group',
                    'registered_for_zoom_meeting',
                ], true)) {
                    $marketingPayload[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
                }
                // Parse date fields properly
                elseif ($key === 'last_webinar_date') {
                    try {
                        $marketingPayload[$key] = \Carbon\Carbon::parse($value);
                    } catch (\Exception $e) {
                        Log::warning('DealContactApi: Invalid last_webinar_date format', [
                            'value' => $value,
                            'error' => $e->getMessage(),
                        ]);
                        // Skip invalid date instead of adding it
                    }
                } else {
                    $marketingPayload[$key] = $value;
                }
            }
        }

        // Remove null values to avoid overwriting existing data with null
        $marketingPayload = array_filter($marketingPayload, function ($value) {
            return $value !== null;
        });

        // UTM is first-touch: the first set is kept on lead_marketing, later sets are logged separately.
        [$utm, $marketingPayload] = app(LeadUtmService::class)->splitPayload($marketingPayload);
        app(LeadUtmService::class)->record($contact, $utm, 'api');

        $marketingPayload = $this->fillOnlyMarketingValues($contactId, $marketingPayload);

        if (! empty($marketingPayload)) {
            $contact->marketing()->updateOrCreate(
                ['lead_id' => $contactId],
                $marketingPayload
            );
        }
    }

    /**
     * Fill-only for the marketing record: a value is kept only when the stored
     * one is empty. Engagement flags only ever move to true — an incoming true
     * sets a stored false, an incoming false never clears a stored true.
     * contact_score and last_webinar_date are recalculated by the backend and
     * refresh on every push (the change lands on the timeline).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function fillOnlyMarketingValues(int $contactId, array $payload): array
    {
        $stored = LeadMarketing::where('lead_id', $contactId)->first();
        if (! $stored) {
            return $payload;
        }

        $result = [];
        foreach ($payload as $key => $value) {
            $current = $stored->getAttribute($key);

            if (in_array($key, ['contact_score', 'last_webinar_date'], true)) {
                $result[$key] = $value;

                continue;
            }

            if (is_bool($value)) {
                if ($current === null || ($value && $current !== true)) {
                    $result[$key] = $value;
                }

                continue;
            }

            if (blank($current)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * Resolve source_id from source_name, source_id, or lead_source_id.
     */
    private function resolveSourceId(Request $request, int $companyId): ?int
    {
        // Check for lead_source_id first (most explicit)
        if ($request->has('lead_source_id') && ! empty($request->lead_source_id)) {
            $source = LeadSource::where('company_id', $companyId)
                ->where('id', $request->lead_source_id)
                ->first();

            if ($source) {
                return $source->id;
            }
        }

        // If source_id is provided directly, validate and return it
        if ($request->has('source_id') && ! empty($request->source_id)) {
            $source = LeadSource::where('company_id', $companyId)
                ->where('id', $request->source_id)
                ->first();

            if ($source) {
                return $source->id;
            }
        }

        // If source_name is provided, find or create by name (type field)
        if ($request->has('source_name') && ! empty($request->source_name)) {
            $source = LeadSource::firstOrCreate(
                [
                    'company_id' => $companyId,
                    'type' => $request->source_name,
                ],
                [
                    'type' => $request->source_name,
                ]
            );

            return $source->id;
        }

        // Also check for 'source' field (alternative name)
        if ($request->has('source') && ! empty($request->source)) {
            // Check if it's numeric (ID) or string (name)
            if (is_numeric($request->source)) {
                $source = LeadSource::where('company_id', $companyId)
                    ->where('id', $request->source)
                    ->first();

                if ($source) {
                    return $source->id;
                }
            } else {
                // Treat as name
                $source = LeadSource::firstOrCreate(
                    [
                        'company_id' => $companyId,
                        'type' => $request->source,
                    ],
                    [
                        'type' => $request->source,
                    ]
                );

                return $source->id;
            }
        }

        return null;
    }

    /**
     * Additive: lead_category_ids / lead_category_id are added to the lead's
     * categories; none are removed and the primary category stays first.
     */
    private function applyLeadCategories(Lead $contact, Request $request): bool
    {
        if (! $contact->id) {
            return false;
        }

        $requested = $this->normalizeLeadCategoryIdsFromRequest($request) ?? [];
        if ($requested === []) {
            return false;
        }

        $current = $contact->categories()->pluck('lead_category.id')->map(fn ($id) => (int) $id)->all();
        if ($contact->category_id) {
            array_unshift($current, (int) $contact->category_id);
        }
        $current = array_values(array_unique($current));

        $merged = array_values(array_unique(array_merge($current, $requested)));
        if ($merged === $current) {
            return false;
        }

        $contact->syncCategories($merged);

        return true;
    }

    /**
     * @return list<int>|null
     */
    private function normalizeLeadCategoryIdsFromRequest(Request $request): ?array
    {
        if ($request->has('lead_category_ids')) {
            $raw = $request->input('lead_category_ids', []);
            if (! is_array($raw)) {
                $raw = $raw === null || $raw === '' ? [] : [$raw];
            }

            return array_values(array_unique(array_filter(
                array_map(static fn ($id) => $id === null || $id === '' ? null : (int) $id, $raw),
                static fn ($id) => $id !== null && $id > 0
            )));
        }

        if ($request->has('lead_category_id')) {
            $id = $request->input('lead_category_id');

            return $id === null || $id === '' ? [] : [(int) $id];
        }

        return null;
    }
}
