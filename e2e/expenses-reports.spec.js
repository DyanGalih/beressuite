const { test, expect } = require('@playwright/test')
const { apiHeaders, baseURL, seedCompany } = require('./helpers/api')

const companyId = process.env.E2E_COMPANY_ID

function uniqueSuffix() {
  return `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`
}

test.describe('e2e-expenses-reports: Expenses, Categories & Reports', () => {
  test.beforeEach(async ({ page }) => {
    test.skip(!companyId, 'E2E_COMPANY_ID is required for admin API/UI tests.')
    await seedCompany(page, companyId)
  })

  test('S13 (AC11) positive & negative: expense categories & expenses CRUD + 422/MIME validation', async ({
    page,
  }) => {
    const headers = await apiHeaders(page)
    const suffix = uniqueSuffix()
    let categoryId = null
    let expenseId = null

    try {
      // Positive: Create expense category and verify settings page
      const catRes = await page.request.post('/api/v1/categories', {
        data: { name: `E2E Category ${suffix}`, description: 'E2E test' },
        headers,
      })
      expect([200, 201]).toContain(catRes.status())
      categoryId = (await catRes.json()).data.id

      await page.goto('/admin/settings/expense-category')
      await expect(page).toHaveURL(/\/admin\/settings\/expense-category/)

      // Fetch a valid currency_id for expense creation
      const currRes = await page.request.get('/api/v1/currencies?limit=1', {
        headers,
      })
      expect(currRes.status()).toBe(200)
      const currencyId = (await currRes.json()).data[0].id

      // Positive: Create expense and verify list & edit UI routes
      const expRes = await page.request.post('/api/v1/expenses', {
        data: {
          expense_date: '2026-12-19',
          expense_category_id: categoryId,
          amount: 2500,
          currency_id: currencyId,
          exchange_rate: 1,
          notes: `E2E Expense ${suffix}`,
        },
        headers,
      })
      expect([200, 201]).toContain(expRes.status())
      expenseId = (await expRes.json()).data.id

      await page.goto('/admin/expenses')
      await expect(page).toHaveURL(/\/admin\/expenses/)
      await page.goto(`/admin/expenses/${expenseId}/edit`)
      await expect(page).toHaveURL(new RegExp(`/admin/expenses/${expenseId}/edit`))

      // Negative: Missing required fields returns 422
      const invalidRes = await page.request.post('/api/v1/expenses', {
        data: {},
        headers,
      })
      expect(invalidRes.status()).toBe(422)
      expect(await invalidRes.json()).toMatchObject({
        message: expect.any(String),
        errors: expect.any(Object),
      })

      // Negative: Disallowed receipt MIME/extension returns 422
      const badMimeRes = await page.request.post('/api/v1/expenses', {
        multipart: {
          expense_date: '2026-12-19',
          expense_category_id: String(categoryId),
          amount: '100',
          currency_id: String(currencyId),
          exchange_rate: '1',
          attachment_receipt: {
            name: 'malicious.sh',
            mimeType: 'application/x-sh',
            buffer: Buffer.from('#!/bin/sh\necho hi\n'),
          },
        },
        headers,
      })
      expect(badMimeRes.status()).toBe(422)
      expect((await badMimeRes.json()).errors).toHaveProperty(
        'attachment_receipt'
      )
    } finally {
      if (expenseId !== null) {
        await page.request.post('/api/v1/expenses/delete', {
          data: { ids: [expenseId] },
          headers,
        })
      }
      if (categoryId !== null) {
        await page.request.delete(`/api/v1/categories/${categoryId}`, {
          headers,
        })
      }
    }
  })

  test('S14 (AC12) positive & negative: reports UI loads and invalid/unauth report endpoints are rejected', async ({
    page,
    playwright,
  }) => {
    const errors = []
    page.on('pageerror', (err) => errors.push(err.message))

    await page.goto('/admin/reports')
    await expect(page).toHaveURL(/\/admin\/reports/)

    // Switch across report tabs if rendered
    for (const tabText of [
      /sales/i,
      /profit/i,
      /expenses/i,
      /tax/i,
    ]) {
      const tab = page.getByText(tabText).first()
      if (await tab.isVisible()) {
        await tab.click()
      }
    }

    // Negative: Invalid company hash on report endpoint returns 403 or 404
    const headers = await apiHeaders(page)
    const invalidHashRes = await page.request.get(
      '/reports/sales/customers/invalid-hash-e2e',
      { headers }
    )
    expect([403, 404]).toContain(invalidHashRes.status())

    // Negative: Unauthenticated requests to report & expense endpoints are rejected
    const unauthContext = await playwright.request.newContext({ baseURL })
    try {
      const unauthExpRes = await unauthContext.get('/api/v1/expenses', {
        headers: { Accept: 'application/json' },
      })
      expect(unauthExpRes.status()).toBe(401)

      const unauthRepRes = await unauthContext.get(
        '/reports/sales/customers/invalid-hash-e2e',
        { headers: { Accept: 'application/json' }, maxRedirects: 0 }
      )
      expect([302, 401, 403, 404]).toContain(unauthRepRes.status())
    } finally {
      await unauthContext.dispose()
    }
    expect(errors).toEqual([])
  })
})
