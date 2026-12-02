<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * App\Models\FeatureAnnouncement
 *
 * One user-facing "What's New" entry. Written only by migrations through
 * App\Support\WhatsNew\FeatureAnnouncements::upsert(); never edited from the UI.
 * Title, summary, body and guide steps are lang keys under
 * whats_new.entries.<slug>.* (see resources/lang/eng/whats_new.php).
 *
 * @property int $id
 * @property string $slug
 * @property string $category
 * @property string $kind
 * @property string|null $tour_id
 * @property string|null $target_url
 * @property string|null $feature_flag
 * @property string|null $permission
 * @property string $audience
 * @property string|null $nav_key
 * @property \Illuminate\Support\Carbon|null $nav_badge_until
 * @property int|null $new_for_days
 * @property int $guide_steps
 * @property bool $is_highlighted
 * @property \Illuminate\Support\Carbon $published_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\UserFeatureAnnouncement> $interactions
 */
class FeatureAnnouncement extends BaseModel
{
    protected $table = 'feature_announcements';

    protected $fillable = [
        'slug',
        'category',
        'kind',
        'tour_id',
        'target_url',
        'feature_flag',
        'permission',
        'audience',
        'nav_key',
        'nav_badge_until',
        'new_for_days',
        'guide_steps',
        'is_highlighted',
        'published_at',
    ];

    protected $casts = [
        'nav_badge_until' => 'date',
        'new_for_days' => 'integer',
        'guide_steps' => 'integer',
        'is_highlighted' => 'boolean',
        'published_at' => 'datetime',
    ];

    public function interactions(): HasMany
    {
        return $this->hasMany(UserFeatureAnnouncement::class);
    }

    /** Published on or before $at (entries can be scheduled for a later release). */
    public function scopePublished(Builder $query, ?Carbon $at = null): Builder
    {
        return $query->where('published_at', '<=', $at ?? now());
    }

    /** Days this entry counts as new after publishing (entry value, else config). */
    public function newForDays(): int
    {
        return max(0, (int) ($this->new_for_days ?? config('whats-new.new_for_days', 14)));
    }

    /** End of the "new" window. */
    public function newUntil(): Carbon
    {
        // The datetime cast may hand back Carbon\Carbon depending on Date::use(); normalise.
        return Carbon::instance($this->published_at)->addDays($this->newForDays());
    }
}
