const fs = require('node:fs/promises')
const { existsSync } = require('node:fs')
const path = require('node:path')

const CI_INDICATORS = [
  'CI',
  'CONTINUOUS_INTEGRATION',
  'BUILD_NUMBER',
  'GITHUB_ACTIONS',
  'GITLAB_CI',
  'JENKINS_URL',
]

const DEMO = process.env.E2E_DEMO === '1'
const CONFIGURED_PAUSE = process.env.E2E_DEMO_PAUSE
  ? Number(process.env.E2E_DEMO_PAUSE)
  : null

const demoEnabled = () => DEMO

function assertDemoAllowed() {
  if (!DEMO) return
  if (CI_INDICATORS.some((name) => process.env[name])) {
    throw new Error('demo mode is refused in CI')
  }
}

/**
 * Terminal attestation runs in the process that launched the runner, not in a worker.
 */
function attestLocalTerminal() {
  if (!DEMO) return
  if (!process.stdin.isTTY) {
    throw new Error(
      'demo mode needs an interactive terminal; run locally or drop E2E_DEMO'
    )
  }
}

const overlays = new WeakMap()
const sceneOverlays = (page) => {
  let scene = overlays.get(page)
  if (!scene) {
    scene = new Map()
    overlays.set(page, scene)
  }
  return scene
}

function composeEvidencePath(root, key, scene, env, date) {
  const part = (value) =>
    String(value)
      .replace(/[^A-Za-z0-9._-]/g, '-')
      .replace(/^\.+$/, '')
  const evidence = path.resolve(root)
  const dir = path.resolve(evidence, [key, scene, env, date].map(part).join('-'))
  if (!dir.startsWith(evidence + path.sep)) {
    throw new Error(
      'evidence run folder must stay strictly inside the configured directory'
    )
  }
  return dir
}

async function ensureEvidenceDir(dir, evidenceRoot) {
  const root = path.resolve(evidenceRoot)
  let rootProbe = root
  while (!existsSync(rootProbe)) {
    const parent = path.dirname(rootProbe)
    if (parent === rootProbe) {
      throw new Error(`no existing ancestor for ${evidenceRoot}`)
    }
    rootProbe = parent
  }
  const canonicalParent = await fs.realpath(rootProbe)
  if (canonicalParent !== rootProbe) {
    throw new Error(`evidence root resolves through ${rootProbe}`)
  }
  await fs.mkdir(root, { recursive: true })
  const canonicalRoot = await fs.realpath(root)
  let probe = path.resolve(dir)
  while (!existsSync(probe)) {
    const parent = path.dirname(probe)
    if (parent === probe) throw new Error(`no existing ancestor for ${dir}`)
    probe = parent
  }
  const canonicalProbe = await fs.realpath(probe)
  if (
    canonicalProbe !== canonicalRoot &&
    !canonicalProbe.startsWith(canonicalRoot + path.sep)
  ) {
    throw new Error(`evidence path escapes its directory through ${probe}`)
  }
  await fs.mkdir(path.resolve(dir), { recursive: false })
}

async function paint(page, id, blocks) {
  sceneOverlays(page).set(id, blocks)
  await page.evaluate(
    ({ id, blocks }) => {
      document.getElementById(id)?.remove()
      let stack = document.getElementById('e2e-demo-stack')
      if (!stack) {
        stack = document.createElement('div')
        stack.id = 'e2e-demo-stack'
        stack.setAttribute('aria-hidden', 'true')
        Object.assign(stack.style, {
          position: 'fixed',
          left: '0',
          right: '0',
          top: '12px',
          zIndex: '2147483647',
          pointerEvents: 'none',
          display: 'flex',
          flexDirection: 'column',
          alignItems: 'center',
          gap: '12px',
        })
        document.body.appendChild(stack)
      }
      const host = document.createElement('div')
      host.id = id
      host.setAttribute('aria-hidden', 'true')
      Object.assign(host.style, {
        width: '100%',
        pointerEvents: 'none',
        display: 'flex',
        justifyContent: 'center',
        fontFamily: 'system-ui, sans-serif',
      })
      const card = document.createElement('div')
      Object.assign(card.style, {
        background: '#111827',
        color: '#fff',
        padding: '12px 16px',
        borderRadius: '8px',
        maxWidth: 'min(720px, 90vw)',
        boxShadow: '0 2px 12px rgba(0,0,0,.35)',
      })
      const SAFE_TAGS = new Set(['strong', 'p', 'li'])
      let list = null
      for (const block of blocks) {
        if (!SAFE_TAGS.has(block.tag)) continue
        if (block.tag === 'li') {
          if (!list) {
            list = document.createElement('ul')
            card.appendChild(list)
          }
          const item = document.createElement('li')
          item.textContent = block.text
          list.appendChild(item)
          continue
        }
        const node = document.createElement(block.tag)
        node.textContent = block.text
        card.appendChild(node)
      }
      host.attachShadow({ mode: 'closed' }).appendChild(card)
      stack.appendChild(host)
    },
    { id, blocks }
  )
}

async function intro(page, meta) {
  if (!demoEnabled()) return
  assertDemoAllowed()
  const blocks = [
    { tag: 'strong', text: `${meta.key}  ${meta.title}` },
    ...meta.points.map((text) => ({ tag: 'li', text })),
  ]
  await page.evaluate(() => {
    for (const id of ['e2e-demo-intro', 'e2e-demo-caption', 'e2e-demo-summary']) {
      document.getElementById(id)?.remove()
    }
  })
  overlays.set(page, new Map())
  await paint(page, 'e2e-demo-intro', blocks)
}

async function caption(page, text) {
  if (!demoEnabled()) return
  assertDemoAllowed()
  await paint(page, 'e2e-demo-caption', [{ tag: 'p', text }])
}

async function reattach(page) {
  if (!demoEnabled()) return
  assertDemoAllowed()
  for (const [id, blocks] of sceneOverlays(page)) {
    await paint(page, id, blocks)
  }
}

async function highlight(target) {
  if (!demoEnabled()) return
  assertDemoAllowed()
  await target.evaluate((node) => {
    node.style.outline = '3px solid #f59e0b'
    node.style.outlineOffset = '2px'
  })
}

async function pointer(page, x, y, options = {}) {
  if (!demoEnabled()) return
  assertDemoAllowed()
  await page.evaluate(
    ({ x, y, click }) => {
      document.getElementById('e2e-demo-pointer')?.remove()
      const host = document.createElement('div')
      host.id = 'e2e-demo-pointer'
      host.setAttribute('aria-hidden', 'true')
      Object.assign(host.style, {
        position: 'fixed',
        left: `${x}px`,
        top: `${y}px`,
        pointerEvents: 'none',
        zIndex: '2147483647',
      })
      const dot = document.createElement('div')
      Object.assign(dot.style, {
        width: '18px',
        height: '18px',
        borderRadius: '50%',
        background: '#f59e0b',
        boxShadow: '0 0 0 4px rgba(245,158,11,.35)',
      })
      const root = host.attachShadow({ mode: 'closed' })
      root.appendChild(dot)
      if (click) {
        const ripple = document.createElement('div')
        Object.assign(ripple.style, {
          position: 'absolute',
          left: '-14px',
          top: '-14px',
          width: '28px',
          height: '28px',
          border: '3px solid #f59e0b',
          borderRadius: '50%',
        })
        root.appendChild(ripple)
      }
      document.body.appendChild(host)
    },
    { x, y, click: Boolean(options.click) }
  )
}

async function beat() {
  if (!demoEnabled()) return
  assertDemoAllowed()
  if (
    CONFIGURED_PAUSE === null ||
    !Number.isFinite(CONFIGURED_PAUSE) ||
    CONFIGURED_PAUSE <= 0 ||
    CONFIGURED_PAUSE > 2147483647
  ) {
    throw new Error(
      'demo pacing is unconfigured or out of range; set E2E_DEMO_PAUSE to a positive number of milliseconds instead of inventing a value'
    )
  }
  await new Promise((resolve) => setTimeout(resolve, CONFIGURED_PAUSE))
}

async function outro(page, shown) {
  if (!demoEnabled()) return
  assertDemoAllowed()
  const blocks = [
    { tag: 'strong', text: 'Shown' },
    ...shown.map((text) => ({ tag: 'li', text })),
  ]
  await paint(page, 'e2e-demo-summary', blocks)
}

module.exports = {
  CI_INDICATORS,
  assertDemoAllowed,
  attestLocalTerminal,
  beat,
  caption,
  composeEvidencePath,
  demoEnabled,
  ensureEvidenceDir,
  highlight,
  intro,
  outro,
  pointer,
  reattach,
}
