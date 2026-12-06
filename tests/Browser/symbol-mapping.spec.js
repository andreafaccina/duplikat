import { test, expect } from '@playwright/test';

const account = (id, name, mode = 'terminal_demo') => ({ id, config_version: 0, name, mode, platform: mode === 'ctrader_demo' ? 'ctrader' : 'mt5', broker: 'Demo broker', login: String(id), ctrader_connection_id: mode === 'ctrader_demo' ? 10 : null, status: 'active', currency: 'EUR', account_type: 'HEDGED', max_order_micros: 1000000, max_exposure_micros: 5000000 });
const accounts = [account(1, 'Master'), account(2, 'Follower A'), account(3, 'Follower B'), account(4, 'Paper master', 'paper'), account(5, 'Paper follower', 'paper'), account(6, 'cTrader master', 'ctrader_demo'), account(7, 'cTrader follower', 'ctrader_demo')];
const specification = (name, canonical) => ({ name, base_currency: canonical.slice(0, 3), quote_currency: 'USD', contract_size: '100000', digits: 5 });
const optionsFor = (master = ['EURUSD'], follower = ['EURUSD.a'], locked = false) => ({ supported: true, mapping_locked: locked, symbols: [
    { canonical: 'EURUSD', master_symbols: master.map(name => specification(name, 'EURUSD')), follower_symbols: follower.map(name => specification(name, 'EURUSD')) },
    { canonical: 'GBPUSD', master_symbols: [specification('GBPUSD', 'GBPUSD')], follower_symbols: [specification('GBPUSD', 'GBPUSD')] },
] });

async function mockApi(page, options = {}) {
    let rules = options.rules || [];
    const calls = { mappings: [], saves: [] };
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), url = new URL(request.url()), path = url.pathname;
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Mapping Tester', email: 'mapping@example.test', email_verified_at: '2026-12-04T10:00:00Z', copy_paused: false }, accounts, rules, positions: [], stats: { accounts: accounts.length, active_rules: rules.length, open_positions: 0, pending: 0, simulated: 0, rejected: 0, failed: 0 } } });
        if (path === '/api/v1/executions' || path === '/api/v1/audit') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/symbol-mappings') {
            const pair = { master: Number(url.searchParams.get('master_account_id')), follower: Number(url.searchParams.get('follower_account_id')) };
            calls.mappings.push(pair);
            const result = options.mapping ? await options.mapping(pair, calls.mappings.length) : optionsFor();
            return route.fulfill(result.status ? { status: result.status, json: { message: result.message } } : { json: result });
        }
        if (path === '/api/v1/rules' || /^\/api\/v1\/rules\/\d+$/.test(path)) {
            const body = request.postDataJSON();
            calls.saves.push({ method: request.method(), body });
            if (request.method() === 'POST') rules = [...rules, { id: rules.length + 10, config_version: 0, enabled: true, ...body }];
            else rules = rules.map(rule => rule.id === Number(path.split('/').pop()) ? { ...rule, ...body } : rule);
            return route.fulfill({ status: request.method() === 'POST' ? 201 : 200, json: rules.at(-1) });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request: ' + path } });
    });
    return calls;
}

async function openRule(page) {
    await page.goto('/');
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Nuova regola', exact: true }).first().click();
}

async function selectPair(page, master = '1', follower = '2') {
    await page.getByLabel('Conto master', { exact: true }).selectOption(master);
    await page.getByLabel('Conto follower', { exact: true }).selectOption(follower);
}

test('broker aliases are loaded on demand and require an explicit choice on each side', async ({ page }) => {
    const mapping = optionsFor(['EURUSD.m'], ['EURUSD.a', 'EURUSD.bad']);
    mapping.symbols[0].follower_symbols[1].contract_size = '200000';
    const calls = await mockApi(page, { mapping: () => mapping });
    await openRule(page);
    expect(calls.mappings).toHaveLength(0);
    await selectPair(page);
    const source = page.getByLabel('Simbolo master EURUSD', { exact: true }), target = page.getByLabel('Simbolo follower EURUSD', { exact: true });
    await expect(source).toHaveValue('');
    await expect(target).toHaveValue('');
    await expect(page.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeDisabled();
    await source.selectOption('EURUSD.m');
    await expect(page.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeDisabled();
    await target.selectOption('EURUSD.bad');
    await expect(page.getByText('Il contratto o la precisione dei due simboli non coincidono', { exact: false })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeDisabled();
    await target.selectOption('EURUSD.a');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[0].body).toMatchObject({ master_account_id: 1, follower_account_id: 2, symbol_mappings: { EURUSD: { master: 'EURUSD.m', follower: 'EURUSD.a' } } });
    await expect(page.getByText('EURUSD: EURUSD.m → EURUSD.a', { exact: true })).toBeVisible();
});

test('identity mapping remains implicit and resetting an existing alias sends an explicit empty mapping', async ({ page }) => {
    const calls = await mockApi(page, { mapping: () => optionsFor(['EURUSD'], ['EURUSD', 'EURUSD.a']) });
    await openRule(page);
    await selectPair(page);
    await expect(page.getByLabel('Simbolo follower EURUSD', { exact: true })).toHaveValue('EURUSD');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[0].body).not.toHaveProperty('symbol_mappings');
    await page.getByRole('button', { name: 'Configura', exact: true }).click();
    await page.getByLabel('Simbolo follower EURUSD', { exact: true }).selectOption('EURUSD.a');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    await page.getByRole('button', { name: 'Configura', exact: true }).click();
    await page.getByLabel('Simbolo follower EURUSD', { exact: true }).selectOption('EURUSD');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[2].body.symbol_mappings).toEqual({});
});

for (const [mode, master, follower] of [['paper', '4', '5'], ['cTrader', '6', '7']]) {
    test(`switching to ${mode} never submits a cached terminal mapping`, async ({ page }) => {
        const calls = await mockApi(page, { mapping: pair => pair.master === 6 ? optionsFor(['EURUSD'], ['EURUSD']) : optionsFor() });
        await openRule(page);
        await selectPair(page);
        await page.getByLabel('Simbolo follower EURUSD', { exact: true }).selectOption('EURUSD.a');
        await selectPair(page, master, follower);
        if (mode === 'paper') await expect(page.getByRole('region', { name: 'Corrispondenza simboli broker' })).toHaveCount(0);
        else await expect(page.getByLabel('Simbolo follower EURUSD', { exact: true })).toHaveValue('EURUSD');
        await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
        await expect(page.getByRole('dialog')).not.toBeVisible();
        expect(calls.saves[0].body).not.toHaveProperty('symbol_mappings');
        expect(calls.mappings).toEqual(mode === 'paper' ? [{ master: 1, follower: 2 }] : [{ master: 1, follower: 2 }, { master: 6, follower: 7 }]);
    });
}

test('a late response for the previous follower cannot replace the current symbols or enable a stale save', async ({ page }) => {
    let releaseFirst;
    const firstResponse = new Promise(resolve => { releaseFirst = resolve; });
    const calls = await mockApi(page, { mapping: async pair => pair.follower === 2 ? await firstResponse : optionsFor(['EURUSD'], ['EURUSD.b']) });
    await openRule(page);
    await selectPair(page);
    await expect(page.getByText('Caricamento dei simboli dei due terminali...', { exact: true })).toBeVisible();
    await page.getByLabel('Conto follower', { exact: true }).selectOption('3');
    const target = page.getByLabel('Simbolo follower EURUSD', { exact: true });
    await expect(target.getByRole('option', { name: 'EURUSD.b', exact: true })).toHaveCount(1);
    const oldResponse = page.waitForResponse(response => response.url().includes('symbol-mappings') && response.url().includes('follower_account_id=2'));
    releaseFirst(optionsFor(['EURUSD'], ['EURUSD.a']));
    await (await oldResponse).finished();
    await target.selectOption('EURUSD.b');
    await expect(target.getByRole('option', { name: 'EURUSD.a', exact: true })).toHaveCount(0);
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[0].body).toMatchObject({ follower_account_id: 3, symbol_mappings: { EURUSD: { master: 'EURUSD', follower: 'EURUSD.b' } } });
});

test('an active copy locks symbol choices while preserving multiplier and filter updates', async ({ page }) => {
    const rules = [{ id: 11, config_version: 0, master_account_id: 1, follower_account_id: 2, enabled: true, multiplier_bps: 10000, symbols: ['EURUSD', 'GBPUSD'], symbol_mappings: { EURUSD: { master: 'EURUSD', follower: 'EURUSD.a' } } }];
    const calls = await mockApi(page, { rules, mapping: () => optionsFor(['EURUSD'], ['EURUSD.a'], true) });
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

test('a failed symbol request blocks saving and retry requires a fresh explicit selection', async ({ page }) => {
    const calls = await mockApi(page, { mapping: (_pair, attempt) => attempt === 1 ? { status: 503, message: 'Dati terminali temporaneamente non disponibili.' } : optionsFor() });
    await openRule(page);
    await selectPair(page);
    await expect(page.getByText('Dati terminali temporaneamente non disponibili.', { exact: false })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeDisabled();
    expect(calls.saves).toHaveLength(0);
    await page.getByRole('button', { name: 'Riprova caricamento simboli', exact: true }).click();
    await expect(page.getByLabel('Simbolo follower EURUSD', { exact: true })).toHaveValue('');
    await page.getByLabel('Simbolo follower EURUSD', { exact: true }).selectOption('EURUSD.a');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves).toHaveLength(1);
});

test('changing the filter preserves a saved mapping for the family that is currently excluded', async ({ page }) => {
    const saved = { EURUSD: { master: 'EURUSD', follower: 'EURUSD.a' }, GBPUSD: { master: 'GBPUSD', follower: 'GBPUSD.p' } };
    const rules = [{ id: 11, config_version: 0, master_account_id: 1, follower_account_id: 2, enabled: true, multiplier_bps: 10000, symbols: ['EURUSD', 'GBPUSD'], symbol_mappings: saved }];
    const payload = optionsFor();
    payload.symbols[1].follower_symbols.push(specification('GBPUSD.p', 'GBPUSD'));
    const calls = await mockApi(page, { rules, mapping: () => payload });
    await page.goto('/');
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Configura', exact: true }).click();
    await expect(page.getByLabel('Simbolo follower GBPUSD', { exact: true })).toHaveValue('GBPUSD.p');
    await page.getByRole('checkbox', { name: 'GBPUSD', exact: true }).uncheck();
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[0].body.symbol_mappings).toEqual(saved);
});
