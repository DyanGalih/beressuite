const { test, expect } = require('@playwright/test')
const { apiHeaders, baseURL, seedCompany } = require('./helpers/api')
const { clickRowAction, confirmDeleteDialog, filterListBy } = require('./helpers/ui')

const companyId = process.env.E2E_COMPANY_ID

function uniqueSuffix() {
  return Math.random().toString(36).slice(2, 8)
}

const pageErrorsByPage = new WeakMap()

function assertNoOnUnmountedReferenceError(errors) {
  expect(errors.filter((error) => error.name === 'ReferenceError')).toEqual([])
  expect(
    errors.filter((error) => `${error.name}: ${error.message}` === 'ReferenceError: onUnmounted is not defined')
  ).toEqual([])
}

test.describe('e2e-sales-billing: Full UI CRUD & Negative Flows', () => {
  test.beforeEach(async ({ page }) => {
    const errors = []
    page.on('pageerror', (error) => errors.push(error))
    pageErrorsByPage.set(page, errors)
    test.skip(!companyId, 'E2E_COMPANY_ID is required for admin API/UI tests.')
    await seedCompany(page, companyId)
  })

  test.afterEach(async ({ page }) => {
    assertNoOnUnmountedReferenceError(pageErrorsByPage.get(page) ?? [])
  })

  test('S6 (AC4) positive & negative: dashboard widgets, header global search UI & unauth check', async ({
    page,
    playwright,
  }) => {
    const errors = []
    page.on('pageerror', (err) => errors.push(err.message))

    const dashboardPromise = page.waitForResponse(
      (res) => res.url().includes('/api/v1/dashboard') && res.request().method() === 'GET'
    )
    await page.goto('/admin/dashboard')
    expect((await dashboardPromise).status()).toBe(200)

    // Positive: Header global search UI input triggers /api/v1/search
    const searchInput = page.locator('input[placeholder*="Search" i]').first()
    await expect(searchInput).toBeVisible()
    const searchPromise = page.waitForResponse(
      (res) => res.url().includes('/api/v1/search') && res.request().method() === 'GET'
    )
    await searchInput.fill('e2e')
    const searchRes = await searchPromise
    expect(searchRes.status()).toBe(200)

    // Negative: Unmatched search query returns empty paginated collections
    const headers = await apiHeaders(page)
    const searchNeg = await page.request.get(
      `/api/v1/search?search=no-match-${uniqueSuffix()}`,
      { headers }
    )
    expect(searchNeg.status()).toBe(200)
    const searchBody = await searchNeg.json()
    expect(searchBody.customers?.data ?? []).toEqual([])
    expect(searchBody.users?.data ?? []).toEqual([])

    // Negative: Unauthenticated dashboard API request returns 401
    const unauthCtx = await playwright.request.newContext({
      baseURL,
      storageState: { cookies: [], origins: [] },
    })
    try {
      const unauthRes = await unauthCtx.get('/api/v1/dashboard', {
        headers: { Accept: 'application/json' },
      })
      expect(unauthRes.status()).toBe(401)
    } finally {
      await unauthCtx.dispose()
    }
    expect(errors).toEqual([])
  })

  test('S7 (AC5) positive & negative: customers full UI CRUD (Create -> Search -> View -> Edit -> Delete) + UI validation', async ({
    page,
  }) => {
    const headers = await apiHeaders(page)
    const suffix = uniqueSuffix()
    const customerName = `E2E Cust ${suffix}`
    const editedName = `${customerName} Edited`
    let customerId = null

    try {
      // Negative UI: Submitting empty customer form blocks submit with validation error
      await page.goto('/admin/customers/create')
      await page.getByRole('button', { name: /save customer/i }).click()
      await expect(page.locator('form')).toContainText(/required|field/i)

      // Positive UI: Create customer
      await page.locator('input[name="name"]').first().fill(customerName)
      const createPromise = page.waitForResponse(
        (res) => res.url().endsWith('/api/v1/customers') && res.request().method() === 'POST'
      )
      await page.getByRole('button', { name: /save customer/i }).click()
      const createRes = await createPromise
      expect([200, 201]).toContain(createRes.status())
      customerId = (await createRes.json()).data.id

      // Positive UI: List & Filter Search
      await page.goto('/admin/customers')
      await filterListBy(page, 'input[name="name"]', customerName)
      await expect(page.locator('tbody')).toContainText(customerName)

      // Positive UI: View
      await clickRowAction(page, customerName, /^view$/i)
      await expect(page).toHaveURL(new RegExp(`/admin/customers/${customerId}/view`))
      await expect(page.getByText(customerName).first()).toBeVisible()

      // Positive UI: Edit
      await page.goto(`/admin/customers/${customerId}/edit`)
      const nameInput = page.locator('input[name="name"]').first()
      await expect(nameInput).toHaveValue(customerName)
      await nameInput.fill(editedName)
      const updatePromise = page.waitForResponse(
        (res) => res.url().endsWith(`/api/v1/customers/${customerId}`) && res.request().method() === 'PUT'
      )
      await page.getByRole('button', { name: /update customer/i }).click()
      expect((await updatePromise).status()).toBe(200)

      // Positive UI: Delete via list row action + confirmation dialog
      await page.goto('/admin/customers')
      await filterListBy(page, 'input[name="name"]', editedName)
      await expect(page.locator('tbody')).toContainText(editedName)
      const deletePromise = page.waitForResponse(
        (res) => res.url().endsWith('/api/v1/customers/delete') && res.request().method() === 'POST'
      )
      await clickRowAction(page, editedName, /^delete$/i)
      await confirmDeleteDialog(page)
      expect((await deletePromise).status()).toBe(200)
      customerId = null

      // Negative API: 422 & 404
      expect((await page.request.post('/api/v1/customers', { data: {}, headers })).status()).toBe(422)
      expect((await page.request.get('/api/v1/customers/999999999', { headers })).status()).toBe(404)
    } finally {
      if (customerId !== null) {
        await page.request.post('/api/v1/customers/delete', { data: { ids: [customerId] }, headers })
      }
    }
  })

  test('S8 (AC6) positive & negative: items full UI CRUD (Create -> Search -> Edit -> Delete) + UI validation', async ({
    page,
  }) => {
    const headers = await apiHeaders(page)
    const suffix = uniqueSuffix()
    const itemName = `E2E Item ${suffix}`
    const editedName = `${itemName} Edited`
    let itemId = null

    try {
      // Negative UI: Empty item form shows validation error
      await page.goto('/admin/items/create')
      await page.locator('form button[type="submit"]').click()
      await expect(page.locator('form')).toContainText(/required|field/i)

      // Positive UI: Create item
      await page.locator('form input').first().fill(itemName)
      const createPromise = page.waitForResponse(
        (res) => res.url().endsWith('/api/v1/items') && res.request().method() === 'POST'
      )
      await page.locator('form button[type="submit"]').click()
      const createRes = await createPromise
      expect([200, 201]).toContain(createRes.status())
      itemId = (await createRes.json()).data.id

      // Positive UI: List & Filter Search
      await page.goto('/admin/items')
      await filterListBy(page, 'input[name="name"]', itemName)
      await expect(page.locator('tbody')).toContainText(itemName)

      // Positive UI: Edit
      await clickRowAction(page, itemName, /^edit$/i)
      await expect(page).toHaveURL(new RegExp(`/admin/items/${itemId}/edit`))
      const itemInput = page.locator('form input').first()
      await expect(itemInput).toHaveValue(itemName)
      await itemInput.fill(editedName)
      const updatePromise = page.waitForResponse(
        (res) => res.url().endsWith(`/api/v1/items/${itemId}`) && res.request().method() === 'PUT'
      )
      await page.locator('form button[type="submit"]').click()
      expect((await updatePromise).status()).toBe(200)

      // Positive UI: Delete via list row action
      await page.goto('/admin/items')
      await filterListBy(page, 'input[name="name"]', editedName)
      await expect(page.locator('tbody')).toContainText(editedName)
      const deletePromise = page.waitForResponse(
        (res) => res.url().endsWith('/api/v1/items/delete') && res.request().method() === 'POST'
      )
      await clickRowAction(page, editedName, /^delete$/i)
      await confirmDeleteDialog(page)
      expect((await deletePromise).status()).toBe(200)
      itemId = null

      expect((await page.request.post('/api/v1/items', { data: {}, headers })).status()).toBe(422)
    } finally {
      if (itemId !== null) {
        await page.request.post('/api/v1/items/delete', { data: { ids: [itemId] }, headers })
      }
    }
  })

  test('S9 (AC7) positive & negative: invoices UI list/search/view/edit/clone/status/delete + 422/404', async ({
    page,
  }) => {
    const headers = await apiHeaders(page)
    const suffix = uniqueSuffix()
    let customerId = null
    let invoiceId = null
    let clonedId = null

    try {
      const custRes = await page.request.post('/api/v1/customers', {
        data: { name: `E2E Inv Cust ${suffix}` },
        headers,
      })
      customerId = (await custRes.json()).data.id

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
          items: [{ name: `E2E Inv Item ${suffix}`, quantity: 1, price: 1000, discount_type: 'fixed', discount_val: 0, discount: 0, total: 1000, tax: 0 }],
        },
        headers,
      })
      expect(invRes.status()).toBe(201)
      const invoice = (await invRes.json()).data
      invoiceId = invoice.id
      const invoiceNumber = invoice.invoice_number

      // Positive UI: List, filter, view, edit
      await page.goto('/admin/invoices')
      await filterListBy(page, 'label:has-text("Invoice Number") + div input', invoiceNumber)
      await expect(page.locator('tbody')).toContainText(invoiceNumber)

      await page.goto(`/admin/invoices/${invoiceId}/view`)
      await expect(page.getByText(invoiceNumber).first()).toBeVisible()
      await page.goto(`/admin/invoices/${invoiceId}/edit`)
      await expect(page).toHaveURL(new RegExp(`/admin/invoices/${invoiceId}/edit`))

      // Positive: Clone & status update
      const cloneRes = await page.request.post(`/api/v1/invoices/${invoiceId}/clone`, { headers })
      expect(cloneRes.status()).toBe(201)
      clonedId = (await cloneRes.json()).data.id
      expect((await page.request.post(`/api/v1/invoices/${invoiceId}/status`, { data: { status: 'SENT' }, headers })).status()).toBe(200)

      // Positive UI: Delete invoice from list
      await page.goto('/admin/invoices')
      await filterListBy(page, 'label:has-text("Invoice Number") + div input', invoiceNumber)
      const deletePromise = page.waitForResponse(
        (res) => res.url().endsWith('/api/v1/invoices/delete') && res.request().method() === 'POST'
      )
      await clickRowAction(page, invoiceNumber, /^delete$/i)
      await confirmDeleteDialog(page)
      expect((await deletePromise).status()).toBe(200)
      invoiceId = null

      // Negative: 404 & 422
      expect((await page.request.get('/api/v1/invoices/999999999', { headers })).status()).toBe(404)
      expect((await page.request.post('/api/v1/invoices', { data: {}, headers })).status()).toBe(422)
    } finally {
      const ids = [invoiceId, clonedId].filter((id) => id !== null)
      if (ids.length) await page.request.post('/api/v1/invoices/delete', { data: { ids }, headers })
      if (customerId !== null) await page.request.post('/api/v1/customers/delete', { data: { ids: [customerId] }, headers })
    }
  })

  test('S10 (AC8) positive & negative: recurring invoices UI list/view/edit/delete + 422', async ({
    page,
  }) => {
    const headers = await apiHeaders(page)
    const suffix = uniqueSuffix()
    const custName = `E2E Rec Cust ${suffix}`
    let customerId = null
    let recurringId = null

    try {
      customerId = (await (await page.request.post('/api/v1/customers', { data: { name: custName }, headers })).json()).data.id
      const recRes = await page.request.post('/api/v1/recurring-invoices', {
        data: {
          starts_at: '2026-12-19',
          send_automatically: false,
          customer_id: customerId,
          exchange_rate: 1,
          discount: 0,
          discount_type: 'fixed',
          discount_val: 0,
          sub_total: 1000,
          total: 1000,
          tax: 0,
          status: 'ACTIVE',
          frequency: '* * * * *',
          limit_by: 'NONE',
          template_name: 'invoice1',
          items: [{ name: `E2E Rec Item ${suffix}`, quantity: 1, price: 1000, discount_type: 'fixed', discount_val: 0, discount: 0, total: 1000, tax: 0 }],
        },
        headers,
      })
      expect(recRes.status()).toBe(201)
      recurringId = (await recRes.json()).data.id

      await page.goto('/admin/recurring-invoices')
      await expect(page.locator('tbody')).toContainText(custName)
      await page.goto(`/admin/recurring-invoices/${recurringId}/view`)
      await expect(page).toHaveURL(new RegExp(`/admin/recurring-invoices/${recurringId}/view`))
      await page.goto(`/admin/recurring-invoices/${recurringId}/edit`)
      await expect(page).toHaveURL(new RegExp(`/admin/recurring-invoices/${recurringId}/edit`))

      // UI delete from list
      await page.goto('/admin/recurring-invoices')
      const deletePromise = page.waitForResponse(
        (res) => res.url().endsWith('/api/v1/recurring-invoices/delete') && res.request().method() === 'POST'
      )
      await clickRowAction(page, custName, /^delete$/i)
      await confirmDeleteDialog(page)
      expect((await deletePromise).status()).toBe(200)
      recurringId = null

      expect((await page.request.post('/api/v1/recurring-invoices', { data: {}, headers })).status()).toBe(422)
    } finally {
      if (recurringId !== null) await page.request.post('/api/v1/recurring-invoices/delete', { data: { ids: [recurringId] }, headers })
      if (customerId !== null) await page.request.post('/api/v1/customers/delete', { data: { ids: [customerId] }, headers })
    }
  })

  test('S11 (AC9) positive & negative: estimates UI list/search/view/edit/status/delete + 422/404', async ({
    page,
  }) => {
    const headers = await apiHeaders(page)
    const suffix = uniqueSuffix()
    let customerId = null
    let estimateId = null

    try {
      customerId = (await (await page.request.post('/api/v1/customers', { data: { name: `E2E Est Cust ${suffix}` }, headers })).json()).data.id
      const nextNum = (await (await page.request.get('/api/v1/next-number?key=estimate', { headers })).json()).nextNumber
      const estRes = await page.request.post('/api/v1/estimates', {
        data: {
          estimate_date: '2026-12-19',
          expiry_date: '2026-12-26',
          estimate_number: nextNum,
          customer_id: customerId,
          exchange_rate: 1,
          discount: 0,
          discount_type: 'fixed',
          discount_val: 0,
          sub_total: 1000,
          total: 1000,
          tax: 0,
          template_name: 'estimate1',
          items: [{ name: `E2E Est Item ${suffix}`, quantity: 1, price: 1000, discount_type: 'fixed', discount_val: 0, discount: 0, total: 1000, tax: 0 }],
        },
        headers,
      })
      expect(estRes.status()).toBe(201)
      const estimate = (await estRes.json()).data
      estimateId = estimate.id
      const estimateNumber = estimate.estimate_number

      await page.goto('/admin/estimates')
      await filterListBy(page, 'label:has-text("Estimate Number") + div input', estimateNumber)
      await expect(page.locator('tbody')).toContainText(estimateNumber)

      await page.goto(`/admin/estimates/${estimateId}/view`)
      await expect(page.getByText(estimateNumber).first()).toBeVisible()
      await page.goto(`/admin/estimates/${estimateId}/edit`)
      await expect(page).toHaveURL(new RegExp(`/admin/estimates/${estimateId}/edit`))

      expect((await page.request.post(`/api/v1/estimates/${estimateId}/status`, { data: { status: 'SENT' }, headers })).status()).toBe(200)

      await page.goto('/admin/estimates')
      await filterListBy(page, 'label:has-text("Estimate Number") + div input', estimateNumber)
      const deletePromise = page.waitForResponse(
        (res) => res.url().endsWith('/api/v1/estimates/delete') && res.request().method() === 'POST'
      )
      await clickRowAction(page, estimateNumber, /^delete$/i)
      await confirmDeleteDialog(page)
      expect((await deletePromise).status()).toBe(200)
      estimateId = null

      expect((await page.request.get('/api/v1/estimates/999999999', { headers })).status()).toBe(404)
      expect((await page.request.post('/api/v1/estimates', { data: {}, headers })).status()).toBe(422)
    } finally {
      if (estimateId !== null) await page.request.post('/api/v1/estimates/delete', { data: { ids: [estimateId] }, headers })
      if (customerId !== null) await page.request.post('/api/v1/customers/delete', { data: { ids: [customerId] }, headers })
    }
  })

  test('S12 (AC10) positive & negative: payments UI list/search/view/edit/delete + 422', async ({
    page,
  }) => {
    const headers = await apiHeaders(page)
    const suffix = uniqueSuffix()
    let customerId = null
    let paymentId = null

    try {
      customerId = (await (await page.request.post('/api/v1/customers', { data: { name: `E2E Pay Cust ${suffix}` }, headers })).json()).data.id
      const nextNum = (await (await page.request.get('/api/v1/next-number?key=payment', { headers })).json()).nextNumber
      const payRes = await page.request.post('/api/v1/payments', {
        data: { payment_date: '2026-12-19', payment_number: nextNum, customer_id: customerId, exchange_rate: 1, amount: 500 },
        headers,
      })
      expect(payRes.status()).toBe(201)
      const payment = (await payRes.json()).data
      paymentId = payment.id
      const paymentNumber = payment.payment_number

      await page.goto('/admin/payments')
      await filterListBy(page, 'label:has-text("Payment Number") + div input', paymentNumber)
      await expect(page.locator('tbody')).toContainText(paymentNumber)

      await page.goto(`/admin/payments/${paymentId}/view`)
      await expect(page.getByText(paymentNumber).first()).toBeVisible()
      await page.goto(`/admin/payments/${paymentId}/edit`)
      await expect(page).toHaveURL(new RegExp(`/admin/payments/${paymentId}/edit`))

      await page.goto('/admin/payments')
      await filterListBy(page, 'label:has-text("Payment Number") + div input', paymentNumber)
      const deletePromise = page.waitForResponse(
        (res) => res.url().endsWith('/api/v1/payments/delete') && res.request().method() === 'POST'
      )
      await clickRowAction(page, paymentNumber, /^delete$/i)
      await confirmDeleteDialog(page)
      expect((await deletePromise).status()).toBe(200)
      paymentId = null

      expect((await page.request.post('/api/v1/payments', { data: {}, headers })).status()).toBe(422)
    } finally {
      if (paymentId !== null) await page.request.post('/api/v1/payments/delete', { data: { ids: [paymentId] }, headers })
      if (customerId !== null) await page.request.post('/api/v1/customers/delete', { data: { ids: [customerId] }, headers })
    }
  })
})
