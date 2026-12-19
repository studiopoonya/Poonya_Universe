import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { format, parseISO } from 'date-fns'
import { id as idLocale } from 'date-fns/locale'
import toast from 'react-hot-toast'
import api from '@/lib/axios'
import { BTN, INPUT, LABEL, Modal, Selfie, errorText, formatMinutes, type DayRow, type Person } from './shared'

type Status = 'present' | 'izin' | 'sakit' | 'absent'

const STATUSES: { value: Status; label: string }[] = [
  { value: 'present', label: 'Masuk' },
  { value: 'izin', label: 'Izin' },
  { value: 'sakit', label: 'Sakit' },
  { value: 'absent', label: 'Tidak hadir' },
]

/** One person on one day: selfies, and the form to fill in or correct it. */
export default function RecordModal({ person, date, today, row, onClose }: { person: Person; date: string; today: string; row: DayRow; onClose: () => void }) {
  const qc = useQueryClient()
  const r  = row.record
  const isFuture = date > today // only leave can be noted ahead
  const [status, setStatus]     = useState<Status>(
    row.state === 'izin' || row.state === 'sakit' || row.state === 'absent' ? row.state : isFuture ? 'izin' : 'present')
  const [clockIn, setClockIn]   = useState(r?.clock_in ?? '')
  const [clockOut, setClockOut] = useState(r?.clock_out ?? '')
  const [note, setNote]         = useState(r?.note ?? '')

  const save = useMutation({
    mutationFn: () => api.put(`/admin/attendance/employees/${person.id}/record`, {
      date, status, note: note.trim() || null,
      clock_in: status === 'present' ? clockIn : null,
      clock_out: status === 'present' ? clockOut || null : null,
    }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin', 'attendance'] })
      toast.success('Absen disimpan.')
      onClose()
    },
    onError: (err) => toast.error(errorText(err, 'Gagal menyimpan.')),
  })

  return (
    <Modal title={person.name} onClose={onClose}>
      <p className="text-sm font-bold text-gray-600">
        {format(parseISO(date), 'EEEE, d MMMM yyyy', { locale: idLocale })}
        {row.shift ? `, jadwal ${row.shift.start} – ${row.shift.end}` : ', tidak ada jadwal'}
      </p>
      {r && (r.late_minutes > 0 || r.worked_minutes !== null) && (
        <p className="text-sm font-bold text-gray-600">
          {[r.worked_minutes !== null && `Kerja ${formatMinutes(r.worked_minutes)}`, r.late_minutes > 0 && `telat ${formatMinutes(r.late_minutes)}`].filter(Boolean).join(', ')}
        </p>
      )}
      {r?.edited_by && <p className="text-xs font-bold text-gray-500 mt-1">Terakhir dikoreksi oleh {r.edited_by}</p>}

      {r && (r.photo_in || r.photo_out) && (
        <div className="grid grid-cols-2 gap-3 mt-4">
          {(['in', 'out'] as const).map((w) => (w === 'in' ? r.photo_in : r.photo_out) && (
            <figure key={w}>
              <Selfie recordId={r.id} which={w} className="w-full aspect-[4/3] rounded-xl border-2 border-ink" />
              <figcaption className="text-xs font-bold text-gray-600 mt-1">{w === 'in' ? `Masuk ${r.clock_in ?? ''}` : `Pulang ${r.clock_out ?? ''}`}</figcaption>
            </figure>
          ))}
        </div>
      )}

      <form onSubmit={(e) => { e.preventDefault(); save.mutate() }} className="mt-5 space-y-4">
        <div className="grid grid-cols-2 gap-2">
          {STATUSES.filter((s) => !isFuture || s.value === 'izin' || s.value === 'sakit').map((s) => (
            <button
              key={s.value} type="button" aria-pressed={status === s.value} onClick={() => setStatus(s.value)}
              className={`py-2.5 rounded-xl border-2 text-sm font-extrabold ${status === s.value ? 'border-ink bg-brand-500 text-white' : 'border-ink/20 text-gray-600'}`}
            >{s.label}</button>
          ))}
        </div>

        {status === 'present' && (
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label htmlFor="rec-in" className={LABEL}>Jam masuk</label>
              <input id="rec-in" type="time" required value={clockIn} onChange={(e) => setClockIn(e.target.value)} className={INPUT} />
            </div>
            <div>
              <label htmlFor="rec-out" className={LABEL}>Jam pulang</label>
              <input id="rec-out" type="time" value={clockOut} onChange={(e) => setClockOut(e.target.value)} className={INPUT} />
            </div>
          </div>
        )}

        <div>
          <label htmlFor="rec-note" className={LABEL}>Catatan</label>
          <input id="rec-note" value={note} maxLength={255} onChange={(e) => setNote(e.target.value)} placeholder="Misalnya: lupa absen pulang" className={INPUT} />
        </div>

        <button type="submit" disabled={save.isPending} className={`${BTN} w-full py-3 bg-brand-500 text-white`}>
          {save.isPending ? 'Menyimpan…' : 'Simpan koreksi'}
        </button>
      </form>
    </Modal>
  )
}
