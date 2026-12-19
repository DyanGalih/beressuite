const { expect } = require('@playwright/test')

/**
 * Open the list page filter bar if collapsed and fill a named input.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string} selector
 * @param {string} value
 */
async function filterListBy(page, selector, value, apiPath) {
  const filterBtn = page.getByRole('button', { name: /filter/i }).first()
  if (await filterBtn.isVisible()) {
    const input = page.locator(selector).first()
    if (!(await input.isVisible())) {
      await filterBtn.click()
    }
    await expect(input).toBeVisible()
    if (apiPath) {
      const resPromise = page.waitForResponse(
        (res) => res.url().includes(apiPath) && res.request().method() === 'GET'
      )
      await input.fill(value)
      await resPromise
    } else {
      await input.fill(value)
    }
  }
}

/**
 * Trigger row action menu (View / Edit / Delete) for a table row matching text.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string | RegExp} rowText
 * @param {string | RegExp} actionName
 */
async function clickRowAction(page, rowText, actionName) {
  const row = page.locator('tbody tr', { hasText: rowText }).first()
  await expect(row).toBeVisible()
  await row.locator('td').last().locator('button').first().click()
  const item = page.getByRole('menuitem', { name: actionName }).first()
  await expect(item).toBeVisible()
  await item.click()
}

/**
 * Confirm deletion in Crater's BaseDialog ("Ok").
 *
 * @param {import('@playwright/test').Page} page
 */
async function confirmDeleteDialog(page) {
  const okBtn = page.getByRole('button', { name: /^ok$/i }).last()
  await expect(okBtn).toBeVisible()
  await okBtn.click()
}

module.exports = {
  clickRowAction,
  confirmDeleteDialog,
  filterListBy,
}
