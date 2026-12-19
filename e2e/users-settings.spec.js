const { test, expect } = require('@playwright/test')
const { apiHeaders, baseURL, seedCompany } = require('./helpers/api')

const companyId = process.env.E2E_COMPANY_ID

function uniqueSuffix() {
  return `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`
}

test.describe('e2e-users-settings: Users, Roles/RBAC & Settings', () => {
  test.beforeEach(async ({ page }) => {
    test.skip(!companyId, 'E2E_COMPANY_ID is required for admin API/UI tests.')
    await seedCompany(page, companyId)
  })

  test('S15 (AC13) positive & negative: users & roles RBAC CRUD + 422/403 checks', async ({
    page,
    playwright,
  }) => {
    const headers = await apiHeaders(page)
    const suffix = uniqueSuffix()
    let roleId = null
    let userId = null
    let tokenId = null

    try {
      // Positive: Abilities & Roles endpoints + UI routes
      const abilitiesRes = await page.request.get('/api/v1/abilities', { headers })
      expect(abilitiesRes.status()).toBe(200)
      const abilitiesBody = await abilitiesRes.json()
      const firstAbility = (abilitiesBody.abilities ?? abilitiesBody.data ?? [])[0]

      const roleRes = await page.request.post('/api/v1/roles', {
        data: {
          name: `e2e-role-${suffix}`,
          abilities: firstAbility ? [firstAbility] : [],
        },
        headers,
      })
      expect([200, 201]).toContain(roleRes.status())
      const roleBody = await roleRes.json()
      roleId = roleBody.role?.id ?? roleBody.data?.id

      await page.goto('/admin/settings/roles-settings')
      await expect(page).toHaveURL(/\/admin\/settings\/roles-settings/)

      // Positive: Create user & verify users UI routes
      const userRes = await page.request.post('/api/v1/users', {
        data: {
          name: `E2E User ${suffix}`,
          email: `e2e-user-${suffix}@example.test`,
          password: 'E2EUserPass!2026',
          companies: [{ id: Number(companyId), role: `e2e-role-${suffix}` }],
        },
        headers,
      })
      expect([200, 201]).toContain(userRes.status())
      userId = (await userRes.json()).data.id

      await page.goto('/admin/users')
      await expect(page).toHaveURL(/\/admin\/users/)
      await page.goto('/admin/users/create')
      await expect(page).toHaveURL(/\/admin\/users\/create/)
      await page.goto(`/admin/users/${userId}/edit`)
      await expect(page).toHaveURL(new RegExp(`/admin/users/${userId}/edit`))

      // Negative: Duplicate / invalid email returns 422
      const dupRes = await page.request.post('/api/v1/users', {
        data: {
          name: 'Dup User',
          email: `e2e-user-${suffix}@example.test`,
          password: 'E2EUserPass!2026',
          companies: [{ id: Number(companyId), role: `e2e-role-${suffix}` }],
        },
        headers,
      })
      expect(dupRes.status()).toBe(422)
      expect((await dupRes.json()).errors).toHaveProperty('email')

      // Negative: Restricted-ability Bearer token is denied (403) on unrelated write endpoint
      const tokensIdxRes = await page.request.get('/api/v1/api-tokens', { headers })
      expect(tokensIdxRes.status()).toBe(200)
      const availableMap = (await tokensIdxRes.json()).available_abilities || {}
      const available = Array.isArray(availableMap)
        ? availableMap
        : Object.keys(availableMap)
      const readAbility = available.find((a) => String(a).includes('read')) || available[0]

      if (readAbility) {
        const tokRes = await page.request.post('/api/v1/api-tokens', {
          data: {
            name: `e2e-scoped-${suffix}`,
            abilities: [readAbility],
          },
          headers,
        })
        expect(tokRes.status()).toBe(201)
        const tokBody = await tokRes.json()
        tokenId = tokBody.data.id

        const scopedCtx = await playwright.request.newContext({ baseURL })
        try {
          const deniedRes = await scopedCtx.post('/api/v1/customers', {
            data: { name: 'Should Be Denied' },
            headers: {
              Accept: 'application/json',
              Authorization: `Bearer ${tokBody.plain_text_token}`,
              company: companyId,
            },
          })
          expect(deniedRes.status()).toBe(403)
        } finally {
          await scopedCtx.dispose()
        }
      }
    } finally {
      if (tokenId !== null) {
        await page.request.delete(`/api/v1/api-tokens/${tokenId}`, { headers })
      }
      if (userId !== null) {
        await page.request.post('/api/v1/users/delete', {
          data: { ids: [userId] },
          headers,
        })
      }
      if (roleId != null) {
        await page.request.delete(`/api/v1/roles/${roleId}`, { headers })
      }
    }
  })

  test('S16 (AC14) positive & negative: core/reference settings & API tokens lifecycle + 422/401', async ({
    page,
    playwright,
  }) => {
    const headers = await apiHeaders(page)
    const suffix = uniqueSuffix()
    let taxTypeId = null
    let noteId = null
    let tokenId = null

    try {
      // Positive: Visit core & reference settings routes
      for (const path of [
        '/admin/settings/account-settings',
        '/admin/settings/company-info',
        '/admin/settings/preferences',
        '/admin/settings/customization',
        '/admin/settings/notifications',
        '/admin/settings/tax-types',
        '/admin/settings/notes',
        '/admin/settings/payment-mode',
        '/admin/settings/custom-fields',
        '/admin/settings/exchange-rate-provider',
        '/admin/settings/api-tokens',
      ]) {
        await page.goto(path)
        await expect(page).toHaveURL(new RegExp(path))
      }

      // Positive: Tax Type & Note CRUD
      const taxRes = await page.request.post('/api/v1/tax-types', {
        data: { name: `E2E Tax ${suffix}`, percent: 5 },
        headers,
      })
      expect([200, 201]).toContain(taxRes.status())
      taxTypeId = (await taxRes.json()).data?.id ?? (await taxRes.json()).taxType?.id

      const noteRes = await page.request.post('/api/v1/notes', {
        data: { name: `E2E Note ${suffix}`, type: 'Invoice', notes: 'E2E body' },
        headers,
      })
      expect([200, 201]).toContain(noteRes.status())
      noteId = (await noteRes.json()).data?.id ?? (await noteRes.json()).note?.id

      // Positive: API Token create, rotate, revoke + Negative: revoked token returns 401
      const tokensIdxRes = await page.request.get('/api/v1/api-tokens', { headers })
      const availableMap = (await tokensIdxRes.json()).available_abilities || {}
      const abilities = Array.isArray(availableMap)
        ? availableMap
        : Object.keys(availableMap)
      const tokRes = await page.request.post('/api/v1/api-tokens', {
        data: { name: `e2e-token-${suffix}`, abilities: [abilities[0]] },
        headers,
      })
      expect(tokRes.status()).toBe(201)
      const tokBody = await tokRes.json()
      tokenId = tokBody.data.id

      const rotRes = await page.request.post(
        `/api/v1/api-tokens/${tokenId}/rotate`,
        { headers }
      )
      expect(rotRes.status()).toBe(200)
      const rotBody = await rotRes.json()
      const rotatedPlain = rotBody.plain_text_token
      tokenId = rotBody.data?.id ?? tokenId

      await page.request.delete(`/api/v1/api-tokens/${tokenId}`, { headers })
      tokenId = null

      const revokedCtx = await playwright.request.newContext({ baseURL })
      try {
        const unauthRes = await revokedCtx.get('/api/v1/customers', {
          headers: {
            Accept: 'application/json',
            Authorization: `Bearer ${rotatedPlain}`,
            company: companyId,
          },
        })
        expect(unauthRes.status()).toBe(401)
      } finally {
        await revokedCtx.dispose()
      }

      // Negative: Invalid tax-type & api-token payloads return 422
      const badTax = await page.request.post('/api/v1/tax-types', {
        data: {},
        headers,
      })
      expect(badTax.status()).toBe(422)

      const badTok = await page.request.post('/api/v1/api-tokens', {
        data: {},
        headers,
      })
      expect(badTok.status()).toBe(422)
    } finally {
      if (tokenId !== null) {
        await page.request.delete(`/api/v1/api-tokens/${tokenId}`, { headers })
      }
      if (noteId != null) {
        await page.request.delete(`/api/v1/notes/${noteId}`, { headers })
      }
      if (taxTypeId != null) {
        await page.request.delete(`/api/v1/tax-types/${taxTypeId}`, { headers })
      }
    }
  })

  test('S17 (AC14) positive & negative: infra settings safe contracts (mail, disk, backup)', async ({
    page,
  }) => {
    const headers = await apiHeaders(page)

    for (const path of [
      '/admin/settings/mail-configuration',
      '/admin/settings/file-disk',
      '/admin/settings/backup',
    ]) {
      await page.goto(path)
      await expect(page).toHaveURL(new RegExp(path))
    }

    // Positive: Read-only infra endpoints (backups is disabled/403 by design)
    expect((await page.request.get('/api/v1/mail/drivers', { headers })).status()).toBe(200)
    expect((await page.request.get('/api/v1/disk/drivers', { headers })).status()).toBe(200)
    expect((await page.request.get('/api/v1/backups', { headers })).status()).toBe(403)

    // Negative: Invalid mail/disk payloads return 422 without mutating .env
    const badMail = await page.request.post('/api/v1/mail/config', {
      data: {},
      headers,
    })
    expect(badMail.status()).toBe(422)

    const badDisk = await page.request.post('/api/v1/disks', {
      data: {},
      headers,
    })
    expect(badDisk.status()).toBe(422)
  })
})
