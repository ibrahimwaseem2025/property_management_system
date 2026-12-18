<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Services;

use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Settings\Models\AppSetting;
use App\Domains\Viewings\Enums\ViewingStatus;
use App\Domains\Viewings\Models\Viewing;
use App\Domains\Viewings\Models\ViewingFeedbackCategory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * OwnerInsightsQuery — the owner dashboard's data source (Phase R5,
 * §2.6.1 invariants + BR-43/45/46). The ONLY read surface that crosses the
 * staff/owner privacy boundary, and it reads NOTHING but aggregates:
 *
 *  - total_viewings_completed: BR-43 — only `completed` viewings count;
 *  - reason_percentages: BR-46 — per category, viewings with that reason ÷
 *    completed viewings WITH feedback; withheld entirely (with the
 *    `percentages_disclosed` flag) until the responses reach the
 *    minimum-n threshold from app_settings (UD-17, default 3);
 *  - timeline: the anonymised chronological walk — date + interested flag
 *    + the staff-written owner_summary. NEVER the raw `comments`, never a
 *    client name or profile id (BR-45). The payload-key tests pin the
 *    exact shape.
 *
 * The owner identity is the workspace-scoped owner profile: every metric
 * scans the viewings of the listings that profile owns.
 */
class OwnerInsightsQuery
{
    /**
     * The approved payload shape — keys, order, and nothing else.
     *
     * @return array<string, mixed>
     */
    public function forOwner(OwnerProfile $owner): array
    {
        $viewings = $this->viewingsFor($owner);

        $completed = $viewings
            ->filter(fn (Viewing $viewing): bool => $viewing->status === ViewingStatus::Completed)
            ->sortBy('completed_at')
            ->values();

        $withFeedback = $completed->filter(fn (Viewing $viewing): bool => $viewing->feedback !== null);
        $responseCount = $withFeedback->count();

        // UD-17: the anonymity threshold is an app setting (default 3).
        $threshold = max(1, (int) (AppSetting::current()->viewing_feedback_min_responses
            ?? config('settings.business.viewing_feedback_min_responses', 3)));

        $disclosed = $responseCount >= $threshold;

        return [
            'total_viewings_completed' => $completed->count(),
            'reason_responses' => $responseCount,
            'min_responses' => $threshold,
            'percentages_disclosed' => $disclosed,
            'reason_percentages' => $disclosed ? $this->reasonPercentages($withFeedback) : [],
            'timeline' => $this->timeline($completed),
        ];
    }

    /**
     * The completed viewings of one owner's listings, feedback eager-loaded.
     *
     * @return Collection<int, Viewing>
     */
    private function viewingsFor(OwnerProfile $owner): Collection
    {
        return Viewing::query()
            ->where('workspace_id', $owner->workspace_id)
            ->whereIn('listing_id', function ($query) use ($owner): void {
                $query->select('id')
                    ->from('property_listings')
                    ->where('workspace_id', $owner->workspace_id)
                    ->where('owner_profile_id', $owner->id);
            })
            ->with('feedback.categories')
            ->get();
    }

    /**
     * BR-46: reason percentage = viewings with that reason ÷ completed
     * viewings having feedback. Categories with zero hits are absent.
     *
     * @param  Collection<int, Viewing>  $withFeedback
     * @return array<string, float>
     */
    private function reasonPercentages(Collection $withFeedback): array
    {
        $total = $withFeedback->count();

        if ($total === 0) {
            return [];
        }

        $counts = [];

        $withFeedback->each(function (Viewing $viewing) use (&$counts): void {
            $viewing->feedback?->categories->each(function (ViewingFeedbackCategory $category) use (&$counts): void {
                $counts[$category->code] = ($counts[$category->code] ?? 0) + 1;
            });
        });

        return collect($counts)
            ->map(fn (int $count): float => round($count / $total * 100, 2))
            ->sortDesc()
            ->all();
    }

    /**
     * The anonymised chronological timeline — exactly three keys per
     * entry: date, interested, owner_summary. No identity, no comments.
     *
     * @param  Collection<int, Viewing>  $completed
     * @return list<array{date: string, interested: bool|null, owner_summary: string|null}>
     */
    private function timeline(Collection $completed): array
    {
        return $completed
            ->map(fn (Viewing $viewing): array => [
                'date' => ($viewing->completed_at ?? Carbon::now())->toDateString(),
                'interested' => $viewing->feedback?->interested,
                'owner_summary' => $viewing->feedback?->owner_summary,
            ])
            ->values()
            ->all();
    }
}
