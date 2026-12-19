import axios from '@/scripts/plugins/axios'

export function fetchCsrfCookie() {
  return axios.get('/sanctum/csrf-cookie')
}

export function login(data) {
  return axios.post('/login', data)
}

export function logout() {
  return axios.post('/auth/logout')
}

export function requestPasswordReset(data) {
  return axios.post('/api/v1/auth/password/email', data)
}

export function resetPassword(data) {
  return axios.post('/api/v1/auth/reset/password', data)
}
