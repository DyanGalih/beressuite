const { test: setup, expect } = require('@playwright/test')

const authFile = 'playwright/.auth/admin.json'

setup('authenticate admin', async ({ request }) => {
  const email = process.env.E2E_EMAIL
  const password = process.env.E2E_PASSWORD

  if (!email || !password) {
    throw new Error('E2E_EMAIL and E2E_PASSWORD are required for UI E2E tests.')
  }

  const csrfResponse = await request.get('/sanctum/csrf-cookie')
  expect(csrfResponse.ok()).toBeTruthy()

  const state = await request.storageState()
  const csrfCookie = state.cookies.find((cookie) => cookie.name === 'XSRF-TOKEN')

  if (!csrfCookie) {
    throw new Error('Laravel did not issue an XSRF-TOKEN cookie.')
  }

  const loginResponse = await request.post('/login', {
    data: {
      email,
      password,
      remember: '',
    },
    headers: {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      'X-XSRF-TOKEN': decodeURIComponent(csrfCookie.value),
    },
  })

  if (!loginResponse.ok()) {
    throw new Error(`Laravel session login failed with HTTP ${loginResponse.status()}.`)
  }

  await request.storageState({ path: authFile })
})
