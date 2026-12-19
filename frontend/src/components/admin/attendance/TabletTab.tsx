import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { format, parseISO } from 'date-fns'
import { id as idLocale } from 'date-fns/locale'
import toast from 'react-hot-toast'
import api from '@/lib/axios'
import { getAttendanceDevice, saveAttendanceDevice } from '@/lib/attendanceDevice'
import { BTN, INPUT, LABEL, errorText } from './shared'

interface Device { id: number; name: string; last_used_at: string | null }

/** Which tablets may open the clock-in page. */
export default function TabletTab() {
  const qc = useQueryClient()
  const [name, setName]         = useState('Tablet studio')
  const [own, setOwn]           = useState(getAttendanceDevice)
  const [removing, setRemoving] = useState<number | null>(null)

  const { data: devices, isError } = useQuery<Device[]>({
    queryKey: ['admin', 'attendance', 'devices'],
    queryFn: () => api.get('/admin/attendance/devices').then((r) => r.data),
  })
  const registered = !!own && !!devices?.some((d) => d.id === own.id)

  const add = useMutation({
    mutationFn: () => api.post('/admin/attendance/devices', { name: name.trim() }).then((r) => r.data),
    onSuccess: (device) => {
      saveAttendanceDevice(device)
      setOwn(device)
      qc.invalidateQueries({ queryKey: ['admin', 'attendance', 'devices'] })
      toast.success('Perangkat ini sudah bisa dipakai untuk absen.')
    },
    onError: (err) => toast.error(errorText(err, 'Gagal mendaftarkan perangkat.')),
  })
  const remove = useMutation({
    mutationFn: (id: number) => api.delete(`/admin/attendance/devices/${id}`),
    onSuccess: (r, id) => {
      if (own?.id === id) { saveAttendanceDevice(null); setOwn(null) }
      setRemoving(null)
      qc.invalidateQueries({ queryKey: ['admin', 'attendance', 'devices'] })
      toast.success(r.data.message, { duration: 6000 })
    },
    onError: (err) => toast.error(errorText(err, 'Gagal menghapus.')),
  })

  return (
    <div className="space-y-6 max-w-2xl">
      <section className="bg-white rounded-3xl border-2 border-ink shadow-cartoon p-5">
        <h2 className="text-lg font-extrabold text-ink mb-1">Perangkat yang sedang kamu pakai</h2>
        {registered ? (
          <>
            <p className="text-sm font-semibold text-gray-600 mb-4">
              Sudah terdaftar. Kalau tablet ini dipegang staff, logout dulu dari admin. Halaman absen tetap bisa dipakai tanpa login.
            </p>
            <a href="/absen" target="_blank" rel="noreferrer" className={`${BTN} inline-block bg-brand-500 text-white`}>Buka halaman absen</a>
          </>
        ) : (
          <>
            <p className="text-sm font-semibold text-gray-600 mb-4">Absen hanya bisa dari perangkat yang terdaftar. Buka halaman ini di tablet studio, lalu daftarkan di sini.</p>
            <form onSubmit={(e) => { e.preventDefault(); add.mutate() }} className="flex flex-wrap items-end gap-3">
              <div className="flex-1 min-w-[200px]">
                <label htmlFor="device-name" className={LABEL}>Nama perangkat</label>
                <input id="device-name" required maxLength={60} value={name} onChange={(e) => setName(e.target.value)} className={INPUT} />
              </div>
              <button type="submit" disabled={add.isPending || !devices} className={`${BTN} py-3 bg-brand-500 text-white`}>Daftarkan perangkat ini</button>
            </form>
          </>
        )}
      </section>

      <section>
        <h2 className="text-lg font-extrabold text-ink mb-3">Perangkat terdaftar</h2>
        <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon overflow-hidden">
          {isError ? <p className="px-5 py-8 text-center text-sm font-bold text-rose-500">Gagal dimuat. Coba refresh halaman.</p>
            : !devices ? <div className="h-20 animate-pulse bg-surface-subtle" />
            : !devices.length ? <p className="px-5 py-8 text-center text-sm font-bold text-gray-500">Belum ada perangkat.</p> : (
            <ul className="divide-y-2 divide-surface-subtle">
              {devices.map((d) => (
                <li key={d.id} className="px-5 py-4 flex flex-wrap items-center gap-3">
                  <div className="flex-1 min-w-[160px]">
                    <p className="text-base font-extrabold text-ink">{d.name}{own?.id === d.id && ' (perangkat ini)'}</p>
                    <p className="text-sm font-semibold text-gray-500">
                      {d.last_used_at ? `Terakhir dipakai ${format(parseISO(d.last_used_at), 'd MMM yyyy, HH:mm', { locale: idLocale })}` : 'Belum pernah dipakai'}
                    </p>
                  </div>
                  <button
                    type="button" disabled={remove.isPending} onClick={() => (removing === d.id ? remove.mutate(d.id) : setRemoving(d.id))}
                    className={`${BTN} ${removing === d.id ? 'bg-rose-500 text-white' : 'bg-white text-red-600'}`}
                  >{removing === d.id ? 'Ya, hapus' : 'Hapus'}</button>
                </li>
              ))}
            </ul>
          )}
        </div>
      </section>
    </div>
  )
}
