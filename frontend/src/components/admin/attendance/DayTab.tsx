import { useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { AnimatePresence } from 'framer-motion'
import api from '@/lib/axios'
import DatePicker from '@/components/ui/DatePicker'
import RecordModal from './RecordModal'
import { BTN, Selfie, StateBadge, formatMinutes, type DayRow, type Person } from './shared'

interface Day { date: string; today: string; closed: boolean; employees: (Person & DayRow)[] }

/** Who is in on one day. */
export default function DayTab({ onAddStaff }: { onAddStaff: () => void }) {
  const [date, setDate] = useState('') // '' = today, as the server sees it
  const [openId, setOpenId] = useState<number | null>(null)

  const { data, isLoading, isError } = useQuery<Day>({
    queryKey: ['admin', 'attendance', 'day', date],
    queryFn: () => api.get('/admin/attendance/day', { params: { date: date || undefined } }).then((r) => r.data),
    placeholderData: keepPreviousData,
    refetchInterval: 30_000,
  })

  const people  = data?.employees ?? []
  const open    = people.find((p) => p.id === openId) // always the latest data, so a new clock-in shows up by itself
  const came    = people.filter((p) => p.record?.clock_in).length
  const late    = people.filter((p) => (p.record?.late_minutes ?? 0) > 0).length
  const missing = people.filter((p) => p.state === 'late_missing' || p.state === 'absent').length

  return (
    <div>
      <div className="flex flex-wrap items-center gap-3 mb-4">
        <DatePicker value={data?.date ?? date} onChange={setDate} className="w-56" />
        {data && data.date !== data.today && <button type="button" onClick={() => setDate('')} className={`${BTN} bg-white text-ink`}>Hari ini</button>}
        {people.length > 0 && (
          <p className="text-sm font-bold text-gray-600">{came} masuk, {late} telat, {missing} {data?.date === data?.today ? 'belum datang' : 'tidak hadir'}</p>
        )}
      </div>
      {data?.closed && <p className="text-sm font-bold text-amber-700 bg-amber-50 border-2 border-amber-300 rounded-xl px-3 py-2 mb-4">Studio tutup di tanggal ini, jadi tidak ada yang dihitung tidak hadir.</p>}

      <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon overflow-hidden">
        {isLoading ? <div className="h-40 animate-pulse bg-surface-subtle" /> : isError && !data ? (
          <p className="px-5 py-12 text-center text-sm font-bold text-rose-500">Data absen gagal dimuat. Coba refresh halaman.</p>
        ) : !people.length ? (
          <div className="px-5 py-12 text-center">
            <p className="text-sm font-bold text-gray-600 mb-4">Belum ada staff. Tambahkan dulu nama dan PIN-nya.</p>
            <button type="button" onClick={onAddStaff} className={`${BTN} bg-brand-500 text-white`}>Tambah staff</button>
          </div>
        ) : (
          <ul className="divide-y-2 divide-surface-subtle">
            {people.map((p) => (
              <li key={p.id}>
                <button type="button" onClick={() => setOpenId(p.id)} className="w-full text-left px-4 sm:px-5 py-4 flex flex-wrap items-center gap-x-4 gap-y-3 hover:bg-surface-subtle">
                  <span className="flex-1 min-w-[140px]">
                    <span className="block text-base font-extrabold text-ink [overflow-wrap:anywhere]">{p.name}</span>
                    <span className="block text-xs font-bold text-gray-500">
                      {[p.position, p.shift ? `${p.shift.start} – ${p.shift.end}` : null].filter(Boolean).join(', ')}
                    </span>
                  </span>
                  {p.record && (p.record.photo_in || p.record.photo_out) && (
                    <span className="flex gap-1.5">
                      {p.record.photo_in && <Selfie recordId={p.record.id} which="in" className="w-11 h-11 rounded-lg border-2 border-ink" />}
                      {p.record.photo_out && <Selfie recordId={p.record.id} which="out" className="w-11 h-11 rounded-lg border-2 border-ink" />}
                    </span>
                  )}
                  {p.record?.clock_in && (
                    <span className="w-full sm:w-44 text-sm font-bold text-ink tabular-nums">
                      {p.record.clock_in} – {p.record.clock_out ?? '…'}
                      <span className="block text-xs text-gray-500">
                        {p.record.worked_minutes !== null ? formatMinutes(p.record.worked_minutes) : 'Belum absen pulang'}
                      </span>
                    </span>
                  )}
                  <span className="flex flex-wrap gap-1.5 sm:w-52 sm:justify-end">
                    {(p.record?.late_minutes ?? 0) > 0 && (
                      <span className="text-[11px] font-extrabold px-2.5 py-1 rounded-full border-2 whitespace-nowrap bg-amber-50 text-amber-700 border-amber-300">Telat {formatMinutes(p.record!.late_minutes)}</span>
                    )}
                    {(p.record?.early_minutes ?? 0) > 0 && (
                      <span className="text-[11px] font-extrabold px-2.5 py-1 rounded-full border-2 whitespace-nowrap bg-amber-50 text-amber-700 border-amber-300">Pulang cepat {formatMinutes(p.record!.early_minutes)}</span>
                    )}
                    <StateBadge state={p.state} />
                  </span>
                </button>
              </li>
            ))}
          </ul>
        )}
      </div>
      {people.length > 0 && <p className="text-xs font-semibold text-gray-500 mt-3">Klik nama staff untuk melihat selfie, mengoreksi jam, atau mencatat izin dan sakit.</p>}

      <AnimatePresence>
        {open && data && <RecordModal key={open.id} person={open} date={data.date} today={data.today} row={open} onClose={() => setOpenId(null)} />}
      </AnimatePresence>
    </div>
  )
}
