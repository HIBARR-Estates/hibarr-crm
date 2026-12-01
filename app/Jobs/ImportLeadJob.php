<?php

namespace App\Jobs;

use App\Models\Lead;
use App\Models\LeadAgent;
use App\Models\LeadCategory;
use App\Models\LeadLifecycleStatus;
use App\Models\LeadNote;
use App\Models\LeadSource;
use App\Models\User;
use App\Scopes\CompanyScope;
use App\Traits\ExcelImportable;
use App\Traits\RecordsCrmEvents;
use App\Traits\UniversalSearchTrait;
use Exception;
use Illuminate\Bus\Batchable;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;

class ImportLeadJob implements ShouldQueue
{

    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels, UniversalSearchTrait;
    use ExcelImportable;
    use RecordsCrmEvents;
    use DetectsConcurrencyErrors;

    private $row;
    private $columns;
    private $company;
    private $importingUserId;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct($row, $columns, $company = null)
    {
        $this->row = $row;
        $this->columns = $columns;
        $this->company = $company;
        $this->importingUserId = user()?->id;
    }

    private function hasValue(string $column): bool
    {
        if (! $this->isColumnExists($column)) {
            return false;
        }

        $value = $this->getColumnValue($column);

        return $value !== null && trim((string) $value) !== '';
    }

    /**
     * The lead's name: the name cell, or the email when the name is blank (leads.client_name is NOT NULL).
     * Null when both are blank, in which case the row cannot be imported.
     */
    private function resolveLeadName(mixed $name, string $email): ?string
    {
        $name = trim((string) $name);

        if ($name !== '') {
            return $name;
        }

        return $email !== '' ? $email : null;
    }

    /**
     * Excel hands numeric cells back as ints/floats ("7", 7, 7.0, "7.0"); accept those, reject anything else.
     */
    private function normalizeIdCell(mixed $value): ?string
    {
        $value = trim((string) $value);

        // Plain positive integers only, optionally with a ".0" tail Excel adds to numeric cells.
        // No signs or exponents ("+7", "7e2").
        if (preg_match('/^(\d+)(?:\.0+)?$/', $value, $m) && (int) $m[1] > 0) {
            return (string) (int) $m[1];
        }

        return null;
    }

    /**
     * Strip spaces, underscores and hyphens from a phone number cell ("+49 151-234_567" => "+49151234567").
     */
    private function cleanPhone(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $cleaned = preg_replace('/[\s_\-]+/u', '', (string) $value);

        return $cleaned === '' ? null : $cleaned;
    }

    /**
     * Record that a user-id cell could not be resolved; the lead is still imported with the field left empty.
     */
    private function warnUnresolved(string $column): void
    {
        \Illuminate\Support\Facades\Log::warning("Lead import: could not resolve {$column}; importing the lead without it", [
            'column' => $column,
            'value' => $this->getColumnValue($column),
            'company_id' => $this->company?->id,
        ]);
    }

    /**
     * Resolve a user-id cell to an existing user in the company, or null.
     */
    private function resolveUserId(string $column): ?int
    {
        if (! $this->hasValue($column)) {
            return null;
        }

        $id = $this->normalizeIdCell($this->getColumnValue($column));

        if ($id === null) {
            return null;
        }

        return User::withoutGlobalScope(CompanyScope::class)
            ->where('id', (int) $id)
            ->where('company_id', $this->company?->id)
            ->value('id');
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        $leadCount = Session::get('total_leads');
        $leadCount++;
        info($leadCount);
        Session::put('total_leads', $leadCount);

        if ($this->isColumnExists('name')) {

            $rawEmail = $this->isColumnExists('email') ? $this->getColumnValue('email') : null;
            $emailForDupCheck = $rawEmail !== null && $rawEmail !== '' ? trim((string) $rawEmail) : '';

            // Neither a name nor an email: nothing to identify the lead by.
            $leadName = $this->resolveLeadName($this->getColumnValue('name'), $emailForDupCheck);

            if ($leadName === null) {
                $this->failJob(__('messages.invalidData'));

                return;
            }

            if ($emailForDupCheck !== '') {
                if (! $this->isEmailValid($emailForDupCheck)) {
                    $this->failJob(__('messages.invalidData'));

                    return;
                }

                $lead = Lead::where('client_email', $emailForDupCheck)->where('company_id', $this->company?->id)->first();
                $user = User::where('email', $emailForDupCheck)->first();

                if ($lead || $user) {
                    $this->failJobWithMessage(__('messages.duplicateEntryForEmail') . $emailForDupCheck);

                    return;
                }
            }

            // added_by / lead_owner / referred_by cells hold a user id. The first two are user ids on
            // the lead; referred_by is stored as the matching LeadAgent id.
            $addedById = $this->resolveUserId('added_by');
            $leadOwnerId = $this->resolveUserId('lead_owner');
            $referredByAgentId = null;

            if ($this->hasValue('referred_by')) {
                $referredByRaw = $this->normalizeIdCell($this->getColumnValue('referred_by'));

                // Digit-only, like resolveUserId(): "42oops" must not resolve to user 42's agent.
                $referredByAgentId = $referredByRaw !== null
                    ? LeadAgent::withoutGlobalScope(CompanyScope::class)
                        ->where('user_id', (int) $referredByRaw)
                        ->where('company_id', $this->company?->id)
                        ->value('id')
                    : null;

                if (! $referredByAgentId) {
                    $this->warnUnresolved('referred_by');
                }
            }

            // An unresolvable owner / added-by must not cost us the lead: import it with the field empty.
            if ($this->hasValue('added_by') && ! $addedById) {
                $this->warnUnresolved('added_by');
            }

            if ($this->hasValue('lead_owner') && ! $leadOwnerId) {
                $this->warnUnresolved('lead_owner');
            }

            for ($attempt = 1; ; $attempt++) {
                DB::beginTransaction();
                Session::put('is_imported', true);
                try {

                    $leadSource = null;

                    if ($this->isColumnExists('source') && $this->company?->id) {
                        $leadSource = LeadSource::resolveFromText($this->company->id, $this->getColumnValue('source'));
                    }

                    $leadCategory = null;

                    if ($this->isColumnExists('category') && $this->company?->id) {
                        $leadCategory = LeadCategory::resolveFromText($this->company->id, $this->getColumnValue('category'));
                    }

                    $lifecycleStatus = null;

                    if ($this->isColumnExists('lifecycle_status') && $this->company?->id) {
                        $lifecycleStatus = LeadLifecycleStatus::resolveFromText(
                            $this->company->id,
                            $this->getColumnValue('lifecycle_status')
                        );
                    }

                    $lead = new Lead();
                    $lead->company_id = $this->company?->id;
                    $lead->client_name = $leadName;
                    $lead->client_email = $emailForDupCheck !== '' ? $emailForDupCheck : null;
                    $salutationValue = $this->isColumnExists('salutation') ? strtolower(trim((string) $this->getColumnValue('salutation'))) : null;
                    $salutationEnum = $salutationValue ? \App\Enums\Salutation::tryFrom($salutationValue) : null;
                    $lead->salutation = $salutationEnum?->value;
                    $genderValue = $this->isColumnExists('gender') ? strtolower(trim($this->getColumnValue('gender'))) : null;
                    $lead->gender = ($genderValue && in_array($genderValue, ['male', 'female'])) ? $genderValue : null;
                    $lead->note = $this->isColumnExists('note') ? $this->getColumnValue('note') : null;
                    $lead->company_name = $this->isColumnExists('company_name') ? $this->getColumnValue('company_name') : null;
                    $lead->website = $this->isColumnExists('website')
                        ? $this->getColumnValue('website')
                        : ($this->isColumnExists('company_website') ? $this->getColumnValue('company_website') : null);
                    $lead->mobile = $this->isColumnExists('mobile') ? $this->cleanPhone($this->getColumnValue('mobile')) : null;
                    $lead->office = $this->cleanPhone(
                        $this->isColumnExists('office_phone')
                            ? $this->getColumnValue('office_phone')
                            : ($this->isColumnExists('office')
                                ? $this->getColumnValue('office')
                                : ($this->isColumnExists('company_phone') ? $this->getColumnValue('company_phone') : null))
                    );
                    $lead->country = $this->isColumnExists('country') ? $this->getColumnValue('country') : null;
                    $lead->state = $this->isColumnExists('state') ? $this->getColumnValue('state') : null;
                    $lead->city = $this->isColumnExists('city') ? $this->getColumnValue('city') : null;
                    $lead->postal_code = $this->isColumnExists('postal_code') ? $this->getColumnValue('postal_code') : null;
                    $lead->address = $this->isColumnExists('address') ? $this->getColumnValue('address') : null;
                    $lead->source_id = $leadSource?->id;
                    $lead->category_id = $leadCategory?->id;
                    // Leave unset (null) when the cell is blank or doesn't match a known
                    // status — LeadObserver will fill in the company's default status.
                    $lead->lead_lifecycle_status_id = $lifecycleStatus?->id;
                    $lead->lead_owner = $leadOwnerId;
                    $lead->referred_by_agent_id = $referredByAgentId;

                    $leads = Session::get('leads', []);

                    $leads[] = [
                        'lead_name'  => $lead->client_name,
                        'email' => $lead->client_email,
                    ];

                    info($leads);
                    Session::put('leads', $leads);

                    $lead->save();

                    // LeadObserver::creating() stamps added_by with the current user; apply the imported value after.
                    if ($addedById) {
                        Lead::withoutGlobalScopes()->whereKey($lead->id)->update(['added_by' => $addedById]);
                        $lead->added_by = $addedById;
                    }

                    if ($leadCategory) {
                        $lead->syncCategories([(int) $leadCategory->id]);
                    }

                    $notesValue = $this->isColumnExists('notes') ? $this->getColumnValue('notes') : null;
                    if ($notesValue !== null && trim((string) $notesValue) !== '') {
                        $note = new LeadNote();
                        $note->lead_id = $lead->id;
                        $note->title = 'Imported note';
                        $note->details = trim_editor((string) $notesValue);
                        $note->type = 0;
                        $importingUserId = $this->importingUserId;
                        if ($importingUserId !== null) {
                            $note->added_by = $importingUserId;
                            $note->last_updated_by = $importingUserId;
                        }
                        $note->save();

                        $this->recordCrmEvent('lead_updated', $lead, [
                            'metadata' => [
                                'action' => 'note_added',
                                'comment' => 'Note added: Imported note',
                                'note_id' => $note->id,
                                'note_title' => $note->title,
                                'note_type' => 'public',
                            ],
                            'user_id' => $importingUserId,
                        ]);
                    }

                    // Log search
                    $this->logSearchEntry($lead->id, $lead->client_name, 'lead-contact', 'lead', $lead->company_id);

                    if (!is_null($lead->client_email)) {
                        $this->logSearchEntry($lead->id, $lead->client_email, 'lead-contact', 'lead', $lead->company_id);
                    }

                    if (!is_null($lead->company_name)) {
                        $this->logSearchEntry($lead->id, $lead->company_name, 'lead-contact', 'lead', $lead->company_id);
                    }

                    DB::commit();
                } catch (Exception $e) {
                    DB::rollBack();
                    // Two workers inserting at once (e.g. the in-request slice and a background worker) can
                    // deadlock on lead_contact_methods; MySQL asks us to retry the transaction.
                    if ($attempt < 3 && $this->causedByConcurrencyError($e)) {
                        usleep(250000 * $attempt);

                        continue;
                    }

                    $this->failJobWithMessage($e->getMessage());
                }

                break;
            }
        }
        else {
            $this->failJob(__('messages.invalidData'));
        }


    }

}

