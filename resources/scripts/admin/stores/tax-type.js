import taxTypeService from '@/scripts/services/admin-tax-type'
import { defineStore } from 'pinia'
import { useNotificationStore } from '@/scripts/stores/notification'
import { handleError } from '@/scripts/helpers/error-handling'
import fetchAllPages from '@/scripts/helpers/fetch-all-pages'

export const useTaxTypeStore = (useWindow = false) => {
  const defineStoreFunc = useWindow ? window.pinia.defineStore : defineStore
  const { global } = window.i18n

  return defineStoreFunc('taxType', {

    state: () => ({
      taxTypes: [],
      currentTaxType: {
        id: null,
        name: '',
        percent: 0,
        description: '',
        compound_tax: false,
        collective_tax: 0,
      },
    }),

    getters: {
      isEdit: (state) => (state.currentTaxType.id ? true : false),
    },

    actions: {
      addTaxType(taxType) {
        this.taxTypes.push(taxType)
      },

      resetCurrentTaxType() {
        this.currentTaxType = {
          id: null,
          name: '',
          percent: 0,
          description: '',
          compound_tax: false,
          collective_tax: 0,
        }
      },

      fetchTaxTypes(params) {
        return new Promise((resolve, reject) => {
          const request =
            params?.limit === 'all' || params?.all === true
              ? fetchAllPages(`/api/v1/tax-types`, params)
              : taxTypeService.get(`/api/v1/tax-types`, { params })

          request
            .then((response) => {
              this.taxTypes = response.data.data
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      fetchTaxType(id) {
        return new Promise((resolve, reject) => {
          taxTypeService
            .get(`/api/v1/tax-types/${id}`)
            .then((response) => {
              this.currentTaxType = response.data.data
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      addTaxType(data) {
        const notificationStore = useNotificationStore()
        return new Promise((resolve, reject) => {
          taxTypeService
            .post('/api/v1/tax-types', data)
            .then((response) => {
              this.taxTypes.push(response.data.data)
              notificationStore.showNotification({
                type: 'success',
                message: global.t('settings.tax_types.created_message'),
              })
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      updateTaxType(data) {
        const notificationStore = useNotificationStore()
        return new Promise((resolve, reject) => {
          taxTypeService
            .put(`/api/v1/tax-types/${data.id}`, data)
            .then((response) => {
              if (response.data) {
                let pos = this.taxTypes.findIndex(
                  (taxTypes) => taxTypes.id === response.data.data.id
                )
                this.taxTypes[pos] = data.taxTypes
                notificationStore.showNotification({
                  type: 'success',
                  message: global.t('settings.tax_types.updated_message'),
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

      deleteTaxType(id) {
        return new Promise((resolve, reject) => {
          taxTypeService
            .delete(`/api/v1/tax-types/${id}`)
            .then((response) => {
              if (response.data.success) {
                let index = this.taxTypes.findIndex(
                  (taxType) => taxType.id === id
                )
                this.taxTypes.splice(index, 1)
                const notificationStore = useNotificationStore()
                notificationStore.showNotification({
                  type: 'success',
                  message: global.t('settings.tax_types.deleted_message'),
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
    },
  })()
}
