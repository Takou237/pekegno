<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P3 (02/12) : bloque les routes métier tant que l'utilisateur doit changer
 * son mot de passe initial (ou réinitialisé par un administrateur).
 */
class EnsurePasswordChanged
{
    private const ALLOWED_PATHS = [
        'api/auth/change-password',
        'api/auth/logout',
        'api/user',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (
            $user !== null
            && $user->is_password_change_required
            && ! $request->is(...self::ALLOWED_PATHS)
        ) {
            return response()->json([
                'message' => 'Vous devez changer votre mot de passe avant de continuer.',
                'code' => 'PASSWORD_CHANGE_REQUIRED',
            ], 403);
        }

        return $next($request);
    }
}
