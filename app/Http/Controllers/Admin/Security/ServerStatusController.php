<?php

namespace App\Http\Controllers\Admin\Security;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\SecurityIncident;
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
}
