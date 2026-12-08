#!/usr/bin/env bash
#
# Finishes the Workspace 97th -> Blueprint rename on a server, including the Slack app.
#
#   scripts/production/rename-to-blueprint.sh --dry-run     # show what would change
#   scripts/production/rename-to-blueprint.sh               # apply, then rename the Slack app
#   scripts/production/rename-to-blueprint.sh --skip-slack  # only the .env part
#
# Works from your machine (over ssh, SSH_HOST) or on the server itself: when API_PATH exists
# locally the steps run right here, no ssh needed.
#
# What it does on the server:
#   1. Backs up .env (.env.backup-<timestamp>).
#   2. Pins REDIS_PREFIX, CACHE_PREFIX, SESSION_COOKIE and HORIZON_PREFIX to their current values.
#      They are derived from APP_NAME, so without the pin, renaming would orphan queued jobs,
#      the cache and log every user out.
#   3. Sets APP_NAME and SLACK_APP_NAME to "Blueprint" (emails, Slack settings, manifest).
#   4. Reloads the config and restarts Horizon so workers read the new name.
#   5. Runs `php artisan slack:rename-app`, which renames the Slack app and its bot (the sender
#      name on every Slack message) through Slack's manifest API. It asks for an app
#      configuration token (api.slack.com/apps > Your App Configuration Tokens), never stored.
#
# The API code with `slack:rename-app` must be deployed first (git pull on the server).

set -euo pipefail

ssh_host="${SSH_HOST:-workspace-97th}"
api_path="${API_PATH:-/var/www/api.workspace97th.97dev.com}"
product_name="${PRODUCT_NAME:-Blueprint}"
is_dry_run=0
skip_slack=0

for argument in "$@"; do
  case "$argument" in
    --dry-run) is_dry_run=1 ;;
    --skip-slack) skip_slack=1 ;;
    -h|--help) sed -n '2,25p' "$0"; exit 0 ;;
    *) echo "Unknown option: $argument" >&2; exit 1 ;;
  esac
done

# On the server itself the API folder is right here, so nothing goes through ssh.
is_local=0
if [[ -f "${api_path}/artisan" ]]; then
  is_local=1
fi

# Runs a script read from stdin on the server, with the given arguments.
runScript() {
  if [[ $is_local -eq 1 ]]; then
    bash -s -- "$@"
  else
    ssh -o BatchMode=yes "$ssh_host" bash -s -- "$@"
  fi
}

# Runs one command in the API folder on the server, `interactive` keeps a terminal for prompts.
runCommand() {
  local mode="$1" command="$2"
  if [[ $is_local -eq 1 ]]; then
    (cd "$api_path" && bash -c "$command")
  elif [[ "$mode" == "interactive" ]]; then
    ssh -t "$ssh_host" "cd '$api_path' && $command"
  else
    ssh -o BatchMode=yes "$ssh_host" "cd '$api_path' && $command"
  fi
}

if [[ $is_local -eq 1 ]]; then
  echo "Server: this machine, ${api_path}"
else
  echo "Server: ${ssh_host}:${api_path}"
fi
echo "Product name: ${product_name}"
[[ $is_dry_run -eq 1 ]] && echo "Dry run, nothing is changed."
echo

runScript "$api_path" "$product_name" "$is_dry_run" <<'REMOTE'
set -euo pipefail
api_path="$1"; product_name="$2"; is_dry_run="$3"
cd "$api_path"

if ! php artisan list slack 2>/dev/null | grep -q "slack:rename-app"; then
  echo "slack:rename-app is missing on the server. Deploy the API code first (git pull)." >&2
  exit 1
fi

readConfig() {
  php artisan tinker --execute "echo (string) config('$1');" 2>/dev/null | tail -n 1
}

hasKey() {
  grep -qE "^$1=" .env
}

setKey() {
  local key="$1" value="$2"
  if [[ "$is_dry_run" == "1" ]]; then
    echo "  would set ${key}=\"${value}\""
    return
  fi
  local temporary_file
  temporary_file="$(mktemp)"
  awk -v key="$key" -v line="${key}=\"${value}\"" '
    BEGIN { done = 0 }
    $0 ~ "^" key "=" { if (!done) { print line; done = 1 } ; next }
    { print }
    END { if (!done) print line }
  ' .env > "$temporary_file"
  cat "$temporary_file" > .env
  rm -f "$temporary_file"
  echo "  set ${key}=\"${value}\""
}

echo "Current names:"
grep -E "^(APP_NAME|SLACK_APP_NAME)=" .env | sed 's/^/  /' || true
echo

if [[ "$is_dry_run" != "1" ]]; then
  backup_file=".env.backup-$(date +%Y%m%d%H%M%S)"
  cp -p .env "$backup_file"
  echo "Backup: ${api_path}/${backup_file}"
fi

echo "Pinning the values derived from the old APP_NAME:"
declare -A pins=(
  [REDIS_PREFIX]="database.redis.options.prefix"
  [CACHE_PREFIX]="cache.prefix"
  [SESSION_COOKIE]="session.cookie"
  [HORIZON_PREFIX]="horizon.prefix"
)
for key in REDIS_PREFIX CACHE_PREFIX SESSION_COOKIE HORIZON_PREFIX; do
  if hasKey "$key"; then
    echo "  ${key} already set, kept"
    continue
  fi
  value="$(readConfig "${pins[$key]}")"
  if [[ -z "$value" ]]; then
    echo "  ${key}: could not read ${pins[$key]}, skipped" >&2
    continue
  fi
  setKey "$key" "$value"
done

echo "Renaming:"
setKey APP_NAME "$product_name"
setKey SLACK_APP_NAME "$product_name"

if [[ "$is_dry_run" == "1" ]]; then
  exit 0
fi

# Keep the config cached only when it already was.
if [[ -f bootstrap/cache/config.php ]]; then
  php artisan config:cache >/dev/null
else
  php artisan config:clear >/dev/null
fi
php artisan horizon:terminate >/dev/null 2>&1 || php artisan queue:restart >/dev/null

echo
echo "App name is now: $(readConfig app.name)"
echo "Queue prefix kept: $(readConfig database.redis.options.prefix)"
REMOTE

if [[ $is_dry_run -eq 1 || $skip_slack -eq 1 ]]; then
  echo
  echo "Slack check only:"
  runCommand batch "php artisan slack:rename-app --check" || true
  exit 0
fi

echo
echo "Renaming the Slack app. Generate a configuration token at https://api.slack.com/apps"
echo "(Your App Configuration Tokens > Generate Token) with a collaborator of the app, then paste the Access Token."
runCommand interactive "php artisan slack:rename-app"
