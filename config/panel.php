<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Panel access
    |--------------------------------------------------------------------------
    | The operator panel can create orders, move money and wipe the sandbox, so
    | it must never be reachable without a password once the app is exposed.
    |
    | Rules enforced by App\Http\Middleware\RequirePanelAuth:
    |
    |   password set          -> login required, everywhere
    |   no password, local    -> open (developer convenience on your own machine)
    |   no password, anywhere -> refused with an explanation
    |     else
    |
    | A Codespace always gets a generated password (see .devcontainer/setup.sh),
    | because its forwarded port can be made public with one click.
    */

    'password' => env('PANEL_PASSWORD'),

    'session_key' => 'panel_authenticated',

];
