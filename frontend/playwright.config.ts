import { defineConfig, devices } from '@playwright/test'

/**
 * Playwright configuration for the browser-level security verification.
 *
 * The suite is intentionally *not* part of `npm run build` / `npm run lint`
 * (see eslint.config.js): it drives a live Docker stack, not the bundle.
 *
 * Credentials are never committed. They are supplied at run time through
 * `E2E_FIXTURE_PASSWORD` (see `backend/database/seeders/E2eFixtureSeeder.php`),
 * so this repository stays free of secrets.
 */
export default defineConfig({
  testDir: './playwright-tests',
  fullyParallel: false,
  workers: 1,
  timeout: 90_000,
  expect: { timeout: 15_000 },
  reporter: [['list'], ['html', { outputFolder: 'playwright-report', open: 'never' }]],
  outputDir: 'test-results',
  use: {
    baseURL: process.env.E2E_BASE_URL ?? 'http://127.0.0.1:5173',
    trace: 'on',
    screenshot: 'on',
    video: 'off',
    ...devices['Desktop Chrome'],
  },
})
