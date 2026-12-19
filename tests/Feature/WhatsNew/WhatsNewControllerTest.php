<?php

namespace Tests\Feature\WhatsNew;

use App\Http\Controllers\WhatsNewController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\UserFeatureAnnouncement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * The What's New endpoints. Like UserProductTourTest, the actions are called
 * directly: AccountBaseController's common() hook has no HTTP-test harness in
 * this suite. Route registration and the auth gate are checked over HTTP.
 */
class WhatsNewControllerTest extends WhatsNewTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->clearAnnouncements();
    }

    public function test_routes_are_registered_and_require_auth(): void
    {
        foreach (['whats-new.index', 'whats-new.opened', 'whats-new.banner-dismissed', 'whats-new.tour-started', 'whats-new.tour-target'] as $name) {
            $this->assertTrue(Route::has($name), "{$name} is not registered.");
        }

        $this->getJson('/account/whats-new')->assertStatus(401);
        $this->postJson('/account/whats-new/whats-new/opened')->assertStatus(401);
        $this->postJson('/account/whats-new/whats-new/banner-dismissed')->assertStatus(401);
        $this->postJson('/account/whats-new/whats-new/tour-started')->assertStatus(401);
        $this->getJson('/account/whats-new/tours/deals-list-v1/target')->assertStatus(401);
    }

    public function test_opening_an_entry_records_it_and_returns_the_new_summary(): void
    {
        $user = $this->staffUser();
        $this->actingAs($user);
        $this->announce(['slug' => 'calls-page']);
        $this->announce(['slug' => 'other-page']);

        $response = $this->controller()->opened('calls-page');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $response->getData(true)['summary']['unseenCount']);
        $this->assertNotNull(UserFeatureAnnouncement::where('user_id', $user->id)->first()?->opened_at);
    }

    public function test_closing_the_banner_records_it_without_opening_the_entry(): void
    {
        $this->setFeatureFlag('crm.whats-new-banner', true);
        $user = $this->staffUser();
        $this->actingAs($user);
        $this->announce(['slug' => 'calls-page']);

        $response = $this->controller()->bannerDismissed('calls-page');

        $this->assertSame(200, $response->getStatusCode());
        $summary = $response->getData(true)['summary'];
        $this->assertNull($summary['banner']);
        $this->assertSame(1, $summary['unseenCount']);
        $row = UserFeatureAnnouncement::where('user_id', $user->id)->first();
        $this->assertNotNull($row?->banner_dismissed_at);
        $this->assertNull($row->opened_at);
    }

    public function test_closing_the_banner_of_an_entry_the_user_cannot_see_is_refused(): void
    {
        $user = $this->staffUser();
        $this->actingAs($user);

        $this->assertSame(404, $this->controller()->bannerDismissed('does-not-exist')->getStatusCode());
        $this->assertSame(0, UserFeatureAnnouncement::count());
    }

    public function test_starting_a_tour_records_it(): void
    {
        $user = $this->staffUser();
        $this->actingAs($user);
        $this->announce(['slug' => 'deals-list', 'tour_id' => 'deals-list-v1']);

        $response = $this->controller()->tourStarted('deals-list');

        $this->assertSame(200, $response->getStatusCode());
        $row = UserFeatureAnnouncement::where('user_id', $user->id)->first();
        $this->assertNotNull($row?->tour_started_at);
        $this->assertNull($row->opened_at);
    }

    public function test_an_entry_the_user_cannot_see_is_refused_and_not_recorded(): void
    {
        $user = $this->staffUser();
        $this->actingAs($user);
        $this->announce(['slug' => 'calls-page', 'feature_flag' => 'crm.softphone']);
        $this->setFeatureFlag('crm.softphone', false);

        $this->assertSame(404, $this->controller()->opened('calls-page')->getStatusCode());
        $this->assertSame(404, $this->controller()->opened('does-not-exist')->getStatusCode());
        $this->assertSame(0, UserFeatureAnnouncement::count());
    }

    public function test_tour_target_returns_the_page_or_404(): void
    {
        $user = $this->staffUser(['view_deals' => 'all']);
        $this->actingAs($user);

        $ok = $this->controller()->tourTarget('deals-list-v1');
        $this->assertSame(200, $ok->getStatusCode());
        $this->assertSame('/account/deals', $ok->getData(true)['url']);

        $this->assertSame(404, $this->controller()->tourTarget('no-such-tour')->getStatusCode());
    }

    public function test_the_shared_summary_is_null_while_the_flag_is_off_or_for_guests(): void
    {
        $user = $this->staffUser();
        $this->announce(['slug' => 'calls-page', 'nav_key' => 'calls']);

        $shared = $this->sharedWhatsNew($user);
        $this->assertSame('/account/whats-new', $shared['url']);
        $this->assertSame(1, $shared['unseenCount']);
        $this->assertSame(['calls'], $shared['navBadges']);

        $this->setFeatureFlag('crm.whats-new', false);
        $this->assertNull($this->sharedWhatsNew($user));

        $this->setFeatureFlag('crm.whats-new', true);
        $this->assertNull($this->sharedWhatsNew(null));
    }

    private function controller(): WhatsNewController
    {
        return app(WhatsNewController::class);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function sharedWhatsNew($user): ?array
    {
        $request = Request::create('/account/dashboard');
        $request->setLaravelSession(app('session')->driver());
        $request->setUserResolver(fn () => $user);

        $value = (new HandleInertiaRequests)->share($request)['whatsNew'];

        return is_callable($value) ? $value() : $value;
    }
}
