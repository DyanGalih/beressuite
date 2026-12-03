import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useDebounceFn } from '@vueuse/core'
import Ls from '@/scripts/services/ls.js'
import { useCompanyStore } from '@/scripts/admin/stores/company'
import { useDraftStore } from '@/scripts/stores/draft'

const DRAFT_PREFIX = 'crater:draft'

// ponytail: fixed retention window, not a CompanySetting. Upgrade path is a
// per-company setting if a real data-retention requirement ever appears.
const DRAFT_RETENTION_MS = 7 * 24 * 60 * 60 * 1000
const DRAFT_DEBOUNCE_MS = 800

// ponytail: a fixed quiet period after a programmatic reset, not an event. The
// initial-settings actions resolve before their inner Promise.all settles and
// child editors fetch on their own schedule, so there is no single completion
// signal to resume on. The upgrade path is explicit dirty marking from real
// input events, which removes the timing assumption entirely.
const DRAFT_RESUME_DELAY_MS = 1500

// Values a draft must never carry, regardless of what a form object happens to
// hold. An edit form receives the entire API resource through Object.assign, so
// this guard also stops server-only fields from round-tripping as user input.
const NEVER_DRAFT = [
  'id',
  'company_id',
  'creator_id',
  'unique_hash',
  'paid_status',
  'due_amount',
  'sequence_number',
  'created_at',
  'updated_at',
  'total',
  'sub_total',
  'tax',
  'base_total',
  'base_sub_total',
  'base_tax',
  'base_discount_val',
  'base_due_amount',
  'base_amount',
  'currency',
  'invoices',
  'in_use',
  'attachment_receipt',
  'attachment_receipt_url',
  'attachment_receipt_meta',
  'receiptFiles',
  'maxPayableAmount',
]

const NEVER_DRAFT_SET = new Set(NEVER_DRAFT)

// Keys stripped from nested objects and arrays, such as a `customer` payload or
// an `items` row. Deliberately narrower than NEVER_DRAFT: a row's `id` is the
// client-generated key that CreateItems.vue relies on for its `:key` and for
// updateItem(index), so removing it at depth would break restored rows.
// ponytail: nested rows keep their `id`; the upgrade path is a per-entity nested
// schema if a nested identifier ever becomes authoritative server-side.
const NEVER_DRAFT_NESTED = [
  'company_id',
  'creator_id',
  'unique_hash',
  'sequence_number',
  'paid_status',
  'due_amount',
  'base_total',
  'base_sub_total',
  'base_tax',
  'base_discount_val',
  'base_due_amount',
  'base_amount',
  'created_at',
  'updated_at',
  'attachment_receipt',
  'attachment_receipt_url',
  'attachment_receipt_meta',
  'receiptFiles',
  'in_use',
]

const NEVER_DRAFT_NESTED_SET = new Set(NEVER_DRAFT_NESTED)

// Applied on both write and read, so stored drafts never carry tenant or derived
// values at any depth and a tampered nested object cannot reintroduce them.
function pruneNested(value) {
  if (Array.isArray(value)) {
    return value.map((item) => pruneNested(item))
  }

  // Date is an object whose keys are empty, so reducing it below would store an
  // inert {} instead of the picker value. vue-flatpickr-component can emit one.
  if (value instanceof Date) {
    return value
  }

  if (value && typeof value === 'object' && !isBinary(value)) {
    return Object.keys(value).reduce((acc, key) => {
      if (NEVER_DRAFT_NESTED_SET.has(key)) {
        return acc
      }

      acc[key] = pruneNested(value[key])

      return acc
    }, {})
  }

  return value
}

// The fields a user actually owns, per entity. Adding a field to a form means
// adding it here too, and the visible symptom of forgetting is a value that is
// simply not restored.
export const DRAFTABLE_FIELDS = {
  invoice: [
    'use_custom_number',
    'invoice_number',
    'customer',
    'customer_id',
    'template_name',
    'invoice_date',
    'due_date',
    'notes',
    'reference_number',
    'discount',
    'discount_type',
    'discount_val',
    'tax_per_item',
    'discount_per_item',
    'sales_tax_type',
    'sales_tax_address_type',
    'exchange_rate',
    'currency_id',
    'taxes',
    'items',
    'customFields',
    'fields',
    'selectedNote',
    'selectedCurrency',
  ],
  estimate: [
    'use_custom_number',
    'estimate_number',
    'customer',
    'customer_id',
    'template_name',
    'estimate_date',
    'expiry_date',
    'notes',
    'reference_number',
    'discount',
    'discount_type',
    'discount_val',
    'tax_per_item',
    'discount_per_item',
    'sales_tax_type',
    'sales_tax_address_type',
    'exchange_rate',
    'currency_id',
    'items',
    'taxes',
    'customFields',
    'fields',
    'selectedNote',
    'selectedCurrency',
  ],
  recurring_invoice: [
    'use_custom_number',
    'customer',
    'customer_id',
    'invoice_template_id',
    'template_name',
    'notes',
    'discount',
    'discount_type',
    'discount_val',
    'starts_at',
    'next_invoice_date',
    'status',
    'send_automatically',
    'frequency',
    'limit_by',
    'limit_count',
    'limit_date',
    'tax_per_item',
    'discount_per_item',
    'exchange_rate',
    'currency_id',
    'items',
    'taxes',
    'customFields',
    'fields',
    'selectedNote',
    'selectedFrequency',
  ],
  payment: [
    'use_custom_number',
    'payment_number',
    'customer_id',
    'selectedCustomer',
    'invoice_id',
    'payment_date',
    'amount',
    'payment_method_id',
    'currency_id',
    'exchange_rate',
    'notes',
    'customFields',
    'fields',
  ],
  expense: [
    'expense_category_id',
    'expense_date',
    'amount',
    'notes',
    'customer_id',
    'currency_id',
    'payment_method_id',
    'selectedCurrency',
    'exchange_rate',
    'customFields',
    'fields',
  ],
}

// A backend-generated document number must never return to a form as though the
// user had entered it. Custom mode is the only state that makes the value the
// user's own, and the number field is required alongside it.
const NUMBER_FIELD = {
  invoice: 'invoice_number',
  estimate: 'estimate_number',
  payment: 'payment_number',
}

function isBinary(value) {
  return (
    typeof File !== 'undefined' &&
    value instanceof File
  ) ||
    (typeof Blob !== 'undefined' && value instanceof Blob)
}

function resolveCompanyId() {
  // Only the server-hydrated company may scope a draft key. The persisted
  // `selectedCompany` value is plain writable storage, so using it as a fallback
  // would let a spoofed value place one tenant's financial draft in another
  // tenant's bucket. An unhydrated store therefore means no drafting at all:
  // persist() and restore() both refuse to run on an empty company id, which is
  // the correct degradation for a guess about tenancy.
  try {
    const { selectedCompany } = useCompanyStore()

    if (selectedCompany?.id) {
      return String(selectedCompany.id)
    }
  } catch {
    // No active pinia instance outside a mounted application.
  }

  return ''
}

function buildKey({ entity, mode, companyId, scope }) {
  const scopePart = scope ? `:${scope}` : ''

  return `${DRAFT_PREFIX}:${entity}:${mode}:${companyId}${scopePart}`
}

function buildPayload(entity, form, isEdit) {
  const allowed = DRAFTABLE_FIELDS[entity]
  const payload = {}

  if (!Array.isArray(allowed) || !form) {
    return payload
  }

  allowed.forEach((field) => {
    if (NEVER_DRAFT_SET.has(field) || !(field in form)) {
      return
    }

    // On a create form a generated number must never come back as though the
    // user had entered it, so it is drafted only in explicit custom mode. On an
    // edit form the number is an ordinary editable field and use_custom_number
    // is never set there, so it is always the user's own value.
    if (
      field === NUMBER_FIELD[entity] &&
      !isEdit &&
      !form.use_custom_number
    ) {
      return
    }

    const value = form[field]

    // An explicit null is a user decision, not an absence: clearing a nullable
    // field such as customer_id must be drafted, or a restore silently leaves
    // the server's original value in place. Only undefined means "no value".
    if (value === undefined || isBinary(value)) {
      return
    }

    payload[field] = pruneNested(value)
  })

  return payload
}

// Stored data is untrusted input: anything with file access to the browser
// profile, or any script on this origin, can rewrite a draft. The same allowlist
// that bounds writes must bound reads, or a tampered key could place `id`,
// `company_id`, or `status` into the submitted payload, and a `__proto__` key
// would reach Object.assign and replace the form object's prototype.
function sanitizeIncoming(entity, data, isEdit) {
  const allowed = DRAFTABLE_FIELDS[entity]
  const clean = {}

  if (!Array.isArray(allowed) || !data || typeof data !== 'object') {
    return clean
  }

  Object.keys(data).forEach((field) => {
    if (!allowed.includes(field) || NEVER_DRAFT_SET.has(field)) {
      return
    }

    if (
      field === NUMBER_FIELD[entity] &&
      !isEdit &&
      data.use_custom_number !== true
    ) {
      return
    }

    const value = data[field]

    // Explicit nulls are restored as well, so a cleared nullable field is not
    // silently reverted to the server's original value.
    if (value === undefined || isBinary(value)) {
      return
    }

    clean[field] = pruneNested(value)
  })

  return clean
}

// On an edit form the custom-field answers are read back out of `fields` by
// CreateCustomFields.vue's mergeExistingValues(), which runs whenever `fields`
// changes. Restoring only customFields[].value therefore loses the edited answer
// to the record's original one. Mirroring each restored answer into the matching
// fields entry keeps the merge consistent without touching a component that four
// entities share, and a form with no `fields` yet (a create) is left alone.
function applyCustomFieldAnswers(form) {
  const rows = form.customFields
  const stored = form.fields

  if (!Array.isArray(rows) || !Array.isArray(stored) || stored.length === 0) {
    return
  }

  rows.forEach((row) => {
    if (
      !row ||
      row.id === undefined ||
      row.value === undefined ||
      row.value === null
    ) {
      return
    }

    const match = stored.find((field) => field.custom_field_id === row.id)

    if (match) {
      match.default_answer = row.value
    }
  })
}

function readRaw(key) {
  try {
    const stored = Ls.get(key)

    return stored ? JSON.parse(stored) : null
  } catch {
    return null
  }
}

function writeRaw(key, value) {
  try {
    Ls.set(key, JSON.stringify(value))

    return true
  } catch {
    // Private browsing and quota exhaustion must degrade to no persistence
    // rather than throwing into a form the user is still typing in.
    return false
  }
}

function removeRaw(key) {
  try {
    Ls.remove(key)
  } catch {
    // Removal is best effort; a denied storage API leaves an inert key behind.
  }
}

export function listDraftKeys(companyId) {
  try {
    const keys = []

    for (let index = 0; index < localStorage.length; index += 1) {
      const key = localStorage.key(index)

      if (!key || !key.startsWith(`${DRAFT_PREFIX}:`)) {
        continue
      }

      // The company id always sits at segment index 4. A substring match would
      // also match a trailing scope segment, so clearing one company could
      // delete another company's draft whose invoice id happened to match.
      if (companyId && key.split(':')[4] !== String(companyId)) {
        continue
      }

      keys.push(key)
    }

    return keys
  } catch {
    return []
  }
}

export function clearAllDrafts(companyId = null) {
  listDraftKeys(companyId).forEach(removeRaw)
}

// Draft writers are disabled at logout before storage is cleared. Clearing keys
// alone is not enough: the form still mounted at that moment is dirty, and its
// unmount (and any pending debounced save) would write the financial draft back
// into storage immediately after it had been removed.
// A boolean cannot say which session a helper belongs to. Broadcasting an "open"
// state at login re-enabled stale helpers left over from the previous session, whose
// in-memory form contents a later edit or unload would write straight back after
// login had cleared storage — so a different user in the same company could restore
// another user's draft. Writers are instead bound to a session generation token: each
// helper captures the token when it is created and writes only while it is still
// current, which invalidates an old helper permanently rather than until next login.
const SESSION_KEY = `${DRAFT_PREFIX}:session`

function readGeneration() {
  try {
    return Ls.get(SESSION_KEY) || '0'
  } catch {
    return '0'
  }
}

let generation = readGeneration()

export function invalidateDraftWriters() {
  generation = String(Date.now())

  try {
    Ls.set(SESSION_KEY, generation)
  } catch {
    // A blocked storage API still invalidates this tab's existing helpers.
  }
}

if (typeof window !== 'undefined') {
  window.addEventListener('storage', (event) => {
    if (event.key !== SESSION_KEY) {
      return
    }

    // A removed or unreadable token still advances the local value, so other tabs
    // fail closed instead of keeping a previous session's writers alive.
    generation = event.newValue || `invalidated:${Date.now()}`
  })
}

/**
 * Mirrors a transaction document form into browser storage so an interrupted
 * session can be resumed, and owns restore, expiry, and clearing.
 *
 * Pinia stays the source of truth: this observes the store object and writes it
 * out, and never becomes the place form state lives.
 */
export default function useDocumentDraft({
  entity,
  store,
  formKey,
  recordId = null,
  scope = null,
  isLoading = () => false,
  onRestored = () => {},
} = {}) {
  const companyId = resolveCompanyId()
  const createdGeneration = generation
  const draftStore = useDraftStore()
  const isEditMode = !!recordId
  const mode = recordId ? String(recordId) : 'new'
  const key = buildKey({ entity, mode, companyId, scope })
  const hasDraft = ref(false)
  const dirty = ref(false)

  // Nothing is persisted until a real edit is observed, so an untouched form
  // stores no draft and the clear control stays disabled.
  // Programmatic writes must not count as user edits. Child editors replace
  // parts of the form object during their own initialization — for example
  // CreateCustomFields.vue assigns freshly fetched definitions into
  // customFields — and resetCurrentInvoice() swaps in a brand new stub object.
  // A deep watcher sees both as changes, which re-created the draft that
  // clear() had just removed and stored a draft for a form nobody had typed
  // into yet. Callers wrap those writes in suspend()/resume().
  // Two baselines, because one cannot express both rules. serverBaseline is the
  // untouched form state: matching it means there is nothing unsaved, so the
  // draft is dropped. restoredBaseline is the content of a draft the user has
  // restored but not yet re-edited: matching it means unsaved work is still
  // present and the draft must survive. A single baseline deleted exactly that
  // work on the second refresh.
  let serverBaseline = null
  let restoredBaseline = null
  let releaseSuppression = null
  let disposed = false
  const suspended = ref(false)

  const suspend = () => {
    suspended.value = true
    dirty.value = false
  }

  const resume = () => {
    suspended.value = false
    serverBaseline = null
    restoredBaseline = null
    captureBaseline()
  }

  const persist = () => {
    const form = store?.[formKey]

    // After teardown the store may already have been reset by the owning form's
    // own unmount hook, so a still-pending debounced write must not run: it
    // would overwrite the draft just saved with empty default values.
    if (disposed || !companyId || !form || !dirty.value || suspended.value) {
      return
    }

    if (generation !== createdGeneration) {
      return
    }

    const payload = buildPayload(entity, form, isEditMode)
    const serialized = JSON.stringify(payload)

    // Matching the untouched form means nothing is unsaved: dropping the draft
    // here is what stops a reverted edit from restoring deleted text later.
    if (serialized === serverBaseline) {
      removeRaw(key)
      hasDraft.value = false

      return
    }

    // Matching a restored draft means unsaved work the user has not changed
    // since restoring it. It must not be deleted on the next refresh or
    // unmount, or a draft could be recovered exactly once and then lost.
    if (restoredBaseline !== null && serialized === restoredBaseline) {
      return
    }

    writeRaw(key, { savedAt: Date.now(), data: payload })
    hasDraft.value = true
  }

  const captureBaseline = () => {
    if (serverBaseline !== null) {
      return
    }

    const form = store?.[formKey]
    serverBaseline = form ? JSON.stringify(buildPayload(entity, form, isEditMode)) : null
  }

  const persistDebounced = useDebounceFn(persist, DRAFT_DEBOUNCE_MS)
  let stopWatcher = null

  const start = () => {
    if (stopWatcher) {
      return
    }

    captureBaseline()

    stopWatcher = watch(
      () => store?.[formKey],
      () => {
        // Data written while the form is still loading belongs to the server,
        // not to the user, so it must not be captured as a draft. The same
        // applies while a caller is deliberately rewriting the form.
        if (isLoading() || suspended.value) {
          return
        }

        dirty.value = true
        persistDebounced()
      },
      { deep: true }
    )

  }

  // Vue registers lifecycle hooks synchronously during setup(), so teardown is
  // installed here rather than inside start(), which the forms call only after
  // asynchronous loading finishes. Registering it in start() silently installed
  // nothing, leaving the watcher and the unload listener alive after navigation —
  // so a second document's edits could be written under the first document's key.
  window.addEventListener('beforeunload', persist)

  onBeforeUnmount(() => {
    persist()
    disposed = true
    dirty.value = false
    stopWatcher?.()
    stopWatcher = null
    releaseSuppression?.()
    window.removeEventListener('beforeunload', persist)
  })

  const restore = ({ serverUpdatedAt = null } = {}) => {
    if (!companyId) {
      return false
    }

    const stored = readRaw(key)

    if (!stored?.data) {
      return false
    }

    const age = Date.now() - Number(stored.savedAt || 0)

    if (!Number.isFinite(age) || age > DRAFT_RETENTION_MS) {
      removeRaw(key)

      return false
    }

    // An edit draft that predates the record's own last change is stale: the
    // server wins and the draft is dropped rather than merged.
    if (recordId && serverUpdatedAt) {
      const serverTime = new Date(serverUpdatedAt).getTime()

      if (Number.isFinite(serverTime) && Number(stored.savedAt) < serverTime) {
        removeRaw(key)

        return false
      }
    }

    const form = store?.[formKey]
    const incoming = sanitizeIncoming(entity, stored.data, isEditMode)

    if (!form || Object.keys(incoming).length === 0) {
      removeRaw(key)

      return false
    }

    // A tampered draft can pair a customer object with a different customer id.
    // Neither can be trusted, so both are dropped and the user re-selects.
    if (
      incoming.customer &&
      incoming.customer_id &&
      incoming.customer.id !== incoming.customer_id
    ) {
      delete incoming.customer
      delete incoming.customer_id
    }

    captureBaseline()

    // Announced so child editors that fetch their own data on store changes
    // skip it for this cascade: the currency converter would otherwise fetch a
    // live rate over the drafted exchange_rate, and the custom-field list would
    // re-merge server answers over restored ones.
    draftStore.isRestoring = true

    Object.assign(form, incoming)
    applyCustomFieldAnswers(form)
    restoredBaseline = JSON.stringify(buildPayload(entity, form, isEditMode))
    hasDraft.value = true
    dirty.value = true
    onRestored(stored)

    nextTick(() => {
      draftStore.isRestoring = false
    })

    return true
  }

  const clear = () => {
    removeRaw(key)
    hasDraft.value = false
    dirty.value = false
  }

  // Runs a programmatic form rewrite — clear, reset, re-seed — without letting
  // the resulting mutations look like user edits, then re-baselines once the
  // form has settled.
  const SUPPRESS_EVENTS = ['pointerdown', 'keydown', 'change']

  const withSuppressedWrite = (applyChanges) => {
    suspend()
    hasDraft.value = false

    try {
      applyChanges()
    } catch {
      // A failing reset must still leave the form observable for the user.
    }

    // Suppression exists only to hide the programmatic rewrite, so it ends at
    // the first genuine interaction rather than after a fixed interval — a
    // blind delay silently discarded real keystrokes and then recorded them as
    // the baseline. Listening in the capture phase means this runs before the
    // form's own handler, so the edit itself is still measured against the
    // pre-edit baseline. The timeout only bounds the case where the user never
    // interacts.
    const release = () => {
      SUPPRESS_EVENTS.forEach((event) =>
        window.removeEventListener(event, release, true)
      )
      clearTimeout(timer)
      releaseSuppression = null
      resume()
    }

    SUPPRESS_EVENTS.forEach((event) =>
      window.addEventListener(event, release, true)
    )

    const timer = setTimeout(release, DRAFT_RESUME_DELAY_MS)

    releaseSuppression = () => {
      SUPPRESS_EVENTS.forEach((event) =>
        window.removeEventListener(event, release, true)
      )
      clearTimeout(timer)
      releaseSuppression = null
    }
  }

  return {
    start,
    restore,
    clear,
    suspend,
    resume,
    withSuppressedWrite,
    hasDraft,
    key,
  }
}
