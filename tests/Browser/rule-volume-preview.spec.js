import { test, expect } from '@playwright/test';

const account = (id, mode = 'paper') => ({ id, config_version: 2, name: id % 2 ? `Master ${id}` : `Follower ${id}`, platform: mode === 'ctrader_demo' ? 'ctrader' : 'mt5', mode, broker: 'Demo', login: String(id), ctrader_connection_id: mode === 'ctrader_demo' ? 10 : null, status: 'active', max_order_micros: 1000000, max_exposure_micros: 5000000, max_symbol_exposure_micros: null, max_open_positions: null });
const copyRule = changes => ({ id: 11, config_version: 7, master_account_id: 1, follower_account_id: 2, multiplier_bps: 10000, fixed_volume_micros: null, symbols: ['EURUSD', 'GBPUSD'], opening_policy: null, enabled: true, ...changes });
const aliases = { EURUSD: { master: 'EURUSD.m', follower: 'EURUSD.a' }, GBPUSD: { master: 'GBPUSD.m', follower: 'GBPUSD.a' } };
const calculated = changes => ({ generated_at: '2026-12-07T10:00:00Z', source: 'paper', state: 'calculated', detail_code: null, symbol: { canonical: 'EURUSD', master: 'EURUSD', follower: 'EURUSD' }, specifications_as_of: null,
    volume: { unit: 'lots', requested: '0.308640', rounded: '0.300000', minimum: '0.010000', step: '0.010000', maximum: null, account_order_limit: '1.000000', lots_truncated: false,
        native: { unit: 'micro_lots', source: '123456', requested: '308640', rounded: '300000', minimum: '10000', step: '10000', maximum: null } }, ...changes });
const model = { id: 21, name: 'Stesse impostazioni', multiplier_bps: 10000, fixed_volume_micros: null, symbols: ['EURUSD', 'GBPUSD'], opening_policy: null, created_at: '2026-12-07T09:00:00Z' };

async function mockPreview(page, options = {}) {
    const state = { accounts: options.accounts || [account(1), account(2), account(3), account(4)], rules: options.rules || [copyRule()], previews: [], writes: [], reads: 0 };
    state.snapshot = () => structuredClone({ user: { id: 1, name: 'Preview Tester', email: 'preview@example.test', email_verified_at: '2026-12-01T10:00:00Z', copy_paused: false, admin_copy_paused: false }, accounts: state.accounts, rules: state.rules, positions: [], stats: {} });
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), path = new URL(request.url()).pathname;
        if (path === '/api/v1/overview') { state.reads++; return route.fulfill(await options.overview?.(state, state.reads) || { json: state.snapshot() }); }
        if (path === '/api/v1/audit' || path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/rule-volume-preview') {
            const body = request.postDataJSON(); state.previews.push(body);
            const result = await options.preview?.(state, body);
            return route.fulfill(result || { json: calculated({ symbol: { canonical: body.symbol, master: body.symbol_mappings?.[body.symbol]?.master || body.symbol, follower: body.symbol_mappings?.[body.symbol]?.follower || body.symbol } }) });
        }
        if (path === '/api/v1/symbol-mappings') return route.fulfill({ json: { supported: true, mapping_locked: !!options.locked, symbols: ['EURUSD', 'GBPUSD'].map(canonical => ({ canonical, ...Object.fromEntries(['master', 'follower'].map(side => [`${side}_symbols`, [canonical, aliases[canonical][side], ...(side === 'follower' ? [canonical + '.b'] : [])].map(name => ({ name, base_currency: canonical.slice(0, 3), quote_currency: 'USD', contract_size: '100000', digits: 5 }))])) })) } });
        if (path === '/api/v1/rule-templates') return route.fulfill({ json: { data: [model], limit: 20 } });
        if (path === '/api/v1/rules' || /^\/api\/v1\/rules\/\d+$/.test(path)) {
            const body = request.postDataJSON(); state.writes.push({ method: request.method(), body });
            const { expected_version, ...changes } = body;
            Object.assign(state.rules.find(item => item.id === Number(path.split('/').pop())), changes);
            return route.fulfill({ json: state.rules[0] });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request: ' + path } });
    });
    return state;
}

async function openRule(page, index = 0) {
    await page.goto('/');
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Configura', exact: true }).nth(index).click();
    return page.getByRole('dialog');
}

const previewRegion = dialog => dialog.getByRole('region', { name: 'Anteprima dimensionamento', exact: true });
const resultRegion = dialog => dialog.getByRole('region', { name: 'Risultato anteprima', exact: true });
async function calculate(dialog) {
    await previewRegion(dialog).getByRole('button', { name: 'Calcola anteprima', exact: true }).click();
    await expect(resultRegion(dialog)).toBeVisible();
}

test('a manual sample sends exact integers and displays server sizing without changing the saved rule baseline', async ({ page }) => {
    await page.clock.install();
    const state = await mockPreview(page, { rules: [copyRule({ multiplier_bps: 25000, opening_policy: { sides: ['sell'], windows: null } })] });
    const dialog = await openRule(page), preview = previewRegion(dialog);
    await page.clock.runFor(21000);
    expect(state.previews).toEqual([]);
    await preview.getByLabel('Volume campione master (lotti)', { exact: true }).fill('0,123456');

    await preview.getByLabel('Volume campione master (lotti)', { exact: true }).press('Enter');

    await expect(resultRegion(dialog)).toBeVisible();
    expect(state.previews).toEqual([{ master_account_id: 1, follower_account_id: 2, symbol: 'EURUSD', master_volume_micros: 123456, multiplier_bps: 25000, fixed_volume_micros: null }]);
    await expect(resultRegion(dialog).getByRole('definition')).toHaveText(['0,30864 lotti', '0,3 lotti', '0,01 lotti', '0,01 lotti', 'Non disponibile', '1 lotti']);
    expect(state.writes).toEqual([]);
    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(dialog).not.toBeVisible();
    expect(state.writes).toEqual([{ method: 'PATCH', body: { multiplier_bps: 25000, symbols: ['EURUSD', 'GBPUSD'], expected_version: 7 } }]);
});

test('sample validation retains excess digits and invalid Enter never submits the rule', async ({ page }) => {
    const state = await mockPreview(page), dialog = await openRule(page), preview = previewRegion(dialog), field = preview.getByLabel('Volume campione master (lotti)', { exact: true });
    for (const value of ['0', '100.000001', '100.0000001', '0.1234567', '1e1', '-1', 'abc']) {
        await field.fill(value);
        await expect(field).toHaveValue(value);
        await expect(preview.getByRole('button', { name: 'Calcola anteprima', exact: true })).toBeDisabled();
        await field.press('Enter');
    }
    expect(state.previews).toEqual([]);
    expect(state.writes).toEqual([]);
    await expect(dialog.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeEnabled();

    await field.fill('0.000001');
    await calculate(dialog);

    expect(state.previews[0].master_volume_micros).toBe(1);
});

test('editing sample sizing symbols and the selected canonical invalidates results without another request', async ({ page }) => {
    const state = await mockPreview(page), dialog = await openRule(page), preview = previewRegion(dialog);
    for (const change of [
        () => preview.getByLabel('Volume campione master (lotti)', { exact: true }).fill('0.2'),
        () => dialog.getByLabel('Moltiplicatore volume', { exact: true }).fill('2'),
        () => dialog.getByLabel('Dimensionamento volume', { exact: true }).selectOption('fixed'),
        () => dialog.getByLabel('Lotto fisso follower', { exact: true }).fill('0.25'),
        () => preview.getByLabel('Simbolo dell’anteprima', { exact: true }).selectOption('GBPUSD'),
        () => dialog.getByRole('checkbox', { name: 'EURUSD', exact: true }).uncheck(),
    ]) {
        await calculate(dialog);
        const count = state.previews.length;

        await change();

        await expect(resultRegion(dialog)).toHaveCount(0);
        await expect(preview.getByText('La bozza è cambiata.', { exact: false })).toBeVisible();
        expect(state.previews).toHaveLength(count);
    }
    expect(state.writes).toEqual([]);
});

for (const locked of [false, true]) {
    test(`preview preserves inactive mappings and ${locked ? 'uses frozen aliases without resubmitting them on save' : 'invalidates on an explicit mapping change'}`, async ({ page }) => {
        const state = await mockPreview(page, { accounts: [account(1, 'terminal_demo'), account(2, 'terminal_demo')], rules: [copyRule({ symbols: ['EURUSD'], symbol_mappings: aliases })], locked });
        const dialog = await openRule(page);
        await expect(dialog.getByLabel('Simbolo follower EURUSD', { exact: true })).toHaveValue('EURUSD.a');

        await calculate(dialog);

        expect(state.previews[0].symbol_mappings).toEqual(aliases);
        if (locked) {
            await expect(dialog.getByLabel('Simbolo follower EURUSD', { exact: true })).toBeDisabled();
            await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
            await expect(dialog).not.toBeVisible();
            expect(state.writes[0].body).not.toHaveProperty('symbol_mappings');
        } else {
            await dialog.getByLabel('Simbolo follower EURUSD', { exact: true }).selectOption('EURUSD.b');
            await expect(resultRegion(dialog)).toHaveCount(0);
            expect(state.previews).toHaveLength(1);
            await calculate(dialog);
            expect(state.previews[1].symbol_mappings).toEqual({ ...aliases, EURUSD: { master: 'EURUSD.m', follower: 'EURUSD.b' } });
        }
    });
}

test('applying an identical personal model still invalidates the displayed example', async ({ page }) => {
    const state = await mockPreview(page), dialog = await openRule(page);
    await calculate(dialog);
    await dialog.getByRole('button', { name: 'Mostra modelli', exact: true }).click();
    await dialog.getByLabel('Modello da usare', { exact: true }).selectOption('21');

    await dialog.getByRole('button', { name: 'Applica alla bozza', exact: true }).click();

    await expect(resultRegion(dialog)).toHaveCount(0);
    await expect(previewRegion(dialog).getByText('La bozza è cambiata.', { exact: false })).toBeVisible();
    expect(state.previews).toHaveLength(1);
    expect(state.writes).toEqual([]);
});

test('changing either account in a new draft invalidates the example without calculating automatically', async ({ page }) => {
    const state = await mockPreview(page, { rules: [] });
    await page.goto('/');
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Nuova regola', exact: true }).first().click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Conto master', { exact: true }).selectOption('1');
    await dialog.getByLabel('Conto follower', { exact: true }).selectOption('2');
    await calculate(dialog);

    await dialog.getByLabel('Conto follower', { exact: true }).selectOption('4');

    await expect(resultRegion(dialog)).toHaveCount(0);
    expect(state.previews).toHaveLength(1);
    await calculate(dialog);
    expect(state.previews[1]).toMatchObject({ master_account_id: 1, follower_account_id: 4 });
    await dialog.getByLabel('Conto master', { exact: true }).selectOption('3');
    await expect(resultRegion(dialog)).toHaveCount(0);
    await expect(dialog.getByLabel('Conto follower', { exact: true })).toHaveValue('');
    expect(state.previews).toHaveLength(2);
    expect(state.writes).toEqual([]);
});

test('a response for an older sample cannot replace a later manual calculation', async ({ page }) => {
    let releaseFirst;
    const state = await mockPreview(page, { preview: state => state.previews.length === 1 ? new Promise(resolve => { releaseFirst = () => resolve({ json: calculated({ volume: { ...calculated().volume, rounded: '0.090000' } }) }); }) : undefined });
    const dialog = await openRule(page), preview = previewRegion(dialog);
    await preview.getByRole('button', { name: 'Calcola anteprima', exact: true }).click();
    await expect.poll(() => typeof releaseFirst).toBe('function');
    await preview.getByLabel('Volume campione master (lotti)', { exact: true }).fill('0.2');
    await calculate(dialog);

    const response = page.waitForResponse('**/api/v1/rule-volume-preview'); releaseFirst(); await (await response).finished();

    await expect(resultRegion(dialog).getByText('0,3 lotti', { exact: true })).toBeVisible();
    await expect(resultRegion(dialog)).not.toContainText('0,09 lotti');
});

test('a late response cannot reopen the previous drawer or populate another rule', async ({ page }) => {
    let releaseFirst;
    await mockPreview(page, { rules: [copyRule(), copyRule({ id: 12, master_account_id: 3, follower_account_id: 4 })], preview: state => state.previews.length === 1 ? new Promise(resolve => { releaseFirst = () => resolve({ json: calculated() }); }) : undefined });
    const dialog = await openRule(page);
    await previewRegion(dialog).getByRole('button', { name: 'Calcola anteprima', exact: true }).click();
    await expect.poll(() => typeof releaseFirst).toBe('function');
    await dialog.getByRole('button', { name: 'Chiudi pannello', exact: true }).click();
    await page.getByRole('button', { name: 'Configura', exact: true }).nth(1).click();

    const response = page.waitForResponse('**/api/v1/rule-volume-preview'); releaseFirst(); await (await response).finished();

    await expect(dialog.getByRole('region', { name: 'Riepilogo della coppia', exact: true })).toContainText('Master 3');
    await expect(resultRegion(dialog)).toHaveCount(0);
    await expect(previewRegion(dialog).getByLabel('Volume campione master (lotti)', { exact: true })).toHaveValue('0.10');
});

test('a later overview that changes an account limit invalidates the example even when the pair IDs are unchanged', async ({ page }) => {
    await page.clock.install();
    let releaseOverview;
    const state = await mockPreview(page, { overview: (state, count) => count === 2 ? new Promise(resolve => { releaseOverview = () => { Object.assign(state.accounts[1], { config_version: 3, max_order_micros: 500000, min_lot_micros: 20000, lot_step_micros: 20000 }); resolve({ json: state.snapshot() }); }; }) : undefined });
    await page.goto('/'); await expect(page.getByRole('heading', { name: 'Cockpit', exact: true })).toBeVisible(); await page.clock.runFor(7000);
    await expect.poll(() => typeof releaseOverview).toBe('function');
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click(); await page.getByRole('button', { name: 'Configura', exact: true }).click();
    const dialog = page.getByRole('dialog'); await calculate(dialog);

    const response = page.waitForResponse('**/api/v1/overview'); releaseOverview(); await (await response).finished();

    await expect(resultRegion(dialog)).toHaveCount(0);
    expect(state.previews).toHaveLength(1);
    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(dialog).not.toBeVisible();
    expect(state.writes[0].body.expected_version).toBe(7);
});

test('a cTrader account type change invalidates the example without advancing its configuration version', async ({ page }) => {
    await page.clock.install();
    let releaseOverview;
    const state = await mockPreview(page, { accounts: [account(1, 'ctrader_demo'), { ...account(2, 'ctrader_demo'), account_type: 'HEDGED' }],
        preview: () => ({ json: calculated({ source: 'ctrader', volume: { ...calculated().volume, native: { ...calculated().volume.native, unit: 'ctrader_cents' } } }) }),
        overview: (state, count) => count === 2 ? new Promise(resolve => { releaseOverview = () => { state.accounts[1].account_type = 'NETTED'; resolve({ json: state.snapshot() }); }; }) : undefined });
    await page.goto('/'); await expect(page.getByRole('heading', { name: 'Cockpit', exact: true })).toBeVisible(); await page.clock.runFor(7000);
    await expect.poll(() => typeof releaseOverview).toBe('function');
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click(); await page.getByRole('button', { name: 'Configura', exact: true }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByLabel('Simbolo follower EURUSD', { exact: true })).toHaveValue('EURUSD');
    await calculate(dialog);

    const response = page.waitForResponse('**/api/v1/overview'); releaseOverview(); await (await response).finished();

    await expect(resultRegion(dialog)).toHaveCount(0);
    expect(state.accounts[1].config_version).toBe(2);
    expect(state.previews).toHaveLength(1);
});

test('failures unavailable metadata and malformed results remain local while numerical warnings never claim execution readiness', async ({ page }) => {
    const results = [
        { status: 503, json: { message: 'PRIVATE_BACKEND_EXCEPTION' } },
        { json: calculated({ volume: { ...calculated().volume, rounded: 0.3 } }) },
        { json: calculated({ symbol: { canonical: 'EURUSD', master: '<img src=x onerror=alert(1)>', follower: 'EURUSD' } }) },
        { json: calculated({ state: 'unavailable', detail_code: 'specifications_stale', volume: null }) },
        { json: calculated({ detail_code: 'below_minimum_volume', volume: { ...calculated().volume, rounded: '0.000000' } }) },
    ];
    const state = await mockPreview(page, { preview: state => results[state.previews.length - 1] }), dialog = await openRule(page), preview = previewRegion(dialog);
    for (let index = 0; index < 3; index++) {
        await preview.getByRole('button', { name: 'Calcola anteprima', exact: true }).click();
        await expect(preview.getByRole('alert')).toContainText('Impossibile calcolare');
        await expect(resultRegion(dialog)).toHaveCount(0);
        await expect(dialog.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeEnabled();
    }
    await calculate(dialog);
    await expect(resultRegion(dialog)).toContainText('specifiche locali del simbolo richiedono un aggiornamento');
    await calculate(dialog);
    await expect(resultRegion(dialog)).toContainText('volume arrotondato è inferiore al minimo');
    await expect(preview).not.toContainText('PRIVATE_BACKEND_EXCEPTION');
    await expect(preview.locator('img')).toHaveCount(0);
    expect(state.writes).toEqual([]);
});

test('cTrader amounts retain large native strings and explain the six-decimal lot display', async ({ page }) => {
    const native = { unit: 'ctrader_cents', source: '9007199254740993', requested: '9007199254740991', rounded: '9007199254740990', minimum: '1', step: '10', maximum: '9223372036854775807' };
    await mockPreview(page, { accounts: [account(1, 'ctrader_demo'), account(2, 'ctrader_demo')], preview: () => ({ json: calculated({ source: 'ctrader', specifications_as_of: '2026-12-07T09:59:00Z', volume: { ...calculated().volume, requested: '0.123456', rounded: '0.123455', lots_truncated: true, native } }) }) });
    const dialog = await openRule(page);
    await expect(dialog.getByLabel('Simbolo follower EURUSD', { exact: true })).toHaveValue('EURUSD');

    await calculate(dialog);

    const result = resultRegion(dialog);
    await expect(result.getByLabel('Quantità native cTrader', { exact: true })).toContainText('9007199254740993');
    await expect(result.getByLabel('Quantità native cTrader', { exact: true })).toContainText('9223372036854775807');
    await expect(result).toContainText('mostrati per difetto a 6 decimali');
    await expect(result).toContainText('0,123455 lotti');
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});

test('positive native cTrader specifications below a micro-lot remain visible when all lot specifications floor to zero', async ({ page }) => {
    const native = { unit: 'ctrader_cents', source: '1', requested: '3', rounded: '3', minimum: '1', step: '1', maximum: '2' };
    await mockPreview(page, { accounts: [account(1, 'ctrader_demo'), account(2, 'ctrader_demo')], preview: () => ({ json: calculated({ source: 'ctrader', detail_code: 'above_maximum_volume', volume: { ...calculated().volume, requested: '0.000001', rounded: '0.000001', minimum: '0.000000', step: '0.000000', maximum: '0.000000', lots_truncated: true, native } }) }) });
    const dialog = await openRule(page);
    await expect(dialog.getByLabel('Simbolo follower EURUSD', { exact: true })).toHaveValue('EURUSD');
    await previewRegion(dialog).getByLabel('Volume campione master (lotti)', { exact: true }).fill('0.000001');

    await calculate(dialog);

    const result = resultRegion(dialog);
    await expect(result.getByText('0 lotti', { exact: true })).toHaveCount(3);
    await expect(result.getByLabel('Quantità native cTrader', { exact: true }).getByRole('definition')).toHaveText(['1', '3', '3', '1', '1', '2']);
    await expect(result).toContainText('mostrati per difetto a 6 decimali');
    await expect(result).toContainText('supera il massimo dello strumento');
});

test('a current preview request with an expired session clears the private drawer', async ({ page }) => {
    await mockPreview(page, { preview: () => ({ status: 401, json: { message: 'Sessione scaduta.' } }) });
    const dialog = await openRule(page);

    await previewRegion(dialog).getByRole('button', { name: 'Calcola anteprima', exact: true }).click();

    await expect(page.getByRole('heading', { name: 'Il tuo cockpit ti aspetta.', exact: true })).toBeVisible();
    await expect(dialog).toHaveCount(0);
});

test('session revocation prevents a late preview response from restoring the result', async ({ page }) => {
    await page.clock.install();
    let releaseOverview, releasePreview;
    await mockPreview(page, { overview: (state, count) => count === 2 ? new Promise(resolve => { releaseOverview = () => resolve({ status: 401, json: { message: 'Sessione revocata.' } }); }) : undefined,
        preview: () => new Promise(resolve => { releasePreview = () => resolve({ json: calculated() }); }) });
    await page.goto('/'); await expect(page.getByRole('heading', { name: 'Cockpit', exact: true })).toBeVisible(); await page.clock.runFor(7000);
    await expect.poll(() => typeof releaseOverview).toBe('function');
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click(); await page.getByRole('button', { name: 'Configura', exact: true }).click();
    await previewRegion(page.getByRole('dialog')).getByRole('button', { name: 'Calcola anteprima', exact: true }).click();
    await expect.poll(() => typeof releasePreview).toBe('function');

    releaseOverview(); await expect(page.getByRole('heading', { name: 'Il tuo cockpit ti aspetta.', exact: true })).toBeVisible();
    const response = page.waitForResponse('**/api/v1/rule-volume-preview'); releasePreview(); await (await response).finished();

    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.getByRole('region', { name: 'Risultato anteprima', exact: true })).toHaveCount(0);
});
