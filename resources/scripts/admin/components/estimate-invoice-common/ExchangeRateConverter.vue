<template>
  <BaseInputGroup
    v-if="store.showExchangeRate && selectedCurrency"
    :content-loading="isFetching && !isEdit"
    :label="$t('settings.exchange_rate.exchange_rate')"
    :error="v.exchange_rate.$error && v.exchange_rate.$errors[0].$message"
    required
  >
    <template #labelRight>
      <div v-if="hasActiveProvider && isEdit">
        <BaseIcon
          v-tooltip="{ content: 'Fetch Latest Exchange rate' }"
          name="RefreshIcon"
          :class="`h-4 w-4 text-primary-500 cursor-pointer outline-none ${
            isFetching
              ? ' animate-spin rotate-180 cursor-not-allowed pointer-events-none '
              : ''
          }`"
          @click="getCurrenctExchangeRate(customerCurrency)"
        />
      </div>
    </template>
    <BaseInput
      v-model="exchangeRate"
      :content-loading="isFetching && !isEdit"
      :addon="`1 ${selectedCurrency.code} =`"
      :disabled="isFetching"
      @input="v.exchange_rate.$touch()"
    >
      <template #right>
        <span class="text-gray-500 sm:text-sm">
          {{ companyCurrency.code }}
        </span>
      </template>
    </BaseInput>
    <span class="text-gray-400 text-xs mt-2 font-light">
      {{
        $t('settings.exchange_rate.exchange_help_text', {
          currency: selectedCurrency.code,
          baseCurrency: companyCurrency.code,
        })
      }}
    </span>
  </BaseInputGroup>
</template>

<script setup>
import { watch, computed, ref, onBeforeUnmount } from 'vue'
import { useGlobalStore } from '@/scripts/admin/stores/global'
import { useCompanyStore } from '@/scripts/admin/stores/company'
import { useExchangeRateStore } from '@/scripts/admin/stores/exchange-rate'
import { useDraftStore } from '@/scripts/stores/draft'

const props = defineProps({
  v: {
    type: Object,
    default: null,
  },
  isLoading: {
    type: Boolean,
    default: false,
  },
  store: {
    type: Object,
    default: null,
  },
  storeProp: {
    type: String,
    default: '',
  },
  isEdit: {
    type: Boolean,
    default: false,
  },
  customerCurrency: {
    type: [String, Number],
    default: null,
  },
})
const globalStore = useGlobalStore()
const companyStore = useCompanyStore()
const exchangeRateStore = useExchangeRateStore()
const draftStore = useDraftStore()
const hasActiveProvider = ref(false)
let isFetching = ref(false)

globalStore.fetchCurrencies()

const companyCurrency = computed(() => {
  return companyStore.selectedCompanyCurrency
})

const selectedCurrency = computed(() => {
  return globalStore.currencies.find(
    (c) => c.id === props.store[props.storeProp].currency_id
  )
})

const exchangeRate = computed({
  get: () => props.store[props.storeProp].exchange_rate,
  set: (value) => {
    props.store.updateFormData(props.storeProp, { exchange_rate: value })
  },
})

const isCurrencyDiffrent = computed(() => {
  return companyCurrency.value.id !== props.customerCurrency
})

watch(
  () => props.store[props.storeProp].customer,
  (v) => {
    // A draft restores customer and currency_id together; deriving the currency
    // from the customer here would discard a currency the user had chosen.
    if (draftStore.isRestoring) {
      return
    }

    setCustomerCurrency(v)
  },
  { deep: true }
)

watch(
  () => props.store[props.storeProp].currency_id,
  (v) => {
    onChangeCurrency(v)
  },
  { immediate: true }
)
watch(
  () => props.customerCurrency,
  (v) => {
    if (v && props.isEdit) {
      checkForActiveProvider(v)
    }
  },
  { immediate: true }
)

function checkForActiveProvider() {
  if (isCurrencyDiffrent.value) {
    exchangeRateStore
      .checkForActiveProvider(props.customerCurrency)
      .then((res) => {
        if (res.data.success) {
          hasActiveProvider.value = true
        }
      })
  }
}

function setCustomerCurrency(v) {
  if (v) {
    props.store.updateFormData(props.storeProp, {
      currency_id: v.currency.id,
    })
  } else {
    props.store.updateFormData(props.storeProp, {
      currency_id: companyCurrency.value.id,
    })
  }
}

async function onChangeCurrency(v) {
  if (v !== companyCurrency.value.id) {
    // A draft restore writes currency_id, and fetching the live rate here would
    // replace the rate the user actually entered, changing the base-currency
    // amount of the restored form.
    if (!props.isEdit && v && !draftStore.isRestoring) {
      await getCurrenctExchangeRate(v)
    }

    props.store.setShowExchangeRate(true)
  } else {
    props.store.setShowExchangeRate(false)
  }
}

function getCurrenctExchangeRate(v) {
  isFetching.value = true
  exchangeRateStore
    .getCurrentExchangeRate(v)
    .then((res) => {
      if (res.data && !res.data.error) {
        props.store.updateFormData(props.storeProp, {
          exchange_rate: res.data.exchangeRate[0],
        })
      } else {
        props.store.updateFormData(props.storeProp, { exchange_rate: '' })
      }
      isFetching.value = false
    })
    .catch((err) => {
      isFetching.value = false
    })
}

onBeforeUnmount(() => {
  props.store.setShowExchangeRate(false)
})
</script>
