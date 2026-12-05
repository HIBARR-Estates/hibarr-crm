<?php

namespace Tests\Feature\WhatsNew;

use App\Models\Company;
use App\Models\FeatureAnnouncement;
use App\Models\Role;
use App\Models\User;
use App\Services\FeatureFlagService;
use App\Support\WhatsNew\FeatureAnnouncements;
use App\Support\WhatsNew\TourRegistry;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/**
 * Shared setup for the What's New tests: a fixed clock, the flags the
 * registry and backfill use switched on, and an empty announcements table
 * (the backfill migration seeds it under RefreshDatabase; tests that want
 * those rows say so).
 */
abstract class WhatsNewTestCase extends TestCase
{
    use RefreshDatabase;
    use SetsFeatureFlags;

    protected const NOW = '2026-12-10 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::NOW));
        TourRegistry::flush();

        app(FeatureFlagService::class)->setTestingOverrides([]);
        foreach ([
            'crm.whats-new',
            'crm.personal-dashboard',
            'crm.team-dashboard',
            'crm.list-product-tours',
            'crm.deal-view-redesign',
            'crm.lead-view-redesign',
            'crm.leads-product-tour',
            'crm.tasks-workspace-redesign',
        ] as $flag) {
            $this->setFeatureFlag($flag, true);
        }

        config(['app.timezone' => 'UTC']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TourRegistry::flush();
        app(FeatureFlagService::class)->setTestingOverrides([]);

        parent::tearDown();
    }

    protected function clearAnnouncements(): void
    {
        FeatureAnnouncement::query()->delete();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function announce(array $attributes): FeatureAnnouncement
    {
        return FeatureAnnouncements::upsert($attributes + [
            'category' => 'general',
            'published_at' => Carbon::now()->subDays(2),
        ]);
    }

    /** A staff user whose account is older than every test entry. */
    protected function staffUser(array $permissions = []): User
    {
        $user = User::factory()->create(['created_at' => Carbon::now()->subYear()]);
        $this->givePermissions($user, $permissions);
        $this->setRoles($user, ['employee']);

        return $user;
    }

    protected function partnerUser(array $permissions = []): User
    {
        $user = $this->staffUser($permissions);
        $this->setRoles($user, ['partner', 'employee']);

        return $user;
    }

    /**
     * User::permission() reads a scoped container binding; replacing it is the
     * cheapest way to give a test user permissions without role/permission rows.
     *
     * @param  array<string, string>  $permissions
     */
    protected function givePermissions(User $user, array $permissions): void
    {
        app()->instance('user.permission-map.'.$user->id, $permissions);
    }

    /**
     * @param  array<int, string>  $names
     */
    protected function setRoles(User $user, array $names): void
    {
        $roles = new EloquentCollection(array_map(
            fn (string $name) => (new Role)->forceFill(['name' => $name]),
            $names,
        ));

        $user->setRelation('roles', $roles);
    }

    protected function setCompanyTimezone(User $user, string $timezone): void
    {
        $user->setRelation('company', (new Company)->forceFill(['timezone' => $timezone]));
    }
}
