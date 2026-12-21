import { test, expect } from '@playwright/test';

const baseURL = process.env.E2E_BASE_URL ?? 'http://localhost:3000';

test('Login page - app loads and shows auth form', async ({ page }) => {
  await page.goto(`${baseURL}/login`);

  // Wait for React app to mount
  await page.waitForSelector('#root', { state: 'visible', timeout: 15000 });

  // Login inputs have no name attributes; assert by semantic input type.
  await expect(page.locator('input[type="email"]')).toBeVisible();
  await expect(page.locator('input[type="password"]')).toBeVisible();
  await expect(page.locator('form button[type="submit"]')).toBeVisible();
});

test('Login page - Sign In entry point from landing', async ({ page }) => {
  await page.goto(baseURL);

  // Wait for React app to mount
  await page.waitForSelector('#root', { state: 'visible', timeout: 15000 });

  await page.getByRole('button', { name: /sign in/i }).first().click();
  await expect(page).toHaveURL(/\/login$/);
  await expect(page.locator('input[type="email"]')).toBeVisible();
  await expect(page.locator('input[type="password"]')).toBeVisible();
});