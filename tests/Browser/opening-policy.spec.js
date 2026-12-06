import { test, expect } from '@playwright/test';

const accounts = [{ id: 1, config_version: 0, name: 'Master', mode: 'paper', platform: 'paper', status: 'active' }, { id: 2, config_version: 0, name: 'Follower', mode: 'paper', platform: 'paper', status: 'active' }];
const existingRule = policy => ({ id: 11, config_version: 0, master_account_id: 1, follower_account_id: 2, multiplier_bps: 10000, symbols: ['EURUSD', 'GBPUSD'], enabled: true, ...(policy === undefined ? {} : { opening_policy: policy }) });
const weeklyPolicy = { sides: ['sell'], windows: [{ day: 1, start_minute: 480, end_minute: 720 }, { day: 7, start_minute: 0, end_minute: 1440 }] };

async function mockOpeningPolicy(page, options = {}) {
    let rules = options.rules || [], failSave = !!options.failSave;
    const calls = { saves: [] };
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), path = new URL(request.url()).pathname;
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Opening Tester', email: 'opening@example.test', email_verified_at: '2026-12-01T10:00:00Z' }, accounts, rules, positions: [], stats: {} } });
        if (path === '/api/v1/audit') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/executions') return route.fulfill({ json: { data: options.executions || [], next_cursor: null } });
        if (path === '/api/v1/rules' || /^\/api\/v1\/rules\/\d+$/.test(path)) {
            const body = request.postDataJSON(); calls.saves.push({ method: request.method(), body });
            if (failSave) { failSave = false; return route.fulfill({ status: 422, json: { message: 'Controlla i filtri di apertura prima di salvare.' } }); }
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

test('new unrestricted rules keep both directions and submit a null policy', async ({ page }) => {
    const calls = await mockOpeningPolicy(page);
    await openRule(page);
    await expect(page.getByLabel('Direzioni consentite', { exact: true })).toHaveValue('both');
    await expect(page.getByRole('checkbox', { name: 'Limita alle fasce settimanali UTC', exact: true })).not.toBeChecked();
    await expect(page.getByRole('region', { name: 'Filtri delle nuove aperture' })).toContainText('Chiusure e aggiornamenti SL/TP restano consentiti');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[0]).toEqual({ method: 'POST', body: { multiplier_bps: 10000, symbols: ['EURUSD', 'GBPUSD'], opening_policy: null, master_account_id: 1, follower_account_id: 2 } });
    await expect(page.getByText('BUY e SELL · tutti i giorni, senza limiti orari', { exact: true })).toBeVisible();
});

test('weekly windows round trip with UTC day numbers, sorted minutes and the complete final day', async ({ page }) => {
    const calls = await mockOpeningPolicy(page);
    await openRule(page);
    await page.getByLabel('Direzioni consentite', { exact: true }).selectOption('sell');
    await page.getByRole('checkbox', { name: 'Limita alle fasce settimanali UTC', exact: true }).check();
    await page.getByLabel('Giorno UTC fascia 1', { exact: true }).selectOption('7');
    await page.getByLabel('Inizio UTC fascia 1', { exact: true }).fill('00:00');
    await page.getByLabel('Fine UTC fascia 1', { exact: true }).fill('24:00');
    await page.getByRole('button', { name: 'Aggiungi fascia UTC', exact: true }).click();
    await page.getByLabel('Fine UTC fascia 2', { exact: true }).fill('12:00');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[0].body.opening_policy).toEqual(weeklyPolicy);
    await expect(page.getByText('Lunedì 08:00–12:00 UTC', { exact: true })).toBeVisible();
    await expect(page.getByText('Domenica 00:00–24:00 UTC', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Configura', exact: true }).click();
    await expect(page.getByLabel('Direzioni consentite', { exact: true })).toHaveValue('sell');
    await expect(page.getByLabel('Giorno UTC fascia 2', { exact: true })).toHaveValue('7');
    await expect(page.getByLabel('Fine UTC fascia 2', { exact: true })).toHaveValue('24:00');
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});

test('legacy updates and enabled toggles preserve policy while explicit removal submits null', async ({ page }) => {
    const calls = await mockOpeningPolicy(page, { rules: [existingRule(undefined)] });
    await openRule(page, true);
    await page.getByLabel('Moltiplicatore volume', { exact: true }).fill('2');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[0].body).toEqual({ multiplier_bps: 20000, symbols: ['EURUSD', 'GBPUSD'], expected_version: 0 });
    await page.getByRole('button', { name: 'ON', exact: true }).click();
    await expect(page.getByRole('button', { name: 'OFF', exact: true })).toBeVisible();
    expect(calls.saves[1].body).toEqual({ enabled: false, expected_version: 0 });
    await page.getByRole('button', { name: 'Configura', exact: true }).click();
    await page.getByLabel('Direzioni consentite', { exact: true }).selectOption('buy');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[2].body.opening_policy).toEqual({ sides: ['buy'], windows: null });
    await page.getByRole('button', { name: 'Configura', exact: true }).click();
    await page.getByLabel('Direzioni consentite', { exact: true }).selectOption('both');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[3].body.opening_policy).toBeNull();
});

test('invalid times, overlaps and empty schedules cannot be saved while adjacent windows are accepted', async ({ page }) => {
    const calls = await mockOpeningPolicy(page, { rules: [existingRule(weeklyPolicy)] });
    await openRule(page, true);
    const save = page.getByRole('button', { name: 'Salva impostazioni', exact: true });
    await page.getByLabel('Inizio UTC fascia 1', { exact: true }).fill('24:00');
    await expect(save).toBeDisabled();
    await expect(page.getByText('Usa orari UTC nel formato HH:MM.', { exact: false })).toBeVisible();
    await page.getByLabel('Inizio UTC fascia 1', { exact: true }).fill('12:00');
    await expect(save).toBeDisabled();
    await expect(page.getByText('L’inizio deve precedere la fine.', { exact: false })).toBeVisible();
    await page.getByLabel('Inizio UTC fascia 1', { exact: true }).fill('08:00');
    await page.getByRole('button', { name: 'Aggiungi fascia UTC', exact: true }).click();
    await expect(save).toBeDisabled();
    await expect(page.getByText('Le fasce dello stesso giorno non devono sovrapporsi.', { exact: false })).toBeVisible();
    await page.getByLabel('Inizio UTC fascia 3', { exact: true }).fill('12:00');
    await expect(save).toBeEnabled();
    await page.getByRole('button', { name: 'Rimuovi fascia 3', exact: true }).click();
    await page.getByRole('button', { name: 'Rimuovi fascia 2', exact: true }).click();
    await page.getByRole('button', { name: 'Rimuovi fascia 1', exact: true }).click();
    await expect(save).toBeDisabled();
    await expect(page.getByText('Aggiungi almeno una fascia oppure disattiva il limite orario.', { exact: true })).toBeVisible();
    expect(calls.saves).toHaveLength(0);
    await page.getByRole('checkbox', { name: 'Limita alle fasce settimanali UTC', exact: true }).uncheck();
    await save.click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[0].body.opening_policy).toEqual({ sides: ['sell'], windows: null });
});

test('a rejected save preserves the current filters until the user explicitly retries', async ({ page }) => {
    const calls = await mockOpeningPolicy(page, { rules: [existingRule(weeklyPolicy)], failSave: true });
    await openRule(page, true);
    await page.getByLabel('Direzioni consentite', { exact: true }).selectOption('buy');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).toBeVisible();
    await expect(page.getByRole('dialog').locator('form').getByRole('alert')).toHaveText('Controlla i filtri di apertura prima di salvare.');
    await expect(page.getByLabel('Fine UTC fascia 2', { exact: true })).toHaveValue('24:00');
    expect(calls.saves).toHaveLength(1);
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[1].body.opening_policy).toEqual({ ...weeklyPolicy, sides: ['buy'] });
});

test('a malformed stored policy requires an explicit reset before the configuration can be saved', async ({ page }) => {
    const calls = await mockOpeningPolicy(page, { rules: [existingRule({ sides: ['buy'], windows: [] })] });
    await openRule(page, true);
    await expect(page.getByRole('button', { name: 'Salva impostazioni', exact: true })).toBeDisabled();
    await expect(page.getByText('I filtri salvati non sono validi.', { exact: false })).toBeVisible();
    await page.getByRole('button', { name: 'Reimposta filtri aperture', exact: true }).click();
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[0].body.opening_policy).toBeNull();
});

test('an explicit reset writes SQL null even when the displayed policy is already unrestricted', async ({ page }) => {
    const calls = await mockOpeningPolicy(page, { rules: [existingRule(null)] });
    await openRule(page, true);
    await page.getByRole('button', { name: 'Reimposta filtri aperture', exact: true }).click();
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    expect(calls.saves[0].body).toHaveProperty('opening_policy', null);
});

test('the paper register explains direction, schedule and malformed-policy rejections', async ({ page }) => {
    const rows = ['direction_filtered', 'outside_trading_schedule', 'opening_policy_invalid'].map((reason, index) => ({ id: index + 1, created_at: '2026-12-05T10:00:00Z', status: 'rejected', reason, volume_micros: 0, event: { position_ref: 'position_' + index, kind: 'open', symbol: 'EURUSD', side: 'buy' }, rule: { follower_account_id: 2 } }));
    await mockOpeningPolicy(page, { executions: rows });
    await page.goto('/');
    await page.getByRole('button', { name: 'Registro operazioni', exact: true }).click();
    await expect(page.getByText('Direzione esclusa dalla regola', { exact: true })).toBeVisible();
    await expect(page.getByText('Apertura fuori dalle fasce UTC', { exact: true })).toBeVisible();
    await expect(page.getByText('Filtri delle aperture non validi: verifica la regola', { exact: true })).toBeVisible();
});
