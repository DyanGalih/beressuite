const { test, expect } = require('@playwright/test')
const { apiHeaders, baseURL, seedCompany } = require('./helpers/api')

const companyId = process.env.E2E_COMPANY_ID

function uniqueSuffix() {
  return `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`
}

test.describe('e2e-customer-portal-public: Customer Portal, Public Links, PDF & Cron', () => {
  test.beforeEach(async ({ page }) => {
    test.skip(!companyId, 'E2E_COMPANY_ID is required for admin API/UI tests.')
    await seedCompany(page, companyId)
  })

  test('S18 (AC15) positive & negative: customer portal login, views & cross-company slug guard', async ({
    page,
    browser,
  }) => {
    const headers = await apiHeaders(page)
    const suffix = uniqueSuffix()
    const custEmail = `e2e-portal-${suffix}@example.test`
    const custPass = 'E2EPortalPass!2026'
    let customerId = null

    try {
      const compRes = await page.request.get('/api/v1/current-company', {
        headers,
      })
      expect(compRes.status()).toBe(200)
      const compBody = await compRes.json()
      const companySlug = compBody.data?.slug ?? compBody.slug ?? 'e2e-dummy-company'

      const custRes = await page.request.post('/api/v1/customers', {
        data: {
          name: `E2E Portal Cust ${suffix}`,
          email: custEmail,
          enable_portal: true,
          password: custPass,
        },
        headers,
      })
      expect([200, 201]).toContain(custRes.status())
      customerId = (await custRes.json()).data.id

      // Use isolated browser context for customer portal session
      const customerCtx = await browser.newContext({
        baseURL,
        storageState: { cookies: [], origins: [] },
      })
      const cPage = await customerCtx.newPage()

      try {
        // Negative: Invalid customer login is rejected
        await cPage.goto(`/${companySlug}/customer/login`)
        await cPage.locator('#loginForm input[type="email"]').fill(custEmail)
        await cPage.locator('#loginForm input[type="password"]').fill('wrong-pass')
        const badLoginPromise = cPage.waitForResponse(
          (res) =>
            res.url().includes(`/${companySlug}/customer/login`) &&
            res.request().method() === 'POST'
        )
        await cPage.locator('#loginForm button[type="submit"]').click()
        expect([401, 422]).toContain((await badLoginPromise).status())

        // Positive: Valid customer login navigates to portal dashboard & views
        await cPage.locator('#loginForm input[type="password"]').fill(custPass)
        const okLoginPromise = cPage.waitForResponse(
          (res) =>
            res.url().includes(`/${companySlug}/customer/login`) &&
            res.request().method() === 'POST'
        )
        await cPage.locator('#loginForm button[type="submit"]').click()
        expect((await okLoginPromise).status()).toBeLessThan(400)
        await expect(cPage).toHaveURL(
          new RegExp(`/${companySlug}/customer/dashboard`)
        )

        for (const subPath of [
          'invoices',
          'estimates',
          'payments',
          'settings/customer-profile',
          'settings/address-info',
        ]) {
          await cPage.goto(`/${companySlug}/customer/${subPath}`)
          await expect(cPage).toHaveURL(
            new RegExp(`/${companySlug}/customer/${subPath}`)
          )
        }

        // Negative: Accessing a non-existent company slug returns 404 or redirects away
        const otherRes = await cPage.goto('/non-existent-company-e2e/customer/dashboard')
        expect([302, 404]).toContain(otherRes.status())
      } finally {
        await customerCtx.close()
      }
    } finally {
      if (customerId !== null) {
        await page.request.post('/api/v1/customers/delete', {
          data: { ids: [customerId] },
          headers,
        })
      }
    }
  })

  test('S19 (AC15) positive & negative: PDF auth, invalid emailed token & /api/cron guard', async ({
    page,
    playwright,
  }) => {
    const headers = await apiHeaders(page)
    const suffix = uniqueSuffix()
    let customerId = null
    let invoiceId = null

    try {
      const custRes = await page.request.post('/api/v1/customers', {
        data: { name: `E2E PDF Cust ${suffix}` },
        headers,
      })
      expect([200, 201]).toContain(custRes.status())
      customerId = (await custRes.json()).data.id

      const nextNumRes = await page.request.get(
        '/api/v1/next-number?key=invoice',
        { headers }
      )
      const nextNum = (await nextNumRes.json()).nextNumber

      const invRes = await page.request.post('/api/v1/invoices', {
        data: {
          invoice_date: '2026-12-19',
          due_date: '2026-12-26',
          invoice_number: nextNum,
          customer_id: customerId,
          exchange_rate: 1,
          discount: 0,
          discount_type: 'fixed',
          discount_val: 0,
          sub_total: 1000,
          total: 1000,
          tax: 0,
          template_name: 'invoice1',
          items: [
            {
              name: `E2E PDF Item ${suffix}`,
              quantity: 1,
              price: 1000,
              discount_type: 'fixed',
              discount_val: 0,
              discount: 0,
              total: 1000,
              tax: 0,
            },
          ],
        },
        headers,
      })
      expect(invRes.status()).toBe(201)
      const invData = (await invRes.json()).data
      invoiceId = invData.id
      const uniqueHash = invData.unique_hash

      // Positive: Authenticated PDF endpoint returns 200 application/pdf
      const pdfRes = await page.request.get(`/invoices/pdf/${uniqueHash}`)
      expect(pdfRes.status()).toBe(200)
      expect(pdfRes.headers()['content-type']).toContain('application/pdf')

      // Unauthenticated checks
      const unauthCtx = await playwright.request.newContext({
        baseURL,
        storageState: { cookies: [], origins: [] },
      })
      try {
        // Negative: Unauthenticated PDF request is rejected or redirected to /login (never PDF)
        const unauthPdf = await unauthCtx.get(`/invoices/pdf/${uniqueHash}`)
        expect(unauthPdf.headers()['content-type'] || '').not.toContain('application/pdf')
        expect(
          [302, 401, 403].includes(unauthPdf.status()) ||
            unauthPdf.url().includes('/login')
        ).toBeTruthy()

        // Negative: Invalid emailed document token returns 404
        const badToken = await unauthCtx.get(
          '/customer/invoices/view/invalid-e2e-token-xyz'
        )
        expect(badToken.status()).toBe(404)

        // Negative: /api/cron without or with invalid token returns 401
        const noCron = await unauthCtx.get('/api/cron', {
          headers: { Accept: 'application/json' },
        })
        expect(noCron.status()).toBe(401)

        const badCron = await unauthCtx.get('/api/cron', {
          headers: {
            Accept: 'application/json',
            'x-authorization-token': 'invalid-cron-token',
          },
        })
        expect(badCron.status()).toBe(401)
      } finally {
        await unauthCtx.dispose()
      }
    } finally {
      if (invoiceId !== null) {
        await page.request.post('/api/v1/invoices/delete', {
          data: { ids: [invoiceId] },
          headers,
        })
      }
      if (customerId !== null) {
        await page.request.post('/api/v1/customers/delete', {
          data: { ids: [customerId] },
          headers,
        })
      }
    }
  })
})
