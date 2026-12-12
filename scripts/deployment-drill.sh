#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

DRILL_DIR="${DRILL_DIR:-/tmp/opencode/accounting-deployment-drill}"
DB_PATH="$DRILL_DIR/database.sqlite"
BACKUP_PATH="$DRILL_DIR/backups"
FILES_PATH="$DRILL_DIR/files"

rm -rf "$DRILL_DIR"
mkdir -p "$BACKUP_PATH" "$FILES_PATH"
touch "$DB_PATH"
printf 'drill-file' > "$FILES_PATH/sample.txt"

export APP_ENV=testing
export APP_DEBUG=false
export APP_URL=http://127.0.0.1:8123
export DB_CONNECTION=sqlite
export DB_DATABASE="$DB_PATH"
export CACHE_STORE=array
export SESSION_DRIVER=file
export QUEUE_CONNECTION=sync
export MAIL_MAILER=log
export BACKUP_PASSPHRASE=deployment-drill-passphrase
export BACKUP_PATH="$BACKUP_PATH"
export BACKUP_FILES="$FILES_PATH"

php artisan config:clear >/dev/null
php artisan migrate:fresh --force >/dev/null
php artisan db:seed --class=StoreSeeder --force >/dev/null
php artisan db:seed --force >/dev/null
php artisan modules:sync >/dev/null
php artisan system:preflight >/dev/null
php artisan accounting:reconcile >/dev/null

BACKUP_OUTPUT="$(php artisan backup:run --no-ansi)"
BACKUP_FILE="$(printf '%s\n' "$BACKUP_OUTPUT" | sed -n 's/^Encrypted backup created: //p' | tail -1)"

if [ -z "$BACKUP_FILE" ] || [ ! -f "$BACKUP_FILE" ]; then
    echo "Backup was not created." >&2
    exit 1
fi

php artisan backup:status >/dev/null

php artisan tinker --execute="App\\Models\\User::factory()->create(['name' => 'Drill Marker', 'email' => 'drill-marker@example.com']);" >/dev/null

php artisan backup:restore "$BACKUP_FILE" --database >/dev/null

MARKER="$(php artisan tinker --execute="echo App\\Models\\User::where('email', 'drill-marker@example.com')->exists() ? 'exists' : 'missing';" | tail -1)"

if [ "$MARKER" != "missing" ]; then
    echo "Restore verification failed: marker still exists." >&2
    exit 1
fi

php artisan migrate:rollback --step=1 --force >/dev/null
php artisan migrate --force >/dev/null
php artisan accounting:reconcile >/dev/null
php artisan backup:status >/dev/null

echo "Deployment drill passed: install, migrate, seed, preflight, backup, restore, rollback and forward-migrate."
