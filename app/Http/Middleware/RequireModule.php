<?php

namespace App\Http\Middleware;

use App\Domain\Shared\Services\LicenseManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireModule
{
    /**
     * Handle an incoming request, verifying that the target commercial module is licensed.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next, string $module): Response
    {
        if (! LicenseManager::isActive($module)) {
            $moduleInfo = LicenseManager::MODULES[$module] ?? [
                'name' => ucfirst($module),
                'description' => 'This commercial module is not licensed for this installation.',
                'tier' => 'Optional Module',
            ];

            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'error' => 'Module Not Licensed',
                    'module' => $module,
                    'module_name' => $moduleInfo['name'],
                    'message' => "The '{$moduleInfo['name']}' module is not licensed under your current Club OS license edition. Please contact Skysys to activate.",
                ], 403);
            }

            return response()->view('errors.module-unlicensed', [
                'module' => $module,
                'moduleInfo' => $moduleInfo,
                'licenseInfo' => LicenseManager::getLicenseInfo(),
            ], 403);
        }

        return $next($request);
    }
}
