import { defineStore } from 'pinia'

/**
 * Cross-component signal that a transaction form is currently applying a stored
 * draft. Child editors load their own data on store changes — the currency
 * converter fetches a live exchange rate, and the custom-field list refetches
 * definitions — and each of those overwrote a value the draft had just restored.
 * They skip that work while this flag is set.
 *
 * The flag is cleared on the next tick, after the watchers that the restore
 * triggered have flushed, so it covers exactly the synchronous cascade and no
 * longer.
 */
export const useDraftStore = (useWindow = false) => {
  const defineStoreFunc = useWindow ? window.pinia.defineStore : defineStore

  return defineStoreFunc('draft', {
    state: () => ({
      isRestoring: false,
    }),

    actions: {
      setRestoring(isRestoring) {
        this.isRestoring = isRestoring
      },
    },
  })()
}
