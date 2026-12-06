import { test, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';

const filters = { source: 'paper', date_from: '2026-12-01', date_to: '2026-12-06', status: null };
const item = changes => ({ id: 1, filters, status: 'pending', rows: null, bytes: null, created_at: '2026-12-06T09:00:00Z', completed_at: null, expires_at: '2026-12-07T09:00:00Z', error_code: null, ...changes });
const limits = { max_rows: 100000, active_per_user: 2, ttl_hours: 24 };

async function mockExports(page, options = {}) {
    let rows = options.rows || [], overviewCount = 0;
    const calls = { lists: 0, creates: [], cancels: [], downloads: 0, downloadRequests: [] };
    page.on('download', () => calls.downloads++);
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), url = new URL(request.url()), path = url.pathname;
        if (path === '/api/v1/overview') {
            overviewCount++;
            if (options.revokeOnOverview && overviewCount > 1) return route.fulfill({ status: 401, json: { message: 'Sessione revocata.', csrf_token: 'csrf_exports_revoked' } });
            return route.fulfill({ json: { user: { id: 1, name: 'Export Tester', email: 'exports@example.test', email_verified_at: '2026-12-01T10:00:00Z' }, accounts: [], rules: [], positions: [], stats: {} } });
        }
        if (path === '/api/v1/audit' || path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/execution-reports') return route.fulfill({ json: { data: [{ id: 3, source: 'paper', occurred_at: '2026-12-06T09:00:00Z', rule_id: 11, action: 'open', status: 'simulated', master_name: 'Master report', follower_name: 'Follower report', source_symbol: 'EURUSD', target_symbol: 'EURUSD', side: 'buy', volume: '0.100000', volume_unit: 'lots' }], next_cursor: null, filters: { source: url.searchParams.get('source'), date_from: url.searchParams.get('date_from'), date_to: url.searchParams.get('date_to'), status: url.searchParams.get('status') || null }, statuses: ['pending', 'simulated', 'rejected', 'failed'], export_limit: 10000 } });
        if (path === '/api/v1/report-exports' && request.method() === 'GET') {
            calls.lists++;
            if (options.deferSecondList && calls.lists === 2) return new Promise(resolve => { calls.releaseList = async () => { await route.fulfill({ json: { data: [], limits } }); resolve(); }; });
            const result = options.lists?.[Math.min(calls.lists - 1, options.lists.length - 1)];
            if (result) return route.fulfill(result);
            return route.fulfill({ json: { data: rows, limits } });
        }
        if (path === '/api/v1/report-exports' && request.method() === 'POST') {
            calls.creates.push(request.postDataJSON());
            const result = options.creates?.[Math.min(calls.creates.length - 1, options.creates.length - 1)];
            if (result) return route.fulfill(result);
            const created = item({ id: 10 + calls.creates.length, filters: { ...request.postDataJSON(), idempotency_key: undefined } });
            rows = [created, ...rows];
            return route.fulfill({ status: 202, json: { export: created, replayed: false } });
        }
        if (/^\/api\/v1\/report-exports\/\d+\/cancel$/.test(path)) {
            const id = Number(path.split('/').at(-2)); calls.cancels.push(id);
            if (options.cancel) return route.fulfill(options.cancel);
            const updated = { ...rows.find(row => row.id === id), status: 'cancelled' }; rows = rows.map(row => row.id === id ? updated : row);
            return route.fulfill({ json: { export: updated } });
        }
        if (/^\/api\/v1\/report-exports\/\d+\/download$/.test(path)) {
            calls.downloadRequests.push(path);
            const result = options.download || { headers: { 'Content-Type': 'text/csv; charset=UTF-8', 'Content-Disposition': 'attachment; filename="duplikat-paper-2026-12-01-2026-12-06.csv"' }, body: '\uFEFFid,source\r\n3,paper\r\n' };
            if (options.deferDownload) return new Promise(resolve => { calls.releaseDownload = async () => { await route.fulfill(result); resolve(); }; });
            return route.fulfill(result);
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request: ' + path } });
    });
    return calls;
}

async function openReports(page) {
    await page.clock.install({ time: new Date('2026-12-06T10:00:00Z') });
    await page.goto('/');
    await page.getByRole('button', { name: 'Report attività', exact: true }).click();
}

test('private export states show safe messages and never render paths or internal error values', async ({ page }) => {
    await mockExports(page, { rows: [item({ id: 5, status: 'ready', rows: 12500, bytes: 420000 }), item({ id: 4, status: 'processing' }), item({ id: 3, status: 'failed', error_code: 'PRIVATE_EXCEPTION', path: '/private/server/path.csv' }), item({ id: 2, status: 'cancelled' }), item({ id: 1, status: 'ready', expires_at: '2026-12-06T09:00:00Z' })] });
    await openReports(page);
    const region = page.getByRole('region', { name: 'Esportazioni CSV in background' });
    await expect(region.getByText('Pronto', { exact: true })).toBeVisible();
    await expect(region.getByText('Preparazione', { exact: true })).toBeVisible();
    await expect(region.getByText('Non riuscito', { exact: true })).toBeVisible();
    await expect(region.getByText('Scaduto', { exact: true })).toBeVisible();
    await expect(region.getByRole('cell', { name: /^12\.500 righe/ })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Scarica CSV 5', exact: true })).toBeEnabled();
    await expect(page.getByRole('button', { name: 'Scarica CSV 1', exact: true })).toHaveCount(0);
    await expect(region).not.toContainText('PRIVATE_EXCEPTION');
    await expect(region).not.toContainText('/private/server/path.csv');
    await expect(region).toContainText('non rappresenta una fotografia transazionale');
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});

test('background creation uses only applied filters and dirty filters disable it', async ({ page }) => {
    const calls = await mockExports(page);
    await openReports(page);
    const create = page.getByRole('button', { name: 'Prepara CSV in background', exact: true });
    await page.getByLabel('Al giorno (UTC)', { exact: true }).fill('2026-12-05');
    await expect(create).toBeDisabled();
    await page.getByRole('button', { name: 'Applica filtri', exact: true }).click();
    await create.click();
    await expect(page.getByText('Preparazione richiesta.', { exact: false })).toBeVisible();
    expect(calls.creates).toHaveLength(1);
    expect(calls.creates[0]).toMatchObject({ ...filters, date_to: '2026-12-05' });
    expect(calls.creates[0].idempotency_key).toMatch(/^[a-f0-9-]{36}$/i);
    await expect(page.getByRole('table', { name: 'Esportazioni CSV private' }).getByRole('cell', { name: /^#11\b/ })).toBeVisible();
    expect(calls.lists).toBe(1);
});

test('an uncertain submission reuses its request key and accepted submissions allow a new explicit request', async ({ page }) => {
    const calls = await mockExports(page, { creates: [
        { status: 503, json: { message: 'Richiesta non confermata. Riprova.' } },
        { status: 200, json: { export: item({ id: 9 }), replayed: true } },
        { status: 202, json: { export: item({ id: 10 }), replayed: false } },
    ] });
    await openReports(page);
    const create = page.getByRole('button', { name: 'Prepara CSV in background', exact: true });
    await create.click();
    await expect(page.getByRole('alert', { name: 'Errore esportazioni' })).toHaveText('Richiesta non confermata. Riprova.');
    await create.click();
    await expect(page.getByText('Esportazione già registrata.', { exact: false })).toBeVisible();
    expect(calls.creates[1].idempotency_key).toBe(calls.creates[0].idempotency_key);
    await create.click();
    await expect(page.getByText('Preparazione richiesta.', { exact: false })).toBeVisible();
    expect(calls.creates[2].idempotency_key).not.toBe(calls.creates[1].idempotency_key);
    expect(calls.creates).toHaveLength(3);
});

test('cancellation requires confirmation and only updates the selected request', async ({ page }) => {
    const calls = await mockExports(page, { rows: [item({ id: 8 }), item({ id: 7, status: 'ready' })] });
    await openReports(page);
    page.once('dialog', dialog => dialog.dismiss());
    await page.getByRole('button', { name: 'Annulla esportazione 8', exact: true }).click();
    expect(calls.cancels).toEqual([]);
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Annulla esportazione 8', exact: true }).click();
    await expect(page.getByText('Preparazione annullata.', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Annulla esportazione 8', exact: true })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Scarica CSV 7', exact: true })).toBeEnabled();
    expect(calls.cancels).toEqual([8]);
});

test('ready exports use the authenticated download endpoint and a safe CSV filename', async ({ page }) => {
    const calls = await mockExports(page, { rows: [item({ status: 'ready', download_url: 'https://private.example.test/PRIVATE_TOKEN' })], download: { headers: { 'Content-Type': 'text/csv; charset=UTF-8', 'Content-Disposition': 'attachment; filename="../../unsafe.html"' }, body: '\uFEFFid,source\r\n3,paper\r\n' } });
    await openReports(page);
    const [file] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Scarica CSV 1', exact: true }).click()]);
    expect(file.suggestedFilename()).toBe('duplikat-paper-2026-12-01-2026-12-06.csv');
    expect(await readFile(await file.path(), 'utf8')).toBe('\uFEFFid,source\r\n3,paper\r\n');
    expect(calls.downloadRequests).toEqual(['/api/v1/report-exports/1/download']);
    await expect(page.getByRole('region', { name: 'Esportazioni CSV in background' })).not.toContainText('PRIVATE_TOKEN');
});

test('a server-expired file is not downloaded and the private list is refreshed', async ({ page }) => {
    const calls = await mockExports(page, { lists: [{ json: { data: [item({ status: 'ready' })], limits } }, { json: { data: [item({ status: 'expired' })], limits } }], download: { status: 410, json: { message: 'Il file è scaduto. Prepara una nuova esportazione.' } } });
    await openReports(page);
    await page.getByRole('button', { name: 'Scarica CSV 1', exact: true }).click();
    await expect(page.getByRole('alert', { name: 'Errore esportazioni' })).toHaveText('Il file è scaduto. Prepara una nuova esportazione.');
    await expect(page.getByRole('button', { name: 'Scarica CSV 1', exact: true })).toHaveCount(0);
    await expect(page.getByText('Scaduto', { exact: true })).toBeVisible();
    expect(calls.downloads).toBe(0);
    expect(calls.lists).toBe(2);
});

test('a cancellation conflict reloads the completed state without claiming cancellation or retrying', async ({ page }) => {
    const calls = await mockExports(page, { lists: [{ json: { data: [item({ id: 8 })], limits } }, { json: { data: [item({ id: 8, status: 'ready' })], limits } }], cancel: { status: 409, json: { message: 'Il file è già pronto. Aggiorna lo stato.' } } });
    await openReports(page);
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Annulla esportazione 8', exact: true }).click();
    await expect(page.getByRole('alert', { name: 'Errore esportazioni' })).toHaveText('Il file è già pronto. Aggiorna lo stato.');
    await expect(page.getByRole('button', { name: 'Scarica CSV 8', exact: true })).toBeEnabled();
    await expect(page.getByText('Preparazione annullata.', { exact: true })).toHaveCount(0);
    expect(calls.cancels).toEqual([8]);
    expect(calls.lists).toBe(2);
});

test('rejected background requests preserve the report and require an explicit retry', async ({ page }) => {
    const calls = await mockExports(page, { creates: [{ status: 422, json: { errors: { export: ['Hai già due preparazioni attive.'] } } }, { status: 409, json: { message: 'La richiesta è cambiata. Verifica le esportazioni.' } }] });
    await openReports(page);
    const create = page.getByRole('button', { name: 'Prepara CSV in background', exact: true });
    await create.click();
    await expect(page.getByRole('alert', { name: 'Errore esportazioni' })).toHaveText('Hai già due preparazioni attive.');
    expect(calls.creates).toHaveLength(1);
    await create.click();
    await expect(page.getByRole('alert', { name: 'Errore esportazioni' })).toHaveText('La richiesta è cambiata. Verifica le esportazioni.');
    expect(calls.creates).toHaveLength(2);
    expect(calls.creates[0].idempotency_key).not.toBe(calls.creates[1].idempotency_key);
    await expect(page.getByText('Master report', { exact: true })).toBeVisible();
    await expect(page.getByRole('table', { name: 'Esportazioni CSV private' })).toHaveCount(0);
});

test('list failures preserve the main report and can be retried independently', async ({ page }) => {
    const calls = await mockExports(page, { lists: [{ status: 404, json: { message: 'Unavailable.' } }, { json: { data: [], limits } }] });
    await openReports(page);
    await expect(page.getByText('Master report', { exact: true })).toBeVisible();
    await expect(page.getByText('Esportazioni non disponibili.', { exact: false })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Esporta CSV', exact: true })).toBeEnabled();
    await page.getByRole('button', { name: 'Aggiorna esportazioni', exact: true }).click();
    await expect(page.getByText('Nessuna esportazione richiesta.', { exact: true })).toBeVisible();
    await expect(page.getByText('Esportazioni non disponibili.', { exact: false })).toHaveCount(0);
    expect(calls.lists).toBe(2);
});

test('a late list response cannot overwrite a request just accepted by the server', async ({ page }) => {
    const calls = await mockExports(page, { deferSecondList: true });
    await openReports(page);
    await page.getByRole('button', { name: 'Aggiorna esportazioni', exact: true }).click();
    await expect.poll(() => typeof calls.releaseList).toBe('function');
    await page.getByRole('button', { name: 'Prepara CSV in background', exact: true }).click();
    await expect(page.getByRole('table', { name: 'Esportazioni CSV private' }).getByRole('cell', { name: /^#11\b/ })).toBeVisible();
    const response = page.waitForResponse('**/api/v1/report-exports'); await calls.releaseList();
    await (await response).finished();
    await expect(page.getByRole('table', { name: 'Esportazioni CSV private' }).getByRole('cell', { name: /^#11\b/ })).toBeVisible();
});

test('a late download is discarded after session revocation and no private export data remains', async ({ page }) => {
    const calls = await mockExports(page, { rows: [item({ status: 'ready' })], deferDownload: true, revokeOnOverview: true });
    await openReports(page);
    await page.getByRole('button', { name: 'Scarica CSV 1', exact: true }).click();
    await expect.poll(() => typeof calls.releaseDownload).toBe('function');
    await page.clock.runFor(7000);
    await expect(page.getByRole('button', { name: 'Accedi al cockpit', exact: true })).toBeVisible();
    const response = page.waitForResponse('**/api/v1/report-exports/1/download'); await calls.releaseDownload();
    await (await response).finished(); await page.clock.runFor(100);
    await expect(page.getByRole('table', { name: 'Esportazioni CSV private' })).toHaveCount(0);
    await expect(page.locator('meta[name="csrf-token"]')).toHaveAttribute('content', 'csrf_exports_revoked');
    expect(calls.downloads).toBe(0);
});
