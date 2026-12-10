import { test, expect } from '@playwright/test';

const account = (id, name, mode, platform = 'ctrader') => ({
    id, config_version: 0, name, mode, platform, login: String(1000 + id),
    broker: mode.endsWith('_live') ? 'Broker live' : 'Broker demo',
    broker_account_id: platform === 'ctrader' ? String(1000 + id) : null,
    ctrader_connection_id: platform === 'ctrader' ? (mode === 'ctrader_live' ? 20 : 10) : null,
    currency: 'EUR', account_type: 'HEDGED', status: 'active',
    max_order_micros: 1000000, max_exposure_micros: 5000000,
    max_symbol_exposure_micros: null, max_open_positions: null, risk_limits: null,
});
const accounts = [
    account(1, 'Paper', 'paper', 'mt5'),
    account(2, 'Demo master', 'ctrader_demo'),
    account(3, 'Demo follower', 'ctrader_demo'),
    account(4, 'Live master', 'ctrader_live'),
    account(5, 'Live follower', 'ctrader_live'),
    account(6, 'Demo terminal', 'terminal_demo', 'mt5'),
    account(7, 'Live terminal', 'terminal_live', 'mt5'),
];
const liveRule = { id: 21, config_version: 0, master_account_id: 4, follower_account_id: 5, multiplier_bps: 10000, fixed_volume_micros: null, symbols: ['EURUSD'], symbol_mappings: null, opening_policy: null, risk_policy: null, enabled: true };

async function mockEnvironments(page, options = {}) {
    const state = { liveEnabled: options.liveEnabled ?? true, accounts: structuredClone(options.accounts ?? accounts), rules: structuredClone(options.rules ?? []), calls: [], statusReads: [], revoked: false };
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), url = new URL(request.url()), path = url.pathname;
        const environment = url.searchParams.get('environment') || 'demo';
        state.calls.push({ path, method: request.method(), query: Object.fromEntries(url.searchParams), body: request.postData() ? request.postDataJSON() : undefined });
        if (path === '/api/v1/overview') return route.fulfill({ json: {
            user: { id: 1, name: 'Environment Tester', email: 'environment@example.test', email_verified_at: '2026-12-01T10:00:00Z', copy_paused: false, admin_copy_paused: false },
            features: { trading_live: state.liveEnabled }, accounts: state.accounts, rules: state.rules, positions: [], stats: {},
        } });
        if (path === '/api/v1/executions' || path === '/api/v1/audit') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/ctrader/status') {
            state.statusReads.push(environment);
            const response = await options.status?.(environment, state);
            if (response) return route.fulfill(response);
            return route.fulfill({ json: {
                configured: true, environment, live_enabled: state.liveEnabled === true,
                connection: { id: environment === 'live' ? 20 : 10, status: state.revoked && environment === 'live' ? 'revoked' : 'connected', last_heartbeat_at: null, maintenance_state: null },
                accounts: state.accounts.filter(item => item.mode === `ctrader_${environment}`), copies: [],
                commands: environment === 'live' ? [{ id: 81, command_id: 'live-history-command', kind: 'close', status: 'unknown', error_code: 'LIVE_HISTORY_READ_ONLY', created_at: '2026-12-10T09:00:00Z' }] : [],
            } });
        }
        if (path === '/api/v1/ctrader/connection' && request.method() === 'DELETE') {
            state.revoked = true;
            return route.fulfill({ status: 204 });
        }
        if (path === '/api/v1/terminals') return route.fulfill({ json: { configured: true, links: [], copies: [], commands: [] } });
        if (path === '/api/v1/setup-guide') {
            const source = url.searchParams.get('source');
            return route.fulfill({ json: { generated_at: '2026-12-10T09:00:00Z', source, environment,
                steps: source === 'paper' ? [] : [{ key: 'connection', status: 'pending', required: true, action: 'ctrader' }],
            } });
        }
        if (path === '/api/v1/symbol-mappings') return route.fulfill({ json: { supported: true, mapping_locked: false, symbols: [] } });
        if (path === '/api/v1/execution-reports') return route.fulfill({ json: {
            data: [], next_cursor: null, filters: { ...Object.fromEntries(url.searchParams), status: url.searchParams.get('status') || null }, statuses: ['filled', 'unknown', 'rejected'], export_limit: 10000,
        } });
        if (path === '/api/v1/report-exports') return route.fulfill({ json: { data: [], limits: { max_rows: 100000, active_per_user: 2, ttl_hours: 24 } } });
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request: ' + path } });
    });
    return state;
}

async function openRule(page) {
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Nuova regola', exact: true }).first().click();
    return page.getByRole('dialog');
}

test('live choices require a strict true flag and follower choices retain the master environment across connectors', async ({ page }) => {
    const state = await mockEnvironments(page, { liveEnabled: 'true' });
    await page.goto('/');
    let dialog = await openRule(page);
    await expect(dialog.getByLabel('Conto master', { exact: true }).getByRole('option')).toHaveText(['Seleziona il master', 'Paper', 'Demo master · cTrader demo', 'Demo follower · cTrader demo', 'Demo terminal · MT5 demo']);
    await dialog.getByRole('button', { name: 'Chiudi pannello', exact: true }).click();
    state.liveEnabled = true;
    await page.getByRole('button', { name: 'Aggiorna elenco', exact: true }).click();
    await page.getByRole('button', { name: 'Nuova regola', exact: true }).first().click();
    dialog = page.getByRole('dialog');
    const master = dialog.getByLabel('Conto master', { exact: true }), follower = dialog.getByLabel('Conto follower', { exact: true });
    await master.selectOption('4');
    await expect(follower.getByRole('option')).toHaveText(['Seleziona il follower', 'Live follower · cTrader live', 'Live terminal · MT5 live']);
    await follower.selectOption('7');
    await master.selectOption('2');
    await expect(follower).toHaveValue('');
    await expect(follower.getByRole('option')).toHaveText(['Seleziona il follower', 'Demo follower · cTrader demo', 'Demo terminal · MT5 demo']);
    expect(state.calls.filter(call => call.method !== 'GET')).toEqual([]);
});

test('disabling live blocks an existing rule save while its saved activity remains readable', async ({ page }) => {
    const state = await mockEnvironments(page, { liveEnabled: false, rules: [liveRule] });
    await page.goto('/');
    await expect(page.getByRole('button', { name: 'cTrader', exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Configura', exact: true }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByRole('region', { name: 'Riepilogo della coppia', exact: true }).getByText('L’ambiente dei conti è disabilitato o non verificato.', { exact: false })).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeDisabled();
    await dialog.locator('form').evaluate(form => form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
    await dialog.getByRole('button', { name: 'Chiudi pannello', exact: true }).click();
    await page.getByRole('button', { name: 'Vedi attività', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Report attività', exact: true })).toBeVisible();
    await expect.poll(() => state.calls.filter(call => call.path === '/api/v1/execution-reports').map(call => ({ source: call.query.source, rule: call.query.rule_id }))).toEqual([{ source: 'ctrader', rule: '21' }]);
    expect(state.calls.filter(call => call.method !== 'GET')).toEqual([]);
});

test('live read-only state survives an obsolete demo poll 401 and allows only an explicitly scoped revocation', async ({ page }) => {
    await page.clock.install({ time: new Date('2026-12-10T10:00:00Z') });
    let releaseDemo;
    const pending = new Promise(resolve => { releaseDemo = resolve; });
    const state = await mockEnvironments(page, { liveEnabled: false, status: async (environment, current) => {
        if (environment === 'demo' && current.statusReads.filter(item => item === 'demo').length === 2) {
            await pending;
            return { status: 401, json: { message: 'Expired obsolete demo request', csrf_token: 'obsolete-demo-token' } };
        }
    } });
    await page.goto('/');
    await page.getByRole('button', { name: 'cTrader', exact: true }).click();
    const selector = page.getByRole('combobox', { name: 'Ambiente cTrader', exact: true });
    await expect(selector).toHaveValue('demo');
    await expect(page.getByRole('heading', { name: 'Conti demo importati', exact: true })).toBeVisible();
    const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
    await page.clock.runFor(7100);
    await expect.poll(() => state.statusReads.filter(item => item === 'demo').length).toBe(2);
    await selector.selectOption('live');
    await expect(page.getByRole('heading', { name: 'Conti live importati', exact: true })).toBeVisible();
    await expect(page.getByText('LIVE_HISTORY_READ_ONLY', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Riautorizza cTrader', exact: true })).toBeDisabled();
    await expect(page.getByRole('button', { name: 'Sincronizza conti live', exact: true })).toBeDisabled();
    const operations = page.getByRole('region', { name: 'Operazioni cTrader', exact: true });
    await expect(operations.getByRole('button', { name: 'Aggiorna conti in manutenzione', exact: true })).toBeDisabled();
    await expect(operations.getByRole('combobox', { name: 'Conto per la rilettura dello storico', exact: true })).toBeDisabled();
    await expect(operations.getByRole('button', { name: 'Rileggi le ultime 24 ore', exact: true })).toBeDisabled();
    await expect(operations.getByRole('button', { name: 'Verifica stato', exact: true })).toBeEnabled();
    const obsolete = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/ctrader/status' && response.status() === 401);
    releaseDemo();
    await (await obsolete).finished();
    await expect(selector).toHaveValue('live');
    await expect(page.getByRole('heading', { name: 'Collegamento cTrader live', exact: true })).toBeVisible();
    await expect(page.locator('meta[name="csrf-token"]')).toHaveAttribute('content', csrf);
    await expect(page.getByText('Expired obsolete demo request', { exact: true })).toHaveCount(0);
    page.once('dialog', async confirmation => { expect(confirmation.message()).toContain('cTrader live'); await confirmation.accept(); });
    await page.getByRole('button', { name: 'Disconnetti', exact: true }).click();
    await expect(page.getByText('Autorizzazione rimossa', { exact: true })).toBeVisible();
    expect(state.calls.filter(call => call.method !== 'GET')).toEqual([{ path: '/api/v1/ctrader/connection', method: 'DELETE', query: {}, body: { environment: 'live' } }]);
    expect(state.calls.filter(call => call.path === '/api/v1/ctrader/status' && call.query.environment === 'live').length).toBeGreaterThanOrEqual(2);
});

test('the guide requests its selected live environment and its connection action only navigates to live cTrader', async ({ page }) => {
    const state = await mockEnvironments(page);
    await page.goto('/');
    await page.getByRole('button', { name: 'Guida iniziale', exact: true }).click();
    const source = page.getByRole('combobox', { name: 'Percorso della guida', exact: true });
    await expect(page.getByRole('combobox', { name: 'Ambiente della guida', exact: true })).toHaveCount(0);
    await source.selectOption('ctrader');
    await page.getByRole('combobox', { name: 'Ambiente della guida', exact: true }).selectOption('live');
    await page.getByRole('button', { name: 'Apri cTrader live', exact: true }).click();
    await expect(page.getByRole('combobox', { name: 'Ambiente cTrader', exact: true })).toHaveValue('live');
    await expect(page.getByRole('heading', { name: 'Collegamento cTrader live', exact: true })).toBeVisible();
    expect(state.calls.filter(call => call.path === '/api/v1/setup-guide').map(call => call.query)).toEqual([{ source: 'paper' }, { source: 'ctrader' }, { source: 'ctrader', environment: 'live' }]);
    expect(state.calls.filter(call => call.path === '/api/v1/ctrader/status').map(call => call.query)).toEqual([{ environment: 'live' }]);
    expect(state.calls.every(call => call.method === 'GET')).toBe(true);
    expect(state.calls.some(call => call.path === '/api/v1/ctrader/connect')).toBe(false);
});

test('demo-only installations retain legacy navigation and expose the event include with explicit live opt-in instructions', async ({ page }) => {
    const state = await mockEnvironments(page, { liveEnabled: false, accounts: accounts.filter(item => !item.mode.endsWith('_live')) });
    await page.goto('/');
    await expect(page.getByRole('button', { name: 'cTrader demo', exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'cTrader', exact: true })).toHaveCount(0);
    await page.getByRole('button', { name: 'MT4 / MT5 demo', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Collegamenti MetaTrader demo', exact: true })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Scarica DuplikatEvents.mqh', exact: true })).toHaveAttribute('href', '/api/v1/terminals/download/events');
    await expect(page.getByRole('link', { name: 'Scarica DuplikatEvents.mqh', exact: true })).toHaveAttribute('download', '');
    await expect(page.getByText('Il live richiede l’attivazione sul server e AllowLiveTrading nell’EA;', { exact: false })).toBeVisible();
    await expect(page.getByText('con il sidecar Go serve anche --allow-live.', { exact: false })).toBeVisible();
    expect(state.calls.every(call => call.method === 'GET')).toBe(true);
});
