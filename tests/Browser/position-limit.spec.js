import { test, expect } from '@playwright/test';

const account = changes => ({ id: 2, config_version: 0, name: 'Follower demo', platform: 'mt5', broker: 'Demo', login: '200', mode: 'terminal_demo', status: 'active', max_order_micros: 1000000, max_exposure_micros: 5000000, ...changes });

async function mockAccounts(page, options = {}) {
    let accounts = options.accounts || [];
    const calls = [];
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), path = new URL(request.url()).pathname;
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Risk Tester', email: 'risk@example.test', email_verified_at: '2026-12-01T10:00:00Z' }, accounts, rules: [], positions: [], stats: {} } });
        if (path === '/api/v1/audit' || path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/accounts' || /^\/api\/v1\/accounts\/\d+$/.test(path)) {
            const body = request.postDataJSON(); calls.push({ method: request.method(), body });
            if (request.method() === 'POST') accounts.push(account({ ...body, id: 3, mode: 'paper' }));
            else accounts = accounts.map(item => item.id === Number(path.split('/').pop()) ? { ...item, ...body } : item);
            return route.fulfill({ status: request.method() === 'POST' ? 201 : 200, json: accounts.at(-1) });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request: ' + path } });
    });
    return calls;
}

async function openAccounts(page) {
    await page.goto('/');
    await page.getByRole('button', { name: 'Conti di trading', exact: true }).click();
}

test('a position cap round trips while ordinary updates preserve it and clearing sends explicit null', async ({ page }) => {
    const calls = await mockAccounts(page, { accounts: [account({ max_open_positions: 3 })] });
    await openAccounts(page);
    await page.getByRole('button', { name: 'Limiti', exact: true }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByLabel('Massimo posizioni contemporanee', { exact: true })).toHaveValue('3');
    await expect(dialog.getByText('Chiusure, riduzioni e SL/TP restano consentiti;', { exact: false })).toBeVisible();
    await dialog.getByLabel('Massimo per ordine (lotti)', { exact: true }).fill('0.5');
    await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click();
    await expect(dialog).not.toBeVisible();
    expect(calls[0]).toEqual({ method: 'PATCH', body: { max_order_micros: 500000, max_exposure_micros: 5000000, expected_version: 0 } });
    await page.getByRole('button', { name: 'Limiti', exact: true }).click();
    await dialog.getByLabel('Massimo posizioni contemporanee', { exact: true }).fill('200');
    await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click();
    await expect(dialog).not.toBeVisible();
    expect(calls[1].body.max_open_positions).toBe(200);
    await expect(page.getByRole('cell', { name: '200', exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Limiti', exact: true }).click();
    await dialog.getByLabel('Massimo posizioni contemporanee', { exact: true }).fill('');
    await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click();
    await expect(dialog).not.toBeVisible();
    expect(calls[2].body.max_open_positions).toBeNull();
});

test('legacy account creation omits the optional cap and an explicit cap uses an integer', async ({ page }) => {
    const calls = await mockAccounts(page);
    await page.goto('/');
    for (const [name, cap] of [['Paper legacy', ''], ['Paper limited', '2']]) {
        await page.getByRole('button', { name: 'Aggiungi conto', exact: true }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByLabel('Nome del conto', { exact: true }).fill(name);
        await dialog.getByLabel('Broker / server di riferimento', { exact: true }).fill('Paper');
        await dialog.getByLabel('Identificativo conto', { exact: true }).fill(name);
        await dialog.getByLabel('Massimo posizioni contemporanee', { exact: true }).fill(cap);
        await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click();
        await expect(dialog).not.toBeVisible();
    }
    expect(calls[0].body).not.toHaveProperty('max_open_positions');
    expect(calls[1].body.max_open_positions).toBe(2);
});

test('invalid caps cannot be saved and a malformed stored cap can be repaired explicitly', async ({ page }) => {
    const calls = await mockAccounts(page, { accounts: [account({ mode: 'ctrader_demo', platform: 'ctrader', max_open_positions: 0 })] });
    await openAccounts(page);
    await page.getByRole('button', { name: 'Limiti', exact: true }).click();
    const dialog = page.getByRole('dialog'), field = dialog.getByLabel('Massimo posizioni contemporanee', { exact: true }), save = dialog.getByRole('button', { name: 'Salva conto', exact: true });
    for (const value of ['0', '201', '1.5', '1e2', '-1', 'abc']) {
        await field.fill(value);
        await expect(save).toBeDisabled();
    }
    expect(calls).toEqual([]);
    await field.fill('');
    await save.click();
    await expect(dialog).not.toBeVisible();
    expect(calls[0].body.max_open_positions).toBeNull();
});
