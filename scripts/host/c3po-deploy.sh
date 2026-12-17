#!/usr/bin/env bash
# Receives a release built by GitHub Actions and publishes it on the C3PO host (runs there as the app user).
# Installed as /usr/local/bin/c3po-deploy and used as forced command of the deploy keys:
#   restrict,command="/usr/local/bin/c3po-deploy api" ssh-ed25519 ...   (api-monitor)
#   restrict,command="/usr/local/bin/c3po-deploy app" ssh-ed25519 ...   (app-monitor, /admin)
# stdin: tar.gz of the release. Never touched: .env.local and var/monitor (state), moved as they are.
# The previous release stays in <dir>.old and comes back by itself when the new one does not answer.
set -euo pipefail
umask 022
APP="${1:?usage: c3po-deploy api|app}"
BASE="${C3PO_BASE:-/home/monitor}"
HOST="${C3PO_HOSTNAME:-c3po.controleonline.com}"
RUN_LOCK="${C3PO_RUN_LOCK:-/var/lib/c3po-cron/run.lock}"
get() { curl -fsS --max-time 60 --resolve "$HOST:443:127.0.0.1" "https://$HOST$1"; }

exec 8>"$BASE/.deploy-$APP.lock"
flock -n 8 || { echo "deploy: another deploy is running" >&2; exit 1; }

case "$APP" in
  api) DIR="$BASE/api-monitor" ;;
  app) DIR="$BASE/app-monitor/dist" ;;
  *) echo "deploy: unknown app" >&2; exit 2 ;;
esac

rm -rf "$DIR.new"; mkdir "$DIR.new"
tar -xzf - --no-same-owner -C "$DIR.new"

if [ "$APP" = app ]; then
  grep -q '/admin/_expo/' "$DIR.new/index.html" || { echo "deploy: not an /admin build" >&2; exit 1; }
  rm -rf "$DIR.old"; mv "$DIR" "$DIR.old"; mv "$DIR.new" "$DIR"
  get /admin/ | grep -q '/admin/_expo/' || { rm -rf "$DIR.bad"; mv "$DIR" "$DIR.bad"; mv "$DIR.old" "$DIR"; echo "deploy: rolled back" >&2; exit 1; }
  echo "deploy: /admin published"; exit 0
fi

for f in VERSION vendor/autoload.php bin/console public/index.php; do
  test -f "$DIR.new/$f" || { echo "deploy: $f missing in the release" >&2; exit 1; }
done
test ! -e "$DIR.new/.env.local" || { echo "deploy: the release must not carry .env.local" >&2; exit 1; }
install -m 600 "$DIR/.env.local" "$DIR.new/.env.local"
mkdir -p "$DIR.new/var/cache" "$DIR.new/var/log"
version="$(tr -d '[:space:]' < "$DIR.new/VERSION")"

# Compiled container holds absolute paths: it is built after the swap, with the monitor cycle held by its own lock.
exec 9>>"$RUN_LOCK"
flock -w 120 9 || { echo "deploy: monitor cycle did not finish" >&2; exit 1; }
swap() { # $1 goes out (kept as $2), $3 comes in
  mv "$1/var/monitor" "$3/var/monitor"; mv "$1" "$2"; mv "$3" "$1"
}
rm -rf "$DIR.old"
swap "$DIR" "$DIR.old" "$DIR.new"
export APP_ENV=prod APP_DEBUG=0
# Migrations are forward-only: a rollback brings the code back, not the schema.
if (cd "$DIR" && php bin/console cache:clear --no-interaction -q \
      && php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration -q && php bin/console assets:install public --no-interaction -q) \
   && get /health | grep -q "\"version\":\"$version\""; then
  echo "deploy: api-monitor $version published"
else
  rm -rf "$DIR.bad"; swap "$DIR" "$DIR.bad" "$DIR.old"
  echo "deploy: $version did not answer, previous release restored (failed one in $DIR.bad)" >&2
  exit 1
fi
