import { test, expect } from '@playwright/test';

test('Platform Admin login', async ({ page }) => {
  await page.goto('http://localhost:5173');
  
  // Click login button and fill in credentials
  await page.click('text=Login');
  await page.fill('input[name="email"]', 'admin@gmail.com');
  await page.fill('input[name="password"]', 'password');
  await page.click('button:has-text("Login")');
  
  // Should be redirected to dashboard or home
  await expect(page).toHaveURL(/.*\/dashboard/);
  console.log('Platform Admin logged in successfully');
});

test('General Secretary login', async ({ page }) => {
  await page.goto('http://localhost:5173');
  
  await page.click('text=Login');
  await page.fill('input[name="email"]', 'gs@test.com');
  await page.fill('input[name="password"]', 'password123');
  await page.click('button:has-text("Login")');
  
  await expect(page).toHaveURL(/.*\/dashboard/);
  console.log('General Secretary logged in successfully');
});