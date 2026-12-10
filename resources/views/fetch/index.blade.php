@extends('layouts.app')

@section('title', 'Fetch requests — Pasabuy')

@section('content')
    <section class="fetch-shell">
        <header class="fetch-heading">
            <div>
                <p class="eyebrow">Campus request board</p>
                <h1>Live fetch requests</h1>
                <p>See what students need delivered around campus.</p>
            </div>
            <a class="button button-navy fetch-create-button" href="{{ route('fetch.requests.create') }}">
                <span aria-hidden="true">＋</span> Post a fetch request
            </a>
        </header>

        <section
            class="fetch-feed"
            aria-label="Live fetch requests"
            data-fetch-feed
            data-updates-url="{{ route('fetch.requests.updates') }}"
            data-claim-url-template="{{ route('fetch.requests.claim', ['fetchRequest' => '__FETCH_ID__']) }}"
            data-delivered-url-template="{{ route('fetch.requests.delivered', ['fetchRequest' => '__FETCH_ID__']) }}"
            data-received-url-template="{{ route('fetch.requests.received', ['fetchRequest' => '__FETCH_ID__']) }}"
            data-last-id="{{ $requests->max('id') ?? 0 }}"
            data-last-updated="{{ $lastUpdatedAt }}"
        >
            <p class="fetch-feed-status" data-fetch-status role="status" aria-live="polite">Live updates every 15 seconds.</p>
            @if ($errors->has('claim'))
                <p class="fetch-feed-error" role="alert">{{ $errors->first('claim') }}</p>
            @endif
            @if ($errors->has('delivery'))
                <p class="fetch-feed-error" role="alert">{{ $errors->first('delivery') }}</p>
            @endif

            <div class="fetch-request-list" data-fetch-requests>
                @forelse ($requests as $fetchRequest)
                    <article
                        class="listing-card fetch-request-card"
                        data-fetch-request-id="{{ $fetchRequest->id }}"
                        data-expires-at="{{ $fetchRequest->effectiveExpiresAt()->toIso8601String() }}"
                        data-transaction-open="{{ $fetchRequest->claimed_by_id !== null && $fetchRequest->received_at === null ? 'true' : 'false' }}"
                    >
                        <div class="fetch-request-heading">
                            <div>
                                <h3>{{ $fetchRequest->item_name }}</h3>
                                <p class="fetch-requester">Posted by {{ $fetchRequest->user->name }}</p>
                            </div>
                            <span class="fetch-budget">
                                @if ($fetchRequest->budget !== null)
                                    Up to ₱{{ number_format((float) $fetchRequest->budget, $fetchRequest->budget == (int) $fetchRequest->budget ? 0 : 2) }}
                                @else
                                    Budget flexible
                                @endif
                            </span>
                        </div>
                        <p class="fetch-request-details">{{ $fetchRequest->details }}</p>
                        <div class="fetch-request-meta">
                            <span>Deliver to <strong>{{ $fetchRequest->delivery_location }}</strong></span>
                            <time class="fetch-expiry" datetime="{{ $fetchRequest->effectiveExpiresAt()->toIso8601String() }}">Expires {{ $fetchRequest->effectiveExpiresAt()->format('M j, g:i A') }}</time>
                        </div>
                        <div class="fetch-request-action" data-fetch-request-action>
                            @if ($fetchRequest->received_at !== null)
                                <span class="fetch-claim-status">Order received — request complete</span>
                            @elseif ($fetchRequest->delivered_at !== null)
                                @if ($fetchRequest->user_id === auth()->id())
                                    <form method="POST" action="{{ route('fetch.requests.received', $fetchRequest) }}">
                                        @csrf
                                        <button class="button button-navy fetch-claim-button" type="submit">Order received</button>
                                    </form>
                                @elseif ($fetchRequest->claimed_by_id === auth()->id())
                                    <span class="fetch-claim-status">Item delivered — waiting for requester confirmation</span>
                                @else
                                    <span class="fetch-claim-status">Item delivered</span>
                                @endif
                            @elseif ($fetchRequest->claimed_by_id !== null)
                                @if ($fetchRequest->claimed_by_id === auth()->id())
                                    <form method="POST" action="{{ route('fetch.requests.delivered', $fetchRequest) }}">
                                        @csrf
                                        <button class="button button-navy fetch-claim-button" type="submit">Item delivered</button>
                                    </form>
                                @elseif ($fetchRequest->user_id === auth()->id())
                                    <span class="fetch-claim-status">Waiting for {{ $fetchRequest->claimedBy->name }} to deliver the item</span>
                                @else
                                    <span class="fetch-claim-status">Claimed by {{ $fetchRequest->claimedBy->name }}</span>
                                @endif
                            @elseif ($fetchRequest->user_id !== auth()->id())
                                <form method="POST" action="{{ route('fetch.requests.claim', $fetchRequest) }}">
                                    @csrf
                                    <button class="button button-navy fetch-claim-button" type="submit">Claim this fetch</button>
                                </form>
                            @endif
                        </div>
                    </article>
                @empty
                    <div class="empty-state fetch-empty-state" data-fetch-empty>
                        <h2>No live requests at the moment.</h2>
                        <p>Check back soon or post what you need.</p>
                    </div>
                @endforelse
            </div>
        </section>

        <section class="fetch-archive" aria-label="Your completed Fetch archive">
            <header class="fetch-archive-heading">
                <p class="eyebrow">Your history</p>
                <h2>Completed Fetch archive</h2>
                <p>Requests you confirmed as received are saved here.</p>
            </header>
            <div class="fetch-request-list" data-fetch-archive-list>
                @forelse ($archivedRequests as $fetchRequest)
                    <article class="listing-card fetch-request-card fetch-archive-card" data-fetch-request-id="{{ $fetchRequest->id }}">
                        <div class="fetch-request-heading">
                            <div>
                                <h3>{{ $fetchRequest->item_name }}</h3>
                                <p class="fetch-requester">Fetched by {{ $fetchRequest->claimedBy->name }}</p>
                            </div>
                            <span class="fetch-claim-status">Order received — request complete</span>
                        </div>
                        <p class="fetch-request-details">{{ $fetchRequest->details }}</p>
                        <div class="fetch-request-meta">
                            <span>Deliver to <strong>{{ $fetchRequest->delivery_location }}</strong></span>
                            <time datetime="{{ $fetchRequest->received_at->toIso8601String() }}">Received {{ $fetchRequest->received_at->format('M j, Y, g:i A') }}</time>
                        </div>
                    </article>
                @empty
                    <div class="empty-state fetch-empty-state" data-fetch-archive-empty>
                        <h2>No completed Fetch requests yet.</h2>
                        <p>When you confirm an item as received, it will be saved here.</p>
                    </div>
                @endforelse
            </div>
        </section>
    </section>
@endsection
