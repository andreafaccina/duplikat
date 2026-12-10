import { test, expect } from '@playwright/test';

const defaultActions = { email_verified: 'security', two_factor: 'security', connection: 'monitoring', account_pair: 'accounts', enabled_rule: 'rules', copying_enabled: 'cockpit', first_copy: 'activity' };

function snapshot(source = 'paper', changes = {}) {
    const keys = ['email_verified', 'two_factor', ...(source === 'paper' ? [] : ['connection']), 'account_pair', 'enabled_rule', 'copying_enabled', 'first_copy'];
    const steps = keys.map(key => ({ key, status: key === 'two_factor' ? 'pending' : 'complete', required: !['two_factor', ...(source === 'paper' ? ['email_verified'] : [])].includes(key), action: defaultActions[key], ...(key === 'two_factor' ? { detail_code: 'two_factor_recommended' } : {}) }));
    return { generated_at: '2026-12-06T10:00:00Z', source, progress: { completed: source === 'paper' ? 4 : 6, total: source === 'paper' ? 4 : 6, state: 'configured' }, steps, ...changes };
}

async function mockGuide(page, handler) {
    const calls = { guides: [], methods: [], security: 0, monitoring: 0 };
    await page.route('**/api/v1/**', async route => {
        const request = route.request(), url = new URL(request.url()), path = url.pathname;
        calls.methods.push(request.method());
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Guide Tester', email: 'guide@example.test', email_verified_at: '2026-12-01T10:00:00Z', copy_paused: false }, accounts: [], rules: [], positions: [], stats: {} } });
        if (path === '/api/v1/executions' || path === '/api/v1/audit') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/setup-guide') {
            calls.guides.push(url.searchParams.get('source'));
            return handler(route, url.searchParams.get('source'), calls);
        }
        if (path === '/api/v1/security') { calls.security++; return route.fulfill({ json: { email_verified: true, two_factor_enabled: false, recovery_codes_remaining: 0 } }); }
        if (path === '/api/v1/monitoring') { calls.monitoring++; return route.fulfill({ json: { generated_at: '2026-12-06T10:00:00Z', summary: { status: 'idle' }, thresholds: {}, issues: [], connections: [], latency: {}, ctrader_latency: {} } }); }
        if (path === '/api/v1/terminals') return route.fulfill({ json: { configured: true, links: [], copies: [], commands: [] } });
        if (path === '/api/v1/ctrader/status') return route.fulfill({ json: { configured: false, connection: null, accounts: [], copies: [], commands: [] } });
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request: ' + path } });
    });
    return calls;
}

async function openGuide(page) {
    await page.goto('/');
    await expect(page.getByRole('heading', { name: 'Cockpit', exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Guida iniziale', exact: true }).click();
}

test('guide is loaded on demand and optional security recommendations do not block the paper path', async ({ page }) => {
    await page.clock.install({ time: new Date('2026-12-06T10:00:00Z') });
    const calls = await mockGuide(page, (route, source) => route.fulfill({ json: snapshot(source) }));
    await page.goto('/');
    await expect(page.getByRole('heading', { name: 'Cockpit', exact: true })).toBeVisible();
    expect(calls.guides).toEqual([]);

    await page.getByRole('button', { name: 'Guida iniziale', exact: true }).click();

    const guide = page.getByRole('region', { name: 'Percorso di configurazione', exact: true });
    await expect(guide.getByText('Percorso completato', { exact: true })).toBeVisible();
    await expect(guide.getByText('4 di 4 passaggi richiesti completati.', { exact: false })).toBeVisible();
    const optional = guide.getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'Proteggi l’accesso con la verifica a due fattori', exact: true }) });
    await expect(optional.getByText('Consigliato', { exact: true })).toBeVisible();
    await expect(optional.getByText('Da fare', { exact: true })).toBeVisible();
    await page.clock.runFor(16000);
    expect(calls.guides).toEqual(['paper']);
    expect(calls.methods.every(method => method === 'GET')).toBe(true);
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});

test('an empty paper path shows four required steps without implying an execution or connection', async ({ page }) => {
    const empty = snapshot('paper');
    empty.steps = empty.steps.map(step => ({ ...step, status: 'pending', detail_code: step.key === 'first_copy' ? 'first_copy_missing' : undefined }));
    empty.progress = { completed: 0, total: 4, state: 'not_started' };
    const calls = await mockGuide(page, route => route.fulfill({ json: empty }));

    await openGuide(page);

    await expect(page.getByText('Da iniziare', { exact: true })).toBeVisible();
    await expect(page.getByText('0 di 4 passaggi richiesti completati.', { exact: false })).toBeVisible();
    await expect(page.getByRole('list', { name: 'Passaggi della guida iniziale' }).getByRole('listitem')).toHaveCount(6);
    await expect(page.getByText('Non risulta ancora una prima copia confermata', { exact: false })).toBeVisible();
    expect(calls.methods.every(method => method === 'GET')).toBe(true);
});

test('demo path changes show required verification and administrative pause while actions only open internal pages', async ({ page }) => {
    const calls = await mockGuide(page, (route, source) => {
        const result = snapshot(source);
        if (source !== 'paper') result.steps = result.steps.map(step => step.key === 'copying_enabled' ? { ...step, status: 'attention', detail_code: 'admin_copy_pause', action: 'monitoring' } : step);
        return route.fulfill({ json: result });
    });
    await openGuide(page);
    await page.getByRole('combobox', { name: 'Percorso della guida', exact: true }).selectOption('terminals');
    const steps = page.getByRole('list', { name: 'Passaggi della guida iniziale' });
    await expect(page.getByText('5 di 6 passaggi richiesti completati.', { exact: false })).toBeVisible();
    await expect(steps.getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'Conferma la tua email', exact: true }) }).getByText('Richiesto', { exact: true })).toBeVisible();
    await expect(steps.getByText('Le nuove aperture sono sospese dall’amministrazione.', { exact: false })).toBeVisible();
    const email = steps.getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'Conferma la tua email', exact: true }) });

    await email.getByRole('button', { name: 'Apri Sicurezza account', exact: true }).click();

    await expect(page.getByRole('heading', { name: 'Sicurezza account', exact: true })).toBeVisible();
    expect(calls.guides).toEqual(['paper', 'terminals']);
    expect(calls.security).toBe(1);
    expect(calls.methods.every(method => method === 'GET')).toBe(true);
});

test('a follower-engine path can direct the user to a different master connector without changing the guide source', async ({ page }) => {
    const calls = await mockGuide(page, (route, source) => {
        const result = snapshot(source);
        if (source === 'terminals') result.steps = result.steps.map(step => step.key === 'connection' ? { ...step, status: 'attention', action: 'ctrader', detail_code: 'connection_unavailable' } : step);
        return route.fulfill({ json: result });
    });
    await openGuide(page);
    await page.getByRole('combobox', { name: 'Percorso della guida', exact: true }).selectOption('terminals');
    await expect(page.getByText('Il percorso segue il motore del follower e tiene demo e live separati.', { exact: false })).toBeVisible();

    await page.getByRole('button', { name: 'Apri cTrader demo', exact: true }).click();

    await expect(page.getByRole('heading', { name: 'cTrader demo', exact: true })).toBeVisible();
    expect(calls.guides).toEqual(['paper', 'terminals']);
    expect(calls.methods.every(method => method === 'GET')).toBe(true);
});

test('a failed manual refresh preserves the previous snapshot and does not render private server errors', async ({ page }) => {
    const calls = await mockGuide(page, (route, source, state) => state.guides.length === 1
        ? route.fulfill({ json: snapshot(source) })
        : route.fulfill({ status: 503, json: { message: 'PRIVATE_SQL_DSN /private/server/path' } }));
    await openGuide(page);
    await expect(page.getByText('Percorso completato', { exact: true })).toBeVisible();

    await page.getByRole('button', { name: 'Aggiorna guida', exact: true }).click();

    await expect(page.getByRole('alert')).toContainText('Aggiornamento della guida non riuscito');
    await expect(page.getByText('Resta visibile l’ultima verifica riuscita.', { exact: true })).toBeVisible();
    await expect(page.getByText('Percorso completato', { exact: true })).toBeVisible();
    await expect(page.locator('time')).toHaveAttribute('datetime', '2026-12-06T10:00:00Z');
    await expect(page.getByText('PRIVATE_SQL_DSN', { exact: false })).toHaveCount(0);
    expect(calls.guides).toEqual(['paper', 'paper']);
});

test('older path responses cannot replace a more recent selected demo path', async ({ page }) => {
    let releasePaper;
    await mockGuide(page, (route, source) => source === 'paper'
        ? new Promise(resolve => { releasePaper = async () => { await route.fulfill({ json: snapshot('paper') }); resolve(); }; })
        : route.fulfill({ json: snapshot(source) }));
    await openGuide(page);
    await expect.poll(() => typeof releasePaper).toBe('function');

    await page.getByRole('combobox', { name: 'Percorso della guida', exact: true }).selectOption('ctrader');
    await expect(page.getByText('6 di 6 passaggi richiesti completati.', { exact: false })).toBeVisible();
    const response = page.waitForResponse('**/api/v1/setup-guide?source=paper'); await releasePaper(); await (await response).finished();

    await expect(page.getByRole('combobox', { name: 'Percorso della guida', exact: true })).toHaveValue('ctrader');
    await expect(page.getByText('6 di 6 passaggi richiesti completati.', { exact: false })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Verifica i collegamenti demo', exact: true })).toBeVisible();
});

test('revoked sessions clear the guide and a late successful response cannot restore it', async ({ page }) => {
    let releasePaper;
    await mockGuide(page, (route, source, state) => {
        if (state.guides.length === 1) return route.fulfill({ json: snapshot(source) });
        if (source === 'paper') return new Promise(resolve => { releasePaper = async () => { await route.fulfill({ json: snapshot('paper') }); resolve(); }; });
        return route.fulfill({ status: 401, json: { message: 'Sessione revocata.', csrf_token: 'csrf_guide_revoked' } });
    });
    await openGuide(page);
    await expect(page.getByText('Percorso completato', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Aggiorna guida', exact: true }).click();
    await expect.poll(() => typeof releasePaper).toBe('function');

    await page.getByRole('combobox', { name: 'Percorso della guida', exact: true }).selectOption('terminals');
    await expect(page.getByRole('button', { name: 'Accedi al cockpit', exact: true })).toBeVisible();
    const response = page.waitForResponse('**/api/v1/setup-guide?source=paper'); await releasePaper(); await (await response).finished();

    await expect(page.getByRole('button', { name: 'Accedi al cockpit', exact: true })).toBeVisible();
    await expect(page.getByRole('list', { name: 'Passaggi della guida iniziale' })).toHaveCount(0);
    await expect(page.locator('meta[name="csrf-token"]')).toHaveAttribute('content', 'csrf_guide_revoked');
});

test('unrecognized actions details and step content never become executable links or raw content', async ({ page }) => {
    const result = snapshot();
    result.steps = [
        { key: 'email_verified', status: 'attention', required: true, action: 'https://evil.example/PRIVATE_ACTION', detail_code: '<img src=x onerror="window.__guideXss=true">', title: 'PRIVATE_TITLE', detail: 'PRIVATE_DETAIL' },
        { key: 'copying_enabled', status: 'attention', required: true, action: { toString: null }, detail_code: { toString: null } },
        { key: 'first_copy', status: 'pending', required: true, action: '__proto__', detail_code: 'constructor' },
        { key: '<img src=x onerror="window.__guideXss=true">', status: 'complete', required: true, action: 'accounts' },
        { key: { toString: null }, status: 'complete', required: true, action: 'accounts' },
    ];
    const calls = await mockGuide(page, route => route.fulfill({ json: result }));

    await openGuide(page);

    const list = page.getByRole('list', { name: 'Passaggi della guida iniziale' });
    await expect(list.getByRole('listitem')).toHaveCount(3);
    await expect(list.getByRole('button')).toHaveCount(0);
    await expect(page.locator('a[href*="evil.example"], img[onerror]')).toHaveCount(0);
    await expect(page.getByText('PRIVATE_TITLE', { exact: false })).toHaveCount(0);
    await expect(page.getByText('PRIVATE_DETAIL', { exact: false })).toHaveCount(0);
    expect(await page.evaluate(() => window.__guideXss)).toBeUndefined();
    expect(calls.methods.every(method => method === 'GET')).toBe(true);
});
