import { defineConfig } from '@playwright/test';
export default defineConfig({
    testDir: './tests/Browser', timeout: 60000, workers: 1,
    use: { baseURL: 'http://127.0.0.1:8011', browserName: 'chromium', viewport: { width: 1440, height: 1000 }, screenshot: 'only-on-failure', trace: 'retain-on-failure' },
    webServer: { command: 'node scripts/e2e-server.mjs', url: 'http://127.0.0.1:8011', reuseExistingServer: false, timeout: 30000 },
});
