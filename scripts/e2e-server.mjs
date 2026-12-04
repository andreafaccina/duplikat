import { spawn, spawnSync } from 'node:child_process';
import { mkdtempSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
const php = process.env.PHP_BINARY || 'php';
const directory = mkdtempSync(join(tmpdir(), 'duplikat-e2e-'));
const database = join(directory, 'paper.sqlite');
writeFileSync(database, '');
const env = { ...process.env, APP_ENV: 'testing', APP_DEBUG: 'false', DB_CONNECTION: 'sqlite', DB_DATABASE: database, DB_URL: '', DB_BUSY_TIMEOUT: '5000', DB_JOURNAL_MODE: 'WAL', DB_TRANSACTION_MODE: 'IMMEDIATE', SESSION_DRIVER: 'database', CACHE_STORE: 'database', QUEUE_CONNECTION: 'database', MAIL_MAILER: 'array', APP_URL: 'http://127.0.0.1:8011' };
const migration = spawnSync(php, ['artisan', 'migrate', '--force'], { env, stdio: 'inherit' });
if (migration.status !== 0) { rmSync(directory, { recursive: true, force: true }); process.exit(1); }
const worker = spawn(php, ['artisan', 'queue:work', 'database', '--queue=copy', '--sleep=1', '--timeout=20'], { env, stdio: 'inherit' });
// Direct PHP server avoids orphan subprocesses from artisan serve on Windows.
const server = spawn(php, ['-S', '127.0.0.1:8011', '../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'], { cwd: join(process.cwd(), 'public'), env, stdio: 'inherit' });
function close() { worker.kill(); server.kill(); }
process.on('SIGINT', close); process.on('SIGTERM', close); process.on('exit', close);
server.on('exit', code => { close(); try { rmSync(directory, { recursive: true, force: true }); } catch {} process.exit(code || 0); });
