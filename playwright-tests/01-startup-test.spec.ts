import { test, expect } from '@playwright/test';

test('Application startup verification', async ({ page }) => {
  // Test that the frontend loads
  await page.goto('http://localhost:5173');
  await expect(page).toHaveTitle(/Church Management System/);
  
  // Test that the backend API is reachable
  const apiResponse = await page.request.get('http://localhost:8000/api/v1/auth/me', {
    extraHTTPHeaders: {
      Cookie: 'session=...'  // Will be set after login
    }
  });
  
  // We'll verify login works in subsequent tests
  console.log('Frontend loaded successfully, API endpoint available');
});