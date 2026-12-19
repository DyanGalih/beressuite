const baseURL = process.env.E2E_BASE_URL || 'http://127.0.0.1:8000'

/**
 * Build XSRF and company-scoped headers for Laravel Sanctum API calls.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string | undefined} companyId
 */
async function apiHeaders(page, companyId = process.env.E2E_COMPANY_ID) {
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
    ...(companyId ? { company: companyId } : {}),
  }
}

/**
 * Seed active company in localStorage before SPA bootstrap.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string | undefined} companyId
 */
async function seedCompany(page, companyId = process.env.E2E_COMPANY_ID) {
  if (!companyId) return
  await page.addInitScript((id) => {
    window.localStorage.setItem('selectedCompany', id)
  }, companyId)
}

module.exports = {
  apiHeaders,
  baseURL,
  seedCompany,
}
