@extends('layouts.app')

@section('title', 'Admin dashboard — Pasabuy')

@section('content')
    @php
        $maxSignups = max(1, collect($user_signups)->max('count'));
        $maxListings = max(1, collect($new_listings)->max('count'));
    @endphp
    <div class="support-shell admin-dashboard">
        <div class="support-heading-row">
            <div>
                <p class="eyebrow">PASABUY OPERATIONS</p>
                <h1>Admin dashboard</h1>
                <p class="support-intro">Marketplace health, account activity, and items needing attention.</p>
            </div>
        </div>

        <section class="admin-metric-grid" aria-label="Platform overview">
            <article class="admin-metric-card">
                <span>Total users</span>
                <strong>{{ number_format($metrics['total_users']) }}</strong>
                <small>Registered accounts</small>
            </article>
            <article class="admin-metric-card">
                <span>Listings</span>
                <strong>{{ number_format($metrics['total_listings']) }}</strong>
                <small>{{ number_format($metrics['available_listings']) }} currently available</small>
            </article>
            <article class="admin-metric-card">
                <span>Active Fetch requests</span>
                <strong>{{ number_format($metrics['active_fetch_requests']) }}</strong>
                <small>Requests still in progress</small>
            </article>
            <a class="admin-metric-card admin-metric-action" href="{{ route('admin.support-reports.index') }}">
                <span>Pending reports</span>
                <strong>{{ number_format($metrics['pending_reports']) }}</strong>
                <small>Open support reports <span aria-hidden="true">→</span></small>
            </a>
            <a class="admin-metric-card admin-metric-action" href="{{ route('admin.suspension-appeals.index') }}">
                <span>Active appeals</span>
                <strong>{{ number_format($metrics['active_appeals']) }}</strong>
                <small>Appeals requiring review <span aria-hidden="true">→</span></small>
            </a>
            <article class="admin-metric-card">
                <span>Suspended accounts</span>
                <strong>{{ number_format($metrics['suspended_accounts']) }}</strong>
                <small>Currently restricted accounts</small>
            </article>
        </section>

        <section class="admin-chart-grid" aria-label="Activity over the last seven days">
            @foreach ([
                ['title' => 'New users', 'description' => 'Account registrations', 'data' => $user_signups, 'max' => $maxSignups, 'color' => 'navy'],
                ['title' => 'New listings', 'description' => 'Marketplace inventory added', 'data' => $new_listings, 'max' => $maxListings, 'color' => 'gold'],
            ] as $chart)
                <article class="admin-chart-card">
                    <div class="admin-chart-heading">
                        <div>
                            <h2>{{ $chart['title'] }}</h2>
                            <p>{{ $chart['description'] }}</p>
                        </div>
                        <span>7 days</span>
                    </div>
                    <div class="admin-bar-chart" role="img" aria-label="{{ $chart['title'] }} by day over the last seven days">
                        @foreach ($chart['data'] as $day)
                            <div class="admin-bar-column">
                                <span class="admin-bar-value">{{ $day['count'] }}</span>
                                <div class="admin-bar-track">
                                    <span class="admin-bar admin-bar-{{ $chart['color'] }}" style="height: {{ max(6, (int) round($day['count'] / $chart['max'] * 100)) }}%"></span>
                                </div>
                                <span class="admin-bar-label">{{ $day['label'] }}</span>
                            </div>
                        @endforeach
                    </div>
                </article>
            @endforeach
        </section>

        <section class="admin-quick-links" aria-label="Admin tools">
            <h2>Admin tools</h2>
            <a href="{{ route('admin.users.index') }}">Manage user roles <span aria-hidden="true">→</span></a>
            <a href="{{ route('admin.support-reports.index') }}">Review support reports <span aria-hidden="true">→</span></a>
            <a href="{{ route('admin.suspension-appeals.index') }}">Review suspension appeals <span aria-hidden="true">→</span></a>
        </section>
    </div>
@endsection
