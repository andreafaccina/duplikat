#!/bin/bash
set -euo pipefail

if [ "${DUPLIKAT_SMOKE:-}" != 1 ] || [ "$(docker info --format '{{.OSType}}')" != linux ]; then
    printf '%s\n' 'This isolated smoke test requires DUPLIKAT_SMOKE=1 and a Linux Docker engine.' >&2
    exit 1
fi
project="duplikat-ci-${GITHUB_RUN_ID:-local}-$$"
smoke_directory="$(mktemp -d -t duplikat-production-smoke-XXXXXXXX)"
export DUPLIKAT_ENV_FILE="$smoke_directory/runtime.env"
export DUPLIKAT_SECRETS_DIR="$smoke_directory/secrets"
export DUPLIKAT_RELEASE="$project"
export APP_DOMAIN=duplikat
export ACME_EMAIL=ci@example.test
export DUPLIKAT_OPERATIONS_STATE_DIR="$smoke_directory/operations"
export DUPLIKAT_ALERTMANAGER_CONFIG="$smoke_directory/alertmanager.yml"
compose() { docker compose --project-name "$project" --env-file "$DUPLIKAT_ENV_FILE" "$@"; }
cleanup() {
    status=$?
    if [ "$status" -ne 0 ]; then
        mkdir -p .codex
        compose logs --no-color --tail=80 app web gateway proxy >.codex/production-smoke.log 2>&1 || true
    fi
    compose down --volumes --remove-orphans >/dev/null 2>&1 || true
    case "$smoke_directory" in /tmp/duplikat-production-smoke-*) rm -rf -- "$smoke_directory" ;; esac
    exit "$status"
}
trap cleanup EXIT
cp .env.production.example "$DUPLIKAT_ENV_FILE"
sh infra/init-secrets.sh "$DUPLIKAT_SECRETS_DIR"
mkdir -p "$DUPLIKAT_OPERATIONS_STATE_DIR"
cp infra/monitoring/alertmanager.example.yml "$DUPLIKAT_ALERTMANAGER_CONFIG"
compose --profile tools config --quiet
compose build app web gateway proxy mysql
compose --profile backup build backup
compose --profile offsite build offsite
compose --profile offsite run --rm --no-deps --entrypoint /bin/sh offsite -c 'test "$(id -u)" = 999 && test ! -e /run/secrets/app_key && test ! -e /run/secrets/db_backup_password'
compose --profile backup run --rm --no-deps --entrypoint bash backup -c 'test -r /opt/duplikat-backup/fingerprint.sql && test -r /opt/duplikat-backup/verify-ledger.sql && command -v flock && command -v gpg && command -v mysqldump'
compose --profile observability run --rm --no-deps --entrypoint /bin/promtool prometheus check config /etc/prometheus/prometheus.yml
compose --profile observability run --rm --no-deps --entrypoint /bin/promtool prometheus check rules /etc/prometheus/alerts.yml
compose --profile alerting run --rm --no-deps --entrypoint /bin/amtool alertmanager check-config /etc/alertmanager/alertmanager.yml
compose up -d --wait mysql
compose run --rm migrate
compose run --rm -T migrate php <<'PHP'
<?php
$config = require 'bootstrap/cache/config.php';
$db = $config['database']['connections']['mysql'];
$pdo = new PDO("mysql:host={$db['host']};dbname={$db['database']};charset=utf8mb4", $db['username'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE infrastructure_smoke (id INT PRIMARY KEY, value INT NOT NULL)');
echo "Migration role can create schema objects.\n";
PHP
compose up -d --wait app web gateway
compose run --rm --no-deps --entrypoint nginx web -t
compose run --rm --no-deps --entrypoint caddy proxy validate --config /etc/caddy/Caddyfile
compose up -d proxy

for attempt in $(seq 1 40); do
    if compose cp proxy:/data/caddy/pki/authorities/local/root.crt "$smoke_directory/root.crt" >/dev/null 2>&1; then break; fi
    sleep 1
done
test -s "$smoke_directory/root.crt"
https() { curl --fail --silent --show-error --noproxy '*' --cacert "$smoke_directory/root.crt" --resolve duplikat:443:127.0.0.1 "https://duplikat$1"; }
https /up >/dev/null
https / >/dev/null
test "$(https /terminal-relay/healthz)" = ok
test "$(https /healthz)" = ok
for private in /internal/wake /internal/peer-wake /terminal-relay/internal/wake /health/ready /metrics; do
    code="$(curl --silent --noproxy '*' --cacert "$smoke_directory/root.crt" --resolve duplikat:443:127.0.0.1 -o /dev/null -w '%{http_code}' "https://duplikat$private")"
    test "$code" = 404
done
test "$(curl --silent --noproxy '*' --resolve duplikat:80:127.0.0.1 -o /dev/null -w '%{http_code}' http://duplikat/up)" = 308

compose exec -T app php <<'PHP'
<?php
$config = require 'bootstrap/cache/config.php';
$db = $config['database']['connections']['mysql'];
if ($db['username'] !== 'duplikat_runtime' || file_exists('/run/secrets/db_root_password') || file_exists('/run/secrets/db_migration_password') || file_exists('.env')) {
    throw new RuntimeException('Runtime credential or image isolation failed.');
}
$pdo = new PDO("mysql:host={$db['host']};dbname={$db['database']};charset=utf8mb4", $db['username'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('INSERT INTO infrastructure_smoke VALUES (1, 10)');
$pdo->exec('UPDATE infrastructure_smoke SET value = 20 WHERE id = 1');
if ((int) $pdo->query('SELECT value FROM infrastructure_smoke WHERE id = 1')->fetchColumn() !== 20) {
    throw new RuntimeException('Runtime DML failed.');
}
$pdo->exec('DELETE FROM infrastructure_smoke WHERE id = 1');
try {
    $pdo->exec('CREATE TABLE forbidden_runtime_ddl (id INT)');
    throw new RuntimeException('Runtime unexpectedly has DDL privileges.');
} catch (PDOException $error) {
    if (($error->errorInfo[1] ?? null) !== 1142) { throw $error; }
}
$token = trim(file_get_contents('/run/secrets/operations_token'));
$context = stream_context_create(['http' => ['header' => 'Authorization: Bearer '.$token, 'timeout' => 5]]);
$ready = json_decode(file_get_contents('http://web:8080/health/ready', false, $context), true, flags: JSON_THROW_ON_ERROR);
if (($ready['status'] ?? '') !== 'ready') { throw new RuntimeException('Application readiness failed.'); }
$metrics = file_get_contents('http://web:8080/metrics', false, $context);
if (!str_contains($metrics, 'duplikat_ready 1') || str_contains($metrics, $token)) { throw new RuntimeException('Private metrics failed.'); }
echo "Runtime DML, DDL denial, private readiness and metrics verified.\n";
PHP
compose up -d --wait --wait-timeout 150 worker notification-worker export-worker scheduler
cat >"$smoke_directory/header-probe.conf" <<'NGINX'
server {
    listen 8080;
    server_name _;
    location / { return 200 "$http_x_forwarded_host|$http_x_forwarded_port"; }
}
NGINX
cat >"$smoke_directory/header-probe.yaml" <<YAML
services:
  web:
    volumes:
      - type: bind
        source: $smoke_directory/header-probe.conf
        target: /etc/nginx/conf.d/default.conf
        read_only: true
YAML
compose -f compose.yaml -f "$smoke_directory/header-probe.yaml" up -d --force-recreate --wait web
forwarded="$(curl --fail --silent --show-error --noproxy '*' --cacert "$smoke_directory/root.crt" --resolve duplikat:443:127.0.0.1 -H 'Host: duplikat:81' -H 'X-Forwarded-Host: attacker.invalid' -H 'X-Forwarded-Port: 81' https://duplikat/up)"
test "$forwarded" = 'duplikat|443'
printf '%s\n' 'Production image, TLS, relay routing and database role smoke checks passed.'
