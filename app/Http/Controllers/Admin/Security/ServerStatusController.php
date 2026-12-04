<?php

namespace App\Http\Controllers\Admin\Security;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Security\CreateManualBackupRequest;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\SecurityIncident;
use App\Services\Admin\Security\AdminTotpService;
use App\Services\Admin\Security\ManualBackupRequestService;
use App\Services\Admin\Security\ServerStatusService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class ServerStatusController extends Controller
{
    public function __invoke(ServerStatusService $service): View
    {
        $admin = auth('admin')->user();

        abort_unless($admin instanceof AdminUser, 401);
        abort_unless($admin->hasPermission('security.view'), 403);

        return view('admin.security.server-status', [
            'status' => $service->snapshot(),
            'canManage' => $admin->hasPermission('security.manage'),
        ]);
    }

    public function resolve(SecurityIncident $incident): RedirectResponse
    {
        $admin = auth('admin')->user();
        abort_unless($admin instanceof AdminUser, 401);
        abort_unless($admin->hasPermission('security.manage'), 403);

        if ($incident->status === 'OPEN') {
            $incident->update([
                'status' => 'RESOLVED',
                'resolved_at' => now(),
                'resolved_by_admin_id' => $admin->id,
            ]);
            AuditLog::record(
                'ADMIN', $admin->id, 'SECURITY_INCIDENT_RESOLVED', 'SECURITY',
                'SecurityIncident', $incident->id, ['status' => 'OPEN'],
                ['status' => 'RESOLVED'], request()->ip(), request()->userAgent()
            );
        }

        return back()->with('success', 'Security incident resolved.');
    }

    public function createBackup(
        CreateManualBackupRequest $request,
        AdminTotpService $totp,
        ManualBackupRequestService $backups
    ): RedirectResponse {
        $admin = auth('admin')->user();

        abort_unless($admin instanceof AdminUser, 401);
        abort_unless($admin->hasPermission('security.manage'), 403);
        abort_unless($admin->hasConfirmedTotp(), 403, 'Admin TOTP is required.');

        $totp->consumeLoginCode($admin, (string) $request->validated('totp_code'));
        $requestId = $backups->queue($admin, $request->ip());

        AuditLog::record(
            'ADMIN', $admin->id, 'MANUAL_BACKUP_REQUESTED', 'SECURITY',
            'BackupRequest', null, null,
            ['request_id' => $requestId, 'authorization' => 'FRESH_TOTP'],
            $request->ip(), $request->userAgent()
        );

        return back()->with(
            'success',
            'Verified backup request queued. The status panel will update after server-side verification completes.'
        );
    }
}
