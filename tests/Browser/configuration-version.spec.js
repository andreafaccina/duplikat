import { test, expect } from '@playwright/test';

const account = (id, version, changes = {}) => ({ id, config_version: version, name: id === 1 ? 'Master' : 'Follower', platform: 'paper', mode: 'paper', broker: 'Paper', login: String(id), status: 'active', max_order_micros: 1000000, max_exposure_micros: 5000000, max_open_positions: null, ...changes });
const rule = changes => ({ id: 11, config_version: 7, master_account_id: 1, follower_account_id: 2, multiplier_bps: 10000, fixed_volume_micros: null, symbols: ['EURUSD'], opening_policy: null, enabled: true, ...changes });

async function mockConfiguration(page, options = {}) {
    const state = { accounts: options.accounts || [account(1, 5), account(2, 3)], rules: options.rules || [rule()], overviews: 0, mutations: [] };
    state.snapshot = () => structuredClone({ user: { id: 1, name: 'Configuration Tester', email: 'configuration@example.test', email_verified_at: '2026-12-01T10:00:00Z' }, accounts: state.accounts, rules: state.rules, positions: [], stats: {} });
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), path = new URL(request.url()).pathname;
        if (path === '/api/v1/overview') {
            state.overviews++;
            const result = await options.overview?.(state, state.overviews);
            return route.fulfill(result || { json: state.snapshot() });
        }
        if (path === '/api/v1/executions' || path === '/api/v1/audit') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (/^\/api\/v1\/(accounts|rules)\/\d+$/.test(path) && request.method() === 'PATCH') {
            const body = request.postDataJSON(); state.mutations.push({ path, body });
            const result = await options.mutation?.(state, path, body);
            if (result) return route.fulfill(result);
            const rows = path.includes('/accounts/') ? state.accounts : state.rules, id = Number(path.split('/').pop());
            const item = rows.find(row => row.id === id), { expected_version, ...changes } = body;
            Object.assign(item, changes, { config_version: item.config_version + 1 });
            return route.fulfill({ json: item });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request: ' + path } });
    });
    return state;
}

async function openAccount(page, index = 0) {
    await page.goto('/');
    await page.getByRole('button', { name: 'Conti di trading', exact: true }).click();
    await page.getByRole('button', { name: 'Limiti', exact: true }).nth(index).click();
    return page.getByRole('dialog');
}

async function openRule(page) {
    await page.goto('/');
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Configura', exact: true }).click();
    return page.getByRole('dialog');
}

test('account conflicts preserve the draft and require an explicit reload before another save', async ({ page }) => {
    const state = await mockConfiguration(page, { mutation: (state, path) => {
        if (state.mutations.length !== 1) return;
        Object.assign(state.accounts[0], { config_version: 6, max_order_micros: 750000 });
        return { status: 409, json: { code: 'configuration_conflict', message: 'Impostazioni cambiate.' } };
    } });
    const dialog = await openAccount(page);
    await dialog.getByLabel('Massimo per ordine (lotti)', { exact: true }).fill('0.5');

    await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click();

    await expect(dialog.getByRole('status', { name: 'Impostazioni da verificare', exact: true })).toContainText('La bozza è conservata');
    await expect(dialog.getByLabel('Massimo per ordine (lotti)', { exact: true })).toHaveValue('0.5');
    await expect(dialog.getByRole('button', { name: 'Salva conto', exact: true })).toBeDisabled();
    expect(state.mutations[0].body.expected_version).toBe(5);
    expect(state.mutations).toHaveLength(1);
    await expect(dialog.getByText('Ricaricare sostituisce le modifiche della bozza', { exact: false })).toBeVisible();
    await dialog.getByRole('button', { name: 'Ricarica impostazioni', exact: true }).click();
    await expect(dialog.getByLabel('Massimo per ordine (lotti)', { exact: true })).toHaveValue('0.75');
    await expect(dialog.getByRole('button', { name: 'Salva conto', exact: true })).toBeEnabled();
    await dialog.getByLabel('Massimo per ordine (lotti)', { exact: true }).fill('0.6');
    await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click();
    await expect(dialog).not.toBeVisible();
    expect(state.mutations.map(item => item.body.expected_version)).toEqual([5, 6]);
});

test('a rule conflict preserves its sizing and filters while a failed reload keeps the draft blocked', async ({ page }) => {
    const state = await mockConfiguration(page, {
        mutation: state => {
            if (state.mutations.length !== 1) return;
            Object.assign(state.rules[0], { config_version: 8, multiplier_bps: 30000 });
            return { status: 409, json: { code: 'configuration_conflict', message: 'Impostazioni cambiate.' } };
        },
        overview: (state, count) => count === 2 ? { status: 503, json: { message: 'Temporary read failure.' } } : undefined,
    });
    const dialog = await openRule(page);
    await dialog.getByLabel('Moltiplicatore volume', { exact: true }).fill('2');
    await dialog.getByLabel('Direzioni consentite', { exact: true }).selectOption('sell');
    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(dialog.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeDisabled();

    await dialog.getByRole('button', { name: 'Ricarica impostazioni', exact: true }).click();

    await expect(dialog.getByText('Ricaricamento non riuscito.', { exact: false })).toBeVisible();
    await expect(dialog.getByLabel('Moltiplicatore volume', { exact: true })).toHaveValue('2');
    await expect(dialog.getByLabel('Direzioni consentite', { exact: true })).toHaveValue('sell');
    await expect(dialog.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeDisabled();
    expect(state.mutations).toHaveLength(1);
    await dialog.getByRole('button', { name: 'Ricarica impostazioni', exact: true }).click();
    await expect(dialog.getByLabel('Moltiplicatore volume', { exact: true })).toHaveValue('3');
    await expect(dialog.getByLabel('Direzioni consentite', { exact: true })).toHaveValue('both');
    await dialog.getByLabel('Moltiplicatore volume', { exact: true }).fill('4');
    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(dialog).not.toBeVisible();
    expect(state.mutations.map(item => item.body.expected_version)).toEqual([7, 8]);
});

test('a snapshot started before opening the drawer cannot silently advance the saved baseline', async ({ page }) => {
    await page.clock.install();
    let releaseOverview;
    const state = await mockConfiguration(page, { overview: (state, count) => count === 2 ? new Promise(resolve => {
        releaseOverview = () => { state.accounts[0].config_version = 6; resolve({ json: state.snapshot() }); };
    }) : undefined });
    await page.goto('/');
    await expect(page.getByRole('heading', { name: 'Cockpit', exact: true })).toBeVisible();
    await page.clock.runFor(7000);
    await expect.poll(() => typeof releaseOverview).toBe('function');
    await page.getByRole('button', { name: 'Conti di trading', exact: true }).click();
    await page.getByRole('button', { name: 'Limiti', exact: true }).first().click();
    const response = page.waitForResponse('**/api/v1/overview'); releaseOverview(); await (await response).finished();

    await page.getByRole('dialog').getByRole('button', { name: 'Salva conto', exact: true }).click();

    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(state.mutations[0].body.expected_version).toBe(5);
});

test('state toggles send their displayed versions and conflicts require an explicit fresh list instead of a retry', async ({ page }) => {
    await page.clock.install();
    const state = await mockConfiguration(page, { mutation: (state, path) => {
        if (state.mutations.length !== 1) return;
        Object.assign(state.accounts[0], { config_version: 6, status: 'paused' });
        return { status: 409, json: { code: 'configuration_conflict', message: 'Impostazioni cambiate.' } };
    } });
    await page.goto('/');
    await page.getByRole('button', { name: 'Conti di trading', exact: true }).click();
    await page.getByRole('button', { name: 'Sospendi conto', exact: true }).first().click();
    await expect(page.getByRole('alert')).toContainText('Aggiorna l’elenco');
    await page.clock.runFor(7000);
    await expect(page.getByRole('button', { name: 'Abilita conto', exact: true })).toBeDisabled();
    expect(state.mutations).toHaveLength(1);

    await page.getByRole('button', { name: 'Aggiorna elenco', exact: true }).click();
    await page.getByRole('button', { name: 'Abilita conto', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Sospendi conto', exact: true }).first()).toBeEnabled();
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'ON', exact: true }).click();

    await expect(page.getByRole('button', { name: 'OFF', exact: true })).toBeVisible();
    expect(state.mutations.map(item => item.body)).toEqual([
        { status: 'paused', expected_version: 5 }, { status: 'active', expected_version: 6 }, { enabled: false, expected_version: 7 },
    ]);
});

test('a late reload cannot reopen the old drawer or replace a newly selected accounts draft', async ({ page }) => {
    let releaseOverview;
    const state = await mockConfiguration(page, {
        mutation: () => ({ status: 409, json: { code: 'configuration_conflict', message: 'Impostazioni cambiate.' } }),
        overview: (state, count) => count === 2 ? new Promise(resolve => { releaseOverview = () => { state.accounts[0].max_order_micros = 750000; resolve({ json: state.snapshot() }); }; }) : undefined,
    });
    const dialog = await openAccount(page);
    await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click();
    await dialog.getByRole('button', { name: 'Ricarica impostazioni', exact: true }).click();
    await expect.poll(() => typeof releaseOverview).toBe('function');
    await dialog.getByRole('button', { name: 'Chiudi pannello', exact: true }).click();
    await page.getByRole('button', { name: 'Limiti', exact: true }).nth(1).click();
    await dialog.getByLabel('Massimo per ordine (lotti)', { exact: true }).fill('0.4');

    const response = page.waitForResponse('**/api/v1/overview'); releaseOverview(); await (await response).finished();

    await expect(dialog.getByLabel('Massimo per ordine (lotti)', { exact: true })).toHaveValue('0.4');
    await expect(dialog.getByRole('button', { name: 'Salva conto', exact: true })).toBeEnabled();
    expect(state.mutations).toHaveLength(1);
});

test('a revoked session prevents late saves from reporting success or restoring configuration data', async ({ page }) => {
    await page.clock.install();
    let releaseOverview, releaseSave;
    const state = await mockConfiguration(page, {
        overview: (state, count) => count === 2 ? new Promise(resolve => { releaseOverview = () => resolve({ status: 401, json: { message: 'Sessione revocata.', csrf_token: 'csrf_configuration_revoked' } }); }) : undefined,
        mutation: () => new Promise(resolve => { releaseSave = () => resolve({ json: account(1, 6) }); }),
    });
    await page.goto('/'); await expect(page.getByRole('heading', { name: 'Cockpit', exact: true })).toBeVisible(); await page.clock.runFor(7000);
    await expect.poll(() => typeof releaseOverview).toBe('function');
    await page.getByRole('button', { name: 'Conti di trading', exact: true }).click();
    await page.getByRole('button', { name: 'Limiti', exact: true }).first().click();
    await page.getByRole('dialog').getByRole('button', { name: 'Salva conto', exact: true }).click();
    await expect.poll(() => typeof releaseSave).toBe('function');
    releaseOverview(); await expect(page.getByRole('heading', { name: 'Il tuo cockpit ti aspetta.', exact: true })).toBeVisible();

    const response = page.waitForResponse('**/api/v1/accounts/1'); releaseSave(); await (await response).finished();

    await expect(page.getByRole('button', { name: 'Accedi al cockpit', exact: true })).toBeVisible();
    await expect(page.getByText('Limiti del conto salvati.', { exact: true })).toHaveCount(0);
    await expect(page.getByRole('dialog')).toHaveCount(0);
    expect(state.mutations).toHaveLength(1);
});

test('missing or malformed versions never fall back to legacy writes and exhausted versions show a final read-only message', async ({ page }) => {
    const state = await mockConfiguration(page, {
        accounts: [account(1, undefined), account(2, 3)],
        overview: (state, count) => { if (count === 2) state.accounts[0].config_version = '5'; if (count === 3) state.accounts[0].config_version = 4294967295; },
        mutation: () => ({ status: 409, json: { code: 'configuration_version_exhausted', message: 'Richiedi una verifica.' } }),
    });
    const dialog = await openAccount(page);
    await expect(dialog.getByRole('button', { name: 'Salva conto', exact: true })).toBeDisabled();
    await dialog.getByRole('button', { name: 'Ricarica impostazioni', exact: true }).click();
    await expect(dialog.getByRole('button', { name: 'Ricarica impostazioni', exact: true })).toBeEnabled();
    await expect(dialog.getByRole('button', { name: 'Salva conto', exact: true })).toBeDisabled();
    expect(state.mutations).toHaveLength(0);
    await dialog.getByRole('button', { name: 'Ricarica impostazioni', exact: true }).click();
    await expect(dialog.getByRole('button', { name: 'Salva conto', exact: true })).toBeEnabled();

    await dialog.getByRole('button', { name: 'Salva conto', exact: true }).click();

    await expect(dialog.getByText('Queste impostazioni richiedono una verifica dell’amministrazione prima di altre modifiche.', { exact: true })).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Salva conto', exact: true })).toBeDisabled();
    await expect(dialog.getByRole('button', { name: 'Ricarica impostazioni', exact: true })).toHaveCount(0);
    expect(state.mutations[0].body.expected_version).toBe(4294967295);
});
