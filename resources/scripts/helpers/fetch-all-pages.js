import axios from 'axios'

export default async function fetchAllPages(url, params = {}) {
  const requestParams = {
    ...params,
    limit: 100,
    page: 1,
  }
  const firstResponse = await axios.get(url, { params: requestParams })
  const lastPage = Number(firstResponse.data.meta?.last_page || 1)
  const responses = [firstResponse]

  for (let page = 2; page <= lastPage; page += 1) {
    responses.push(
      await axios.get(url, {
        params: { ...requestParams, page },
      })
    )
  }

  return {
    ...firstResponse,
    data: {
      ...firstResponse.data,
      data: responses.flatMap((response) => response.data.data),
    },
  }
}
