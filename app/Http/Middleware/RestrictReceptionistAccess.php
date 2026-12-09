<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RestrictReceptionistAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->position !== 'RECEPCIONIST') {
            return $next($request);
        }

        $routeName = $request->route()?->getName();
        $allowedRoutes = [
            'welcome',
            'password.view',
            'password.update',
            'patients.create',
            'patients.store',
            'patients.index',
            'patients.search',
            'patients.show',
            'patients.show.photo',
            'patients.photo',
            'patients.edit',
            'patients.update',
            'patients.destroy',
            'patients.assignExpedient',
            'patients.linkExpedient',
        ];

        if (str_starts_with((string) $routeName, 'schedule.') || in_array($routeName, $allowedRoutes, true)) {
            return $next($request);
        }

        abort(403, 'No tienes permiso para acceder a este módulo.');
    }
}
