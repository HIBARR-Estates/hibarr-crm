<?php

namespace App\Http\Controllers;

use App\Helper\Reply;
use App\Services\WhatsNew\WhatsNewService;
use App\Support\FeatureFlags;
use App\Support\WhatsNew\TourRegistry;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;

/**
 * The What's New page and the writes it makes. Every user (staff and partner
 * accounts) may use it; what each one sees is filtered by WhatsNewService.
 * Behind crm.whats-new.
 */
class WhatsNewController extends AccountBaseController
{
    public function __construct(private WhatsNewService $whatsNew)
    {
        parent::__construct();

        $this->middleware(function ($request, $next) {
            abort_unless(FeatureFlags::enabled('crm.whats-new'), 404);

            return $next($request);
        });
    }

    public function index()
    {
        $user = user();

        return Inertia::render('WhatsNew/Index', [
            'pageTitle' => __('whats_new.page.title'),
            'tours' => TourRegistry::availableFor($user),
            'entries' => Inertia::defer(fn () => $this->whatsNew->entriesFor($user)),
        ]);
    }

    /** The user opened the entry's details. Clears it from the sidebar count. */
    public function opened(string $slug): JsonResponse
    {
        return $this->record($slug, 'opened');
    }

    /** The user closed the banner for this entry. It does not count as opening it. */
    public function bannerDismissed(string $slug): JsonResponse
    {
        return $this->record($slug, 'banner');
    }

    /** The user started the entry's guided tour from What's New. */
    public function tourStarted(string $slug): JsonResponse
    {
        return $this->record($slug, 'tour');
    }

    /** Where to run a tour: its page, or the user's most recently updated deal/lead. */
    public function tourTarget(string $tourId): JsonResponse
    {
        $url = $this->whatsNew->tourTargetUrl(user(), $tourId);

        if ($url === null) {
            return response()->json(Reply::error(__('whats_new.errors.no_tour_target')), 404);
        }

        return response()->json(['status' => 'success', 'url' => $url]);
    }

    private function record(string $slug, string $what): JsonResponse
    {
        $user = user();
        $announcement = $this->whatsNew->findVisible($user, $slug);

        if ($announcement === null) {
            return response()->json(Reply::error(__('whats_new.errors.not_found')), 404);
        }

        match ($what) {
            'tour' => $this->whatsNew->markTourStarted($user, $announcement),
            'banner' => $this->whatsNew->markBannerDismissed($user, $announcement),
            default => $this->whatsNew->markOpened($user, $announcement),
        };

        return response()->json([
            'status' => 'success',
            'summary' => $this->whatsNew->summaryFor($user),
        ]);
    }
}
