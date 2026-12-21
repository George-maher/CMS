import { test, expect, type Response } from '@playwright/test'

/**
 * Phase 6 — browser-level regression for `GET /api/v1/users/my-class-servants`.
 *
 * Why this suite exists
 * ---------------------
 * The endpoint returned HTTP 500 for every actor who actually had a class:
 *
 *   TypeError: StructureController::{closure}(): Argument #1 ($q) must be of
 *   type Illuminate\Database\Eloquent\Builder, Illuminate\Database\Query\Builder
 *   given
 *
 * Earlier verification missed it because the actor used for manual checks had
 * no class, and the endpoint returns early (200 with `[]`) in that case. This
 * suite logs in through the real login form as a *member who belongs to a
 * class* and asserts the roster renders, so the browser — not a unit test —
 * is what proves the page works end to end.
 *
 * Selectors
 * ---------
 * The login inputs carry no `name` attribute (that is exactly why the Phase 5
 * automation failed to find `input[name="email"]`). They are targeted by type
 * instead.
 *
 * Credentials
 * -----------
 * No credential is written to the repository. The fixture account is created
 * by `E2eFixtureSeeder` and its password comes from `E2E_FIXTURE_PASSWORD`.
 * When that variable is absent the suite skips with an explicit reason rather
 * than silently passing.
 */

const PASSWORD = process.env.E2E_FIXTURE_PASSWORD

const MEMBER_EMAIL = process.env.E2E_MEMBER_EMAIL ?? 'e2e-member@login.test'
const SERVANT_NAME = process.env.E2E_SERVANT_NAME ?? 'E2E Servant'

type RosterObservation = {
  status: number
  url: string
  body: unknown
}

async function login(page: import('@playwright/test').Page, email: string): Promise<void> {
  await page.goto('/login')
  await page.locator('input[type="email"]').fill(email)
  await page.locator('input[type="password"]').fill(PASSWORD as string)
  await page.locator('button[type="submit"]').click()
}

test.describe('my-class-servants — runtime verification', () => {
  test.skip(PASSWORD === undefined || PASSWORD === '', 'E2E_FIXTURE_PASSWORD is not set')

  test('member dashboard loads the class roster instead of an HTTP 500', async ({ page }, testInfo) => {
    const roster: RosterObservation[] = []
    const consoleErrors: string[] = []

    page.on('response', (response: Response) => {
      if (response.url().includes('/api/v1/users/my-class-servants')) {
        void response.json().then(
          (body) => roster.push({ status: response.status(), url: response.url(), body }),
          () => roster.push({ status: response.status(), url: response.url(), body: null }),
        )
      }
    })

    page.on('console', (message) => {
      if (message.type() === 'error') consoleErrors.push(message.text())
    })
    page.on('pageerror', (error) => consoleErrors.push(`pageerror: ${error.message}`))

    await login(page, MEMBER_EMAIL)

    await expect(page).toHaveURL(/\/member(\/|$)/)

    // The roster card is rendered only when the request succeeded with rows.
    await expect(page.getByText(SERVANT_NAME, { exact: false })).toBeVisible()

    expect(roster.length, 'the member dashboard must call the roster endpoint').toBeGreaterThan(0)

    const first = roster[0]
    expect(first, 'roster response must be captured').toBeDefined()
    expect(first?.status, 'the roster endpoint must answer 200, never 500').toBe(200)

    const rows = (first?.body as { data?: Array<{ id: number; name: string }> } | null)?.data
    expect(Array.isArray(rows), 'the response must carry a data array').toBe(true)
    expect(rows?.some((row) => row.name === SERVANT_NAME)).toBe(true)

    // No uncaught page error may be produced while rendering the roster.
    expect(consoleErrors.filter((line) => line.startsWith('pageerror:'))).toEqual([])

    await testInfo.attach('my-class-servants.json', {
      body: JSON.stringify(roster, null, 2),
      contentType: 'application/json',
    })
    await testInfo.attach('console-errors.json', {
      body: JSON.stringify(consoleErrors, null, 2),
      contentType: 'application/json',
    })
    await page.screenshot({ path: testInfo.outputPath('member-dashboard.png'), fullPage: true })
  })

  test('unauthenticated visitor is redirected away from the member dashboard', async ({ page }) => {
    await page.goto('/member')

    // The dashboard is a protected route: the app sends the visitor to /login
    // and never issues the roster request without a token.
    await expect(page).toHaveURL(/\/login/)

    const rosterCalls: number[] = []
    page.on('response', (response: Response) => {
      if (response.url().includes('/api/v1/users/my-class-servants')) {
        rosterCalls.push(response.status())
      }
    })

    await page.waitForTimeout(1500)

    expect(rosterCalls).toEqual([])
  })

  test('member cannot open the church-admin area', async ({ page }) => {
    await login(page, MEMBER_EMAIL)
    await expect(page).toHaveURL(/\/member(\/|$)/)

    await page.goto('/admin')

    // Frontend routing is UX only; the assertion here is that a member is not
    // shown the admin workspace. The server-side boundary is covered by the
    // PHPUnit authorization matrix.
    await expect(page).not.toHaveURL(/\/admin(\/|$)/)
  })
})
