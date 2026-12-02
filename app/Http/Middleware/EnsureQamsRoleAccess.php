<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureQamsRoleAccess
{
    private const NORMAL_USER_ROUTES = [
        'quality-forms',
        'quality-forms.download',
        'quality-forms.download-word',
        'quality-forms.requests',
        'quality-forms.download-requests.store',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $routeName = (string) $request->route()?->getName();

        // Account switching has its own admin-session check, including while
        // the admin is impersonating a normal account.
        if (str_starts_with($routeName, 'access.')) {
            return $next($request);
        }

        $user = $request->user();

        if ($user?->isQamsAdministrator()
            || ($user?->canImportQualityForms() && str_starts_with($routeName, 'quality-forms.'))
            || in_array($routeName, self::NORMAL_USER_ROUTES, true)) {
            return $next($request);
        }

        return redirect()->route('quality-forms')
            ->with('role_access_message', 'Your account can access the Quality Forms list and requests.');
    }
}
