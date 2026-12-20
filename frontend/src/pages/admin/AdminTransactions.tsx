import { useState } from 'react'
import { Link } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { format, parseISO } from 'date-fns'
import { id as idLocale } from 'date-fns/locale'
import { Search } from 'lucide-react'
import api from '@/lib/axios'
import { formatIDR, METHOD_LABEL } from '@/lib/utils'
import Pagination from '@/components/admin/Pagination'

interface Transaction {
  type: 'booking' | 'manual'
  order_id: string
  /** Customer name (booking) or the note (manual) */
  title: string
  /** Studio (booking) or who made the code (manual) */
  detail: string | null
  amount: number
  status: 'paid' | 'pending' | 'failed' | 'refund_pending' | 'refunded'
  method: string
  at: string
}

interface Page {
  data: Transaction[]
  current_page: number
  last_page: number
  total: number
  from: number | null
  to: number | null
}

type Type = '' | Transaction['type']

const TYPES: { value: Type; label: string }[] = [
  { value: '', label: 'Semua' },
  { value: 'booking', label: 'Booking' },
  { value: 'manual', label: 'QRIS Manual' },
]

const STATUS: Record<Transaction['status'], { label: string; cls: string }> = {
  paid:           { label: 'Lunas',         cls: 'bg-green-50 text-green-600 border-green-300' },
  pending:        { label: 'Menunggu',      cls: 'bg-amber-50 text-amber-600 border-amber-300' },
  failed:         { label: 'Tidak dibayar', cls: 'bg-gray-100 text-gray-500 border-gray-200' },
  refund_pending: { label: 'Perlu refund',  cls: 'bg-orange-50 text-orange-600 border-orange-300' },
  refunded:       { label: 'Sudah refund',  cls: 'bg-gray-50 text-gray-500 border-gray-200' },
}

/** Every payment in one list: bookings + manual QRIS. */
export default function AdminTransactions() {
  const [type, setType]       = useState<Type>('')
  const [input, setInput]     = useState('')
  const [search, setSearch]   = useState('')
  const [page, setPage]       = useState(1)
  const [perPage, setPerPage] = useState(20)

  const { data, isLoading, isError } = useQuery<Page>({
    queryKey: ['admin', 'transactions', type, search, page, perPage],
    queryFn: () => api.get('/admin/transactions', { params: { type: type || undefined, search: search || undefined, page, per_page: perPage } }).then((r) => r.data),
    placeholderData: keepPreviousData,
    refetchInterval: 20_000,
  })

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-extrabold text-ink">Transaksi</h1>
        <p className="text-sm font-semibold text-gray-500 mt-0.5">Semua pembayaran dari booking dan QRIS manual.</p>
      </div>

      <div>
        <div className="flex flex-wrap items-center gap-3 mb-4">
          <div className="flex rounded-2xl border-2 border-ink bg-white shadow-cartoon-sm overflow-hidden">
            {TYPES.map((t) => (
              <button
                key={t.value} type="button" aria-pressed={type === t.value} onClick={() => { setType(t.value); setPage(1) }}
                className={`px-3 sm:px-4 py-2.5 text-xs sm:text-sm font-extrabold whitespace-nowrap ${type === t.value ? 'bg-ink text-white' : 'text-gray-500'}`}
              >{t.label}</button>
            ))}
          </div>
          <form onSubmit={(e) => { e.preventDefault(); setSearch(input.trim()); setPage(1) }} className="flex gap-2 flex-1 min-w-[240px] max-w-md">
            <div className="relative flex-1">
              <Search className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-500" strokeWidth={2.5} />
              <input
                value={input} onChange={(e) => setInput(e.target.value)} maxLength={100} aria-label="Cari transaksi" placeholder="Nama / keterangan / Order ID"
                className="w-full pl-10 pr-3 py-2.5 rounded-2xl border-2 border-ink bg-white text-sm font-semibold text-ink placeholder-gray-400 shadow-cartoon-sm focus:outline-none"
              />
            </div>
            <button type="submit" className="px-4 rounded-2xl border-2 border-ink bg-brand-500 text-sm font-extrabold text-white shadow-cartoon-sm">Cari</button>
          </form>
        </div>

        <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon overflow-hidden">
          {isLoading ? <div className="h-40 animate-pulse bg-surface-subtle" /> : isError && !data ? (
            <p className="px-5 py-12 text-center text-sm font-bold text-rose-500">Transaksi gagal dimuat.</p>
          ) : !data?.data.length ? (
            <p className="px-5 py-12 text-center text-sm font-bold text-gray-500">Belum ada transaksi.</p>
          ) : (
            <ul className="divide-y-2 divide-surface-subtle">
              {data.data.map((t) => {
                const s = STATUS[t.status]
                return (
                  <li key={t.order_id} className="px-4 sm:px-5 py-4 flex flex-wrap md:flex-nowrap items-center gap-x-4 gap-y-2">
                    <div className="shrink-0 w-24">
                      <p className="text-xs font-extrabold text-ink">{format(parseISO(t.at), 'd MMM yyyy', { locale: idLocale })}</p>
                      <p className="text-xs font-bold text-gray-500 mt-0.5">{format(parseISO(t.at), 'HH:mm')}</p>
                    </div>
                    <div className="flex-1 min-w-[150px]">
                      <p className="text-sm font-extrabold text-ink [overflow-wrap:anywhere]">{t.title}</p>
                      <p className="text-xs font-bold text-gray-500">
                        {t.type === 'manual' ? `QRIS manual${t.detail ? ` · dibuat ${t.detail}` : ''}` : `Booking${t.detail ? ` · ${t.detail}` : ''}`}
                      </p>
                      {t.type === 'booking'
                        ? <Link to={`/admin/bookings?search=${encodeURIComponent(t.order_id)}`} className="text-[10px] font-mono text-brand-600 hover:underline [overflow-wrap:anywhere]">{t.order_id}</Link>
                        : <p className="text-[10px] font-mono text-gray-500 [overflow-wrap:anywhere]">{t.order_id}</p>}
                    </div>
                    <div className="w-full md:w-auto flex items-center justify-between md:justify-end gap-3">
                      <div className="flex items-center gap-2">
                        <span className={`text-[11px] font-extrabold px-2.5 py-1 rounded-full border-2 whitespace-nowrap ${s.cls}`}>{s.label}</span>
                      </div>
                      <div className="text-right md:w-32">
                        <p className={`text-sm font-extrabold tabular-nums ${t.status === 'paid' ? 'text-ink' : 'text-gray-500'}`}>{formatIDR(t.amount)}</p>
                        <p className="text-[11px] font-bold text-gray-500">{METHOD_LABEL[t.method] ?? t.method}</p>
                      </div>
                    </div>
                  </li>
                )
              })}
            </ul>
          )}
        </div>

        {data && (
          <Pagination
            page={data.current_page} lastPage={data.last_page} total={data.total} from={data.from} to={data.to}
            perPage={perPage} onPage={setPage} onPerPage={(n) => { setPerPage(n); setPage(1) }} noun="transaksi"
          />
        )}
      </div>
    </div>
  )
}
