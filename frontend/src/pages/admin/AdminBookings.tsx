import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useQuery, useMutation, useQueryClient, keepPreviousData } from '@tanstack/react-query'
import { format, parseISO, subMinutes } from 'date-fns'
import { id as idLocale } from 'date-fns/locale'
import { motion, AnimatePresence } from 'framer-motion'
import { Search, X, CheckCircle, XCircle, Download, Receipt, List, CalendarDays, LogIn } from 'lucide-react'
import toast from 'react-hot-toast'
import api from '@/lib/axios'
import { formatIDR, downloadFile } from '@/lib/utils'
import type { Booking } from '@/types'
import CollectCashModal from '@/components/admin/CollectCashModal'
import Pagination from '@/components/admin/Pagination'
import DatePicker from '@/components/ui/DatePicker'
import Select from '@/components/ui/Select'
import BookingCalendar from '@/components/admin/BookingCalendar'

/** Same as Booking::CHECK_IN_EARLY_MINUTES on the server. */
const CHECK_IN_EARLY_MINUTES = 30

// ─── types ────────────────────────────────────────────────────────────────────

interface PaginatedBookings {
  data: Booking[]
  current_page: number
  last_page: number
  total: number
  per_page: number
  from: number | null
  to: number | null
}

type ActionType = 'cancel' | 'confirm'

// ─── status badge ─────────────────────────────────────────────────────────────

const STATUS: Record<string, { bg: string; text: string; label: string; border: string }> = {
  pending:   { bg: 'bg-amber-50',  text: 'text-amber-600', border: 'border-amber-300', label: 'Menunggu'     },
  onsite:    { bg: 'bg-sky-50',    text: 'text-sky-600',   border: 'border-sky-300',   label: 'Bayar di Tempat' },
  confirmed: { bg: 'bg-green-50',  text: 'text-green-600', border: 'border-green-300', label: 'Dikonfirmasi' },
  cancelled: { bg: 'bg-red-50',    text: 'text-red-500',   border: 'border-red-300',   label: 'Dibatalkan'   },
  expired:   { bg: 'bg-gray-100',  text: 'text-gray-400',  border: 'border-gray-200',  label: 'Expired'      },
}

function StatusBadge({ status }: { status: string }) {
  const s = STATUS[status] ?? STATUS.expired
  return (
    <span className={`text-[11px] font-extrabold px-2.5 py-1 rounded-full border-2 ${s.bg} ${s.text} ${s.border}`}>
      {s.label}
    </span>
  )
}

// ─── action confirm modal ─────────────────────────────────────────────────────

function ActionModal({
  action, booking, onClose,
}: {
  action: ActionType
  booking: Booking
  onClose: () => void
}) {
  const qc        = useQueryClient()
  const isCancel  = action === 'cancel'
  // Paid → the admin decides how much goes back (default: everything; less if the customer's policy applies)
  const paid      = booking.payment?.status === 'paid' ? booking.payment.amount : 0
  const [refund, setRefund] = useState(String(paid))

  const mutation = useMutation({
    mutationFn: () =>
      isCancel
        ? api.patch(`/admin/bookings/${booking.id}/cancel`, paid > 0 ? { refund_amount: Math.min(paid, Math.max(0, Number(refund) || 0)) } : {})
        : api.patch(`/admin/bookings/${booking.id}/confirm`),
    onSuccess: (res) => {
      qc.invalidateQueries({ queryKey: ['admin', 'bookings'] })
      qc.invalidateQueries({ queryKey: ['admin', 'dashboard'] })
      toast.success(res.data?.message ?? (isCancel ? 'Booking dibatalkan.' : 'Booking dikonfirmasi.'))
      onClose()
    },
    onError: (err: any) => toast.error(err.response?.data?.message ?? 'Terjadi kesalahan.'),
  })

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-ink/40 backdrop-blur-sm">
      <motion.div
        initial={{ opacity: 0, scale: 0.9, y: 16 }}
        animate={{ opacity: 1, scale: 1, y: 0 }}
        exit={{ opacity: 0, scale: 0.9, y: 16 }}
        transition={{ type: 'spring', stiffness: 380, damping: 30 }}
        className="bg-white rounded-3xl border-2 border-ink shadow-cartoon-xl w-full max-w-sm p-6 text-center"
      >
        <div className={`w-14 h-14 rounded-2xl border-2 border-ink shadow-cartoon-sm flex items-center justify-center mx-auto mb-4 ${
          isCancel ? 'bg-red-100' : 'bg-green-100'
        }`}>
          {isCancel
            ? <XCircle className="w-7 h-7 text-red-500" strokeWidth={2.5} />
            : <CheckCircle className="w-7 h-7 text-green-500" strokeWidth={2.5} />}
        </div>
        <p className="font-extrabold text-ink text-lg mb-1">
          {isCancel ? 'Batalkan Booking?' : 'Konfirmasi Booking?'}
        </p>
        <p className="text-sm font-semibold text-gray-400 mb-1">
          <span className="text-ink font-extrabold">{booking.customer_name}</span>
        </p>
        <p className="text-xs font-bold text-gray-400 mb-6">{booking.order_id}</p>
        {isCancel && paid > 0 && (
          <div className="text-left mb-5 -mt-2">
            <label className="block text-[11px] font-extrabold text-gray-500 uppercase tracking-wider mb-1">Refund ke customer (Rp)</label>
            <input
              type="number" min={0} max={paid} value={refund} onChange={(e) => setRefund(e.target.value)}
              className="w-full px-3 py-2.5 rounded-xl border-2 border-ink text-sm font-semibold"
            />
            <div className="flex gap-1.5 mt-1.5">
              {[100, 50, 0].map((pct) => (
                <button key={pct} type="button" onClick={() => setRefund(String(Math.floor((paid * pct) / 100)))}
                  className="text-[11px] font-extrabold px-2 py-1 rounded-lg border-2 border-ink/20 hover:border-ink">
                  {pct}%
                </button>
              ))}
            </div>
            <p className="text-[11px] font-semibold text-gray-400 mt-1.5">Sudah dibayar {formatIDR(paid)}. Customer dapat email pembatalan dengan nominal ini.</p>
          </div>
        )}
        <div className="flex gap-3">
          <button
            onClick={onClose}
            className="flex-1 py-3 rounded-2xl border-2 border-ink text-sm font-extrabold bg-white shadow-cartoon-sm hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-cartoon active:translate-x-0.5 active:translate-y-0.5 active:shadow-none transition-all duration-100"
          >
            Batal
          </button>
          <button
            onClick={() => mutation.mutate()}
            disabled={mutation.isPending}
            className={`flex-1 py-3 rounded-2xl border-2 border-ink text-sm font-extrabold text-white shadow-cartoon hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-cartoon-lg disabled:opacity-50 active:translate-x-0.5 active:translate-y-0.5 active:shadow-none transition-all duration-100 ${
              isCancel ? 'bg-rose-500' : 'bg-green-500'
            }`}
          >
            {mutation.isPending ? 'Memproses…' : isCancel ? 'Ya, Batalkan' : 'Ya, Konfirmasi'}
          </button>
        </div>
      </motion.div>
    </div>
  )
}

// ─── main page ────────────────────────────────────────────────────────────────

const STATUS_OPTIONS = [
  { value: '',          label: 'Semua Status'  },
  { value: 'pending',   label: 'Menunggu'      },
  { value: 'onsite',    label: 'Bayar di Tempat' },
  { value: 'confirmed', label: 'Dikonfirmasi'  },
  { value: 'cancelled', label: 'Dibatalkan'    },
  { value: 'expired',   label: 'Expired'       },
  { value: 'used',      label: '✅ Sudah Dipakai' },
  { value: 'refund',    label: '💸 Perlu Refund' },
]

type SortKey = 'latest' | 'oldest' | 'session_desc' | 'session_asc'

const SORT_OPTIONS: { value: SortKey; label: string; hint: string }[] = [
  { value: 'latest',       label: 'Terbaru dibuat',  hint: 'Booking yang paling baru masuk' },
  { value: 'oldest',       label: 'Terlama dibuat',  hint: 'Booking yang paling lama masuk' },
  { value: 'session_asc',  label: 'Jadwal terdekat', hint: 'Tanggal sesi paling awal dulu' },
  { value: 'session_desc', label: 'Jadwal terjauh',  hint: 'Tanggal sesi paling akhir dulu' },
]

export default function AdminBookings() {
  const qc = useQueryClient()

  const markRefunded = useMutation({
    mutationFn: (b: Booking) => api.patch(`/admin/bookings/${b.id}/refunded`),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin', 'bookings'] })
      qc.invalidateQueries({ queryKey: ['admin', 'dashboard'] })
      toast.success('Refund dicatat.')
    },
    onError: (err: any) => toast.error(err.response?.data?.message ?? 'Terjadi kesalahan.'),
  })

  // Customer arrived: mark the booking as used so it can't be used twice
  const checkIn = useMutation({
    mutationFn: (b: Booking) => api.patch(`/admin/bookings/${b.id}/check-in`),
    onSuccess: (res) => {
      qc.invalidateQueries({ queryKey: ['admin', 'bookings'] })
      toast.success(res.data?.message ?? 'Check-in berhasil.')
    },
    onError: (err: any) => toast.error(err.response?.data?.message ?? 'Gagal check-in.', { duration: 7000 }),
  })
  // Ticks so a waiting Check-in button opens by itself (the server checks the same window)
  const [now, setNow] = useState(() => new Date())
  useEffect(() => {
    const t = setInterval(() => setNow(new Date()), 30_000)
    return () => clearInterval(t)
  }, [])
  const todayIso = format(now, 'yyyy-MM-dd')

  /** When check-in opens for a booking: 30 min before its session, on that day only. */
  const checkInOpensAt = (b: Booking) => subMinutes(parseISO(`${b.slot!.date}T${b.slot!.start_time}`), CHECK_IN_EARLY_MINUTES)

  const [params] = useSearchParams()

  // Remembered view — but a link that searches/filters (new-booking email, bell, dashboard) always opens the list
  const [view, setView] = useState<'list' | 'calendar'>(() => {
    if (params.get('search') || params.get('status')) return 'list'
    try { return localStorage.getItem('admin-bookings-view') === 'calendar' ? 'calendar' : 'list' } catch { return 'list' }
  })
  const switchView = (v: 'list' | 'calendar') => {
    setView(v)
    try { localStorage.setItem('admin-bookings-view', v) } catch { /* private mode */ }
  }
  const [search,       setSearch]       = useState(params.get('search') ?? '') // e.g. from a new-booking email
  const [searchInput,  setSearchInput]  = useState(params.get('search') ?? '')
  const [statusFilter, setStatusFilter] = useState(params.get('status') ?? '') // e.g. ?status=refund from the dashboard

  // Opened again with a new ?search= while already on this page (e.g. from the notification bell)
  const urlSearch = params.get('search')
  useEffect(() => {
    if (urlSearch === null) return
    setSearch(urlSearch)
    setSearchInput(urlSearch)
    setView('list')
  }, [urlSearch])
  const [exporting,    setExporting]    = useState(false)
  const [dateFilter,   setDateFilter]   = useState('')
  const [sort,         setSort]         = useState<SortKey>('latest')
  const [page,         setPage]         = useState(1)
  const [perPage,      setPerPage]      = useState(20)
  const [actionTarget, setActionTarget] = useState<{ action: ActionType; booking: Booking } | null>(null)

  const { data, isLoading } = useQuery<PaginatedBookings>({
    queryKey: ['admin', 'bookings', search, statusFilter, dateFilter, sort, page, perPage],
    queryFn: () =>
      api.get('/admin/bookings', {
        params: {
          search: search   || undefined,
          status: statusFilter || undefined,
          date:   dateFilter   || undefined,
          sort:   sort !== 'latest' ? sort : undefined,
          page,
          per_page: perPage,
        },
      }).then((r) => r.data),
    placeholderData: keepPreviousData, // keep the current page on screen while the next loads
  })

  const handleSearch = (e: React.FormEvent) => {
    e.preventDefault()
    setSearch(searchInput)
    setPage(1)
  }

  const clearFilters = () => {
    setSearch(''); setSearchInput('')
    setStatusFilter(''); setDateFilter(''); setSort('latest')
    setPage(1)
  }

  const hasFilters = search || statusFilter || dateFilter || sort !== 'latest'
  const bookings   = data?.data ?? []

  const selectCls = 'px-3.5 py-2.5 rounded-2xl border-2 border-ink text-sm font-extrabold text-ink bg-white shadow-cartoon-sm focus:outline-none focus:ring-2 focus:ring-brand-500/30 transition-all'

  return (
    <div>
      {/* header */}
      <div className="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-2xl font-extrabold text-ink">Bookings</h1>
          <p className="text-sm font-semibold text-gray-400 mt-0.5">
            {data ? `${data.total} total booking` : 'Memuat…'}
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
        <div className="flex rounded-2xl border-2 border-ink bg-white shadow-cartoon-sm overflow-hidden" role="tablist" aria-label="Tampilan">
          {([['list', 'Daftar', List], ['calendar', 'Kalender', CalendarDays]] as const).map(([v, label, Icon]) => (
            <button
              key={v} role="tab" aria-selected={view === v} onClick={() => switchView(v)}
              className={`flex items-center gap-1.5 px-3.5 py-2.5 text-sm font-extrabold transition-colors ${view === v ? 'bg-ink text-white' : 'text-gray-500 hover:bg-surface-subtle'}`}
            >
              <Icon className="w-4 h-4" strokeWidth={2.5} /> {label}
            </button>
          ))}
        </div>
        <button
          disabled={exporting}
          onClick={async () => {
            setExporting(true)
            try {
              await downloadFile('/admin/bookings/export', { search: search || undefined, status: statusFilter || undefined, date: dateFilter || undefined, sort: sort !== 'latest' ? sort : undefined }, 'booking.csv')
            } catch { toast.error('Gagal export.') } finally { setExporting(false) }
          }}
          className="flex items-center gap-1.5 px-4 py-2.5 rounded-2xl border-2 border-ink bg-amber-400 text-sm font-extrabold text-ink shadow-cartoon-sm disabled:opacity-50"
        >
          <Download className="w-4 h-4" strokeWidth={2.5} /> {exporting ? 'Menyiapkan…' : 'Export Excel'}
        </button>
        </div>
      </div>

      {view === 'calendar' && (
        <BookingCalendar
          onPickDay={(day) => {
            // Open that day in the list (by session time), where check-in / invoice / cancel are
            setSearch(''); setSearchInput(''); setStatusFilter('')
            setDateFilter(day); setSort('session_asc'); setPage(1)
            switchView('list')
          }}
        />
      )}

      {view === 'list' && (<>

      {/* filters */}
      <div className="flex flex-wrap gap-3 mb-5">
        {/* search */}
        <form onSubmit={handleSearch} className="flex gap-2 w-full sm:w-auto">
          <div className="relative flex-1 sm:flex-none">
            <Search className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-300" strokeWidth={2.5} />
            <input
              value={searchInput}
              onChange={(e) => setSearchInput(e.target.value)}
              placeholder="Nama / No. HP / Order ID"
              className="pl-9 pr-4 py-2.5 rounded-2xl border-2 border-ink text-sm font-semibold text-ink placeholder-gray-300 bg-white shadow-cartoon-sm focus:outline-none focus:ring-2 focus:ring-brand-500/30 w-full sm:w-56 transition-all"
            />
          </div>
          <button type="submit"
            className="px-4 py-2.5 rounded-2xl border-2 border-ink bg-brand-500 text-white text-sm font-extrabold shadow-cartoon-sm hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-cartoon active:translate-x-0.5 active:translate-y-0.5 active:shadow-none transition-all duration-100">
            Cari
          </button>
        </form>

        <Select
          value={statusFilter} onChange={(v) => { setStatusFilter(v); setPage(1) }}
          options={STATUS_OPTIONS} className="w-full sm:w-52" ariaLabel="Filter status"
        />

        <DatePicker
          value={dateFilter} clearable placeholder="Tanggal sesi"
          onChange={(v) => { setDateFilter(v); setPage(1) }}
          className="w-full sm:w-56"
        />

        <Select
          value={sort} onChange={(v) => { setSort(v as SortKey); setPage(1) }}
          options={SORT_OPTIONS} className="w-full sm:w-56" ariaLabel="Urutkan"
        />

        {hasFilters && (
          <button onClick={clearFilters}
            className="flex items-center gap-1.5 px-4 py-2.5 rounded-2xl border-2 border-ink bg-white text-sm font-extrabold text-gray-500 shadow-cartoon-sm hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-cartoon active:translate-x-0.5 active:translate-y-0.5 active:shadow-none transition-all duration-100">
            <X className="w-3.5 h-3.5" strokeWidth={3} /> Reset
          </button>
        )}
      </div>

      {/* table */}
      <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon overflow-hidden">
        {isLoading ? (
          <div className="divide-y-2 divide-surface-subtle">
            {Array.from({ length: 6 }).map((_, i) => (
              <div key={i} className="px-6 py-4 flex items-center gap-4">
                <div className="h-4 w-24 bg-surface-subtle rounded-xl animate-pulse" />
                <div className="h-4 flex-1 bg-surface-subtle rounded-xl animate-pulse" />
                <div className="h-4 w-20 bg-surface-subtle rounded-xl animate-pulse" />
              </div>
            ))}
          </div>
        ) : bookings.length === 0 ? (
          <div className="py-16 text-center">
            <p className="text-3xl mb-3">📭</p>
            <p className="text-sm font-extrabold text-gray-400">Tidak ada booking yang cocok.</p>
          </div>
        ) : (
          <div className="divide-y-2 divide-surface-subtle">
            {bookings.map((b) => (
              <motion.div
                key={b.id}
                initial={{ opacity: 0 }}
                animate={{ opacity: 1 }}
                className="px-4 sm:px-5 py-4 flex flex-wrap min-[1400px]:flex-nowrap items-center gap-x-3 gap-y-2 sm:gap-x-4 hover:bg-surface-muted/50 transition-colors"
              >
                {/* studio color dot */}
                <div className="w-3 h-3 rounded-full shrink-0 border-2 border-ink"
                  style={{ background: (b as any).studio?.color ?? '#d1d5db' }} />

                {/* date & time */}
                <div className="shrink-0 w-24 sm:w-28">
                  <p className="text-xs font-extrabold text-ink">
                    {b.slot?.date ? format(parseISO(b.slot.date), 'd MMM yyyy', { locale: idLocale }) : '—'}
                  </p>
                  <p className="text-xs font-bold text-gray-400 mt-0.5">
                    {b.slot?.start_time?.slice(0, 5)}
                    {b.studio?.type !== 'photobox' && <> – {b.end_time ?? b.slot?.end_time?.slice(0, 5)}</>}
                    {((b.sessions ?? 1) > 1 || b.studio?.type === 'photobox') && <span className="text-brand-500"> · {b.sessions} sesi</span>}
                  </p>
                </div>

                {/* customer — never squeezed out (tablets: the buttons go to a second line instead) */}
                <div className="flex-1 min-w-[120px]">
                  <p className="text-sm font-extrabold text-ink truncate">{b.customer_name}</p>
                  <p className="text-xs font-bold text-gray-400 truncate">{b.customer_phone}</p>
                  {!!b.addons?.length && (
                    <p className="text-[11px] font-bold text-brand-600 truncate">
                      + {b.addons.map((a) => (a.qty > 1 ? `${a.name} ×${a.qty}` : a.name)).join(', ')}
                    </p>
                  )}
                </div>

                {/* studio */}
                <div className="hidden sm:block shrink-0 w-36 min-[1400px]:w-44">
                  <p className="text-xs font-extrabold text-gray-700 truncate">
                    {(b as any).studio?.name ?? '—'}
                  </p>
                  <p className="text-xs font-bold text-gray-400 mt-0.5">
                    {formatIDR(b.payment?.amount ?? (b as any).studio?.price ?? 0)}
                  </p>
                </div>

                {/* status */}
                <div className="shrink-0 sm:w-40 flex flex-col items-end gap-1">
                  {b.checked_in_at ? (
                    <span title={b.checked_in_by ? `Check-in oleh ${b.checked_in_by}` : undefined}
                      className="text-[11px] font-extrabold px-2.5 py-1 rounded-full border-2 bg-ink text-white border-ink">
                      ✓ Sudah Dipakai {format(parseISO(b.checked_in_at), 'HH:mm')}
                    </span>
                  ) : <StatusBadge status={b.status} />}
                  {b.payment?.status === 'refund_pending' && (
                    <span className="text-[10px] font-extrabold px-2 py-0.5 rounded-full border-2 bg-orange-50 text-orange-600 border-orange-300">
                      💸 Perlu refund {formatIDR(b.payment.refund_amount ?? b.payment.amount)}
                    </span>
                  )}
                  {b.payment?.status === 'refunded' && (
                    <span className="text-[10px] font-extrabold px-2 py-0.5 rounded-full border-2 bg-gray-50 text-gray-400 border-gray-200">Sudah refund</span>
                  )}
                  {b.payment?.cash_received != null && (
                    <span className="text-[10px] font-bold text-gray-500 text-right">
                      💵 Tunai {formatIDR(b.payment.cash_received)} · Kembali {formatIDR(b.payment.cash_change ?? 0)}
                    </span>
                  )}
                </div>

                {/* actions */}
                <div className="shrink-0 flex flex-wrap gap-2 w-full min-[1400px]:w-[300px] justify-end empty:hidden min-[1400px]:empty:flex [&>button]:whitespace-nowrap">
                  {b.payment?.status === 'refund_pending' && (
                    <button
                      onClick={() => { if (confirm(`Uang ${formatIDR(b.payment!.refund_amount ?? b.payment!.amount)} untuk ${b.customer_name} sudah dikembalikan?`)) markRefunded.mutate(b) }}
                      className="text-xs font-extrabold text-orange-600 border-2 border-orange-300 bg-orange-50 px-2.5 py-1.5 rounded-xl"
                    >
                      Sudah Refund
                    </button>
                  )}
                  {b.payment?.status === 'paid' && (
                    <button
                      onClick={() => downloadFile(`/admin/bookings/${b.id}/receipt`, {}, `Invoice-${b.order_id}.pdf`).catch(() => toast.error('Gagal membuat invoice.'))}
                      title="Unduh invoice PDF"
                      className="flex items-center gap-1 text-xs font-extrabold text-brand-600 border-2 border-brand-500/40 bg-brand-50 px-2.5 py-1.5 rounded-xl hover:bg-brand-100 transition-colors"
                    >
                      <Receipt className="w-3.5 h-3.5" strokeWidth={2.5} /> Invoice
                    </button>
                  )}
                  {b.status === 'confirmed' && !b.checked_in_at && b.slot && b.slot.date >= todayIso && (() => {
                    const opens = checkInOpensAt(b)
                    const open  = b.slot.date === todayIso && now >= opens
                    // Not yet: greyed out, saying when it opens, so a customer on the wrong day/hour can't be let in
                    const when  = b.slot.date === todayIso ? format(opens, 'HH:mm') : format(opens, 'd MMM', { locale: idLocale })
                    return open ? (
                      <button
                        disabled={checkIn.isPending}
                        onClick={() => { if (confirm(`Check-in ${b.customer_name} (${b.order_id})?\n\nBooking akan ditandai SUDAH DIPAKAI dan tidak bisa dipakai lagi.`)) checkIn.mutate(b) }}
                        title="Customer sudah datang: tandai booking sudah dipakai"
                        className="flex items-center gap-1 text-xs font-extrabold text-white border-2 border-ink bg-brand-500 px-2.5 py-1.5 rounded-xl shadow-cartoon-sm hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-cartoon active:translate-x-0.5 active:translate-y-0.5 active:shadow-none transition-all duration-100 disabled:opacity-50"
                      >
                        <LogIn className="w-3.5 h-3.5" strokeWidth={2.5} /> Check-in
                      </button>
                    ) : (
                      <button
                        disabled
                        title={`Check-in dibuka ${format(opens, 'd MMMM yyyy, HH:mm', { locale: idLocale })} (${CHECK_IN_EARLY_MINUTES} menit sebelum sesi). Kalau customer datang di luar jadwal, minta datang sesuai jadwal atau ubah jadwalnya.`}
                        className="flex items-center gap-1 text-xs font-extrabold text-gray-400 border-2 border-gray-200 bg-gray-50 px-2.5 py-1.5 rounded-xl cursor-not-allowed"
                      >
                        <LogIn className="w-3.5 h-3.5" strokeWidth={2.5} /> Check-in {when}
                      </button>
                    )
                  })()}
                  {(b.status === 'pending' || b.status === 'onsite') && (
                    <button
                      onClick={() => setActionTarget({ action: 'confirm', booking: b })}
                      className="flex items-center gap-1 text-xs font-extrabold text-green-600 border-2 border-green-400 bg-green-50 px-2.5 py-1.5 rounded-xl hover:bg-green-100 shadow-[2px_2px_0_#4ade80] hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-[3px_3px_0_#4ade80] active:translate-x-0.5 active:translate-y-0.5 active:shadow-none transition-all duration-100"
                    >
                      <CheckCircle className="w-3.5 h-3.5" strokeWidth={2.5} /> {b.status === 'onsite' ? 'Sudah Bayar' : 'OK'}
                    </button>
                  )}
                  {(b.status === 'pending' || b.status === 'onsite' || b.status === 'confirmed') && !b.checked_in_at && (
                    <button
                      onClick={() => setActionTarget({ action: 'cancel', booking: b })}
                      className="flex items-center gap-1 text-xs font-extrabold text-red-500 border-2 border-red-300 bg-red-50 px-2.5 py-1.5 rounded-xl hover:bg-red-100 shadow-[2px_2px_0_#fca5a5] hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-[3px_3px_0_#fca5a5] active:translate-x-0.5 active:translate-y-0.5 active:shadow-none transition-all duration-100"
                    >
                      <XCircle className="w-3.5 h-3.5" strokeWidth={2.5} /> Batal
                    </button>
                  )}
                </div>
              </motion.div>
            ))}
          </div>
        )}
      </div>

      {/* pagination */}
      {data && (
        <Pagination
          page={data.current_page}
          lastPage={data.last_page}
          total={data.total}
          from={data.from}
          to={data.to}
          perPage={perPage}
          onPage={(p) => { setPage(p); window.scrollTo({ top: 0, behavior: 'smooth' }) }}
          onPerPage={(n) => { setPerPage(n); setPage(1) }}
        />
      )}

      </>)}

      {/* action modal — an onsite customer paying cash gets the change calculator */}
      <AnimatePresence>
        {actionTarget?.action === 'confirm' && actionTarget.booking.status === 'onsite' && (
          <CollectCashModal key="cash-modal" booking={actionTarget.booking} onClose={() => setActionTarget(null)} />
        )}
        {actionTarget && !(actionTarget.action === 'confirm' && actionTarget.booking.status === 'onsite') && (
          <ActionModal
            key="action-modal"
            action={actionTarget.action}
            booking={actionTarget.booking}
            onClose={() => setActionTarget(null)}
          />
        )}
      </AnimatePresence>
    </div>
  )
}
