import { test, expect } from '@playwright/test';

const account = changes => ({ id: 2, config_version: 7, name: 'Follower limitato', platform: 'mt5', mode: 'paper', broker: 'Demo', login: '200', status: 'active', max_order_micros: 1000000, max_exposure_micros: 5000000, max_open_positions: null, max_symbol_exposure_micros: 1250000, ...changes });

async function mockLimits(page, options = {}) {
    const state = { accounts: options.accounts || [account()], writes: [], reads: 0 };
    state.snapshot = () => structuredClone({ user: { id: 1, name: 'Risk Tester', email: 'risk@example.test', email_verified_at: '2026-12-01T10:00:00Z' }, accounts: state.accounts, rules: [], positions: [], stats: {} });
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), path = new URL(request.url()).pathname;
        if (path === '/api/v1/overview') {
            state.reads++;
            return route.fulfill(await options.overview?.(state, state.reads) || { json: state.snapshot() });
        }
        if (path === '/api/v1/audit' || path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/accounts' || /^\/api\/v1\/accounts\/\d+$/.test(path)) {
            const body = request.postDataJSON(); state.writes.push({ method: request.method(), body });
            const result = await options.write?.(state, body);
            if (result) return route.fulfill(result);
            const { expected_version, ...changes } = body;
            if (request.method() === 'POST') state.accounts.push(account({ id: 3 + state.accounts.length, config_version: 0, max_symbol_exposure_micros: null, ...changes }));
            else Object.assign(state.accounts[0], changes, { config_version: state.accounts[0].config_version + 1 });
            return route.fulfill({ json: state.accounts.at(-1), status: request.method() === 'POST' ? 201 : 200 });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request: ' + path } });
    });
    return state;
}

async function openLimits(page) {
    await page.goto('/');
    await page.getByRole('button', { name: 'Conti di trading', exact: true }).click();
    await page.getByRole('button', { name: 'Limiti', exact: true }).first().click();
    return page.getByRole('dialog');
}

test('per-symbol limits preserve unchanged values round trip exact decimals and clear with explicit null', async ({ page }) => {
    const state = await mockLimits(page);
    const dialog = await openLimits(page), field = dialog.getByLabel('Esposizione massima per simbolo (lotti)', { exact: true });
    await expect(field).toHaveValue('1.25');
    await expect(dialog.getByText('Si sommano i lotti lordi BUY e SELL', { exact: false })).toBeVisible();
    await dialog.getByLabel('Massimo per ordine (lotti)', { exact: true }).fill('0.5');

    await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click();

    await expect(dialog).not.toBeVisible();
    expect(state.writes[0].body).toEqual({ max_order_micros: 500000, max_exposure_micros: 5000000, expected_version: 7 });
    await page.getByRole('button', { name: 'Limiti', exact: true }).click();
    await field.fill('1,234567');
    await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click();
    await expect(dialog).not.toBeVisible();
    expect(state.writes[1].body.max_symbol_exposure_micros).toBe(1234567);
    await expect(page.getByRole('cell', { name: '1,234567 lotti', exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Limiti', exact: true }).click();
    await expect(field).toHaveValue('1.234567');
    await field.fill('');
    await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click();
    await expect(dialog).not.toBeVisible();
    expect(state.writes[2].body).toMatchObject({ max_symbol_exposure_micros: null, expected_version: 9 });
    await expect(page.getByRole('cell', { name: 'Nessun limite aggiuntivo', exact: true })).toBeVisible();
});

test('new accounts omit an empty optional limit and accept the exact maximum without changing total exposure', async ({ page }) => {
    const state = await mockLimits(page, { accounts: [] });
    await page.goto('/');
    for (const [name, value] of [['Paper senza limite', ''], ['Paper per simbolo', '1000,000000']]) {
        await page.getByRole('button', { name: 'Aggiungi conto', exact: true }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByLabel('Nome del conto', { exact: true }).fill(name);
        await dialog.getByLabel('Broker / server di riferimento', { exact: true }).fill('Demo');
        await dialog.getByLabel('Identificativo conto', { exact: true }).fill(name);
        await dialog.getByLabel('Esposizione massima per simbolo (lotti)', { exact: true }).fill(value);
        await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click();
        await expect(dialog).not.toBeVisible();
    }

    expect(state.writes[0].body).not.toHaveProperty('max_symbol_exposure_micros');
    expect(state.writes[1].body).toMatchObject({ max_symbol_exposure_micros: 1000000000, max_exposure_micros: 5000000 });
});

test('invalid decimal limits never round or save and malformed saved limits can be explicitly removed', async ({ page }) => {
    const state = await mockLimits(page, { accounts: [account({ max_symbol_exposure_micros: 0 })] });
    const dialog = await openLimits(page), field = dialog.getByLabel('Esposizione massima per simbolo (lotti)', { exact: true }), save = dialog.getByRole('button', { name: 'Salva conto', exact: true });
    for (const value of ['0', '0.009999', '1000.000001', '1000.0000001', '1.1234567', '1e2', '-1', 'abc']) {
        await field.fill(value);
        await expect(field).toHaveValue(value);
        await expect(save).toBeDisabled();
    }
    expect(state.writes).toEqual([]);
    await field.fill('0.010001');
    await expect(save).toBeEnabled();

    await field.fill('');
    await save.click();

    await expect(dialog).not.toBeVisible();
    expect(state.writes[0].body.max_symbol_exposure_micros).toBeNull();
});

test('polling cannot replace a limit baseline and a conflict retains the draft until explicit reload', async ({ page }) => {
    await page.clock.install();
    let releaseOverview;
    const state = await mockLimits(page, {
        overview: (state, count) => count === 2 ? new Promise(resolve => { releaseOverview = () => { Object.assign(state.accounts[0], { config_version: 8, max_symbol_exposure_micros: 750000 }); resolve({ json: state.snapshot() }); }; }) : undefined,
        write: state => state.writes.length === 1 ? { status: 409, json: { code: 'configuration_conflict', message: 'Impostazioni cambiate.' } } : undefined,
    });
    await page.goto('/'); await expect(page.getByRole('heading', { name: 'Cockpit', exact: true })).toBeVisible(); await page.clock.runFor(7000);
    await expect.poll(() => typeof releaseOverview).toBe('function');
    await page.getByRole('button', { name: 'Conti di trading', exact: true }).click(); await page.getByRole('button', { name: 'Limiti', exact: true }).click();
    const dialog = page.getByRole('dialog'), field = dialog.getByLabel('Esposizione massima per simbolo (lotti)', { exact: true });
    await field.fill('0.75');
    const response = page.waitForResponse('**/api/v1/overview'); releaseOverview(); await (await response).finished();

    await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click();

    expect(state.writes[0].body).toMatchObject({ expected_version: 7, max_symbol_exposure_micros: 750000 });
    await expect(field).toHaveValue('0.75');
    await expect(dialog.getByRole('button', { name: 'Salva conto', exact: true })).toBeDisabled();
    await dialog.getByRole('button', { name: 'Ricarica impostazioni', exact: true }).click();
    await expect(dialog.getByRole('button', { name: 'Salva conto', exact: true })).toBeEnabled();
    await dialog.getByLabel('Massimo per ordine (lotti)', { exact: true }).fill('0.5');
    await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click();
    await expect(dialog).not.toBeVisible();
    expect(state.writes[1].body).toEqual({ expected_version: 8, max_order_micros: 500000, max_exposure_micros: 5000000 });
});
