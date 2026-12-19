import axios from '@/scripts/plugins/axios'

export function previewInvoice(params) {
  return axios.get(`/api/v1/invoices/${params.id}/send/preview`, { params })
}

export function fetchInvoices(params) {
  return axios.get('/api/v1/invoices', { params })
}

export function fetchInvoice(id) {
  return axios.get(`/api/v1/invoices/${id}`)
}

export function sendInvoice(data) {
  return axios.post(`/api/v1/invoices/${data.id}/send`, data)
}

export function createInvoice(payload, config) {
  return axios.post('/api/v1/invoices', payload, config)
}

export function deleteInvoices(ids) {
  return axios.post('/api/v1/invoices/delete', { ids })
}

export function updateInvoice(data) {
  return axios.put(`/api/v1/invoices/${data.id}`, data)
}

export function cloneInvoice(data) {
  return axios.post(`/api/v1/invoices/${data.id}/clone`, data)
}

export function updateInvoiceStatus(data) {
  return axios.post(`/api/v1/invoices/${data.id}/status`, data)
}

export function fetchNextNumber(params) {
  return axios.get('/api/v1/next-number?key=invoice', { params })
}

export function searchInvoices(query) {
  return axios.get(`/api/v1/invoices?${query}`)
}

export function fetchCustomer(id) {
  return axios.get(`/api/v1/customers/${id}`)
}

export function fetchInvoiceTemplates(params) {
  return axios.get('/api/v1/invoices/templates', { params })
}

export function createInvoiceExport(payload) {
  return axios.post('/api/v1/invoices/export', payload)
}

export function getInvoiceExport(id, config) {
  return axios.get(`/api/v1/invoices/export/${id}`, config)
}

export function downloadInvoiceExport(id, config) {
  return axios.get(`/api/v1/invoices/export/${id}/download`, config)
}
