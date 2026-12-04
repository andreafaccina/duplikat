import { test, expect } from '@playwright/test';

const recoveryCodes = Array.from({ length: 10 }, (_, index) => `TEST-RECOVERY-${String(index).padStart(2, '0')}`);
const manualSecret = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

async function mockSecurity(page, options = {}) {
    let authenticated = options.authenticated ?? true;
    let mfa = options.mfa ?? false;
    let verified = options.verified ?? true;
    const calls = { overview: 0, challenge: [], setup: [], confirm: [], disable: [], regenerate: [], password: [], forgot: [], reset: [], verification: [], cancel: 0 };
    await page.route('**/api/v1/**', async route => {
        const path = new URL(route.request().url()).pathname;
        const method = route.request().method();
        const body = method === 'GET' ? null : route.request().postDataJSON();
        const ok = json => route.fulfill({ json });
        if (path === '/api/v1/overview') {
            calls.overview++;
            if (!authenticated) return route.fulfill({ status: 401, json: { message: 'Non autenticato.' } });
            return ok({ user: { id: 1, name: 'Security Tester', email: 'security@example.test', email_verified_at: verified ? '2026-12-03T10:00:00Z' : null, copy_paused: false }, accounts: [], rules: [], positions: [], stats: { accounts: 0, active_rules: 0, open_positions: 0, pending: 0, simulated: 0, rejected: 0 } });
        }
        if (path === '/api/v1/executions' || path === '/api/v1/audit') return ok({ data: [], next_cursor: null });
        if (path === '/api/v1/login') {
            if (options.challenge) return route.fulfill({ status: 202, json: { two_factor_required: true, csrf_token: 'csrf_challenge' } });
            authenticated = true;
            return ok({ user: { id: 1 }, csrf_token: 'csrf_signed_in' });
        }
        if (path === '/api/v1/two-factor/challenge' && method === 'DELETE') { calls.cancel++; return ok({ csrf_token: 'csrf_cancelled' }); }
        if (path === '/api/v1/two-factor/challenge') {
            calls.challenge.push(body);
            if (options.expiredChallenge) return route.fulfill({ status: 401, json: { message: 'Accesso da confermare scaduto. Inserisci nuovamente la password.' } });
            if (body.code === '111111') return route.fulfill({ status: 422, json: { message: 'Codice non valido o già utilizzato.' } });
            authenticated = true;
            return ok({ user: { id: 1 }, csrf_token: 'csrf_signed_in' });
        }
        if (path === '/api/v1/forgot-password') { calls.forgot.push(body); return route.fulfill({ status: 202, json: { message: 'Se l’indirizzo è registrato, riceverai un link per impostare una nuova password.' } }); }
        if (path === '/api/v1/reset-password') { calls.reset.push(body); authenticated = false; return ok({ message: 'Password aggiornata.' }); }
        if (path === '/api/v1/security') return ok({ email_verified: verified, two_factor_enabled: mfa, recovery_codes_remaining: mfa ? 10 : 0 });
        if (path === '/api/v1/security/two-factor/setup') { calls.setup.push(body); return ok({ secret: manualSecret, otpauth_uri: 'otpauth://totp/Duplikat:security?secret=' + manualSecret, expires_at: '2026-12-03T11:00:00Z' }); }
        if (path === '/api/v1/security/two-factor/confirm') { calls.confirm.push(body); mfa = true; return ok({ recovery_codes: recoveryCodes, csrf_token: 'csrf_mfa' }); }
        if (path === '/api/v1/security/two-factor/recovery-codes') { calls.regenerate.push(body); return ok({ recovery_codes: recoveryCodes }); }
        if (path === '/api/v1/security/two-factor' && method === 'DELETE') { calls.disable.push(body); mfa = false; return ok({ message: 'Disattivato.' }); }
        if (path === '/api/v1/security/password') { calls.password.push(body); return ok({ message: 'Aggiornata.', csrf_token: 'csrf_password' }); }
        if (path === '/api/v1/email/verification-notification') { calls.verification.push(body); return route.fulfill({ status: 202, json: { message: 'Richiesta di verifica ricevuta.' } }); }
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request: ' + path } });
    });
    if (options.verificationPath) {
        await page.route('**/email/verify/**', async route => {
            calls.verification.push(route.request().url());
            verified = true;
            return route.fulfill({ json: { verified: true } });
        });
    }
    return calls;
}

async function login(page) {
    await page.getByLabel('Email', { exact: true }).fill('security@example.test');
    await page.getByLabel('Password', { exact: true }).fill('SecurePassword123!');
    await page.getByRole('button', { name: 'Accedi al cockpit', exact: true }).click();
}

async function openSecurity(page) {
    await page.goto('/');
    await page.getByRole('button', { name: 'Sicurezza account', exact: true }).click();
}

test('a password challenge does not fetch private data before a valid second factor and supports recovery codes', async ({ page }) => {
    const calls = await mockSecurity(page, { authenticated: false, challenge: true });
    await page.goto('/');
    await login(page);
    await expect(page.getByRole('heading', { name: 'Conferma il tuo accesso.' })).toBeVisible();
    expect(calls.overview).toBe(1);
    await expect(page.getByRole('button', { name: 'Sicurezza account', exact: true })).toHaveCount(0);
    await expect(page.locator('meta[name="csrf-token"]')).toHaveAttribute('content', 'csrf_challenge');
    await page.getByLabel('Codice di autenticazione', { exact: true }).fill('111111');
    await page.getByRole('button', { name: 'Verifica e accedi', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText('Codice non valido');
    expect(calls.overview).toBe(1);
    await expect(page.getByLabel('Codice di autenticazione', { exact: true })).toHaveValue('');
    await page.getByRole('button', { name: 'Usa un codice di recupero', exact: true }).click();
    await page.getByLabel("Codice di recupero per l'accesso", { exact: true }).fill('backup-only-once');
    await page.getByRole('button', { name: 'Verifica e accedi', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Sicurezza account', exact: true })).toBeVisible();
    expect(calls.challenge).toEqual([{ code: '111111' }, { recovery_code: 'backup-only-once' }]);
    expect(await page.evaluate(() => [localStorage.length, sessionStorage.length])).toEqual([0, 0]);
});

test('an expired or explicitly cancelled challenge returns to password login', async ({ page }) => {
    const calls = await mockSecurity(page, { authenticated: false, challenge: true, expiredChallenge: true });
    await page.goto('/');
    await login(page);
    await page.getByLabel('Codice di autenticazione', { exact: true }).fill('123456');
    await page.getByRole('button', { name: 'Verifica e accedi', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Accedi al cockpit', exact: true })).toBeVisible();
    await expect(page.getByRole('alert')).toContainText('scaduto');
    await login(page);
    await page.getByRole('button', { name: 'Annulla accesso', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Accedi al cockpit', exact: true })).toBeVisible();
    expect(calls.cancel).toBe(1);
    await expect(page.locator('meta[name="csrf-token"]')).toHaveAttribute('content', 'csrf_cancelled');
});

test('password recovery uses a generic result and a reset link stays out of URLs and browser storage', async ({ page }) => {
    const calls = await mockSecurity(page, { authenticated: false });
    await page.goto('/');
    await page.getByRole('button', { name: 'Password dimenticata?', exact: true }).click();
    await page.getByLabel('Email', { exact: true }).fill('unknown@example.test');
    await page.getByRole('button', { name: 'Invia link di recupero', exact: true }).click();
    await expect(page.getByRole('status')).toContainText('Se l’indirizzo è registrato');
    expect(calls.forgot).toEqual([{ email: 'unknown@example.test' }]);
    const token = 'a'.repeat(64);
    await page.goto('/?reset_token=' + token + '&email=security%40example.test');
    await expect(page).toHaveURL('http://127.0.0.1:8011/');
    await expect(page.getByRole('heading', { name: 'Scegli una nuova password.' })).toBeVisible();
    expect(await page.content()).not.toContain(token);
    await page.getByLabel('Nuova password', { exact: true }).fill('ChangedPassword123!');
    await page.getByLabel('Conferma nuova password', { exact: true }).fill('ChangedPassword123!');
    await page.getByRole('button', { name: 'Salva nuova password', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Accedi al cockpit', exact: true })).toBeVisible();
    expect(calls.reset).toEqual([{ email: 'security@example.test', token, password: 'ChangedPassword123!', password_confirmation: 'ChangedPassword123!' }]);
    expect(await page.evaluate(() => [localStorage.length, sessionStorage.length])).toEqual([0, 0]);
});

test('verification follows only a signed local URL after login and never trusts a success query', async ({ page }) => {
    const path = '/email/verify/1/' + 'b'.repeat(40) + '?expires=1900000000&signature=' + 'c'.repeat(64);
    const calls = await mockSecurity(page, { authenticated: false, verified: false, verificationPath: path });
    await page.goto('/?verify_email=' + encodeURIComponent(path));
    await expect(page).toHaveURL('http://127.0.0.1:8011/');
    await expect(page.getByRole('status')).toContainText("Accedi con l'account destinatario");
    await login(page);
    await expect(page.getByText('Email verificata', { exact: true })).toBeVisible();
    expect(calls.verification).toEqual(['http://127.0.0.1:8011' + path]);
    await page.goto('/?verify_email=' + encodeURIComponent('https://attacker.example/email/verify/1/token'));
    await expect(page.getByRole('alert')).toContainText('link non è valido');
    expect(calls.verification).toHaveLength(1);
});

test('manual enrollment shows a private key only until confirmation and recovery codes disappear on navigation', async ({ page }) => {
    const calls = await mockSecurity(page);
    await openSecurity(page);
    await page.getByLabel('Password attuale per attivare il secondo fattore', { exact: true }).fill('SecurePassword123!');
    await page.getByRole('button', { name: 'Configura secondo fattore', exact: true }).click();
    await expect(page.getByLabel('Chiave manuale autenticatore', { exact: true })).toHaveValue(manualSecret);
    await expect(page.locator('img')).toHaveCount(0);
    await page.getByLabel("Codice app per confermare l'attivazione", { exact: true }).fill('123456');
    await page.getByRole('button', { name: 'Conferma attivazione', exact: true }).click();
    await expect(page.getByText('Secondo fattore attivo', { exact: true })).toBeVisible();
    await expect(page.getByRole('list', { name: 'Codici di recupero appena creati' }).getByRole('listitem')).toHaveCount(10);
    await expect(page.getByLabel('Chiave manuale autenticatore', { exact: true })).toHaveCount(0);
    expect(calls.setup).toEqual([{ current_password: 'SecurePassword123!' }]);
    expect(calls.confirm).toEqual([{ code: '123456' }]);
    await page.getByRole('button', { name: 'Cockpit', exact: true }).click();
    await page.getByRole('button', { name: 'Sicurezza account', exact: true }).click();
    await expect(page.getByRole('list', { name: 'Codici di recupero appena creati' })).toHaveCount(0);
    expect(await page.evaluate(() => [localStorage.length, sessionStorage.length])).toEqual([0, 0]);
});

test('a verification success query cannot mark an unverified account as verified', async ({ page }) => {
    await mockSecurity(page, { verified: false });

    await page.goto('/?email_verified=1');

    await expect(page).toHaveURL('http://127.0.0.1:8011/');
    await expect(page.getByText('Email da verificare', { exact: true })).toBeVisible();
    await expect(page.getByText('Email verificata', { exact: true })).toHaveCount(0);
    await expect(page.getByText('Indirizzo email confermato.', { exact: true })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Invia email di verifica', exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Configura secondo fattore', exact: true })).toBeDisabled();
});

test('regeneration and disabling require credentials and send only the selected proof', async ({ page }) => {
    const calls = await mockSecurity(page, { mfa: true });
    await openSecurity(page);
    const form = page.getByRole('form', { name: 'Gestione secondo fattore' });
    await form.getByRole('button', { name: 'Disattiva secondo fattore', exact: true }).click();
    expect(calls.disable).toHaveLength(0);
    await form.getByLabel('Password attuale per gestire il secondo fattore', { exact: true }).fill('SecurePassword123!');
    await form.getByRole('button', { name: 'Usa un codice di recupero', exact: true }).click();
    await form.getByLabel('Codice di recupero per gestire il secondo fattore', { exact: true }).fill('backup-only-once');
    await form.getByRole('button', { name: 'Rigenera codici di recupero', exact: true }).click();
    await expect(form.getByLabel('Password attuale per gestire il secondo fattore', { exact: true })).toHaveValue('');
    expect(calls.regenerate).toEqual([{ current_password: 'SecurePassword123!', recovery_code: 'backup-only-once' }]);
    await form.getByLabel('Password attuale per gestire il secondo fattore', { exact: true }).fill('SecurePassword123!');
    await form.getByLabel('Codice di recupero per gestire il secondo fattore', { exact: true }).fill('another-backup');
    await form.getByRole('button', { name: 'Disattiva secondo fattore', exact: true }).click();
    await expect(page.getByText('Secondo fattore non attivo', { exact: true })).toBeVisible();
    expect(calls.disable).toEqual([{ current_password: 'SecurePassword123!', recovery_code: 'another-backup' }]);
});

test('changing a password includes the second factor and clears every credential after submission', async ({ page }) => {
    const calls = await mockSecurity(page, { mfa: true });
    await openSecurity(page);
    const form = page.getByRole('form', { name: 'Cambio password' });
    await form.getByLabel('Password attuale', { exact: true }).fill('SecurePassword123!');
    await form.getByLabel('Nuova password', { exact: true }).fill('ChangedPassword123!');
    await form.getByLabel('Conferma nuova password', { exact: true }).fill('ChangedPassword123!');
    await form.getByLabel('Codice app per cambio password', { exact: true }).fill('123456');
    await form.getByRole('button', { name: 'Aggiorna password', exact: true }).click();
    await expect(page.getByRole('status')).toContainText('Le altre sessioni');
    expect(calls.password).toEqual([{ current_password: 'SecurePassword123!', password: 'ChangedPassword123!', password_confirmation: 'ChangedPassword123!', code: '123456' }]);
    for (const input of await form.locator('input').all()) await expect(input).toHaveValue('');
});
