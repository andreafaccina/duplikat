import { test, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';

test.use({ timezoneId: 'America/Los_Angeles' });

const statuses = {
    paper: ['pending', 'simulated', 'rejected', 'failed'],
    terminals: ['queued', 'dispatched', 'unknown', 'filled', 'rejected', 'retry_requested', 'superseded'],
    ctrader: ['prepared', 'submitting', 'submitted', 'accepted', 'partially_filled', 'unknown', 'filled', 'rejected', 'retry_requested', 'superseded'],
};
const row = (changes = {}) => ({ id: 3, source: 'paper', occurred_at: '2026-12-04T01:00:00Z', rule_id: 7, action: 'open', status: 'simulated', master_name: 'Master report', follower_name: 'Follower report', source_symbol: 'EURUSD', target_symbol: 'EURUSD', side: 'buy', volume: '0.125000', volume_unit: 'lots', ...changes });
const filters = query => ({ source: query.get('source') || 'paper', date_from: query.get('date_from'), date_to: query.get('date_to'), status: query.get('status') || null });
const report = (query, changes = {}) => ({ data: [row({ source: query.get('source') || 'paper' })], next_cursor: null, filters: filters(query), statuses: statuses[query.get('source') || 'paper'], export_limit: 10000, ...changes });

async function mockReports(page, options = {}) {
    const calls = { reports: [], exports: [], methods: [], downloads: 0 };
    page.on('download', () => calls.downloads++);
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), url = new URL(request.url()), path = url.pathname;
        calls.methods.push(request.method());
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Report Tester', email: 'report@example.test', email_verified_at: '2026-12-04T00:00:00Z', copy_paused: false }, accounts: [], rules: [], positions: [], stats: {} } });
        if (path === '/api/v1/executions' || path === '/api/v1/audit') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/execution-reports') {
            calls.reports.push(Object.fromEntries(url.searchParams));
            const handler = options.reports?.[Math.min(calls.reports.length - 1, options.reports.length - 1)];
            const result = handler ? await handler(url.searchParams) : report(url.searchParams);
            if (result.httpStatus) return route.fulfill({ status: result.httpStatus, json: result.body });
            return route.fulfill({ json: result });
        }
        if (path === '/api/v1/execution-reports/export') {
            calls.exports.push({ query: Object.fromEntries(url.searchParams), accept: request.headers().accept });
            const result = options.exports?.[Math.min(calls.exports.length - 1, options.exports.length - 1)];
            if (result) return route.fulfill(result);
            return route.fulfill({ headers: { 'Content-Type': 'text/csv; charset=UTF-8', 'Content-Disposition': 'attachment; filename="duplikat-paper-2026-12-01-2026-12-04.csv"' }, body: '\uFEFFid,source\r\n3,paper\r\n' });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected request: ' + path } });
    });
    return calls;
}

async function openReports(page) {
    await page.clock.install({ time: new Date('2026-12-04T01:00:00Z') });
    await page.goto('/');
    await page.getByRole('button', { name: 'Report attività', exact: true }).click();
}

test('reports load on demand with UTC defaults, escaped names and explicit volume units', async ({ page }) => {
    const name = '<img src=x onerror="window.__reportXss=true">';
    const calls = await mockReports(page, { reports: [query => report(query, { data: [row({ master_name: name })] })] });
    await page.clock.install({ time: new Date('2026-12-04T01:00:00Z') });
    await page.goto('/');
    await expect(page.getByRole('heading', { name: 'Cockpit', exact: true })).toBeVisible();
    expect(calls.reports).toHaveLength(0);

    await page.getByRole('button', { name: 'Report attività', exact: true }).click();

    const table = page.getByRole('table', { name: 'Report attività di copia', exact: true });
    await expect(table.getByText(name, { exact: true })).toBeVisible();
    await expect(table.getByText('0,125 lotti', { exact: true })).toBeVisible();
    await expect(table.locator('time')).toHaveAttribute('datetime', '2026-12-04T01:00:00Z');
    await expect(table.locator('time')).toContainText('01:00:00');
    await expect(page.getByLabel('Dal giorno (UTC)', { exact: true })).toHaveValue('2026-12-01');
    await expect(page.getByLabel('Al giorno (UTC)', { exact: true })).toHaveValue('2026-12-04');
    expect(calls.reports[0]).toEqual({ source: 'paper', date_from: '2026-12-01', date_to: '2026-12-04' });
    await expect(page.locator('img[onerror]')).toHaveCount(0);
    expect(await page.evaluate(() => window.__reportXss)).toBeUndefined();
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    expect(calls.methods.every(method => method === 'GET')).toBe(true);
});

test('pagination uses applied filters and changing source resets the cursor without mixing rows', async ({ page }) => {
    const calls = await mockReports(page, { reports: [
        query => report(query, { next_cursor: 'first+cursor/=' }),
        query => report(query, { data: [row({ id: 2, master_name: 'Earlier master' }), row()] }),
        query => report(query, { data: [row({ id: 9, source: 'ctrader', status: 'filled', master_name: 'cTrader master', source_symbol: 'EURUSD.m', target_symbol: 'EURUSD.a', side: null, volume: '12345.67', volume_unit: 'broker_units' })] }),
    ] });
    await openReports(page);
    await page.getByRole('button', { name: 'Carica attività precedenti', exact: true }).click();
    await expect(page.getByRole('table', { name: 'Report attività di copia' }).getByRole('row')).toHaveCount(3);
    expect(calls.reports[1]).toEqual({ source: 'paper', date_from: '2026-12-01', date_to: '2026-12-04', cursor: 'first+cursor/=' });

    await page.getByRole('combobox', { name: 'Motore', exact: true }).selectOption('ctrader');
    await page.getByLabel('Dal giorno (UTC)', { exact: true }).fill('2026-11-01');
    await page.getByLabel('Al giorno (UTC)', { exact: true }).fill('2026-11-30');
    await page.getByRole('combobox', { name: 'Stato', exact: true }).selectOption('filled');
    await expect(page.getByRole('button', { name: 'Esporta CSV', exact: true })).toBeDisabled();
    await page.getByRole('button', { name: 'Applica filtri', exact: true }).click();

    const table = page.getByRole('table', { name: 'Report attività di copia' });
    await expect(table.getByRole('row')).toHaveCount(2);
    await expect(table.getByText('cTrader master', { exact: true })).toBeVisible();
    await expect(table.getByText('12.345,67 unità broker', { exact: true })).toBeVisible();
    await expect(table.getByText('EURUSD.m → EURUSD.a', { exact: true })).toBeVisible();
    await expect(table.getByText('Earlier master', { exact: true })).toHaveCount(0);
    expect(calls.reports[2]).toEqual({ source: 'ctrader', date_from: '2026-11-01', date_to: '2026-11-30', status: 'filled' });
    await expect(page.getByRole('button', { name: 'Carica attività precedenti', exact: true })).toHaveCount(0);
});

test('CSV download uses applied filters, a safe filename and revokes its object URL', async ({ page }) => {
    await page.addInitScript(() => {
        window.__reportCreatedUrls = []; window.__reportRevokedUrls = [];
        const create = URL.createObjectURL.bind(URL), revoke = URL.revokeObjectURL.bind(URL);
        URL.createObjectURL = blob => { const url = create(blob); window.__reportCreatedUrls.push(url); return url; };
        URL.revokeObjectURL = url => { window.__reportRevokedUrls.push(url); revoke(url); };
    });
    const csv = '\uFEFFid,source\r\n9,terminals\r\n';
    const calls = await mockReports(page, { exports: [{ headers: { 'Content-Type': 'text/csv; charset=UTF-8', 'Content-Disposition': 'attachment; filename="../../unsafe.html"' }, body: csv }] });
    await openReports(page);
    await page.getByRole('combobox', { name: 'Motore', exact: true }).selectOption('terminals');
    await expect(page.getByRole('button', { name: 'Esporta CSV', exact: true })).toBeDisabled();
    await page.getByRole('button', { name: 'Applica filtri', exact: true }).click();

    const [file] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Esporta CSV', exact: true }).click()]);

    expect(file.suggestedFilename()).toBe('duplikat-terminals-2026-12-01-2026-12-04.csv');
    expect(await readFile(await file.path(), 'utf8')).toBe(csv);
    expect(calls.exports).toEqual([{ query: { source: 'terminals', date_from: '2026-12-01', date_to: '2026-12-04' }, accept: 'application/json' }]);
    const urls = await page.evaluate(() => ({ created: window.__reportCreatedUrls, revoked: window.__reportRevokedUrls }));
    expect(urls.created).toHaveLength(1);
    expect(urls.revoked).toEqual(urls.created);
    expect(calls.methods.every(method => method === 'GET')).toBe(true);
});

test('a failed filter request preserves the previous result and prevents exporting mismatched filters', async ({ page }) => {
    const calls = await mockReports(page, { reports: [
        query => report(query),
        () => ({ httpStatus: 422, body: { message: 'Periodo non valido.', errors: { date_to: ['Seleziona al massimo 31 giorni.'] } } }),
    ] });
    await openReports(page);
    await page.getByLabel('Al giorno (UTC)', { exact: true }).fill('2027-01-10');
    await page.getByRole('button', { name: 'Applica filtri', exact: true }).click();

    await expect(page.getByRole('alert')).toHaveText('Seleziona al massimo 31 giorni.');
    await expect(page.getByText('Master report', { exact: true })).toBeVisible();
    await expect(page.getByText('Aggiornamento non riuscito.', { exact: false })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Esporta CSV', exact: true })).toBeDisabled();
    expect(calls.exports).toHaveLength(0);
});

test('export validation, rate limiting and an unexpected JSON success never become downloaded files', async ({ page }) => {
    const calls = await mockReports(page, { exports: [
        { status: 422, json: { errors: { export: ['Il report supera 10000 righe. Restringi i filtri.'] } } },
        { status: 429, json: { message: 'Troppe esportazioni. Attendi prima di riprovare.' } },
        { status: 200, json: { message: 'Il file CSV non è disponibile.' } },
    ] });
    await openReports(page);
    const button = page.getByRole('button', { name: 'Esporta CSV', exact: true });

    await button.click();
    await expect(page.getByRole('alert')).toHaveText('Il report supera 10000 righe. Restringi i filtri.');
    await button.click();
    await expect(page.getByRole('alert')).toHaveText('Troppe esportazioni. Attendi prima di riprovare.');
    await button.click();
    await expect(page.getByRole('alert')).toHaveText('Il file CSV non è disponibile.');

    expect(calls.exports).toHaveLength(3);
    expect(calls.downloads).toBe(0);
    await expect(page.getByText('Master report', { exact: true })).toBeVisible();
});

test('a revoked session during export clears private report rows and updates the CSRF token', async ({ page }) => {
    const calls = await mockReports(page, { exports: [{ status: 401, json: { message: 'La sessione è stata revocata. Accedi nuovamente.', csrf_token: 'csrf_report_revoked' } }] });
    await openReports(page);
    await expect(page.getByText('Master report', { exact: true })).toBeVisible();

    await page.getByRole('button', { name: 'Esporta CSV', exact: true }).click();

    await expect(page.getByRole('button', { name: 'Accedi al cockpit', exact: true })).toBeVisible();
    await expect(page.getByText('Master report', { exact: true })).toHaveCount(0);
    await expect(page.locator('meta[name="csrf-token"]')).toHaveAttribute('content', 'csrf_report_revoked');
    expect(calls.downloads).toBe(0);
});

test('an initial report failure can be retried without claiming an empty result before success', async ({ page }) => {
    await mockReports(page, { reports: [
        () => ({ httpStatus: 503, body: { message: 'Report temporaneamente non disponibile.' } }),
        query => report(query, { data: [] }),
    ] });
    await openReports(page);
    await expect(page.getByText('Report non disponibile.', { exact: false })).toBeVisible();
    await expect(page.getByText('Nessuna attività nei filtri applicati.', { exact: true })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Esporta CSV', exact: true })).toBeDisabled();

    await page.getByRole('button', { name: 'Applica filtri', exact: true }).click();

    await expect(page.getByText('Nessuna attività nei filtri applicati.', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Esporta CSV', exact: true })).toBeEnabled();
});
