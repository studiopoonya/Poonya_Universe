import { useState } from 'react'
import { useQuery, keepPreviousData } from '@tanstack/react-query'
import {
  addDays, addMonths, endOfMonth, endOfWeek, format, isSameMonth, isToday, startOfMonth, startOfWeek, subMonths,
} from 'date-fns'
import { id as idLocale } from 'date-fns/locale'
import { ChevronLeft, ChevronRight } from 'lucide-react'
import api from '@/lib/axios'
import type { Studio } from '@/types'

export interface CalendarBooking {
  id: number
  order_id: string
  date: string
  start_time: string
  end_time: string | null
  sessions: number
  customer_name: string
  status: 'pending' | 'onsite' | 'confirmed'
  checked_in: boolean
  studio: Pick<Studio, 'id' | 'name' | 'color' | 'type'> | null
}

const WEEKDAYS = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min']
const MAX_LINES = 3

/** Look of one booking line: used ones fade out, unpaid ones are tinted. */
const lineCls = (b: CalendarBooking) =>
  b.checked_in ? 'text-gray-400 line-through decoration-gray-300'
    : b.status === 'pending' ? 'text-amber-600'
    : b.status === 'onsite' ? 'text-sky-600'
    : 'text-ink'

/**
 * Month view of the active bookings (pending, pay-at-studio, paid; used ones struck through).
 * Clicking a day opens that day in the list, where the actions are.
 */
export default function BookingCalendar({ onPickDay }: { onPickDay: (date: string) => void }) {
  const [month, setMonth] = useState(() => startOfMonth(new Date()))
  const key = format(month, 'yyyy-MM')

  const { data = [], isLoading, isFetching } = useQuery<CalendarBooking[]>({
    queryKey: ['admin', 'bookings', 'calendar', key],
    queryFn: () => api.get('/admin/bookings/calendar', { params: { month: key } }).then((r) => r.data),
    placeholderData: keepPreviousData,
  })

  const byDay = new Map<string, CalendarBooking[]>()
  for (const b of data) byDay.set(b.date, [...(byDay.get(b.date) ?? []), b])

  // Monday-first grid covering the whole month
  const days: Date[] = []
  for (let d = startOfWeek(month, { weekStartsOn: 1 }); d <= endOfWeek(endOfMonth(month), { weekStartsOn: 1 }); d = addDays(d, 1)) days.push(d)

  const navBtn = 'w-9 h-9 rounded-xl border-2 border-ink bg-white shadow-cartoon-sm flex items-center justify-center text-ink hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-cartoon transition-all duration-100'

  return (
    <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon p-3 sm:p-5">
      {/* month navigator */}
      <div className="flex items-center justify-between gap-3 mb-4">
        <button onClick={() => setMonth((m) => subMonths(m, 1))} aria-label="Bulan sebelumnya" className={navBtn}>
          <ChevronLeft className="w-4 h-4" strokeWidth={3} />
        </button>
        <div className="text-center">
          <p className="text-sm font-extrabold text-ink uppercase tracking-widest">{format(month, 'MMMM yyyy', { locale: idLocale })}</p>
          <p className="text-[11px] font-bold text-gray-400">
            {isLoading ? 'Memuat…' : `${data.length} booking aktif`}{isFetching && !isLoading ? ' · memperbarui…' : ''}
          </p>
        </div>
        <div className="flex gap-2">
          {!isSameMonth(month, new Date()) && (
            <button onClick={() => setMonth(startOfMonth(new Date()))} className="hidden sm:block px-3 h-9 rounded-xl border-2 border-ink bg-white text-xs font-extrabold shadow-cartoon-sm">
              Hari ini
            </button>
          )}
          <button onClick={() => setMonth((m) => addMonths(m, 1))} aria-label="Bulan berikutnya" className={navBtn}>
            <ChevronRight className="w-4 h-4" strokeWidth={3} />
          </button>
        </div>
      </div>

      {/* weekday header */}
      <div className="grid grid-cols-7 gap-1 sm:gap-2 mb-1">
        {WEEKDAYS.map((w) => (
          <p key={w} className="text-center text-[10px] font-extrabold uppercase tracking-wider text-gray-400">{w}</p>
        ))}
      </div>

      {/* days */}
      <div className="grid grid-cols-7 gap-1 sm:gap-2">
        {days.map((d) => {
          const iso   = format(d, 'yyyy-MM-dd')
          const list  = byDay.get(iso) ?? []
          const inMon = isSameMonth(d, month)
          const today = isToday(d)
          return (
            <button
              key={iso}
              type="button"
              onClick={() => onPickDay(iso)}
              disabled={!inMon}
              title={list.length ? `${list.length} booking — klik untuk lihat` : 'Klik untuk lihat'}
              className={`min-h-[64px] sm:min-h-[112px] rounded-xl sm:rounded-2xl border-2 p-1 sm:p-2 text-left flex flex-col transition-all duration-100 ${
                !inMon ? 'border-transparent opacity-30 cursor-default'
                  : today ? 'border-brand-500 bg-brand-50 hover:shadow-cartoon-sm'
                  : list.length ? 'border-ink bg-white hover:shadow-cartoon-sm hover:-translate-x-0.5 hover:-translate-y-0.5'
                  : 'border-ink/10 bg-white hover:border-ink'
              }`}
            >
              <div className="flex items-center justify-between gap-1">
                <span className={`text-xs sm:text-sm font-extrabold ${today ? 'text-brand-600' : 'text-ink'}`}>{format(d, 'd')}</span>
                {list.length > 0 && (
                  <span className="text-[10px] font-extrabold px-1.5 rounded-full bg-ink text-white leading-4">{list.length}</span>
                )}
              </div>

              {/* phones: just a dot per studio */}
              <div className="flex flex-wrap gap-0.5 mt-1 sm:hidden">
                {list.slice(0, 6).map((b) => (
                  <span key={b.id} className="w-1.5 h-1.5 rounded-full" style={{ background: b.checked_in ? '#d1d5db' : b.studio?.color ?? '#9ca3af' }} />
                ))}
              </div>

              {/* larger screens: time + name */}
              <div className="hidden sm:flex flex-col gap-0.5 mt-1 min-w-0 w-full">
                {list.slice(0, MAX_LINES).map((b) => (
                  <span key={b.id} className={`flex items-center gap-1 text-[11px] font-bold truncate ${lineCls(b)}`}>
                    <span className="w-2 h-2 rounded-full shrink-0 border border-ink/30" style={{ background: b.studio?.color ?? '#9ca3af' }} />
                    <span className="tabular-nums">{b.start_time}</span>
                    <span className="truncate">{b.customer_name}</span>
                  </span>
                ))}
                {list.length > MAX_LINES && (
                  <span className="text-[10px] font-extrabold text-brand-600">+{list.length - MAX_LINES} lagi</span>
                )}
              </div>
            </button>
          )
        })}
      </div>

      {/* legend */}
      <div className="flex flex-wrap gap-x-4 gap-y-1 mt-4 text-[11px] font-bold text-gray-400">
        <span><span className="text-ink">●</span> Lunas</span>
        <span><span className="text-amber-500">●</span> Menunggu bayar</span>
        <span><span className="text-sky-500">●</span> Bayar di tempat</span>
        <span className="line-through">Sudah dipakai</span>
        <span>Warna titik = studio · klik tanggal untuk lihat detail & check-in</span>
      </div>
    </div>
  )
}
