<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforceRoleAccess
{
    private const WRITE_ENDPOINTS = [
        'api/compound-deliveries/ocr',
        'api/compound-deliveries',
        'api/compound-masters/{type}',
        'api/contracts',
        'api/production',
        'api/production-plans',
        'api/imports',
        'api/mps-balance/contracts',
        'api/movements',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Sesi tidak valid. Silakan masuk kembali.'], 401);
        }

        $role = in_array($user->role, ['planner', 'compound', 'warehouse', 'vendor'], true) ? 'write' : $user->role;
        if ($role === 'admin' || $request->isMethod('GET') || ($request->isMethod('POST') && $request->is('api/logout'))) {
            return $next($request);
        }

        if ($role === 'write' && $request->isMethod('POST')) {
            $route = $request->route();
            $uri = $route?->uri();
            $isAllowedCreate = in_array($uri, self::WRITE_ENDPOINTS, true);
            $isVendorScopedEndpoint = in_array($uri, ['api/compound-deliveries', 'api/movements', 'api/production', 'api/production-plans'], true);
            $isUpdate = ($uri === 'api/production' && $request->filled('id'))
                || ($uri === 'api/mps-balance/contracts' && $request->input('mode') === 'update');

            if ($isAllowedCreate && ! $isUpdate && ($user->vendor_id === null || $isVendorScopedEndpoint)) {
                return $next($request);
            }
        }

        return response()->json(['message' => 'Akses ditolak untuk peran akun ini.'], 403);
    }
}
