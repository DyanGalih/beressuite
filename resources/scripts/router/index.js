import { createRouter, createWebHistory } from 'vue-router'
import { useUserStore } from '@/scripts/admin/stores/user'
import { useGlobalStore } from '@/scripts/admin/stores/global'
import { useGlobalStore as useCustomerGlobalStore } from '@/scripts/customer/stores/global'

//admin routes
import AdminRoutes from '@/scripts/admin/admin-router'
//  Customers routes
import CustomerRoutes from '@/scripts/customer/customer-router'
//Payment Routes

let routes = []
routes = routes.concat(AdminRoutes, CustomerRoutes)

const router = createRouter({
  history: createWebHistory(),
  linkActiveClass: 'active',
  routes,
})

router.beforeEach((to, from, next) => {
  const userStore = useUserStore()
  const globalStore = useGlobalStore()
  const customerGlobalStore = useCustomerGlobalStore()
  let ability = to.meta.ability
  const { isAppLoaded } = globalStore
  const isCustomerRoute = to.matched.some(
    (route) => route.meta.customerPortal
  )

  if (isCustomerRoute && to.meta.requiresAuth && customerGlobalStore.isAppLoaded) {
    const requestedCompany = to.params.company
    const authenticatedCompany = customerGlobalStore.companySlug

    if (!customerGlobalStore.currentUser) {
      next({
        name: 'customer.login',
        params: requestedCompany ? { company: requestedCompany } : {},
      })
      return
    }

    if (requestedCompany && requestedCompany !== authenticatedCompany) {
      next(
        authenticatedCompany
          ? {
              name: 'customer.dashboard',
              params: { company: authenticatedCompany },
            }
          : {
              name: 'customer.login',
              params: requestedCompany ? { company: requestedCompany } : {},
            }
      )
      return
    }
  }

  if (ability && isAppLoaded && to.meta.requiresAuth) {
    if (userStore.hasAbilities(ability)) {
      next()
    } else next({ name: 'account.settings' })
  } else if (to.meta.isSuperAdmin && isAppLoaded) {
    if (userStore.currentUser.is_super_admin) {
      next()
    } else next({ name: 'dashboard' })
  } else if (to.meta.isOwner && isAppLoaded) {
    if (userStore.currentUser.is_owner) {
      next()
    } else next({ name: 'dashboard' })
  } else {
    next()
  }
})

export default router
