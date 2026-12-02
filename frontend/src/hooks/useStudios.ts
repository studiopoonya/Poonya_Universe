import { queryOptions, useQuery } from '@tanstack/react-query'
import api from '@/lib/axios'
import type { Studio } from '@/types'

/** Shared so the homepage can prefetch exactly what the booking page reads. */
export const studiosQuery = queryOptions<Studio[]>({
  queryKey: ['studios'],
  queryFn: () => api.get('/studios').then((r) => r.data),
  staleTime: 5 * 60 * 1000,
})

export function useStudios() {
  return useQuery(studiosQuery)
}
