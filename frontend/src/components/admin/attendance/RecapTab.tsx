import { useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { format, parseISO } from 'date-fns'
import { id as idLocale } from 'date-fns/locale'
import { AnimatePresence } from 'framer-motion'
import { Download } from 'lucide-react'
import toast from 'react-hot-toast'
import api from '@/lib/axios'
import { downloadFile } from '@/lib/utils'
import { MonthPicker } from '@/components/ui/DatePicker'
import RecordModal from './RecordModal'
import { BTN, Modal, StateBadge, formatMinutes, type DayRow, type Person } from './shared'

interface RecapRow extends Person {
  is_active: boolean
  present: number
  worked_minutes: number
  late_count: number
  late_minutes: number
  early_count: number
  izin: number
  sakit: number
  absent: number
  incomplete: number
}

type Day = DayRow & { date: string }

const THIS_MONTH = format(new Date(), 'yyyy-MM')

/** Totals per person for a month, with the day-by-day list behind each name. */
export default function RecapTab() {
  const [month, setMonth]   = useState(THIS_MONTH)
  const [person, setPerson] = useState<RecapRow | null>(null)
  const [busy, setBusy]     = useState(false)

  const { data, isLoading, isError } = useQuery<{ employees: RecapRow[] }>({
    queryKey: ['admin', 'attendance', 'recap', month],
    queryFn: () => api.get('/admin/attendance/recap', { params: { month } }).then((r) => r.data),
    placeholderData: keepPreviousData,
  })

  const exportCsv = async () => {
    setBusy(true)
    try { await downloadFile('/admin/attendance/recap/export', { month }, `absen-${month}.csv`) }
    catch { toast.error('Gagal mengunduh rekap.') }
    finally { setBusy(false) }
  }

  const rows = data?.employees ?? []

  return (
    <div>
      <div className="flex flex-wrap items-center gap-3 mb-4">
        <MonthPicker value={month} max={THIS_MONTH} onChange={setMonth} className="w-48" />
        <button type="button" onClick={exportCsv} disabled={busy || !rows.length} className={`${BTN} bg-amber-400 text-ink flex items-center gap-1.5`}>
          <Download className="w-4 h-4" strokeWidth={2.5} /> {busy ? 'Menyiapkan…' : 'Excel'}
        </button>
      </div>

      <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon overflow-hidden">
        {isLoading ? <div className="h-40 animate-pulse bg-surface-subtle" /> : isError && !data ? (
          <p className="px-5 py-12 text-center text-sm font-bold text-rose-500">Rekap gagal dimuat. Coba refresh halaman.</p>
        ) : !rows.length ? (
          <p className="px-5 py-12 text-center text-sm font-bold text-gray-500">Belum ada data absen di bulan ini.</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm font-bold text-ink">
              <thead>
                <tr className="text-left text-xs text-gray-500 border-b-2 border-ink">
                  {['Nama', 'Masuk', 'Jam kerja', 'Telat', 'Pulang cepat', 'Izin', 'Sakit', 'Tidak hadir', 'Lupa pulang'].map((h) => (
                    <th key={h} scope="col" className="px-4 py-3 font-extrabold whitespace-nowrap">{h}</th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y-2 divide-surface-subtle">
                {rows.map((r) => (
                  <tr key={r.id}>
                    <td className="px-4 py-3 min-w-[140px]">
                      <button type="button" onClick={() => setPerson(r)} className="text-left font-extrabold text-brand-600 underline underline-offset-2">{r.name}</button>
                      {!r.is_active && <span className="block text-xs text-gray-500">Nonaktif</span>}
                    </td>
                    <td className="px-4 py-3 whitespace-nowrap">{r.present} hari</td>
                    <td className="px-4 py-3 whitespace-nowrap">{formatMinutes(r.worked_minutes)}</td>
                    <td className="px-4 py-3 whitespace-nowrap">
                      {r.late_count ? <>{r.late_count} kali<span className="block text-xs text-gray-500">total {formatMinutes(r.late_minutes)}</span></> : 0}
                    </td>
                    <td className="px-4 py-3 whitespace-nowrap">{r.early_count ? `${r.early_count} kali` : 0}</td>
                    <td className="px-4 py-3">{r.izin}</td>
                    <td className="px-4 py-3">{r.sakit}</td>
                    <td className={`px-4 py-3 ${r.absent ? 'text-red-600' : ''}`}>{r.absent}</td>
                    <td className={`px-4 py-3 ${r.incomplete ? 'text-amber-700' : ''}`}>{r.incomplete}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
      {rows.some((r) => r.incomplete > 0) && (
        <p className="text-xs font-semibold text-gray-500 mt-3">Hari yang lupa absen pulang belum masuk ke total jam kerja. Klik namanya untuk mengisi jam pulangnya.</p>
      )}

      <AnimatePresence>
        {person && <MonthModal key={person.id} person={person} month={month} onClose={() => setPerson(null)} />}
      </AnimatePresence>
    </div>
  )
}

function MonthModal({ person, month, onClose }: { person: Person; month: string; onClose: () => void }) {
  const [edit, setEdit] = useState<Day | null>(null)
  const { data, isError } = useQuery<{ days: Day[] }>({
    queryKey: ['admin', 'attendance', 'month', person.id, month],
    queryFn: () => api.get(`/admin/attendance/employees/${person.id}/month`, { params: { month } }).then((r) => r.data),
  })

  if (edit) return <RecordModal person={person} date={edit.date} today={format(new Date(), 'yyyy-MM-dd')} row={edit} onClose={() => setEdit(null)} />

  return (
    <Modal title={`${person.name}, ${format(parseISO(`${month}-01`), 'MMMM yyyy', { locale: idLocale })}`} onClose={onClose}>
      {isError ? <p className="text-sm font-bold text-rose-500">Gagal dimuat.</p> : !data ? <div className="h-40 animate-pulse bg-surface-subtle rounded-xl" /> : (
        <ul className="divide-y-2 divide-surface-subtle -my-2">
          {[...data.days].reverse().map((d) => (
            <li key={d.date}>
              <button type="button" onClick={() => setEdit(d)} className="w-full text-left py-3 flex items-center gap-3 hover:bg-surface-subtle">
                <span className="w-24 shrink-0 whitespace-nowrap text-sm font-extrabold text-ink">{format(parseISO(d.date), 'EEE, d MMM', { locale: idLocale })}</span>
                <span className="flex-1 text-sm font-bold text-gray-600 tabular-nums">
                  {d.record?.clock_in ? `${d.record.clock_in} – ${d.record.clock_out ?? '…'}` : ''}
                  {(d.record?.late_minutes ?? 0) > 0 && <span className="block text-xs text-amber-700">Telat {formatMinutes(d.record!.late_minutes)}</span>}
                  {(d.record?.early_minutes ?? 0) > 0 && <span className="block text-xs text-amber-700">Pulang cepat {formatMinutes(d.record!.early_minutes)}</span>}
                </span>
                <StateBadge state={d.state} />
              </button>
            </li>
          ))}
        </ul>
      )}
    </Modal>
  )
}
