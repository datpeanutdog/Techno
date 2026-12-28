<?php

namespace App\Http\Controllers\Api;

use App\Actions\FetchRequestWorkflow;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreFetchRequestRequest;
use App\Models\FetchRequest as CampusFetchRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class FetchRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $serverTime = now();
        $requests = CampusFetchRequest::query()
            ->with(['user:id,name', 'acceptedBy:id,name', 'claimedBy:id,name'])
            ->live()
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(fn (CampusFetchRequest $fetchRequest): array => $this->payload($fetchRequest, $request->user()));
        $archivedRequests = CampusFetchRequest::query()
            ->with(['user:id,name', 'claimedBy:id,name'])
            ->where('user_id', $request->user()->id)
            ->whereNotNull('received_at')
            ->latest('received_at')
            ->limit(30)
            ->get()
            ->map(fn (CampusFetchRequest $fetchRequest): array => $this->payload($fetchRequest, $request->user()));

        return response()->json([
            'data' => $requests,
            'archived' => $archivedRequests,
            'server_time' => $serverTime->toIso8601String(),
        ]);
    }

    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();
        $accepted = $user->acceptedFetchRequests()
            ->with(['user:id,name', 'acceptedBy:id,name', 'claimedBy:id,name'])
            ->latest('accepted_at')
            ->limit(10)
            ->get()
            ->map(fn (CampusFetchRequest $fetchRequest): array => $this->payload($fetchRequest, $user));
        $posted = $user->fetchRequests()
            ->with(['user:id,name', 'acceptedBy:id,name', 'claimedBy:id,name'])
            ->whereIn('status', [
                CampusFetchRequest::STATUS_ACCEPTED,
                CampusFetchRequest::STATUS_DELIVERED,
                CampusFetchRequest::STATUS_COMPLETED,
            ])
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(fn (CampusFetchRequest $fetchRequest): array => $this->payload($fetchRequest, $user));

        return response()->json([
            'data' => [
                'accepted' => $accepted,
                'posted' => $posted,
            ],
        ]);
    }

    public function store(StoreFetchRequestRequest $request): JsonResponse
    {
        $data = $request->validated();
        $deadlines = $request->deadlineAttributes();
        $fetchRequest = $request->user()->fetchRequests()->create([
            'item_name' => $data['item_name'],
            'details' => $data['details'],
            'budget' => $data['budget'] ?? null,
            'delivery_location' => $data['delivery_location'],
            ...$deadlines,
        ]);
        $fetchRequest->load(['user:id,name', 'acceptedBy:id,name', 'claimedBy:id,name']);

        return response()->json([
            'data' => $this->payload($fetchRequest, $request->user()),
            'message' => 'Your fetch request is live.',
        ], 201);
    }

    public function accept(
        Request $request,
        CampusFetchRequest $fetchRequest,
        FetchRequestWorkflow $workflow,
    ): JsonResponse {
        $fetchRequest = $workflow->accept($fetchRequest, $request->user());

        return response()->json([
            'data' => $this->payload($fetchRequest, $request->user()),
            'message' => 'You accepted this fetch request.',
        ]);
    }

    public function delivered(
        Request $request,
        CampusFetchRequest $fetchRequest,
        FetchRequestWorkflow $workflow,
    ): JsonResponse {
        if ($fetchRequest->claimed_by_id !== null) {
            if (! $fetchRequest->markDeliveredBy($request->user())) {
                $fetchRequest->refresh();
                $message = match (true) {
                    $fetchRequest->claimed_by_id !== $request->user()->id => 'Only the person who claimed this fetch can mark it delivered.',
                    $fetchRequest->received_at !== null => 'This order has already been received.',
                    $fetchRequest->delivered_at !== null => 'This item was already marked delivered.',
                    default => 'This fetch request is not ready to be marked delivered.',
                };

                return response()->json(['message' => $message], 409);
            }
        } else {
            $fetchRequest = $workflow->reportDelivery($fetchRequest, $request->user());
        }

        return response()->json([
            'data' => $this->payload(
                $fetchRequest->load(['user:id,name', 'acceptedBy:id,name', 'claimedBy:id,name']),
                $request->user(),
            ),
            'message' => $fetchRequest->claimed_by_id === $request->user()->id
                ? 'Marked as delivered. The requester can confirm receipt.'
                : 'Delivery reported. The requester will confirm it.',
        ]);
    }

    public function confirm(
        Request $request,
        CampusFetchRequest $fetchRequest,
        FetchRequestWorkflow $workflow,
    ): JsonResponse {
        $fetchRequest = $workflow->confirmDelivery($fetchRequest, $request->user());

        return response()->json([
            'data' => $this->payload($fetchRequest, $request->user()),
            'message' => 'Delivery confirmed.',
        ]);
    }

    public function updates(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'after' => ['required', 'integer', 'min:0'],
            'changed_after' => ['sometimes', 'date'],
        ]);
        $serverTime = now();
        $requests = CampusFetchRequest::query()
            ->with(['user:id,name', 'acceptedBy:id,name', 'claimedBy:id,name'])
            ->live()
            ->where('id', '>', $filters['after'])
            ->oldest('id')
            ->limit(50)
            ->get()
            ->map(fn (CampusFetchRequest $fetchRequest): array => $this->payload($fetchRequest, $request->user()));
        $changedRequests = CampusFetchRequest::query()
            ->with(['user:id,name', 'acceptedBy:id,name', 'claimedBy:id,name'])
            ->where(function (Builder $query): void {
                $query->live()->orWhereNotNull('received_at');
            })
            ->where('id', '<=', $filters['after'])
            ->where('updated_at', '>=', isset($filters['changed_after'])
                ? Carbon::parse($filters['changed_after'])->toDateTimeString()
                : $serverTime->toDateTimeString())
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(fn (CampusFetchRequest $fetchRequest): array => $this->payload($fetchRequest, $request->user()));

        return response()->json([
            'data' => $requests,
            'changed' => $changedRequests,
            'server_time' => $serverTime->toIso8601String(),
            'available_ids' => CampusFetchRequest::query()
                ->live()
                ->latest('id')
                ->limit(30)
                ->pluck('id'),
        ]);
    }

    public function claim(Request $request, CampusFetchRequest $fetchRequest): JsonResponse
    {
        if (! $fetchRequest->claimBy($request->user())) {
            $fetchRequest->refresh();

            $message = match (true) {
                $fetchRequest->user_id === $request->user()->id => 'You cannot claim your own fetch request.',
                ! $fetchRequest->effectiveExpiresAt()->isFuture() => 'This fetch request is no longer available.',
                $fetchRequest->claimed_by_id !== null => 'This fetch request has already been claimed.',
                default => 'This fetch request is no longer available.',
            };

            return response()->json(['message' => $message], 409);
        }

        $fetchRequest->load(['user:id,name', 'acceptedBy:id,name', 'claimedBy:id,name']);

        return response()->json([
            'data' => $this->payload($fetchRequest, $request->user()),
            'message' => 'You claimed this fetch request. The requester can now see your name.',
        ]);
    }

    public function markReceived(Request $request, CampusFetchRequest $fetchRequest): JsonResponse
    {
        if (! $fetchRequest->markReceivedBy($request->user())) {
            $fetchRequest->refresh();
            $message = match (true) {
                $fetchRequest->user_id !== $request->user()->id => 'Only the person who posted this fetch can confirm receipt.',
                $fetchRequest->received_at !== null => 'Receipt has already been confirmed.',
                $fetchRequest->delivered_at === null => 'The fetch person must mark the item delivered first.',
                default => 'This fetch request is not ready to confirm receipt.',
            };

            return response()->json(['message' => $message], 409);
        }

        $fetchRequest->load(['user:id,name', 'acceptedBy:id,name', 'claimedBy:id,name']);

        return response()->json([
            'data' => $this->payload($fetchRequest, $request->user()),
            'message' => 'Receipt confirmed. This fetch request is complete.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(CampusFetchRequest $fetchRequest, User $viewer): array
    {
        $expiresAt = $fetchRequest->effectiveExpiresAt();
        $deliveryDeadline = $fetchRequest->effectiveDeliveryDeadline();

        return [
            'id' => $fetchRequest->id,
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
            'can_accept' => $fetchRequest->status === CampusFetchRequest::STATUS_OPEN
                && $fetchRequest->user_id !== $viewer->id
                && $fetchRequest->accepted_by_id === null
                && $fetchRequest->claimed_by_id === null
                && $expiresAt->isFuture()
                && $deliveryDeadline->isFuture(),
            'accepted_at' => $fetchRequest->accepted_at?->toIso8601String(),
            'confirmed_at' => $fetchRequest->confirmed_at?->toIso8601String(),
            'requester' => ['id' => $fetchRequest->user_id, 'name' => $fetchRequest->user->name],
            'accepted_by' => $fetchRequest->acceptedBy
                ? ['id' => $fetchRequest->acceptedBy->getKey(), 'name' => $fetchRequest->acceptedBy->name]
                : null,
            'updated_at' => $fetchRequest->updated_at->toIso8601String(),
            'claimed_by' => $fetchRequest->claimedBy
                ? ['id' => $fetchRequest->claimedBy->id, 'name' => $fetchRequest->claimedBy->name]
                : null,
            'delivered_at' => $fetchRequest->delivered_at?->toIso8601String(),
            'received_at' => $fetchRequest->received_at?->toIso8601String(),
            'is_owner' => $fetchRequest->user_id === $viewer->id,
            'is_claimant' => $fetchRequest->claimed_by_id === $viewer->id,
            'can_claim' => $fetchRequest->user_id !== $viewer->id
                && $fetchRequest->status === CampusFetchRequest::STATUS_OPEN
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
