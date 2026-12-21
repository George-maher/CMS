# Instructions

- Following Playwright test failed.
- Explain why, be concise, respect Playwright best practices.
- Provide a snippet of code with the fix, if possible.

# Test info

- Name: 03-explore-ui.spec.ts >> Explore UI - after Sign In
- Location: playwright-tests\03-explore-ui.spec.ts:48:1

# Error details

```
Test timeout of 90000ms exceeded.
```

```
Error: page.fill: Test timeout of 90000ms exceeded.
Call log:
  - waiting for locator('input[name="email"]')

```

# Page snapshot

```yaml
- generic [ref=e3]:
  - banner [ref=e4]:
    - generic [ref=e5]:
      - button "Church Manager" [ref=e6]
      - navigation "Main navigation" [ref=e13]:
        - button "Home" [ref=e14] [cursor=pointer]
        - button "Switch language" [ref=e18] [cursor=pointer]: العربية
        - button "Toggle theme" [ref=e23] [cursor=pointer]
        - generic [ref=e30]:
          - button "Sign In" [ref=e31] [cursor=pointer]
          - button "Join Now" [ref=e35] [cursor=pointer]
  - main [ref=e40]:
    - generic [ref=e46]:
      - generic [ref=e47]:
        - heading "Church Manager" [level=1] [ref=e53]
        - paragraph [ref=e54]: Sign in to your account
      - generic [ref=e55]:
        - generic [ref=e56]:
          - textbox [required] [ref=e57]:
            - /placeholder: " "
          - generic: Email
        - generic [ref=e59]:
          - textbox [required] [ref=e60]:
            - /placeholder: " "
          - generic: Password
          - button [ref=e61]
        - link "Forgot Password?" [ref=e66] [cursor=pointer]:
          - /url: /forgot-password
        - button "Sign In" [ref=e67] [cursor=pointer]
        - paragraph [ref=e68]:
          - text: Don't have an account?
          - link "Join Now" [ref=e69] [cursor=pointer]:
            - /url: /join
```

# Test source

```ts
  1  | import { test } from '@playwright/test';
  2  | 
  3  | test('Explore UI - Church Admin role', async ({ page }) => {
  4  |   await page.goto('http://localhost:3000');
  5  |   
  6  |   await page.waitForSelector('#root', { state: 'visible', timeout: 15000 });
  7  |   await page.waitForTimeout(2000);
  8  |   
  9  |   // Take screenshot
  10 |   await page.screenshot({ path: 'test-results/ui-explore.png' });
  11 |   
  12 |   // Get page title/text
  13 |   const title = await page.title();
  14 |   console.log('Page title:', title);
  15 |   
  16 |   // Get all visible text
  17 |   const allText = await page.textContent('body');
  18 |   if (allText) {
  19 |     console.log('Body text (first 1000 chars):', allText.substring(0, 1000));
  20 |   }
  21 |   
  22 |   // Look for navigation links
  23 |   const links = page.locator('a');
  24 |   const linkCount = await links.count();
  25 |   console.log('Number of links:', linkCount);
  26 |   
  27 |   for (let i = 0; i < linkCount; i++) {
  28 |     const linkText = await links.nth(i).textContent();
  29 |     const href = await links.nth(i).getAttribute('href');
  30 |     if (linkText && href) {
  31 |       console.log(`Link $i: "${linkText}" -> ${href}`);
  32 |     }
  33 |   }
  34 |   
  35 |   // Look for buttons
  36 |   const buttons = page.locator('button');
  37 |   const buttonCount = await buttons.count();
  38 |   console.log('Number of buttons:', buttonCount);
  39 |   
  40 |   for (let i = 0; i < buttonCount; i++) {
  41 |     const buttonText = await buttons.nth(i).textContent();
  42 |     if (buttonText) {
  43 |       console.log(`Button $i: "${buttonText}"`);
  44 |     }
  45 |   }
  46 | });
  47 | 
  48 | test('Explore UI - after Sign In', async ({ page }) => {
  49 |   await page.goto('http://localhost:3000');
  50 |   
  51 |   await page.waitForSelector('#root', { state: 'visible', timeout: 15000 });
  52 |   await page.waitForTimeout(2000);
  53 |   
  54 |   // Click Sign In
  55 |   await page.click('text=Sign In');
  56 |   await page.waitForTimeout(2000);
  57 |   
  58 |   await page.screenshot({ path: 'test-results/signin-page.png' });
  59 |   
  60 |   // Fill login form
> 61 |   await page.fill('input[name="email"]', 'admin@gmail.com');
     |              ^ Error: page.fill: Test timeout of 90000ms exceeded.
  62 |   await page.fill('input[name="password"]', 'password');
  63 |   await page.click('button:has-text("Login")');
  64 |   
  65 |   await page.waitForTimeout(2000);
  66 |   await page.screenshot({ path: 'test-results/after-login.png' });
  67 |   
  68 |   // Check current URL
  69 |   const url = page.url();
  70 |   console.log('Current URL:', url);
  71 |   
  72 |   // Get page title
  73 |   const title = await page.title();
  74 |   console.log('Page title:', title);
  75 | });
```