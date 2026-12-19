import axios from '@/scripts/plugins/axios'

export function fetchExpenses(params) {
  return axios.get('/api/v1/expenses', { params })
}

export function fetchExpense(id) {
  return axios.get(`/api/v1/expenses/${id}`)
}

export function createExpense(data) {
  return axios.post('/api/v1/expenses', data)
}

export function updateExpense(id, data) {
  return axios.post(`/api/v1/expenses/${id}`, data)
}

export function deleteExpenses(ids) {
  return axios.post('/api/v1/expenses/delete', { ids })
}

export function fetchPaymentModes(params) {
  return axios.get('/api/v1/payment-methods', { params })
}

export function downloadExpenseReceipt(id) {
  return axios.get(`/reports/expenses/${id}/download-receipt`, {
    responseType: 'blob',
  })
}

export function fetchExpenseReceipt(url) {
  return axios.get(url, { responseType: 'blob' })
}
