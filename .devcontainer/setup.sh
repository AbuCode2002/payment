#!/usr/bin/env bash
#
# Runs once when the Codespace (or any devcontainer) is created.
#
# Everything here is idempotent: rebuilding the container must not regenerate
# the panel password or lose the database.

set -euo pipefail

cd /var/www/html

say() { printf '\n\033[1;36m==> %s\033[0m\n' "$1"; }

# ---------------------------------------------------------------------------
# .env
# ---------------------------------------------------------------------------
if [ ! -f .env ]; then
    say "Creating .env"
    cp .env.example .env
fi

# Sets a key in .env whether or not it is already present.
set_env() {
    local key="$1" value="$2"
    if grep -qE "^${key}=" .env; then
        # `|` as the delimiter: values are URLs and contain slashes.
        sed -i "s|^${key}=.*|${key}=${value}|" .env
    else
        printf '%s=%s\n' "$key" "$value" >> .env
    fi
}

current_env() {
    grep -E "^$1=" .env | head -n1 | cut -d= -f2- || true
}

if ! grep -q '^APP_KEY=base64:' .env; then
    say "Generating APP_KEY"
    php artisan key:generate --force
fi

# ---------------------------------------------------------------------------
# Public URL
# ---------------------------------------------------------------------------
if [ -n "${CODESPACE_NAME:-}" ]; then
    DOMAIN="${GITHUB_CODESPACES_PORT_FORWARDING_DOMAIN:-app.github.dev}"
    PUBLIC_URL="https://${CODESPACE_NAME}-8080.${DOMAIN}"

    say "Codespace detected, APP_URL=${PUBLIC_URL}"
    set_env APP_URL "$PUBLIC_URL"
    # Session cookies must survive the HTTPS proxy hop.
    set_env SESSION_SECURE_COOKIE true
else
    set_env APP_URL "http://localhost:8080"
fi

# The panel replays webhooks through the real HTTP endpoint; inside the compose
# network that is nginx, never the public URL.
set_env APP_INTERNAL_URL "http://nginx"
set_env PAYMENTS_SIMULATOR true

# ---------------------------------------------------------------------------
# Panel password
# ---------------------------------------------------------------------------
# A Codespace port can be made public with one click, and the panel moves money
# and can wipe the sandbox — so it never runs without a password here.
PANEL_PASSWORD_VALUE="$(current_env PANEL_PASSWORD)"

if [ -z "$PANEL_PASSWORD_VALUE" ]; then
    PANEL_PASSWORD_VALUE="$(head -c 9 /dev/urandom | base64 | tr -d '/+=' | head -c 12)"
    set_env PANEL_PASSWORD "$PANEL_PASSWORD_VALUE"
    GENERATED_PASSWORD=1
fi

# ---------------------------------------------------------------------------
# Dependencies and database
# ---------------------------------------------------------------------------
if [ ! -d vendor ]; then
    say "Installing dependencies"
    composer install --no-interaction --prefer-dist
fi

say "Waiting for MySQL"
for _ in $(seq 1 60); do
    if php -r 'exit(@fsockopen("mysql", 3306) ? 0 : 1);' 2>/dev/null; then
        break
    fi
    sleep 2
done

say "Migrating"
php artisan migrate --seed --force
php artisan config:clear

mkdir -p storage/framework/{cache/data,sessions,views} storage/logs
chmod -R 777 storage bootstrap/cache || true

# ---------------------------------------------------------------------------
say "Ready"
printf '\n'
printf '  Panel:    %s/panel\n' "$(current_env APP_URL)"
printf '  Horizon:  %s/horizon\n' "$(current_env APP_URL)"
printf '  Password: %s\n' "$PANEL_PASSWORD_VALUE"

if [ -n "${GENERATED_PASSWORD:-}" ]; then
    printf '\n  (generated just now and written to .env — change it with `set_env` or by hand)\n'
fi

if [ -n "${CODESPACE_NAME:-}" ]; then
    printf '\n  Port 8080 starts out private. To share the link, open the PORTS tab,\n'
    printf '  right-click port 8080 and set visibility to Public.\n'
fi

printf '\n'
