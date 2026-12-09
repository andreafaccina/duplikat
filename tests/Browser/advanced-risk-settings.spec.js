import { test, expect } from '@playwright/test';

const snapshot = changes => ({ source: 'terminal_broker', account_id: '200', currency: 'EUR', observed_at: '2026-12-08T10:00:00Z', balance: '2000.00000001', equity: '1900.12345678', margin_used: '100', free_margin: '1800.12345678', unrealized_pnl: '-99.87654322', ...changes });
const account = (id, mode = 'terminal_demo', changes = {}) => ({ id, config_version: 2, name: id % 2 ? `Master ${id}` : `Follower ${id}`, platform: mode === 'ctrader_demo' ? 'ctrader' : 'mt5', mode, account_type: 'HEDGED', ctrader_connection_id: mode === 'ctrader_demo' ? 10 : null, currency: 'EUR', broker: 'Demo', login: String(id), status: 'active', max_order_micros: 1000000, max_exposure_micros: 5000000, max_symbol_exposure_micros: null, max_open_positions: null, risk_limits: null, economic_snapshot: snapshot(), ...changes });
const rule = changes => ({ id: 11, config_version: 7, master_account_id: 1, follower_account_id: 2, multiplier_bps: 10000, fixed_volume_micros: null, risk_policy: null, symbols: ['EURUSD', 'GBPUSD'], symbol_mappings: {}, opening_policy: null, enabled: true, ...changes });
const specification = name => ({ name, base_currency: 'XAU', quote_currency: 'USD', contract_size: '100', digits: 2 });
const catalog = () => ({ supported: true, mapping_locked: false, symbols: [
    ...['EURUSD', 'GBPUSD'].map(canonical => ({ canonical, master_symbols: [specification(canonical)], follower_symbols: [specification(canonical)], compatible_pairs: [{ master: canonical, follower: canonical }] })),
    { canonical: 'XAUUSD', master_symbols: [specification('XAUUSD.m')], follower_symbols: [specification('GOLD.cash'), specification('FAKE.cash')], compatible_pairs: [{ master: 'XAUUSD.m', follower: 'GOLD.cash' }] },
] });
const template = changes => ({ id: 21, name: 'Rischio oro', multiplier_bps: 10000, fixed_volume_micros: null, risk_policy: { mode: 'risk_percent', risk_bps: 125 }, symbols: ['XAUUSD'], opening_policy: null, created_at: '2026-12-08T09:00:00Z', ...changes });

async function mockRisk(page, options = {}) {
    const state = { accounts: options.accounts || [account(1), account(2), account(3, 'ctrader_demo'), account(4, 'ctrader_demo'), account(5, 'paper', { economic_snapshot: null })], rules: options.rules || [rule()], reads: 0, writes: [], templates: [], previews: [], mappingReads: [] };
    state.snapshot = () => structuredClone({ user: { id: 1, name: 'Risk Tester', email: 'risk@example.test', email_verified_at: '2026-12-01T10:00:00Z', copy_paused: false, admin_copy_paused: false }, accounts: state.accounts, rules: state.rules, positions: [], stats: {} });
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), url = new URL(request.url()), path = url.pathname;
        if (path === '/api/v1/overview') { state.reads++; return route.fulfill(await options.overview?.(state, state.reads) || { json: state.snapshot() }); }
        if (path === '/api/v1/executions' || path === '/api/v1/audit') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/symbol-mappings') { state.mappingReads.push(Object.fromEntries(url.searchParams)); return route.fulfill(await options.mapping?.(state) || { json: catalog() }); }
        if (path === '/api/v1/rule-templates' && request.method() === 'GET') return route.fulfill({ json: { data: [template()], limit: 20 } });
        if (path === '/api/v1/rule-templates' && request.method() === 'POST') { const body = request.postDataJSON(); state.templates.push(body); return route.fulfill({ status: 201, json: { template: template({ ...body }), replayed: false } }); }
        if (path === '/api/v1/rule-volume-preview') { state.previews.push(request.postDataJSON()); return route.fulfill({ json: { generated_at: '2026-12-08T10:00:00Z', source: 'paper', state: 'unavailable', detail_code: 'sizing_unavailable', symbol: { canonical: 'US500', master: 'US500', follower: 'US500' }, specifications_as_of: null, volume: null } }); }
        if (/^\/api\/v1\/(accounts|rules)(\/\d+)?$/.test(path) && ['POST', 'PATCH'].includes(request.method())) {
            const body = request.postDataJSON(); state.writes.push({ path, method: request.method(), body });
            const result = await options.write?.(state, body);
            if (result) return route.fulfill(result);
            const { expected_version, ...changes } = body, rows = path.includes('/accounts') ? state.accounts : state.rules;
            if (request.method() === 'PATCH') Object.assign(rows.find(item => item.id === Number(path.split('/').pop())), changes, { config_version: expected_version + 1 });
            else rows.push(rule({ id: 30, config_version: 0, ...changes }));
            return route.fulfill({ json: rows.at(-1), status: request.method() === 'POST' ? 201 : 200 });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request: ' + path } });
    });
    return state;
}

async function editRule(page) {
    await page.goto('/'); await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click(); await page.getByRole('button', { name: 'Configura', exact: true }).click();
    return page.getByRole('dialog');
}

test('equity and percentage policies replace fixed sizing preserve unchanged policies and remove with explicit null', async ({ page }) => {
    const state = await mockRisk(page, { rules: [rule({ fixed_volume_micros: 250000 })] }), dialog = await editRule(page);
    await dialog.getByLabel('Dimensionamento volume', { exact: true }).selectOption('equity_proportional');
    await dialog.getByLabel('Moltiplicatore del rapporto equity', { exact: true }).fill('0.5');
    await expect(dialog.getByRole('button', { name: 'Calcola anteprima', exact: true })).toBeDisabled();

    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();

    await expect(dialog).not.toBeVisible();
    expect(state.writes[0].body).toEqual({ multiplier_bps: 5000, fixed_volume_micros: null, risk_policy: { mode: 'equity_proportional' }, symbols: ['EURUSD', 'GBPUSD'], expected_version: 7 });
    await page.getByRole('button', { name: 'Cockpit', exact: true }).click();
    await expect(page.getByText('Abilitata · Rapporto equity × 0.5000', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Configura', exact: true }).click();
    await dialog.getByRole('checkbox', { name: 'GBPUSD', exact: true }).uncheck();
    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click(); await expect(dialog).not.toBeVisible();
    expect(state.writes[1].body).not.toHaveProperty('risk_policy');
    await page.getByRole('button', { name: 'Configura', exact: true }).click();
    await dialog.getByLabel('Dimensionamento volume', { exact: true }).selectOption('risk_percent');
    await dialog.getByLabel('Rischio sull’equity (%)', { exact: true }).fill('1,25');
    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click(); await expect(dialog).not.toBeVisible();
    expect(state.writes[2].body.risk_policy).toEqual({ mode: 'risk_percent', risk_bps: 125 });
    await page.getByRole('button', { name: 'Configura', exact: true }).click();
    await dialog.getByLabel('Dimensionamento volume', { exact: true }).selectOption('multiplier');
    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click(); await expect(dialog).not.toBeVisible();
    expect(state.writes[3].body.risk_policy).toBeNull();
    expect(state.previews).toEqual([]);
});

test('generic mapping uses authoritative compatible pairs rather than identical-looking contracts', async ({ page }) => {
    const state = await mockRisk(page), dialog = await editRule(page);
    await dialog.getByRole('checkbox', { name: 'EURUSD', exact: true }).uncheck(); await dialog.getByRole('checkbox', { name: 'GBPUSD', exact: true }).uncheck();
    await dialog.getByRole('checkbox', { name: 'XAUUSD', exact: true }).check();
    await dialog.getByLabel('Simbolo master XAUUSD', { exact: true }).selectOption('XAUUSD.m');
    await dialog.getByLabel('Simbolo follower XAUUSD', { exact: true }).selectOption('FAKE.cash');
    await expect(dialog.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeDisabled();

    await dialog.getByLabel('Simbolo follower XAUUSD', { exact: true }).selectOption('GOLD.cash');
    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();

    await expect(dialog).not.toBeVisible();
    expect(state.writes[0].body).toMatchObject({ symbols: ['XAUUSD'], symbol_mappings: { XAUUSD: { master: 'XAUUSD.m', follower: 'GOLD.cash' } }, expected_version: 7 });
});

test('advanced personal models retain policy and generic instruments without saving the rule automatically', async ({ page }) => {
    const state = await mockRisk(page), dialog = await editRule(page);
    await dialog.getByRole('button', { name: 'Mostra modelli', exact: true }).click(); await dialog.getByLabel('Modello da usare', { exact: true }).selectOption('21');
    await dialog.getByRole('button', { name: 'Applica alla bozza', exact: true }).click();
    await expect(dialog.getByLabel('Dimensionamento volume', { exact: true })).toHaveValue('risk_percent');
    await expect(dialog.getByLabel('Rischio sull’equity (%)', { exact: true })).toHaveValue('1.25');
    await dialog.getByLabel('Nome del modello', { exact: true }).fill('Oro personale');

    await dialog.getByRole('button', { name: 'Salva come modello', exact: true }).click();

    await expect(dialog.getByText('Modello salvato.', { exact: false })).toBeVisible();
    expect(state.templates[0]).toMatchObject({ risk_policy: { mode: 'risk_percent', risk_bps: 125 }, fixed_volume_micros: null, symbols: ['XAUUSD'] });
    expect(state.templates[0]).not.toHaveProperty('master_account_id');
    expect(state.writes).toEqual([]);
});

test('account monetary limits keep decimal strings and unchanged policies while removal sends null', async ({ page }) => {
    const limits = { currency: 'EUR', min_free_margin: '100.12345678', min_margin_level_bps: 12500, max_floating_loss: '50.01', max_trade_risk: '10' };
    const state = await mockRisk(page, { accounts: [account(2, 'terminal_demo', { risk_limits: limits })], rules: [] });
    await page.goto('/'); await page.getByRole('button', { name: 'Conti di trading', exact: true }).click(); await page.getByRole('button', { name: 'Limiti', exact: true }).click();
    const dialog = page.getByRole('dialog'), region = dialog.getByRole('region', { name: 'Limiti monetari e margine', exact: true });
    await expect(region.getByLabel('Dati economici del broker', { exact: true })).toContainText('1900,12345678 EUR');
    await expect(region.locator('[readonly]')).toHaveCount(0);
    await dialog.getByLabel('Massimo per ordine (lotti)', { exact: true }).fill('0.5');
    await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click(); await expect(dialog).not.toBeVisible();
    expect(state.writes[0].body).not.toHaveProperty('risk_limits');
    await page.getByRole('button', { name: 'Limiti', exact: true }).click();
    await region.getByLabel('Margine libero minimo', { exact: true }).fill('000200,87654321');

    await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click();

    await expect(dialog).not.toBeVisible();
    expect(state.writes[1].body.risk_limits).toEqual({ ...limits, min_free_margin: '200.87654321' });
    expect(state.writes[1].body).not.toHaveProperty('economic_snapshot');
    await page.getByRole('button', { name: 'Limiti', exact: true }).click();
    await region.getByRole('button', { name: 'Rimuovi limiti monetari', exact: true }).click();
    await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click(); await expect(dialog).not.toBeVisible();
    expect(state.writes[2].body.risk_limits).toBeNull();
});

test('invalid economics inputs never round or save', async ({ page }) => {
    const state = await mockRisk(page, { accounts: [account(2)], rules: [] });
    await page.goto('/'); await page.getByRole('button', { name: 'Conti di trading', exact: true }).click(); await page.getByRole('button', { name: 'Limiti', exact: true }).click();
    const dialog = page.getByRole('dialog'), field = dialog.getByLabel('Perdita flottante massima', { exact: true });
    for (const value of ['0', '-1', '1e2', '1.123456789', '123456789012345']) {
        await field.fill(value); await expect(field).toHaveValue(value); await expect(dialog.getByRole('button', { name: 'Salva conto', exact: true })).toBeDisabled();
    }
    expect(state.writes).toEqual([]);
});

test('unsupported paper and cTrader risk controls stay disabled', async ({ page }) => {
    await mockRisk(page, { accounts: [account(1, 'ctrader_demo'), account(2, 'ctrader_demo')], rules: [rule()] });
    const dialog = await editRule(page);
    await expect(dialog.getByLabel('Dimensionamento volume', { exact: true }).getByRole('option', { name: 'Percentuale di rischio con SL', exact: true })).toBeDisabled();
    await dialog.getByRole('button', { name: 'Chiudi pannello', exact: true }).click();
    await page.getByRole('button', { name: 'Conti di trading', exact: true }).click(); await page.getByRole('button', { name: 'Limiti', exact: true }).nth(1).click();
    await expect(dialog.getByLabel('Rischio stimato massimo per operazione', { exact: true })).toBeDisabled();
});

test('a concurrent risk-policy update keeps the draft blocked until explicit reload captures the new baseline', async ({ page }) => {
    const state = await mockRisk(page, { write: state => {
        if (state.writes.length !== 1) return;
        Object.assign(state.rules[0], { config_version: 8, risk_policy: { mode: 'risk_percent', risk_bps: 200 } });
        return { status: 409, json: { code: 'configuration_conflict', message: 'Impostazioni cambiate.' } };
    } });
    const dialog = await editRule(page);
    await dialog.getByLabel('Dimensionamento volume', { exact: true }).selectOption('risk_percent');
    await dialog.getByLabel('Rischio sull’equity (%)', { exact: true }).fill('1.25');

    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();

    await expect(dialog.getByLabel('Rischio sull’equity (%)', { exact: true })).toHaveValue('1.25');
    await expect(dialog.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeDisabled();
    expect(state.writes[0].body.expected_version).toBe(7);
    await dialog.getByRole('button', { name: 'Ricarica impostazioni', exact: true }).click();
    await expect(dialog.getByLabel('Rischio sull’equity (%)', { exact: true })).toHaveValue('2.00');
    await dialog.getByLabel('Dimensionamento volume', { exact: true }).selectOption('multiplier');
    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click(); await expect(dialog).not.toBeVisible();
    expect(state.writes[1].body).toMatchObject({ expected_version: 8, risk_policy: null });
});

test('cross demo selection allows a netting master and excludes netting followers', async ({ page }) => {
    const state = await mockRisk(page, { accounts: [account(1, 'ctrader_demo', { account_type: 'NETTED' }), account(2), account(3, 'terminal_demo', { account_type: 'NETTED' }), account(4, 'ctrader_demo')], rules: [] });
    await page.goto('/'); await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click(); await page.getByRole('button', { name: 'Nuova regola', exact: true }).first().click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Conto master', { exact: true }).selectOption('1');
    await expect(dialog.getByLabel('Conto follower', { exact: true }).getByRole('option', { name: 'Master 3 · MT5 demo', exact: true })).toHaveCount(0);
    await dialog.getByLabel('Conto follower', { exact: true }).selectOption('2');
    await expect(dialog.getByLabel('Simbolo follower EURUSD', { exact: true })).toHaveValue('EURUSD');

    await dialog.getByLabel('Dimensionamento volume', { exact: true }).selectOption('risk_percent');
    await dialog.getByLabel('Rischio sull’equity (%)', { exact: true }).fill('0.75');
    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();

    await expect(dialog).not.toBeVisible();
    expect(state.writes[0].body).toMatchObject({ master_account_id: 1, follower_account_id: 2, risk_policy: { mode: 'risk_percent', risk_bps: 75 } });
});

test('generic paper symbols are entered explicitly bounded to ten and never submit on Enter', async ({ page }) => {
    const state = await mockRisk(page, { accounts: [account(1, 'paper'), account(2, 'paper')], rules: [rule({ symbols: ['US500'] })] });
    const dialog = await editRule(page), field = dialog.getByLabel('Aggiungi strumento', { exact: true });
    await field.fill('__proto__'); await field.press('Enter');
    await expect(dialog.getByRole('checkbox', { name: '__proto__', exact: true })).toBeChecked();
    expect(state.writes).toEqual([]);
    for (let index = 0; index < 8; index++) { await field.fill('ASSET' + index); await field.press('Enter'); }
    await field.fill('UNDICESIMO'); await field.press('Enter');
    await expect(dialog.getByText('Una regola può includere al massimo 10 strumenti.', { exact: true })).toBeVisible();
    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click(); await expect(dialog).not.toBeVisible();
    expect(state.writes[0].body.symbols).toHaveLength(10);
    expect(state.writes[0].body.symbols).toContain('__proto__');
    await page.getByRole('button', { name: 'Cockpit', exact: true }).click();
    await page.getByRole('button', { name: 'Simula un trade', exact: true }).click();
    await expect(page.getByRole('dialog').getByRole('combobox', { name: 'Simbolo', exact: true }).getByRole('option', { name: 'US500', exact: true })).toHaveCount(1);
    expect(state.writes).toHaveLength(1);
});
