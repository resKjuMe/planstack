<?php

namespace App\Http\Controllers;

use App\Support\PrInsights\InsightsPresenter;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * „PR-Insights" (/pull-requests/insights): woran Kollegen arbeiten, KI-Anteil bei
 * Code und Reviews, Tests. Personenbezogen — daher nur für freigeschaltete
 * E-Mails (PR_INSIGHTS_EMAILS); alle anderen bekommen 404.
 */
class PullRequestInsightsController extends Controller
{
    public function __invoke(Request $request, InsightsPresenter $presenter): InertiaResponse
    {
        abort_unless($request->user()?->canSeePrInsights(), 404);

        return Inertia::render('PullRequestInsights', [
            'insights' => $presenter->payload(),
            'strings' => trans('pr_insights'),
        ]);
    }
}
