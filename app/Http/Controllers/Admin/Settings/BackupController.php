<?php

namespace App\Http\Controllers\Admin\Settings;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Services\Admin\Settings\BackupStatusService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class BackupController extends Controller
{
    public function index(BackupStatusService $service): Response
    {
        $admin = $this->admin();
        abort_unless($admin->hasPermission('settings.view'), 403);

        return response()->view('admin.settings.backups', array_merge(
            $service->snapshot(),
            ['canManage' => $admin->hasPermission('settings.manage')]
        ), 200, ['Cache-Control' => 'private, no-store, no-cache, max-age=0']);
    }

    public function store(Request $request, BackupStatusService $service): RedirectResponse
    {
        $admin = $this->admin();
        abort_unless(
            $admin->hasPermission('settings.view')
                && $admin->hasPermission('settings.manage'),
            403
        );

        abort_unless($service->requestBackup(), 503, 'Unable to queue backup.');

        return redirect()->route('admin.settings.backups')
            ->with('success', 'Backup requested. Refresh shortly to view progress.');
    }

    private function admin(): AdminUser
    {
        $admin = auth('admin')->user();
        abort_unless($admin instanceof AdminUser, 401);

        return $admin;
    }
}
