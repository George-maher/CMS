const { chromium } = require('playwright');

(async () => {
  const browser = await chromium.launch({ headless: false });
  const context = await browser.newContext();
  const page = await context.newPage();
  
  // Navigate to the frontend
  await page.goto('http://localhost:3000');
  await page.waitForLoadState('networkidle');
  
  // Check if we see the login UI
  const loginButton = page.locator('button:has-text("Login")');
  const loginCount = await loginButton.count();
  
  console.log('Login button count:', loginCount);
  console.log('Page title:', await page.title());
  
  // Take a screenshot
  await page.screenshot({ path: 'screenshots/phase1_initial.png' });
  
  // List visible text to understand the page
  const bodyText = await page.textContent('body');
  console.log('Body text (first 500):', bodyText?.substring(0, 500));
  
  // Wait a bit to observe the UI
  await page.waitForTimeout(5000);
  
  await browser.close();
})().catch(err => console.error('Error:', err));