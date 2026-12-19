const { test, expect } = require('@playwright/test')
const { apiHeaders } = require('./helpers/api')

const email = process.env.E2E_EMAIL
const password = process.env.E2E_PASSWORD

// Auth & guard scenarios must run unauthenticated without mutating shared admin.json
test.use({ storageState: { cookies: [], origins: [] } })

test.describe('e2e-auth-guards: Admin Auth, Guards, and 404', () => {
  test('S1 (AC1) positive: admin login and logout via UI', async ({ page }) => {
    test.skip(!email || !password, 'E2E_EMAIL and E2E_PASSWORD are required.')

    const errors = []
    page.on('pageerror', (err) => errors.push(err.message))

    await page.goto('/login')
    await page.locator('input[name="email"]').fill(email)
    await page.locator('input[name="password"]').fill(password)

    const loginResponsePromise = page.waitForResponse(
      (res) => res.url().endsWith('/login') && res.request().method() === 'POST'
    )

    await page.locator('#loginForm button[type="submit"]').click()
    const loginResponse = await loginResponsePromise

    expect(loginResponse.status()).toBeLessThan(400)
    await expect(page).toHaveURL(/\/admin\/dashboard/)

    // Trigger logout via header dropdown menu
    const logoutMenuTrigger = page
      .locator('header button, header [role="button"]')
      .last()
    await logoutMenuTrigger.click()
    await page.getByText(/logout/i).click()

    await expect(page).toHaveURL(/\/login/)
    expect(errors).toEqual([])
  })

  test('S2 (AC1) negative: invalid login returns 422/401 and unauthenticated /admin/dashboard redirects to /login', async ({
    page,
  }) => {
    // 1. Direct unauthenticated access to protected /admin/dashboard redirects to /login
    await page.goto('/admin/dashboard')
    await expect(page).toHaveURL(/\/login/)

    // 2. Invalid credentials on /login return 422 or 401 and stay on /login
    await page.locator('input[name="email"]').fill('invalid-e2e-user@example.com')
    await page.locator('input[name="password"]').fill('wrong-password-123')

    const loginResponsePromise = page.waitForResponse(
      (res) => res.url().endsWith('/login') && res.request().method() === 'POST'
    )

    await page.locator('#loginForm button[type="submit"]').click()
    const loginResponse = await loginResponsePromise

    expect([401, 422]).toContain(loginResponse.status())
    await expect(page).toHaveURL(/\/login/)
  })

  test('S3 (AC2) positive: forgot-password submits valid email format cleanly', async ({
    page,
  }) => {
    const errors = []
    page.on('pageerror', (err) => errors.push(err.message))

    // Stub password-email endpoint so test does not depend on external SMTP
    await page.route('**/api/v1/auth/password/email', async (route) => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ message: 'Mail sent successfully' }),
      })
    })

    await page.goto('/forgot-password')
    await page.locator('input[name="email"]').fill('admin@example.com')

    const resetRequestPromise = page.waitForRequest(
      (req) =>
        req.url().includes('/api/v1/auth/password/email') &&
        req.method() === 'POST'
    )

    await page.locator('#loginForm button[type="submit"]').click()
    const resetRequest = await resetRequestPromise

    expect(resetRequest.postDataJSON()).toMatchObject({
      email: 'admin@example.com',
    })
    expect(errors).toEqual([])
  })

  test('S4 (AC2) negative: forgot-password blocks empty/invalid email and API returns 422 for missing email', async ({
    page,
  }) => {
    await page.goto('/forgot-password')

    // Client-side Vuelidate blocks empty submission without firing API request
    let apiCalled = false
    await page.route('**/api/v1/auth/password/email', async (route) => {
      apiCalled = true
      await route.continue()
    })

    await page.locator('#loginForm button[type="submit"]').click()
    expect(apiCalled).toBe(false)
    await expect(page.locator('#loginForm')).toContainText(/required|field/i)

    // API-level negative check returns Laravel 422 shape
    await page.unroute('**/api/v1/auth/password/email')
    await page.goto('/login')
    const headers = await apiHeaders(page)
    const response = await page.request.post('/api/v1/auth/password/email', {
      data: { email: 'not-an-email' },
      headers,
    })

    expect(response.status()).toBe(422)
    const body = await response.json()
    expect(body).toMatchObject({
      message: expect.any(String),
      errors: expect.objectContaining({
        email: expect.any(Array),
      }),
    })
  })

  test('S5 (AC3) negative: unknown route returns 404 without uncaught errors', async ({
    page,
  }) => {
    const errors = []
    page.on('pageerror', (err) => errors.push(err.message))

    const response = await page.goto('/non-existent-route-e2e-check')

    expect(response.status()).toBe(404)
    await expect(page.locator('h1')).toContainText('404')
    expect(errors).toEqual([])
  })
})
