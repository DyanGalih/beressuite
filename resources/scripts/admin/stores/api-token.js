import apiTokenService from '@/scripts/services/admin-api-token'
import { defineStore } from 'pinia'
import { handleError } from '@/scripts/helpers/error-handling'
import Ls from '@/scripts/services/ls'

let fetchRequestId = 0

// One-time plaintext secrets returned by create/rotate are never kept in
// store state; they are only returned to the caller (CWE-200 / CWE-312).
export const useApiTokenStore = (useWindow = false) => {
  const defineStoreFunc = useWindow ? window.pinia.defineStore : defineStore

  return defineStoreFunc('api-token', {
    state: () => ({
      apiTokens: [],
      availableAbilities: {},
      loadedCompanyId: null,
    }),

    actions: {
      fetchApiTokens() {
        const requestId = ++fetchRequestId
        const requestCompanyId = Ls.get('selectedCompany')

        if (this.loadedCompanyId !== requestCompanyId) {
          this.apiTokens = []
          this.availableAbilities = {}
        }

        return new Promise((resolve, reject) => {
          apiTokenService
            .get('/api/v1/api-tokens')
            .then((response) => {
              if (
                requestId === fetchRequestId &&
                Ls.get('selectedCompany') === requestCompanyId
              ) {
                this.apiTokens = response.data.data
                this.availableAbilities =
                  response.data.available_abilities || {}
                this.loadedCompanyId = requestCompanyId
              }
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      createApiToken(data) {
        return new Promise((resolve, reject) => {
          apiTokenService
            .post('/api/v1/api-tokens', data)
            .then((response) => {
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      rotateApiToken(id) {
        return new Promise((resolve, reject) => {
          apiTokenService
            .post(`/api/v1/api-tokens/${id}/rotate`)
            .then((response) => {
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      revokeApiToken(id) {
        return new Promise((resolve, reject) => {
          apiTokenService
            .delete(`/api/v1/api-tokens/${id}`)
            .then((response) => {
              this.apiTokens = this.apiTokens.filter((token) => token.id !== id)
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
