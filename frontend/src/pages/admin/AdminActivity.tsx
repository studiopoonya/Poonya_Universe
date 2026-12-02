import { useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useQuery, keepPreviousData } from '@tanstack/react-query'
import { Search } from 'lucide-react'
import api from '@/lib/axios'
import ActivityFeed, { type ActivityItem } from '@/components/admin/ActivityFeed'
import Pagination from '@/components/admin/Pagination'
import Select from '@/components/ui/Select'
import DatePicker from '@/components/ui/DatePicker'

interface Page<T> { data: T[]; current_page: number; last_page: number; total: number; from: number | null; to: number | null; per_page: number }

const TYPES = [
  { value: '', label: 'Semua jenis' },
  { value: 'booking', label: 'Booking' },
  { value: 'payment', label: 'Pembayaran & referral' },
  { value: 'admin', label: 'Aksi admin/staff' },
  { value: 'system', label: 'Sistem & backup' },
]
const LEVELS = [
  { value: '', label: 'Semua level' },
  { value: 'error', label: '⚠️ Error' },
  { value: 'warning', label: 'Peringatan' },
  { value: 'info', label: 'Info' },
]

/** Everything that happened: bookings, payments, admin changes, logins and server errors. */
export default function AdminActivity() {
  const [params, setParams] = useSearchParams()
  const [search, setSearch] = useState(params.get('search') ?? '')
  const filters = {
    type: params.get('type') ?? '',
    level: params.get('level') ?? '',
    date: params.get('date') ?? '',
    search: params.get('search') ?? '',
    page: Number(params.get('page') ?? 1),
  }
  const setFilter = (k: string, v: string) => {
    const next = new URLSearchParams(params)
    if (v) next.set(k, v); else next.delete(k)
    if (k !== 'page') next.delete('page')
    setParams(next, { replace: true })
  }

  const { data, isLoading } = useQuery<Page<ActivityItem>>({
    queryKey: ['admin', 'activity', filters],
    queryFn: () => api.get('/admin/activity-logs', { params: { ...filters, type: filters.type || undefined, level: filters.level || undefined, date: filters.date || undefined, search: filters.search || undefined } }).then((r) => r.data),
    placeholderData: keepPreviousData,
    refetchInterval: 30_000,
  })

  return (
    <div>
      <div className="mb-6">
        <h1 className="text-2xl font-extrabold text-ink">Log Aktivitas</h1>
        <p className="text-sm font-semibold text-gray-400 mt-0.5">Semua yang terjadi di sistem: booking, pembayaran, perubahan oleh admin/staff, login, dan error server.</p>
      </div>

      <div className="flex flex-col md:flex-row gap-2 mb-4">
        <form className="relative flex-1" onSubmit={(e) => { e.preventDefault(); setFilter('search', search.trim()) }}>
          <Search className="w-4 h-4 text-gray-400 absolute left-3.5 top-1/2 -translate-y-1/2" />
          <input
            value={search} onChange={(e) => setSearch(e.target.value)} onBlur={() => setFilter('search', search.trim())}
            placeholder="Cari Order ID, nama, atau aksi…"
            className="w-full pl-10 pr-4 py-2.5 rounded-2xl border-2 border-ink text-sm font-semibold bg-white shadow-cartoon-sm focus:outline-none"
          />
        </form>
        <div className="grid grid-cols-2 md:flex gap-2">
          <Select value={filters.type} onChange={(v) => setFilter('type', v)} options={TYPES} className="md:w-52" ariaLabel="Jenis" />
          <Select value={filters.level} onChange={(v) => setFilter('level', v)} options={LEVELS} className="md:w-40" ariaLabel="Level" />
          <DatePicker value={filters.date} onChange={(v) => setFilter('date', v)} clearable placeholder="Semua tanggal" className="col-span-2 md:w-48" />
        </div>
      </div>

      <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon overflow-hidden">
        {isLoading ? (
          <div className="p-6 space-y-3">{Array.from({ length: 6 }).map((_, i) => <div key={i} className="h-10 bg-surface-subtle rounded-xl animate-pulse" />)}</div>
        ) : (
          <ActivityFeed items={data?.data ?? []} detailed />
        )}
      </div>

      {data && (
        <Pagination
          noun="aktivitas" page={data.current_page} lastPage={data.last_page} total={data.total}
          from={data.from} to={data.to} perPage={data.per_page} onPage={(p) => setFilter('page', String(p))}
        />
      )}
    </div>
  )
}
