<?php

namespace Tests\Feature\WhatsNew;

use App\Models\FeatureAnnouncement;
use App\Support\WhatsNew\TourRegistry;
use Symfony\Component\Finder\Finder;

/**
 * Keeps tour-registry.json, the pages' tour ids and the What's New entries in
 * step, so a new tour cannot ship without being listed and announced.
 */
class TourRegistryTest extends WhatsNewTestCase
{
    public function test_the_registry_is_well_formed(): void
    {
        $this->assertNotEmpty(TourRegistry::all());
        $this->assertSame([], TourRegistry::validate());
    }

    public function test_every_tour_id_declared_in_the_frontend_is_registered(): void
    {
        $declared = $this->tourIdsDeclaredInFrontend();

        $this->assertNotEmpty($declared, 'Expected to find *_TOUR_ID constants under resources/js.');

        foreach ($declared as $tourId => $file) {
            $this->assertTrue(
                TourRegistry::has($tourId),
                "Tour '{$tourId}' ({$file}) is not in resources/js/Components/ProductTour/tour-registry.json.",
            );
        }
    }

    public function test_every_registered_tour_is_declared_by_a_page(): void
    {
        $declared = $this->tourIdsDeclaredInFrontend();

        foreach (array_keys(TourRegistry::all()) as $tourId) {
            $this->assertArrayHasKey($tourId, $declared, "Registered tour '{$tourId}' is not mounted by any page.");
        }
    }

    public function test_every_registered_tour_is_announced_in_whats_new(): void
    {
        // The backfill migration has run under RefreshDatabase; later feature
        // migrations add theirs. Every tour must be reachable from an entry.
        $announcedTours = FeatureAnnouncement::query()->whereNotNull('tour_id')->pluck('tour_id')->all();

        foreach (array_keys(TourRegistry::all()) as $tourId) {
            $this->assertContains($tourId, $announcedTours, "Tour '{$tourId}' has no What's New entry. Add one with php artisan make:whats-new.");
        }
    }

    public function test_every_registered_tour_has_copy_in_every_locale(): void
    {
        foreach (['eng', 'de', 'tr', 'ru'] as $locale) {
            $tours = (require lang_path("{$locale}/whats_new.php"))['tours'] ?? [];

            foreach (array_keys(TourRegistry::all()) as $tourId) {
                $this->assertNotEmpty($tours[$tourId]['title'] ?? null, "{$locale}: whats_new.tours.{$tourId}.title is missing.");
                $this->assertNotEmpty($tours[$tourId]['description'] ?? null, "{$locale}: whats_new.tours.{$tourId}.description is missing.");
            }
        }
    }

    public function test_tour_availability_follows_flags_permission_and_audience(): void
    {
        $staff = $this->staffUser(['view_team_dashboard' => 'all']);
        $this->assertTrue(TourRegistry::availableTo('team-dashboard-v1', $staff));

        $this->setFeatureFlag('crm.team-dashboard', false);
        $this->assertFalse(TourRegistry::availableTo('team-dashboard-v1', $staff));
        $this->setFeatureFlag('crm.team-dashboard', true);

        $noPermission = $this->staffUser();
        $this->assertFalse(TourRegistry::availableTo('team-dashboard-v1', $noPermission));

        $partner = $this->partnerUser(['view_team_dashboard' => 'all']);
        $this->assertFalse(TourRegistry::availableTo('team-dashboard-v1', $partner), 'staff-only tour offered to a partner');
        $this->assertTrue(TourRegistry::availableTo('whats-new-v1', $partner), "partners get the What's New tour");

        $this->assertFalse(TourRegistry::availableTo('no-such-tour', $staff));
    }

    public function test_a_tour_needing_two_flags_is_off_when_either_is_off(): void
    {
        $user = $this->staffUser();
        $this->assertTrue(TourRegistry::availableTo('tasks-list-v1', $user));

        $this->setFeatureFlag('crm.list-product-tours', false);
        $this->assertFalse(TourRegistry::availableTo('tasks-list-v1', $user));
    }

    /**
     * `export const SOMETHING_TOUR_ID = "tour-id";` under resources/js.
     *
     * @return array<string, string> tourId => relative file
     */
    private function tourIdsDeclaredInFrontend(): array
    {
        $found = [];
        $finder = (new Finder)->files()->in(resource_path('js'))->name(['*.ts', '*.tsx']);

        foreach ($finder as $file) {
            if (preg_match_all('/export\s+const\s+[A-Z_]*TOUR_ID\s*=\s*["\']([a-z0-9-]+)["\']/', $file->getContents(), $matches)) {
                foreach ($matches[1] as $tourId) {
                    $found[$tourId] = $file->getRelativePathname();
                }
            }
        }

        return $found;
    }
}
