import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { addMinutes, differenceInMinutes, format, parseISO, subMinutes } from 'date-fns'
import { id as idLocale } from 'date-fns/locale'
import { motion } from 'framer-motion'
import { Clock, LogIn } from 'lucide-react'
import toast from 'react-hot-toast'
import api from '@/lib/axios'
import type { Booking } from '@/types'

/** Same as Booking::CHECK_IN_EARLY_MINUTES on the server. */
export const CHECK_IN_EARLY_MINUTES = 30

const startsAt = (b: Booking) => parseISO(`${b.slot.date}T${b.slot.start_time}`)

/** When check-in opens for a booking: 30 min before its session, on that day only. */
export const checkInOpensAt = (b: Booking) => subMinutes(startsAt(b), CHECK_IN_EARLY_MINUTES)

/** Same as Booking::endsAt(): end of the sessions, or of the arrival hour for a photobox. */
const endsAt = (b: Booking) =>
  b.studio?.type === 'photobox'
    ? parseISO(`${b.slot.date}T${b.slot.end_time}`)
    : addMinutes(startsAt(b), 30 * Math.max(1, b.sessions ?? 1))

/** Confirms a check-in. Once the session is over, staff must fill in when the customer actually came. */
export default function CheckInModal({ booking, now, onClose }: { booking: Booking; now: Date; onClose: () => void }) {
  const qc = useQueryClient()
  const [arrived, setArrived] = useState('')

  const start  = format(startsAt(booking), 'HH:mm')
  const end    = format(endsAt(booking), 'HH:mm')
  const opens  = format(checkInOpensAt(booking), 'HH:mm')
  const nowHm  = format(now, 'HH:mm')
  const isOver = now > endsAt(booking)
  const late   = differenceInMinutes(now, startsAt(booking))

  const error = !isOver || !arrived ? ''
    : arrived < opens ? `Paling awal jam ${opens} (30 menit sebelum sesi).`
    : arrived > nowHm ? `Jam ${arrived} belum lewat, sekarang baru jam ${nowHm}.`
    : ''
  const canSubmit = !isOver || (arrived !== '' && !error)

  const mutation = useMutation({
    mutationFn: () => api.patch(`/admin/bookings/${booking.id}/check-in`, isOver ? { arrived_at: arrived } : {}),
    onSuccess: (res) => {
      qc.invalidateQueries({ queryKey: ['admin', 'bookings'] })
      toast.success(res.data?.message ?? 'Check-in berhasil.')
      onClose()
    },
    onError: (err: any) => toast.error(err.response?.data?.message ?? 'Gagal check-in.', { duration: 7000 }),
  })

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-ink/40 backdrop-blur-sm">
      <motion.div
        role="dialog" aria-modal="true" aria-labelledby="check-in-title"
        initial={{ opacity: 0, scale: 0.9, y: 16 }}
        animate={{ opacity: 1, scale: 1, y: 0 }}
        exit={{ opacity: 0, scale: 0.9, y: 16 }}
        transition={{ type: 'spring', stiffness: 380, damping: 30 }}
        className="bg-white rounded-3xl border-2 border-ink shadow-cartoon-xl w-full max-w-sm max-h-full overflow-y-auto p-6 text-center"
      >
        <div className={`w-14 h-14 rounded-2xl border-2 border-ink shadow-cartoon-sm flex items-center justify-center mx-auto mb-4 ${isOver ? 'bg-amber-100' : 'bg-brand-50'}`}>
          {isOver
            ? <Clock className="w-7 h-7 text-amber-600" strokeWidth={2.5} />
            : <LogIn className="w-7 h-7 text-brand-600" strokeWidth={2.5} />}
        </div>
        <p id="check-in-title" className="font-extrabold text-ink text-lg mb-4">
          {isOver ? 'Customer datang jam berapa?' : 'Check-in customer ini?'}
        </p>

        <div className="text-left rounded-2xl border-2 border-ink/15 bg-gray-50 px-4 py-3 mb-4">
          <p className="font-extrabold text-ink break-words">{booking.customer_name}</p>
          <p className="text-sm font-bold text-gray-600">{booking.studio?.name}</p>
          <p className="text-sm font-bold text-gray-600">
            {format(startsAt(booking), 'd MMMM yyyy', { locale: idLocale })}, {start} – {end}
          </p>
          <p className="text-xs font-bold text-gray-400 mt-1 break-all">{booking.order_id}</p>
        </div>

        {isOver ? (
          <div className="text-left mb-4">
            <p className="text-sm font-bold text-amber-700 bg-amber-50 border-2 border-amber-300 rounded-xl px-3 py-2 mb-3">
              Sesi sudah selesai jam {end}, sekarang jam {nowHm}.
            </p>
            <label htmlFor="arrived-at" className="block text-sm font-extrabold text-ink mb-1">Jam datang</label>
            <input
              id="arrived-at" type="time" value={arrived} onChange={(e) => setArrived(e.target.value)}
              className="w-full px-3 py-2.5 rounded-xl border-2 border-ink text-base font-bold bg-white"
            />
            <div className="flex flex-wrap gap-2 mt-2">
              {[{ label: `Tepat waktu (${start})`, value: start }, { label: `Baru datang (${nowHm})`, value: nowHm }].map((o) => (
                <button
                  key={o.label} type="button" onClick={() => setArrived(o.value)}
                  className={`text-xs font-extrabold px-2.5 py-1.5 rounded-lg border-2 ${arrived === o.value ? 'border-ink bg-brand-50 text-ink' : 'border-ink/20 text-gray-600 hover:border-ink'}`}
                >
                  {o.label}
                </button>
              ))}
            </div>
            {error && <p role="alert" className="text-xs font-bold text-red-500 mt-2">{error}</p>}
          </div>
        ) : late > 0 && (
          <p className="text-left text-sm font-bold text-amber-700 bg-amber-50 border-2 border-amber-300 rounded-xl px-3 py-2 mb-4">
            Sesi sudah mulai {late} menit yang lalu.
          </p>
        )}

        <p className="text-xs font-semibold text-gray-500 mb-5">
          Booking akan ditandai sudah dipakai dan tidak bisa dipakai lagi.
          {isOver && ' Kalau customer tidak datang, jangan di-check-in.'}
        </p>

        <div className="flex gap-3">
          <button
            onClick={onClose}
            className="flex-1 py-3 rounded-2xl border-2 border-ink text-sm font-extrabold bg-white shadow-cartoon-sm hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-cartoon active:translate-x-0.5 active:translate-y-0.5 active:shadow-none transition-all duration-100"
          >
            Kembali
          </button>
          <button
            onClick={() => mutation.mutate()}
            disabled={!canSubmit || mutation.isPending}
            className="flex-1 py-3 rounded-2xl border-2 border-ink text-sm font-extrabold text-white bg-brand-500 shadow-cartoon hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-cartoon-lg disabled:opacity-50 disabled:pointer-events-none active:translate-x-0.5 active:translate-y-0.5 active:shadow-none transition-all duration-100"
          >
            {mutation.isPending ? 'Memproses…' : 'Check-in'}
          </button>
        </div>
      </motion.div>
    </div>
  )
}
