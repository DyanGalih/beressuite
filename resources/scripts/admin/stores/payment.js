import paymentService from '@/scripts/services/admin-payment'
import moment from 'moment'
import { defineStore } from 'pinia'
import { useRoute } from 'vue-router'
import { useCompanyStore } from './company'
import { useNotificationStore } from '@/scripts/stores/notification'
import paymentStub from '../stub/payment'
import { handleError } from '@/scripts/helpers/error-handling'
import fetchAllPages from '@/scripts/helpers/fetch-all-pages'

export const usePaymentStore = (useWindow = false) => {
  const defineStoreFunc = useWindow ? window.pinia.defineStore : defineStore
  const { global } = window.i18n

  return defineStoreFunc('payment', {

    state: () => ({
      payments: [],
      paymentTotalCount: 0,

      selectAllField: false,
      selectedPayments: [],
      selectedNote: null,
      showExchangeRate: false,
      drivers: [],
      providers: [],

      paymentProviders: {
        id: null,
        name: '',
        driver: '',
        active: false,
        settings: {
          key: '',
          secret: '',
        },
      },

      currentPayment: {
        ...paymentStub,
      },

      paymentModes: [],
      currentPaymentMode: {
        id: '',
        name: null,
      },

      isFetchingInitialData: false,
    }),

    getters: {
      isEdit: (state) => (state.paymentProviders.id ? true : false),
    },

    actions: {
      updateCurrentPayment(data) {
        Object.assign(this.currentPayment, data)
      },

      updateFormData(storeProp, data) {
        Object.assign(this[storeProp], data)
      },

      setShowExchangeRate(value) {
        this.showExchangeRate = value
      },

      setCurrentPaymentMode(data) {
        this.currentPaymentMode = data
      },

      fetchPaymentInitialData(isEdit, context = null) {
        const companyStore = useCompanyStore()

        // useRoute() resolves only while setup() is active, so a later caller
        // must pass the record id in rather than read it here.
        const route = context ? null : useRoute()
        const recordId = context?.recordId ?? route?.params?.id ?? null

        this.isFetchingInitialData = true

        let actions = []
        if (isEdit) {
          actions = [this.fetchPayment(recordId)]
        }
        Promise.all([
          this.fetchPaymentModes({ all: true }),
          ...actions,
        ])
          .then(async ([res1, res2]) => {
            if (isEdit) {
              if (res2.data.data.invoice) {
                this.currentPayment.maxPayableAmount = parseInt(
                  res2.data.data.invoice.due_amount
                )
              }
            }

            // On Create
            else if (!isEdit) {
              this.currentPayment.payment_date = moment().format('YYYY-MM-DD')
              this.currentPayment.currency =
                companyStore.selectedCompanyCurrency
            }

            this.isFetchingInitialData = false
          })
          .catch((err) => {
            handleError(err)
          })
      },

      fetchPayments(params) {
        return new Promise((resolve, reject) => {
          paymentService
            .get(`/api/v1/payments`, { params })
            .then((response) => {
              this.payments = response.data.data
              this.paymentTotalCount = response.data.meta.payment_total_count
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      fetchPayment(id) {
        return new Promise((resolve, reject) => {
          paymentService
            .get(`/api/v1/payments/${id}`)
            .then((response) => {
              Object.assign(this.currentPayment, response.data.data)
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      addPayment(data) {
        return new Promise((resolve, reject) => {
          paymentService
            .post('/api/v1/payments', data)
            .then((response) => {
              this.payments.push(response.data)
              const notificationStore = useNotificationStore()
              notificationStore.showNotification({
                type: 'success',
                message: global.t('payments.created_message'),
              })
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      updatePayment(data) {
        return new Promise((resolve, reject) => {
          paymentService
            .put(`/api/v1/payments/${data.id}`, data)
            .then((response) => {
              if (response.data) {
                let pos = this.payments.findIndex(
                  (payment) => payment.id === response.data.data.id
                )

                this.payments[pos] = data.payment

                const notificationStore = useNotificationStore()
                notificationStore.showNotification({
                  type: 'success',
                  message: global.t('payments.updated_message'),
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

      deletePayment(id) {
        const notificationStore = useNotificationStore()
        const ids = Array.isArray(id)
          ? id.map((item) => (typeof item === 'object' ? item.id : item))
          : id?.ids ?? [typeof id === 'object' ? id.id : id]

        return new Promise((resolve, reject) => {
          paymentService
            .post(`/api/v1/payments/delete`, { ids })
            .then((response) => {
              this.payments = this.payments.filter(
                (payment) => !ids.includes(payment.id)
              )

              notificationStore.showNotification({
                type: 'success',
                message: global.t('payments.deleted_message', 1),
              })
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      deleteMultiplePayments() {
        const notificationStore = useNotificationStore()
        const ids = this.selectedPayments.map((payment) =>
          typeof payment === 'object' ? payment.id : payment
        )
        return new Promise((resolve, reject) => {
          paymentService
            .post(`/api/v1/payments/delete`, { ids })
            .then((response) => {
              this.payments = this.payments.filter(
                (payment) => !ids.includes(payment.id)
              )
              notificationStore.showNotification({
                type: 'success',
                message: global.t('payments.deleted_message', 2),
              })
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      setSelectAllState(data) {
        this.selectAllField = data
      },

      selectPayment(data) {
        this.selectedPayments = data
        if (this.selectedPayments.length === this.payments.length) {
          this.selectAllField = true
        } else {
          this.selectAllField = false
        }
      },

      selectAllPayments() {
        if (this.selectedPayments.length === this.payments.length) {
          this.selectedPayments = []
          this.selectAllField = false
        } else {
          let allPaymentIds = this.payments.map((payment) => payment.id)
          this.selectedPayments = allPaymentIds
          this.selectAllField = true
        }
      },

      selectNote(data) {
        this.selectedNote = null
        this.selectedNote = data
      },

      resetSelectedNote(data) {
        this.selectedNote = null
      },

      searchPayment(params) {
        return new Promise((resolve, reject) => {
          paymentService
            .get(`/api/v1/payments`, { params })
            .then((response) => {
              this.payments = response.data
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      previewPayment(params) {
        return new Promise((resolve, reject) => {
          paymentService
            .get(`/api/v1/payments/${params.id}/send/preview`, { params })
            .then((response) => {
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      sendEmail(data) {
        return new Promise((resolve, reject) => {
          paymentService
            .post(`/api/v1/payments/${data.id}/send`, data)
            .then((response) => {
              const notificationStore = useNotificationStore()
              notificationStore.showNotification({
                type: 'success',
                message: global.t('payments.send_payment_successfully'),
              })
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      getNextNumber(params) {
        return new Promise((resolve, reject) => {
          paymentService
            .get(`/api/v1/next-number?key=payment`, { params })
            .then((response) => {
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      resetCurrentPayment() {
        this.currentPayment = {
          ...paymentStub,
        }
      },

      fetchPaymentModes(params) {
        return new Promise((resolve, reject) => {
          const request =
            params?.all === true
              ? fetchAllPages(`/api/v1/payment-methods`, params)
              : paymentService.get(`/api/v1/payment-methods`, { params })

          request
            .then((response) => {
              this.paymentModes = response.data.data
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      fetchPaymentMode(id) {
        return new Promise((resolve, reject) => {
          paymentService
            .get(`/api/v1/payment-methods/${id}`)
            .then((response) => {
              this.currentPaymentMode = response.data.data
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      addPaymentMode(data) {
        const notificationStore = useNotificationStore()
        return new Promise((resolve, reject) => {
          paymentService
            .post(`/api/v1/payment-methods`, data)
            .then((response) => {
              this.paymentModes.push(response.data.data)
              notificationStore.showNotification({
                type: 'success',
                message: global.t('settings.payment_modes.payment_mode_added'),
              })
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      updatePaymentMode(data) {
        const notificationStore = useNotificationStore()
        return new Promise((resolve, reject) => {
          paymentService
            .put(`/api/v1/payment-methods/${data.id}`, data)
            .then((response) => {
              if (response.data) {
                let pos = this.paymentModes.findIndex(
                  (paymentMode) => paymentMode.id === response.data.data.id
                )
                this.paymentModes[pos] = data.paymentModes
                notificationStore.showNotification({
                  type: 'success',
                  message: global.t(
                    'settings.payment_modes.payment_mode_updated'
                  ),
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

      deletePaymentMode(id) {
        const notificationStore = useNotificationStore()

        return new Promise((resolve, reject) => {
          paymentService
            .delete(`/api/v1/payment-methods/${id}`)
            .then((response) => {
              let index = this.paymentModes.findIndex(
                (paymentMode) => paymentMode.id === id
              )
              this.paymentModes.splice(index, 1)
              if (response.data.success) {
                notificationStore.showNotification({
                  type: 'success',
                  message: global.t('settings.payment_modes.deleted_message'),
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
