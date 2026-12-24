<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\CutoverControl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CutoverController extends Controller
{
    private function checkSuperAdmin(): void
    {
        if (!Auth::user() || !Auth::user()->isSuperAdmin()) {
            abort(403, 'Only Super Admins can access Migration / Cutover controls.');
        }
    }

    public function index()
    {
        $this->checkSuperAdmin();

        return view('admin.cutover.index', [
            'maintenanceMode' => CutoverControl::isMaintenanceMode(),
            'maintenanceMessage' => CutoverControl::maintenanceMessage(),
            'syncFrozen' => CutoverControl::isSyncFrozen(),
            'redirectEnabled' => CutoverControl::isRedirectEnabled(),
            'redirectUrl' => CutoverControl::redirectUrl(),
            'jobInfo' => CutoverControl::jobLockInfo(),
            'adminBypassUrl' => route('login') . '?admin=1',
        ]);
    }

    public function toggle(Request $request): RedirectResponse
    {
        $this->checkSuperAdmin();

        $validated = $request->validate([
            'feature' => 'required|in:maintenance_mode,sync_frozen,redirect_enabled',
            'enabled' => 'required|in:0,1',
        ]);

        $feature = $validated['feature'];
        $enable = $validated['enabled'] === '1';

        if ($feature === 'maintenance_mode') {
            CutoverControl::set(CutoverControl::KEY_MAINTENANCE_MODE, $enable ? '1' : '0');
            if ($enable) {
                $this->terminateNonAdminDbSessions();
                return back()->with('success', 'Maintenance Mode AKTIF — seluruh user non-Super-Admin dikeluarkan dan halaman publik menampilkan APP UNDER MAINTENANCE.');
            }
            return back()->with('success', 'Maintenance Mode NONAKTIF — semua user dapat login kembali.');
        }

        if ($feature === 'sync_frozen') {
            CutoverControl::set(CutoverControl::KEY_SYNC_FROZEN, $enable ? '1' : '0');
            if ($enable) {
                $info = CutoverControl::jobLockInfo();
                if ($info['running']) {
                    return back()->with('error', 'Background Job Freeze AKTIF — tidak ada scheduled job baru yang akan berjalan, namun 1 job masih berlangsung. Tunggu status berubah menjadi AMAN UNTUK BACKUP.');
                }
                return back()->with('success', 'Background Job Freeze AKTIF & 0 job sedang berjalan — AMAN UNTUK BACKUP sekarang!');
            }
            return back()->with('success', 'Background Job Freeze NONAKTIF — scheduled job (tickets:check-overdue) kembali aktif.');
        }

        if ($feature === 'redirect_enabled') {
            if ($enable) {
                $url = trim((string) $request->input('redirect_url', CutoverControl::redirectUrl()));
                if ($url !== '') {
                    CutoverControl::set(CutoverControl::KEY_REDIRECT_URL, $url);
                }
                if (!CutoverControl::isValidRedirectUrl(CutoverControl::redirectUrl())) {
                    return back()->with('error', 'Masukkan URL tujuan HARENT Portal yang valid (diawali https:// atau http://) sebelum menyalakan Auto-Redirect.');
                }
                CutoverControl::set(CutoverControl::KEY_REDIRECT_ENABLED, '1');
                $this->terminateNonAdminDbSessions();
                return back()->with('success', 'Auto-Redirect AKTIF menuju ' . CutoverControl::redirectUrl() . '. Login Super Admin tetap bisa melalui /login?admin=1.');
            }
            CutoverControl::set(CutoverControl::KEY_REDIRECT_ENABLED, '0');
            return back()->with('success', 'Auto-Redirect NONAKTIF.');
        }

        return back();
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $this->checkSuperAdmin();

        $validated = $request->validate([
            'maintenance_message' => 'nullable|string|max:500',
            'redirect_url' => 'nullable|url:http,https|max:500',
        ]);

        $redirectUrl = trim((string) ($validated['redirect_url'] ?? ''));
        $updates = [
            CutoverControl::KEY_MAINTENANCE_MESSAGE => trim((string) ($validated['maintenance_message'] ?? '')) ?: CutoverControl::DEFAULT_MAINTENANCE_MESSAGE,
            CutoverControl::KEY_REDIRECT_URL => $redirectUrl,
        ];

        if ($redirectUrl === '' && CutoverControl::isRedirectToggleRawOn()) {
            $updates[CutoverControl::KEY_REDIRECT_ENABLED] = '0';
        }

        CutoverControl::setMany($updates);

        return back()->with('success', 'Pesan Maintenance & URL Redirect HARENT Portal berhasil disimpan.');
    }

    public function status(): JsonResponse
    {
        $this->checkSuperAdmin();

        return response()->json([
            'maintenance_mode' => CutoverControl::isMaintenanceMode(),
            'sync_frozen' => CutoverControl::isSyncFrozen(),
            'redirect_enabled' => CutoverControl::isRedirectEnabled(),
            'job' => CutoverControl::jobLockInfo(),
        ]);
    }

    private function terminateNonAdminDbSessions(): void
    {
        try {
            if (Schema::hasTable('sessions')) {
                $nonAdminIds = User::where('role', '!=', 'super_admin')->pluck('id')->all();
                if (!empty($nonAdminIds)) {
                    DB::table('sessions')->whereIn('user_id', $nonAdminIds)->delete();
                }
            }
        } catch (\Throwable $e) {
            // Non-database session driver — EnforceCutoverControls logs out non-admins cleanly on next request
        }
    }
}
