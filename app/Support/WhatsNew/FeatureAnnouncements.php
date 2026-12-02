<?php

namespace App\Support\WhatsNew;

use App\Models\FeatureAnnouncement;
use App\Services\WhatsNew\WhatsNewService;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * The only way What's New entries are written: from migrations, when the feature
 * ships. Idempotent (upsert by slug), so a later migration can change an entry
 * by calling upsert() again with the same slug. Fields passed replace the stored
 * ones and omitted fields go back to their defaults, except published_at and
 * nav_badge_until (same nav_key), which keep their stored dates unless passed.
 *
 *   FeatureAnnouncements::upsert([
 *       'slug' => 'calls-page',
 *       'category' => 'calls',
 *       'tour_id' => 'calls-page-v1',
 *       'feature_flag' => 'crm.softphone',
 *       'nav_key' => 'calls',
 *       'nav_badge_until' => '2026-12-31',   // ask the developer
 *       'guide_steps' => 3,
 *   ]);
 *
 * Copy goes in resources/lang/{eng,de,tr,ru}/whats_new.php under entries.<slug>.
 * Scaffold both with: php artisan make:whats-new <slug>
 */
class FeatureAnnouncements
{
    public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function upsert(array $attributes): FeatureAnnouncement
    {
        $existing = isset($attributes['slug'])
            ? FeatureAnnouncement::where('slug', (string) $attributes['slug'])->first()
            : null;

        // Updating an entry must not move its release: an omitted published_at
        // keeps the stored one (else the entry turns "new" again for everyone),
        // and an omitted nav_badge_until keeps the stored end date for the same item.
        if ($existing) {
            if (! array_key_exists('published_at', $attributes)) {
                $attributes['published_at'] = $existing->published_at;
            }

            if (! array_key_exists('nav_badge_until', $attributes)
                && ($attributes['nav_key'] ?? null) !== null
                && $existing->nav_key === $attributes['nav_key']
                && $existing->nav_badge_until !== null) {
                $attributes['nav_badge_until'] = $existing->nav_badge_until->toDateString();
            }
        }

        $data = self::normalize($attributes);

        $announcement = FeatureAnnouncement::updateOrCreate(['slug' => $data['slug']], $data);

        WhatsNewService::bumpVersion();

        return $announcement;
    }

    public static function remove(string $slug): void
    {
        FeatureAnnouncement::where('slug', $slug)->delete();

        WhatsNewService::bumpVersion();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function normalize(array $attributes): array
    {
        $slug = (string) ($attributes['slug'] ?? '');

        if (! preg_match(self::SLUG_PATTERN, $slug) || strlen($slug) > 100) {
            throw new InvalidArgumentException("What's New slug '{$slug}' must be lower-case words joined by hyphens.");
        }

        $category = (string) ($attributes['category'] ?? 'general');
        self::assertIn('category', $category, config('whats-new.categories'));

        $kind = (string) ($attributes['kind'] ?? 'new');
        self::assertIn('kind', $kind, config('whats-new.kinds'));

        $audience = (string) ($attributes['audience'] ?? 'staff');
        self::assertIn('audience', $audience, config('whats-new.audiences'));

        $tourId = $attributes['tour_id'] ?? null;
        if ($tourId !== null && ! TourRegistry::has((string) $tourId)) {
            throw new InvalidArgumentException("What's New entry '{$slug}' links tour '{$tourId}', which is not in tour-registry.json.");
        }

        $flag = $attributes['feature_flag'] ?? null;
        if ($flag !== null && ! in_array($flag, config('features.known_flags', []), true)) {
            throw new InvalidArgumentException("What's New entry '{$slug}' uses flag '{$flag}', which is not in config/features.php known_flags.");
        }

        $targetUrl = $attributes['target_url'] ?? null;
        if ($targetUrl !== null && ! str_starts_with((string) $targetUrl, '/')) {
            throw new InvalidArgumentException("What's New entry '{$slug}': target_url must be a relative path starting with '/'.");
        }

        $publishedAt = isset($attributes['published_at'])
            ? Carbon::parse($attributes['published_at'])
            : now();

        $navKey = $attributes['nav_key'] ?? null;
        $navBadgeUntil = null;
        if ($navKey !== null) {
            $navBadgeUntil = isset($attributes['nav_badge_until'])
                ? Carbon::parse($attributes['nav_badge_until'])->toDateString()
                : $publishedAt->copy()->addDays((int) config('whats-new.nav_badge_days', 14))->toDateString();
        }

        $newForDays = $attributes['new_for_days'] ?? null;
        if ($newForDays !== null && (! is_int($newForDays) || $newForDays < 0)) {
            throw new InvalidArgumentException("What's New entry '{$slug}': new_for_days must be a whole number of days.");
        }

        $guideSteps = (int) ($attributes['guide_steps'] ?? 0);
        if ($guideSteps < 0 || $guideSteps > 10) {
            throw new InvalidArgumentException("What's New entry '{$slug}': guide_steps must be between 0 and 10.");
        }

        return [
            'slug' => $slug,
            'category' => $category,
            'kind' => $kind,
            'tour_id' => $tourId,
            'target_url' => $targetUrl,
            'feature_flag' => $flag,
            'permission' => $attributes['permission'] ?? null,
            'audience' => $audience,
            'nav_key' => $navKey,
            'nav_badge_until' => $navBadgeUntil,
            'new_for_days' => $newForDays,
            'guide_steps' => $guideSteps,
            'is_highlighted' => (bool) ($attributes['is_highlighted'] ?? false),
            'published_at' => $publishedAt,
        ];
    }

    /**
     * @param  array<int, string>  $allowed
     */
    private static function assertIn(string $field, string $value, array $allowed): void
    {
        if (! in_array($value, $allowed, true)) {
            throw new InvalidArgumentException("What's New {$field} '{$value}' is not one of: ".implode(', ', $allowed).'.');
        }
    }
}
