import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, writeFileSync, mkdirSync, rmSync, statSync, symlinkSync, existsSync, readdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve, delimiter } from 'node:path';

const root = resolve(import.meta.dirname, '../..');
const posix = path => path.replaceAll('\\', '/');
const temporary = t => {
    const directory = mkdtempSync(join(tmpdir(), 'duplikat-infra-test-'));
    t.after(() => rmSync(directory, { recursive: true, force: true }));
    return directory;
};
const render = (profiles = []) => JSON.parse(execFileSync('docker', ['compose', '--env-file', '.env.production.example', '--profile', 'tools', '--profile', 'ctrader', ...profiles.flatMap(name => ['--profile', name]), 'config', '--format', 'json'], { cwd: root, env: { ...process.env, DUPLIKAT_ENV_FILE: '.env.production.example' }, encoding: 'utf8' }));

test('production compose exposes only TLS ingress and isolates MySQL from public and proxy networks', () => {
    const config = render();
    for (const [name, service] of Object.entries(config.services)) {
        if (name !== 'proxy') assert.equal(service.ports?.length || 0, 0, `${name} publishes a port`);
    }
    assert.deepEqual(config.services.proxy.ports.map(port => `${port.published}/${port.protocol}`).sort(), ['443/tcp', '443/udp', '80/tcp']);
    assert.equal(config.networks.database.internal, true);
    assert.deepEqual(Object.keys(config.services.mysql.networks), ['database']);
    for (const name of ['proxy', 'web', 'gateway']) assert.equal(Object.hasOwn(config.services[name].networks, 'database'), false);
    assert.equal(config.services.mysql.build.target, 'mysql');
    assert.equal(config.services.gateway.environment.DUPLIKAT_WAKE_TOKEN_FILE, '/run/secrets/gateway_wake_token');
    assert.ok(config.services.gateway.command.some(value => value === '--laravel=https://duplikat.trade'));
    assert.equal(config.services.gateway.command.some(value => value.includes('allow-local-http')), false);
});

test('container build context excludes SQL dumps but includes only the two backup verification queries', () => {
    const patterns = readFileSync(join(root, '.dockerignore'), 'utf8').split(/\r?\n/).map(line => line.trim());
    assert.ok(patterns.includes('**/*.sql'));
    assert.ok(patterns.includes('**/*.sql.gz'));
    assert.deepEqual(patterns.filter(line => line.startsWith('!') && line.endsWith('.sql')).sort(), ['!infra/backup/fingerprint.sql', '!infra/backup/verify-ledger.sql']);
    assert.ok(patterns.includes('secrets'));
    assert.ok(patterns.includes('public/build'));
});

test('runtime containers have file secrets and no access to migration or root credentials', () => {
    const { services } = render();
    for (const name of ['app', 'worker', 'notification-worker', 'export-worker', 'scheduler', 'ctrader-worker']) {
        const service = services[name], secrets = service.secrets.map(item => item.source);
        assert.equal(service.environment.DB_USERNAME, 'duplikat_runtime');
        assert.equal(service.environment.DB_PASSWORD_FILE, '/run/secrets/db_runtime_password');
        assert.equal(Object.hasOwn(service.environment, 'DB_PASSWORD'), false);
        assert.equal(secrets.includes('db_root_password'), false);
        assert.equal(secrets.includes('db_migration_password'), false);
        assert.equal(service.read_only, true);
        assert.ok(service.cap_drop.includes('ALL'));
    }
    assert.equal(services.migrate.environment.DB_USERNAME, 'duplikat_migrate');
    assert.deepEqual(services.migrate.secrets.map(item => item.source).sort(), ['app_key', 'db_migration_password']);
    assert.equal(services.web.secrets, undefined);
    assert.equal(services.proxy.secrets, undefined);
    assert.deepEqual(services.gateway.secrets.map(item => item.source), ['gateway_wake_token']);
    assert.deepEqual(services['ctrader-worker'].command, ['php', 'artisan', 'ctrader:supervise']);
    for (const [service, queue] of [['worker', 'copy'], ['notification-worker', 'notifications'], ['export-worker', 'exports']]) {
        assert.deepEqual(services[service].healthcheck.test, ['CMD', 'php', 'artisan', 'runtime:health', 'queue_worker', `--queue=${queue}`, '--quiet']);
    }
});

test('optional backup restore and observability profiles keep credentials and target networks separate', () => {
    const config = render(['backup', 'restore-drill', 'observability']), { services } = config;
    assert.deepEqual(services.backup.secrets.map(item => item.source).sort(), ['app_key', 'backup_passphrase', 'db_backup_password']);
    assert.deepEqual(Object.keys(services.backup.networks), ['database']);
    assert.deepEqual(Object.keys(services['restore-drill'].networks), ['restore']);
    assert.deepEqual(Object.keys(services['restore-mysql'].networks), ['restore']);
    assert.equal(config.networks.restore.internal, true);
    assert.equal(services['restore-mysql'].ports, undefined);
    assert.equal(services['restore-drill'].environment.RESTORE_ALLOWED_HOST, 'restore-mysql');
    assert.deepEqual(services['restore-drill'].secrets.map(item => item.source).sort(), ['backup_passphrase', 'restore_root_password']);
    assert.deepEqual(services.prometheus.secrets.map(item => item.source), ['operations_token']);
    assert.equal(services.prometheus.ports[0].host_ip, '127.0.0.1');
    assert.equal(Object.hasOwn(services.prometheus.networks, 'database'), false);
});

test('secret initialization generates separate credentials without replacing or printing existing values', t => {
    const directory = join(temporary(t), 'secrets');
    const run = () => execFileSync('sh', [posix(join(root, 'infra/init-secrets.sh')), posix(directory)], { encoding: 'utf8' });
    const output = run(), key = readFileSync(join(directory, 'app_key'), 'utf8').trim();
    assert.match(key, /^base64:[A-Za-z0-9+/]{43}=$/);
    assert.equal(Buffer.from(key.slice(7), 'base64').length, 32);
    const values = ['db_root_password', 'db_runtime_password', 'db_migration_password', 'db_backup_password', 'gateway_wake_token', 'operations_token'].map(name => readFileSync(join(directory, name), 'utf8').trim());
    assert.equal(new Set(values).size, values.length);
    for (const value of values) { assert.match(value, /^[a-f0-9]{64}$/); assert.equal(output.includes(value), false); }
    assert.equal(output.includes(key), false);
    assert.equal(run().includes(key), false);
    assert.equal(readFileSync(join(directory, 'app_key'), 'utf8').trim(), key);
    if (process.platform !== 'win32') {
        assert.equal(statSync(directory).mode & 0o777, 0o700);
        assert.equal(statSync(join(directory, 'app_key')).mode & 0o777, 0o444);
    }
});

test('offsite and alerts receive only their own secrets and private state', () => {
    const {services} = render(['offsite', 'observability', 'alerting']);
    assert.deepEqual(services.offsite.secrets.map(item => item.source).sort(), ['offsite_access_key', 'offsite_secret_key']);
    assert.equal(services.offsite.user, '999:999');
    assert.equal(services.offsite.volumes[0].read_only, true);
    assert.equal(Object.hasOwn(services.offsite.networks, 'database'), false);
    assert.equal(services.offsite.ports, undefined);
    assert.equal(services['ops-exporter'].secrets, undefined);
    assert.equal(services['ops-exporter'].ports, undefined);
    assert.equal(services['ops-exporter'].volumes[0].read_only, true);
    assert.equal(services['ops-exporter'].volumes[0].bind.create_host_path, false);
    assert.deepEqual(services.alertmanager.secrets.map(item => item.source), ['alert_smtp_password']);
    assert.equal(services.alertmanager.ports, undefined);
    assert.equal(services.alertmanager.volumes[0].bind.create_host_path, false);
});

test('peer wake overlay requires fixed destinations and mounts a separate private key', () => {
    const config = JSON.parse(execFileSync('docker', ['compose', '--env-file', '.env.production.example', '-f', 'compose.yaml', '-f', 'infra/gateway-peers.compose.yaml', 'config', '--format', 'json'], { cwd: root, env: { ...process.env, DUPLIKAT_ENV_FILE: '.env.production.example', DUPLIKAT_PEER_ORIGINS: '["https://gateway-b.internal.example"]', DUPLIKAT_PEER_SECRET_PATH: join(root, 'secrets/gateway_peer_secret'), DUPLIKAT_PEER_CIDRS: '10.10.0.12/32' }, encoding: 'utf8' }));
    const gateway = config.services.gateway;
    assert.equal(gateway.environment.DUPLIKAT_PEER_ORIGINS, '["https://gateway-b.internal.example"]');
    assert.equal(gateway.environment.DUPLIKAT_PEER_SECRET_FILE, '/run/secrets/gateway_peer_secret');
    assert.deepEqual(gateway.secrets.map(item => item.source).sort(), ['gateway_peer_secret', 'gateway_wake_token']);
    assert.equal(config.services.proxy.environment.DUPLIKAT_PEER_CIDRS, '10.10.0.12/32');
    assert.equal(gateway.ports, undefined);
});

test('secret initialization rejects symbolic-link destinations before creating any external file', { skip: process.platform === 'win32' }, t => {
    const directory = temporary(t), destination = join(directory, 'secrets'), outside = join(directory, 'outside');
    mkdirSync(destination); symlinkSync(outside, join(destination, 'app_key'));
    const result = spawnSync('sh', [join(root, 'infra/init-secrets.sh'), destination], { encoding: 'utf8' });
    assert.notEqual(result.status, 0);
    assert.equal(existsSync(outside), false);
});

test('production entrypoint fails before starting PHP for debug mode or missing mandatory file secrets', t => {
    const cwd = temporary(t);
    for (const overrides of [{ APP_ENV: 'local', APP_DEBUG: 'false' }, { APP_ENV: 'production', APP_DEBUG: 'true' }, { APP_ENV: 'production', APP_DEBUG: 'false', APP_KEY_FILE: '', DB_PASSWORD_FILE: '' }]) {
        const result = spawnSync('sh', [posix(join(root, 'infra/app-entrypoint.sh')), 'should-never-run'], { cwd, env: { ...process.env, ...overrides }, encoding: 'utf8' });
        assert.notEqual(result.status, 0);
        assert.equal(result.stdout, '');
        assert.equal(result.stderr.includes('should-never-run'), false);
    }
});

test('production entrypoint caches only this container and never exports secret contents', t => {
    const cwd = temporary(t), bin = join(cwd, 'bin'), trace = join(cwd, 'trace'), secret = join(cwd, 'secret');
    mkdirSync(bin); writeFileSync(secret, 'private-value-not-exported');
    writeFileSync(join(bin, 'php'), '#!/bin/sh\nprintf "%s\\n" "$*" >>"$TRACE_FILE"\n', { mode: 0o755 });
    const env = { ...process.env, PATH: `${bin}${delimiter}${process.env.PATH}`, APP_ENV: 'production', APP_DEBUG: 'false', APP_KEY_FILE: posix(secret), DB_PASSWORD_FILE: posix(secret), TRACE_FILE: posix(trace), APP_KEY: '', DB_PASSWORD: '' };
    const result = spawnSync('sh', [posix(join(root, 'infra/app-entrypoint.sh')), 'sh', '-c', '[ -z "$APP_KEY" ] && [ -z "$DB_PASSWORD" ] && printf started'], { cwd, env, encoding: 'utf8' });
    assert.equal(result.status, 0, result.stderr);
    assert.equal(result.stdout, 'started');
    assert.equal(readFileSync(trace, 'utf8').trim(), 'artisan config:cache --no-interaction --quiet');
    assert.equal(existsSync(join(cwd, 'storage/framework/views')), true);
});

test('production shell scripts parse in their declared shell', () => {
    for (const file of ['app-entrypoint.sh', 'app-healthcheck.sh', 'init-secrets.sh', 'mysql-healthcheck.sh']) execFileSync('sh', ['-n', posix(join(root, 'infra', file))]);
    execFileSync('bash', ['-n', posix(join(root, 'infra/mysql-init.sh'))]);
    execFileSync('bash', ['-n', posix(join(root, 'infra/database-client-entrypoint.sh'))]);
    execFileSync('bash', ['-n', posix(join(root, 'tests/Infrastructure/production-smoke.sh'))]);
});

test('backup database entrypoint creates a private client option file without putting the password in argv or environment', t => {
    const cwd = temporary(t), passwordFile = join(cwd, 'db-password'), appKey = join(cwd, 'mounted-app-key'), passphrase = join(cwd, 'mounted-passphrase');
    writeFileSync(passwordFile, 'b'.repeat(64));
    writeFileSync(appKey, 'base64:test-mounted-key'); writeFileSync(passphrase, 'mounted-passphrase-value');
    const probe = join(cwd, 'probe.cjs');
    writeFileSync(probe, 'const fs=require("node:fs"); const secret=fs.readFileSync(process.env.CLIENT_DB_PASSWORD_FILE,"utf8").trim(); if(Object.values(process.env).some(value=>value.includes(secret)) || process.argv.some(value=>value.includes(secret))) process.exit(5); process.stdout.write("private-ready");');
    const env = { ...process.env, TMPDIR: posix(cwd), CLIENT_DB_HOST: 'mysql', CLIENT_DB_USER: 'duplikat_backup', CLIENT_DB_MODE: 'backup', CLIENT_DB_PASSWORD_FILE: posix(passwordFile), BACKUP_APP_KEY_FILE: posix(appKey), BACKUP_PASSPHRASE_FILE: posix(passphrase), TEST_POSIX_PERMS: process.platform === 'win32' ? '0' : '1', ENV_PROBE: posix(probe) };
    const script = '[ -f "$BACKUP_MYSQL_CNF" ] && grep -q "^user=duplikat_backup$" "$BACKUP_MYSQL_CNF" && [ "$BACKUP_APP_KEY_FILE" != "' + posix(appKey) + '" ] && [ "$BACKUP_PASSPHRASE_FILE" != "' + posix(passphrase) + '" ] && { [ "$TEST_POSIX_PERMS" != 1 ] || { [ "$(stat -c %a "$BACKUP_MYSQL_CNF")" = 600 ] && [ "$(stat -c %a "$BACKUP_APP_KEY_FILE")" = 600 ] && [ "$(stat -c %a "$BACKUP_PASSPHRASE_FILE")" = 600 ]; }; } && node "$ENV_PROBE"';
    const result = spawnSync('bash', [posix(join(root, 'infra/database-client-entrypoint.sh')), 'sh', '-c', script], { cwd, env, encoding: 'utf8' });
    assert.equal(result.status, 0, result.stderr);
    assert.equal(result.stdout, 'private-ready');
    assert.equal(readdirSync(cwd).filter(name => name.startsWith('duplikat-client-')).length, 0);
    const failed = spawnSync('bash', [posix(join(root, 'infra/database-client-entrypoint.sh')), 'sh', '-c', 'exit 17'], { cwd, env, encoding: 'utf8' });
    assert.equal(failed.status, 17);
    assert.equal(readdirSync(cwd).filter(name => name.startsWith('duplikat-client-')).length, 0);
    for (const overrides of [{ CLIENT_DB_USER: 'root' }, { CLIENT_DB_HOST: 'mysql\ninjected=true' }]) {
        const rejected = spawnSync('bash', [posix(join(root, 'infra/database-client-entrypoint.sh')), 'should-not-run'], { cwd, env: { ...env, ...overrides }, encoding: 'utf8' });
        assert.notEqual(rejected.status, 0);
        assert.equal(rejected.stderr.includes('b'.repeat(64)), false);
    }
});
