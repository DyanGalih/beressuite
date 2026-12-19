import axios from '@/scripts/plugins/axios'

export function fetchBackups(params) {
  return axios.get('/api/v1/backups', { params })
}

export function createBackup(data) {
  return axios.post('/api/v1/backups', data)
}

export function removeBackup(params) {
  return axios.delete(`/api/v1/backups/${params.disk}`, { params })
}

export function downloadBackup(params) {
  return axios.get('/api/v1/download-backup', {
    responseType: 'blob',
    params,
  })
}
