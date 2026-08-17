<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PanelAuthController extends Controller
{
    public function show(): View
    {
        return view('panel.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', 'string']]);

        $expected = (string) config('panel.password', '');

        // Constant-time compare: a leaky comparison here would let the password
        // be guessed byte by byte, and the throttle only slows that down.
        if ($expected === '' || ! hash_equals($expected, (string) $request->input('password'))) {
            throw ValidationException::withMessages([
                'password' => 'Неверный пароль.',
            ]);
        }

        // New session id on privilege change, so a pre-set cookie cannot be
        // used to ride the authenticated session.
        $request->session()->regenerate();
        $request->session()->put((string) config('panel.session_key'), true);

        return redirect()->intended(route('panel.index'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->session()->forget((string) config('panel.session_key'));
        $request->session()->regenerate();

        return redirect()->route('panel.login')->with('status', 'Вы вышли.');
    }
}
