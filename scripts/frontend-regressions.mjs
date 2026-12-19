import assert from 'node:assert/strict'
import { createRequire } from 'node:module'
import { readdir, readFile } from 'node:fs/promises'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const require = createRequire(import.meta.url)

async function read(relativePath) {
  return readFile(path.join(root, relativePath), 'utf8')
}

async function sourceFiles(directory) {
  const entries = await readdir(path.join(root, directory), {
    withFileTypes: true,
  })
  const files = []

  for (const entry of entries) {
    const relativePath = path.posix.join(directory, entry.name)
    if (entry.isDirectory()) {
      files.push(...(await sourceFiles(relativePath)))
    } else if (entry.name.endsWith('.js') || entry.name.endsWith('.vue')) {
      files.push(relativePath)
    }
  }

  return files
}

const scripts = await sourceFiles('resources/scripts')
const source = (await Promise.all(scripts.map(read))).join('\n')

const transportBoundaryDirectories = [
  'resources/scripts/admin/stores',
  'resources/scripts/customer/stores',
  'resources/scripts/admin/views',
  'resources/scripts/customer/views',
  'resources/scripts/components',
]
for (const directory of transportBoundaryDirectories) {
  for (const file of await sourceFiles(directory)) {
    assert.doesNotMatch(
      await read(file),
      /import\s+axios\s+from\s+['"]axios['"]/,
      `${file} must use a service module instead of importing Axios`,
    )
  }
}

const mutationBoundaryDirectories = [
  'resources/scripts/admin/views',
  'resources/scripts/admin/components',
  'resources/scripts/customer/views',
  'resources/scripts/components',
  'resources/scripts/helpers',
  'resources/scripts/admin/stores',
  'resources/scripts/customer/stores',
]
const directStoreMutation =
  /\b[A-Za-z_$][\w$]*Store\.[A-Za-z_$][\w$]*(?:\.[A-Za-z_$][\w$]*)?\s*(?<![=!])=(?!=)|\b[A-Za-z_$][\w$]*Store\.[A-Za-z_$][\w$]*(?:\.[A-Za-z_$][\w$]*)?\.(?:push|pop|shift|unshift|splice)\s*\(|Object\.assign\(\s*[A-Za-z_$][\w$]*Store\.|props\.store(?:\.[A-Za-z_$][\w$]*|\[[^\]]+\])*\s*(?<![=!])=(?!=)/
for (const directory of mutationBoundaryDirectories) {
  for (const file of await sourceFiles(directory)) {
    const content = await read(file)
    assert.doesNotMatch(
      content,
      /\$patch\s*\(/,
      `${file} must change Pinia state through an explicit action`,
    )
    if (!directory.endsWith('/stores')) {
      assert.doesNotMatch(
        content,
        /\b[A-Za-z_$][\w$]*Store\.\$reset\s*\(/,
        `${file} must reset Pinia state through an explicit action`,
      )
    }
    assert.doesNotMatch(
      content,
      directStoreMutation,
      `${file} must not assign Pinia state outside a store action`,
    )
  }
}

const rolesSettings = await read(
  'resources/scripts/admin/views/settings/RolesSettings.vue'
)
assert.match(
  rolesSettings,
  /orderBy: sort\.order \|\| 'desc',\s*page,\s*company_id:/s,
  'roles settings must pass the current page to the roles endpoint'
)
assert.match(
  rolesSettings,
  /pagination:\s*\{\s*totalPages:/s,
  'roles settings must expose API pagination metadata to BaseTable'
)

const usersStore = await read('resources/scripts/admin/stores/users.js')
assert.match(
  usersStore,
  /get\(`\/api\/v1\/roles`,\s*\{\s*params:\s*\{\s*limit:\s*100\s*\}\s*\}\)/s,
  'user role selection must request the bounded role set'
)

const estimateStore = await read('resources/scripts/admin/stores/estimate.js')
const estimateCreateFields = estimateStore.match(
  /const ESTIMATE_CREATE_FIELDS = \[([\s\S]*?)\n\]/,
)
assert.ok(estimateCreateFields, 'estimate creation must define an allowlist')
for (const field of [
  'estimate_date',
  'expiry_date',
  'customer_id',
  'exchange_rate',
  'discount',
  'discount_val',
  'sub_total',
  'total',
  'tax',
  'template_name',
  'items',
  'estimate_number',
  'use_custom_number',
  'discount_type',
  'currency_id',
  'reference_number',
  'notes',
  'sales_tax_type',
  'sales_tax_address_type',
  'taxes',
  'customFields',
  'estimateSend',
  'subject',
  'body',
]) {
  assert.match(
    estimateCreateFields[1],
    new RegExp(`['"]${field}['"]`),
    `estimate creation allowlist must preserve ${field}`,
  )
}
for (const field of [
  'id',
  'customer',
  'fields',
  'selectedNote',
  'selectedCurrency',
]) {
  assert.doesNotMatch(
    estimateCreateFields[1],
    new RegExp(`['"]${field}['"]`),
    `estimate creation must not send hydrated/UI-only ${field} data`,
  )
}
assert.match(
  estimateStore,
  /\.post\(\s*['"]\/api\/v1\/estimates['"],\s*JSON\.stringify\(buildEstimateCreatePayload\(data\)\),\s*\{\s*headers:\s*\{\s*Accept:\s*['"]application\/json['"],\s*['"]Content-Type['"]:\s*['"]application\/json['"]/s,
  'estimate creation must send an allowlisted root JSON body',
)
assert.match(
  estimateStore,
  /function buildEstimateCreatePayload\(data\)[\s\S]*removeEmptyTaxPlaceholders\(payload\.taxes\)[\s\S]*removeEmptyTaxPlaceholders\(item\.taxes\)/s,
  'estimate creation must remove empty tax placeholders before sending the payload',
)

const expenseCreate = await read(
  'resources/scripts/admin/views/expenses/Create.vue'
)
assert.doesNotMatch(
  expenseCreate,
  /window\.axios|\baxios\b/,
  'expense receipt downloads must not use a global Axios client',
)
assert.match(
  expenseCreate,
  /downloadExpenseReceipt\(route\.params\.id\)/,
  'receipt downloads must use the focused expense service',
)
assert.match(
  expenseCreate,
  /catch\s*\{\s*notificationStore\.showNotification/s,
  'receipt download failures must notify the user'
)

const expenseStore = await read('resources/scripts/admin/stores/expense.js')
assert.doesNotMatch(
  expenseStore,
  /\{\s*image:\s*`\/reports\/expenses\/\$\{id\}\/receipt/,
  'receipt previews must not bypass authenticated request headers'
)
assert.match(
  expenseStore,
  /fetchExpenseReceipt\([\s\S]*\/reports\/expenses\/\$\{id\}\/receipt/s,
  'receipt previews must use the focused expense service'
)
assert.match(
  await read('resources/scripts/services/admin-expense.js'),
  /fetchExpenseReceipt[\s\S]*responseType:\s*'blob'/s,
  'receipt preview service requests must remain authenticated blob requests'
)
assert.match(
  rolesSettings,
  /const currentPage = Math\.min\(page, response\.data\.meta\.last_page/s,
  'roles settings must reload the last valid page after deletion'
)

const fetchAllPages = await read(
  'resources/scripts/helpers/fetch-all-pages.js'
)
assert.match(
  fetchAllPages,
  /limit: 100[\s\S]*page: 1[\s\S]*last_page/s,
  'complete-list requests must use bounded pages until the API is exhausted'
)
assert.match(
  fetchAllPages,
  /isCompanyChanged = true/,
  'company-switch cancellation must be distinguishable from a network failure'
)
assert.match(
  await read('resources/scripts/admin/stores/exchange-rate.js'),
  /isCompanyChanged = true/,
  'bulk currency pagination must mark company-switch cancellation'
)
assert.match(
  await read('resources/scripts/helpers/error-handling.js'),
  /err\?\.isCompanyChanged\)\s*return/,
  'company-switch cancellation must not show the offline notification'
)
assert.match(
  await read('resources/scripts/admin/stores/expense.js'),
  /receiptUnchanged\(\)/,
  'receipt preview loading must not overwrite an edit made while it was pending'
)
const backupSetting = await read(
  'resources/scripts/admin/views/settings/BackupSetting.vue',
)
assert.doesNotMatch(
  backupSetting,
  /window\.axios|\baxios\b/,
  'backup downloads must not use a global Axios client',
)
assert.match(
  backupSetting,
  /downloadBackup\(/,
  'backup downloads must use the focused backup service',
)
const loginViewSource = await read('resources/scripts/admin/views/auth/Login.vue')
assert.doesNotMatch(
  loginViewSource,
  /adminAuthService|\.defaults|window\.axios|\baxios\b/,
  'login view must not configure or call the Axios client',
)
for (const [file, marker] of [
  ['resources/scripts/services/admin-auth.js', 'export function login('],
  ['resources/scripts/services/admin-backup.js', 'export function downloadBackup('],
  ['resources/scripts/services/admin-expense.js', 'export function downloadExpenseReceipt('],
  ['resources/scripts/services/admin-invoice.js', 'export function createInvoiceExport('],
]) {
  assert.match(await read(file), new RegExp(marker.replace('(', '\\(')), `${file} must expose named domain requests`)
}
for (const file of [
  'resources/scripts/admin/stores/category.js',
  'resources/scripts/admin/stores/custom-field.js',
  'resources/scripts/admin/stores/customer.js',
  'resources/scripts/admin/stores/disk.js',
  'resources/scripts/admin/stores/expense.js',
  'resources/scripts/admin/stores/item.js',
  'resources/scripts/admin/stores/payment.js',
  'resources/scripts/admin/stores/tax-type.js',
  'resources/scripts/admin/stores/invoice.js',
]) {
  assert.match(
    await read(file),
    /fetchAllPages/,
    `${file} must preserve complete-list consumers across bounded pages`
  )
}

const invoiceInformationCard = await read(
  'resources/scripts/components/InvoiceInformationCard.vue',
)
assert.equal(
  invoiceInformationCard.includes('v-html'),
  false,
  'invoice notes must not use a raw HTML sink',
)
assert.match(
  invoiceInformationCard,
  /DOMParser/,
  'invoice notes must be converted to plain text before rendering'
)
assert.match(
  invoiceInformationCard,
  /\{\{\s*plainTextNotes\s*\}\}/,
  'invoice notes must use escaped plain-text interpolation',
)
assert.match(
  invoiceInformationCard,
  /<\\\/\(p\|div\|h\[1-6\]/,
  'invoice notes must separate block content before extracting text',
)

const customerPayments = await read(
  'resources/scripts/customer/views/payments/Index.vue',
)
assert.equal(
  customerPayments.includes('v-html'),
  false,
  'payment amounts must not use a raw HTML sink',
)
assert.match(
  customerPayments,
  /\{\{\s*utils\.formatMoney\(row\.data\.amount,\s*currency\)\s*\}\}/,
  'payment amounts must use escaped interpolation',
)

const tailwind = require(path.join(root, 'tailwind.config.js'))
const themes = await read('resources/sass/themes.scss')
const variables = Object.fromEntries(
  [...themes.matchAll(/--color-primary-(\d+):\s*([^;]+);/g)].map(
    ([, shade, value]) => [`--color-primary-${shade}`, value.trim()],
  ),
)

for (const [shade, color] of Object.entries(
  tailwind.theme.extend.colors.primary,
)) {
  assert.match(
    color,
    /^rgba\(var\(--color-primary-\d+\), <alpha-value>\)$/,
    `primary-${shade} must use comma-compatible RGBA syntax`,
  )
  const expanded = color
    .replace(
      /var\((--color-primary-\d+)\)/,
      (_, variable) => variables[variable],
    )
    .replace('<alpha-value>', '1')
  assert.match(expanded, /^rgba\(\d+, \d+, \d+, 1\)$/)
}

for (const utility of [
  'bg-opacity-',
  'text-opacity-',
  'ring-opacity-',
  'border-opacity-',
]) {
  assert.equal(
    source.includes(utility),
    false,
    `legacy ${utility} utility remains`,
  )
}

for (const utility of [
  'bg-gray-700/25',
  'bg-gray-500/75',
  'ring-black/5',
  'text-current/90',
  'bg-[rgba(var(--color-primary-300),0.25)]',
  'text-[rgba(var(--color-primary-400),0.9)]',
]) {
  assert.equal(
    source.includes(utility),
    true,
    `missing migrated utility ${utility}`,
  )
}

const uuidSource = await read('resources/scripts/helpers/uuid.js')
const directUuidCallers = scripts.filter(
  (file) => file !== 'resources/scripts/helpers/uuid.js',
)
for (const file of directUuidCallers) {
  assert.equal(
    (await read(file)).includes('crypto.randomUUID'),
    false,
    `${file} still calls crypto.randomUUID directly`,
  )
}
const expectedUuidCallers = [
  'resources/scripts/admin/components/estimate-invoice-common/CreateItemRow.vue',
  'resources/scripts/admin/components/estimate-invoice-common/CreateTotal.vue',
  'resources/scripts/admin/components/modal-components/TaxTypeModal.vue',
  'resources/scripts/admin/stores/estimate.js',
  'resources/scripts/admin/stores/invoice.js',
  'resources/scripts/admin/stores/recurring-invoice.js',
  'resources/scripts/admin/stub/estimate.js',
  'resources/scripts/admin/stub/invoice.js',
  'resources/scripts/admin/stub/recurring-invoice.js',
  'resources/scripts/admin/views/settings/customization/NumberCustomizer.vue',
  'resources/scripts/components/base/BaseCheckbox.vue',
  'resources/scripts/components/base/BaseRadio.vue',
  'resources/scripts/stores/notification.js',
]
const actualUuidCallers = []
for (const file of scripts) {
  const content = await read(file)
  if (file !== 'resources/scripts/helpers/uuid.js' && content.includes('createUuid')) {
    actualUuidCallers.push(file)
  }
}
assert.deepEqual(
  actualUuidCallers.sort(),
  [...expectedUuidCallers].sort(),
  'UUID callers changed without updating the shared owner coverage',
)
for (const file of expectedUuidCallers) {
  const content = await read(file)
  assert.match(
    content,
    /import createUuid from ['"]@\/scripts\/helpers\/uuid['"]/,
    `${file} must import the shared UUID helper`,
  )
  assert.match(
    content,
    /createUuid\(\)/,
    `${file} must invoke the shared UUID helper`,
  )
}
const { default: createUuid } = await import(
  `data:text/javascript,${encodeURIComponent(uuidSource)}`
)
const cryptoDescriptor = Object.getOwnPropertyDescriptor(globalThis, 'crypto')

try {
  Object.defineProperty(globalThis, 'crypto', {
    configurable: true,
    value: {
      getRandomValues(bytes) {
        bytes.forEach((_, index) => {
          bytes[index] = index
        })
        return bytes
      },
    },
  })
  const fallbackUuid = createUuid()
  assert.match(
    fallbackUuid,
    /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/,
  )

  Object.defineProperty(globalThis, 'crypto', {
    configurable: true,
    value: { randomUUID: () => 'native-uuid' },
  })
  assert.equal(createUuid(), 'native-uuid')
} finally {
  if (cryptoDescriptor) {
    Object.defineProperty(globalThis, 'crypto', cryptoDescriptor)
  } else {
    delete globalThis.crypto
  }
}

const expectedStoreIds = {
  'resources/scripts/admin/stores': [
    'api-token',
    'auth',
    'backup',
    'category',
    'company',
    'custom-field',
    'customer',
    'dashboard',
    'disk',
    'estimate',
    'exchange-rate',
    'expense',
    'global',
    'installation',
    'invoice',
    'item',
    'mail-driver',
    'modules',
    'notes',
    'payment',
    'recurring-invoice',
    'reset',
    'role',
    'taxType',
    'user',
    'users',
  ],
  'resources/scripts/customer/stores': [
    'CustomerPortalGlobalStore',
    'customerAuth',
    'customerEstimateStore',
    'customerInvoiceStore',
    'customerPaymentStore',
    'customerUserStore',
    'customers',
    'dashboard',
  ],
  'resources/scripts/stores': ['dialog', 'draft', 'modal', 'notification'],
}
for (const [directory, expectedIds] of Object.entries(expectedStoreIds)) {
  const actualIds = []
  for (const file of await sourceFiles(directory)) {
    const content = await read(file)
    assert.equal(
      content.includes('defineStore({'),
      false,
      `${file} uses legacy store syntax`,
    )
    const id = content.match(
      /(?:defineStoreFunc|defineStore)\(['"]([^'"]+)['"],/,
    )
    assert.ok(id, `${file} must preserve a string Pinia store id`)
    actualIds.push(id[1])
  }
  assert.deepEqual(
    actualIds.sort(),
    [...expectedIds].sort(),
    `${directory} changed its Pinia store id set`,
  )
}

const baseIcon = await read('resources/scripts/components/base/BaseIcon.vue')
const aliases = Object.fromEntries(
  [...baseIcon.matchAll(/^\s+(\w+): '(\w+)',/gm)].map(([, from, to]) => [
    from,
    to,
  ]),
)
const configuredIcons = [
  ...new Set(
    [...(await read('config/crater.php')).matchAll(/'icon'\s*=>\s*'([^']+)'/g)]
      .map(([, name]) => name)
      .filter(Boolean),
  ),
]
const heroIcons = await read('node_modules/@heroicons/vue/24/outline/index.js')
const hasIconExport = (name) =>
  heroIcons.includes(`module.exports.${name} = require(`)

for (const target of Object.values(aliases)) {
  assert.equal(
    hasIconExport(target),
    true,
    `missing Heroicons export ${target}`,
  )
}

assert.ok(configuredIcons.length > 0, 'config/crater.php must define icons')
for (const name of configuredIcons) {
  assert.equal(
    hasIconExport(aliases[name] ?? name),
    true,
    `configured icon ${name} has no Heroicons export`,
  )
}

for (const [, name] of source.matchAll(
  /<BaseIcon\b[^>]*(?<!:)name="([^"]+)"/g,
)) {
  assert.equal(
    hasIconExport(aliases[name] ?? name),
    true,
    `unresolved BaseIcon name ${name}`,
  )
}

assert.equal(source.includes(':name="item.icon"'), true)
assert.equal(baseIcon.includes('heroIcons[iconName(name)]'), true)
assert.equal(source.includes('@heroicons/vue/outline'), false)

const builtAssets = (
  await Promise.all(
    (await readdir(path.join(root, 'public/build/assets')))
      .filter((file) => file.endsWith('.css') || file.endsWith('.js'))
      .map((file) =>
        readFile(path.join(root, 'public/build/assets', file), 'utf8'),
      ),
  )
).join('\n')
function emittedComponent(marker, name, length = 1200) {
  const start = builtAssets.indexOf(marker)
  assert.notEqual(start, -1, `${name} is missing from emitted assets`)
  return builtAssets.slice(start, start + length)
}

assert.equal(builtAssets.includes('rgba(rgba('), false)
assert.equal(builtAssets.includes('var(--tw-text-opacity)'), false)
assert.match(
  builtAssets,
  /\.text-current\\\/90\{color:currentColor\}/,
  'emitted text opacity utility is missing',
)
assert.match(
  builtAssets,
  /color-mix\(in oklab, currentcolor 90%, transparent\)/,
  'emitted text opacity value is invalid',
)
assert.match(
  builtAssets,
  /\.bg-gray-700\\\/25\{background-color:[^}]*\/\.25\)\}/,
  'emitted background opacity utility is missing or invalid',
)
assert.match(
  builtAssets,
  /\.border-gray-200\\\/60\{border-color:[^}]*\/\.6\)\}/,
  'emitted border opacity utility is missing or invalid',
)
assert.match(
  builtAssets,
  /\.ring-black\\\/5\{--tw-ring-color:[^}]*\/\.05\)\}/,
  'emitted ring opacity utility is missing or invalid',
)
assert.equal(
  builtAssets.includes(
    '.bg-\\[rgba\\(var\\(--color-primary-300\\)\\,0\\.25\\)\\]{background-color:rgba(var(--color-primary-300),.25)}',
  ),
  true,
  'emitted custom primary background is missing or invalid',
)
assert.equal(
  builtAssets.includes(
    '.text-\\[rgba\\(var\\(--color-primary-400\\)\\,0\\.9\\)\\]{color:rgba(var(--color-primary-400),.9)}',
  ),
  true,
  'emitted custom primary text is missing or invalid',
)
assert.match(
  builtAssets,
  /\.from-primary-500\{--tw-gradient-from:rgba\(var\(--color-primary-500\), 1\)/,
  'emitted primary gradient start is missing or invalid',
)
assert.match(
  builtAssets,
  /\.to-primary-400\{--tw-gradient-to:rgba\(var\(--color-primary-400\), 1\)/,
  'emitted primary gradient end is missing or invalid',
)
assert.match(
  builtAssets,
  /\.backdrop-blur\{--tw-backdrop-blur:blur\(8px\);[^}]*backdrop-filter:/,
  'emitted backdrop declaration is missing or invalid',
)

const loginBackground = emittedComponent(
  'M116.21 472.5C55.1239 693.5 78.5219 837.5 114.349 1023H1030.5V-1L0 -106C147.5 21.5 172.311 269.536 116.21 472.5Z',
  'LoginBackground',
)
assert.match(
  loginBackground,
  /stop-color.*rgba\(var\(--color-primary-500\), 1\)/,
  'LoginBackground primary-500 alpha is missing or invalid',
)
assert.match(
  loginBackground,
  /stop-color.*rgba\(var\(--color-primary-400\), 1\)/,
  'LoginBackground primary-400 alpha is missing or invalid',
)

const loginBackgroundOverlay = emittedComponent(
  'M226.002 466.5C164.935 687.5 188.326 831.5 224.141 1017H1140V-7L0 -109.5C142.5 -7.5 282.085 263.536 226.002 466.5Z',
  'LoginBackgroundOverlay',
)
assert.match(
  loginBackgroundOverlay,
  /"fill-opacity":`0\.1`/,
  'LoginBackgroundOverlay opacity is missing or invalid',
)
assert.match(
  loginBackgroundOverlay,
  /stop-color.*rgba\(var\(--color-primary-500\), 1\)/,
  'LoginBackgroundOverlay primary-500 alpha is missing or invalid',
)
assert.match(
  loginBackgroundOverlay,
  /stop-color.*rgba\(var\(--color-primary-400\), 1\)/,
  'LoginBackgroundOverlay primary-400 alpha is missing or invalid',
)

const mainLogo = emittedComponent('__name:`MainLogo`', 'MainLogo')
assert.match(
  mainLogo,
  /darkColor:\{type:String,default:`rgba\(var\(--color-primary-500\), 1\)`\}/,
  'MainLogo primary-500 alpha is missing or invalid',
)
assert.match(
  mainLogo,
  /lightColor:\{type:String,default:`rgba\(var\(--color-primary-400\), 1\)`\}/,
  'MainLogo primary-400 alpha is missing or invalid',
)

for (const errorHandlerPath of [
  'resources/scripts/helpers/error-handling.js',
  'resources/scripts/customer/helpers/error-handling.js',
]) {
  const errorHandler = await read(errorHandlerPath)
  assert.equal(
    errorHandler.includes('err.response.status === 401'),
    true,
    `${errorHandlerPath} must detect 401 responses by numeric status`,
  )
  assert.equal(
    errorHandler.includes('showToaster(msg, false)'),
    true,
    `${errorHandlerPath} must pass raw 401 messages without vue-i18n key lookup`,
  )
  assert.equal(
    errorHandler.includes('authStore.logout('),
    false,
    `${errorHandlerPath} must not call authStore.logout() on 401`,
  )
}

const invoiceIndex = await read('resources/scripts/admin/views/invoices/Index.vue')
assert.equal(
  invoiceIndex.includes('userStore.hasAbilities(abilities.VIEW_INVOICE)'),
  true,
  'Invoice Index.vue must gate Export XLSX on abilities.VIEW_INVOICE',
)
assert.equal(
  invoiceIndex.includes("$t('invoices.export_xlsx')"),
  true,
  'Invoice Index.vue must render the Export XLSX action button',
)
assert.equal(
  invoiceIndex.includes("$t('invoices.export_filtered')"),
  true,
  'Invoice Index.vue must provide Export Filtered action',
)
assert.equal(
  invoiceIndex.includes("$t('invoices.export_all')"),
  true,
  'Invoice Index.vue must provide Export All action',
)
assert.equal(
  invoiceIndex.includes('wrapper-class="inline-flex items-center text-left"'),
  true,
  'Invoice Index.vue must vertically align the Export XLSX dropdown with sibling header buttons',
)

const invoiceStoreSource = await read('resources/scripts/admin/stores/invoice.js')
const invoiceServiceSource = await read(
  'resources/scripts/services/admin-invoice.js',
)
const invoiceCreateFields = invoiceStoreSource.match(
  /const INVOICE_CREATE_FIELDS = \[([\s\S]*?)\n\]/,
)?.[1]
assert.ok(invoiceCreateFields, 'Invoice create field allowlist must be defined')
for (const field of [
  'invoice_date',
  'customer_id',
  'discount',
  'discount_val',
  'sub_total',
  'total',
  'tax',
  'template_name',
  'items',
]) {
  assert.match(
    invoiceCreateFields,
    new RegExp(`['"]${field}['"]`),
    `Invoice create allowlist must preserve ${field}`,
  )
}
assert.doesNotMatch(
  invoiceCreateFields,
  /['"](?:customer|company|selectedCurrency|selectedNote|fields)['"]/,
  'Invoice create allowlist must exclude hydrated relation and UI state',
)
const invoiceCreatePost = invoiceStoreSource.match(
  /\.createInvoice\([\s\S]*?\n\s*\.then/,
)?.[0]
assert.match(
  invoiceCreatePost ?? '',
  /JSON\.stringify\(\s*_\.\s*pick\(data,\s*INVOICE_CREATE_FIELDS\)\s*\)/,
  'Invoice create must serialize the allowlisted root payload as JSON before sending it',
)
assert.match(
  invoiceCreatePost ?? '',
  /['"]Content-Type['"]\s*:\s*['"]application\/json['"]/,
  'Invoice create must declare its JSON media type at the request boundary',
)
assert.equal(
  invoiceServiceSource.includes('/api/v1/invoices/export'),
  true,
  'Invoice export service must invoke /api/v1/invoices/export',
)
assert.equal(
  invoiceStoreSource.includes("responseType: 'blob'"),
  true,
  'Invoice store must download XLSX via authenticated service blob response',
)
assert.equal(
  invoiceStoreSource.includes('payload.paid_status'),
  true,
  'Invoice store must map paid status filters to paid_status',
)
assert.equal(
  invoiceStoreSource.includes('payload.search'),
  true,
  'Invoice store must map search filters to search',
)

const customerErrorHandler = await read(
  'resources/scripts/customer/helpers/error-handling.js',
)
assert.equal(
  customerErrorHandler.includes('window.location.assign('),
  true,
  'Customer 401 handler must use full-page redirect to clear Pinia stores and in-flight requests',
)

const customerAuthStore = await read('resources/scripts/customer/stores/auth.js')
assert.equal(
  customerAuthStore.includes("import router from '@/scripts/router'"),
  true,
  'Customer auth store must import the Vue Router instance for router.resolve()',
)

const customerLoginView = await read('resources/scripts/customer/views/auth/Login.vue')
assert.equal(
  customerLoginView.includes("customer_auth_flash"),
  true,
  'Customer Login view must surface and clear one-time 401 flash messages',
)

const axiosPlugin = await read('resources/scripts/plugins/axios.js')
assert.equal(
  axiosPlugin.includes('axios.interceptors.response.use('),
  true,
  'Axios plugin must register a global response interceptor',
)
assert.equal(
  axiosPlugin.includes('handleUnauthorizedRedirect'),
  true,
  'Axios plugin must delegate 401 responses to handleUnauthorizedRedirect',
)

const adminErrorHandler = await read('resources/scripts/helpers/error-handling.js')
assert.equal(
  adminErrorHandler.includes('handleUnauthorizedRedirect'),
  true,
  'Admin 401 handler must delegate to the shared handleUnauthorizedRedirect helper',
)
assert.equal(
  adminErrorHandler.includes("window.router?.push('/login')"),
  false,
  'Admin 401 handler must not use soft SPA router.push(/login)',
)

const customerRouter = await read(
  'resources/scripts/customer/customer-router.js',
)
assert.equal(
  customerRouter.includes(
    "meta: { requiresAuth: true, customerPortal: true }",
  ),
  true,
  'Customer portal layout must mark protected routes for the shared guard',
)
const routerSource = await read('resources/scripts/router/index.js')
assert.equal(
  routerSource.includes('route.meta.customerPortal'),
  true,
  'Shared router must identify protected customer portal routes',
)
assert.equal(
  routerSource.includes('authenticatedCompany'),
  true,
  'Shared router must reject customer company-slug mismatches',
)
assert.equal(
  axiosPlugin.includes("['post', 'put', 'patch', 'delete'].includes(method)"),
  true,
  'Axios must block only offline mutation methods',
)
assert.equal(
  axiosPlugin.includes("error.code = 'OFFLINE_MUTATION_BLOCKED'"),
  true,
  'Offline mutation failures must use a typed error code',
)

const resetPasswordSource = await read(
  'resources/scripts/customer/views/auth/ResetPassword.vue',
)
assert.equal(
  resetPasswordSource.includes(
    'await authStore.resetPassword(data, route.params.company)',
  ),
  true,
  'Reset password must await the request before redirecting',
)
const companyInfoSource = await read(
  'resources/scripts/admin/views/installation/Step7CompanyInfo.vue',
)
assert.equal(
  companyInfoSource.includes('await companyStore.updateCompany(companyForm)'),
  true,
  'Company setup must await the save before advancing',
)
const adminHeaderSource = await read(
  'resources/scripts/admin/layouts/partials/TheSiteHeader.vue',
)
assert.equal(
  adminHeaderSource.includes('userStore.currentUser?.is_owner'),
  true,
  'Admin header must tolerate an unavailable current user',
)
assert.equal(
  adminHeaderSource.includes('globalStore.globalSettings?.admin_portal_logo'),
  true,
  'Admin header must tolerate unavailable global settings',
)
const customerHeaderSource = await read(
  'resources/scripts/customer/layouts/partials/TheSiteHeader.vue',
)
assert.equal(
  customerHeaderSource.includes('@click="logout"'),
  true,
  'Customer mobile logout must revoke through the logout action',
)
const customerInvoiceViewSource = await read(
  'resources/scripts/customer/views/invoices/View.vue',
)
assert.equal(
  customerInvoiceViewSource.includes("name: 'payments.dashboard'"),
  true,
  'Customer invoice payment action must use an existing route',
)
const customerChartSource = await read(
  'resources/scripts/admin/views/customers/partials/CustomerChart.vue',
)
assert.equal(
  customerChartSource.includes(':amount="chartData.totalReceipts"'),
  true,
  'Customer chart receipts summary must bind receipt totals',
)
const taxTotalSource = await read(
  'resources/scripts/admin/components/estimate-invoice-common/CreateTotal.vue',
)
assert.equal(
  taxTotalSource.includes("import TaxStub from '@/scripts/admin/stub/tax'"),
  true,
  'Document totals must use the tax stub shape',
)

function createStoreInstance(storeSource, exportName, mocks) {
  const withoutImports = storeSource
    .replace(/^\s*import\s+[\s\S]*?from\s+['"][^'"]+['"]\s*;?\s*$/gm, '')
    .replace(`export const ${exportName}`, `const ${exportName}`)
  const noop = () => ({})
  const stubObj = {}
  const client = mocks.axios
  const services = {
    customerService: client,
    estimateService: client,
    expenseService: {
      ...client,
      deleteExpenses: (ids) =>
        client.post('/api/v1/expenses/delete', { ids }),
    },
    itemService: client,
    paymentService: client,
    recurringInvoiceService: client,
    usersService: client,
    invoiceService: {
      ...client,
      deleteInvoices: (ids) =>
        client.post('/api/v1/invoices/delete', { ids }),
    },
  }
  const bindings = {
    axios: client,
    defineStore: mocks.defineStore,
    useNotificationStore: () => ({ showNotification: () => {} }),
    handleError: () => {},
    useRoute: noop,
    useCompanyStore: noop,
    useCustomerStore: noop,
    useItemStore: noop,
    useTaxTypeStore: noop,
    useUserStore: noop,
    useGlobalStore: noop,
    useInvoiceStore: noop,
    apiTokenService: client,
    authService: client,
    backupService: client,
    categoryService: client,
    companyService: client,
    customFieldService: client,
    dashboardService: client,
    diskService: client,
    exchangeRateService: client,
    globalService: client,
    installationService: client,
    invoiceService: services.invoiceService,
    itemService: client,
    mailDriverService: client,
    noteService: client,
    paymentService: services.paymentService,
    recurringInvoiceService: services.recurringInvoiceService,
    roleService: client,
    taxTypeService: client,
    userService: client,
    usersService: services.usersService,
    customerService: services.customerService,
    estimateService: services.estimateService,
    expenseService: services.expenseService,
    paginationService: client,
    moment: noop,
    _: stubObj,
    utils: stubObj,
    addressStub: noop,
    customerStub: noop,
    estimateStub: noop,
    estimateItemStub: noop,
    taxStub: noop,
    TaxStub: noop,
    invoiceStub: noop,
    invoiceItemStub: noop,
    paymentStub: noop,
    expenseStub: noop,
    recurringInvoiceStub: noop,
    recurringInvoiceItemStub: noop,
    window: {
      pinia: { defineStore: mocks.defineStore },
      i18n: { global: { t: (k) => k } },
    },
  }
  const activeBindings = Object.entries(bindings).filter(
    ([name]) => name !== exportName,
  )
  const factory = new Function(
    ...activeBindings.map(([name]) => name),
    `${withoutImports}\nreturn ${exportName};`,
  )
  const useStore = factory(...activeBindings.map(([, val]) => val))
  return useStore()
}

for (const {
  file,
  exportName,
  action,
  stateKey,
  endpoint,
  payloadKey = 'ids',
} of [
  {
    file: 'customer',
    exportName: 'useCustomerStore',
    action: 'deleteCustomer',
    stateKey: 'customers',
    endpoint: '/api/v1/customers/delete',
  },
  {
    file: 'estimate',
    exportName: 'useEstimateStore',
    action: 'deleteEstimate',
    stateKey: 'estimates',
    endpoint: '/api/v1/estimates/delete',
  },
  {
    file: 'expense',
    exportName: 'useExpenseStore',
    action: 'deleteExpense',
    stateKey: 'expenses',
    endpoint: '/api/v1/expenses/delete',
  },
  {
    file: 'invoice',
    exportName: 'useInvoiceStore',
    action: 'deleteInvoice',
    stateKey: 'invoices',
    endpoint: '/api/v1/invoices/delete',
  },
  {
    file: 'item',
    exportName: 'useItemStore',
    action: 'deleteItem',
    stateKey: 'items',
    endpoint: '/api/v1/items/delete',
  },
  {
    file: 'payment',
    exportName: 'usePaymentStore',
    action: 'deletePayment',
    stateKey: 'payments',
    endpoint: '/api/v1/payments/delete',
  },
  {
    file: 'recurring-invoice',
    exportName: 'useRecurringInvoiceStore',
    action: 'deleteRecurringInvoice',
    stateKey: 'recurringInvoices',
    endpoint: '/api/v1/recurring-invoices/delete',
  },
  {
    file: 'users',
    exportName: 'useUsersStore',
    action: 'deleteUser',
    stateKey: 'users',
    endpoint: '/api/v1/users/delete',
    payloadKey: 'users',
  },
]) {
  const storeSource = await read(`resources/scripts/admin/stores/${file}.js`)
  const cases = [
    {
      name: 'scalar',
      input: 1,
      expectedIds: [1],
      initial: [{ id: 1 }, { id: 2 }],
      expectedRemaining: [{ id: 2 }],
    },
    {
      name: 'object',
      input: { id: 1 },
      expectedIds: [1],
      initial: [{ id: 1 }, { id: 2 }],
      expectedRemaining: [{ id: 2 }],
    },
    {
      name: 'array',
      input: [1, { id: 2 }],
      expectedIds: [1, 2],
      initial: [{ id: 1 }, { id: 2 }, { id: 3 }],
      expectedRemaining: [{ id: 3 }],
    },
  ]

  for (const testCase of cases) {
    const requests = []
    const store = createStoreInstance(storeSource, exportName, {
      axios: {
        post: async (url, payload) => {
          requests.push({ url, payload })
          return { data: { success: true } }
        },
      },
      defineStore: (_id, options) => {
        const instance = { ...options.state() }
        for (const [k, fn] of Object.entries(options.actions)) {
          instance[k] = fn.bind(instance)
        }
        return () => instance
      },
    })
    store[stateKey] = testCase.initial.map((row) => ({ ...row }))
    await store[action](testCase.input)
    assert.deepEqual(
      requests,
      [{ url: endpoint, payload: { [payloadKey]: testCase.expectedIds } }],
      `${file}.${action} (${testCase.name}) must submit normalized IDs`,
    )
    assert.deepEqual(
      store[stateKey],
      testCase.expectedRemaining,
      `${file}.${action} (${testCase.name}) must remove only confirmed rows`,
    )
  }

  const failingStore = createStoreInstance(storeSource, exportName, {
    axios: {
      post: async () => {
        throw new Error('delete failed')
      },
    },
    defineStore: (_id, options) => {
      const instance = { ...options.state() }
      for (const [k, fn] of Object.entries(options.actions)) {
        instance[k] = fn.bind(instance)
      }
      return () => instance
    },
  })
  failingStore[stateKey] = [{ id: 1 }, { id: 2 }]
  await assert.rejects(() => failingStore[action](1), /delete failed/)
  assert.deepEqual(
    failingStore[stateKey],
    [{ id: 1 }, { id: 2 }],
    `${file}.${action} must preserve local records when deletion fails`,
  )
}
const appBootstrapSource = await read('resources/views/app.blade.php')
assert.equal(
  appBootstrapSource.includes('@json('),
  true,
  'Generated bootstrap values must be JSON escaped',
)

const adminLoginView = await read('resources/scripts/admin/views/auth/Login.vue')
assert.equal(
  adminLoginView.includes('ADMIN_AUTH_FLASH_KEY'),
  true,
  'Admin Login view must consume and clear one-time 401 flash messages',
)

const authRedirectSource = await read('resources/scripts/helpers/auth-redirect.js')
const {
  ADMIN_AUTH_FLASH_KEY,
  CUSTOMER_AUTH_FLASH_KEY,
  handleUnauthorizedRedirect,
  isPublicAuthPath,
  resetUnauthorizedRedirectState,
  resolveCustomerLoginPath,
} = await import(`data:text/javascript,${encodeURIComponent(authRedirectSource)}`)

assert.equal(ADMIN_AUTH_FLASH_KEY, 'admin_auth_flash')
assert.equal(CUSTOMER_AUTH_FLASH_KEY, 'customer_auth_flash')
assert.equal(isPublicAuthPath('/'), true)
assert.equal(isPublicAuthPath('/login'), true)
assert.equal(isPublicAuthPath('/login/'), true)
assert.equal(isPublicAuthPath('/forgot-password'), true)
assert.equal(isPublicAuthPath('/reset-password/token-123'), true)
assert.equal(isPublicAuthPath('/on-boarding'), true)
assert.equal(isPublicAuthPath('/acme/customer'), true)
assert.equal(isPublicAuthPath('/acme/customer/'), true)
assert.equal(isPublicAuthPath('/acme/customer/login'), true)
assert.equal(isPublicAuthPath('/acme/customer/reset/password/token-123'), true)
assert.equal(isPublicAuthPath('/admin/invoices'), false)
assert.equal(isPublicAuthPath('/acme/customer/invoices'), false)
assert.equal(resolveCustomerLoginPath('/acme/customer/invoices'), '/acme/customer/login')
assert.equal(resolveCustomerLoginPath('/admin/invoices'), null)

const createMockStorage = (initial = {}) => {
  const map = new Map(Object.entries(initial))
  return {
    getItem: (key) => (map.has(key) ? map.get(key) : null),
    setItem: (key, value) => map.set(key, String(value)),
    removeItem: (key) => map.delete(key),
  }
}

// Public auth routes must not redirect or set flash
resetUnauthorizedRedirectState()
{
  const assigned = []
  const localStorage = createMockStorage({ 'auth.token': 'Bearer stale' })
  const sessionStorage = createMockStorage()
  const redirected = handleUnauthorizedRedirect('Unauthenticated.', {
    location: { pathname: '/login', assign: (url) => assigned.push(url) },
    localStorage,
    sessionStorage,
  })
  assert.equal(redirected, false)
  assert.deepEqual(assigned, [])
  assert.equal(sessionStorage.getItem('admin_auth_flash'), null)
  assert.equal(localStorage.getItem('auth.token'), 'Bearer stale')
}

// Admin route 401 clears token, sets flash, redirects once across concurrent calls
resetUnauthorizedRedirectState()
{
  const assigned = []
  const localStorage = createMockStorage({ 'auth.token': 'Bearer stale' })
  const sessionStorage = createMockStorage()
  const env = {
    location: { pathname: '/admin/invoices', assign: (url) => assigned.push(url) },
    localStorage,
    sessionStorage,
  }
  assert.equal(handleUnauthorizedRedirect('Unauthenticated.', env), true)
  assert.equal(handleUnauthorizedRedirect('Second 401', env), true)
  assert.deepEqual(assigned, ['/login'])
  assert.equal(localStorage.getItem('auth.token'), null)
  assert.equal(sessionStorage.getItem('admin_auth_flash'), 'Unauthenticated.')
}

// Customer portal route 401 redirects to customer login with customer_auth_flash
resetUnauthorizedRedirectState()
{
  const assigned = []
  const localStorage = createMockStorage()
  const sessionStorage = createMockStorage()
  const redirected = handleUnauthorizedRedirect('Unauthenticated.', {
    location: { pathname: '/acme-co/customer/invoices', assign: (url) => assigned.push(url) },
    localStorage,
    sessionStorage,
  })
  assert.equal(redirected, true)
  assert.deepEqual(assigned, ['/acme-co/customer/login'])
  assert.equal(sessionStorage.getItem('customer_auth_flash'), 'Unauthenticated.')
}

// Throwing storage getters must not block navigation or leave redirect state stuck
resetUnauthorizedRedirectState()
{
  const assigned = []
  const env = {
    location: { pathname: '/admin/invoices', assign: (url) => assigned.push(url) },
  }
  Object.defineProperty(env, 'localStorage', {
    get() {
      throw new Error('SecurityError')
    },
  })
  Object.defineProperty(env, 'sessionStorage', {
    get() {
      throw new Error('SecurityError')
    },
  })
  assert.equal(handleUnauthorizedRedirect('Unauthenticated.', env), true)
  assert.deepEqual(assigned, ['/login'])
}

const craterConfig = await read('config/crater.php')
assert.equal(
  craterConfig.includes("'/admin/settings/api-tokens'"),
  true,
  'config/crater.php must include /admin/settings/api-tokens in setting_menu',
)

const adminRouter = await read('resources/scripts/admin/admin-router.js')
assert.match(
  adminRouter,
  /path:\s*'api-tokens'[\s\S]*?meta:\s*\{\s*isOwner:\s*true\s*\}/,
  'admin-router.js must guard api-tokens route with meta.isOwner',
)

const apiTokenStoreSource = await read('resources/scripts/admin/stores/api-token.js')
assert.equal(
  apiTokenStoreSource.includes('this.plainTextToken') ||
    apiTokenStoreSource.includes('this.plain_text_token'),
  false,
  'api-token store must not persist plain_text_token in Pinia state',
)
assert.equal(
  apiTokenStoreSource.includes("Ls.get('selectedCompany') === requestCompanyId"),
  true,
  'api-token store must discard stale list responses from a previous company',
)

const apiTokenModalSource = await read(
  'resources/scripts/admin/components/modal-components/ApiTokenModal.vue',
)
assert.equal(
  apiTokenModalSource.includes('v-html'),
  false,
  'ApiTokenModal.vue must not use v-html',
)
assert.equal(
  apiTokenModalSource.includes("plainTextToken.value = ''"),
  true,
  'ApiTokenModal.vue must clear one-time plainTextToken ref on close/unmount',
)
assert.equal(
  apiTokenModalSource.includes('activeSession !== sessionCounter'),
  true,
  'ApiTokenModal.vue must bind token creation to the active modal session',
)

const apiTokensSettingSource = await read(
  'resources/scripts/admin/views/settings/ApiTokensSetting.vue',
)
assert.equal(
  apiTokensSettingSource.includes('dialogStore.openDialog('),
  true,
  'ApiTokensSetting.vue must confirm rotate and revoke via dialogStore',
)
assert.equal(
  apiTokensSettingSource.includes('isRotating.value'),
  true,
  'ApiTokensSetting.vue must guard against concurrent token rotations',
)
assert.match(
  apiTokensSettingSource,
  /function openCreateModal\(\)\s*\{\s*if\s*\(isRotating\.value\)\s*\{\s*return\s*\}/,
  'ApiTokensSetting.vue must block opening Create Token modal while a rotation is pending',
)

// PWA and offline notification assertions
const pwaNotifierSource = await read('resources/scripts/components/pwa/PwaNotifier.vue')
assert.equal(
  pwaNotifierSource.includes('Reconnect before saving changes'),
  true,
  'PwaNotifier must instruct reconnect before saving changes and not promise auto-sync'
)

const viteConfigSource = await read('vite.config.ts')
assert.equal(
  viteConfigSource.includes("url.pathname.includes('/receipt')") &&
    viteConfigSource.indexOf("url.pathname.includes('/receipt')") <
      viteConfigSource.indexOf("request.destination === 'image'"),
  true,
  'vite.config.ts must place receipt route before image caching rule'
)
assert.match(
  viteConfigSource,
  /url\.pathname\.includes\('\/receipt'\)[\s\S]*?handler:\s*'NetworkOnly'/,
  'vite.config.ts must explicitly configure NetworkOnly handler for receipt routes'
)

const migrationSource = await read(
  'database/migrations/2026_11_25_000001_migrate_polymorphic_types_to_app_namespace.php'
)
assert.equal(
  migrationSource.includes('Company::chunkById(100'),
  true,
  'Polymorphic migration must use Company::chunkById for keyset pagination safety'
)

const dockerfileSource = await read('Dockerfile')
assert.equal(
  dockerfileSource.includes('COPY --from=frontend-builder /app/public/sw.js /app/public/workbox-*.js /var/www/public/'),
  true,
  'Dockerfile must copy generated service worker and workbox scripts into runtime public directory'
)

const ciWorkflowSource = await read('.github/workflows/ci.yaml')
assert.equal(
  ciWorkflowSource.includes('public/sw.js') && ciWorkflowSource.includes('public/workbox-*.js'),
  true,
  'CI workflow must upload service worker and workbox scripts in frontend-build artifact'
)

const draftHelperFile = 'resources/scripts/helpers/use-document-draft.js'
const draftHelperSource = await read(draftHelperFile)
const draftFormFiles = [
  'resources/scripts/admin/views/invoices/create/InvoiceCreate.vue',
  'resources/scripts/admin/views/estimates/create/EstimateCreate.vue',
  'resources/scripts/admin/views/recurring-invoices/create/RecurringInvoiceCreate.vue',
  'resources/scripts/admin/views/payments/Create.vue',
  'resources/scripts/admin/views/expenses/Create.vue',
]

// ponytail: this harness scans source text, so these assertions prove wiring and
// the single-owner rule only. Whether a restored draft actually repopulates a
// form, and whether tampered storage is filtered, still needs a browser pass.
for (const file of draftFormFiles) {
  const content = await read(file)
  assert.equal(
    content.includes('useDocumentDraft'),
    true,
    `${file} must persist drafts through the shared helper`,
  )
  assert.equal(
    content.includes('discardDraft'),
    true,
    `${file} must expose a draft clear control`,
  )
  assert.equal(
    content.includes("Ls.set('crater:draft") || content.includes('draft:key'),
    false,
    `${file} must not build or write draft keys itself`,
  )
}

for (const file of scripts) {
  if (file === draftHelperFile) {
    continue
  }
  const content = await read(file)
  assert.equal(
    content.includes('crater:draft'),
    false,
    `${file} must not duplicate the draft key namespace owned by ${draftHelperFile}`,
  )
}

assert.equal(
  draftHelperSource.includes('${DRAFT_PREFIX}:${entity}:${mode}:${companyId}'),
  true,
  'draft keys must carry entity, mode, and company scope',
)
assert.equal(
  draftHelperSource.includes('Object.assign(form, incoming)'),
  true,
  'draft restore must apply the sanitized payload',
)
assert.equal(
  draftHelperSource.includes('Object.assign(form, stored.data)'),
  false,
  'draft restore must filter stored data before applying it',
)
assert.equal(
  draftHelperSource.includes("'id',") &&
    draftHelperSource.includes("'company_id',") &&
    draftHelperSource.includes("'paid_status',"),
  true,
  'draft exclusions must keep server-owned identifiers out of stored payloads',
)

assert.equal(
  draftHelperSource.includes('function pruneNested('),
  true,
  'draft filtering must recurse into nested objects and arrays',
)
assert.equal(
  draftHelperSource.includes('payload[field] = pruneNested(value)'),
  true,
  'draft write path must prune nested server-owned values',
)
assert.equal(
  draftHelperSource.includes('clean[field] = pruneNested(value)'),
  true,
  'draft read path must prune nested server-owned values',
)
assert.equal(
  draftHelperSource.includes("key.split(':')[4] !== String(companyId)"),
  true,
  'draft keys must match the company segment positionally rather than by substring',
)

const estimateStoreForCompatibility = await read(
  'resources/scripts/admin/stores/estimate.js',
)
const taxTypeStoreForCompatibility = await read(
  'resources/scripts/admin/stores/tax-type.js',
)
assert.match(
  taxTypeStoreForCompatibility,
  /\.get\(`\/api\/v1\/tax-types`,\s*\{\s*params\s*\}\)/s,
  'tax type requests must preserve the original params config shape',
)
assert.match(
  estimateStoreForCompatibility,
  /fetchTaxTypes\(\{\s*limit:\s*'all'\s*\}\)/,
  'estimate setup must preserve its original limit=all request contract',
)
const boundedOptionListSource = source.replace(
  estimateStoreForCompatibility,
  '',
)
assert.equal(
  boundedOptionListSource.includes("limit: 'all'"),
  false,
  'option lists must request bounded pages instead of limit=all outside the approved estimate request',
)
assert.equal(
  boundedOptionListSource.includes('limit: "all"'),
  false,
  'option lists must request bounded pages instead of limit=all outside the approved estimate request',
)
for (const file of [
  'resources/scripts/admin/views/invoices/View.vue',
  'resources/scripts/admin/views/estimates/View.vue',
  'resources/scripts/admin/views/payments/View.vue',
  'resources/scripts/admin/views/customers/partials/CustomerViewSidebar.vue',
  'resources/scripts/admin/views/recurring-invoices/partials/RecurringInvoiceViewSidebar.vue',
]) {
  const component = await read(file)
  assert.match(
    component,
    /removeEventListener\(['"]scroll['"]/,
    `${file} must remove its scroll listener on unmount`,
  )
  assert.match(component, /onUnmounted\(/, `${file} must clean up scroll listeners`)
}

assert.equal(
  taxTypeStoreForCompatibility.includes("params?.limit === 'all'"),
  true,
  'tax type complete-list fetches must translate limit=all into bounded pagination',
)
assert.equal(
  source.includes('fetchTaxTypes({ limit: \'all\' })'),
  true,
  'estimate complete-list callers must preserve the limit=all request contract',
)
for (const [file, storeSource] of [
  [
    'resources/scripts/admin/stores/payment.js',
    await read('resources/scripts/admin/stores/payment.js'),
  ],
  ['resources/scripts/admin/stores/expense.js', expenseStore],
]) {
  assert.match(
    storeSource,
    /updateFormData\(storeProp, data\)/,
    `${file} must expose the shared updateFormData action used by shared form components`,
  )
}
assert.equal(
  taxTypeStoreForCompatibility.includes('params?.all === true'),
  true,
  'tax type complete-list fetches must keep recognizing the legacy all parameter',
)

console.log('Frontend regression checks passed')
