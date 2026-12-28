<?php

namespace App\Http\Controllers;

use App\Actions\FetchRequestWorkflow;
use App\Http\Requests\StoreFetchRequestRequest as StoreFetchRequestHttpRequest;
use App\Models\FetchRequest;
use App\Models\User;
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
            ->with(['user:id,name', 'acceptedBy:id,name', 'claimedBy:id,name'])
            ->live()
            ->latest('id')
            ->limit(30)
            ->get();
        $acceptedJobs = $request->user()->acceptedFetchRequests()
            ->with('user:id,name')
            ->latest('accepted_at')
            ->limit(10)
            ->get();
        $postedRequests = $request->user()->fetchRequests()
            ->with('acceptedBy:id,name')
            ->whereIn('status', [
                FetchRequest::STATUS_ACCEPTED,
                FetchRequest::STATUS_DELIVERED,
                FetchRequest::STATUS_COMPLETED,
            ])
            ->latest('id')
            ->limit(10)
            ->get();

        $archivedRequests = FetchRequest::query()
            ->with(['user:id,name', 'acceptedBy:id,name', 'claimedBy:id,name'])
            ->where('user_id', $request->user()->id)
            ->whereNotNull('received_at')
            ->latest('received_at')
            ->limit(30)
            ->get();

        $lastUpdatedAt = $requests->max('updated_at')?->toIso8601String() ?? now()->toIso8601String();

        return view('fetch.index', compact(
            'requests',
            'acceptedJobs',
            'postedRequests',
            'archivedRequests',
            'lastUpdatedAt',
        ));
    }

    public function create(): View
    {
        return view('fetch.create');
    }

    public function store(StoreFetchRequestHttpRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $deadlines = $request->deadlineAttributes();

        $request->user()->fetchRequests()->create([
            'item_name' => $validated['item_name'],
            'details' => $validated['details'],
            'budget' => $validated['budget'] ?? null,
            'delivery_location' => $validated['delivery_location'],
            ...$deadlines,
        ]);

        return redirect()
            ->route('fetch.index')
            ->with('status', 'Your fetch request is live.');
    }

    public function accept(
        Request $request,
        FetchRequest $fetchRequest,
        FetchRequestWorkflow $workflow,
    ): RedirectResponse {
        $workflow->accept($fetchRequest, $request->user());

        return redirect()
            ->route('fetch.index')
            ->with('status', 'You accepted this fetch request.');
    }

    public function delivered(
        Request $request,
        FetchRequest $fetchRequest,
        FetchRequestWorkflow $workflow,
    ): RedirectResponse {
        if ($fetchRequest->claimed_by_id !== null) {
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
        } else {
            $workflow->reportDelivery($fetchRequest, $request->user());
        }

        return redirect()
            ->route('fetch.index')
            ->with(
                'status',
                $fetchRequest->claimed_by_id === $request->user()->id
                    ? 'Marked as delivered. The requester can confirm receipt.'
                    : 'Delivery reported. The requester will confirm it.',
            );
    }

    public function confirm(
        Request $request,
        FetchRequest $fetchRequest,
        FetchRequestWorkflow $workflow,
    ): RedirectResponse {
        $workflow->confirmDelivery($fetchRequest, $request->user());

        return redirect()
            ->route('fetch.index')
            ->with('status', 'Delivery confirmed.');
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
            'available_ids' => FetchRequest::query()
                ->live()
                ->latest('id')
                ->limit(30)
                ->pluck('id'),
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
        $deliveryDeadline = $fetchRequest->effectiveDeliveryDeadline();

        return [
            'id' => (string) $fetchRequest->getKey(),
            'item_name' => $fetchRequest->item_name,
            'details' => $fetchRequest->details,
            'budget' => $fetchRequest->budget,
            'delivery_location' => $fetchRequest->delivery_location,
            'created_at' => $fetchRequest->created_at->toIso8601String(),
            'expires_at' => $expiresAt->toIso8601String(),
            'expires_at_display' => $expiresAt->format('M j, g:i A'),
            'delivery_deadline' => $deliveryDeadline->toIso8601String(),
            'delivery_deadline_display' => $deliveryDeadline->format('M j, g:i A'),
            'status' => $fetchRequest->status,
            'updated_at' => $fetchRequest->updated_at->toIso8601String(),
            'requester' => ['id' => $fetchRequest->user_id, 'name' => $fetchRequest->user->name],
            'accepted_by' => $fetchRequest->acceptedBy
                ? ['id' => $fetchRequest->acceptedBy->id, 'name' => $fetchRequest->acceptedBy->name]
                : null,
            'accepted_at' => $fetchRequest->accepted_at?->toIso8601String(),
            'confirmed_at' => $fetchRequest->confirmed_at?->toIso8601String(),
            'claimed_by' => $fetchRequest->claimedBy
                ? ['id' => $fetchRequest->claimedBy->id, 'name' => $fetchRequest->claimedBy->name]
                : null,
            'delivered_at' => $fetchRequest->delivered_at?->toIso8601String(),
            'received_at' => $fetchRequest->received_at?->toIso8601String(),
            'can_accept' => $fetchRequest->status === FetchRequest::STATUS_OPEN
                && $fetchRequest->user_id !== $viewer->id
                && $fetchRequest->accepted_by_id === null
                && $fetchRequest->claimed_by_id === null
                && $expiresAt->isFuture()
                && $deliveryDeadline->isFuture(),
            'is_owner' => $fetchRequest->user_id === $viewer->id,
            'is_claimant' => $fetchRequest->claimed_by_id === $viewer->id,
            'can_claim' => $fetchRequest->user_id !== $viewer->id
                && $fetchRequest->status === FetchRequest::STATUS_OPEN
                && $fetchRequest->accepted_by_id === null
                && $fetchRequest->claimed_by_id === null
                && $expiresAt->isFuture()
                && $deliveryDeadline->isFuture(),
            'can_mark_delivered' => $fetchRequest->claimed_by_id === $viewer->id
                && $fetchRequest->delivered_at === null
                && $fetchRequest->received_at === null,
            'can_confirm_received' => $fetchRequest->user_id === $viewer->id
                && $fetchRequest->delivered_at !== null
                && $fetchRequest->received_at === null,
        ];
    }
}
