import axios from 'axios'
import { defineStore } from 'pinia'
import { useNotificationStore } from '@/scripts/stores/notification'
import { handleError } from '@/scripts/helpers/error-handling'
import {
  clearAllDrafts,
  disableDraftWrites,
  enableDraftWrites,
} from '@/scripts/helpers/use-document-draft'

export const useAuthStore = (useWindow = false) => {
  const defineStoreFunc = useWindow ? window.pinia.defineStore : defineStore
  const { global } = window.i18n

  return defineStoreFunc('auth', {
    state: () => ({
      status: '',

      loginData: {
        email: '',
        password: '',
        remember: '',
      },
    }),

    actions: {
      login(data) {
        return new Promise((resolve, reject) => {
          axios.get('/sanctum/csrf-cookie').then((response) => {
            if (response) {
              axios
                .post('/login', data)
                .then((response) => {
                  // Draft keys are scoped by company rather than by user, so a
                  // session that expired without logout would otherwise leave
                  // one tenant member's financial draft visible to the next.
                  // Writers are re-enabled only after that removal, so a new
                  // session can never persist over a previous one's data.
                  clearAllDrafts()
                  enableDraftWrites()
                  resolve(response)

                  setTimeout(() => {
                    this.loginData.email = ''
                    this.loginData.password = ''
                  }, 1000)
                })
                .catch((err) => {
                  handleError(err)
                  reject(err)
                })
            }
          })
        })
      },

      logout() {
        return new Promise((resolve, reject) => {
          // Writers are stopped before storage is cleared: the transaction form
          // is usually still mounted here, and its unmount would otherwise write
          // the financial draft straight back after the clear. Disabling first
          // also covers an offline or failing logout, which still must not leave
          // drafts behind.
          disableDraftWrites()
          clearAllDrafts()

          axios
            .post('/auth/logout')
            .then((response) => {
              const notificationStore = useNotificationStore()
              notificationStore.showNotification({
                type: 'success',
                message: 'Logged out successfully.',
              })

              window.router.push('/login')
                // resetStore.clearPinia()
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              window.router.push('/')
              reject(err)
            })
        })
      },
    },
  })()
}
