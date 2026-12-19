const { test, expect } = require('@playwright/test')

const companyId = process.env.E2E_COMPANY_ID
const baseURL = process.env.E2E_BASE_URL || 'http://127.0.0.1:8000'

async function apiHeaders(page) {
  const xsrfCookie = (await page.context().cookies()).find(
    (cookie) => cookie.name === 'XSRF-TOKEN'
  )

  return {
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
    'X-XSRF-TOKEN': xsrfCookie
      ? decodeURIComponent(xsrfCookie.value)
      : undefined,
    Origin: baseURL,
    Referer: `${baseURL}/admin/dashboard`,
    company: companyId,
  }
}

test.describe('estimate creation', () => {
  test.beforeEach(() => {
    test.skip(!companyId, 'E2E_COMPANY_ID is required for admin API requests.')
  })

  test('E1 valid estimate creation keeps root JSON and returns 201', async ({
    page,
  }) => {
    const headers = await apiHeaders(page)
    const customerResponse = await page.request.get(
      '/api/v1/customers?limit=100',
      { headers }
    )
    const itemResponse = await page.request.get('/api/v1/items?limit=1', {
      headers,
    })

    expect(customerResponse.ok()).toBeTruthy()
    expect(itemResponse.ok()).toBeTruthy()

    const customer = (await customerResponse.json()).data.find(
      (candidate) => candidate.currency_id
    )
    const item = (await itemResponse.json()).data[0]

    expect(customer).toBeTruthy()
    expect(item).toBeTruthy()

    // The SPA resolves the active company from localStorage (Ls.get in axios);
    // the API-login storage state never seeds it, so without this the UI would
    // fall back to the admin's first company instead of E2E_COMPANY_ID.
    await page.addInitScript((id) => {
      window.localStorage.setItem('selectedCompany', id)
    }, companyId)
    const bootstrapResponse = page.waitForResponse(
      (response) =>
        response.url().includes('/api/v1/bootstrap') && response.ok()
    )
    await page.goto('/admin/estimates/create')
    await bootstrapResponse
    await page.getByRole('button', { name: /new customer/i }).click()
    await page
      .locator('input[placeholder="Search"][icon="search"]')
      .fill(customer.name)
    const customerOption = page
      .getByRole('listitem')
      .filter({ has: page.getByTitle(customer.name, { exact: true }) })
      .last()
    await expect(customerOption).toBeVisible()
    await customerOption.click()

    const itemSearch = page.locator('table.item-table input').first()
    await itemSearch.click()
    await itemSearch.fill(item.name)
    await expect(page.getByText(item.name, { exact: true }).last()).toBeVisible()
    await page.getByText(item.name, { exact: true }).last().click()
    const itemPrice = page
      .locator('table.item-table table tbody > tr')
      .first()
      .locator('td')
      .nth(2)
      .getByRole('textbox')
    await itemPrice.fill('0')
    await itemPrice.fill('100')
    await itemPrice.press('Tab')

    const requestPromise = page.waitForRequest(
      (request) =>
        request.url().endsWith('/api/v1/estimates') &&
        request.method() === 'POST'
    )
    const responsePromise = page.waitForResponse(
      (response) =>
        response.url().endsWith('/api/v1/estimates') &&
        response.request().method() === 'POST'
    )

    await page.getByRole('button', { name: /save estimate/i }).click()

    let createdEstimateId = null

    try {
      const [request, response] = await Promise.all([
        requestPromise,
        responsePromise,
      ])
      const payload = request.postDataJSON()
      const createdEstimate = await response.json()
      createdEstimateId = createdEstimate.data.id

      expect(payload).toMatchObject({
        customer_id: customer.id,
        estimate_date: expect.any(String),
        template_name: expect.any(String),
        items: expect.any(Array),
      })
      expect(payload).not.toHaveProperty('id')
      expect(payload).not.toHaveProperty('customer')
      expect(payload).not.toHaveProperty('fields')
      expect(payload).not.toHaveProperty('selectedNote')
      expect(payload).not.toHaveProperty('selectedCurrency')
      expect(request.headers()['content-type']).toContain('application/json')
      expect(request.headers().accept).toContain('application/json')
      expect(request.headers().company).toBe(companyId)
      expect(response.status()).toBe(201)
      await expect(page).toHaveURL(/\/admin\/estimates\/\d+\/view/)
    } finally {
      if (createdEstimateId !== null) {
        const cleanup = await page.request.post('/api/v1/estimates/delete', {
          data: { ids: [createdEstimateId] },
          headers,
        })
        expect(cleanup.ok()).toBeTruthy()
      }
    }
  })

  test('E2 missing estimate fields returns the Laravel 422 error shape', async ({
    page,
  }) => {
    const response = await page.request.post('/api/v1/estimates', {
      data: {},
      headers: await apiHeaders(page),
    })

    expect(response.status()).toBe(422)
    const body = await response.json()

    expect(body).toMatchObject({
      message: expect.any(String),
      errors: expect.any(Object),
    })
  })
})
