<template>
  <PaymentModeModal />

  <BasePage class="relative payment-create">
    <form action="" @submit.prevent="submitPaymentData">
      <BasePageHeader :title="pageTitle" class="mb-5">
        <BaseBreadcrumb>
          <BaseBreadcrumbItem
            :title="$t('general.home')"
            to="/admin/dashboard"
          />
          <BaseBreadcrumbItem
            :title="$tc('payments.payment', 2)"
            to="/admin/payments"
          />
          <BaseBreadcrumbItem :title="pageTitle" to="#" active />
        </BaseBreadcrumb>

        <template #actions>
          <BaseButton
            variant="primary-outline"
            type="button"
            class="mr-3"
            :disabled="!hasDraft"
            @click="discardDraft"
          >
            {{ $t('general.clear_draft') }}
          </BaseButton>

          <BaseButton
            :loading="isSaving"
            :disabled="isSaving"
            variant="primary"
            type="submit"
            class="hidden sm:flex"
          >
            <template #left="slotProps">
              <BaseIcon
                v-if="!isSaving"
                name="SaveIcon"
                :class="slotProps.class"
              />
            </template>
            {{
              isEdit
                ? $t('payments.update_payment')
                : $t('payments.save_payment')
            }}
          </BaseButton>
        </template>
      </BasePageHeader>

      <BaseCard>
        <BaseInputGrid>
          <BaseInputGroup
            :label="$t('payments.date')"
            :content-loading="isLoadingContent"
            required
            :error="
              v$.currentPayment.payment_date.$error &&
              v$.currentPayment.payment_date.$errors[0].$message
            "
          >
            <BaseDatePicker
              v-model="paymentStore.currentPayment.payment_date"
              :content-loading="isLoadingContent"
              :calendar-button="true"
              calendar-button-icon="calendar"
              :invalid="v$.currentPayment.payment_date.$error"
              @update:modelValue="v$.currentPayment.payment_date.$touch()"
            />
          </BaseInputGroup>

          <BaseInputGroup
            :label="$t('payments.payment_number')"
            :content-loading="isLoadingContent"
            :required="
              isEdit || paymentStore.currentPayment.use_custom_number
            "
            :help-text="
              isEdit
                ? ''
                : $t(
                    paymentStore.currentPayment.use_custom_number
                      ? 'payments.custom_number_help'
                      : 'payments.automatic_number_help'
                  )
            "
            :error="
              v$.currentPayment.payment_number.$error &&
              v$.currentPayment.payment_number.$errors[0].$message
            "
          >
            <BaseInput
              v-model="paymentStore.currentPayment.payment_number"
              :content-loading="isLoadingContent"
              :disabled="
                !isEdit && !paymentStore.currentPayment.use_custom_number
              "
              @input="v$.currentPayment.payment_number.$touch()"
            />
            <BaseCheckbox
              v-if="!isEdit"
              v-model="paymentStore.currentPayment.use_custom_number"
              class="mt-2"
              :label="$t('payments.use_custom_number')"
            />
          </BaseInputGroup>

          <BaseInputGroup
            :label="$t('payments.customer')"
            :error="
              v$.currentPayment.customer_id.$error &&
              v$.currentPayment.customer_id.$errors[0].$message
            "
            :content-loading="isLoadingContent"
            required
          >
            <BaseCustomerSelectInput
              v-model="paymentStore.currentPayment.customer_id"
              :content-loading="isLoadingContent"
              v-if="!isLoadingContent"
              :invalid="v$.currentPayment.customer_id.$error"
              :placeholder="$t('customers.select_a_customer')"
              show-action
              @update:modelValue="
                selectNewCustomer(paymentStore.currentPayment.customer_id)
              "
            />
          </BaseInputGroup>

          <BaseInputGroup
            :content-loading="isLoadingContent"
            :label="$t('payments.invoice')"
            :help-text="
              selectedInvoice
                ? `Due Amount: ${
                    paymentStore.currentPayment.maxPayableAmount / 100
                  }`
                : ''
            "
          >
            <BaseMultiselect
              v-model="paymentStore.currentPayment.invoice_id"
              :content-loading="isLoadingContent"
              value-prop="id"
              track-by="invoice_number"
              label="invoice_number"
              :options="invoiceList"
              :loading="isLoadingInvoices"
              :placeholder="$t('invoices.select_invoice')"
              @select="onSelectInvoice"
            >
              <template #singlelabel="{ value }">
                <div class="absolute left-3.5">
                  {{ value.invoice_number }} ({{
                    utils.formatMoney(value.total, value.customer.currency)
                  }})
                </div>
              </template>

              <template #option="{ option }">
                {{ option.invoice_number }} ({{
                  utils.formatMoney(option.total, option.customer.currency)
                }})
              </template>
            </BaseMultiselect>
          </BaseInputGroup>

          <BaseInputGroup
            :label="$t('payments.amount')"
            :content-loading="isLoadingContent"
            :error="
              v$.currentPayment.amount.$error &&
              v$.currentPayment.amount.$errors[0].$message
            "
            required
          >
            <div class="relative w-full">
              <BaseMoney
                :key="paymentStore.currentPayment.currency"
                v-model="amount"
                :currency="paymentStore.currentPayment.currency"
                :content-loading="isLoadingContent"
                :invalid="v$.currentPayment.amount.$error"
                @update:modelValue="v$.currentPayment.amount.$touch()"
              />
            </div>
          </BaseInputGroup>

          <BaseInputGroup
            :content-loading="isLoadingContent"
            :label="$t('payments.payment_mode')"
          >
            <BaseMultiselect
              v-model="paymentStore.currentPayment.payment_method_id"
              :content-loading="isLoadingContent"
              label="name"
              value-prop="id"
              track-by="name"
              :options="paymentStore.paymentModes"
              :placeholder="$t('payments.select_payment_mode')"
              searchable
            >
              <template #action>
                <BaseSelectAction @click="addPaymentMode">
                  <BaseIcon
                    name="PlusIcon"
                    class="h-4 mr-2 -ml-2 text-center text-primary-400"
                  />
                  {{ $t('settings.payment_modes.add_payment_mode') }}
                </BaseSelectAction>
              </template>
            </BaseMultiselect>
          </BaseInputGroup>

          <ExchangeRateConverter
            :store="paymentStore"
            store-prop="currentPayment"
            :v="v$.currentPayment"
            :is-loading="isLoadingContent"
            :is-edit="isEdit"
            :customer-currency="paymentStore.currentPayment.currency_id"
          />
        </BaseInputGrid>

        <!-- Payment Custom Fields -->
        <PaymentCustomFields
          :key="fieldsReloadKey"
          type="Payment"
          :is-edit="isEdit"
          :is-loading="isLoadingContent"
          :store="paymentStore"
          store-prop="currentPayment"
          :custom-field-scope="paymentValidationScope"
          class="mt-6"
        />

        <!-- Payment Note field -->
        <div class="relative mt-6">
          <div
            class="
              z-20
              float-right
              text-sm
              font-semibold
              leading-5
              text-primary-400
            "
          >
            <SelectNotePopup type="Payment" @select="onSelectNote" />
          </div>

          <label class="mb-4 text-sm font-medium text-gray-800">
            {{ $t('estimates.notes') }}
          </label>

          <BaseCustomInput
            v-model="paymentStore.currentPayment.notes"
            :content-loading="isLoadingContent"
            :fields="PaymentFields"
            class="mt-1"
          />
        </div>

        <BaseButton
          :loading="isSaving"
          :content-loading="isLoadingContent"
          variant="primary"
          type="submit"
          class="flex justify-center w-full mt-4 sm:hidden md:hidden"
        >
          <template #left="slotProps">
            <BaseIcon
              v-if="!isSaving"
              name="SaveIcon"
              :class="slotProps.class"
            />
          </template>
          {{
            isEdit ? $t('payments.update_payment') : $t('payments.save_payment')
          }}
        </BaseButton>
      </BaseCard>
    </form>
  </BasePage>
</template>

<script setup>
import ExchangeRateConverter from '@/scripts/admin/components/estimate-invoice-common/ExchangeRateConverter.vue'

import {
  ref,
  reactive,
  computed,
  inject,
  watch,
  watchEffect,
  onBeforeUnmount,
} from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import {
  required,
  numeric,
  helpers,
  between,
  requiredIf,
  decimal,
} from '@vuelidate/validators'

import useVuelidate from '@vuelidate/core'
import { useCustomerStore } from '@/scripts/admin/stores/customer'
import { usePaymentStore } from '@/scripts/admin/stores/payment'
import { useNotificationStore } from '@/scripts/stores/notification'
import { useCustomFieldStore } from '@/scripts/admin/stores/custom-field'
import { useCompanyStore } from '@/scripts/admin/stores/company'
import { useModalStore } from '@/scripts/stores/modal'
import { useInvoiceStore } from '@/scripts/admin/stores/invoice'
import { useGlobalStore } from '@/scripts/admin/stores/global'

import SelectNotePopup from '@/scripts/admin/components/SelectNotePopup.vue'
import PaymentCustomFields from '@/scripts/admin/components/custom-fields/CreateCustomFields.vue'
import PaymentModeModal from '@/scripts/admin/components/modal-components/PaymentModeModal.vue'
import useDocumentDraft from '@/scripts/helpers/use-document-draft'
import { useDialogStore } from '@/scripts/stores/dialog'

const route = useRoute()
const router = useRouter()

const paymentStore = usePaymentStore()
const notificationStore = useNotificationStore()
const dialogStore = useDialogStore()
const customerStore = useCustomerStore()
const customFieldStore = useCustomFieldStore()
const companyStore = useCompanyStore()
const modalStore = useModalStore()
const invoiceStore = useInvoiceStore()
const globalStore = useGlobalStore()

const utils = inject('utils')
const { t } = useI18n()

let isSaving = ref(false)
let isLoadingInvoices = ref(false)
let invoiceList = ref([])
const selectedInvoice = ref(null)

const paymentValidationScope = 'newEstimate'

const PaymentFields = reactive([
  'customer',
  'company',
  'customerCustom',
  'payment',
  'paymentCustom',
])

const amount = computed({
  get: () => paymentStore.currentPayment.amount / 100,
  set: (value) => {
    paymentStore.updateCurrentPayment({ amount: Math.round(value * 100) })
  },
})

const isLoadingContent = computed(() => paymentStore.isFetchingInitialData)

const isEdit = computed(() => route.name === 'payments.edit')

const pageTitle = computed(() => {
  if (isEdit.value) {
    return t('payments.edit_payment')
  }
  return t('payments.new_payment')
})

const rules = computed(() => {
  return {
    currentPayment: {
      customer_id: {
        required: helpers.withMessage(t('validation.required'), required),
      },
      payment_date: {
        required: helpers.withMessage(t('validation.required'), required),
      },
      payment_number: {
        required: helpers.withMessage(
          t('validation.required'),
          requiredIf(
            () =>
              isEdit.value || paymentStore.currentPayment.use_custom_number
          )
        ),
      },
      amount: {
        required: helpers.withMessage(t('validation.required'), required),
        between: helpers.withMessage(
          t('validation.payment_greater_than_due_amount'),
          between(0, paymentStore.currentPayment.maxPayableAmount)
        ),
      },
      exchange_rate: {
        required: requiredIf(function () {
          helpers.withMessage(t('validation.required'), required)
          return paymentStore.showExchangeRate
        }),
        decimal: helpers.withMessage(
          t('validation.valid_exchange_rate'),
          decimal
        ),
      },
    },
  }
})

const v$ = useVuelidate(rules, paymentStore, {
  $scope: paymentValidationScope,
})

watchEffect(() => {
  // fetch customer and its invoices
  paymentStore.currentPayment.customer_id
    ? onCustomerChange(paymentStore.currentPayment.customer_id)
    : ''
  if (route.query.customer) {
    paymentStore.updateCurrentPayment({ customer_id: route.query.customer })
  }
})

// Reset State on Create
paymentStore.resetCurrentPayment()

if (route.query.customer) {
  paymentStore.updateCurrentPayment({ customer_id: route.query.customer })
}

paymentStore.fetchPaymentInitialData(isEdit.value)

if (route.params.id && !isEdit.value) {
  setInvoiceFromUrl()
}

// `payments/:id/create` reuses this component, and there `route.params.id` is the
// invoice, not the payment. Draft identity must come from the route name or every
// invoice's payment draft would land in one shared bucket.
// Bumped on Clear so the custom-fields component re-runs its setup and refetches
// definitions: resetting the store empties customFields and nothing else repopulates it.
const fieldsReloadKey = ref(0)

// The saved payment's amount is what contributes to the invoice balance when
// recalculating the payable limit on an edit. Captured before a draft restore,
// because after a restore currentPayment.amount holds an unsaved draft value.
const savedPaymentAmount = ref(0)

const { restore, start, clear, withSuppressedWrite, hasDraft } = useDocumentDraft({
  entity: 'payment',
  store: paymentStore,
  formKey: 'currentPayment',
  recordId: isEdit.value ? route.params.id : null,
  scope: !isEdit.value && route.params.id ? route.params.id : null,
  isLoading: () => isLoadingContent.value,
})

watch(
  isLoadingContent,
  (loading) => {
    if (loading) {
      return
    }

    savedPaymentAmount.value = paymentStore.currentPayment.amount ?? 0

    if (restore({ serverUpdatedAt: paymentStore.currentPayment.updated_at })) {
      // The route is authoritative for which invoice a payment belongs to, so a
      // drafted invoice_id can never mis-attach this payment.
      if (!isEdit.value && route.params.id) {
        // Route parameters are strings while the invoice list holds numeric ids,
        // and the payable-amount lookup compares them with ===.
        paymentStore.updateCurrentPayment({ invoice_id: Number(route.params.id) })
      }

      notificationStore.showNotification({
        type: 'success',
        message: t('general.draft_restored'),
      })
    }

    start()
  },
  { immediate: true }
)

function discardDraft() {
  dialogStore
    .openDialog({
      title: t('general.are_you_sure'),
      message: t('general.draft_clear_confirm'),
      yesLabel: t('general.ok'),
      noLabel: t('general.cancel'),
      variant: 'danger',
      size: 'lg',
      hideNoButton: false,
    })
    .then((confirmed) => {
      if (!confirmed) {
        return
      }

      withSuppressedWrite(() => {
        clear()
        fieldsReloadKey.value += 1
        paymentStore.resetCurrentPayment()

        // Re-apply the route context in the same order the form opened with:
        // resetting to the stub otherwise leaves a link-scoped payment without
        // its customer or invoice, forcing the user to pick them again.
        if (route.query.customer) {
          paymentStore.updateCurrentPayment({ customer_id: route.query.customer })
        }

        paymentStore.fetchPaymentInitialData(isEdit.value, {
          recordId: route.params.id ?? null,
        })

        if (route.params.id && !isEdit.value) {
          setInvoiceFromUrl()
        }
      })
    })
}

async function addPaymentMode() {
  modalStore.openModal({
    title: t('settings.payment_modes.add_payment_mode'),
    componentName: 'PaymentModeModal',
  })
}

function onSelectNote(data) {
  paymentStore.updateCurrentPayment({ notes: '' + data.notes })
}

async function setInvoiceFromUrl() {
  let res = await invoiceStore.fetchInvoice(route?.params?.id)

  paymentStore.updateCurrentPayment({
    customer_id: res.data.data.customer.id,
    invoice_id: res.data.data.id,
  })
}

async function onSelectInvoice(id) {
  if (id) {
    selectedInvoice.value = invoiceList.value.find((inv) => inv.id === id)

    amount.value = selectedInvoice.value.due_amount / 100
    paymentStore.updateCurrentPayment({
      maxPayableAmount: selectedInvoice.value.due_amount,
    })
  }
}

function onCustomerChange(customer_id) {
  if (customer_id) {
    let data = {
      customer_id: customer_id,
      status: 'DUE',
      all: true,
    }

    if (isEdit.value) {
      data.status = ''
    }

    isLoadingInvoices.value = true

    Promise.all([
      invoiceStore.fetchInvoices(data),
      customerStore.fetchCustomer(customer_id),
    ])
      .then(async ([res1, res2]) => {
        if (res1) {
          invoiceList.value = [...res1.data.data]
        }

        if (res2 && res2.data) {
          paymentStore.updateCurrentPayment({
            selectedCustomer: res2.data.data,
            customer: res2.data.data,
            currency: res2.data.data.currency,
          })
          if(isEdit.value && !customerStore.editCustomer && paymentStore.currentPayment.customer_id) {
            customerStore.setEditCustomer(res2.data.data)
          }
        }

        if (paymentStore.currentPayment.invoice_id) {
          selectedInvoice.value = invoiceList.value.find(
            (inv) => inv.id === paymentStore.currentPayment.invoice_id
          )

          // Only an existing payment already contributes its saved amount. For
          // a new payment the unsaved amount must not raise the payable limit,
          // and on an edit the figure has to be the saved one rather than a
          // restored draft value, which is not yet part of the balance.
          paymentStore.updateCurrentPayment({
            maxPayableAmount: isEdit.value
              ? selectedInvoice.value.due_amount + savedPaymentAmount.value
              : selectedInvoice.value.due_amount,
          })

          if (amount.value === 0) {
            amount.value = selectedInvoice.value.due_amount / 100
          }
        }

        if (isEdit.value) {
          // remove all invoices that are paid except currently selected invoice
          invoiceList.value = invoiceList.value.filter((v) => {
            return (
              v.due_amount > 0 || v.id == paymentStore.currentPayment.invoice_id
            )
          })
        }

        isLoadingInvoices.value = false
      })
      .catch((error) => {
        isLoadingInvoices.value = false
      })
  }
}
onBeforeUnmount(() => {
  paymentStore.resetCurrentPayment()
  invoiceList.value = []
  customerStore.setEditCustomer(null)
})

async function submitPaymentData() {
  v$.value.$touch()

  if (v$.value.$invalid) {
    return false
  }

  isSaving.value = true

  let data = {
    ...paymentStore.currentPayment,
  }

  let response = null

  try {
    const action = isEdit.value
      ? paymentStore.updatePayment
      : paymentStore.addPayment

    response = await action(data)

    clear()
    router.push(`/admin/payments/${response.data.data.id}/view`)
  } catch (err) {
    isSaving.value = false
  }
}

function selectNewCustomer(id) {
  selectedInvoice.value = null
  paymentStore.updateCurrentPayment({ invoice_id: null, amount: 0 })
  invoiceList.value = []
}
</script>
