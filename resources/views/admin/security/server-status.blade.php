@extends('admin.layouts.app')

@section('title', 'Server Security Status')
@section('page-title', 'Server Security Status')

@section('content')
<div class="page-header">
    <div>
        <div class="page-eyebrow">SECURITY OPERATIONS</div>
        <h1>Server <span>Status</span></h1>
        <p>Read-only operational health. No shell, secrets, or configuration controls are exposed.</p>
    </div>
</div>

<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px;">
    <a class="secondary-btn" href="{{ route('admin.security.events') }}">Security Events</a>
    <a class="secondary-btn" href="{{ route('admin.security.sessions') }}">Sessions & Devices</a>
    <a class="secondary-btn" href="{{ route('admin.security.content-protection') }}">Protection Posture</a>
    <a class="primary-btn" href="{{ route('admin.security.server-status') }}">Server Status</a>
</div>

<div class="user-stat-grid">
    <div class="user-stat-card"><span>Overall</span><strong>{{ $status['overall'] }}</strong></div>
    <div class="user-stat-card"><span>Memory</span><strong>{{ $status['memory']['percent'] }}%</strong></div>
    <div class="user-stat-card"><span>Disk</span><strong>{{ $status['disk']['percent'] }}%</strong></div>
    <div class="user-stat-card"><span>Load · 1m</span><strong>{{ $status['load']['one'] ?? '—' }}</strong></div>
    <div class="user-stat-card"><span>SSL Days</span><strong>{{ $status['ssl']['days'] ?? '—' }}</strong></div>
    <div class="user-stat-card"><span>Fail2ban Bans</span><strong>{{ number_format($status['server']['fail2ban']['current_bans'] ?? 0) }}</strong></div>
    <div class="user-stat-card"><span>Failed SSH · 24h</span><strong>{{ number_format($status['server']['ssh']['failures_24h'] ?? 0) }}</strong></div>
    <div class="user-stat-card"><span>Restore Test</span><strong>{{ $status['restore']['status'] }}</strong></div>
    <div class="user-stat-card"><span>Queue Workers</span><strong>{{ number_format($status['server']['application']['queue_workers'] ?? 0) }}</strong></div>
    <div class="user-stat-card"><span>HTTP 4xx · Today</span><strong>{{ number_format($status['server']['http']['errors_4xx_today'] ?? 0) }}</strong></div>
    <div class="user-stat-card"><span>HTTP 5xx · Today</span><strong>{{ number_format($status['server']['http']['errors_5xx_today'] ?? 0) }}</strong></div>
    <div class="user-stat-card"><span>Laravel Errors · Today</span><strong>{{ number_format($status['server']['http']['laravel_exceptions'] ?? 0) }}</strong></div>
    <div class="user-stat-card"><span>Release</span><strong>{{ basename($status['server']['application']['release'] ?? '') ?: '—' }}</strong></div>
</div>

<section class="panel users-panel" style="margin-top:18px;">
    <div class="panel-header">
        <div><div class="panel-eyebrow">READ-ONLY CHECKS</div><h2>Operational Security</h2></div>
        <div class="panel-count">Checked {{ $status['checked_at']->format('Y-m-d H:i:s') }}</div>
    </div>
    <div class="users-table-wrap">
        <table class="users-table">
            <thead><tr><th>Check</th><th>Status</th><th>Detail</th></tr></thead>
            <tbody>
            @foreach($status['checks'] as $check)
                <tr>
                    <td><strong>{{ $check['name'] }}</strong></td>
                    <td>{{ $check['status'] }}</td>
                    <td>{{ $check['detail'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</section>

<section class="panel users-panel" style="margin-top:18px;">
    <div class="panel-header">
        <div><div class="panel-eyebrow">RESTRICTED COLLECTOR</div><h2>Service Status</h2></div>
        <div class="panel-count">{{ $status['server']['generated_at']?->format('Y-m-d H:i:s') ?? 'Not available' }}</div>
    </div>
    <div class="users-table-wrap">
        <table class="users-table">
            <thead><tr><th>Service</th><th>Status</th></tr></thead>
            <tbody>
            @forelse($status['server']['services'] as $service => $serviceStatus)
                <tr><td><strong>{{ $service }}</strong></td><td>{{ strtoupper($serviceStatus) }}</td></tr>
            @empty
                <tr><td colspan="2">Collector installation is pending.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>

<div class="user-stat-grid" style="margin-top:18px;">
    <div class="user-stat-card"><span>Failed Security Events · 24h</span><strong>{{ number_format($status['security']['failures_24h']) }}</strong></div>
    <div class="user-stat-card"><span>Admin Failures · 24h</span><strong>{{ number_format($status['security']['admin_failures_24h']) }}</strong></div>
    <div class="user-stat-card"><span>OTP/TOTP Failures · 24h</span><strong>{{ number_format($status['security']['otp_failures_24h']) }}</strong></div>
    <div class="user-stat-card"><span>Suspicious IPs · 24h</span><strong>{{ number_format($status['security']['suspicious_ip_count']) }}</strong></div>
    <div class="user-stat-card"><span>Unresolved Incidents</span><strong>{{ number_format($status['security']['unresolved_incidents']) }}</strong></div>
</div>

<section class="panel users-panel" style="margin-top:18px;">
    <div class="panel-header">
        <div><div class="panel-eyebrow">SECURITY ACTIVITY · 24 HOURS</div><h2>Recent Attention Events</h2></div>
        <div class="panel-count">{{ number_format($status['security']['recent']->count()) }} shown</div>
    </div>
    <div class="users-table-wrap">
        <table class="users-table">
            <thead><tr><th>Time</th><th>Severity</th><th>Event</th><th>Actor</th><th>IP</th></tr></thead>
            <tbody>
            @forelse($status['security']['recent'] as $event)
                <tr>
                    <td>{{ \Illuminate\Support\Carbon::parse($event->created_at)->format('Y-m-d H:i:s') }}</td>
                    <td><strong>{{ $event->severity }}</strong></td>
                    <td>{{ $event->action }}</td>
                    <td>{{ $event->actor_type }}{{ $event->actor_id ? ' #'.$event->actor_id : '' }}</td>
                    <td>{{ $event->ip_address ?: '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5">No failed or blocked security events in the last 24 hours.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>

<section class="panel users-panel" style="margin-top:18px;">
    <div class="panel-header">
        <div><div class="panel-eyebrow">INCIDENT QUEUE</div><h2>Unresolved Incidents</h2></div>
        <div class="panel-count">{{ number_format($status['security']['unresolved_incidents']) }} open</div>
    </div>
    <div class="users-table-wrap">
        <table class="users-table">
            <thead><tr><th>Time</th><th>Severity</th><th>Incident</th><th>IP</th><th>Action</th></tr></thead>
            <tbody>
            @forelse($status['security']['incidents'] as $incident)
                <tr>
                    <td>{{ \Illuminate\Support\Carbon::parse($incident->occurred_at)->format('Y-m-d H:i:s') }}</td>
                    <td><strong>{{ $incident->severity }}</strong></td>
                    <td>{{ $incident->summary }}</td>
                    <td>{{ $incident->ip_address ?: '—' }}</td>
                    <td>
                        @if($canManage)
                        <form method="POST" action="{{ route('admin.security.incidents.resolve', $incident->id) }}">
                            @csrf
                            <button class="secondary-btn" type="submit">Resolve</button>
                        </form>
                        @else
                            Review only
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5">No unresolved incidents.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
