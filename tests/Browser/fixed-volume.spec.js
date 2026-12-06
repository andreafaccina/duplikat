import { test, expect } from '@playwright/test';

const accounts = [{ id: 1, config_version: 0, name: 'Master', mode: 'paper', platform: 'paper', status: 'active' }, { id: 2, config_version: 0, name: 'Follower', mode: 'paper', platform: 'paper', status: 'active' }];
const existingRule = changes => ({ id: 11, config_version: 0, master_account_id: 1, follower_account_id: 2, multiplier_bps: 25000, symbols: ['EURUSD', 'GBPUSD'], enabled: true, opening_policy: { sides: ['sell'], windows: null }, ...changes });

async function mockSizing(page, options = {}) {
    let rules = options.rules || [], failSave = !!options.failSave;
    const calls = { saves: [] };
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), path = new URL(request.url()).pathname;
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Sizing Tester', email: 'sizing@example.test', email_verified_at: '2026-12-01T10:00:00Z' }, accounts, rules, positions: [], stats: {} } });
        if (path === '/api/v1/audit' || path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/rules' || /^\/api\/v1\/rules\/\d+$/.test(path)) {
            const body = request.postDataJSON(); calls.saves.push({ method: request.method(), body });
            if (failSave) { failSave = false; return route.fulfill({ status: 422, json: { errors: { fixed_volume_micros: ['Controlla il lotto fisso prima di salvare.'] } } }); }
            if (request.method() === 'POST') rules = [...rules, { id: 11, config_version: 0, enabled: true, ...body }];
            else rules = rules.map(rule => rule.id === Number(path.split('/').pop()) ? { ...rule, ...body } : rule);
            return route.fulfill({ status: request.method() === 'POST' ? 201 : 200, json: rules.at(-1) });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request: ' + path } });
    });
    return calls;
}

async function openRule(page, edit = false) {
    await page.goto('/');
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: edit ? 'Configura' : 'Nuova regola', exact: true }).first().click();
    if (!edit) {
        await page.getByLabel('Conto master', { exact: true }).selectOption('1');
        await page.getByLabel('Conto follower', { exact: true }).selectOption('2');
    }
}

test('a fixed lot uses exact micro-lot integers and round trips without altering the multiplier', async ({ page }) => {
    const calls = await mockSizing(page);
    await openRule(page);
    await page.getByLabel('Dimensionamento volume', { exact: true }).selectOption('fixed');
    await expect(page.getByLabel('Moltiplicatore volume', { exact: true })).toHaveCount(0);
    await page.getByLabel('Lotto fisso follower', { exact: true }).fill('0,123456');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[0].body).toEqual({ multiplier_bps: 10000, fixed_volume_micros: 123456, symbols: ['EURUSD', 'GBPUSD'], opening_policy: null, master_account_id: 1, follower_account_id: 2 });
    await expect(page.getByText('Lotto fisso 0,123456', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Configura', exact: true }).click();
    await expect(page.getByLabel('Dimensionamento volume', { exact: true })).toHaveValue('fixed');
    await expect(page.getByLabel('Lotto fisso follower', { exact: true })).toHaveValue('0.123456');
    await page.getByLabel('Lotto fisso follower', { exact: true }).fill('0.000001');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[1].body.fixed_volume_micros).toBe(1);
    await expect(page.getByText('Lotto fisso 0,000001', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Cockpit', exact: true }).click();
    await expect(page.getByText('Abilitata · Lotto fisso 0,000001', { exact: true })).toBeVisible();
});

test('legacy updates preserve sizing and changing a fixed rule back to multiplier sends explicit null', async ({ page }) => {
    const calls = await mockSizing(page, { rules: [existingRule({ fixed_volume_micros: 100000 })] });
    await openRule(page, true);
    await expect(page.getByLabel('Lotto fisso follower', { exact: true })).toHaveValue('0.1');
    await expect(page.getByText('Chiusure e riduzioni delle posizioni esistenti usano i volumi originali della copia.', { exact: false })).toBeVisible();
    await page.getByLabel('Direzioni consentite', { exact: true }).selectOption('buy');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[0].body).toEqual({ multiplier_bps: 25000, symbols: ['EURUSD', 'GBPUSD'], opening_policy: { sides: ['buy'], windows: null }, expected_version: 0 });
    await page.getByRole('button', { name: 'ON', exact: true }).click();
    await expect(page.getByRole('button', { name: 'OFF', exact: true })).toBeVisible();
    expect(calls.saves[1].body).toEqual({ enabled: false, expected_version: 0 });
    await page.getByRole('button', { name: 'Configura', exact: true }).click();
    await page.getByLabel('Dimensionamento volume', { exact: true }).selectOption('multiplier');
    await expect(page.getByLabel('Moltiplicatore volume', { exact: true })).toHaveValue('2.5');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[2].body).toEqual({ multiplier_bps: 25000, symbols: ['EURUSD', 'GBPUSD'], fixed_volume_micros: null, expected_version: 0 });
    await expect(page.getByText('× 2.5000', { exact: true })).toBeVisible();
});

test('invalid precision, zero, negative and oversized fixed lots cannot be submitted', async ({ page }) => {
    const calls = await mockSizing(page);
    await openRule(page);
    await page.getByLabel('Dimensionamento volume', { exact: true }).selectOption('fixed');
    const input = page.getByLabel('Lotto fisso follower', { exact: true }), save = page.getByRole('button', { name: 'Salva impostazioni', exact: true });
    for (const value of ['0', '-0.1', '0.0000001', '100.000001', '1e-3']) {
        await input.fill(value); await expect(save).toBeDisabled();
    }
    expect(calls.saves).toHaveLength(0);
    await input.fill('100'); await save.click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[0].body.fixed_volume_micros).toBe(100000000);
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});

test('a malformed fixed configuration needs an explicit repair and a rejected save preserves its draft', async ({ page }) => {
    const calls = await mockSizing(page, { rules: [existingRule({ fixed_volume_micros: 0 })], failSave: true });
    await openRule(page, true);
    await expect(page.getByLabel('Lotto fisso follower', { exact: true })).toHaveValue('');
    await expect(page.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeDisabled();
    await page.getByLabel('Lotto fisso follower', { exact: true }).fill('0.25');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog').locator('form').getByRole('alert')).toHaveText('Controlla il lotto fisso prima di salvare.');
    await expect(page.getByLabel('Lotto fisso follower', { exact: true })).toHaveValue('0.25');
    expect(calls.saves).toHaveLength(1);
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[1].body.fixed_volume_micros).toBe(250000);
});
