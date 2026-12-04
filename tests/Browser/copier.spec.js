import { test, expect } from '@playwright/test';
test('register, configure two accounts, simulate and close a copied position', async ({ page }) => {
    const serverErrors = [];
    page.on('response', response => {
        const path = new URL(response.url()).pathname;
        if (path.startsWith('/api/v1/') && response.status() >= 500) serverErrors.push({ path, status: response.status() });
    });
    await page.goto('/');
    await expect(page.getByRole('heading', { name: 'Il tuo cockpit ti aspetta.' })).toBeVisible();
    await page.screenshot({ path: 'test-results/login-desktop.png', fullPage: true });
    await page.getByRole('button', { name: 'Crea un account', exact: true }).click();
    await page.getByLabel('Nome', { exact: true }).fill('Paper Tester');
    await page.getByLabel('Email', { exact: true }).fill(`paper-${Date.now()}@example.com`);
    await page.getByLabel('Password', { exact: true }).fill('TestPaper12345!');
    await page.getByLabel('Conferma password').fill('TestPaper12345!');
    await page.getByRole('button', { name: 'Crea account', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Cockpit', exact: true })).toBeVisible();
    for (const name of ['Master demo', 'Follower demo']) {
        await page.getByRole('button', { name: 'Aggiungi conto', exact: true }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByLabel('Nome del conto').fill(name);
        await dialog.getByLabel('Broker / server di riferimento').fill('Paper Broker');
        await dialog.getByLabel('Identificativo conto').fill(name.replace(' ', '-'));
        await dialog.getByRole('button', { name: 'Salva conto' }).click();
        await expect(dialog).not.toBeVisible();
    }
    await page.getByRole('button', { name: 'Impostazioni copia', exact: true }).click();
    await page.getByRole('button', { name: 'Nuova regola', exact: true }).first().click();
    await page.getByLabel('Conto master', { exact: true }).selectOption({ label: 'Master demo' });
    await page.getByLabel('Conto follower', { exact: true }).selectOption({ label: 'Follower demo' });
    await page.getByLabel('Moltiplicatore volume').fill('0.5');
    await page.getByRole('button', { name: 'Salva impostazioni', exact: true }).click();
    await expect(page.getByRole('dialog')).not.toBeVisible();
    await page.getByRole('button', { name: 'Cockpit', exact: true }).click();
    await page.getByRole('button', { name: 'Simula apertura', exact: true }).click();
    await page.getByLabel('Volume master (lotti)').fill('0.1');
    await page.getByRole('button', { name: 'Accoda apertura paper' }).click();
    await expect(page.getByRole('button', { name: 'Chiudi master', exact: true })).toBeVisible({ timeout: 18000 });
    await expect(page.getByRole('cell', { name: '0,05', exact: true })).toBeVisible();
    await expect(page.getByRole('alert')).toHaveCount(0);
    await page.screenshot({ path: 'test-results/cockpit-desktop.png', fullPage: true });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.screenshot({ path: 'test-results/cockpit-mobile.png', fullPage: true });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.getByRole('button', { name: 'Sospendi aperture', exact: true }).click();
    await expect(page.getByText('Nuove aperture sospese')).toBeVisible();
    await page.getByRole('button', { name: 'Chiudi master', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Chiudi master', exact: true })).not.toBeVisible({ timeout: 18000 });
    await page.getByRole('button', { name: 'Registro operazioni', exact: true }).click();
    await expect(page.getByText('Simulata', { exact: true })).toHaveCount(2);
    await page.getByRole('button', { name: 'Audit configurazione', exact: true }).click();
    await expect(page.getByRole('cell', { name: 'rule.created', exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Esci', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Il tuo cockpit ti aspetta.' })).toBeVisible();
    expect(serverErrors).toEqual([]);
});

test('CSRF protection rejects unauthenticated mutations without a token', async ({ request }) => {
    const response = await request.post('/api/v1/login', { data: { email: 'no@example.com', password: 'no' }, headers: { Accept: 'application/json' } });
    expect(response.status()).toBe(419);
});
