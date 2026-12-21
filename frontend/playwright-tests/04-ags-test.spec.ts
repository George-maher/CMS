import { test, expect } from '@playwright/test';

test('AGS - Login and verify dashboard', async ({ page }) => {
  await page.goto('http://localhost:3000');
  await page.waitForSelector('#root', { state: 'visible', timeout: 15000 });
  await page.waitForTimeout(2000);
  
  // Click Sign In
  await page.click('text=Sign In');
  await page.waitForTimeout(2000);
  
  // Login as AGS-A
  await page.fill('input[name="email"]', 'ags@test.com');
  await page.fill('input[name="password"]', 'password123');
  await page.click('button:has-text("Login")');
  
  await page.waitForTimeout(2000);
  const url = page.url();
  console.log('AGS dashboard URL:', url);
  
  // Take screenshot
  await page.screenshot({ path: 'test-results/ags-dashboard.png' });
  
  const title = await page.title();
  console.log('AGS Page title:', title);
  
  // Check if dashboard is visible
  await expect(page.locator('text=Dashboard')).toBeVisible({ timeout: 5000 });
});

test('AGS - View church data scope', async ({ page }) => {
  await page.goto('http://localhost:3000');
  await page.waitForSelector('#root', { state: 'visible', timeout: 15000 });
  await page.waitForTimeout(2000);
  
  await page.click('text=Sign In');
  await page.waitForTimeout(2000);
  
  await page.fill('input[name="email"]', 'ags@test.com');
  await page.fill('input[name="password"]', 'password123');
  await page.click('button:has-text("Login")');
  
  await page.waitForTimeout(2000);
  
  // Navigate to church management or similar
  const url = page.url();
  console.log('AGS after login URL:', url);
  
  // Look for church-related navigation
  const buttons = page.locator('button');
  const buttonCount = await buttons.count();
  for (let i = 0; i < buttonCount; i++) {
    const buttonText = await buttons.nth(i).textContent();
    if (buttonText) {
      console.log('AGS button:', buttonText.substring(0, 50));
    }
  }
});