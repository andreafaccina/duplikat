import { test, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';

test.use({ timezoneId: 'America/Los_Angeles' });
const money = value => String(value).includes('.') ? String(value) : `${value}.00000000`;
const account = (id, changes = {}) => ({ id, config_version: 0, name: `Conto economico ${id}`, platform: 'mt5', mode: 'terminal_demo', currency: 'EUR', status: 'active', ...changes });
const filters = query => ({ date_from: query.get('date_from'), date_to: query.get('date_to'), source: query.get('source') || 'all', scope: query.get('scope') || 'all', account_id: query.has('account_id') ? Number(query.get('account_id')) : null, rule_id: query.has('rule_id') ? Number(query.get('rule_id')) : null, symbol: query.get('symbol'), currency: query.get('currency') });
const totals = (currency = 'EUR', changes = {}) => ({ currency, deal_count: 2, closed_deals: 1, winning_closed_deals: 1, losing_closed_deals: 0, flat_closed_deals: 0, gross_profit: money(12), adjustments: money(0), commission: money(-2), swap: money(0), fee: money(0), cashflow: money(100), net_profit: money(10), observed_net_profit: money(10), complete_costs: true, coverage_complete: true, unverified_deals: 0, conflict_deals: 0, win_rate: '100.00', profit_factor: null, max_drawdown: money(0), curve: [{ date: '2026-12-01', gross_profit: money(0), adjustments: money(0), net_profit: money(-2), observed_net_profit: money(-2), cumulative_net_profit: money(-2), drawdown: money(2) }, { date: '2026-12-09', gross_profit: money(12), adjustments: money(0), net_profit: money(12), observed_net_profit: money(12), cumulative_net_profit: money(10), drawdown: money(0) }], ...changes });
const deal = changes => ({ id: 21, source: 'mt5', external_id: '18446744073709551615', occurred_at: '2026-12-09T00:15:00Z', account_id: 1, account_name: 'Conto economico 1', rule_id: 11, attribution: 'copied', basis: 'deal_cashflow', kind: 'close', symbol: 'EURUSD.m', side: 'buy', volume: '0.12345600', volume_unit: 'lots', price: '1.2345678900', currency: 'EUR', gross_profit: money(12), commission: money(-2), swap: money(0), fee: money(0), cashflow: money(0), net_profit: money(10), costs_complete: true, conflicted: false, ...changes });

async function mockEconomic(page, options = {}) {
    const state = { owner: 1, reads: [], dealReads: [], downloads: [], mutations: [], rules: [{ id: 11, config_version: 0, master_account_id: 1, follower_account_id: 2, multiplier_bps: 10000, symbols: ['EURUSD'], enabled: false }], accounts: options.accounts || [account(1), account(2, { platform: 'ctrader', mode: 'ctrader_demo', currency: 'USD' }), account(3, { mode: 'paper' })] };
    const summary = query => {
        const groups = options.groups || [totals()];
        return { generated_at: '2026-12-09T00:30:00Z', filters: filters(query), currencies: groups, accounts: state.accounts.map(item => ({ ...item, coverage: item.mode === 'paper' ? [] : [{ from: `${query.get('date_from')}T00:00:00Z`, to: `${query.get('date_to')}T00:30:00Z`, complete: true, reason: null, updated_at: '2026-12-09T00:20:00Z' }], snapshot: item.mode === 'paper' ? null : { balance: money(2000), equity: '1999.12345678', unrealized_pnl: '-0.87654322', currency: item.currency, observed_at: '2026-12-09T00:25:00Z', stale: false } })), account_results: groups.map((item, index) => ({ account_id: index + 1, ...item })), coverage_complete: options.coverage ?? true, limited: false, limits: { max_days: 366, max_rows: 20000, csv_rows: 10000 }, notes: [] };
    };
    const dealPage = query => ({ generated_at: '2026-12-09T00:30:01Z', filters: filters(query), data: [deal()], next_cursor: null });
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), url = new URL(request.url()), path = url.pathname;
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: state.owner, name: `Utente ${state.owner}`, email: 'economic@example.test', email_verified_at: '2026-12-01T10:00:00Z', copy_paused: false }, accounts: state.accounts, rules: state.rules, positions: [], stats: {} } });
        if (path === '/api/v1/audit' || path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/economic-reports/summary') { state.reads.push(Object.fromEntries(url.searchParams)); return route.fulfill(await options.summary?.(state, url.searchParams, state.reads.length) || { json: summary(url.searchParams) }); }
        if (path === '/api/v1/economic-reports/deals') { state.dealReads.push(Object.fromEntries(url.searchParams)); return route.fulfill(await options.deals?.(state, url.searchParams, state.dealReads.length) || { json: dealPage(url.searchParams) }); }
        if (path === '/api/v1/economic-reports/export') {
            state.downloads.push({ query: Object.fromEntries(url.searchParams), headers: request.headers() });
            return route.fulfill(await options.export?.(state) || { headers: { 'Content-Type': 'text/csv; charset=UTF-8', 'Content-Disposition': 'attachment; filename="duplikat-economic-report-2026-12-09.csv"' }, body: '\uFEFFid,net_profit\r\n21,10.00000000\r\n' });
        }
        if (request.method() !== 'GET') state.mutations.push({ path, method: request.method() });
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request: ' + path } });
    });
    return state;
}
async function open(page) {
    await page.clock.install({ time: new Date('2026-12-09T00:30:00Z') });
    await page.goto('/'); await page.getByRole('button', { name: 'Report economico', exact: true }).click();
    return page.getByRole('region', { name: 'Filtri report economico', exact: true });
}

test('economic reports load only on navigation with UTC defaults exact decimal strings and separate currencies', async ({ page }) => {
    const large = '9007199254740993.00000001';
    const state = await mockEconomic(page, { groups: [totals('EUR', { gross_profit: large }), totals('USD')], accounts: [account(1, { name: '<img src=x onerror="window.__economicXss=true">' }), account(2, { currency: 'USD' })] });
    await page.clock.install({ time: new Date('2026-12-09T00:30:00Z') }); await page.goto('/');
    expect(state.reads).toEqual([]);
    await page.getByRole('button', { name: 'Report economico', exact: true }).click();

    await expect(page.getByRole('region', { name: 'Risultati in EUR', exact: true })).toContainText('9.007.199.254.740.993,00000001 EUR');
    await expect(page.getByRole('region', { name: 'Risultati in EUR', exact: true })).toContainText('−2,00 EUR');
    await expect(page.getByRole('region', { name: 'Risultati in USD', exact: true })).toContainText('10,00 USD');
    await expect(page.getByText('Nessuna conversione valutaria automatica.', { exact: false })).toBeVisible();
    await expect(page.getByRole('img', { name: 'Risultato realizzato cumulato in EUR', exact: true })).toBeVisible();
    expect(await page.locator('svg polyline').first().getAttribute('points')).not.toMatch(/NaN|Infinity/);
    await expect(page.getByRole('table', { name: 'Riepilogo economico per conto' })).toContainText('<img src=x onerror="window.__economicXss=true">');
    await expect(page.locator('img[onerror]')).toHaveCount(0); expect(await page.evaluate(() => window.__economicXss)).toBeUndefined();
    await expect(page.getByRole('table', { name: 'Registro economico dei deal' })).toContainText('18446744073709551615');
    expect(state.reads).toEqual([{ date_from: '2026-12-01', date_to: '2026-12-09', source: 'all', scope: 'all' }]);
    await page.clock.runFor(15000); expect(state.reads).toHaveLength(1);
    await page.screenshot({ path: '.codex/economic-desktop.png', fullPage: true });
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await page.screenshot({ path: '.codex/economic-mobile.png', fullPage: true });
    expect(state.mutations).toEqual([]);
});

test('incomplete history and costs never present a partial net as verified or draw a fabricated zero curve', async ({ page }) => {
    const partial = totals('EUR', { complete_costs: false, coverage_complete: false, unverified_deals: 1, commission: null, swap: null, fee: null, net_profit: null, observed_net_profit: '8.12345678', max_drawdown: null, curve: [{ date: '2026-12-09', gross_profit: money(12), adjustments: money(0), net_profit: null, observed_net_profit: '8.12345678', cumulative_net_profit: null, drawdown: null }] });
    await mockEconomic(page, { groups: [partial], coverage: false, deals: (state, query) => ({ json: { generated_at: '2026-12-09T00:30:01Z', filters: filters(query), data: [deal({ costs_complete: false, commission: null, net_profit: null })], next_cursor: null } }) });
    await open(page);

    const section = page.getByRole('region', { name: 'Risultati in EUR', exact: true });
    await expect(section.getByText('Netto osservato, parziale:', { exact: false })).toContainText('8,12345678 EUR');
    await expect(section.getByText('Netto da verificare', { exact: true })).toBeVisible();
    await expect(section.getByText('Non disponibile', { exact: true })).toHaveCount(6);
    await expect(page.getByText('Storico incompleto.', { exact: true })).toBeVisible();
    await expect(page.getByRole('img', { name: /Risultato realizzato cumulato/ })).toHaveCount(0);
    await expect(page.getByText('Grafico netto non disponibile:', { exact: false })).toBeVisible();
    await expect(page.getByRole('table', { name: 'Registro economico dei deal', exact: true })).toContainText('Swap: Non verificato');
    await expect(page.getByRole('table', { name: 'Registro economico dei deal', exact: true })).toContainText('Altri: Non verificato');
});

test('canonical ten-decimal prices preserve their precision while monetary amounts remain limited to eight decimals', async ({ page }) => {
    let rows = [deal({ price: '1.1200000000' }), deal({ id: 22, price: '9007199254740993.1234567891', commission: '-2.12345678', net_profit: '9.87654322' })];
    await mockEconomic(page, { deals: (state, query) => ({ json: { generated_at: '2026-12-09T00:30:01Z', filters: filters(query), data: rows, next_cursor: null } }) });
    await open(page);
    const table = page.getByRole('table', { name: 'Registro economico dei deal', exact: true });
    await expect(table).toContainText('Prezzo: 1,12');
    await expect(table).toContainText('Prezzo: 9.007.199.254.740.993,1234567891');
    await expect(table).toContainText('−2,12345678 EUR');
    await expect(page.getByRole('alert', { name: 'Errore report economico' })).toHaveCount(0);

    for (const invalid of [{ price: '1.12345678901' }, { commission: '-2.1234567890' }]) {
        rows = [deal(invalid)];
        await page.getByRole('button', { name: 'Aggiorna report economico', exact: true }).click();
        await expect(page.getByRole('alert', { name: 'Errore report economico' })).toBeVisible();
        await expect(table).toContainText('Prezzo: 9.007.199.254.740.993,1234567891');
        await expect(page.getByRole('button', { name: 'Scarica CSV economico', exact: true })).toBeDisabled();
    }
});

test('broker adjustments are shown separately from trade gross and missing adjustment fields never become zero', async ({ page }) => {
    let missing = false;
    const adjustment = '-3.12345678', net = '-3.12345679';
    const group = () => totals('EUR', { deal_count: 1, closed_deals: 0, winning_closed_deals: 0, losing_closed_deals: 0, flat_closed_deals: 0, gross_profit: money(0), adjustments: adjustment, commission: money(0), fee: '-0.00000001', cashflow: money(0), net_profit: net, observed_net_profit: net, win_rate: null, profit_factor: null, max_drawdown: '3.12345679', curve: [{ date: '2026-12-09', gross_profit: money(0), adjustments: adjustment, net_profit: net, observed_net_profit: net, cumulative_net_profit: net, drawdown: '3.12345679' }] });
    await mockEconomic(page, { summary: (state, query) => {
        const currency = group(); if (missing) delete currency.adjustments;
        return { json: { generated_at: '2026-12-09T00:30:00Z', filters: filters(query), currencies: [currency], accounts: [], account_results: [{ account_id: 1, ...group() }], coverage_complete: true, limited: false, limits: { max_days: 366, max_rows: 20000, csv_rows: 10000 }, notes: [] } };
    }, deals: (state, query) => ({ json: { generated_at: '2026-12-09T00:30:01Z', filters: filters(query), data: [deal({ kind: 'adjustment', gross_profit: adjustment, commission: money(0), fee: '-0.00000001', net_profit: net, volume: null, volume_unit: null, price: null, side: null, symbol: null })], next_cursor: null } }) });
    await open(page);
    const region = page.getByRole('region', { name: 'Risultati in EUR', exact: true });
    await expect(region.locator('.economic-kpis > div').filter({ hasText: 'Risultato lordo delle operazioni' })).toContainText('0,00 EUR');
    await expect(region.locator('.economic-kpis > div').filter({ hasText: 'Rettifiche / interessi' })).toContainText('−3,12345678 EUR');
    await expect(region.locator('.economic-kpis > div').filter({ hasText: 'Risultato netto verificato' })).toContainText('−3,12345679 EUR');
    await expect(page.getByRole('table', { name: 'Risultati economici giornalieri' })).toContainText('Rettifiche / interessi');
    await expect(page.getByRole('table', { name: 'Riepilogo economico per conto' })).toContainText('−3,12345678 EUR');
    await expect(page.getByRole('table', { name: 'Registro economico dei deal' })).toContainText('Lordo / rettifica');
    await expect(page.getByRole('table', { name: 'Registro economico dei deal' })).toContainText('Rettifica / interessi');
    missing = true; await page.getByRole('button', { name: 'Aggiorna report economico', exact: true }).click();
    await expect(page.getByRole('alert', { name: 'Errore report economico' })).toBeVisible();
    await expect(region.locator('.economic-kpis > div').filter({ hasText: 'Rettifiche / interessi' })).toContainText('−3,12345678 EUR');
});

test('applied economic filters drive pagination and authenticated complete CSV while drafts remain separate', async ({ page }) => {
    const state = await mockEconomic(page, { deals: (state, query) => ({ json: { generated_at: '2026-12-09T00:30:01Z', filters: filters(query), data: [deal({ id: query.has('cursor') ? 20 : 21 })], next_cursor: query.has('cursor') ? null : 'economic+cursor/=' } }) });
    await open(page);
    await page.getByRole('combobox', { name: 'Connettore economico', exact: true }).selectOption('mt5');
    await page.getByRole('combobox', { name: 'Conto economico', exact: true }).selectOption('1');
    await page.getByRole('combobox', { name: 'Regola economica', exact: true }).selectOption('11');
    await page.getByRole('combobox', { name: 'Ambito economico', exact: true }).selectOption('copied');
    await page.getByLabel('Simbolo esatto del broker', { exact: true }).fill('EURUSD.m'); await page.getByLabel('Valuta', { exact: true }).fill('eur');
    await expect(page.getByRole('button', { name: 'Scarica CSV economico', exact: true })).toBeDisabled();
    await page.getByRole('button', { name: 'Applica filtri economici', exact: true }).click();
    await page.getByRole('button', { name: 'Deal meno recenti', exact: true }).click();
    await expect(page.getByText('Pagina 2', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Deal precedenti nella navigazione', exact: true }).click();
    await expect(page.getByText('Pagina 1', { exact: true })).toBeVisible();
    const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Scarica CSV economico', exact: true }).click()]);

    const expected = { date_from: '2026-12-01', date_to: '2026-12-09', source: 'mt5', scope: 'copied', account_id: '1', rule_id: '11', symbol: 'EURUSD.m', currency: 'EUR' };
    expect(state.reads.at(-1)).toEqual(expected);
    expect(state.dealReads[2]).toEqual({ ...expected, cursor: 'economic+cursor/=' });
    expect(state.downloads[0].query).toEqual(expected);
    expect(state.downloads[0].headers['x-csrf-token']).toBeTruthy();
    expect(download.suggestedFilename()).toBe('duplikat-economic-report-2026-12-09.csv');
    expect(await readFile(await download.path(), 'utf8')).toContain('21,10.00000000');
    expect(state.mutations).toEqual([]);
});

test('invalid period symbols and currencies do not request new financial data', async ({ page }) => {
    const state = await mockEconomic(page); await open(page);
    const apply = page.getByRole('button', { name: 'Applica filtri economici', exact: true });
    await page.getByLabel('Dal giorno economico (UTC)', { exact: true }).fill('2025-01-01'); await expect(apply).toBeDisabled();
    await page.getByLabel('Dal giorno economico (UTC)', { exact: true }).fill('2026-12-01');
    await page.getByLabel('Simbolo esatto del broker', { exact: true }).fill('EURUSD%'); await expect(apply).toBeDisabled();
    await page.getByLabel('Simbolo esatto del broker', { exact: true }).fill('EURUSD.m');
    await page.getByLabel('Valuta', { exact: true }).fill('€'); await expect(apply).toBeDisabled();
    expect(state.reads).toHaveLength(1); expect(state.downloads).toEqual([]);
});

test('a failed refresh or malformed monetary DTO preserves the previous result and blocks its CSV', async ({ page }) => {
    let response;
    const state = await mockEconomic(page, { summary: (state, query, call) => call === 1 ? undefined : response });
    await open(page); await expect(page.getByRole('region', { name: 'Risultati in EUR', exact: true })).toBeVisible();
    response = { status: 503, json: { message: 'Non disponibile.' } };
    await page.getByRole('button', { name: 'Aggiorna report economico', exact: true }).click();
    await expect(page.getByRole('alert', { name: 'Errore report economico' })).toContainText('Restano visibili');
    await expect(page.getByRole('region', { name: 'Risultati in EUR', exact: true })).toContainText('10,00 EUR');
    await expect(page.getByRole('button', { name: 'Scarica CSV economico', exact: true })).toBeDisabled();
    response = { json: { generated_at: '2026-12-09T00:30:00Z', filters: filters(new URLSearchParams(state.reads[0])), coverage_complete: true, limited: false, limits: { max_days: 366, max_rows: 20000, csv_rows: 10000 }, currencies: [totals('EUR', { gross_profit: 0 })], accounts: [], account_results: [], notes: [] } };
    await page.getByRole('button', { name: 'Aggiorna report economico', exact: true }).click();
    await expect(page.getByRole('alert', { name: 'Errore report economico' })).toBeVisible();
    await expect(page.getByRole('region', { name: 'Risultati in EUR', exact: true })).toContainText('12,00 EUR');
    expect(state.downloads).toEqual([]);
});

test('an empty paper workspace has no invented economic profit or broker snapshot', async ({ page }) => {
    await mockEconomic(page, { groups: [], accounts: [account(3, { mode: 'paper' })], coverage: false, deals: (state, query) => ({ json: { generated_at: '2026-12-09T00:30:01Z', filters: filters(query), data: [], next_cursor: null } }) });
    await open(page);

    await expect(page.getByText('Nessun risultato economico importato per questi filtri.', { exact: false })).toBeVisible();
    await expect(page.getByText('Conto paper: nessun rendiconto economico del broker.', { exact: true })).toBeVisible();
    await expect(page.getByText('Snapshot economico attuale non disponibile.', { exact: true })).toBeVisible();
    await expect(page.getByRole('img', { name: /cumulato/ })).toHaveCount(0);
    await expect(page.getByText('0,00 EUR', { exact: true })).toHaveCount(0);
});

test('a late financial 401 and its CSRF token cannot expire a newly opened report for the same owner', async ({ page }) => {
    let release;
    await mockEconomic(page, { summary: (state, query, call) => call === 1 ? new Promise(resolve => { release = () => resolve({ status: 401, json: { message: 'Sessione precedente.', csrf_token: 'csrf_old_economic_session' } }); }) : undefined });
    await open(page); await expect.poll(() => typeof release).toBe('function');
    const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
    await page.getByRole('button', { name: 'Cockpit', exact: true }).click();
    await page.getByRole('button', { name: 'Report economico', exact: true }).click();
    await expect(page.getByRole('region', { name: 'Risultati in EUR', exact: true })).toBeVisible();
    const response = page.waitForResponse('**/api/v1/economic-reports/summary?*'); release(); await (await response).finished();

    await expect(page.getByRole('heading', { name: 'Report economico', exact: true })).toBeVisible();
    await expect(page.locator('meta[name="csrf-token"]')).toHaveAttribute('content', csrf);
    await expect(page.getByRole('region', { name: 'Risultati in EUR', exact: true })).toContainText('10,00 EUR');
});

test('conflicted totals remain unavailable and a verified single-day result has a visible chart marker', async ({ page }) => {
    let conflict = true;
    const group = () => totals('EUR', conflict ? { complete_costs: false, coverage_complete: false, conflict_deals: 1, unverified_deals: 1, gross_profit: null, adjustments: null, cashflow: null, commission: null, swap: null, fee: null, net_profit: null, max_drawdown: null, curve: [] } : { curve: [{ date: '2026-12-09', gross_profit: money(12), adjustments: money(0), net_profit: money(10), observed_net_profit: money(10), cumulative_net_profit: money(10), drawdown: money(0) }] });
    await mockEconomic(page, { summary: (state, query) => ({ json: { generated_at: '2026-12-09T00:30:00Z', filters: filters(query), currencies: [group()], accounts: [], account_results: [], coverage_complete: !conflict, limited: false, limits: { max_days: 366, max_rows: 20000, csv_rows: 10000 }, notes: [] } }) });
    await open(page);
    await expect(page.getByRole('region', { name: 'Risultati in EUR', exact: true })).toContainText('Deal in conflitto: 1');
    await expect(page.getByRole('img', { name: /cumulato/ })).toHaveCount(0);
    conflict = false; await page.getByRole('button', { name: 'Aggiorna report economico', exact: true }).click();
    await expect(page.getByRole('img', { name: 'Risultato realizzato cumulato in EUR', exact: true }).locator('circle')).toHaveCount(1);
});

test('economic CSV row limits and server export rejection never produce partial downloads', async ({ page }) => {
    let count = 10001, downloads = 0;
    await mockEconomic(page, { summary: (state, query) => ({ json: { generated_at: '2026-12-09T00:30:00Z', filters: filters(query), currencies: [totals('EUR', { deal_count: count })], accounts: [], account_results: [], coverage_complete: true, limited: false, limits: { max_days: 366, max_rows: 20000, csv_rows: 10000 }, notes: [] } }), export: () => ({ status: 422, json: { message: 'Il CSV supera 10.000 movimenti. Riduci il periodo.' } }) });
    page.on('download', () => downloads++);
    await open(page);
    await expect(page.getByRole('button', { name: 'Scarica CSV economico', exact: true })).toBeDisabled();
    await expect(page.getByText('Il CSV comprende al massimo 10000 deal.', { exact: false })).toBeVisible();
    count = 2; await page.getByRole('button', { name: 'Aggiorna report economico', exact: true }).click();
    await page.getByRole('button', { name: 'Scarica CSV economico', exact: true }).click();
    await expect(page.getByRole('alert', { name: 'Errore CSV economico', exact: true })).toContainText('Il CSV supera 10.000');
    expect(downloads).toBe(0);
});

test('financial terminal helpers are offered as separate read-only history reporters', async ({ page }) => {
    const state = await mockEconomic(page);
    await page.clock.install({ time: new Date('2026-12-09T00:30:00Z') }); await page.goto('/');
    await page.route('**/api/v1/terminals', route => route.fulfill({ json: { configured: true, links: [], copies: [], commands: [] } }));
    await page.getByRole('button', { name: 'MT4 / MT5 demo', exact: true }).click();
    const section = page.getByRole('region', { name: 'Storico economico MetaTrader', exact: true });
    await expect(section.getByRole('link', { name: 'Scarica storico MT4 (.mq4)', exact: true })).toHaveAttribute('href', '/api/v1/terminals/download/history-mt4');
    await expect(section.getByRole('link', { name: 'Scarica storico MT5 (.mq5)', exact: true })).toHaveAttribute('href', '/api/v1/terminals/download/history-mt5');
    await expect(section.getByRole('link', { name: 'Scarica DuplikatFinancial.mqh', exact: true })).toHaveAttribute('href', '/api/v1/terminals/download/financial-common');
    await expect(section).toContainText('grafico separato');
    await expect(section.locator('input,select')).toHaveCount(0);
    expect(state.mutations).toEqual([]);
});

test('a current economic 401 clears private data and applies the current CSRF token', async ({ page }) => {
    await mockEconomic(page, { summary: () => ({ status: 401, json: { message: 'Sessione scaduta.', csrf_token: 'csrf_economic_expired' } }) });
    await open(page);

    await expect(page.getByRole('heading', { name: 'Il tuo cockpit ti aspetta.', exact: true })).toBeVisible();
    await expect(page.getByRole('region', { name: 'Risultati in EUR', exact: true })).toHaveCount(0);
    await expect(page.locator('meta[name="csrf-token"]')).toHaveAttribute('content', 'csrf_economic_expired');
});

test('switching owner replaces financial state and rejects a late response from the previous session', async ({ page }) => {
    let release;
    const state = await mockEconomic(page, { summary: (state, query, call) => call === 1 ? new Promise(resolve => { release = () => resolve({ status: 401, json: { message: 'Sessione precedente.', csrf_token: 'csrf_foreign_owner' } }); }) : { json: { generated_at: '2026-12-09T00:30:00Z', filters: filters(query), currencies: [totals()], accounts: [{ id: 4, name: 'Conto nuovo titolare', platform: 'mt5', currency: 'EUR', mode: 'terminal_demo', coverage: [], snapshot: null }], account_results: [{ account_id: 4, ...totals() }], coverage_complete: false, limited: false, limits: { max_days: 366, max_rows: 20000, csv_rows: 10000 }, notes: [] } }, deals: (state, query) => ({ json: { generated_at: '2026-12-09T00:30:01Z', filters: filters(query), data: [deal(state.owner === 2 ? { account_id: 4, account_name: 'Conto nuovo titolare', rule_id: null, attribution: 'unattributed' } : {})], next_cursor: null } }) });
    await open(page); await expect.poll(() => typeof release).toBe('function');
    state.owner = 2; state.accounts = [account(4, { name: 'Conto nuovo titolare' })]; state.rules = [];
    await page.clock.runFor(7100);
    const table = page.getByRole('table', { name: 'Registro economico dei deal', exact: true });
    await expect(table).toContainText('Conto nuovo titolare');
    const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
    const response = page.waitForResponse('**/api/v1/economic-reports/summary?*'); release(); await (await response).finished();
    await expect(table).toContainText('Conto nuovo titolare');
    await expect(page.getByText('Utente 2', { exact: true })).toBeVisible();
    await expect(page.locator('meta[name="csrf-token"]')).toHaveAttribute('content', csrf);
    await expect(page.getByRole('heading', { name: 'Il tuo cockpit ti aspetta.', exact: true })).toHaveCount(0);
});

test('economic CSV never downloads a late response after leaving the report and unsafe filenames use the economic fallback', async ({ page }) => {
    let release, exports = 0;
    const state = await mockEconomic(page, { export: () => ++exports === 1 ? new Promise(resolve => { release = () => resolve({ headers: { 'Content-Type': 'text/csv' }, body: 'old-private-csv' }); }) : { headers: { 'Content-Type': 'text/csv', 'Content-Disposition': 'attachment; filename="../../private.html"' }, body: 'safe-economic-csv' } });
    let downloads = 0; page.on('download', () => downloads++);
    await open(page); await page.getByRole('button', { name: 'Scarica CSV economico', exact: true }).click(); await expect.poll(() => typeof release).toBe('function');
    await page.getByRole('button', { name: 'Cockpit', exact: true }).click();
    const response = page.waitForResponse('**/api/v1/economic-reports/export?*'); release(); await (await response).finished(); expect(downloads).toBe(0);
    await page.getByRole('button', { name: 'Report economico', exact: true }).click();
    const [file] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Scarica CSV economico', exact: true }).click()]);
    expect(file.suggestedFilename()).toBe('duplikat-economic-report-2026-12-09.csv');
    expect(await readFile(await file.path(), 'utf8')).toBe('safe-economic-csv');
    expect(state.mutations).toEqual([]);
});
