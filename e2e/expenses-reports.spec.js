const { test, expect } = require('@playwright/test')
const { apiHeaders, baseURL, seedCompany } = require('./helpers/api')
const { clickRowAction, confirmDeleteDialog } = require('./helpers/ui')

const companyId = process.env.E2E_COMPANY_ID

function uniqueSuffix() {
  return Math.random().toString(36).slice(2, 8)
}

test.describe('e2e-expenses-reports: Full UI CRUD & Reports', () => {
  test.beforeEach(async ({ page }) => {
    test.skip(!companyId, 'E2E_COMPANY_ID is required for admin API/UI tests.')
    await seedCompany(page, companyId)
  })

  test('S13 (AC11) positive & negative: expense categories UI CRUD & expenses UI list/edit/delete + 422/MIME', async ({
    page,
  }) => {
    const headers = await apiHeaders(page)
    const suffix = uniqueSuffix()
    const catName = `E2E Cat ${suffix}`
    const catEdited = `${catName} Ed`
    let categoryId = null
    let expenseId = null

    try {
      // Positive UI: Create Expense Category via Settings UI modal
      await page.goto('/admin/settings/expense-category')
      await page.getByRole('button', { name: /add new category/i }).click()
      const modal = page.locator('[role="dialog"]').last()
      await expect(modal).toBeVisible()
      await modal.locator('input').first().fill(catName)

      const catCreatePromise = page.waitForResponse(
        (res) => res.url().endsWith('/api/v1/categories') && res.request().method() === 'POST'
      )
      await modal.getByRole('button', { name: /save/i }).click()
      const catRes = await catCreatePromise
      expect([200, 201]).toContain(catRes.status())
      categoryId = (await catRes.json()).data.id
      await page.reload()
      await expect(page.locator('tbody')).toContainText(catName)

      // Positive UI: Edit Expense Category via row action
      await clickRowAction(page, catName, /^edit$/i)
      const editModal = page.locator('[role="dialog"]').last()
      await expect(editModal).toBeVisible()
      const editInput = editModal.locator('input').first()
      await expect(editInput).toHaveValue(catName)
      await editInput.fill(catEdited)
      const catUpdatePromise = page.waitForResponse(
        (res) => res.url().endsWith(`/api/v1/categories/${categoryId}`) && res.request().method() === 'PUT'
      )
      await editModal.getByRole('button', { name: /update/i }).click()
      expect((await catUpdatePromise).status()).toBe(200)
      await expect(page.locator('tbody')).toContainText(catEdited)

      // Negative UI: Empty expense form blocks submit with validation error
      await page.goto('/admin/expenses/create')
      await page.getByRole('button', { name: /save expense/i }).click()
      await expect(page.locator('form').first()).toContainText(/required|field/i)

      // Fetch currency_id & create expense fixture, then verify list, edit & UI delete
      const currRes = await page.request.get('/api/v1/currencies?limit=1', { headers })
      const currencyId = (await currRes.json()).data[0].id
      const expRes = await page.request.post('/api/v1/expenses', {
        data: {
          expense_date: '2026-12-19',
          expense_category_id: categoryId,
          amount: 2500,
          currency_id: currencyId,
          exchange_rate: 1,
          notes: `E2E Exp ${suffix}`,
        },
        headers,
      })
      expect([200, 201]).toContain(expRes.status())
      expenseId = (await expRes.json()).data.id

      await page.goto('/admin/expenses')
      await expect(page.locator('tbody')).toContainText(catEdited)
      await clickRowAction(page, catEdited, /^edit$/i)
      await expect(page).toHaveURL(new RegExp(`/admin/expenses/${expenseId}/edit`))

      // UI delete expense from list
      await page.goto('/admin/expenses')
      const expDelPromise = page.waitForResponse(
        (res) => res.url().endsWith('/api/v1/expenses/delete') && res.request().method() === 'POST'
      )
      await clickRowAction(page, catEdited, /^delete$/i)
      await confirmDeleteDialog(page)
      expect((await expDelPromise).status()).toBe(200)
      expenseId = null

      // UI delete expense category from settings list
      await page.goto('/admin/settings/expense-category')
      const catDelPromise = page.waitForResponse(
        (res) => res.url().endsWith(`/api/v1/categories/${categoryId}`) && res.request().method() === 'DELETE'
      )
      await clickRowAction(page, catEdited, /^delete$/i)
      await confirmDeleteDialog(page)
      expect((await catDelPromise).status()).toBe(200)
      categoryId = null

      // Negative API: 422 & disallowed receipt MIME
      expect((await page.request.post('/api/v1/expenses', { data: {}, headers })).status()).toBe(422)
      const tempCat = await page.request.post('/api/v1/categories', { data: { name: `Tmp ${suffix}` }, headers })
      const tempCatId = (await tempCat.json()).data.id
      try {
        const badMimeRes = await page.request.post('/api/v1/expenses', {
          multipart: {
            expense_date: '2026-12-19',
            expense_category_id: String(tempCatId),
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
      } finally {
        await page.request.delete(`/api/v1/categories/${tempCatId}`, { headers })
      }
    } finally {
      if (expenseId !== null) await page.request.post('/api/v1/expenses/delete', { data: { ids: [expenseId] }, headers })
      if (categoryId !== null) await page.request.delete(`/api/v1/categories/${categoryId}`, { headers })
    }
  })

  test('S14 (AC12) positive & negative: reports UI tabs load and invalid/unauth endpoints are rejected', async ({
    page,
    playwright,
  }) => {
    const errors = []
    page.on('pageerror', (err) => errors.push(err.message))

    await page.goto('/admin/reports')
    await expect(page).toHaveURL(/\/admin\/reports/)

    for (const tabText of [/sales/i, /profit/i, /expenses/i, /tax/i]) {
      const tab = page.getByText(tabText).first()
      if (await tab.isVisible()) await tab.click()
    }

    const headers = await apiHeaders(page)
    expect([403, 404]).toContain((await page.request.get('/reports/sales/customers/invalid-hash-e2e', { headers })).status())

    const unauthCtx = await playwright.request.newContext({
      baseURL,
      storageState: { cookies: [], origins: [] },
    })
    try {
      expect((await unauthCtx.get('/api/v1/expenses', { headers: { Accept: 'application/json' } })).status()).toBe(401)
      expect([302, 401, 403, 404]).toContain(
        (await unauthCtx.get('/reports/sales/customers/invalid-hash-e2e', { headers: { Accept: 'application/json' }, maxRedirects: 0 })).status()
      )
    } finally {
      await unauthCtx.dispose()
    }
    expect(errors).toEqual([])
  })
})
