<?php

namespace App\Http\Controllers;

use App\Models\FetchRequest;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class FetchRequestController extends Controller
{
    public function index(Request $request): View
    {
        $requests = FetchRequest::query()
            ->with(['user:id,name', 'claimedBy:id,name'])
            ->live()
            ->latest('id')
            ->limit(30)
            ->get();

        $archivedRequests = FetchRequest::query()
            ->with(['user:id,name', 'claimedBy:id,name'])
            ->where('user_id', $request->user()->id)
            ->whereNotNull('received_at')
            ->latest('received_at')
            ->limit(30)
            ->get();

        $lastUpdatedAt = $requests->max('updated_at')?->toIso8601String() ?? now()->toIso8601String();

        return view('fetch.index', compact('requests', 'archivedRequests', 'lastUpdatedAt'));
    }

    public function create(): View
    {
        return view('fetch.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'item_name' => ['required', 'string', 'max:90'],
            'details' => ['required', 'string', 'max:1000'],
            'budget' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'delivery_location' => ['required', 'string', 'max:100'],
            'duration_value' => [
                'required',
                'integer',
                'min:1',
                'max:1440',
                function (string $attribute, mixed $value, Closure $fail) use ($request): void {
                    $multipliers = [
                        'minutes' => 1,
                        'hours' => 60,
                        'days' => 1440,
                    ];
                    $unit = $request->input('duration_unit');

                    if (! is_string($unit) || ! isset($multipliers[$unit])) {
                        return;
                    }

                    $durationInMinutes = (int) $value * $multipliers[$unit];

                    if ($durationInMinutes < 5 || $durationInMinutes > 1440) {
                        $fail('Choose a duration between 5 minutes and 1 day.');
                    }
                },
            ],
            'duration_unit' => ['required', 'string', 'in:minutes,hours,days'],
        ]);

        $durationInMinutes = (int) $validated['duration_value'] * match ($validated['duration_unit']) {
            'minutes' => 1,
            'hours' => 60,
            'days' => 1440,
        };

        $request->user()->fetchRequests()->create([
            'item_name' => $validated['item_name'],
            'details' => $validated['details'],
            'budget' => $validated['budget'] ?? null,
            'delivery_location' => $validated['delivery_location'],
            'expires_at' => now()->addMinutes($durationInMinutes),
        ]);

        return redirect()
            ->route('fetch.index')
            ->with('status', 'Your fetch request is live.');
    }

    public function updates(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'after' => ['required', 'integer', 'min:0'],
            'changed_after' => ['sometimes', 'date'],
        ]);
        $serverTime = now();

        $requests = FetchRequest::query()
            ->with(['user:id,name', 'claimedBy:id,name'])
            ->live()
            ->where('id', '>', $filters['after'])
            ->oldest('id')
            ->limit(50)
            ->get();

        $changedRequests = FetchRequest::query()
            ->with(['user:id,name', 'claimedBy:id,name'])
            ->where(function (Builder $query): void {
                $query->live()->orWhereNotNull('received_at');
            })
            ->where('id', '<=', $filters['after'])
            ->where('updated_at', '>=', isset($filters['changed_after'])
                ? Carbon::parse($filters['changed_after'])->toDateTimeString()
                : $serverTime->toDateTimeString())
            ->latest('id')
            ->limit(30)
            ->get();

        return response()->json([
            'data' => $requests->map(fn (FetchRequest $fetchRequest): array => $this->payload($fetchRequest, $request->user()))->values(),
            'changed' => $changedRequests->map(fn (FetchRequest $fetchRequest): array => $this->payload($fetchRequest, $request->user()))->values(),
            'server_time' => $serverTime->toIso8601String(),
        ]);
    }

    public function claim(Request $request, FetchRequest $fetchRequest): RedirectResponse
    {
        if (! $fetchRequest->claimBy($request->user())) {
            $fetchRequest->refresh();

            $message = match (true) {
                $fetchRequest->user_id === $request->user()->id => 'You cannot claim your own fetch request.',
                ! $fetchRequest->effectiveExpiresAt()->isFuture() => 'This fetch request is no longer available.',
                $fetchRequest->claimed_by_id !== null => 'This fetch request has already been claimed.',
                default => 'This fetch request is no longer available.',
            };

            return back()->withErrors(['claim' => $message]);
        }

        return redirect()
            ->route('fetch.index')
            ->with('status', 'You claimed this fetch request. The requester can now see your name.');
    }

    public function markDelivered(Request $request, FetchRequest $fetchRequest): RedirectResponse
    {
        if (! $fetchRequest->markDeliveredBy($request->user())) {
            $fetchRequest->refresh();
            $message = match (true) {
                $fetchRequest->claimed_by_id !== $request->user()->id => 'Only the person who claimed this fetch can mark it delivered.',
                $fetchRequest->received_at !== null => 'This order has already been received.',
                $fetchRequest->delivered_at !== null => 'This item was already marked delivered.',
                default => 'This fetch request is not ready to be marked delivered.',
            };

            return back()->withErrors(['delivery' => $message]);
        }

        return redirect()->route('fetch.index')->with('status', 'Marked as delivered. The requester can confirm receipt.');
    }

    public function markReceived(Request $request, FetchRequest $fetchRequest): RedirectResponse
    {
        if (! $fetchRequest->markReceivedBy($request->user())) {
            $fetchRequest->refresh();
            $message = match (true) {
                $fetchRequest->user_id !== $request->user()->id => 'Only the person who posted this fetch can confirm receipt.',
                $fetchRequest->received_at !== null => 'Receipt has already been confirmed.',
                $fetchRequest->delivered_at === null => 'The fetch person must mark the item delivered first.',
                default => 'This fetch request is not ready to confirm receipt.',
            };

            return back()->withErrors(['delivery' => $message]);
        }

        return redirect()->route('fetch.index')->with('status', 'Receipt confirmed. This fetch request is complete.');
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(FetchRequest $fetchRequest, User $viewer): array
    {
        $expiresAt = $fetchRequest->effectiveExpiresAt();

        return [
            'id' => (string) $fetchRequest->getKey(),
            'item_name' => $fetchRequest->item_name,
            'details' => $fetchRequest->details,
            'budget' => $fetchRequest->budget,
            'delivery_location' => $fetchRequest->delivery_location,
            'expires_at' => $expiresAt->toIso8601String(),
            'expires_at_display' => $expiresAt->format('M j, g:i A'),
            'updated_at' => $fetchRequest->updated_at->toIso8601String(),
            'requester' => ['id' => $fetchRequest->user_id, 'name' => $fetchRequest->user->name],
            'claimed_by' => $fetchRequest->claimedBy
                ? ['id' => $fetchRequest->claimedBy->id, 'name' => $fetchRequest->claimedBy->name]
                : null,
            'delivered_at' => $fetchRequest->delivered_at?->toIso8601String(),
            'received_at' => $fetchRequest->received_at?->toIso8601String(),
            'is_owner' => $fetchRequest->user_id === $viewer->id,
            'is_claimant' => $fetchRequest->claimed_by_id === $viewer->id,
            'can_claim' => $fetchRequest->user_id !== $viewer->id
                && $fetchRequest->claimed_by_id === null
                && $expiresAt->isFuture(),
            'can_mark_delivered' => $fetchRequest->claimed_by_id === $viewer->id
                && $fetchRequest->delivered_at === null
                && $fetchRequest->received_at === null,
            'can_confirm_received' => $fetchRequest->user_id === $viewer->id
                && $fetchRequest->delivered_at !== null
                && $fetchRequest->received_at === null,
        ];
    }
}
