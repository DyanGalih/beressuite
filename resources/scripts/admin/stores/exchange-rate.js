import exchangeRateService from '@/scripts/services/admin-exchange-rate'
import { defineStore } from 'pinia'
import { useNotificationStore } from '@/scripts/stores/notification'
import { handleError } from '@/scripts/helpers/error-handling'
import Ls from '@/scripts/services/ls.js'

export const useExchangeRateStore = (useWindow = false) => {
  const defineStoreFunc = useWindow ? window.pinia.defineStore : defineStore
  const { global } = window.i18n
  const notificationStore = useNotificationStore()

  return defineStoreFunc('exchange-rate', {

    state: () => ({
      supportedCurrencies: [],
      drivers: [],
      activeUsedCurrencies: [],
      providers: [],
      currencies: null,
      currentExchangeRate: {
        id: null,
        driver: '',
        key: '',
        active: true,
        currencies: [],
      },
      currencyConverter: {
        type: '',
        url: '',
      },
      bulkCurrencies: [],
    }),
    getters: {
      isEdit: (state) => (state.currentExchangeRate.id ? true : false),
    },

    actions: {
      updateCurrentExchangeRate(data) {
        Object.assign(this.currentExchangeRate, data)
      },

      setCurrentExchangeRate(data) {
        this.currentExchangeRate = data
      },

      setSupportedCurrencies(currencies) {
        this.supportedCurrencies = currencies
      },

      updateCurrencyConverter(data) {
        Object.assign(this.currencyConverter, data)
      },

      setCurrencyConverter(data) {
        this.currencyConverter = data
      },

      fetchProviders(params) {
        return new Promise((resolve, reject) => {
          exchangeRateService
            .get('/api/v1/exchange-rate-providers', { params })
            .then((response) => {
              this.providers = response.data.data
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      fetchDefaultProviders() {
        return new Promise((resolve, reject) => {
          exchangeRateService
            .get(`/api/v1/config?key=exchange_rate_drivers`)
            .then((response) => {
              this.drivers = response.data.exchange_rate_drivers

              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      fetchProvider(id) {
        return new Promise((resolve, reject) => {
          exchangeRateService
            .get(`/api/v1/exchange-rate-providers/${id}`)
            .then((response) => {
              this.currentExchangeRate = response.data.data
              this.currencyConverter = response.data.data.driver_config
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      addProvider(data) {
        return new Promise((resolve, reject) => {
          exchangeRateService
            .post('/api/v1/exchange-rate-providers', data)
            .then((response) => {
              notificationStore.showNotification({
                type: 'success',
                message: global.t('settings.exchange_rate.created_message'),
              })

              resolve(response)
            })
            .catch((err) => {
              handleError(err)

              reject(err)
            })
        })
      },

      updateProvider(data) {
        return new Promise((resolve, reject) => {
          exchangeRateService
            .put(`/api/v1/exchange-rate-providers/${data.id}`, data)
            .then((response) => {
              notificationStore.showNotification({
                type: 'success',
                message: global.t('settings.exchange_rate.updated_message'),
              })
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      deleteExchangeRate(id) {
        return new Promise((resolve, reject) => {
          exchangeRateService
            .delete(`/api/v1/exchange-rate-providers/${id}`)
            .then((response) => {
              let index = this.drivers.findIndex((driver) => driver.id === id)
              this.drivers.splice(index, 1)
              if (response.data.success) {
                notificationStore.showNotification({
                  type: 'success',
                  message: global.t('settings.exchange_rate.deleted_message'),
                })
              } else {
                notificationStore.showNotification({
                  type: 'error',
                  message: global.t('settings.exchange_rate.error'),
                })
              }
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },
      fetchCurrencies(params) {
        return new Promise((resolve, reject) => {
          exchangeRateService
            .get(`/api/v1/supported-currencies`, { params })
            .then((response) => {
              this.supportedCurrencies = response.data.supportedCurrencies

              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },
      fetchActiveCurrency(params) {
        return new Promise((resolve, reject) => {
          exchangeRateService
            .get('/api/v1/used-currencies', { params })
            .then((response) => {
              this.activeUsedCurrencies = response.data.activeUsedCurrencies

              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },
      async fetchBulkCurrencies() {
        try {
          const initialCompany = Ls.get('selectedCompany')
          const ensureSameCompany = () => {
            if (Ls.get('selectedCompany') !== initialCompany) {
              const error = new Error('Selected company changed during pagination')
              error.isCompanyChanged = true
              throw error
            }
          }

          const firstResponse = await exchangeRateService.get('/api/v1/currencies/used', {
            params: { page: 1 },
          })
          ensureSameCompany()
          const currencies = [...(firstResponse.data?.currencies ?? [])]
          const lastPage = firstResponse.data?.meta?.last_page ?? 1

          for (let page = 2; page <= lastPage; page += 1) {
            ensureSameCompany()
            const pageResponse = await exchangeRateService.get('/api/v1/currencies/used', {
              params: { page },
            })
            ensureSameCompany()
            currencies.push(...(pageResponse.data?.currencies ?? []))
          }

          this.bulkCurrencies = currencies.map((_m) => ({
            ..._m,
            exchange_rate: null,
          }))

          return {
            ...firstResponse,
            data: {
              ...firstResponse.data,
              currencies,
            },
          }
        } catch (err) {
          handleError(err)
          throw err
        }
      },
      updateBulkExchangeRate(data) {
        return new Promise((resolve, reject) => {
          exchangeRateService
            .post('/api/v1/currencies/bulk-update-exchange-rate', data)
            .then((response) => {
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },
      getCurrentExchangeRate(currencyId) {
        return new Promise((resolve, reject) => {
          exchangeRateService
            .get(`/api/v1/currencies/${currencyId}/exchange-rate`)
            .then((response) => {
              resolve(response)
            })
            .catch((err) => {
              reject(err)
            })
        })
      },
      getCurrencyConverterServers() {
        return new Promise((resolve, reject) => {
          exchangeRateService
            .get('/api/v1/config?key=currency_converter_servers')
            .then((response) => {
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },
      checkForActiveProvider(currency_id) {
        return new Promise((resolve, reject) => {
          exchangeRateService
            .get(`/api/v1/currencies/${currency_id}/active-provider`)
            .then((response) => {
              resolve(response)
            })
            .catch((err) => {
              reject(err)
            })
        })
      },
    },
  })()
}
