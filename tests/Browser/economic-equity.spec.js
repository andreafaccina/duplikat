import { test, expect } from '@playwright/test';

const accounts = [1, 2].map(id => ({ id, config_version: 0, name: `Conto equity ${id}`, platform: 'mt5', mode: 'terminal_live', currency: 'EUR', status: 'active' }));
const reportFilters = query => ({ date_from: query.get('date_from'), date_to: query.get('date_to'), source: query.get('source') || 'all', scope: query.get('scope') || 'all', account_id: query.has('account_id') ? Number(query.get('account_id')) : null, rule_id: null, symbol: null, currency: null });
const observation = (date, equity) => ({ date, observed_at: `${date}T10:00:00.000000Z`, balance: equity, equity, unrealized_pnl: '0.00000000' });
function equityResponse(query, changes = {}) {
    const series = [observation('2026-12-01', '9007199254740993.00000001'), observation('2026-12-03', '9007199254740993.00000002')];
    return { generated_at: '2026-12-09T12:00:00.000000Z', filters: { account_id: Number(query.get('account_id')), date_from: query.get('date_from'), date_to: query.get('date_to') },
        account: { id: Number(query.get('account_id')), name: `Conto equity ${query.get('account_id')}`, source: 'mt5', currency: 'EUR' },
        sampling: { unit: 'utc_day', strategy: 'last_observation', interpolated: false }, series, calculation_period: { from: series[0].observed_at, to: series[1].observed_at },
        cashflow_check_period: { from: '2026-11-30T23:59:55.000000Z', to: '2026-12-04T00:00:04.999000Z', guard_seconds: 5 },
        twr: { state: 'calculated', reason: null, percent: '0.00000000' }, coverage: { complete: true, limited: false }, observed_drawdown: { amount: '0.00000000', currency: 'EUR' },
        limits: { max_days: 366, max_points: 366, max_coverage_windows: 5000 }, notes: [], ...changes };
}
async function setup(page, equity) {
    const state = { reads: [], mutations: [] };
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), url = new URL(request.url()), path = url.pathname;
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Equity owner', email: 'equity@example.test', email_verified_at: '2026-12-01T10:00:00Z' }, accounts, rules: [], positions: [], stats: {} } });
        if (path === '/api/v1/audit' || path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/economic-reports/summary') return route.fulfill({ json: { generated_at: '2026-12-09T12:00:00Z', filters: reportFilters(url.searchParams), currencies: [], accounts: [], account_results: [], coverage_complete: false, limited: false, limits: { max_days: 366, max_rows: 20000, csv_rows: 10000 }, notes: [] } });
        if (path === '/api/v1/economic-reports/deals') return route.fulfill({ json: { generated_at: '2026-12-09T12:00:00Z', filters: reportFilters(url.searchParams), data: [], next_cursor: null } });
        if (path === '/api/v1/economic-reports/equity') { state.reads.push(Object.fromEntries(url.searchParams)); return route.fulfill(await equity?.(url.searchParams, state.reads.length) || { json: equityResponse(url.searchParams) }); }
        if (request.method() !== 'GET') state.mutations.push(path);
        return route.fulfill({ status: 404, json: { message: 'Unexpected test endpoint' } });
    });
    await page.clock.install({ time: new Date('2026-12-09T12:00:00Z') });
    await page.goto('/');
    await page.getByRole('button', { name: 'Report economico', exact: true }).click();
    return state;
}
async function load(page, account = '1') {
    await page.getByRole('combobox', { name: 'Conto per equity osservata', exact: true }).selectOption(account);
    await page.getByRole('button', { name: 'Carica equity osservata', exact: true }).click();
}

test('equity is explicitly loaded and preserves precise amounts with unconnected observed samples', async ({ page }) => {
    const state = await setup(page);
    expect(state.reads).toEqual([]);
    await load(page);
    const table = page.getByRole('table', { name: 'Storico equity osservata', exact: true });
    await expect(table).toContainText('9.007.199.254.740.993,00000001 EUR');
    await expect(table.locator('tbody tr')).toHaveCount(2);
    await expect(page.getByRole('region', { name: 'Rendimento osservato', exact: true })).toContainText('0,00%');
    const chart = page.getByRole('img', { name: 'Campioni equity osservati in EUR', exact: true });
    await expect(chart.locator('circle')).toHaveCount(2);
    await expect(chart.locator('polyline,path')).toHaveCount(0);
    expect(await chart.locator('circle').first().getAttribute('cy')).not.toMatch(/NaN|Infinity/);
    expect(state.reads).toEqual([{ account_id: '1', date_from: '2026-12-01', date_to: '2026-12-09' }]);
    expect(state.mutations).toEqual([]);
});

test('capital flows show an unavailable return while retaining observed equity', async ({ page }) => {
    await setup(page, query => ({ json: equityResponse(query, { twr: { state: 'unavailable', reason: 'cashflow_boundary_unavailable', percent: null }, observed_drawdown: { amount: null, currency: 'EUR' } }) }));
    await load(page);
    const result = page.getByRole('region', { name: 'Rendimento osservato', exact: true });
    await expect(result).toContainText('TWR nel periodo osservato: Non disponibile');
    await expect(result).toContainText('flussi di capitale senza valutazioni verificate');
    await expect(page.getByRole('table', { name: 'Storico equity osservata', exact: true })).toBeVisible();
    await expect(result).not.toContainText('0,00%');
});

test('account changes invalidate old replies and malformed proof never renders certified performance', async ({ page }) => {
    let release, entered;
    const enteredPromise = new Promise(resolve => { entered = resolve; });
    const blocked = new Promise(resolve => { release = resolve; });
    await setup(page, async (query, count) => {
        if (count === 1) { entered(); await blocked; }
        return { json: equityResponse(query, count === 2 ? { coverage: { complete: false, limited: false } } : {}) };
    });
    await load(page);
    await enteredPromise;
    await page.getByRole('combobox', { name: 'Conto per equity osservata', exact: true }).selectOption('2');
    release();
    await expect(page.getByRole('table', { name: 'Storico equity osservata', exact: true })).toHaveCount(0);
    await page.getByRole('button', { name: 'Carica equity osservata', exact: true }).click();
    await expect(page.getByRole('alert', { name: 'Errore equity osservata', exact: true })).toBeVisible();
    await expect(page.getByRole('region', { name: 'Rendimento osservato', exact: true })).toHaveCount(0);
});
