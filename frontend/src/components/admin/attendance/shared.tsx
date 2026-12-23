import { useEffect, useState, type ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { motion } from 'framer-motion'
import { X } from 'lucide-react'
import api from '@/lib/axios'

export interface Shift { start: string; end: string }

export interface AttendanceRecord {
  id: number
  clock_in: string | null
  clock_out: string | null
  photo_in: boolean
  photo_out: boolean
  late_minutes: number
  /** Minutes clocked out before the shift ended */
  early_minutes: number
  worked_minutes: number | null
  note: string | null
  /** What the staff wrote when clocking out */
  report: string | null
  /** Admin who filled in or corrected this day by hand */
  edited_by: string | null
}

export type DayState = 'done' | 'working' | 'incomplete' | 'izin' | 'sakit' | 'absent' | 'late_missing' | 'waiting' | 'off'

export interface DayRow { state: DayState; shift: Shift | null; record: AttendanceRecord | null }

export interface Person { id: number; name: string; position: string | null }

const STATE: Record<DayState, { label: string; cls: string }> = {
  done:         { label: 'Sudah pulang',       cls: 'bg-green-50 text-green-700 border-green-300' },
  working:      { label: 'Sedang kerja',       cls: 'bg-brand-50 text-brand-600 border-brand-500/40' },
  incomplete:   { label: 'Belum absen pulang', cls: 'bg-amber-50 text-amber-700 border-amber-300' },
  izin:         { label: 'Izin',               cls: 'bg-sky-50 text-sky-700 border-sky-300' },
  sakit:        { label: 'Sakit',              cls: 'bg-sky-50 text-sky-700 border-sky-300' },
  absent:       { label: 'Tidak hadir',        cls: 'bg-red-50 text-red-600 border-red-300' },
  late_missing: { label: 'Belum datang',       cls: 'bg-red-50 text-red-600 border-red-300' },
  waiting:      { label: 'Belum absen',    cls: 'bg-gray-100 text-gray-500 border-gray-200' },
  off:          { label: 'Libur',              cls: 'bg-gray-100 text-gray-500 border-gray-200' },
}

export function StateBadge({ state }: { state: DayState }) {
  const s = STATE[state]
  return <span className={`text-[11px] font-extrabold px-2.5 py-1 rounded-full border-2 whitespace-nowrap ${s.cls}`}>{s.label}</span>
}

/** 490 → "8 jam 10 menit" */
export function formatMinutes(m: number): string {
  const h = Math.floor(m / 60)
  const rest = m % 60
  if (!h) return `${rest} menit`
  return rest ? `${h} jam ${rest} menit` : `${h} jam`
}

export const errorText = (err: any, fallback: string): string => err?.response?.data?.message ?? fallback

export const INPUT = 'w-full px-3 py-2.5 rounded-xl border-2 border-ink text-base font-semibold text-ink bg-white placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-brand-500/30'
export const LABEL = 'block text-sm font-extrabold text-ink mb-1'
export const BTN = 'px-4 py-2.5 rounded-2xl border-2 border-ink text-sm font-extrabold shadow-cartoon-sm disabled:opacity-50 whitespace-nowrap'

export function Modal({ title, onClose, children }: { title: string; onClose: () => void; children: ReactNode }) {
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose() }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [onClose])

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-ink/40 backdrop-blur-sm">
      <motion.div
        role="dialog" aria-modal="true" aria-label={title}
        initial={{ opacity: 0, scale: 0.92, y: 16 }} animate={{ opacity: 1, scale: 1, y: 0 }} exit={{ opacity: 0, scale: 0.92, y: 16 }}
        transition={{ type: 'spring', stiffness: 380, damping: 30 }}
        className="bg-white rounded-3xl border-2 border-ink shadow-cartoon-xl w-full max-w-md max-h-[92vh] overflow-y-auto"
      >
        <div className="flex items-center justify-between gap-3 px-5 py-4 border-b-2 border-ink">
          <p className="font-extrabold text-ink text-lg">{title}</p>
          <button type="button" onClick={onClose} aria-label="Tutup" className="w-9 h-9 shrink-0 rounded-xl border-2 border-ink flex items-center justify-center">
            <X className="w-4 h-4 text-ink" strokeWidth={2.5} />
          </button>
        </div>
        <div className="p-5">{children}</div>
      </motion.div>
    </div>
  )
}

/** A selfie. The API only serves it to a signed-in admin, so it's fetched instead of linked. */
export function Selfie({ recordId, which, className }: { recordId: number; which: 'in' | 'out'; className: string }) {
  const { data: blob, isError } = useQuery<Blob>({
    queryKey: ['admin', 'attendance', 'photo', recordId, which],
    queryFn: () => api.get(`/admin/attendance/records/${recordId}/photo/${which}`, { responseType: 'blob' }).then((r) => r.data),
    staleTime: Infinity,
  })
  const [src, setSrc] = useState<string>()
  useEffect(() => {
    if (!blob) return
    const url = URL.createObjectURL(blob)
    setSrc(url)
    return () => URL.revokeObjectURL(url)
  }, [blob])

  const label = which === 'in' ? 'Selfie masuk' : 'Selfie pulang'
  if (isError) return <div className={`${className} flex items-center justify-center bg-gray-100 text-[10px] font-bold text-gray-500 text-center`}>Gagal dimuat</div>
  return src ? <img src={src} alt={label} className={`${className} object-cover`} /> : <div className={`${className} bg-gray-100 animate-pulse`} />
}
