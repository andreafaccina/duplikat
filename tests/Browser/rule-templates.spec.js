import { test, expect } from '@playwright/test';

const account = (id, mode = 'paper') => ({ id, config_version: 0, name: id % 2 ? `Master ${id}` : `Follower ${id}`, platform: mode === 'paper' ? 'paper' : 'mt5', mode, broker: 'Demo', login: String(id), status: 'active', max_order_micros: 1000000, max_exposure_micros: 5000000 });
const copyRule = changes => ({ id: 11, config_version: 7, master_account_id: 1, follower_account_id: 2, multiplier_bps: 20000, fixed_volume_micros: null, symbols: ['EURUSD', 'GBPUSD'], opening_policy: null, enabled: true, ...changes });
const template = changes => ({ id: 21, name: 'EURUSD mattina', multiplier_bps: 5000, fixed_volume_micros: null, symbols: ['EURUSD'], opening_policy: null, created_at: '2026-12-06T10:00:00Z', ...changes });
const weeklyPolicy = { sides: ['sell'], windows: [{ day: 1, start_minute: 480, end_minute: 1440 }] };
const aliases = { EURUSD: { master: 'EURUSD.m', follower: 'EURUSD.a' } };
const mappingOptions = { supported: true, mapping_locked: false, symbols: ['EURUSD', 'GBPUSD'].map(canonical => ({ canonical, ...Object.fromEntries(['master', 'follower'].map(side => [`${side}_symbols`, [{ name: aliases[canonical]?.[side] || canonical, base_currency: canonical.slice(0, 3), quote_currency: 'USD', contract_size: '100000', digits: 5 }]])) })) };

async function mockTemplates(page, options = {}) {
    const state = { accounts: options.accounts || [account(1), account(2), account(3), account(4)], rules: options.rules || [], templates: options.templates || [], reads: 0, overviews: 0, posts: [], deletes: [], writes: [] };
    state.snapshot = () => structuredClone({ user: { id: 1, name: 'Template Tester', email: 'templates@example.test', email_verified_at: '2026-12-01T10:00:00Z' }, accounts: state.accounts, rules: state.rules, positions: [], stats: {} });
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), path = new URL(request.url()).pathname;
        if (path === '/api/v1/overview') {
            state.overviews++;
            return route.fulfill(await options.overview?.(state, state.overviews) || { json: state.snapshot() });
        }
        if (path === '/api/v1/audit' || path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/symbol-mappings') return route.fulfill({ json: mappingOptions });
        if (path === '/api/v1/rule-templates' && request.method() === 'GET') {
            state.reads++;
            return route.fulfill(await options.read?.(state, state.reads) || { json: { data: structuredClone(state.templates), limit: 20 } });
        }
        if (path === '/api/v1/rule-templates' && request.method() === 'POST') {
            const body = request.postDataJSON(); state.posts.push(body);
            const result = await options.post?.(state, body);
            if (result) return route.fulfill(result);
            const found = state.templates.find(item => item.name === body.name);
            const item = found || template({ id: 21 + state.templates.length, ...body });
            if (!found) state.templates.push(item);
            return route.fulfill({ status: found ? 200 : 201, json: { template: item, replayed: !!found } });
        }
        if (/^\/api\/v1\/rule-templates\/\d+$/.test(path) && request.method() === 'DELETE') {
            const id = Number(path.split('/').pop()); state.deletes.push(id);
            const result = await options.remove?.(state, id);
            if (result) return route.fulfill(result);
            state.templates = state.templates.filter(item => item.id !== id);
            return route.fulfill({ status: 204 });
        }
        if (path === '/api/v1/rules' || /^\/api\/v1\/rules\/\d+$/.test(path)) {
            const body = request.postDataJSON(); state.writes.push({ method: request.method(), body });
            const result = await options.write?.(state, body);
            if (result) return route.fulfill(result);
            const { expected_version, ...changes } = body;
            if (request.method() === 'POST') state.rules.push(copyRule({ ...changes, config_version: 0 }));
            else Object.assign(state.rules.find(item => item.id === Number(path.split('/').pop())), changes);
            return route.fulfill({ json: state.rules.at(-1), status: request.method() === 'POST' ? 201 : 200 });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request: ' + path } });
    });
    return state;
}

async function openRule(page, edit = false, index = 0) {
    await page.goto('/');
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: edit ? 'Configura' : 'Nuova regola', exact: true }).nth(index).click();
    return page.getByRole('dialog');
}

async function openTemplates(dialog) {
    await dialog.getByRole('button', { name: 'Mostra modelli', exact: true }).click();
    return dialog.getByRole('region', { name: 'Modelli personali', exact: true });
}

test('models load on demand and save replay and delete only portable settings without selecting accounts', async ({ page }) => {
    await page.clock.install();
    const state = await mockTemplates(page);
    const dialog = await openRule(page);
    expect(state.reads).toBe(0);
    const models = await openTemplates(dialog);
    await expect(models.getByText('Non hai ancora modelli.', { exact: false })).toBeVisible();
    await dialog.getByLabel('Dimensionamento volume', { exact: true }).selectOption('fixed');
    await dialog.getByLabel('Lotto fisso follower', { exact: true }).fill('0,123456');
    await dialog.getByRole('checkbox', { name: 'GBPUSD', exact: true }).uncheck();
    await dialog.getByLabel('Direzioni consentite', { exact: true }).selectOption('sell');
    await dialog.getByRole('checkbox', { name: 'Limita alle fasce settimanali UTC', exact: true }).check();
    await dialog.getByLabel('Fine UTC fascia 1', { exact: true }).fill('24:00');
    await models.getByLabel('Nome del modello', { exact: true }).fill('  EURUSD pomeriggio  ');

    await models.getByRole('button', { name: 'Salva come modello', exact: true }).click();

    await expect(models.getByText('Modello salvato.', { exact: false })).toBeVisible();
    expect(state.posts).toEqual([{ name: 'EURUSD pomeriggio', multiplier_bps: 10000, fixed_volume_micros: 123456, symbols: ['EURUSD'], opening_policy: weeklyPolicy }]);
    await expect(dialog.getByLabel('Conto master', { exact: true })).toHaveValue('');
    await expect(dialog.getByLabel('Conto follower', { exact: true })).toHaveValue('');
    await models.getByRole('button', { name: 'Salva come modello', exact: true }).click();
    await expect(models.getByText('Questo modello era già salvato.', { exact: false })).toBeVisible();
    expect(state.templates).toHaveLength(1);
    await page.clock.runFor(21000);
    expect(state.reads).toBe(1);

    await models.getByRole('button', { name: 'Elimina modello', exact: true }).click();

    await expect(models.getByText('Modello eliminato.', { exact: false })).toBeVisible();
    await expect(dialog.getByLabel('Lotto fisso follower', { exact: true })).toHaveValue('0,123456');
    await expect(dialog.getByLabel('Direzioni consentite', { exact: true })).toHaveValue('sell');
    expect(state.writes).toEqual([]);
    expect(state.deletes).toEqual([21]);
});

test('explicit application resets fixed size and opening filters while preserving account mapping activation and the saved version', async ({ page }) => {
    const state = await mockTemplates(page, { accounts: [account(1, 'terminal_demo'), account(2, 'terminal_demo')], rules: [copyRule({ fixed_volume_micros: 250000, opening_policy: weeklyPolicy, enabled: false, symbol_mappings: aliases })], templates: [template({ symbols: ['EURUSD', 'GBPUSD'] })] });
    const dialog = await openRule(page, true), models = await openTemplates(dialog);
    await models.getByLabel('Modello da usare', { exact: true }).selectOption('21');
    await expect(models.getByLabel('Riepilogo modello', { exact: true })).toContainText('× 0.5000');
    await expect(dialog.getByLabel('Dimensionamento volume', { exact: true })).toHaveValue('fixed');
    await expect(dialog.getByLabel('Simbolo follower EURUSD', { exact: true })).toHaveValue('EURUSD.a');
    expect(state.writes).toEqual([]);

    await models.getByRole('button', { name: 'Applica alla bozza', exact: true }).click();

    await expect(dialog.getByLabel('Moltiplicatore volume', { exact: true })).toHaveValue('0.5');
    await expect(dialog.getByLabel('Direzioni consentite', { exact: true })).toHaveValue('both');
    await expect(dialog.getByRole('checkbox', { name: 'Limita alle fasce settimanali UTC', exact: true })).not.toBeChecked();
    await expect(dialog.getByLabel('Simbolo master EURUSD', { exact: true })).toHaveValue('EURUSD.m');
    await expect(dialog.getByLabel('Simbolo follower EURUSD', { exact: true })).toHaveValue('EURUSD.a');
    expect(state.writes).toEqual([]);
    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(dialog).not.toBeVisible();
    expect(state.writes).toEqual([{ method: 'PATCH', body: { multiplier_bps: 5000, fixed_volume_micros: null, symbols: ['EURUSD', 'GBPUSD'], opening_policy: null, symbol_mappings: aliases, expected_version: 7 } }]);
    expect(state.rules[0]).toMatchObject({ master_account_id: 1, follower_account_id: 2, enabled: false });
});

test('applying a fixed model changes only the draft until the existing rule is explicitly saved', async ({ page }) => {
    const state = await mockTemplates(page, { rules: [copyRule()], templates: [template({ fixed_volume_micros: 123456, opening_policy: weeklyPolicy })] });
    const dialog = await openRule(page, true), models = await openTemplates(dialog);
    await models.getByLabel('Modello da usare', { exact: true }).selectOption('21');

    await models.getByRole('button', { name: 'Applica alla bozza', exact: true }).click();

    await expect(dialog.getByLabel('Lotto fisso follower', { exact: true })).toHaveValue('0.123456');
    await expect(dialog.getByLabel('Fine UTC fascia 1', { exact: true })).toHaveValue('24:00');
    expect(state.writes).toEqual([]);
    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(dialog).not.toBeVisible();
    expect(state.writes[0].body).toEqual({ multiplier_bps: 5000, fixed_volume_micros: 123456, symbols: ['EURUSD'], opening_policy: weeklyPolicy, expected_version: 7 });
});

test('portable validation and malformed models cannot bypass the allowed fields and model names render as text', async ({ page }) => {
    const dangerousName = '<img src=x onerror=alert(1)>';
    const state = await mockTemplates(page, { read: (state, count) => ({ json: { data: [count === 1 ? template({ master_account_id: 999, enabled: true }) : count === 2 ? template({ fixed_volume_micros: '123456' }) : template({ name: dangerousName })], limit: 20 } }) });
    const dialog = await openRule(page), models = await openTemplates(dialog);
    await expect(models.getByRole('alert')).toContainText('Impossibile caricare i modelli');
    await expect(models.getByRole('button', { name: 'Applica alla bozza', exact: true })).toBeDisabled();
    await models.getByLabel('Nome del modello', { exact: true }).fill('Nuovo modello');
    await dialog.getByLabel('Moltiplicatore volume', { exact: true }).fill('0.00015');
    await expect(models.getByRole('button', { name: 'Salva come modello', exact: true })).toBeDisabled();
    await dialog.getByLabel('Moltiplicatore volume', { exact: true }).fill('1');
    await dialog.getByRole('checkbox', { name: 'EURUSD', exact: true }).uncheck();
    await dialog.getByRole('checkbox', { name: 'GBPUSD', exact: true }).uncheck();
    await expect(models.getByRole('button', { name: 'Salva come modello', exact: true })).toBeDisabled();
    expect(state.posts).toEqual([]);

    await models.getByRole('button', { name: 'Aggiorna modelli', exact: true }).click();
    await expect.poll(() => state.reads).toBe(2);
    await expect(models.getByRole('alert')).toContainText('Impossibile caricare i modelli');
    await expect(models.getByRole('button', { name: 'Applica alla bozza', exact: true })).toBeDisabled();
    await models.getByRole('button', { name: 'Aggiorna modelli', exact: true }).click();
    await models.getByLabel('Modello da usare', { exact: true }).selectOption('21');

    await expect(models.getByLabel('Riepilogo modello', { exact: true })).toContainText(dangerousName);
    await expect(models.locator('img')).toHaveCount(0);
    await models.getByRole('button', { name: 'Applica alla bozza', exact: true }).click();
    await expect(dialog.getByRole('checkbox', { name: 'EURUSD', exact: true })).toBeChecked();
    expect(state.writes).toEqual([]);
});

test('a current model request with an expired session clears the private drawer', async ({ page }) => {
    const state = await mockTemplates(page, { rules: [copyRule()], post: () => ({ status: 401, json: { message: 'Sessione scaduta.', csrf_token: 'csrf_template_revoked' } }) });
    const dialog = await openRule(page, true), models = await openTemplates(dialog);
    await models.getByLabel('Nome del modello', { exact: true }).fill('Modello privato');

    await models.getByRole('button', { name: 'Salva come modello', exact: true }).click();

    await expect(page.getByRole('heading', { name: 'Il tuo cockpit ti aspetta.', exact: true })).toBeVisible();
    await expect(dialog).toHaveCount(0);
    await expect(page.getByText('Modello privato', { exact: true })).toHaveCount(0);
    expect(state.posts).toHaveLength(1);
    expect(state.writes).toEqual([]);
});

test('an unavailable model catalog remains local and does not block the original rule form', async ({ page }) => {
    const state = await mockTemplates(page, { rules: [copyRule()], read: () => ({ status: 404, json: { message: 'Not available.' } }) });
    const dialog = await openRule(page, true), models = await openTemplates(dialog);
    await expect(models.getByRole('alert')).toContainText('puoi riprovare o continuare con la regola');
    await dialog.getByLabel('Moltiplicatore volume', { exact: true }).fill('1.5');

    await dialog.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();

    await expect(dialog).not.toBeVisible();
    expect(state.writes[0].body).toEqual({ multiplier_bps: 15000, symbols: ['EURUSD', 'GBPUSD'], expected_version: 7 });
    expect(state.posts).toEqual([]);
});

test('failed save and delete preserve the draft and require an explicit retry', async ({ page }) => {
    const state = await mockTemplates(page, {
        post: (state, body) => state.posts.length === 1 ? { status: 503, json: { message: 'Temporary failure.' } } : { json: { template: template({ ...body }), replayed: true } },
        remove: state => state.deletes.length === 1 ? { status: 503, json: { message: 'Temporary failure.' } } : undefined,
    });
    const dialog = await openRule(page), models = await openTemplates(dialog);
    await dialog.getByLabel('Moltiplicatore volume', { exact: true }).fill('3');
    await models.getByLabel('Nome del modello', { exact: true }).fill('Tre volte');

    await models.getByRole('button', { name: 'Salva come modello', exact: true }).click();

    await expect(models.getByRole('alert')).toContainText('Impossibile salvare il modello');
    await expect(models.getByLabel('Nome del modello', { exact: true })).toHaveValue('Tre volte');
    expect(state.posts).toHaveLength(1);
    await models.getByRole('button', { name: 'Salva come modello', exact: true }).click();
    await expect(models.getByText('Questo modello era già salvato.', { exact: false })).toBeVisible();
    expect(state.posts[1]).toEqual(state.posts[0]);
    await models.getByRole('button', { name: 'Elimina modello', exact: true }).click();
    await expect(models.getByRole('alert')).toContainText('Impossibile eliminare il modello');
    await expect(models.getByLabel('Modello da usare', { exact: true })).toHaveValue('21');
    expect(state.deletes).toEqual([21]);
    await models.getByRole('button', { name: 'Elimina modello', exact: true }).click();
    await expect(models.getByText('Modello eliminato.', { exact: false })).toBeVisible();
    await expect(dialog.getByLabel('Moltiplicatore volume', { exact: true })).toHaveValue('3');
    expect(state.deletes).toEqual([21, 21]);
    expect(state.writes).toEqual([]);
});

test('a late catalog response cannot replace models or a draft in a newer rule drawer', async ({ page }) => {
    let releaseRead;
    await mockTemplates(page, { rules: [copyRule(), copyRule({ id: 12, master_account_id: 3, follower_account_id: 4, multiplier_bps: 30000 })], read: (state, count) => count === 1 ? new Promise(resolve => { releaseRead = () => resolve({ json: { data: [template({ name: 'Vecchio catalogo' })], limit: 20 } }); }) : { json: { data: [template({ id: 22, name: 'Catalogo corrente' })], limit: 20 } } });
    const dialog = await openRule(page, true); await openTemplates(dialog);
    await expect.poll(() => typeof releaseRead).toBe('function');
    await dialog.getByRole('button', { name: 'Chiudi pannello', exact: true }).click();
    await page.getByRole('button', { name: 'Configura', exact: true }).nth(1).click();
    const models = await openTemplates(dialog);
    await expect(models.getByRole('option', { name: 'Catalogo corrente', exact: true })).toHaveCount(1);
    await dialog.getByLabel('Moltiplicatore volume', { exact: true }).fill('4');

    const response = page.waitForResponse('**/api/v1/rule-templates'); releaseRead(); await (await response).finished();

    await expect(models.getByRole('option', { name: 'Vecchio catalogo', exact: true })).toHaveCount(0);
    await expect(models.getByRole('option', { name: 'Catalogo corrente', exact: true })).toHaveCount(1);
    await expect(dialog.getByLabel('Moltiplicatore volume', { exact: true })).toHaveValue('4');
});

test('a late model save cannot add data or a success notice to another rule drawer', async ({ page }) => {
    let releasePost;
    const state = await mockTemplates(page, { rules: [copyRule(), copyRule({ id: 12, master_account_id: 3, follower_account_id: 4 })], post: (state, body) => new Promise(resolve => { releasePost = () => resolve({ status: 201, json: { template: template({ ...body }), replayed: false } }); }) });
    const dialog = await openRule(page, true), models = await openTemplates(dialog);
    await models.getByLabel('Nome del modello', { exact: true }).fill('Vecchia bozza');
    await models.getByLabel('Nome del modello', { exact: true }).press('Enter');
    await expect.poll(() => typeof releasePost).toBe('function');
    expect(state.writes).toEqual([]);
    await dialog.getByRole('button', { name: 'Chiudi pannello', exact: true }).click();
    await page.getByRole('button', { name: 'Configura', exact: true }).nth(1).click();
    await openTemplates(dialog);

    const response = page.waitForResponse('**/api/v1/rule-templates'); releasePost(); await (await response).finished();

    await expect(models.getByRole('option', { name: 'Vecchia bozza', exact: true })).toHaveCount(0);
    await expect(models.getByText('Modello salvato.', { exact: false })).toHaveCount(0);
    await expect(models.getByLabel('Nome del modello', { exact: true })).toHaveValue('');
});

test('session revocation clears models and ignores the private data returned by a late model save', async ({ page }) => {
    await page.clock.install();
    let releaseOverview, releasePost;
    await mockTemplates(page, {
        overview: (state, count) => count === 2 ? new Promise(resolve => { releaseOverview = () => resolve({ status: 401, json: { message: 'Sessione revocata.' } }); }) : undefined,
        post: (state, body) => new Promise(resolve => { releasePost = () => resolve({ status: 201, json: { template: template({ ...body }), replayed: false } }); }),
    });
    await page.goto('/'); await expect(page.getByRole('heading', { name: 'Cockpit', exact: true })).toBeVisible(); await page.clock.runFor(7000);
    await expect.poll(() => typeof releaseOverview).toBe('function');
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Nuova regola', exact: true }).first().click();
    const dialog = page.getByRole('dialog'), models = await openTemplates(dialog);
    await models.getByLabel('Nome del modello', { exact: true }).fill('Modello privato');
    await models.getByRole('button', { name: 'Salva come modello', exact: true }).click();
    await expect.poll(() => typeof releasePost).toBe('function');

    releaseOverview(); await expect(page.getByRole('heading', { name: 'Il tuo cockpit ti aspetta.', exact: true })).toBeVisible();
    const response = page.waitForResponse('**/api/v1/rule-templates'); releasePost(); await (await response).finished();

    await expect(dialog).toHaveCount(0);
    await expect(page.getByText('Modello privato', { exact: true })).toHaveCount(0);
    await expect(page.getByText('Modello salvato.', { exact: false })).toHaveCount(0);
});
