import * as authService from '@/scripts/services/admin-auth'
import { defineStore } from 'pinia'
import { useNotificationStore } from '@/scripts/stores/notification'
import { handleError } from '@/scripts/helpers/error-handling'
import {
  clearAllDrafts,
  invalidateDraftWriters,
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
          authService.fetchCsrfCookie().then((response) => {
            if (response) {
              authService
                .login(data)
                .then((response) => {
                  // Draft keys are scoped by company rather than by user, so a
                  // session that expired without logout would otherwise leave
                  // one tenant member's financial draft visible to the next. The
                  // generation advances after clearing so any helper surviving
                  // from the previous session stays permanently unable to write,
                  // while forms mounted from now on draft normally.
                  clearAllDrafts()
                  invalidateDraftWriters()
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
          // Writers are invalidated before storage is cleared: the transaction form
          // is usually still mounted here, and its unmount would otherwise write the
          // financial draft straight back after the clear. Invalidating first also
          // covers an offline or failing logout, and because the guard compares a
          // session generation rather than a boolean, a helper that survives from
          // this session can never be revived by the next login.
          invalidateDraftWriters()
          clearAllDrafts()

          authService
            .logout()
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
