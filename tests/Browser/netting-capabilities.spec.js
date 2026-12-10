import { test, expect } from '@playwright/test';

const account = (id, changes = {}) => ({ id, config_version: 2, name: `Conto ${id}`, platform: 'mt5', mode: 'terminal_demo', account_type: 'HEDGED', ctrader_connection_id: null, currency: 'EUR', broker: 'Demo', login: String(id), status: 'active', max_order_micros: 1000000, max_exposure_micros: 5000000, max_open_positions: null, max_symbol_exposure_micros: null, risk_limits: null, ...changes });
const copyRule = changes => ({ id: 11, config_version: 7, master_account_id: 1, follower_account_id: 2, multiplier_bps: 10000, fixed_volume_micros: null, risk_policy: null, symbols: ['EURUSD'], symbol_mappings: {}, opening_policy: null, enabled: true, ...changes });
const ct = { platform: 'ctrader', mode: 'ctrader_demo', ctrader_connection_id: 10 };
const netted = { account_type: 'NETTED' };
const canonicalFilters = query => ({ source: query.get('source'), date_from: query.get('date_from'), date_to: query.get('date_to'), status: query.get('status') || null, ...Object.fromEntries(['account_id', 'rule_id'].filter(key => query.has(key)).map(key => [key, Number(query.get(key))])) });

async function mockCapabilities(page, options = {}) {
    const state = { accounts: options.accounts || [account(1, ct), account(2, netted)], rules: options.rules || [], features: options.features, reads: 0, writes: [], reports: [], downloads: [], creates: [] };
    state.snapshot = () => ({ user: { id: 1, name: 'Capabilities Tester', email: 'capabilities@example.test', email_verified_at: '2026-12-01T10:00:00Z', copy_paused: false, admin_copy_paused: false }, accounts: structuredClone(state.accounts), rules: structuredClone(state.rules), features: structuredClone(state.features), positions: [], stats: {} });
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), url = new URL(request.url()), path = url.pathname;
        if (path === '/api/v1/overview') { state.reads++; return route.fulfill(await options.overview?.(state, state.reads) || { json: state.snapshot() }); }
        if (path === '/api/v1/audit' || path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/symbol-mappings') return route.fulfill({ json: { supported: true, mapping_locked: false, symbols: ['EURUSD', 'GBPUSD'].map(canonical => ({ canonical, master_symbols: [{ name: canonical }], follower_symbols: [{ name: canonical }], compatible_pairs: [{ master: canonical, follower: canonical }] })) } });
        if (/^\/api\/v1\/rules(\/\d+)?$/.test(path) && ['POST', 'PATCH'].includes(request.method())) {
            const body = request.postDataJSON(); state.writes.push({ path, body });
            if (request.method() === 'POST') state.rules.push(copyRule({ id: 30, config_version: 0, ...body }));
            else Object.assign(state.rules.find(item => item.id === Number(path.split('/').pop())), body, { config_version: body.expected_version + 1 });
            return route.fulfill({ json: {}, status: request.method() === 'POST' ? 201 : 200 });
        }
        if (path === '/api/v1/execution-reports') {
            state.reports.push(Object.fromEntries(url.searchParams));
            const source = url.searchParams.get('source'), statuses = source === 'netting' ? ['queued', 'dispatched', 'unknown', 'filled', 'rejected', 'cancelled'] : ['prepared', 'accepted', 'filled', 'rejected'];
            const data = options.rows ? options.rows(source) : [{ id: 91, source, occurred_at: '2026-12-08T09:00:00Z', rule_id: 11, master_name: 'Conto 1', follower_name: 'Conto 2', action: 'open', side: 'buy', source_symbol: 'EURUSD', target_symbol: 'EURUSD.a', volume: '0.123456', volume_unit: 'lots', status: 'unknown' }];
            return route.fulfill({ json: { data, filters: canonicalFilters(url.searchParams), next_cursor: options.cursor && !url.searchParams.has('cursor') ? 'older-netting' : null, statuses, export_limit: 10000 } });
        }
        if (path === '/api/v1/execution-reports/export') {
            state.downloads.push(Object.fromEntries(url.searchParams));
            return route.fulfill({ headers: { 'Content-Type': 'text/csv; charset=UTF-8', 'Content-Disposition': 'attachment; filename="duplikat-netting-2026-12-01-2026-12-08.csv"' }, body: '\uFEFFid,source\r\n91,netting\r\n' });
        }
        if (path === '/api/v1/report-exports' && request.method() === 'GET') return route.fulfill({ json: { data: [], limits: { max_rows: 100000, active_per_user: 2, ttl_hours: 24 } } });
        if (path === '/api/v1/report-exports' && request.method() === 'POST') {
            const body = request.postDataJSON(); state.creates.push(body); const { idempotency_key, ...filters } = body;
            return route.fulfill({ status: 202, json: { export: { id: 12, source: filters.source, filters, status: 'pending', rows: 0, bytes: 0, created_at: '2026-12-08T10:00:00Z', completed_at: null, expires_at: '2026-12-09T10:00:00Z', error_code: null }, replayed: false } });
        }
        if (path === '/api/v1/ctrader/status') return route.fulfill({ json: { configured: false, connection: null, accounts: [], commands: [], copies: [], ...options.ctrader } });
        if (path === '/api/v1/terminals') return route.fulfill({ json: { configured: true, links: [], copies: [], commands: [] } });
        if (path === '/api/v1/monitoring') return route.fulfill({ json: { generated_at: '2026-12-08T10:00:00Z', thresholds: { latency_window_hours: 24, latency_sample_limit: 500 }, summary: { status: 'attention', connections_total: 0, connections_online: 0, connections_attention: 0, issues_total: 1 }, connections: [], issues: [{ key: 'netting-quarantine', code: 'terminal_netting_quarantined', source: 'terminals', severity: 'critical', entity_id: null, count: 1 }] } });
        if (path === '/api/v1/alerts') return route.fulfill({ json: { data: [], unread_count: 0, next_cursor: null } });
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request: ' + path } });
    });
    return state;
}

async function newRule(page) {
    await page.goto('/'); await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click(); await page.getByRole('button', { name: 'Nuova regola', exact: true }).first().click();
    return page.getByRole('dialog');
}

for (const [name, flag] of [['absent', undefined], ['false', false], ['truthy string', 'true']]) {
    test(`netting followers remain unavailable with ${name} capability while netting masters remain usable`, async ({ page }) => {
        const state = await mockCapabilities(page, { features: flag === undefined ? undefined : { terminal_netting: flag }, accounts: [account(1, { ...ct, ...netted }), account(2, netted), account(3)] });
        const dialog = await newRule(page);
        await dialog.getByLabel('Conto master', { exact: true }).selectOption('1');

        await expect(dialog.getByLabel('Conto follower', { exact: true }).getByRole('option')).toHaveText(['Seleziona il follower', 'Conto 3 · MT5 demo']);
        expect(state.writes).toEqual([]);
    });
}

test('only an explicitly enabled MT5 demo netting follower is offered and saving keeps the normal draft contract', async ({ page }) => {
    const state = await mockCapabilities(page, { features: { terminal_netting: true }, accounts: [account(1, ct), account(2, netted), account(4, { ...ct, ...netted }), account(6, { ...netted, platform: 'mt4' }), account(8, { ...netted, mode: 'terminal_pending' }), account(10)] });
    const dialog = await newRule(page);
    await dialog.getByLabel('Conto master', { exact: true }).selectOption('1');
    await expect(dialog.getByLabel('Conto follower', { exact: true }).getByRole('option')).toHaveText(['Seleziona il follower', 'Conto 2 · MT5 demo', 'Conto 10 · MT5 demo']);
    await dialog.getByLabel('Conto follower', { exact: true }).selectOption('2');
    await expect(dialog.getByRole('region', { name: 'Riepilogo della coppia' })).toContainText('ogni strumento deve essere usato esclusivamente da Duplikat');
    await expect(dialog.getByRole('region', { name: 'Riepilogo della coppia' })).toContainText('le modifiche successive degli SL/TP non sono copiate');

    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();

    await expect(dialog).not.toBeVisible();
    expect(state.writes).toHaveLength(1);
    expect(state.writes[0].body).toMatchObject({ master_account_id: 1, follower_account_id: 2, multiplier_bps: 10000, symbols: ['EURUSD', 'GBPUSD'] });
    expect(state.writes[0].body).not.toHaveProperty('enabled');
    expect(state.writes[0].body).not.toHaveProperty('terminal_netting');
});

test('a capability revoked by an outstanding overview preserves a netting draft and blocks submission', async ({ page }) => {
    let release, requested; const gate = new Promise(resolve => { release = resolve; }), started = new Promise(resolve => { requested = resolve; });
    const state = await mockCapabilities(page, { features: { terminal_netting: true }, rules: [copyRule()], overview: async (state, read) => {
        if (read !== 2) return;
        requested(); await gate; state.features = { terminal_netting: false }; return { json: state.snapshot() };
    } });
    try {
        await page.goto('/'); await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
        await page.getByRole('button', { name: 'Aggiorna elenco', exact: true }).click(); await started;
        await page.getByRole('button', { name: 'Configura', exact: true }).click();
        const dialog = page.getByRole('dialog'); await dialog.getByLabel('Moltiplicatore volume', { exact: true }).fill('0.5'); release();

        await expect(dialog.getByText('Le nuove aperture netting sono disattivate sul server o il terminale deve essere collegato.', { exact: false })).toBeVisible();
        await expect(dialog.getByLabel('Moltiplicatore volume', { exact: true })).toHaveValue('0.5');
        await expect(dialog.getByRole('region', { name: 'Riepilogo della coppia' })).toContainText('Conto 2');
        await expect(dialog.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeDisabled();
        expect(state.writes).toEqual([]);
        await dialog.getByRole('button', { name: 'Chiudi pannello', exact: true }).click();
        await page.getByRole('button', { name: 'ON', exact: true }).click();
        await expect(page.getByRole('button', { name: 'OFF', exact: true })).toBeVisible();
        expect(state.writes[0].body).toEqual({ enabled: false, expected_version: 7 });
    } finally { release(); }
});

test('netting rule history stays available with the feature off and keeps its status pagination and CSV source', async ({ page }) => {
    await page.clock.install({ time: new Date('2026-12-08T10:00:00Z') });
    const state = await mockCapabilities(page, { rules: [copyRule()], features: { terminal_netting: false }, cursor: true });
    await page.goto('/'); await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click(); await page.getByRole('button', { name: 'Vedi attività', exact: true }).click();
    await expect(page.getByRole('combobox', { name: 'Motore', exact: true })).toHaveValue('netting');
    await expect(page.getByRole('combobox', { name: 'Stato', exact: true }).getByRole('option')).toHaveCount(7);
    await expect(page.getByRole('table', { name: 'Report attività di copia' })).toContainText('0,123456 lotti');
    await page.getByRole('combobox', { name: 'Stato', exact: true }).selectOption('unknown'); await page.getByRole('button', { name: 'Applica filtri', exact: true }).click();
    await page.getByRole('button', { name: 'Carica attività precedenti', exact: true }).click();
    const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Esporta CSV', exact: true }).click()]);
    expect(download.suggestedFilename()).toBe('duplikat-netting-2026-12-01-2026-12-08.csv');
    await page.getByRole('button', { name: 'Prepara CSV in background', exact: true }).click();
    await expect(page.getByRole('table', { name: 'Esportazioni CSV private' })).toContainText('MT5 netting demo');
    expect(state.reports[0]).toEqual({ source: 'netting', date_from: '2026-12-01', date_to: '2026-12-08', rule_id: '11' });
    expect(state.reports[2]).toMatchObject({ source: 'netting', status: 'unknown', rule_id: '11', cursor: 'older-netting' });
    expect(state.downloads[0]).toMatchObject({ source: 'netting', status: 'unknown', rule_id: '11' });
    expect(state.creates[0]).toMatchObject({ source: 'netting', status: 'unknown', rule_id: 11 });
    expect(state.writes).toEqual([]);
});

test('account activity uses the follower engine for a netting master and the netting ledger for orphaned followers', async ({ page }) => {
    const state = await mockCapabilities(page, { accounts: [account(1, netted), account(2, ct), account(3, netted)], rules: [copyRule()] });
    await page.goto('/'); await page.getByRole('button', { name: 'Conti di trading', exact: true }).click();
    await page.getByRole('button', { name: 'Vedi attività', exact: true }).nth(0).click();
    await expect(page.getByRole('combobox', { name: 'Motore', exact: true })).toHaveValue('ctrader');
    expect(state.reports[0]).toMatchObject({ source: 'ctrader', account_id: '1' });
    await page.getByRole('button', { name: 'Conti di trading', exact: true }).click();
    await page.getByRole('button', { name: 'Vedi attività', exact: true }).nth(2).click();
    await expect(page.getByRole('combobox', { name: 'Motore', exact: true })).toHaveValue('netting');
    expect(state.reports[1]).toMatchObject({ source: 'netting', account_id: '3' });
});

test('cTrader pending information follows the explicit flag and warns for economic or UTC draft settings', async ({ page }) => {
    const state = await mockCapabilities(page, { features: { ctrader_pending_orders: true }, accounts: [account(1, ct), account(2, ct)], rules: [copyRule()] });
    await page.goto('/'); await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click(); await page.getByRole('button', { name: 'Configura', exact: true }).click();
    const dialog = page.getByRole('dialog'), pending = dialog.getByRole('region', { name: 'Ordini pendenti cTrader', exact: true });
    await expect(pending).toContainText('LIMIT e STOP'); await expect(pending).toContainText('un comando alla volta');
    await expect(pending.getByText('Questa bozza include', { exact: false })).toHaveCount(0);
    await dialog.getByRole('checkbox', { name: 'Limita alle fasce settimanali UTC', exact: true }).check();
    await expect(pending.getByText('Questa bozza include', { exact: false })).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeEnabled();
    await dialog.getByRole('checkbox', { name: 'Limita alle fasce settimanali UTC', exact: true }).uncheck();
    await dialog.getByLabel('Dimensionamento volume', { exact: true }).selectOption('equity_proportional');
    await expect(pending.getByText('Questa bozza include', { exact: false })).toBeVisible();
    expect(state.writes).toEqual([]);
    await dialog.getByRole('button', { name: 'Chiudi pannello', exact: true }).click(); state.features.ctrader_pending_orders = 'true';
    await page.getByRole('button', { name: 'Aggiorna elenco', exact: true }).click(); await page.getByRole('button', { name: 'Configura', exact: true }).click();
    await expect(pending).toHaveCount(0);
});

test('pending lifecycle labels and netting quarantine are translated without new trading actions', async ({ page }) => {
    const state = await mockCapabilities(page, { features: {}, rows: source => [
        { id: 1, source, occurred_at: '2026-12-08T09:00:00Z', rule_id: 11, master_name: 'Master', follower_name: 'Follower', action: 'pending_amend', volume: '125.00', volume_unit: 'broker_units', status: 'accepted' },
        { id: 2, source, occurred_at: '2026-12-08T09:00:01Z', rule_id: 11, master_name: 'Master', follower_name: 'Follower', action: 'pending_cancel', volume: null, volume_unit: 'broker_units', status: 'filled' },
    ], ctrader: { copies: [{ id: 5, master_position_id: 'order:10', follower_volume: 100, status: 'pending_order', symbol: 'EURUSD' }], commands: [] } });
    await page.goto('/'); await page.getByRole('button', { name: 'Report attività', exact: true }).click();
    await page.getByRole('combobox', { name: 'Motore', exact: true }).selectOption('ctrader'); await page.getByRole('button', { name: 'Applica filtri', exact: true }).click();
    const table = page.getByRole('table', { name: 'Report attività di copia' });
    await expect(table).toContainText('Modifica ordine pendente'); await expect(table).toContainText('Annullamento ordine pendente'); await expect(table).toContainText('125 unità broker');
    await page.getByRole('button', { name: 'cTrader demo', exact: true }).click(); await expect(page.getByText('Ordine pendente', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Monitoraggio', exact: true }).click(); await expect(page.getByText('Posizione netting da verificare prima di nuove aperture', { exact: true })).toBeVisible();
    expect(state.writes).toEqual([]);
});

test('terminal installation exposes every required include without enabling the netting module', async ({ page }) => {
    const state = await mockCapabilities(page);
    await page.goto('/'); await page.getByRole('button', { name: 'MT4 / MT5 demo', exact: true }).click();

    await expect(page.getByRole('link', { name: 'Scarica DuplikatRisk.mqh', exact: true })).toHaveAttribute('href', '/api/v1/terminals/download/risk');
    await expect(page.getByRole('link', { name: 'Scarica DuplikatNetting.mqh', exact: true })).toHaveAttribute('href', '/api/v1/terminals/download/netting');
    await expect(page.getByRole('link', { name: 'Scarica DuplikatEvents.mqh', exact: true })).toHaveAttribute('href', '/api/v1/terminals/download/events');
    await expect(page.getByText('Inserisci DuplikatBridge.mqh, DuplikatRisk.mqh, DuplikatNetting.mqh e DuplikatEvents.mqh', { exact: false })).toBeVisible();
    await expect(page.getByText('con EnableNettingFollower abilitato nell’EA', { exact: false })).toBeVisible();
    expect(state.writes).toEqual([]);
});
