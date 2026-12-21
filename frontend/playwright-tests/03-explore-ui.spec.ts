import { test, expect } from '@playwright/test';

test('Explore UI - Church Admin role', async ({ page }) => {
  await page.goto('http://localhost:3000');
  
  await page.waitForSelector('#root', { state: 'visible', timeout: 15000 });
  await page.waitForTimeout(2000);
  
  // Take screenshot
  await page.screenshot({ path: 'test-results/ui-explore.png' });
  
  // Get page title/text
  const title = await page.title();
  console.log('Page title:', title);
  
  // Get all visible text
  const allText = await page.textContent('body');
  if (allText) {
    console.log('Body text (first 1000 chars):', allText.substring(0, 1000));
  }
  
  // Look for navigation links
  const links = page.locator('a');
  const linkCount = await links.count();
  console.log('Number of links:', linkCount);
  
  for (let i = 0; i < linkCount; i++) {
    const linkText = await links.nth(i).textContent();
    const href = await links.nth(i).getAttribute('href');
    if (linkText && href) {
      console.log(`Link $i: "${linkText}" -> ${href}`);
    }
  }
  
  // Look for buttons
  const buttons = page.locator('button');
  const buttonCount = await buttons.count();
  console.log('Number of buttons:', buttonCount);
  
  for (let i = 0; i < buttonCount; i++) {
    const buttonText = await buttons.nth(i).textContent();
    if (buttonText) {
      console.log(`Button $i: "${buttonText}"`);
    }
  }
});

test('Explore UI - after Sign In', async ({ page }) => {
  await page.goto('http://localhost:3000');
  
  await page.waitForSelector('#root', { state: 'visible', timeout: 15000 });
  await page.waitForTimeout(2000);
  
  // Click Sign In
  await page.click('text=Sign In');
  await page.waitForURL(/\/login$/, { timeout: 15000 });

  // The login inputs are controlled React fields without name attributes, so
  // select them by their semantic input types and assert the form is usable.
  const emailInput = page.locator('input[type="email"]');
  const passwordInput = page.locator('input[type="password"]');
  await expect(emailInput).toBeVisible();
  await expect(passwordInput).toBeVisible();
  await emailInput.fill('ui.exploration@login.test');
  await passwordInput.fill('not-a-real-password');
  await expect(page.locator('form button[type="submit"]')).toBeEnabled();

  await page.screenshot({ path: 'test-results/signin-page.png' });

  // Check current URL
  const url = page.url();
  console.log('Current URL:', url);
  
  // Get page title
  const title = await page.title();
  console.log('Page title:', title);
});