const { test, expect } = require('@playwright/test')
const { apiHeaders, baseURL, seedCompany } = require('./helpers/api')

const companyId = process.env.E2E_COMPANY_ID

function uniqueSuffix() {
  return Math.random().toString(36).slice(2, 8)
}

test.describe('e2e-customer-portal-public: Customer Portal UI, Public Links, PDF & Cron', () => {
  test.beforeEach(async ({ page }) => {
    test.skip(!companyId, 'E2E_COMPANY_ID is required for admin API/UI tests.')
    await seedCompany(page, companyId)
  })

  test('S18 (AC15) positive & negative: customer portal login, 5-menu UI navigation, profile update & slug guard', async ({
    page,
    browser,
  }) => {
    const headers = await apiHeaders(page)
    const suffix = uniqueSuffix()
    const custName = `E2E Port ${suffix}`
    const custEmail = `e2e-portal-${suffix}@example.test`
    const custPass = 'E2EPortalPass!2026'
    let customerId = null

    try {
      const compBody = await (await page.request.get('/api/v1/current-company', { headers })).json()
      const companySlug = compBody.data?.slug ?? compBody.slug ?? 'e2e-dummy-company'

      const custRes = await page.request.post('/api/v1/customers', {
        data: { name: custName, email: custEmail, enable_portal: true, password: custPass },
        headers,
      })
      expect([200, 201]).toContain(custRes.status())
      customerId = (await custRes.json()).data.id

      const customerCtx = await browser.newContext({
        baseURL,
        storageState: { cookies: [], origins: [] },
      })
      const cPage = await customerCtx.newPage()

      try {
        // Negative: Invalid customer login
        await cPage.goto(`/${companySlug}/customer/login`)
        await cPage.locator('#loginForm input[type="email"]').fill(custEmail)
        await cPage.locator('#loginForm input[type="password"]').fill('wrong-pass')
        const badLoginPromise = cPage.waitForResponse(
          (res) => res.url().includes(`/${companySlug}/customer/login`) && res.request().method() === 'POST'
        )
        await cPage.locator('#loginForm button[type="submit"]').click()
        expect([401, 422]).toContain((await badLoginPromise).status())

        // Positive: Valid login -> all 5 customer portal menus
        await cPage.locator('#loginForm input[type="password"]').fill(custPass)
        const okLoginPromise = cPage.waitForResponse(
          (res) => res.url().includes(`/${companySlug}/customer/login`) && res.request().method() === 'POST'
        )
        await cPage.locator('#loginForm button[type="submit"]').click()
        expect((await okLoginPromise).status()).toBeLessThan(400)
        await expect(cPage).toHaveURL(new RegExp(`/${companySlug}/customer/dashboard`))

        for (const subPath of ['invoices', 'estimates', 'payments', 'settings/customer-profile', 'settings/address-info']) {
          await cPage.goto(`/${companySlug}/customer/${subPath}`)
          await expect(cPage).toHaveURL(new RegExp(`/${companySlug}/customer/${subPath}`))
        }

        // Positive UI: Update customer profile on settings/customer-profile
        await cPage.goto(`/${companySlug}/customer/settings/customer-profile`)
        const saveBtn = cPage.getByRole('button', { name: /save/i }).first()
        await expect(saveBtn).toBeVisible()
        const profPromise = cPage.waitForResponse(
          (res) => res.url().includes('/customer/profile') && res.request().method() === 'POST'
        )
        await saveBtn.click()
        expect([200, 201]).toContain((await profPromise).status())

        // Negative: Non-existent company slug returns 404 or redirects away
        const otherRes = await cPage.goto('/non-existent-company-e2e/customer/dashboard')
        expect([302, 404]).toContain(otherRes.status())
      } finally {
        await customerCtx.close()
      }
    } finally {
      if (customerId !== null) {
        await page.request.post('/api/v1/customers/delete', { data: { ids: [customerId] }, headers })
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
      customerId = (await (await page.request.post('/api/v1/customers', { data: { name: `E2E PDF ${suffix}` }, headers })).json()).data.id
      const nextNum = (await (await page.request.get('/api/v1/next-number?key=invoice', { headers })).json()).nextNumber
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
          items: [{ name: `E2E PDF Item ${suffix}`, quantity: 1, price: 1000, discount_type: 'fixed', discount_val: 0, discount: 0, total: 1000, tax: 0 }],
        },
        headers,
      })
      expect(invRes.status()).toBe(201)
      const invData = (await invRes.json()).data
      invoiceId = invData.id

      const pdfRes = await page.request.get(`/invoices/pdf/${invData.unique_hash}`)
      expect(pdfRes.status()).toBe(200)
      expect(pdfRes.headers()['content-type']).toContain('application/pdf')

      const unauthCtx = await playwright.request.newContext({
        baseURL,
        storageState: { cookies: [], origins: [] },
      })
      try {
        const unauthPdf = await unauthCtx.get(`/invoices/pdf/${invData.unique_hash}`)
        expect(unauthPdf.headers()['content-type'] || '').not.toContain('application/pdf')
        expect([302, 401, 403].includes(unauthPdf.status()) || unauthPdf.url().includes('/login')).toBeTruthy()
        expect((await unauthCtx.get('/customer/invoices/view/invalid-e2e-token-xyz')).status()).toBe(404)
        expect((await unauthCtx.get('/api/cron', { headers: { Accept: 'application/json' } })).status()).toBe(401)
        expect((await unauthCtx.get('/api/cron', { headers: { Accept: 'application/json', 'x-authorization-token': 'invalid' } })).status()).toBe(401)
      } finally {
        await unauthCtx.dispose()
      }
    } finally {
      if (invoiceId !== null) await page.request.post('/api/v1/invoices/delete', { data: { ids: [invoiceId] }, headers })
      if (customerId !== null) await page.request.post('/api/v1/customers/delete', { data: { ids: [customerId] }, headers })
    }
  })
})
