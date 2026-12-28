<?php

namespace App\Support;

use App\Models\FetchRequest;
use App\Models\Listing;
use App\Models\SupportReport;
use App\Models\SuspensionAppeal;
use App\Models\User;

class AdminDashboardData
{
    /**
     * @return array{
     *     metrics: array<string, int>,
     *     user_signups: list<array{label: string, count: int}>,
     *     new_listings: list<array{label: string, count: int}>
     * }
     */
    public static function make(): array
    {
        $today = now()->startOfDay();
        $weekStart = $today->copy()->subDays(6);
        $userCounts = User::query()
            ->where('created_at', '>=', $weekStart)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as aggregate')
            ->groupBy('day')
            ->pluck('aggregate', 'day');
        $listingCounts = Listing::query()
            ->where('created_at', '>=', $weekStart)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as aggregate')
            ->groupBy('day')
            ->pluck('aggregate', 'day');

        $trend = static function ($counts) use ($weekStart): array {
            $days = [];

            for ($offset = 0; $offset < 7; $offset++) {
                $day = $weekStart->copy()->addDays($offset);
                $days[] = [
                    'label' => $day->format('D'),
                    'count' => (int) ($counts->get($day->toDateString()) ?? 0),
                ];
            }

            return $days;
        };

        return [
            'metrics' => [
                'total_users' => User::query()->count(),
                'total_listings' => Listing::query()->count(),
                'available_listings' => Listing::query()->where('is_available', true)->count(),
                'active_fetch_requests' => FetchRequest::query()->live()->count(),
                'pending_reports' => SupportReport::query()->where('status', 'pending')->count(),
                'active_appeals' => SuspensionAppeal::query()->whereIn('status', ['pending', 'under_review'])->count(),
                'suspended_accounts' => User::query()->whereNotNull('suspended_at')->count(),
            ],
            'user_signups' => $trend($userCounts),
            'new_listings' => $trend($listingCounts),
        ];
    }
}
