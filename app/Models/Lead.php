<?php

namespace App\Models;

use App\Casts\PreferredContactTimeCast;
use App\Enums\AgeRange;
use App\Enums\ContactType;
use App\Enums\Gender;
use App\Enums\LeadTemperature;
use App\Enums\PreferredContactTime;
use App\Enums\Salutation;
use App\Scopes\ActiveScope;
use App\Services\Visibility\Ability;
use App\Services\Visibility\LeadAccess;
use App\Support\LeadLocaleResolver;
use App\Traits\CustomFieldsTrait;
use App\Traits\HasCompany;
use App\Traits\HasDynamicTranslations;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;

/**
 * App\Models\Lead
 *
 * @property int $id
 * @property int|null $client_id
 * @property int|null $source_id
 * @property int|null $referred_by_agent_id
 * @property int|null $status_id
 * @property int|null $lead_lifecycle_status_id
 * @property \App\Enums\LeadTemperature|null $temperature
 * @property array|null $languages
 * @property string|null $primary_language
 * @property \Illuminate\Support\Carbon|null $assigned_at
 * @property \Illuminate\Support\Carbon|null $first_contacted_at
 * @property-read \App\Models\LeadAgent|null $referredByAgent
 * @property int $column_priority
 * @property int|null $agent_id
 * @property string|null $company_name
 * @property string|null $website
 * @property string|null $address
 * @property string|null $salutation
 * @property string $client_name
 * @property string $client_email
 * @property string|null $image
 * @property string|null $mobile
 * @property string|null $cell
 * @property string|null $office
 * @property string|null $city
 * @property string|null $state
 * @property string|null $country
 * @property string|null $postal_code
 * @property \Illuminate\Support\Carbon|null $date_of_birth
 * @property int|null $age
 * @property string|null $age_range
 * @property string|null $preferred_contact_time
 * @property string|null $note
 * @property string $next_follow_up
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property int|null $merged_into_lead_id
 * @property float|null $value
 * @property float|null $total_value
 * @property int|null $currency_id
 * @property int|null $category_id
 * @property int|null $added_by
 * @property int|null $last_updated_by
 * @property int|null $lead_owner
 * @property string|null $client_whatsapp
 * @property string|null $client_telegram
 * @property string|null $client_instagram
 * @property-read \App\Models\User|null $client
 * @property-read \App\Models\Currency|null $currency
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\DealFile[] $files
 * @property-read int|null $files_count
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\DealFollowUp[] $follow
 * @property-read int|null $follow_count
 * @property-read \App\Models\DealFollowUp|null $followup
 * @property-read mixed $extras
 * @property-read mixed $icon
 * @property-read mixed $image_url
 * @property-read \App\Models\LeadAgent|null $leadAgent
 * @property-read \App\Models\LeadSource|null $leadSource
 * @property-read \App\Models\LeadStatus|null $leadStatus
 * @property-read \Illuminate\Notifications\DatabaseNotificationCollection|\Illuminate\Notifications\DatabaseNotification[] $notifications
 * @property-read int|null $notifications_count
 *
 * @method static \Database\Factories\LeadFactory factory(...$parameters)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder|Lead newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder|Lead query()
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereAddedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereAgentId($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereCategoryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereCell($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereCity($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereClientEmail($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereClientId($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereClientName($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereColumnPriority($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereCompanyName($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereCountry($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereCurrencyId($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereLastUpdatedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereMobile($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereNextFollowUp($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereNote($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereOffice($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead wherePostalCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereDateOfBirth($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereSalutation($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereSourceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereState($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereStatusId($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereValue($value)
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereWebsite($value)
 *
 * @property string|null $hash
 * @property-read \App\Models\LeadCategory|null $category
 *
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereHash($value)
 *
 * @property int|null $company_id
 * @property-read \App\Models\Company|null $company
 *
 * @method static \Illuminate\Database\Eloquent\Builder|Lead whereCompanyId($value)
 *
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Product> $products
 * @property-read int|null $products_count
 * @property-read int|null $follow_up_date_next
 * @property-read int|null $follow_up_date_past
 *
 * @mixin \Eloquent
 */
class Lead extends BaseModel
{
    use CustomFieldsTrait;
    use HasCompany;
    use HasDynamicTranslations;
    use HasFactory, Notifiable;
    use SoftDeletes;

    /**
     * Fields eligible for dynamic translation background processing.
     *
     * @var array<int, string>
     */
    public array $translatableFields = [
        'client_name',
        'company_name',
        'note',
    ];

    protected $hidden = ['pivot'];

    const CUSTOM_FIELD_MODEL = 'App\Models\Lead';

    protected $appends = ['image_url', 'client_name_salutation', 'mobile_with_phonecode', 'office_phone_formatted', 'lead_lifecycle_status'];

    protected $casts = [
        'salutation' => \App\Casts\NullableEnumCast::class.':'.Salutation::class,
        'type' => ContactType::class,
        'gender' => Gender::class,
        'date_of_birth' => 'date',
        'age' => 'integer',
        'age_range' => AgeRange::class,
        'temperature' => LeadTemperature::class,
        'preferred_contact_time' => PreferredContactTimeCast::class,
        'preferred_contact_times' => 'array',
        'languages' => 'array',
        'assigned_at' => 'datetime',
        'first_contacted_at' => 'datetime',
        'remind_at' => 'datetime',
        'reminders' => 'array',
    ];

    /**
     * The partner/agent who introduced this lead — distinct from agent_id/lead_owner,
     * which is whoever works it. Drives partner commission attribution.
     */
    public function referredByAgent(): BelongsTo
    {
        return $this->belongsTo(LeadAgent::class, 'referred_by_agent_id');
    }

    public function leadFlightItineraries()
    {
        return $this->hasMany(LeadFlightItinerary::class);
    }

    public function contactMethods(): HasMany
    {
        return $this->hasMany(LeadContactMethod::class, 'lead_id');
    }

    public function getImageUrlAttribute()
    {
        if (! empty($this->image)) {
            return asset_url_local_s3('lead-avatar/'.$this->image);
        }

        $gravatarHash = ! is_null($this->client_email) ? md5(strtolower(trim($this->client_email))) : '';

        return 'https://www.gravatar.com/avatar/'.$gravatarHash.'.png?s=200&d=mp';
    }

    public function clientNameSalutation(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => ($this->salutation ? $this->salutation->label($this->salutationLocale()).' ' : '').$this->client_name
        );
    }

    /**
     * The locale to render this lead's salutation in: its own language when it
     * has one, otherwise null (the viewer's locale, as before). Deliberately
     * does not fall back to the company locale: this runs for every lead in a
     * list, and that fallback loads the company relation.
     */
    private function salutationLocale(): ?string
    {
        $code = LeadLocaleResolver::preferredLanguageCode($this);

        return $code === null ? null : LeadLocaleResolver::toAppLocale($code);
    }

    /**
     * Preferred email/UI locale from the lead's languages list (falls back to company locale).
     */
    public function getLocaleAttribute(): string
    {
        if (! $this->relationLoaded('company')) {
            $this->loadMissing('company');
        }

        return LeadLocaleResolver::resolve($this, $this->company);
    }

    public function getMobileWithPhoneCodeAttribute()
    {
        if (empty($this->mobile)) {
            return '--';
        }

        // Try to decode JSON (mobile may be stored as JSON from antd-phone-input or legacy format)
        $decoded = json_decode($this->mobile, true);

        if (is_array($decoded)) {
            // antd-phone-input format: {countryCode, areaCode, phoneNumber, isoCode}
            if (isset($decoded['countryCode']) && isset($decoded['phoneNumber'])) {
                $parts = array_filter([
                    $decoded['countryCode'],
                    $decoded['areaCode'] ?? '',
                    $decoded['phoneNumber'],
                ]);

                return '+'.implode('', $parts);
            }

            // Legacy format: {phone, country_code, country_identifier}
            if (isset($decoded['phone'])) {
                $cleanPhone = preg_replace('/[^0-9]/', '', $decoded['phone']);

                return ! empty($cleanPhone) ? '+'.$cleanPhone : '--';
            }

            return '--';
        }

        // Plain string phone number
        $cleanPhone = preg_replace('/[^0-9]/', '', $this->mobile);

        if (empty($cleanPhone)) {
            return '--';
        }

        return '+'.$cleanPhone;
    }

    public function getOfficePhoneFormattedAttribute()
    {
        if (empty($this->office)) {
            return '--';
        }

        // Clean the phone number (remove all non-numeric characters)
        $cleanPhone = preg_replace('/[^0-9]/', '', $this->office);

        // If the phone number is empty after cleaning, return --
        if (empty($cleanPhone)) {
            return '--';
        }

        // Add + prefix to match mobile phone format
        return '+'.$cleanPhone;
    }

    /**
     * Get the 2-letter ISO country code from the stored country value (nicename, iso, or iso3).
     */
    public function getCountryIsoAttribute(): ?string
    {
        if (empty($this->country)) {
            return null;
        }

        $countryValue = trim($this->country);

        // Already 2-letter ISO (uppercase or lowercase)
        if (strlen($countryValue) === 2) {
            return strtoupper($countryValue);
        }

        $countries = \Illuminate\Support\Facades\Cache::remember('countries_list', 3600, fn () => Country::all());

        $match = $countries->first(function ($c) use ($countryValue) {
            return strcasecmp($c->nicename, $countryValue) === 0
                || strcasecmp($c->name ?? '', $countryValue) === 0
                || strcasecmp($c->iso3 ?? '', $countryValue) === 0
                || strcasecmp($c->iso, $countryValue) === 0;
        });

        return $match ? strtoupper($match->iso) : null;
    }

    /**
     * Route notifications for the mail channel.
     *
     * @param  \Illuminate\Notifications\Notification  $notification
     * @return string
     */
    // phpcs:ignore
    public function routeNotificationForMail($notification)
    {
        return $this->client_email;
    }

    public function leadSource(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'source_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(LeadCategory::class, 'category_id');
    }

    /** Which team or channel brought the lead in (set by the marketing lead flow). */
    public function origin(): BelongsTo
    {
        return $this->belongsTo(LeadOrigin::class, 'lead_origin_id');
    }

    /**
     * Taxonomy categories attached to this lead (many).
     * `category_id` remains the primary/first category for legacy callers.
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(
            LeadCategory::class,
            'lead_lead_category',
            'lead_id',
            'lead_category_id'
        )->withTimestamps();
    }

    /**
     * Replace the lead's categories and keep scalar category_id in sync
     * (first selected id, or null when empty).
     *
     * @param  array<int|string|null>  $categoryIds
     */
    public function syncCategories(array $categoryIds): void
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id) => $id === null || $id === '' ? null : (int) $id, $categoryIds),
            static fn ($id) => $id !== null && $id > 0
        )));

        $this->categories()->sync($ids);

        $primary = $ids[0] ?? null;
        if ((int) ($this->category_id ?? 0) !== (int) ($primary ?? 0)) {
            $this->category_id = $primary;
            // Avoid observer cascades / double work when only the scalar mirror changed.
            $this->saveQuietly();
        }

        $this->unsetRelation('categories');
        $this->unsetRelation('category');
    }

    /**
     * Replace preferred contact times and keep scalar preferred_contact_time in sync
     * (first selected slug, or null when empty).
     *
     * @param  list<string>|array<int, string|null>|mixed  $times
     */
    public function syncPreferredContactTimes(mixed $times): void
    {
        $normalized = PreferredContactTime::normalizeList($times);

        $this->preferred_contact_times = $normalized;
        $this->preferred_contact_time = $normalized[0] ?? null;
    }

    /**
     * @return list<string>
     */
    public function resolvedPreferredContactTimes(): array
    {
        $stored = $this->preferred_contact_times;
        if (is_array($stored) && $stored !== []) {
            return PreferredContactTime::normalizeList($stored);
        }

        return PreferredContactTime::normalizeList(
            $this->preferred_contact_time?->value ?? $this->preferred_contact_time
        );
    }

    /**
     * Normalize preferred contact times for JSON/Inertia/API payloads.
     */
    public function exposePreferredContactTimesForFrontend(): void
    {
        $this->preferred_contact_times = $this->resolvedPreferredContactTimes();
        if ($this->preferred_contact_time instanceof PreferredContactTime) {
            $this->preferred_contact_time = $this->preferred_contact_time->value;
        }
    }

    /**
     * Apply preferred contact time(s) from an HTTP request onto a lead.
     */
    public static function applyPreferredContactTimesFromRequest(Lead $lead, \Illuminate\Http\Request $request): bool
    {
        if ($request->exists('preferred_contact_times')) {
            $incoming = PreferredContactTime::normalizeList($request->input('preferred_contact_times', []));
            $current = $lead->resolvedPreferredContactTimes();

            if ($incoming === $current) {
                return false;
            }

            $lead->syncPreferredContactTimes($incoming);

            return true;
        }

        if (! $request->exists('preferred_contact_time')) {
            return false;
        }

        $incoming = PreferredContactTime::normalizeList($request->input('preferred_contact_time'));
        $current = $lead->resolvedPreferredContactTimes();

        if ($incoming === $current) {
            return false;
        }

        $lead->syncPreferredContactTimes($incoming);

        return true;
    }

    public function note(): BelongsTo
    {
        return $this->belongsTo(LeadNote::class, 'lead_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_id');
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by')->withoutGlobalScope(ActiveScope::class);
    }

    public function leadOwner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lead_owner')->withoutGlobalScope(ActiveScope::class);
    }

    public function relationshipManagers(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'lead_relationship_managers',
            'lead_id',
            'user_id'
        )->withPivot(['source', 'can_see_commission', 'assigned_by'])->withTimestamps();
    }

    public function marketing(): HasOne
    {
        return $this->hasOne(LeadMarketing::class, 'lead_id');
    }

    /** Every UTM set the lead has arrived with, oldest first (the first is the first touch). */
    public function utmTouches(): HasMany
    {
        return $this->hasMany(LeadUtmTouch::class, 'lead_id')->orderBy('id');
    }

    public function lifecycleStatus(): BelongsTo
    {
        return $this->belongsTo(LeadLifecycleStatus::class, 'lead_lifecycle_status_id');
    }

    /**
     * Alias so the frontend (which reads `lead_lifecycle_status`) gets the
     * `lifecycleStatus` relation under the key it expects. Only returns
     * something when the relation has already been eager-loaded — this is
     * appended to every Lead's serialization, so it must never trigger a
     * fresh lazy-load query (that would be an N+1 on every place a Lead
     * gets serialized without explicitly eager-loading lifecycleStatus).
     */
    public function getLeadLifecycleStatusAttribute()
    {
        return $this->relationLoaded('lifecycleStatus') ? $this->lifecycleStatus : null;
    }

    public function qualifications(): HasMany
    {
        return $this->hasMany(LeadQualification::class, 'lead_id');
    }

    public function financialAssessments(): HasMany
    {
        return $this->hasMany(FinancialAssessment::class, 'lead_id')->orderByDesc('as_of_date')->orderByDesc('id');
    }

    /** The lead's current final assessment (at most one; see financial_assessments.current_lead_id). */
    public function currentFinancialAssessment(): HasOne
    {
        return $this->hasOne(FinancialAssessment::class, 'lead_id')
            ->where('status', \App\Enums\FinancialAssessmentStatus::Final->value);
    }

    public function financialSummary(): HasOne
    {
        return $this->hasOne(LeadFinancialSummary::class, 'lead_id');
    }

    public function activeQualification(): HasOne
    {
        return $this->hasOne(LeadQualification::class, 'lead_id')
            ->where('status', \App\Enums\QualificationStatus::InProgress->value)
            ->latestOfMany('started_at');
    }

    public static function allLeads($contactId = null)
    {
        // Retrieve user's lead view permission
        $viewLeadPermission = user()->permission('view_lead');

        // If the user has no permission to view leads
        if ($viewLeadPermission === 'none') {
            return collect();
        }

        // Initialize lead query
        $leadsQuery = Lead::select('*')->orderBy('client_name');

        if ($viewLeadPermission == 'owned') {
            LeadAccess::applyOwned($leadsQuery, user(), Ability::View);
        }

        if ($viewLeadPermission == 'added') {
            $leadsQuery = $leadsQuery->where('added_by', user()->id);
        }

        if ($viewLeadPermission == 'both') {
            $leadsQuery = $leadsQuery->where(function ($query) {
                LeadAccess::applyOwned($query, user(), Ability::View);
                $query->orWhere('leads.added_by', user()->id);
            });
        }

        // Apply contact ID filter if provided
        if ($contactId) {
            $leadsQuery->where('id', $contactId);
        }

        // Retrieve leads
        return $leadsQuery->get();
    }

    public function communicationActivities(): HasMany
    {
        return $this->hasMany(CommunicationActivity::class, 'lead_id')->orderByDesc('timestamp');
    }

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class, 'lead_id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(LeadContactFile::class, 'lead_id')->orderByDesc('created_at');
    }

    public function tasks()
    {
        return $this->morphToMany(Task::class, 'taskable');
    }

    /**
     * Surviving lead this record was merged into (HIB-1119).
     * Uses withTrashed so the parent remains reachable if it is also soft-deleted.
     */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_lead_id')->withTrashed();
    }

    /**
     * Soft-deleted leads that were merged into this one (HIB-1119).
     */
    public function mergedFrom(): HasMany
    {
        return $this->hasMany(self::class, 'merged_into_lead_id')->withTrashed();
    }

    /**
     * Load a lead by ID including soft-deleted rows.
     * When the lead was merged into another, return the surviving (non-trashed) lead.
     * Default Lead::find() still excludes soft-deleted rows.
     */
    public static function findWithMergeTarget(int $id): ?self
    {
        $lead = static::withTrashed()->find($id);

        if (! $lead) {
            return null;
        }

        if ($lead->trashed() && $lead->merged_into_lead_id) {
            return static::query()->find($lead->merged_into_lead_id) ?? $lead;
        }

        return $lead;
    }
}
