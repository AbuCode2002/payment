<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate in front of the operator panel and Horizon.
 *
 * Deliberately fails closed: no password configured and not on a developer's
 * own machine means the panel is refused outright, rather than quietly served
 * to whoever found the URL. The panel can move money and wipe data — "probably
 * nobody will find it" is not an access policy.
 */
class RequirePanelAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $password = (string) config('panel.password', '');

        if ($password === '') {
            if (app()->environment('local') && ! $this->isPubliclyExposed()) {
                return $next($request);
            }

            abort(403, 'PANEL_PASSWORD is not set. The panel refuses to serve itself over a public URL without one.');
        }

        if ($request->session()->get((string) config('panel.session_key')) === true) {
            return $next($request);
        }

        return redirect()->guest(route('panel.login'));
    }

    /**
     * A Codespace forwards its port over a public HTTPS host, so "local
     * environment" alone is not evidence that only the developer can reach us.
     */
    private function isPubliclyExposed(): bool
    {
        return str_starts_with((string) config('app.url'), 'https://')
            || env('CODESPACE_NAME') !== null;
    }
}
