import path from 'node:path'
import { spawnSync } from 'node:child_process'
import { createRequire } from 'node:module'

process.env.E2E_DEMO = '1'
process.env.E2E_DEMO_PAUSE = process.env.E2E_DEMO_PAUSE || '500'

const require = createRequire(import.meta.url)
const {
  attestLocalTerminal,
  assertDemoAllowed,
  composeEvidencePath,
  ensureEvidenceDir,
} = require('../e2e/helpers/demo.js')

attestLocalTerminal()
assertDemoAllowed()

const evidenceRoot = path.resolve(process.cwd(), '../docs/e2e/videos')
const stamp = new Date().toISOString().replace(/[:.]/g, '-')
const runDir = composeEvidencePath(evidenceRoot, 'e2e', 'demo', 'local', stamp)
await ensureEvidenceDir(runDir, evidenceRoot)

const args = process.argv.slice(2)
const result = spawnSync(
  'npx',
  ['playwright', 'test', '--config=playwright.demo.config.js', ...args],
  {
    stdio: 'inherit',
    env: {
      ...process.env,
      E2E_VIDEO_DIR: runDir,
    },
  }
)

process.exit(result.status ?? 1)
