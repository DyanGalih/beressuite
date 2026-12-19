import * as backupService from '@/scripts/services/admin-backup'
import { defineStore } from 'pinia'
import { useNotificationStore } from '@/scripts/stores/notification'
import { handleError } from '@/scripts/helpers/error-handling'

export const useBackupStore = (useWindow = false) => {
  const defineStoreFunc = useWindow ? window.pinia.defineStore : defineStore
  const { global } = window.i18n

  return defineStoreFunc('backup', {

    state: () => ({
      backups: [],
      currentBackupData: {
        option: 'full',
        selected_disk: null,
      },
    }),

    actions: {
      resetStore() {
        this.$reset()
      },

      setSelectedDisk(disk) {
        this.currentBackupData.selected_disk = disk
      },

      fetchBackups(params) {
        return new Promise((resolve, reject) => {
          backupService
            .fetchBackups(params)
            .then((response) => {
              this.backups = response.data.data
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      createBackup(data) {
        return new Promise((resolve, reject) => {
          backupService
            .createBackup(data)
            .then((response) => {
              const notificationStore = useNotificationStore()
              notificationStore.showNotification({
                type: 'success',
                message: global.t('settings.backup.created_message'),
              })
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      removeBackup(params) {
        return new Promise((resolve, reject) => {
          backupService
            .removeBackup(params)
            .then((response) => {
              const notificationStore = useNotificationStore()
              notificationStore.showNotification({
                type: 'success',
                message: global.t('settings.backup.deleted_message'),
              })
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
