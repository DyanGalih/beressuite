const { test, expect } = require('@playwright/test')
const {
  beat,
  caption,
  highlight,
  intro,
  outro,
  pointer,
  reattach,
} = require('./helpers/demo')

const companyId = process.env.E2E_COMPANY_ID

async function showStep(page, target, text, click = false) {
  await expect(target).toBeVisible()
  await highlight(target)
  const box = await target.boundingBox()
  if (box) {
    await pointer(page, box.x + box.width / 2, box.y + box.height / 2, {
      click,
    })
  }
  await caption(page, text)
  await beat()
}

test.describe('e2e-demo: Narrated Walkthrough', () => {
  test.beforeEach(async ({ page }) => {
    test.skip(!companyId, 'E2E_COMPANY_ID is required for demo walkthrough.')
    await page.addInitScript((id) => {
      window.localStorage.setItem('selectedCompany', id)
    }, companyId)
  })

  test('Walkthrough: Dashboard, Customers, Items, Invoices & Reports', async ({
    page,
  }) => {
    await page.goto('/admin/dashboard')
    await expect(page).toHaveURL(/\/admin\/dashboard/)

    await intro(page, {
      key: 'E2E-DEMO',
      title: 'BeresSuite Core Features Walkthrough',
      points: [
        'AC4: Admin Dashboard & Global Search',
        'AC5: Customers list & creation view',
        'AC6: Items list & creation view',
        'AC7: Invoices list & creation view',
        'AC1: Invoice customer selection',
        'AC2: Estimate customer selection',
        'AC12: Reports overview',
      ],
    })
    await beat()

    // Step 1: Dashboard
    const searchBox = page.getByPlaceholder(/search/i).first()
    await showStep(
      page,
      searchBox,
      'Step 1 (AC4): Verify Admin Dashboard loaded and global search input is ready.'
    )

    // Step 2: Customers
    const customersLink = page.getByRole('link', { name: 'Customers' }).first()
    await showStep(
      page,
      customersLink,
      'Step 2 (AC5): Navigate to Customers list.',
      true
    )
    await customersLink.click()
    await expect(page).toHaveURL(/\/admin\/customers/)
    await reattach(page)
    await beat()

    // Step 3: Items
    const itemsLink = page.getByRole('link', { name: 'Items' }).first()
    await showStep(
      page,
      itemsLink,
      'Step 3 (AC6): Navigate to Items catalog.',
      true
    )
    await itemsLink.click()
    await expect(page).toHaveURL(/\/admin\/items/)
    await reattach(page)
    await beat()

    // Step 4: Invoices
    const invoicesLink = page.getByRole('link', { name: 'Invoices', exact: true }).first()
    await showStep(
      page,
      invoicesLink,
      'Step 4 (AC7): Navigate to Invoices list.',
      true
    )
    await invoicesLink.click()
    await expect(page).toHaveURL(/\/admin\/invoices/)
    await reattach(page)
    await beat()

    // Scenario S1 (AC1): show the invoice customer picker used by the creation test.
    await page.goto('/admin/invoices/create')
    const invoiceCustomerButton = page.getByRole('button', { name: /new customer/i })
    await showStep(
      page,
      invoiceCustomerButton,
      'Step 5 (AC1): Open invoice customer search; the existing full-name title identifies the result even when visible text is truncated.',
      true
    )
    await invoiceCustomerButton.click()
    await expect(page.locator('input[placeholder="Search"][icon="search"]')).toBeVisible()
    await reattach(page)
    await beat()

    // Scenario S2 (AC2): show the estimate customer picker used by the creation test.
    await page.goto('/admin/estimates/create')
    const estimateCustomerButton = page.getByRole('button', { name: /new customer/i })
    await showStep(
      page,
      estimateCustomerButton,
      'Step 6 (AC2): Open estimate customer search; the selection remains a real UI interaction and uses the existing title-backed result.',
      true
    )
    await estimateCustomerButton.click()
    await expect(page.locator('input[placeholder="Search"][icon="search"]')).toBeVisible()
    await reattach(page)
    await beat()

    // Step 5: Reports
    const reportsLink = page.getByRole('link', { name: 'Reports' }).first()
    await showStep(
      page,
      reportsLink,
      'Step 7 (AC12): Navigate to Reports overview.',
      true
    )
    await reportsLink.click()
    await expect(page).toHaveURL(/\/admin\/reports/)
    await reattach(page)
    await beat()

    await outro(page, [
      'Verified Admin Dashboard & Search (AC4)',
      'Verified Customers navigation (AC5)',
      'Verified Items navigation (AC6)',
      'Verified Invoices navigation (AC7)',
      'Verified Invoice customer selection surface (AC1)',
      'Verified Estimate customer selection surface (AC2)',
      'Verified Reports navigation (AC12)',
    ])
    await beat()
  })
})
