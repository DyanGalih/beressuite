import customFieldService from '@/scripts/services/admin-custom-field'
import { defineStore } from 'pinia'
import { useNotificationStore } from '@/scripts/stores/notification'
import customFieldStub from '@/scripts/admin/stub/custom-field'
import utilities from '@/scripts/helpers/utilities'
import { util } from 'prettier'
import { handleError } from '@/scripts/helpers/error-handling'
import fetchAllPages from '@/scripts/helpers/fetch-all-pages'

export const useCustomFieldStore = (useWindow = false) => {
  const defineStoreFunc = useWindow ? window.pinia.defineStore : defineStore
  const { global } = window.i18n

  return defineStoreFunc('custom-field', {

    state: () => ({
      customFields: [],
      isRequestOngoing: false,

      currentCustomField: {
        ...customFieldStub,
      },
    }),

    getters: {
      isEdit() {
        return this.currentCustomField.id ? true : false
      },
    },

    actions: {
      resetCustomFields() {
        this.customFields = []
      },

      resetCurrentCustomField() {
        this.currentCustomField = {
          ...customFieldStub,
        }
      },

      updateCurrentCustomField(data) {
        Object.assign(this.currentCustomField, data)
      },

      fetchCustomFields(params) {
        return new Promise((resolve, reject) => {
          const request =
            params?.all === true
              ? fetchAllPages(`/api/v1/custom-fields`, params)
              : customFieldService.get(`/api/v1/custom-fields`, { params })

          request
            .then((response) => {
              this.customFields = response.data.data
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      fetchNoteCustomFields(params) {
        return new Promise((resolve, reject) => {
          if (this.isRequestOngoing) {
            resolve({ requestOnGoing: true })
            return true
          }

          this.isRequestOngoing = true

          customFieldService
            .get(`/api/v1/custom-fields`, { params })
            .then((response) => {
              this.customFields = response.data.data
              this.isRequestOngoing = false
              resolve(response)
            })
            .catch((err) => {
              this.isRequestOngoing = false
              handleError(err)
              reject(err)
            })
        })
      },

      fetchCustomField(id) {
        return new Promise((resolve, reject) => {
          customFieldService
            .get(`/api/v1/custom-fields/${id}`)
            .then((response) => {
              this.currentCustomField = response.data.data

              if (
                this.currentCustomField.options &&
                this.currentCustomField.options.length
              ) {
                this.currentCustomField.options =
                  this.currentCustomField.options.map((option) => {
                    return (option = { name: option })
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

      addCustomField(params) {
        const notificationStore = useNotificationStore()
        return new Promise((resolve, reject) => {
          customFieldService
            .post(`/api/v1/custom-fields`, params)
            .then((response) => {
              let data = {
                ...response.data.data,
              }

              if (data.options) {
                data.options = data.options.map((option) => {
                  return { name: option ? option : '' }
                })
              }

              this.customFields.push(data)

              notificationStore.showNotification({
                type: 'success',
                message: global.t('settings.custom_fields.added_message'),
              })
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      updateCustomField(params) {
        const notificationStore = useNotificationStore()

        return new Promise((resolve, reject) => {
          customFieldService
            .put(`/api/v1/custom-fields/${params.id}`, params)
            .then((response) => {
              let data = {
                ...response.data.data,
              }

              if (data.options) {
                data.options = data.options.map((option) => {
                  return { name: option ? option : '' }
                })
              }

              let pos = this.customFields.findIndex((_f) => _f.id === data.id)

              if (this.customFields[pos]) {
                this.customFields[pos] = data
              }

              notificationStore.showNotification({
                type: 'success',
                message: global.t('settings.custom_fields.updated_message'),
              })
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      deleteCustomFields(id) {
        const notificationStore = useNotificationStore()
        return new Promise((resolve, reject) => {
          customFieldService
            .delete(`/api/v1/custom-fields/${id}`)
            .then((response) => {
              let index = this.customFields.findIndex(
                (field) => field.id === id
              )

              this.customFields.splice(index, 1)

              if (response.data.error) {
                notificationStore.showNotification({
                  type: 'error',
                  message: global.t('settings.custom_fields.already_in_use'),
                })
              } else {
                notificationStore.showNotification({
                  type: 'success',
                  message: global.t('settings.custom_fields.deleted_message'),
                })
              }
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              // notificationStore.showNotification({
              //   type: 'error',
              //   message: global.t('settings.custom_fields.already_in_use'),
              // })
              reject(err)
            })
        })
      },
    },
  })()
}
