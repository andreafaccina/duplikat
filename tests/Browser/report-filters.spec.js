import { test, expect } from '@playwright/test';

const accounts = [{ id: 1, config_version: 0, name: 'Master report', platform: 'mt5', mode: 'terminal_demo', status: 'active' }, { id: 2, config_version: 0, name: 'Follower report', platform: 'mt4', mode: 'terminal_demo', status: 'active' }];
const rules = [{ id: 7, config_version: 0, master_account_id: 1, follower_account_id: 2, enabled: true, multiplier_bps: 10000, symbols: ['EURUSD'] }];
const canonical = query => {
    const filters = { source: query.get('source') || 'paper', date_from: query.get('date_from'), date_to: query.get('date_to'), status: query.get('status') || null };
    for (const key of ['account_id', 'rule_id']) if (query.get(key)) filters[key] = Number(query.get(key));
    if (query.get('source_symbol')) filters.source_symbol = query.get('source_symbol');
    return filters;
};

async function mockFilters(page, options = {}) {
    const calls = { reports: [], downloads: [], creates: [] };
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), url = new URL(request.url()), path = url.pathname;
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Report Tester', email: 'reports@example.test', email_verified_at: '2026-12-01T10:00:00Z' }, accounts, rules, positions: [], stats: {} } });
        if (path === '/api/v1/audit' || path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/execution-reports') {
            calls.reports.push(Object.fromEntries(url.searchParams));
            return route.fulfill({ json: { data: [], next_cursor: options.cursor && !url.searchParams.has('cursor') ? 'older_cursor' : null, filters: canonical(url.searchParams), statuses: ['pending', 'simulated', 'rejected', 'failed'], export_limit: 10000 } });
        }
        if (path === '/api/v1/execution-reports/export') {
            calls.downloads.push(Object.fromEntries(url.searchParams));
            return route.fulfill({ headers: { 'Content-Type': 'text/csv; charset=UTF-8' }, body: '\uFEFFid,source\r\n' });
        }
        if (path === '/api/v1/report-exports' && request.method() === 'GET') return route.fulfill({ json: { data: [], limits: { max_rows: 100000, active_per_user: 2, ttl_hours: 24 } } });
        if (path === '/api/v1/report-exports' && request.method() === 'POST') {
            const body = request.postDataJSON(); calls.creates.push(body);
            if (options.uncertain && calls.creates.length < 3) return route.fulfill({ status: 503, json: { message: 'Richiesta non confermata.' } });
            const { idempotency_key, ...filters } = body;
            return route.fulfill({ status: 202, json: { export: { id: 9, source: filters.source, filters, status: 'pending', rows: 0, bytes: 0, created_at: '2026-12-06T10:00:00Z', completed_at: null, expires_at: '2026-12-07T10:00:00Z', error_code: null }, replayed: false } });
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

async function setFilters(page, symbol = 'EURUSD.m') {
    await page.getByLabel('Conto nel report', { exact: true }).selectOption('2');
    await page.getByLabel('Regola nel report', { exact: true }).selectOption('7');
    await page.getByLabel('Simbolo master esatto', { exact: true }).fill(symbol);
}

test('account rule and exact source symbol propagate to applied pagination and immediate CSV filters', async ({ page }) => {
    const calls = await mockFilters(page, { cursor: true });
    await openReports(page);
    await setFilters(page);
    await expect(page.getByRole('button', { name: 'Esporta CSV', exact: true })).toBeDisabled();
    await page.getByRole('button', { name: 'Applica filtri', exact: true }).click();
    await expect(page.getByText('Simbolo master: EURUSD.m', { exact: false })).toBeVisible();
    await page.getByRole('button', { name: 'Carica attività precedenti', exact: true }).click();
    const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Esporta CSV', exact: true }).click()]);
    expect(download.suggestedFilename()).toContain('duplikat-paper');
    expect(calls.reports[1]).toEqual({ source: 'paper', date_from: '2026-12-01', date_to: '2026-12-06', account_id: '2', rule_id: '7', source_symbol: 'EURUSD.m' });
    expect(calls.reports[2]).toEqual({ ...calls.reports[1], cursor: 'older_cursor' });
    expect(calls.downloads).toEqual([calls.reports[1]]);
});

test('async exports retain optional filters and retry keys change only when the applied selection changes', async ({ page }) => {
    const calls = await mockFilters(page, { uncertain: true });
    await openReports(page);
    await setFilters(page);
    await page.getByRole('button', { name: 'Applica filtri', exact: true }).click();
    const create = page.getByRole('button', { name: 'Prepara CSV in background', exact: true });
    await create.click();
    await expect(page.getByRole('alert', { name: 'Errore esportazioni' })).toHaveText('Richiesta non confermata.');
    await create.click();
    await expect(page.getByRole('alert', { name: 'Errore esportazioni' })).toHaveText('Richiesta non confermata.');
    expect(calls.creates[0]).toMatchObject({ account_id: 2, rule_id: 7, source_symbol: 'EURUSD.m' });
    expect(calls.creates[1].idempotency_key).toBe(calls.creates[0].idempotency_key);
    await page.getByLabel('Simbolo master esatto', { exact: true }).fill('GBPUSD_m');
    await expect(create).toBeDisabled();
    await page.getByRole('button', { name: 'Applica filtri', exact: true }).click();
    await create.click();
    await expect(page.getByText('Preparazione richiesta.', { exact: false })).toBeVisible();
    expect(calls.creates[2].idempotency_key).not.toBe(calls.creates[0].idempotency_key);
    expect(calls.creates[2].source_symbol).toBe('GBPUSD_m');
    await expect(page.getByRole('table', { name: 'Esportazioni CSV private' })).toContainText('Conto: Follower report · Regola #7 · Simbolo master: GBPUSD_m');
});

test('empty optional filters are omitted and invalid wildcard symbols cannot apply or export', async ({ page }) => {
    const calls = await mockFilters(page);
    await openReports(page);
    await setFilters(page, 'EURUSD%');
    await expect(page.getByRole('button', { name: 'Applica filtri', exact: true })).toBeDisabled();
    await expect(page.getByRole('button', { name: 'Prepara CSV in background', exact: true })).toBeDisabled();
    expect(calls.reports).toHaveLength(1);
    await page.getByLabel('Conto nel report', { exact: true }).selectOption('');
    await page.getByLabel('Regola nel report', { exact: true }).selectOption('');
    await page.getByLabel('Simbolo master esatto', { exact: true }).fill('');
    await page.getByRole('button', { name: 'Applica filtri', exact: true }).click();
    expect(calls.reports[1]).toEqual({ source: 'paper', date_from: '2026-12-01', date_to: '2026-12-06' });
    await page.getByRole('button', { name: 'Prepara CSV in background', exact: true }).click();
    await expect(page.getByText('Preparazione richiesta.', { exact: false })).toBeVisible();
    expect(Object.keys(calls.creates[0])).toEqual(['source', 'date_from', 'date_to', 'status', 'idempotency_key']);
});
