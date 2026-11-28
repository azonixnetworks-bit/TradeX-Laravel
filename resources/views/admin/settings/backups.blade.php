@extends('admin.layouts.app')

@section('title', 'Backup Management')
@section('page-title', 'Backup Management')

@section('content')
<div class="page-header">
    <div>
        <div class="page-eyebrow">BUSINESS CONTINUITY</div>
        <h1>Backup <span>Management</span></h1>
        <p>Verified local and Google Drive protection for the TradeX database and uploaded files.</p>
    </div>
</div>

@include('admin.settings.partials.nav')

@if(session('success'))
    <section class="panel" style="padding:14px;margin-bottom:18px;">{{ session('success') }}</section>
@endif

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px;margin-bottom:18px;">
    <section class="panel" style="padding:20px;">
        <div class="page-eyebrow">CURRENT STATUS</div>
        <h2 style="margin:6px 0 0;font-size:22px;">{{ strtoupper($status['status'] ?? 'NOT RUN') }}</h2>
        <small>{{ $status['message'] ?? 'No automated backup has completed yet.' }}</small>
    </section>
    <section class="panel" style="padding:20px;">
        <div class="page-eyebrow">LAST COMPLETED</div>
        <h2 style="margin:6px 0 0;font-size:18px;">{{ $status['completed_at'] ?? '—' }}</h2>
        <small>{{ $status['local_backup'] ?? 'No backup record' }}</small>
    </section>
    <section class="panel" style="padding:20px;">
        <div class="page-eyebrow">GOOGLE DRIVE</div>
        <h2 style="margin:6px 0 0;font-size:22px;">{{ ($status['google_verified'] ?? false) ? 'VERIFIED' : 'PENDING' }}</h2>
        <small>{{ $googleDestination }}</small>
    </section>
    <section class="panel" style="padding:20px;">
        <div class="page-eyebrow">SCHEDULE</div>
        <h2 style="margin:6px 0 0;font-size:18px;">02:30</h2>
        <small>Daily · Asia/Colombo · {{ $retentionDays }} local days</small>
    </section>
</div>

<section class="panel" style="padding:22px;margin-bottom:18px;">
    <div style="display:flex;justify-content:space-between;gap:20px;align-items:center;flex-wrap:wrap;">
        <div>
            <h2 style="font-size:18px;margin-bottom:5px;">Protected data</h2>
            <p style="margin:0;">MySQL database, private uploads, education media metadata and application storage.</p>
        </div>
        @if($canManage)
            <form method="POST" action="{{ route('admin.settings.backups.store') }}">
                @csrf
                <button class="primary-btn" type="submit">Run Backup Now</button>
            </form>
        @endif
    </div>
    <div style="display:flex;gap:24px;flex-wrap:wrap;margin-top:18px;">
        <span>Database: <strong>{{ isset($status['database_bytes']) ? number_format($status['database_bytes'] / 1024, 1).' KB' : '—' }}</strong></span>
        <span>Storage: <strong>{{ isset($status['storage_bytes']) ? number_format($status['storage_bytes'] / 1024, 1).' KB' : '—' }}</strong></span>
        <span>Checksum: <strong>{{ ($status['checksum_verified'] ?? false) ? 'VERIFIED' : 'PENDING' }}</strong></span>
    </div>
</section>

<section class="panel" style="padding:22px;">
    <h2 style="font-size:18px;">Recent backup history</h2>
    <div class="users-table-wrap">
        <table class="users-table">
            <thead><tr><th>Completed</th><th>Status</th><th>Local</th><th>Google</th><th>Verification</th></tr></thead>
            <tbody>
                @forelse($history as $item)
                    <tr>
                        <td>{{ $item['completed_at'] ?? '—' }}</td>
                        <td>{{ strtoupper($item['status'] ?? 'unknown') }}</td>
                        <td>{{ $item['local_backup'] ?? '—' }}</td>
                        <td>{{ $item['google_backup'] ?? '—' }}</td>
                        <td>{{ ($item['checksum_verified'] ?? false) && ($item['google_verified'] ?? false) ? 'VERIFIED' : 'FAILED / PENDING' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5">No automated backup history yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
