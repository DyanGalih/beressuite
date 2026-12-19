import diskService from '@/scripts/services/admin-disk'
import { defineStore } from 'pinia'
import { useNotificationStore } from '@/scripts/stores/notification'
import { handleError } from '@/scripts/helpers/error-handling'
import fetchAllPages from '@/scripts/helpers/fetch-all-pages'

export const useDiskStore = (useWindow = false) => {
  const defineStoreFunc = useWindow ? window.pinia.defineStore : defineStore
  const { global } = window.i18n

  return defineStoreFunc('disk', {

    state: () => ({
      disks: [],
      diskDrivers: [],
      diskConfigData: null,
      selected_driver: 'local',

      doSpaceDiskConfig: {
        name: '',
        selected_driver: 'doSpaces',
        key: '',
        secret: '',
        region: '',
        bucket: '',
        endpoint: '',
        root: '',
      },

      dropBoxDiskConfig: {
        name: '',
        selected_driver: 'dropbox',
        token: '',
        key: '',
        secret: '',
        app: '',
      },

      localDiskConfig: {
        name: '',
        selected_driver: 'local',
        root: '',
      },

      s3DiskConfigData: {
        name: '',
        selected_driver: 's3',
        key: '',
        secret: '',
        region: '',
        bucket: '',
        root: '',
      },
    }),

    getters: {
      getDiskDrivers: (state) => state.diskDrivers,
    },

    actions: {
      setSelectedDriver(value, configKey = null) {
        this.selected_driver = value
        if (configKey && this[configKey]) {
          this[configKey].selected_driver = value
        }
      },

      setDiskConfigData(data) {
        Object.assign(this.diskConfigData, data)
      },

      updateS3DiskConfig(data) {
        Object.assign(this.s3DiskConfigData, data)
      },

      resetS3DiskConfig() {
        this.s3DiskConfigData = {
          name: null,
          selected_driver: 's3',
          key: null,
          secret: null,
          region: null,
          bucket: null,
          root: null,
        }
      },

      updateDropboxDiskConfig(data) {
        Object.assign(this.dropBoxDiskConfig, data)
      },

      resetDropboxDiskConfig() {
        this.dropBoxDiskConfig = {
          name: null,
          selected_driver: 'dropbox',
          token: null,
          key: null,
          secret: null,
          app: null,
        }
      },

      updateDoSpacesDiskConfig(data) {
        Object.assign(this.doSpaceDiskConfig, data)
      },

      resetDoSpacesDiskConfig() {
        this.doSpaceDiskConfig = {
          name: null,
          selected_driver: 'doSpaces',
          key: null,
          secret: null,
          region: null,
          bucket: null,
          endpoint: null,
          root: null,
        }
      },

      updateLocalDiskConfig(data) {
        Object.assign(this.localDiskConfig, data)
      },

      resetLocalDiskConfig() {
        this.localDiskConfig = {
          name: null,
          selected_driver: 'local',
          root: null,
        }
      },

      fetchDiskEnv(data) {
        return new Promise((resolve, reject) => {
          diskService
            .get(`/api/v1/disks/${data.disk}`)
            .then((response) => {
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      fetchDisks(params) {
        return new Promise((resolve, reject) => {
          const request =
            params?.all === true
              ? fetchAllPages(`/api/v1/disks`, params)
              : diskService.get(`/api/v1/disks`, { params })

          request
            .then((response) => {
              this.disks = response.data.data
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      fetchDiskDrivers() {
        return new Promise((resolve, reject) => {
          diskService
            .get(`/api/v1/disk/drivers`)
            .then((response) => {
              this.diskConfigData = response.data
              this.diskDrivers = response.data.drivers
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      deleteFileDisk(id) {
        return new Promise((resolve, reject) => {
          diskService
            .delete(`/api/v1/disks/${id}`)
            .then((response) => {
              if (response.data.success) {
                let index = this.disks.findIndex(
                  (category) => category.id === id
                )
                this.disks.splice(index, 1)
                const notificationStore = useNotificationStore()
                notificationStore.showNotification({
                  type: 'success',
                  message: global.t('settings.disk.deleted_message'),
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

      updateDisk(data) {
        return new Promise((resolve, reject) => {
          diskService
            .put(`/api/v1/disks/${data.id}`, data)
            .then((response) => {
              if (response.data) {
                let pos = this.disks.findIndex(
                  (disk) => disk.id === response.data.data
                )
                this.disks[pos] = data.disks
                const notificationStore = useNotificationStore()
                notificationStore.showNotification({
                  type: 'success',
                  message: global.t('settings.disk.success_set_default_disk'),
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

      createDisk(data) {
        return new Promise((resolve, reject) => {
          diskService
            .post(`/api/v1/disks`, data)
            .then((response) => {
              if (response.data) {
                const notificationStore = useNotificationStore()
                notificationStore.showNotification({
                  type: 'success',
                  message: global.t('settings.disk.success_create'),
                })
              }
              this.disks.push(response.data)
              resolve(response)
            })
            .catch((err) => {
              /*   notificationStore.showNotification({
                type: 'error',
                message: global.t('settings.disk.invalid_disk_credentials'),
              }) */
              handleError(err)
              reject(err)
            })
        })
      },
    },
  })()
}
