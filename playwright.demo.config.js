const path = require('node:path')
const baseConfig = require('./playwright.config')
const { CI_INDICATORS } = require('./e2e/helpers/demo')

if (CI_INDICATORS.some((name) => process.env[name])) {
  throw new Error('playwright.demo.config.js is refused in CI')
}

const outputDir =
  process.env.E2E_VIDEO_DIR || path.resolve(__dirname, '../docs/e2e/videos')
const slowMo = Number(process.env.E2E_DEMO_SLOW_MO || 0)

module.exports = {
  ...baseConfig,
  timeout: slowMo > 0 ? 120_000 : baseConfig.timeout,
  fullyParallel: false,
  workers: 1,
  outputDir,
  use: {
    ...baseConfig.use,
    viewport: { width: 1280, height: 720 },
    video: {
      mode: 'on',
      size: { width: 1280, height: 720 },
    },
    ...(slowMo > 0 ? { launchOptions: { slowMo } } : {}),
  },
}
