import paginationService from '@/scripts/services/pagination'
import Ls from '@/scripts/services/ls.js'

export default async function fetchAllPages(url, params = {}) {
  const initialCompany = Ls.get('selectedCompany')
  const ensureSameCompany = () => {
    if (Ls.get('selectedCompany') !== initialCompany) {
      const error = new Error('Selected company changed during pagination')
      error.isCompanyChanged = true
      throw error
    }
  }

  const requestParams = {
    ...params,
    limit: 100,
    page: 1,
  }
  const firstResponse = await paginationService.get(url, { params: requestParams })
  ensureSameCompany()
  const lastPage = Number(firstResponse.data.meta?.last_page || 1)
  const responses = [firstResponse]

  for (let page = 2; page <= lastPage; page += 1) {
    ensureSameCompany()
    const pageResponse = await paginationService.get(url, {
      params: { ...requestParams, page },
    })
    ensureSameCompany()
    responses.push(pageResponse)
  }

  return {
    ...firstResponse,
    data: {
      ...firstResponse.data,
      data: responses.flatMap((response) => response.data.data),
    },
  }
}
