import { test, expect } from '@playwright/test';

const freePlan = () => ({ id: 1, code: 'free', name: 'Free', currency: 'eur', monthly_price_cents: 0, max_copy_pairs: 1, monthly_trade_limit: 60, active: true, stripe_price_id: null });
const paidPlan = () => ({ id: 2, code: 'professional', name: 'Professional', currency: 'eur', monthly_price_cents: 1490, max_copy_pairs: 5, monthly_trade_limit: null, active: true, stripe_price_id: 'price_testProfessional' });
const entitlement = (changes = {}) => ({ plan: freePlan(), max_copy_pairs: 1, monthly_trade_limit: 60, used: 0, reserved: 0, remaining: 60, period_start: '2026-12-01T00:00:00Z', period_end: '2027-01-01T00:00:00Z', active_copy_pairs: 1, allowed_rule_ids: [1], subscription_status: 'free', ...changes });
const providers = () => [{ code: 'stripe', name: 'Stripe', enabled: false, configured: true, available: false, mode: 'test', capabilities: { subscriptions: true, portal: true, cancel: false } }, { code: 'paypal', name: 'PayPal', enabled: false, configured: true, available: false, mode: 'sandbox', capabilities: { subscriptions: true, portal: false, cancel: true } }, { code: 'bancasella', name: 'Banca Sella / Axerve', enabled: false, configured: true, available: false, mode: 'sandbox', capabilities: { subscriptions: true, portal: false, cancel: true } }];

async function mockApi(page, options = {}) {
    let plans = options.plans || [freePlan(), paidPlan()];
    let gateways = options.providers || providers();
    let subscription = options.subscription || null;
    const calls = { loads: 0, checkouts: [], creates: [], updates: [], portals: 0, providers: [], cancellations: 0 };
    await page.route('**/api/v1/**', async route => {
        const path = new URL(route.request().url()).pathname;
        const method = route.request().method();
        if (path === '/api/v1/overview') return route.fulfill({ json: { user: { id: 1, name: 'Billing Tester', email: 'billing@example.test', copy_paused: false, is_admin: !!options.admin }, accounts: [], rules: [], positions: [], stats: { accounts: 0, active_rules: 0, open_positions: 0, pending: 0, simulated: 0, rejected: 0 } } });
        if (path === '/api/v1/executions') return route.fulfill({ json: { data: [], next_cursor: null } });
        if (path === '/api/v1/billing' && method === 'GET') {
            calls.loads++;
            return route.fulfill({ json: { configured: options.configured ?? true, stripe_mode: 'test', providers: options.providers ? gateways : undefined, plans, entitlement: options.entitlement || entitlement(), subscription, invoices: options.invoices || [], pending_checkout: options.pendingCheckout || null } });
        }
        if (path === '/api/v1/billing/checkout' && method === 'POST') {
            calls.checkouts.push(route.request().postDataJSON());
            const response = options.checkoutResponses?.[calls.checkouts.length - 1] || { url: options.checkoutUrl || 'https://checkout.stripe.com/c/pay/cs_test_fixture' };
            return route.fulfill({ status: response.status || 200, json: response });
        }
        if (path === '/api/v1/billing/portal' && method === 'POST') {
            calls.portals++;
            return route.fulfill({ json: { url: options.portalUrl || 'https://billing.stripe.com/p/session/test_fixture' } });
        }
        if (path === '/api/v1/billing/subscription/cancel' && method === 'POST') {
            calls.cancellations++;
            subscription = { ...subscription, cancel_at_period_end: true };
            return route.fulfill({ json: { status: 'cancelled' } });
        }
        if (path === '/api/v1/admin/billing-providers' && method === 'GET' && options.admin) return route.fulfill({ json: { providers: gateways } });
        const gatewayUpdate = path.match(/^\/api\/v1\/admin\/billing-providers\/(stripe|paypal|bancasella)$/);
        if (gatewayUpdate && method === 'PATCH' && options.admin) {
            const body = route.request().postDataJSON(); calls.providers.push({ code: gatewayUpdate[1], ...body });
            gateways = gateways.map(provider => provider.code === gatewayUpdate[1] ? { ...provider, enabled: body.enabled, available: body.enabled && provider.configured } : provider);
            return route.fulfill({ json: gateways.find(provider => provider.code === gatewayUpdate[1]) });
        }
        if (path === '/api/v1/admin/billing-plans' && method === 'GET' && options.admin) return route.fulfill({ json: { plans } });
        if (path === '/api/v1/admin/billing-plans' && method === 'POST' && options.admin) {
            const body = route.request().postDataJSON(); calls.creates.push(body);
            const plan = { ...body, id: 3 }; plans = [...plans, plan];
            return route.fulfill({ status: 201, json: plan });
        }
        const update = path.match(/^\/api\/v1\/admin\/billing-plans\/(\d+)$/);
        if (update && method === 'PATCH' && options.admin) {
            const body = route.request().postDataJSON(); calls.updates.push({ id: Number(update[1]), ...body });
            plans = plans.map(plan => plan.id === Number(update[1]) ? { ...plan, ...body } : plan);
            return route.fulfill({ json: plans.find(plan => plan.id === Number(update[1])) });
        }
        return route.fulfill({ status: 404, json: { message: 'Unexpected test request' } });
    });
    return calls;
}

test('free quota includes pending openings, stays read only without Stripe, and hides administration', async ({ page }) => {
    const limits = entitlement({ used: 59, reserved: 1, remaining: 0 });
    const calls = await mockApi(page, { configured: false, entitlement: limits });
    await page.goto('/');
    await expect(page.getByRole('button', { name: 'Amministrazione piani', exact: true })).toHaveCount(0);
    expect(calls.loads).toBe(0);
    await page.getByRole('button', { name: 'Abbonamento', exact: true }).click();

    await expect(page.getByRole('heading', { name: 'Il tuo piano', exact: true })).toBeVisible();
    await expect(page.locator('.billing-plan-card').filter({ has: page.getByRole('heading', { name: 'Free', exact: true }) })).toContainText('60 aperture al mese');
    await expect(page.locator('.billing-plan-card').filter({ has: page.getByRole('heading', { name: 'Free', exact: true }) })).toContainText('1 coppia master / follower');
    await expect(page.getByRole('progressbar', { name: 'Quota mensile occupata' })).toHaveAttribute('aria-valuenow', '60');
    await expect(page.getByRole('alert').filter({ hasText: 'Quota mensile raggiunta o interamente prenotata' })).toBeVisible();
    await expect(page.getByText('Nessun metodo di pagamento disponibile.', { exact: false })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Scegli piano', exact: true })).toBeDisabled();
    expect(calls.checkouts).toEqual([]);
    await expect(page.locator('.billing-usage')).not.toContainText(/NaN|undefined/);
    Object.assign(limits, { used: 48, reserved: 0, remaining: 12 });
    await page.getByRole('button', { name: 'Aggiorna piano', exact: true }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Stai per raggiungere la quota mensile' })).toBeVisible();
    await expect(page.getByRole('progressbar', { name: 'Quota mensile occupata' })).toHaveAttribute('aria-valuenow', '48');
});

test('checkout success query never grants a paid plan before server confirmation', async ({ page }) => {
    const calls = await mockApi(page, { subscription: { status: 'active', paid_until: '2026-11-01T00:00:00Z' } });
    await page.goto('/?billing=success');

    await expect(page.getByRole('heading', { name: 'Il tuo piano', exact: true })).toBeVisible();
    await expect(page.locator('.billing-summary').getByRole('heading', { name: 'Free', exact: true })).toBeVisible();
    await expect(page.locator('.billing-summary').getByText('Piano gratuito', { exact: true })).toBeVisible();
    await expect(page.getByText('Il piano si attiva soltanto dopo la conferma del pagamento sul server', { exact: false })).toBeVisible();
    await expect(page).toHaveURL('http://127.0.0.1:8011/');
    expect(calls.checkouts).toEqual([]);
});

test('checkout sends only server plan identity and one stable retry key and rejects unsafe redirects', async ({ page }) => {
    const unsafe = ['javascript:alert(1)', 'http://checkout.stripe.com/c/pay/session', 'https://checkout.stripe.com.evil.test/c/pay/session', 'https://user@checkout.stripe.com/c/pay/session'];
    const calls = await mockApi(page, { checkoutResponses: unsafe.map(url => ({ url })) });
    await page.goto('/');
    await page.getByRole('button', { name: 'Abbonamento', exact: true }).click();
    for (const ignored of unsafe) {
        await page.getByRole('button', { name: 'Scegli piano', exact: true }).click();
        await expect(page.getByRole('alert')).toContainText('Il collegamento al pagamento non è valido');
        await expect(page).toHaveURL('http://127.0.0.1:8011/');
    }
    expect(calls.checkouts).toHaveLength(4);
    const first = calls.checkouts[0];
    expect(Object.keys(first).sort()).toEqual(['idempotency_key', 'plan_id', 'provider']);
    expect(first.plan_id).toBe(2);
    expect(first.provider).toBe('stripe');
    expect(first.idempotency_key).toMatch(/^[a-f0-9-]{36}$/);
    expect(calls.checkouts.every(body => body.idempotency_key === first.idempotency_key)).toBe(true);
});

test('pending checkout restores its retry identity after reload and redirects only to hosted Stripe', async ({ page }) => {
    const key = '71cad328-7740-4b19-811d-a28de9c32146';
    const calls = await mockApi(page, { pendingCheckout: { plan_id: 2, idempotency_key: key, status: 'creating', expires_at: null, url: null }, checkoutResponses: [{ status: 503, message: 'Riprova il checkout.' }, { url: 'https://checkout.stripe.com/c/pay/cs_test_fixture' }] });
    await page.route('https://checkout.stripe.com/**', route => route.fulfill({ contentType: 'text/html', body: '<html><body>Hosted test checkout</body></html>' }));
    await page.goto('/');
    await page.getByRole('button', { name: 'Abbonamento', exact: true }).click();
    await page.getByRole('button', { name: 'Riprendi checkout', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText('Riprova il checkout.');
    await page.reload();
    await page.getByRole('button', { name: 'Abbonamento', exact: true }).click();
    await page.getByRole('button', { name: 'Riprendi checkout', exact: true }).click();

    await expect(page).toHaveURL('https://checkout.stripe.com/c/pay/cs_test_fixture');
    expect(calls.checkouts).toEqual([{ plan_id: 2, provider: 'stripe', idempotency_key: key }, { plan_id: 2, provider: 'stripe', idempotency_key: key }]);
});

test('unlimited quota, downgrade coverage and invoices remain explicit without exposing unsafe links', async ({ page }) => {
    await mockApi(page, { entitlement: entitlement({ plan: paidPlan(), max_copy_pairs: 1, monthly_trade_limit: null, used: 100, reserved: 2, remaining: null, active_copy_pairs: 3 }), subscription: { status: 'past_due', paid_until: '2026-12-31T23:59:59Z', cancel_at_period_end: false }, invoices: [{ id: 1, amount_paid: 1490, currency: 'eur', status: 'paid', paid_at: '2026-12-01T00:00:00Z', hosted_invoice_url: 'https://invoice.stripe.com/i/test' }, { id: 2, amount_paid: 0, currency: 'eur', status: 'open', paid_at: null, hosted_invoice_url: 'javascript:alert(1)' }] });
    await page.goto('/');
    await page.getByRole('button', { name: 'Abbonamento', exact: true }).click();

    await expect(page.locator('.billing-usage').getByText('Illimitate', { exact: true })).toBeVisible();
    await expect(page.getByRole('progressbar')).toHaveCount(0);
    await expect(page.getByRole('alert').filter({ hasText: '2 coppie attive superano il piano' })).toBeVisible();
    await expect(page.getByRole('alert').filter({ hasText: 'pagamento dell’abbonamento richiede attenzione' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Apri fattura' })).toHaveCount(1);
    await expect(page.getByRole('link', { name: 'Apri fattura' })).toHaveAttribute('href', 'https://invoice.stripe.com/i/test');
    await expect(page.getByRole('link', { name: 'Apri fattura' })).toHaveAttribute('rel', 'noopener noreferrer');
    await expect(page.getByRole('button', { name: 'Gestisci abbonamento', exact: true })).toBeEnabled();
});

test('billing portal accepts only its hosted Stripe origin and never asks for customer identifiers', async ({ page }) => {
    const options = { subscription: { status: 'active', paid_until: '2027-01-01T00:00:00Z' }, portalUrl: 'https://billing.stripe.com.evil.test/session' };
    const calls = await mockApi(page, options);
    await page.route('https://billing.stripe.com/**', route => route.fulfill({ contentType: 'text/html', body: '<html><body>Hosted billing portal fixture</body></html>' }));
    await page.goto('/');
    await page.getByRole('button', { name: 'Abbonamento', exact: true }).click();
    await page.getByRole('button', { name: 'Gestisci abbonamento', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText('Il collegamento alla gestione dell’abbonamento non è valido');
    await expect(page.locator('input')).toHaveCount(0);
    options.portalUrl = 'https://billing.stripe.com/p/session/test_fixture';
    await page.getByRole('button', { name: 'Gestisci abbonamento', exact: true }).click();

    await expect(page).toHaveURL('https://billing.stripe.com/p/session/test_fixture');
    expect(calls.portals).toBe(2);
});

test('administration saves exact monthly cents and keeps the free price fixed', async ({ page }) => {
    const calls = await mockApi(page, { admin: true });
    await page.goto('/');
    await page.getByRole('button', { name: 'Amministrazione piani', exact: true }).click();
    await page.getByRole('button', { name: 'Nuovo piano', exact: true }).click();
    await page.getByLabel('Codice piano', { exact: true }).fill('business');
    await page.getByLabel('Nome del piano', { exact: true }).fill('Business');
    await page.getByLabel('Prezzo mensile', { exact: true }).fill('19.99');
    await page.getByLabel('ID prezzo mensile Stripe', { exact: true }).fill('price_Business');
    await page.getByLabel('ID piano mensile PayPal', { exact: true }).fill('P-BUSINESS');
    await page.getByLabel('Disponibile con Banca Sella / Axerve', { exact: true }).check();
    await page.getByLabel('Coppie master / follower incluse', { exact: true }).fill('10');
    await page.getByLabel('Aperture mensili illimitate', { exact: true }).check();
    await page.getByLabel('Piano disponibile agli utenti', { exact: true }).check();
    await page.getByRole('button', { name: 'Salva piano', exact: true }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);

    expect(calls.creates).toEqual([{ code: 'business', name: 'Business', currency: 'eur', monthly_price_cents: 1999, max_copy_pairs: 10, monthly_trade_limit: null, active: true, stripe_price_id: 'price_Business', paypal_plan_id: 'P-BUSINESS', bancasella_enabled: true }]);
    await page.getByRole('button', { name: 'Modifica piano Free', exact: true }).click();
    await expect(page.getByLabel('Codice piano', { exact: true })).toBeDisabled();
    await expect(page.getByLabel('Prezzo mensile', { exact: true })).toHaveCount(0);
    await expect(page.getByLabel('Piano disponibile agli utenti', { exact: true })).toBeDisabled();
    await page.getByLabel('Aperture incluse al mese', { exact: true }).fill('80');
    await page.getByRole('button', { name: 'Salva piano', exact: true }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    expect(calls.updates[0]).toMatchObject({ id: 1, code: 'free', monthly_price_cents: 0, stripe_price_id: null, monthly_trade_limit: 80 });
});

test('providers stay disabled until an administrator enables one for new purchases', async ({ page }) => {
    const calls = await mockApi(page, { admin: true, providers: providers(), plans: [freePlan(), { ...paidPlan(), supported_providers: ['stripe', 'paypal', 'bancasella'] }], checkoutUrl: 'https://www.sandbox.paypal.com/webapps/billing/subscriptions?ba_token=BA-TEST' });
    await page.route('https://www.sandbox.paypal.com/**', route => route.fulfill({ contentType: 'text/html', body: '<html><body>PayPal approval fixture</body></html>' }));
    await page.goto('/');
    await page.getByRole('button', { name: 'Abbonamento', exact: true }).click();
    await expect(page.getByLabel('Metodo di pagamento', { exact: true })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Scegli piano', exact: true })).toBeDisabled();
    expect(calls.providers).toEqual([]);
    await page.getByRole('button', { name: 'Amministrazione piani', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Provider di pagamento', exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Attiva PayPal', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Disattiva PayPal', exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Abbonamento', exact: true }).click();
    await expect(page.getByLabel('Metodo di pagamento', { exact: true }).getByRole('option')).toHaveText(['PayPal · Test']);
    await page.getByRole('button', { name: 'Scegli piano', exact: true }).click();

    await expect(page).toHaveURL('https://www.sandbox.paypal.com/webapps/billing/subscriptions?ba_token=BA-TEST');
    expect(calls.providers).toEqual([{ code: 'paypal', enabled: true }]);
    expect(calls.checkouts[0]).toMatchObject({ provider: 'paypal', plan_id: 2 });
});

test('provider choice enforces plan capabilities and keeps independent idempotency identities', async ({ page }) => {
    const gateways = providers().map(provider => ({ ...provider, enabled: provider.code !== 'bancasella', available: provider.code !== 'bancasella' }));
    const calls = await mockApi(page, { providers: gateways, plans: [freePlan(), { ...paidPlan(), supported_providers: ['stripe', 'paypal'] }, { ...paidPlan(), id: 3, name: 'Stripe only', supported_providers: ['stripe'] }], checkoutResponses: [{ url: 'https://checkout.stripe.com.evil.test/pay' }, { url: 'https://www.paypal.com/webapps/billing/subscriptions' }, { url: 'https://checkout.stripe.com.evil.test/pay' }] });
    await page.goto('/');
    await page.getByRole('button', { name: 'Abbonamento', exact: true }).click();
    const chooser = page.getByLabel('Metodo di pagamento', { exact: true });
    const professional = page.locator('.billing-plan-card').filter({ has: page.getByRole('heading', { name: 'Professional', exact: true }) });
    const stripeOnly = page.locator('.billing-plan-card').filter({ has: page.getByRole('heading', { name: 'Stripe only', exact: true }) });
    await expect(chooser.getByRole('option')).toHaveText(['Stripe · Test', 'PayPal · Test']);
    await professional.getByRole('button', { name: 'Scegli piano', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText('Il collegamento al pagamento non è valido');
    await chooser.selectOption('paypal');
    await expect(stripeOnly.getByRole('button', { name: 'Scegli piano', exact: true })).toBeDisabled();
    await expect(stripeOnly).toContainText('Piano non disponibile con PayPal.');
    await professional.getByRole('button', { name: 'Scegli piano', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText('Il collegamento al pagamento non è valido');
    await chooser.selectOption('stripe');
    await professional.getByRole('button', { name: 'Scegli piano', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText('Il collegamento al pagamento non è valido');

    expect(calls.checkouts.map(body => body.provider)).toEqual(['stripe', 'paypal', 'stripe']);
    expect(calls.checkouts[0].idempotency_key).not.toBe(calls.checkouts[1].idempotency_key);
    expect(calls.checkouts[0].idempotency_key).toBe(calls.checkouts[2].idempotency_key);
    expect(calls.checkouts.every(body => !('consent_recurring' in body))).toBe(true);
});

test('Banca Sella recurring checkout requires explicit consent for the displayed monthly amount', async ({ page }) => {
    const gateways = providers().map(provider => ({ ...provider, enabled: provider.code === 'bancasella', available: provider.code === 'bancasella' }));
    const plan = { ...paidPlan(), supported_providers: ['bancasella'] };
    const calls = await mockApi(page, { providers: gateways, plans: [freePlan(), plan], checkoutUrl: 'https://sandbox-web.axerve.com/orchestra/checkout/test-payment' });
    await page.route('https://sandbox-web.axerve.com/**', route => route.fulfill({ contentType: 'text/html', body: '<html><body>Axerve hosted SCA fixture</body></html>' }));
    await page.goto('/');
    await page.getByRole('button', { name: 'Abbonamento', exact: true }).click();
    const consent = page.getByLabel(/Autorizzo gli addebiti mensili di/);
    await expect(consent).not.toBeChecked();
    await expect(page.getByRole('button', { name: 'Scegli piano', exact: true })).toBeDisabled();
    expect(calls.checkouts).toEqual([]);
    await expect(page.locator('.billing-recurring-consent')).toContainText(/14,90\s*€/);
    await consent.check();
    plan.monthly_price_cents = 1990;
    await page.getByRole('button', { name: 'Aggiorna piano', exact: true }).click();
    await expect(consent).not.toBeChecked();
    await expect(page.getByRole('button', { name: 'Scegli piano', exact: true })).toBeDisabled();
    await expect(page.locator('.billing-recurring-consent')).toContainText(/19,90\s*€/);
    await consent.check();
    await page.getByRole('button', { name: 'Scegli piano', exact: true }).click();

    await expect(page).toHaveURL('https://sandbox-web.axerve.com/orchestra/checkout/test-payment');
    expect(calls.checkouts[0]).toMatchObject({ provider: 'bancasella', plan_id: 2, consent_recurring: true, consent_amount_cents: 1990, consent_currency: 'eur' });
    expect(Object.keys(calls.checkouts[0]).sort()).toEqual(['consent_amount_cents', 'consent_currency', 'consent_recurring', 'idempotency_key', 'plan_id', 'provider']);
});

test('Axerve retry uses the frozen checkout price and keeps the original request identity after a conflict', async ({ page }) => {
    const gateways = providers().map(provider => ({ ...provider, enabled: provider.code === 'bancasella', available: provider.code === 'bancasella' }));
    const key = '06588456-57cb-49ba-81af-67174a2df46f';
    const calls = await mockApi(page, { providers: gateways, plans: [freePlan(), { ...paidPlan(), monthly_price_cents: 2490, supported_providers: ['bancasella'] }], pendingCheckout: { provider: 'bancasella', plan_id: 2, idempotency_key: key, status: 'open', plan_snapshot: paidPlan() }, checkoutResponses: [{ status: 409, message: 'Verifica nuovamente le condizioni del checkout.' }, { url: 'https://sandbox-web.axerve.com/orchestra/checkout/test-frozen' }] });
    await page.route('https://sandbox-web.axerve.com/**', route => route.fulfill({ contentType: 'text/html', body: '<html><body>Frozen Axerve checkout fixture</body></html>' }));
    await page.goto('/');
    await page.getByRole('button', { name: 'Abbonamento', exact: true }).click();
    await expect(page.getByLabel('Metodo di pagamento', { exact: true })).toBeDisabled();
    await expect(page.locator('.billing-recurring-consent')).toContainText(/14,90\s*€/);
    const consent = page.getByLabel(/Autorizzo gli addebiti mensili di/);
    await consent.check();
    await page.getByRole('button', { name: 'Riprendi checkout', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText('Verifica nuovamente le condizioni del checkout.');
    await expect(consent).not.toBeChecked();
    await consent.check();
    await page.getByRole('button', { name: 'Riprendi checkout', exact: true }).click();

    await expect(page).toHaveURL('https://sandbox-web.axerve.com/orchestra/checkout/test-frozen');
    expect(calls.checkouts).toHaveLength(2);
    expect(calls.checkouts.every(body => body.idempotency_key === key && body.consent_amount_cents === 1490 && body.consent_currency === 'eur')).toBe(true);
});

test('existing PayPal subscriptions can stop renewals even after new PayPal purchases are disabled', async ({ page }) => {
    const calls = await mockApi(page, { providers: providers(), entitlement: entitlement({ plan: paidPlan(), max_copy_pairs: 5, monthly_trade_limit: null, remaining: null }), subscription: { provider: 'paypal', status: 'active', paid_until: '2027-01-01T00:00:00Z', cancel_at_period_end: false } });
    await page.goto('/');
    await page.getByRole('button', { name: 'Abbonamento', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Gestisci abbonamento', exact: true })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Disdici rinnovo', exact: true })).toBeEnabled();
    await page.getByRole('button', { name: 'Disdici rinnovo', exact: true }).click();
    await page.getByRole('button', { name: 'Mantieni rinnovo', exact: true }).click();
    expect(calls.cancellations).toBe(0);
    await page.getByRole('button', { name: 'Disdici rinnovo', exact: true }).click();
    await page.getByRole('button', { name: 'Conferma disdetta', exact: true }).click();

    await expect(page.getByText('Rinnovo annullato. Copertura pagata fino al 01/01/2027.', { exact: true })).toBeVisible();
    await expect(page.locator('.billing-summary').getByRole('heading', { name: 'Professional', exact: true })).toBeVisible();
    expect(calls.cancellations).toBe(1);
});
