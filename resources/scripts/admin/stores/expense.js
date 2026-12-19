import * as expenseService from '@/scripts/services/admin-expense'
import { defineStore } from 'pinia'
import { handleError } from '@/scripts/helpers/error-handling'
import { useNotificationStore } from '@/scripts/stores/notification'
import expenseStub from '@/scripts/admin/stub/expense'
import utils from '@/scripts/helpers/utilities'
import fetchAllPages from '@/scripts/helpers/fetch-all-pages'

export const useExpenseStore = (useWindow = false) => {
  const defineStoreFunc = useWindow ? window.pinia.defineStore : defineStore
  const { global } = window.i18n

  return defineStoreFunc('expense', {

    state: () => ({
      expenses: [],
      totalExpenses: 0,
      selectAllField: false,
      selectedExpenses: [],
      paymentModes: [],
      showExchangeRate: false,
      currentExpense: {
        ...expenseStub,
      },
    }),

    getters: {
      getCurrentExpense: (state) => state.currentExpense,
      getSelectedExpenses: (state) => state.selectedExpenses,
    },

    actions: {
      updateCurrentExpense(data) {
        Object.assign(this.currentExpense, data)
      },

      updateFormData(storeProp, data) {
        Object.assign(this[storeProp], data)
      },

      setShowExchangeRate(value) {
        this.showExchangeRate = value
      },

      resetCurrentExpenseData() {
        const image = this.currentExpense.receiptFiles?.[0]?.image
        if (image?.startsWith('blob:')) {
          window.URL.revokeObjectURL(image)
        }

        this.currentExpense = {
          ...expenseStub,
        }
      },

      fetchExpenses(params) {
        return new Promise((resolve, reject) => {
          expenseService
            .fetchExpenses(params)
            .then((response) => {
              this.expenses = response.data.data
              this.totalExpenses = response.data.meta.expense_total_count
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      fetchExpense(id) {
        const requestId = (this.latestReceiptRequestId || 0) + 1
        this.latestReceiptRequestId = requestId

        return new Promise((resolve, reject) => {
          expenseService
            .fetchExpense(id)
            .then(async (response) => {
              if (requestId !== this.latestReceiptRequestId) {
                resolve(response)
                return
              }

              if (response.data) {
                Object.assign(this.currentExpense, response.data.data)
                this.currentExpense.selectedCurrency =
                  response.data.data.currency
                this.currentExpense.attachment_receipt = null
                const currentImage =
                  this.currentExpense.receiptFiles?.[0]?.image
                if (currentImage?.startsWith('blob:')) {
                  window.URL.revokeObjectURL(currentImage)
                }

                if (response.data.data.attachment_receipt_url) {
                  if (
                    utils.isImageFile(
                      response.data.data.attachment_receipt_meta.mime_type
                    )
                  ) {
                    const receiptAtRequest = this.currentExpense.attachment_receipt
                    const previewAtRequest =
                      this.currentExpense.receiptFiles?.[0]?.image
                    const receiptUnchanged = () =>
                      this.currentExpense.attachment_receipt === receiptAtRequest &&
                      this.currentExpense.receiptFiles?.[0]?.image === previewAtRequest
                    try {
                      const receiptResponse =
                        await expenseService.fetchExpenseReceipt(
                          `/reports/expenses/${id}/receipt?${response.data.data.attachment_receipt_meta.uuid}`,
                        )
                      if (
                        requestId !== this.latestReceiptRequestId ||
                        !receiptUnchanged()
                      ) {
                        resolve(response)
                        return
                      }
                      this.currentExpense.receiptFiles = [
                        {
                          image: window.URL.createObjectURL(
                            receiptResponse.data
                          ),
                        },
                      ]
                    } catch {
                      if (
                        requestId !== this.latestReceiptRequestId ||
                        !receiptUnchanged()
                      ) {
                        resolve(response)
                        return
                      }
                      this.currentExpense.receiptFiles = [
                        {
                          type: 'document',
                          name: response.data.data.attachment_receipt_meta
                            .file_name,
                        },
                      ]
                    }
                  } else {
                    this.currentExpense.receiptFiles = [
                      {
                        type: 'document',
                        name: response.data.data.attachment_receipt_meta
                          .file_name,
                      },
                    ]
                  }
                } else {
                  this.currentExpense.receiptFiles = []
                }
              }
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      addExpense(data) {
        const formData = utils.toFormData(data)

        return new Promise((resolve, reject) => {
          expenseService
            .createExpense(formData)
            .then((response) => {
              this.expenses.push(response.data)

              const notificationStore = useNotificationStore()

              notificationStore.showNotification({
                type: 'success',
                message: global.t('expenses.created_message'),
              })

              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      updateExpense({ id, data, isAttachmentReceiptRemoved }) {
        const notificationStore = useNotificationStore()

        const formData = utils.toFormData(data)

        formData.append('_method', 'PUT')
        formData.append('is_attachment_receipt_removed', isAttachmentReceiptRemoved)

        return expenseService
          .updateExpense(id, formData)
          .then((response) => {
            const updatedExpense = response.data.data || response.data
            const pos = this.expenses.findIndex(
              (expense) => expense.id === updatedExpense.id
            )

            if (pos !== -1) {
              this.expenses[pos] = updatedExpense
            }

            notificationStore.showNotification({
              type: 'success',
              message: global.t('expenses.updated_message'),
            })

            return response
          })
          .catch((err) => {
            handleError(err)
            throw err
          })
      },

      setSelectAllState(data) {
        this.selectAllField = data
      },

      selectExpense(data) {
        this.selectedExpenses = data
        if (this.selectedExpenses.length === this.expenses.length) {
          this.selectAllField = true
        } else {
          this.selectAllField = false
        }
      },

      selectAllExpenses(data) {
        if (this.selectedExpenses.length === this.expenses.length) {
          this.selectedExpenses = []
          this.selectAllField = false
        } else {
          let allExpenseIds = this.expenses.map((expense) => expense.id)
          this.selectedExpenses = allExpenseIds
          this.selectAllField = true
        }
      },

      deleteExpense(id) {
        const notificationStore = useNotificationStore()
        const ids = Array.isArray(id)
          ? id.map((item) => (typeof item === 'object' ? item.id : item))
          : id?.ids ?? [typeof id === 'object' ? id.id : id]

        return new Promise((resolve, reject) => {
          expenseService
            .deleteExpenses(ids)
            .then((response) => {
              this.expenses = this.expenses.filter(
                (expense) => !ids.includes(expense.id)
              )

              notificationStore.showNotification({
                type: 'success',
                message: global.t('expenses.deleted_message', 1),
              })
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      deleteMultipleExpenses() {
        const notificationStore = useNotificationStore()
        const ids = this.selectedExpenses.map((expense) =>
          typeof expense === 'object' ? expense.id : expense
        )

        return new Promise((resolve, reject) => {
          expenseService
            .deleteExpenses(ids)
            .then((response) => {
              this.expenses = this.expenses.filter(
                (expense) => !ids.includes(expense.id)
              )
              notificationStore.showNotification({
                type: 'success',
                message: global.t('expenses.deleted_message', 2),
              })
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },
      fetchPaymentModes(params) {
        return new Promise((resolve, reject) => {
          const request =
            params?.all === true
              ? fetchAllPages(`/api/v1/payment-methods`, params)
              : expenseService.fetchPaymentModes(params)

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
    },
  })()
}
