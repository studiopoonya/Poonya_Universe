import { queryOptions, useQuery } from '@tanstack/react-query'
import api from '@/lib/axios'
import type { Slot } from '@/types'

export const slotsQuery = (studioId: number | null, date: string) => queryOptions<Slot[]>({
  queryKey: ['slots', studioId, date],
  queryFn: () =>
    api.get('/slots/available', { params: { studio_id: studioId, date } }).then((r) => r.data),
  staleTime: 5_000,
})

export function useAvailableSlots(studioId: number | null, date: string) {
  return useQuery({
    ...slotsQuery(studioId, date),
    enabled: !!studioId && !!date,
    refetchInterval: 10_000,
  })
}
