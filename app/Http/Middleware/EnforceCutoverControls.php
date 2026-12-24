<?php

namespace App\Http\Middleware;

use App\Support\CutoverControl;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnforceCutoverControls
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('up')) {
            return $next($request);
        }

        // Always allow Livewire static JS assets so /login?admin=1 functions smoothly
        if ($request->isMethod('get') && $request->is('livewire/*')) {
            return $next($request);
        }

        $redirectOn = CutoverControl::isRedirectEnabled();
        $redirectUrl = $redirectOn ? CutoverControl::redirectUrl() : '';
        $maintenanceOn = CutoverControl::isMaintenanceMode();

        if (!$redirectOn && !$maintenanceOn) {
            return $next($request);
        }

        $isJsonOrLivewire = $request->expectsJson()
            || $request->ajax()
            || $request->hasHeader('X-Livewire');

        // 1. Authenticated user check
        if (Auth::check()) {
            $user = Auth::user();
            if ($user && $user->isSuperAdmin()) {
                return $next($request);
            }

            // Safely log out non-Super-Admin immediately
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($isJsonOrLivewire) {
                return response()->json([
                    'success' => false,
                    'maintenance' => true,
                    'redirect_url' => $redirectOn ? $redirectUrl : route('login'),
                    'message' => $redirectOn
                        ? 'Aplikasi telah dipindahkan ke HARENT Portal.'
                        : CutoverControl::maintenanceMessage(),
                ], 503);
            }

            if ($redirectOn) {
                return redirect()->away($redirectUrl);
            }

            return response()->view('errors.cutover-maintenance', [
                'message' => CutoverControl::maintenanceMessage(),
            ], 503);
        }

        // 2. Guest user check — Super Admin anti-lockout login via /login?admin=1
        $isAdminBypassQuery = $request->is('login')
            && $request->isMethod('get')
            && $request->query('admin') === '1';

        if ($isAdminBypassQuery) {
            $request->session()->put('cutover_admin_bypass', true);
            return $next($request);
        }

        $hasBypassSession = $request->session()->get('cutover_admin_bypass') === true;

        $isAdminLoginPost = $request->is('login')
            && $request->isMethod('post')
            && ($hasBypassSession || $request->boolean('admin_bypass'));

        $isAdminLivewireLogin = $request->is('livewire/update')
            && $request->isMethod('post')
            && $hasBypassSession;

        $isAdminLoginRetry = $request->is('login')
            && $request->isMethod('get')
            && $hasBypassSession
            && $request->session()->has('errors');

        if ($isAdminLoginPost || $isAdminLivewireLogin || $isAdminLoginRetry) {
            return $next($request);
        }

        if ($redirectOn) {
            if ($isJsonOrLivewire) {
                return response()->json([
                    'success' => false,
                    'redirect_url' => $redirectUrl,
                    'message' => 'Aplikasi telah dipindahkan ke HARENT Portal.',
                ], 503);
            }
            return redirect()->away($redirectUrl);
        }

        if ($maintenanceOn) {
            if ($isJsonOrLivewire) {
                return response()->json([
                    'success' => false,
                    'maintenance' => true,
                    'message' => CutoverControl::maintenanceMessage(),
                ], 503);
            }
            return response()->view('errors.cutover-maintenance', [
                'message' => CutoverControl::maintenanceMessage(),
            ], 503);
        }

        return $next($request);
    }
}
