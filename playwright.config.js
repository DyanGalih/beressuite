const { defineConfig, devices } = require('@playwright/test')
const fs = require('node:fs')

if (typeof process.loadEnvFile === 'function' && fs.existsSync('.env.e2e')) {
  process.loadEnvFile('.env.e2e')
}

const baseURL = process.env.E2E_BASE_URL || 'http://127.0.0.1:8000'
const serverUrl = new URL(baseURL)
const authFile = 'playwright/.auth/admin.json'

module.exports = defineConfig({
  testDir: './e2e',
  timeout: 30_000,
  fullyParallel: true,
  forbidOnly: !!process.env.CI,
  retries: 0,
  reporter: 'list',
  use: {
    baseURL,
    trace: 'retain-on-failure',
  },
  webServer: {
    command: `php artisan serve --host=${serverUrl.hostname} --port=${serverUrl.port || '8000'}`,
    url: baseURL,
    reuseExistingServer: !process.env.CI,
    timeout: 120_000,
  },
  projects: [
    {
      name: 'setup',
      testMatch: /.*\.setup\.js/,
    },
    {
      name: 'chromium',
      use: { ...devices['Desktop Chrome'], storageState: authFile },
      dependencies: ['setup'],
    },
  ],
})
