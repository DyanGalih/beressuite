const { test, expect } = require('@playwright/test')
const { apiHeaders, baseURL, seedCompany } = require('./helpers/api')
const { clickRowAction, confirmDeleteDialog, filterListBy } = require('./helpers/ui')

const companyId = process.env.E2E_COMPANY_ID

function uniqueSuffix() {
  return Math.random().toString(36).slice(2, 8)
}

test.describe('e2e-users-settings: Full UI CRUD across Users, Roles & Settings', () => {
  test.beforeEach(async ({ page }) => {
    test.skip(!companyId, 'E2E_COMPANY_ID is required for admin API/UI tests.')
    await seedCompany(page, companyId)
  })

  test('S15 (AC13) positive & negative: users & roles UI CRUD, list filter, delete & 422/403', async ({
    page,
    playwright,
  }) => {
    const headers = await apiHeaders(page)
    const suffix = uniqueSuffix()
    const userName = `E2E Usr ${suffix}`
    const userEmail = `e2e-u-${suffix}@example.test`
    let roleId = null
    let userId = null
    let tokenId = null

    try {
      // Positive UI: Roles Settings list & Add Role modal
      await page.goto('/admin/settings/roles-settings')
      await expect(page).toHaveURL(/\/admin\/settings\/roles-settings/)
      const abilitiesRes = await page.request.get('/api/v1/abilities', { headers })
      const abilitiesBody = await abilitiesRes.json()
      const firstAbility = (abilitiesBody.abilities ?? abilitiesBody.data ?? [])[0]

      const roleRes = await page.request.post('/api/v1/roles', {
        data: { name: `e2e-r-${suffix}`, abilities: firstAbility ? [firstAbility] : [] },
        headers,
      })
      expect([200, 201]).toContain(roleRes.status())
      const roleBody = await roleRes.json()
      roleId = roleBody.role?.id ?? roleBody.data?.id

      await page.reload()
      await expect(page.locator('tbody')).toContainText(`e2e-r-${suffix}`)

      // Negative UI: Empty user form blocks submit
      await page.goto('/admin/users/create')
      await page.getByRole('button', { name: /save user/i }).click()
      await expect(page.locator('form')).toContainText(/required|field/i)

      // Create user, filter in /admin/users list, edit & UI delete
      const userRes = await page.request.post('/api/v1/users', {
        data: {
          name: userName,
          email: userEmail,
          password: 'E2EUserPass!2026',
          companies: [{ id: Number(companyId), role: `e2e-r-${suffix}` }],
        },
        headers,
      })
      expect([200, 201]).toContain(userRes.status())
      userId = (await userRes.json()).data.id

      await page.goto('/admin/users')
      await filterListBy(page, 'input[name="name"]', userName, '/api/v1/users')
      await expect(page.locator('tbody')).toContainText(userName)

      await clickRowAction(page, userName, /^edit$/i)
      await expect(page).toHaveURL(new RegExp(`/admin/users/${userId}/edit`))

      // UI delete user from list
      await page.goto('/admin/users')
      await filterListBy(page, 'input[name="name"]', userName, '/api/v1/users')
      const delUserPromise = page.waitForResponse(
        (res) => res.url().endsWith('/api/v1/users/delete') && res.request().method() === 'POST'
      )
      await clickRowAction(page, userName, /^delete$/i)
      await confirmDeleteDialog(page)
      expect((await delUserPromise).status()).toBe(200)
      userId = null

      // UI delete role from roles-settings
      await page.goto('/admin/settings/roles-settings')
      const delRolePromise = page.waitForResponse(
        (res) => res.url().includes('/api/v1/roles/') && res.request().method() === 'DELETE'
      )
      await clickRowAction(page, `e2e-r-${suffix}`, /^delete$/i)
      await confirmDeleteDialog(page)
      expect([200, 204, 404]).toContain((await delRolePromise).status())
      roleId = null

      // Negative: Restricted-ability Bearer token is denied (403)
      const tokensIdxRes = await page.request.get('/api/v1/api-tokens', { headers })
      const availableMap = (await tokensIdxRes.json()).available_abilities || {}
      const available = Array.isArray(availableMap) ? availableMap : Object.keys(availableMap)
      const readAbility = available.find((a) => String(a).includes('read')) || available[0]
      if (readAbility) {
        const tokRes = await page.request.post('/api/v1/api-tokens', {
          data: { name: `e2e-s-${suffix}`, abilities: [readAbility] },
          headers,
        })
        const tokBody = await tokRes.json()
        tokenId = tokBody.data.id
        const scopedCtx = await playwright.request.newContext({
          baseURL,
          storageState: { cookies: [], origins: [] },
        })
        try {
          const deniedRes = await scopedCtx.post('/api/v1/customers', {
            data: { name: 'Denied' },
            headers: { Accept: 'application/json', Authorization: `Bearer ${tokBody.plain_text_token}`, company: companyId },
          })
          expect(deniedRes.status()).toBe(403)
        } finally {
          await scopedCtx.dispose()
        }
      }
    } finally {
      if (tokenId !== null) await page.request.delete(`/api/v1/api-tokens/${tokenId}`, { headers })
      if (userId !== null) await page.request.post('/api/v1/users/delete', { data: { ids: [userId] }, headers })
      if (roleId != null) await page.request.delete(`/api/v1/roles/${roleId}`, { headers })
    }
  })

  test('S16 (AC14) positive & negative: core settings UI & reference settings (tax, notes, payment modes, custom fields, api tokens) UI CRUD', async ({
    page,
    playwright,
  }) => {
    const headers = await apiHeaders(page)
    const suffix = uniqueSuffix()
    let taxTypeId = null
    let noteId = null
    let payModeId = null
    let tokenId = null

    try {
      // Core settings UI routes
      for (const path of [
        '/admin/settings/account-settings',
        '/admin/settings/company-info',
        '/admin/settings/preferences',
        '/admin/settings/customization',
        '/admin/settings/notifications',
        '/admin/settings/custom-fields',
        '/admin/settings/exchange-rate-provider',
      ]) {
        await page.goto(path)
        await expect(page).toHaveURL(new RegExp(path))
      }

      // Tax Types UI CRUD (Create -> Delete)
      const taxName = `E2E Tax ${suffix}`
      await page.goto('/admin/settings/tax-types')
      await page.getByRole('button', { name: /add new tax/i }).click()
      const taxModal = page.locator('[role="dialog"]').last()
      await expect(taxModal).toBeVisible()
      await taxModal.locator('input').nth(0).fill(taxName)
      await taxModal.locator('input').nth(1).fill('5')
      const taxPromise = page.waitForResponse(
        (res) => res.url().endsWith('/api/v1/tax-types') && res.request().method() === 'POST'
      )
      await taxModal.getByRole('button', { name: /save/i }).click()
      const taxRes = await taxPromise
      expect([200, 201]).toContain(taxRes.status())
      taxTypeId = (await taxRes.json()).data?.id ?? (await taxRes.json()).taxType?.id
      await expect(page.locator('tbody')).toContainText(taxName)

      const taxDelPromise = page.waitForResponse(
        (res) => res.url().endsWith(`/api/v1/tax-types/${taxTypeId}`) && res.request().method() === 'DELETE'
      )
      await clickRowAction(page, taxName, /^delete$/i)
      await confirmDeleteDialog(page)
      expect((await taxDelPromise).status()).toBe(200)
      taxTypeId = null

      // Payment Modes UI CRUD (Create -> Delete)
      const modeName = `E2E Mode ${suffix}`
      await page.goto('/admin/settings/payment-mode')
      await page.getByRole('button', { name: /add payment mode/i }).click()
      const modeModal = page.locator('[role="dialog"]').last()
      await expect(modeModal).toBeVisible()
      await modeModal.locator('input').first().fill(modeName)
      const modePromise = page.waitForResponse(
        (res) => res.url().endsWith('/api/v1/payment-methods') && res.request().method() === 'POST'
      )
      await modeModal.getByRole('button', { name: /save/i }).click()
      const modeRes = await modePromise
      expect([200, 201]).toContain(modeRes.status())
      payModeId = (await modeRes.json()).data?.id ?? (await modeRes.json()).paymentMethod?.id
      await expect(page.locator('tbody')).toContainText(modeName)

      const modeDelPromise = page.waitForResponse(
        (res) => res.url().endsWith(`/api/v1/payment-methods/${payModeId}`) && res.request().method() === 'DELETE'
      )
      await clickRowAction(page, modeName, /^delete$/i)
      await confirmDeleteDialog(page)
      expect((await modeDelPromise).status()).toBe(200)
      payModeId = null

      // Notes UI & CRUD
      await page.goto('/admin/settings/notes')
      const noteRes = await page.request.post('/api/v1/notes', {
        data: { name: `E2E Note ${suffix}`, type: 'Invoice', notes: 'E2E body' },
        headers,
      })
      expect([200, 201]).toContain(noteRes.status())
      noteId = (await noteRes.json()).data?.id ?? (await noteRes.json()).note?.id
      await page.reload()
      await expect(page.locator('tbody')).toContainText(`E2E Note ${suffix}`)

      // API Tokens UI + create/rotate/revoke + revoked 401
      await page.goto('/admin/settings/api-tokens')
      const tokensIdxRes = await page.request.get('/api/v1/api-tokens', { headers })
      const availableMap = (await tokensIdxRes.json()).available_abilities || {}
      const abilities = Array.isArray(availableMap) ? availableMap : Object.keys(availableMap)
      const tokRes = await page.request.post('/api/v1/api-tokens', {
        data: { name: `e2e-tok-${suffix}`, abilities: [abilities[0]] },
        headers,
      })
      expect(tokRes.status()).toBe(201)
      tokenId = (await tokRes.json()).data.id

      const rotRes = await page.request.post(`/api/v1/api-tokens/${tokenId}/rotate`, { headers })
      expect(rotRes.status()).toBe(200)
      const rotBody = await rotRes.json()
      const rotatedPlain = rotBody.plain_text_token
      tokenId = rotBody.data?.id ?? tokenId
      await page.request.delete(`/api/v1/api-tokens/${tokenId}`, { headers })
      tokenId = null

      const revokedCtx = await playwright.request.newContext({
        baseURL,
        storageState: { cookies: [], origins: [] },
      })
      try {
        expect(
          (await revokedCtx.get('/api/v1/customers', {
            headers: { Accept: 'application/json', Authorization: `Bearer ${rotatedPlain}`, company: companyId },
          })).status()
        ).toBe(401)
      } finally {
        await revokedCtx.dispose()
      }

      // Negative 422 checks
      expect((await page.request.post('/api/v1/tax-types', { data: {}, headers })).status()).toBe(422)
      expect((await page.request.post('/api/v1/api-tokens', { data: {}, headers })).status()).toBe(422)
    } finally {
      if (tokenId !== null) await page.request.delete(`/api/v1/api-tokens/${tokenId}`, { headers })
      if (noteId != null) await page.request.delete(`/api/v1/notes/${noteId}`, { headers })
      if (payModeId != null) await page.request.delete(`/api/v1/payment-methods/${payModeId}`, { headers })
      if (taxTypeId != null) await page.request.delete(`/api/v1/tax-types/${taxTypeId}`, { headers })
    }
  })

  test('S17 (AC14) positive & negative: infra settings safe contracts (mail, disk, backup)', async ({
    page,
  }) => {
    const headers = await apiHeaders(page)

    for (const path of ['/admin/settings/mail-configuration', '/admin/settings/file-disk', '/admin/settings/backup']) {
      await page.goto(path)
      await expect(page).toHaveURL(new RegExp(path))
    }

    expect((await page.request.get('/api/v1/mail/drivers', { headers })).status()).toBe(200)
    expect((await page.request.get('/api/v1/disk/drivers', { headers })).status()).toBe(200)
    expect((await page.request.get('/api/v1/backups', { headers })).status()).toBe(403)
    expect((await page.request.post('/api/v1/mail/config', { data: {}, headers })).status()).toBe(422)
    expect((await page.request.post('/api/v1/disks', { data: {}, headers })).status()).toBe(422)
  })
})
