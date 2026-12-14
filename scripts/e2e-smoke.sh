#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

PORT="${E2E_PORT:-$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1]); s.close()')}"
DB_PATH="${E2E_DB_PATH:-/tmp/opencode/accounting-e2e.sqlite}"
BASE_URL="http://127.0.0.1:${PORT}"

mkdir -p "$(dirname "$DB_PATH")"
rm -f "$DB_PATH"
touch "$DB_PATH"

export APP_ENV=testing
export APP_DEBUG=true
export APP_URL="$BASE_URL"
export DB_CONNECTION=sqlite
export DB_DATABASE="$DB_PATH"
export CACHE_STORE=array
export SESSION_DRIVER=file
export QUEUE_CONNECTION=sync
export MAIL_MAILER=log
export BACKUP_PASSPHRASE=e2e-backup-passphrase

php artisan config:clear >/dev/null
php artisan migrate:fresh --force >/dev/null
php artisan db:seed --class=StoreSeeder --force >/dev/null
php artisan db:seed --force >/dev/null

php artisan tinker --execute="\$user = App\\Models\\User::factory()->create(['name' => 'E2E Manager', 'email' => 'e2e@example.com', 'password' => Illuminate\\Support\\Facades\\Hash::make('password')]); \$user->forceFill(['role' => App\\Enums\\UserRole::Manager, 'email_verified_at' => now()])->save();" >/dev/null

npm run build >/dev/null

HOT_FILE="$ROOT/public/hot"
HOT_BACKUP=""
if [ -f "$HOT_FILE" ]; then
    HOT_BACKUP="$ROOT/public/hot.e2e-backup.$$"
    mv "$HOT_FILE" "$HOT_BACKUP"
fi

cleanup() {
    kill "$SERVER_PID" >/dev/null 2>&1 || true
    pkill -f "php.*127.0.0.1:${PORT}" >/dev/null 2>&1 || true
    if [ -n "$HOT_BACKUP" ] && [ -f "$HOT_BACKUP" ]; then
        mv "$HOT_BACKUP" "$HOT_FILE"
    fi
}

php artisan serve --host=127.0.0.1 --port="$PORT" >/tmp/opencode/accounting-e2e-server.log 2>&1 &
SERVER_PID=$!
trap cleanup EXIT

for _ in $(seq 1 60); do
    if curl -fsS "$BASE_URL/login" >/dev/null 2>&1; then
        break
    fi
    sleep 1
done

E2E_BASE_URL="$BASE_URL" npx playwright test e2e/smoke.spec.ts --project=chrome --project=firefox
