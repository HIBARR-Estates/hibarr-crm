<?php

namespace App\Support\WhatsNew;

use App\Models\User;
use App\Support\FeatureFlags;
use App\Support\PartnerRole;
use RuntimeException;

/**
 * Reads resources/js/Components/ProductTour/tour-registry.json, the one list of
 * guided tours shared by PHP and React. Decides whether a user may be offered a
 * tour (flags, permission, audience) and where it runs.
 */
class TourRegistry
{
    public const LAUNCH_URL = 'url';

    public const LAUNCH_RECORD = 'record';

    public const RECORD_TYPES = ['deal', 'lead'];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $tours = null;

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        if (self::$tours !== null) {
            return self::$tours;
        }

        $path = (string) config('whats-new.tour_registry_path');

        if (! is_file($path)) {
            throw new RuntimeException("Tour registry not found at {$path}.");
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        if (! is_array($decoded) || ! is_array($decoded['tours'] ?? null)) {
            throw new RuntimeException('Tour registry must be a JSON object with a "tours" object.');
        }

        return self::$tours = $decoded['tours'];
    }

    /** Clears the in-memory copy (tests swap the registry path). */
    public static function flush(): void
    {
        self::$tours = null;
    }

    public static function has(string $tourId): bool
    {
        return array_key_exists($tourId, self::all());
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function get(string $tourId): ?array
    {
        return self::all()[$tourId] ?? null;
    }

    /**
     * Flags on, permission held at any level, audience matches.
     */
    public static function availableTo(string $tourId, User $user): bool
    {
        $tour = self::get($tourId);

        if ($tour === null) {
            return false;
        }

        foreach ((array) ($tour['flags'] ?? []) as $flag) {
            if (! FeatureFlags::enabled((string) $flag)) {
                return false;
            }
        }

        if (! empty($tour['permission']) && ! self::hasAccess($user, (string) $tour['permission'])) {
            return false;
        }

        return self::audienceMatches((string) ($tour['audience'] ?? 'staff'), $user);
    }

    /**
     * Registry entries this user may be offered, as sent to the What's New page.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function availableFor(User $user): array
    {
        $out = [];

        foreach (self::all() as $tourId => $tour) {
            if (! self::availableTo($tourId, $user)) {
                continue;
            }

            $out[] = [
                'id' => $tourId,
                'launch' => $tour['launch'] ?? self::LAUNCH_URL,
                'url' => $tour['url'] ?? null,
                'record' => $tour['record'] ?? null,
                'category' => $tour['category'] ?? 'general',
            ];
        }

        return $out;
    }

    /**
     * The user holds the permission at any level. User::permission() returns
     * false (not 'none') when the user has no row for it, so both mean no access.
     */
    public static function hasAccess(User $user, string $permission): bool
    {
        $level = $user->permission($permission);

        return ! in_array($level, [false, null, '', 'none'], true);
    }

    public static function audienceMatches(string $audience, User $user): bool
    {
        if ($audience === 'all') {
            return true;
        }

        $isPartner = PartnerRole::isPartnerOnly($user);

        return $audience === 'partner' ? $isPartner : ! $isPartner;
    }

    /**
     * Problems with the registry's shape, for TourRegistryTest and make:whats-new.
     *
     * @return array<int, string>
     */
    public static function validate(): array
    {
        $errors = [];

        foreach (self::all() as $tourId => $tour) {
            $launch = $tour['launch'] ?? null;

            if (! in_array($launch, [self::LAUNCH_URL, self::LAUNCH_RECORD], true)) {
                $errors[] = "{$tourId}: launch must be 'url' or 'record'.";
            }

            if ($launch === self::LAUNCH_URL && ! str_starts_with((string) ($tour['url'] ?? ''), '/')) {
                $errors[] = "{$tourId}: a 'url' tour needs a relative url starting with '/'.";
            }

            if ($launch === self::LAUNCH_RECORD && ! in_array($tour['record'] ?? null, self::RECORD_TYPES, true)) {
                $errors[] = "{$tourId}: a 'record' tour needs record 'deal' or 'lead'.";
            }

            if (! in_array($tour['audience'] ?? 'staff', config('whats-new.audiences'), true)) {
                $errors[] = "{$tourId}: unknown audience.";
            }

            foreach ((array) ($tour['flags'] ?? []) as $flag) {
                if (! in_array($flag, config('features.known_flags', []), true)) {
                    $errors[] = "{$tourId}: flag {$flag} is not in config/features.php known_flags.";
                }
            }
        }

        return $errors;
    }
}
