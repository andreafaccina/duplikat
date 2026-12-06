import { test, expect } from '@playwright/test';

const account = (id, name, connection = 10) => ({ id, config_version: 0, name, mode: 'ctrader_demo', platform: 'ctrader', broker: 'Demo broker', login: String(id), broker_account_id: String(1000 + id), ctrader_connection_id: connection, status: 'active', currency: 'EUR', account_type: 'HEDGED', max_order_micros: 1000000, max_exposure_micros: 5000000 });
const accounts = [account(1, 'cTrader master'), account(2, 'cTrader follower'), account(3, 'Other authorization follower', 20)];
const spec = (name, base = 'EUR', changes = {}) => ({ name, base_currency: base, quote_currency: 'USD', contract_size: '100000', digits: 5, ...changes });
const mappingOptions = (changes = {}) => ({ supported: true, mapping_locked: false, symbols: [
    { canonical: 'EURUSD', master_symbols: [spec('EURUSD.m')], follower_symbols: [spec('EURUSD.a')] },
    { canonical: 'GBPUSD', master_symbols: [spec('GBPUSD', 'GBP')], follower_symbols: [spec('GBPUSD', 'GBP')] },
], ...changes });

async function mockApi(page, options = {}) {
    let rules = options.rules || [];
    const calls = { discovery: [], saves: [] };
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), url = new URL(request.url()), path = url.pathname;
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'cTrader Mapping Tester', email: 'ctrader-mapping@example.test', email_verified_at: '2026-12-04T10:00:00Z' }, accounts, rules, positions: [], stats: { accounts: 3, active_rules: rules.length, open_positions: 0, pending: 0, simulated: 0, rejected: 0 } } });
        if (path === '/api/v1/executions' || path === '/api/v1/audit') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/symbol-mappings') {
            calls.discovery.push({ master: Number(url.searchParams.get('master_account_id')), follower: Number(url.searchParams.get('follower_account_id')) });
            const result = options.discovery ? await options.discovery(calls.discovery.length) : mappingOptions();
            return route.fulfill(result.status ? { status: result.status, json: { message: result.message } } : { json: result });
        }
        if (path === '/api/v1/rules' || /^\/api\/v1\/rules\/\d+$/.test(path)) {
            const body = request.postDataJSON();
            calls.saves.push({ method: request.method(), body });
            if (request.method() === 'POST') rules = [...rules, { id: 11, config_version: 0, enabled: true, ...body }];
            else rules = rules.map(rule => rule.id === Number(path.split('/').pop()) ? { ...rule, ...body } : rule);
            return route.fulfill({ status: request.method() === 'POST' ? 201 : 200, json: rules.at(-1) });
        }
        if (path === '/api/v1/ctrader/status') return route.fulfill({ json: { configured: true, connection: { id: 10, status: 'connected', last_heartbeat_at: null }, accounts: accounts.slice(0, 2), commands: [], copies: options.copies || [] } });
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request: ' + path } });
    });
    return calls;
}

async function openRule(page) {
    await page.goto('/');
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Nuova regola', exact: true }).first().click();
    await page.getByLabel('Conto master', { exact: true }).selectOption('1');
    await page.getByLabel('Conto follower', { exact: true }).selectOption('2');
}

test('cTrader aliases require an explicit compatible selection and submit the names without guessing', async ({ page }) => {
    const result = mappingOptions();
    result.symbols[0].follower_symbols.push(spec('EURUSD.bad', 'EUR', { digits: 4 }));
    const calls = await mockApi(page, { discovery: () => result });
    await openRule(page);
    const source = page.getByLabel('Simbolo master EURUSD', { exact: true }), target = page.getByLabel('Simbolo follower EURUSD', { exact: true });
    await expect(source).toHaveValue('');
    await expect(target).toHaveValue('');
    const save = page.getByRole('button', { name: 'Salva impostazioni', exact: true });
    await expect(save).toBeDisabled();
    await source.selectOption('EURUSD.m');
    await target.selectOption('EURUSD.bad');
    await expect(save).toBeDisabled();
    await target.selectOption('EURUSD.a');
    await expect(page.getByRole('dialog')).not.toContainText('DuplikatSymbols');
    await expect(page.getByRole('dialog')).toContainText('sincronizza i conti dalla pagina cTrader demo');
    await save.click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[0].body).toMatchObject({ master_account_id: 1, follower_account_id: 2, symbol_mappings: { EURUSD: { master: 'EURUSD.m', follower: 'EURUSD.a' } } });
    await expect(page.getByText('EURUSD: EURUSD.m → EURUSD.a', { exact: true })).toBeVisible();
});

test('legacy cTrader identity works without new metadata and keeps its existing lot conversion path', async ({ page }) => {
    const result = mappingOptions();
    result.symbols[0] = { canonical: 'EURUSD', master_symbols: [spec('EURUSD', 'EUR', { base_currency: null, quote_currency: null, digits: null })], follower_symbols: [spec('EURUSD', 'EUR', { base_currency: null, quote_currency: null, digits: null, contract_size: '10000' })] };
    const calls = await mockApi(page, { discovery: () => result });
    await openRule(page);
    await expect(page.getByLabel('Simbolo master EURUSD', { exact: true })).toHaveValue('EURUSD');
    await expect(page.getByLabel('Simbolo follower EURUSD', { exact: true })).toHaveValue('EURUSD');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[0].body).not.toHaveProperty('symbol_mappings');
});

test('accounts from another cTrader authorization cannot be chosen as a follower', async ({ page }) => {
    const calls = await mockApi(page);
    await page.goto('/');
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Nuova regola', exact: true }).first().click();
    await page.getByLabel('Conto master', { exact: true }).selectOption('1');
    await expect(page.getByLabel('Conto follower', { exact: true }).getByRole('option')).toHaveText(['Seleziona il follower', 'cTrader follower · cTrader demo']);
    await expect(page.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeDisabled();
    expect(calls.discovery).toEqual([]);
});

test('active cTrader copies keep mapping fields locked while allowing multiplier and filter updates', async ({ page }) => {
    const rule = { id: 11, config_version: 0, master_account_id: 1, follower_account_id: 2, enabled: true, multiplier_bps: 10000, symbols: ['EURUSD', 'GBPUSD'], symbol_mappings: { EURUSD: { master: 'EURUSD.m', follower: 'EURUSD.a' } } };
    const calls = await mockApi(page, { rules: [rule], discovery: () => mappingOptions({ mapping_locked: true }) });
    await page.goto('/');
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Configura', exact: true }).click();
    await expect(page.getByLabel('Simbolo follower EURUSD', { exact: true })).toBeDisabled();
    await expect(page.getByLabel('Simbolo follower EURUSD', { exact: true })).toHaveValue('EURUSD.a');
    await page.getByLabel('Moltiplicatore volume', { exact: true }).fill('2');
    await page.getByRole('checkbox', { name: 'GBPUSD', exact: true }).uncheck();
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[0]).toEqual({ method: 'PATCH', body: { multiplier_bps: 20000, symbols: ['EURUSD'], expected_version: 0 } });
});

test('an alias with missing currency proof cannot be saved even if its name and contract match', async ({ page }) => {
    const result = mappingOptions();
    result.symbols[0].follower_symbols[0].quote_currency = null;
    const calls = await mockApi(page, { discovery: () => result });
    await openRule(page);
    await page.getByLabel('Simbolo master EURUSD', { exact: true }).selectOption('EURUSD.m');
    await page.getByLabel('Simbolo follower EURUSD', { exact: true }).selectOption('EURUSD.a');
    await expect(page.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeDisabled();
    await expect(page.getByText('mancano le valute richieste per gli alias', { exact: false })).toBeVisible();
    expect(calls.saves).toHaveLength(0);
});

test('a failed cTrader symbol discovery preserves the drawer and requires a successful retry', async ({ page }) => {
    const calls = await mockApi(page, { discovery: attempt => attempt === 1 ? { status: 503, message: 'Risincronizza i dati dei conti cTrader.' } : mappingOptions() });
    await openRule(page);
    await expect(page.getByRole('dialog').getByText('Risincronizza i dati dei conti cTrader.', { exact: false })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeDisabled();
    await page.getByRole('button', { name: 'Riprova caricamento simboli', exact: true }).click();
    await expect(page.getByLabel('Simbolo follower EURUSD', { exact: true })).toHaveValue('');
    await page.getByLabel('Simbolo master EURUSD', { exact: true }).selectOption('EURUSD.m');
    await page.getByLabel('Simbolo follower EURUSD', { exact: true }).selectOption('EURUSD.a');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.discovery).toHaveLength(2);
    expect(calls.saves).toHaveLength(1);
});

test('the cTrader ledger displays the frozen target instead of a later rule mapping and supports legacy copies', async ({ page }) => {
    await mockApi(page, { copies: [
        { id: 1, master_position_id: 'master-1', follower_position_id: 'follower-1', symbol: 'EURUSD.m', target_symbol: 'EURUSD.a', follower_volume: 100000, status: 'open', rule: { follower_account_id: 2, symbol_mappings: { EURUSD: { master: 'EURUSD.m', follower: 'EURUSD.changed' } } } },
        { id: 2, master_position_id: 'master-2', follower_position_id: 'follower-2', symbol: 'GBPUSD', target_symbol: null, follower_volume: 100000, status: 'open', rule: { follower_account_id: 2 } },
    ] });
    await page.goto('/');
    await page.getByRole('button', { name: 'cTrader demo', exact: true }).click();
    await expect(page.getByRole('cell', { name: 'EURUSD.m → EURUSD.a', exact: true })).toBeVisible();
    await expect(page.getByRole('cell', { name: 'GBPUSD → GBPUSD', exact: true })).toBeVisible();
    await expect(page.getByText('EURUSD.changed', { exact: false })).toHaveCount(0);
});
