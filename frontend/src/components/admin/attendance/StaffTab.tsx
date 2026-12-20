import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AnimatePresence } from 'framer-motion'
import { Plus } from 'lucide-react'
import toast from 'react-hot-toast'
import api from '@/lib/axios'
import ScheduleFields, { DAYS, type Schedule } from './ScheduleFields'
import { BTN, INPUT, LABEL, Modal, errorText, type Person } from './shared'

interface Employee extends Person {
  is_active: boolean
  schedule: Schedule | null
  /** Login account, linked in the Akun menu */
  user: { name: string; email: string } | null
}

/** "Senin, Selasa 10:00 – 18:00; Sabtu 09:00 – 21:00" */
function scheduleText(schedule: Schedule | null): string {
  const groups = new Map<string, string[]>()
  DAYS.forEach((name, i) => {
    const s = schedule?.[i + 1]
    if (!s) return
    const key = `${s.start} – ${s.end}`
    groups.set(key, [...(groups.get(key) ?? []), name])
  })
  if (!groups.size) return 'Belum ada jadwal, jadi tidak dihitung telat atau tidak hadir'
  return [...groups].map(([hours, names]) => `${names.length === 7 ? 'Setiap hari' : names.join(', ')} ${hours}`).join('; ')
}

export default function StaffTab() {
  const [form, setForm] = useState<Employee | 'new' | null>(null)
  const { data, isLoading, isError } = useQuery<{ tolerance: number; employees: Employee[] }>({
    queryKey: ['admin', 'attendance', 'employees'],
    queryFn: () => api.get('/admin/attendance/employees').then((r) => r.data),
  })

  return (
    <div>
      <div className="flex flex-wrap items-end justify-between gap-3 mb-4">
        {data && <Tolerance key={data.tolerance} value={data.tolerance} />}
        <button type="button" onClick={() => setForm('new')} className={`${BTN} bg-brand-500 text-white flex items-center gap-1.5`}>
          <Plus className="w-4 h-4" strokeWidth={2.5} /> Tambah staff
        </button>
      </div>

      <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon overflow-hidden">
        {isLoading ? <div className="h-40 animate-pulse bg-surface-subtle" /> : isError ? (
          <p className="px-5 py-12 text-center text-sm font-bold text-rose-500">Daftar staff gagal dimuat. Coba refresh halaman.</p>
        ) : !data?.employees.length ? (
          <p className="px-5 py-12 text-center text-sm font-bold text-gray-500">Belum ada staff.</p>
        ) : (
          <ul className="divide-y-2 divide-surface-subtle">
            {data.employees.map((e) => (
              <li key={e.id} className="px-4 sm:px-5 py-4 flex items-center gap-4">
                <div className={`flex-1 min-w-0 ${e.is_active ? '' : 'opacity-60'}`}>
                  <p className="text-base font-extrabold text-ink [overflow-wrap:anywhere]">{e.name}{!e.is_active && ' (nonaktif)'}</p>
                  {e.position && <p className="text-sm font-bold text-gray-600">{e.position}</p>}
                  <p className="text-sm font-semibold text-gray-500">{scheduleText(e.schedule)}</p>
                  {e.user && <p className="text-sm font-semibold text-gray-500 [overflow-wrap:anywhere]">Akun login: {e.user.email}</p>}
                </div>
                <button type="button" onClick={() => setForm(e)} className={`${BTN} bg-white text-ink`}>Edit</button>
              </li>
            ))}
          </ul>
        )}
      </div>

      <AnimatePresence>
        {form && <StaffModal key="staff" employee={form === 'new' ? null : form} onClose={() => setForm(null)} />}
      </AnimatePresence>
    </div>
  )
}

function Tolerance({ value }: { value: number }) {
  const qc = useQueryClient()
  const [minutes, setMinutes] = useState(String(value))
  const save = useMutation({
    mutationFn: () => api.put('/admin/attendance/tolerance', { tolerance: Number(minutes) }),
    onSuccess: (r) => { qc.invalidateQueries({ queryKey: ['admin', 'attendance'] }); toast.success(r.data.message) },
    onError: (err) => toast.error(errorText(err, 'Gagal menyimpan.')),
  })

  return (
    <form onSubmit={(e) => { e.preventDefault(); save.mutate() }} className="flex items-end gap-2">
      <div>
        <label htmlFor="tolerance" className={LABEL}>Toleransi telat (menit)</label>
        <input id="tolerance" type="number" min={0} max={120} required value={minutes} onChange={(e) => setMinutes(e.target.value)} className={`${INPUT} !w-32`} />
      </div>
      {minutes !== String(value) && <button type="submit" disabled={save.isPending} className={`${BTN} bg-white text-ink`}>Simpan</button>}
    </form>
  )
}

function StaffModal({ employee, onClose }: { employee: Employee | null; onClose: () => void }) {
  const qc = useQueryClient()
  const [name, setName]         = useState(employee?.name ?? '')
  const [position, setPosition] = useState(employee?.position ?? '')
  const [pin, setPin]           = useState('')
  const [active, setActive]     = useState(employee?.is_active ?? true)
  const [schedule, setSchedule] = useState<Schedule>(() => ({ ...(employee?.schedule ?? {}) }))
  const [confirmDelete, setConfirmDelete] = useState(false)

  const done = (message: string) => {
    qc.invalidateQueries({ queryKey: ['admin', 'attendance'] })
    toast.success(message)
    onClose()
  }
  const save = useMutation({
    mutationFn: () => {
      const body = { name: name.trim(), position: position.trim() || null, pin: pin || null, is_active: active, schedule }
      return employee ? api.put(`/admin/attendance/employees/${employee.id}`, body) : api.post('/admin/attendance/employees', body)
    },
    onSuccess: () => done(employee ? 'Data staff disimpan.' : 'Staff ditambahkan.'),
    onError: (err) => toast.error(errorText(err, 'Gagal menyimpan.')),
  })
  const remove = useMutation({
    mutationFn: () => api.delete(`/admin/attendance/employees/${employee!.id}`),
    onSuccess: () => done('Staff dihapus.'),
    onError: (err) => { setConfirmDelete(false); toast.error(errorText(err, 'Gagal menghapus.'), { duration: 6000 }) },
  })

  return (
    <Modal title={employee ? 'Edit staff' : 'Tambah staff'} onClose={onClose}>
      <form onSubmit={(e) => { e.preventDefault(); save.mutate() }} className="space-y-4">
        <div>
          <label htmlFor="staff-name" className={LABEL}>Nama</label>
          <input id="staff-name" required maxLength={100} value={name} onChange={(e) => setName(e.target.value)} className={INPUT} />
        </div>
        <div>
          <label htmlFor="staff-position" className={LABEL}>Jabatan (boleh kosong)</label>
          <input id="staff-position" maxLength={100} value={position} onChange={(e) => setPosition(e.target.value)} className={INPUT} />
        </div>
        <div>
          <label htmlFor="staff-pin" className={LABEL}>{employee ? 'PIN baru (kosongkan kalau tidak diganti)' : 'PIN (4 sampai 6 angka)'}</label>
          <input
            id="staff-pin" required={!employee} inputMode="numeric" autoComplete="off" pattern="\d{4,6}" title="4 sampai 6 angka" maxLength={6}
            value={pin} onChange={(e) => setPin(e.target.value.replace(/\D/g, ''))} className={INPUT}
          />
        </div>

        <ScheduleFields schedule={schedule} onChange={setSchedule} />

        {employee && (
          <label className="flex items-center gap-2 text-sm font-bold text-ink">
            <input type="checkbox" checked={active} onChange={(e) => setActive(e.target.checked)} className="w-5 h-5 accent-brand-500" />
            Masih aktif (namanya muncul di tablet)
          </label>
        )}

        <button type="submit" disabled={save.isPending} className={`${BTN} w-full py-3 bg-brand-500 text-white`}>{save.isPending ? 'Menyimpan…' : 'Simpan'}</button>
        {employee && (
          <button
            type="button" disabled={remove.isPending} onClick={() => (confirmDelete ? remove.mutate() : setConfirmDelete(true))}
            className="w-full py-2 text-sm font-extrabold text-red-600"
          >{confirmDelete ? `Klik lagi untuk menghapus ${employee.name}` : 'Hapus staff'}</button>
        )}
      </form>
    </Modal>
  )
}
