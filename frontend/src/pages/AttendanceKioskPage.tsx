import { useCallback, useEffect, useRef, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { format } from 'date-fns'
import { id as idLocale } from 'date-fns/locale'
import { ArrowLeft, Camera, CheckCircle, Delete } from 'lucide-react'
import api from '@/lib/axios'
import { getAttendanceDevice } from '@/lib/attendanceDevice'

interface KioskEmployee {
  id: number
  name: string
  position: string | null
  state: 'none' | 'working' | 'done' | 'izin' | 'sakit'
  clock_in: string | null
  clock_out: string | null
  shift: { start: string; end: string } | null
}

interface Result { action: 'in' | 'out'; name: string; time: string; late_minutes: number; worked_minutes: number | null }

const minutesText = (m: number) => (m >= 60 ? `${Math.floor(m / 60)} jam ${m % 60 ? `${m % 60} menit` : ''}`.trim() : `${m} menit`)

const greeting = (h: number) => (h < 4 ? 'Selamat malam' : h < 11 ? 'Selamat pagi' : h < 15 ? 'Selamat siang' : h < 18 ? 'Selamat sore' : 'Selamat malam')

/** Signed in to the admin panel in this browser with a staff account */
const isStaffAccount = (): boolean => {
  try { return !!localStorage.getItem('token') && JSON.parse(localStorage.getItem('user') || 'null')?.role === 'staff' } catch { return false }
}

const deviceHeaders = () => ({ 'X-Attendance-Device': getAttendanceDevice()?.token ?? '' })

/** Clock-in page for the studio tablet: pick a name, enter the PIN, the camera takes a selfie. */
export default function AttendanceKioskPage() {
  const qc = useQueryClient()
  const [picked, setPicked] = useState<KioskEmployee | null>(null)
  const [result, setResult] = useState<Result | null>(null)
  const [offset, setOffset] = useState(0) // server clock minus tablet clock
  const [now, setNow]       = useState(() => Date.now())

  const { data, error, isLoading, refetch } = useQuery<{ now: string; me: { name: string; employee_id: number | null } | null; employees: KioskEmployee[] }, any>({
    queryKey: ['attendance-kiosk'],
    queryFn: async () => {
      const r = await api.get('/attendance/kiosk', { headers: deviceHeaders() })
      setOffset(Date.parse(r.data.now) - Date.now())
      return r.data
    },
    enabled: !!getAttendanceDevice(),
    refetchInterval: 60_000,
    retry: (n, err) => err.response?.status !== 403 && n < 2,
  })

  useEffect(() => {
    const t = setInterval(() => setNow(Date.now()), 1000)
    return () => clearInterval(t)
  }, [])
  // Signed-in staff start on their own name, once; "Ganti nama" still leads to everyone
  const opened = useRef(false)
  useEffect(() => {
    if (!data || opened.current) return
    opened.current = true
    const me = data.employees.find((e) => e.id === data.me?.employee_id)
    if (me && (me.state === 'none' || me.state === 'working')) setPicked(me)
  }, [data])
  useEffect(() => {
    if (!result) return
    const t = setTimeout(() => setResult(null), 5000)
    return () => clearTimeout(t)
  }, [result])

  const time = new Date(now + offset)
  const back = useCallback(() => setPicked(null), [])

  let body
  let showsClock = false // the name list has its own big clock
  if (!getAttendanceDevice() || error?.response?.status === 403) {
    body = (
      <Message title="Perangkat ini belum didaftarkan">
        {isStaffAccount()
          ? 'Absen hanya bisa dari perangkat studio yang didaftarkan. Minta admin login di browser ini dan mendaftarkannya. Cukup sekali.'
          : 'Supaya staff hanya bisa absen di studio, admin perlu mendaftarkan perangkat ini dulu. Cukup sekali.'}
        {!isStaffAccount() && <a href="/admin/attendance?tab=tablet" className="mt-5 block px-5 py-3 rounded-2xl border-2 border-ink bg-brand-500 text-white font-extrabold shadow-cartoon-sm">Daftarkan perangkat ini</a>}
      </Message>
    )
  } else if (result) {
    body = (
      <div className="max-w-md mx-auto mt-10 bg-white rounded-3xl border-2 border-ink shadow-cartoon-xl p-8 text-center" role="status">
        <CheckCircle className="w-16 h-16 text-green-500 mx-auto mb-4" strokeWidth={2.5} />
        <p className="text-2xl font-extrabold text-ink">{result.name}, absen {result.action === 'in' ? 'masuk' : 'pulang'} tercatat</p>
        <p className="text-5xl font-extrabold text-ink tabular-nums my-4">{result.time}</p>
        {result.late_minutes > 0 && <p className="text-base font-bold text-amber-700">Telat {minutesText(result.late_minutes)}</p>}
        {result.worked_minutes !== null && <p className="text-base font-bold text-gray-600">Kerja {minutesText(result.worked_minutes)}</p>}
        <button type="button" onClick={() => setResult(null)} className="mt-6 w-full py-3 rounded-2xl border-2 border-ink bg-white font-extrabold text-ink shadow-cartoon-sm">Selesai</button>
      </div>
    )
  } else if (picked) {
    body = (
      <ClockForm
        key={picked.id} employee={picked} nowHm={format(time, 'HH:mm')} onBack={back}
        onDone={(r) => { setPicked(null); setResult(r); qc.invalidateQueries({ queryKey: ['attendance-kiosk'] }) }}
      />
    )
  } else if (isLoading) {
    body = <div className="h-40 rounded-3xl bg-white/60 animate-pulse" />
  } else if (!data) {
    body = (
      <Message title="Tidak bisa terhubung ke server">
        Cek koneksi internet tablet ini.
        <button type="button" onClick={() => refetch()} className="mt-5 block w-full px-5 py-3 rounded-2xl border-2 border-ink bg-brand-500 text-white font-extrabold shadow-cartoon-sm">Coba lagi</button>
      </Message>
    )
  } else if (!data.employees.length) {
    body = <Message title="Belum ada staff">Admin bisa menambahkannya di menu Absen Staff, tab Staff.</Message>
  } else {
    showsClock = true
    body = (
      <>
        <section className="bg-brand-500 text-white rounded-3xl border-2 border-ink shadow-cartoon-xl px-6 py-7 sm:px-10 sm:py-9 flex flex-col sm:flex-row sm:items-center justify-between gap-5">
          <div>
            <h1 className="text-3xl sm:text-4xl font-extrabold">{greeting(time.getHours())}!</h1>
            <p className="text-lg font-bold mt-1">Pilih namamu untuk absen.</p>
          </div>
          <div className="sm:text-right">
            <p className="text-6xl sm:text-7xl font-extrabold tabular-nums leading-none">{format(time, 'HH:mm')}</p>
            <p className="text-base font-bold mt-2">{format(time, 'EEEE, d MMMM yyyy', { locale: idLocale })}</p>
          </div>
        </section>
        {data.me && !data.me.employee_id && (
          <p className="mt-6 text-base font-bold text-amber-700 bg-amber-50 border-2 border-amber-300 rounded-2xl px-4 py-3">
            Akun {data.me.name} belum ikut absen. Minta admin mengaturnya di menu Akun.
          </p>
        )}
        <ul className={`grid gap-5 mt-8 ${data.employees.length > 1 ? 'md:grid-cols-2' : ''}`}>
          {data.employees.map((e) => {
            const open = e.state === 'none' || e.state === 'working'
            return (
              <li key={e.id}>
                <button
                  type="button" disabled={!open} onClick={() => setPicked(e)}
                  className={`w-full h-full min-h-[112px] text-left p-5 rounded-3xl border-2 flex items-center gap-4 transition-all ${open ? 'border-ink bg-white shadow-cartoon hover:-translate-y-0.5 active:translate-y-0.5 active:shadow-none' : 'border-ink/20 bg-white/60'}`}
                >
                  <span aria-hidden="true" className={`w-16 h-16 shrink-0 rounded-2xl border-2 flex items-center justify-center text-2xl font-extrabold ${
                    e.state === 'working' ? 'border-ink bg-green-100 text-green-700' : open ? 'border-ink bg-brand-50 text-brand-600' : 'border-ink/20 bg-gray-100 text-gray-500'}`}>
                    {e.name.trim().charAt(0).toUpperCase()}
                  </span>
                  <span className="flex-1 min-w-0">
                    <span className="block text-xl font-extrabold text-ink leading-tight [overflow-wrap:anywhere]">{e.name}</span>
                    <span className={`block text-sm font-bold mt-1 ${e.state === 'working' ? 'text-green-700' : 'text-gray-600'}`}>
                      {e.state === 'none' && (e.shift ? `Jadwal ${e.shift.start} – ${e.shift.end}` : 'Belum absen')}
                      {e.state === 'working' && `Masuk jam ${e.clock_in}`}
                      {e.state === 'done' && `${e.clock_in} – ${e.clock_out}`}
                      {e.state === 'izin' && 'Izin hari ini'}
                      {e.state === 'sakit' && 'Sakit hari ini'}
                    </span>
                  </span>
                  {open ? (
                    <span className={`shrink-0 px-4 py-2.5 rounded-2xl border-2 border-ink text-sm font-extrabold text-white ${e.state === 'working' ? 'bg-ink' : 'bg-brand-500'}`}>
                      {e.state === 'working' ? 'Pulang' : 'Masuk'}
                    </span>
                  ) : e.state === 'done' && (
                    <span className="shrink-0 flex items-center gap-1.5 text-sm font-extrabold text-green-700"><CheckCircle className="w-5 h-5" strokeWidth={2.5} /> Selesai</span>
                  )}
                </button>
              </li>
            )
          })}
        </ul>
      </>
    )
  }

  return (
    <div className="min-h-screen bg-surface-muted">
      <header className="bg-white border-b-3 border-ink px-5 py-4 flex items-center justify-between gap-4">
        <div className="flex items-center gap-3">
          <span className="w-12 h-12 shrink-0 rounded-2xl bg-brand-500 border-2 border-ink shadow-cartoon-sm flex items-center justify-center">
            <Camera className="w-6 h-6 text-white" strokeWidth={2.5} />
          </span>
          <p>
            <span className="block text-sm font-extrabold text-brand-600 leading-tight">Poonya Studio</span>
            <span className="block text-lg font-extrabold text-ink leading-tight">Absen Staff</span>
          </p>
        </div>
        {!showsClock && <p className="text-right">
          <span className="block text-2xl font-extrabold text-ink tabular-nums leading-none">{format(time, 'HH:mm')}</span>
          <span className="block text-sm font-bold text-gray-600 mt-1">{format(time, 'EEEE, d MMMM', { locale: idLocale })}</span>
        </p>}
      </header>
      <main className="max-w-5xl mx-auto px-5 py-6 sm:py-10">{body}</main>
    </div>
  )
}

function Message({ title, children }: { title: string; children: React.ReactNode }) {
  return (
    <div className="max-w-md mx-auto mt-10 bg-white rounded-3xl border-2 border-ink shadow-cartoon p-8 text-center">
      <p className="text-xl font-extrabold text-ink mb-2">{title}</p>
      <div className="text-base font-semibold text-gray-600">{children}</div>
    </div>
  )
}

const IDLE_MS = 60_000
const IDLE_WRITING_MS = 5 * 60_000 // someone writing the story may stop to think
const REPORT_MIN = 3
const REPORT_MAX = 1000

function ClockForm({ employee, nowHm, onBack, onDone }: { employee: KioskEmployee; nowHm: string; onBack: () => void; onDone: (r: Result) => void }) {
  const action = employee.state === 'working' ? 'out' : 'in'
  const video  = useRef<HTMLVideoElement>(null)
  const [camera, setCamera]   = useState<'starting' | 'ready' | 'failed'>('starting')
  const [pin, setPin]         = useState('')
  const [error, setError]     = useState('')
  const [sending, setSending] = useState(false)
  const [early, setEarly]     = useState(false) // asked once: leaving before the shift ends
  const [report, setReport]   = useState('')    // clock-out only: how the day went

  useEffect(() => {
    let stream: MediaStream | undefined
    let gone = false
    // mediaDevices is missing on http:// pages
    Promise.resolve()
      .then(() => navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } } }))
      .then((s) => {
        stream = s
        if (gone || !video.current) { s.getTracks().forEach((t) => t.stop()); return }
        video.current.srcObject = s
      })
      .catch(() => { if (!gone) setCamera('failed') })
    return () => { gone = true; stream?.getTracks().forEach((t) => t.stop()) }
  }, [])

  // Nobody touches the screen: back to the names, so the next person doesn't clock in for this one
  useEffect(() => {
    if (sending) return
    const t = setTimeout(onBack, report.trim() ? IDLE_WRITING_MS : IDLE_MS)
    return () => clearTimeout(t)
  }, [pin, sending, error, early, report, onBack])

  const takePhoto = () => new Promise<Blob | null>((resolve) => {
    const v = video.current
    if (!v?.videoWidth) return resolve(null)
    const scale  = Math.min(1, 640 / Math.max(v.videoWidth, v.videoHeight))
    const canvas = document.createElement('canvas')
    canvas.width  = Math.round(v.videoWidth * scale)
    canvas.height = Math.round(v.videoHeight * scale)
    canvas.getContext('2d')!.drawImage(v, 0, 0, canvas.width, canvas.height)
    canvas.toBlob(resolve, 'image/jpeg', 0.8)
  })

  const shift = employee.shift
  const isEarly = action === 'out' && !!shift && shift.end > shift.start && nowHm < shift.end
    && nowHm >= (employee.clock_in ?? '') // past midnight it's not early

  const submit = async () => {
    if (isEarly && !early) { setEarly(true); return }
    setSending(true)
    setError('')
    try {
      const photo = await takePhoto()
      if (!photo) { setError('Selfie gagal diambil. Coba lagi.'); return }
      const body = new FormData()
      body.append('employee_id', String(employee.id))
      body.append('pin', pin)
      body.append('action', action)
      body.append('photo', photo, 'selfie.jpg')
      if (action === 'out') body.append('report', report.trim())
      const r = await api.post('/attendance/clock', body, { headers: { 'Content-Type': 'multipart/form-data', ...deviceHeaders() } })
      onDone(r.data)
    } catch (err: any) {
      setPin('')
      setError(err.response?.data?.message ?? 'Tidak bisa terhubung ke server. Absen belum tercatat, coba lagi.')
    } finally {
      setSending(false)
    }
  }

  const key = 'h-14 rounded-2xl border-2 border-ink bg-white text-xl font-extrabold text-ink shadow-cartoon-sm active:translate-x-0.5 active:translate-y-0.5 active:shadow-none disabled:opacity-50 flex items-center justify-center'
  const press = (d: string) => { setError(''); setPin((p) => (p.length < 6 ? p + d : p)) }
  const erase = () => setPin((p) => p.slice(0, -1))
  const ready = pin.length >= 4 && camera === 'ready' && !sending && (action === 'in' || report.trim().length >= REPORT_MIN)

  // A real keyboard works too
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (sending || e.ctrlKey || e.metaKey || e.altKey) return
      // Typing the story: Enter (or Esc) finishes it, so the next digits go to the PIN; Shift+Enter is a new line
      if (e.target instanceof HTMLTextAreaElement) {
        if (e.key === 'Escape' || (e.key === 'Enter' && !e.shiftKey)) { e.preventDefault(); e.target.blur() }
        return
      }
      if (/^[0-9]$/.test(e.key)) { if (!e.repeat) press(e.key) }
      else if (e.key === 'Backspace') { e.preventDefault(); erase() }
      else if (e.key === 'Escape') onBack()
      // With a button focused, Enter already presses that button
      else if (e.key === 'Enter' && !e.repeat && ready && !(document.activeElement instanceof HTMLButtonElement)) submit()
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  })

  return (
    <div>
      <button type="button" onClick={onBack} disabled={sending} className="flex items-center gap-2 py-2 mb-3 text-base font-extrabold text-ink">
        <ArrowLeft className="w-5 h-5" strokeWidth={2.5} /> Ganti nama
      </button>
      <div className="grid gap-6 md:grid-cols-2 items-start">
        <div className="relative rounded-3xl border-2 border-ink shadow-cartoon overflow-hidden bg-ink aspect-[4/3]">
          <video ref={video} autoPlay playsInline muted onLoadedData={() => setCamera('ready')} className="w-full h-full object-cover -scale-x-100" />
          {camera !== 'ready' && (
            <p className="absolute inset-0 flex items-center justify-center p-6 text-center text-base font-bold text-white">
              {camera === 'starting' ? 'Menyalakan kamera…' : 'Kamera tidak bisa dibuka. Izinkan akses kamera untuk situs ini di pengaturan browser, lalu refresh halaman.'}
            </p>
          )}
        </div>

        <div className="max-w-sm w-full mx-auto">
          <h1 className="text-2xl font-extrabold text-ink [overflow-wrap:anywhere]">{employee.name}</h1>
          <p className="text-base font-bold text-gray-600 mb-4">{action === 'in' ? 'Absen masuk. Lihat ke kamera, lalu isi PIN.' : `Absen pulang. Tadi masuk jam ${employee.clock_in}.`}</p>

          {action === 'out' && (
            <div className="mb-4">
              <label htmlFor="clock-report" className="block text-base font-extrabold text-ink mb-1">Ceritakan hari ini. Apakah ada kendala?</label>
              <textarea
                id="clock-report" rows={3} maxLength={REPORT_MAX} disabled={sending} value={report}
                onChange={(e) => { setError(''); setReport(e.target.value) }}
                placeholder="Misalnya: ramai, printer sempat macet, stok kertas tinggal sedikit"
                className="w-full rounded-2xl border-2 border-ink bg-white px-4 py-3 text-base font-semibold text-ink placeholder:text-gray-400 focus:outline-none focus:ring-4 focus:ring-brand-500/30 resize-none"
              />
              <p className="text-sm font-bold text-gray-500 mt-1">Wajib diisi. Selesai menulis, tekan Enter, lalu isi PIN.</p>
            </div>
          )}

          <div aria-label={`PIN, ${pin.length} angka terisi`} className="h-14 rounded-2xl border-2 border-ink bg-white flex items-center justify-center gap-3 mb-3">
            {pin ? [...pin].map((_, i) => <span key={i} className="w-3.5 h-3.5 rounded-full bg-ink" />) : <span className="text-base font-bold text-gray-500">PIN</span>}
          </div>
          {/* Taps leave the focus alone, so Enter submits instead of repeating the last digit */}
          <div className="grid grid-cols-3 gap-2.5" onMouseDown={(e) => e.preventDefault()}>
            {['1', '2', '3', '4', '5', '6', '7', '8', '9'].map((d) => <button key={d} type="button" disabled={sending} onClick={() => press(d)} className={key}>{d}</button>)}
            <span />
            <button type="button" disabled={sending} onClick={() => press('0')} className={key}>0</button>
            <button type="button" disabled={sending} onClick={erase} aria-label="Hapus satu angka" className={key}><Delete className="w-6 h-6" strokeWidth={2.5} /></button>
          </div>

          {error && <p role="alert" className="text-base font-bold text-red-600 mt-4">{error}</p>}
          {early && <p role="alert" className="text-base font-bold text-amber-700 mt-4">Jam pulangmu {shift!.end}, sekarang baru {nowHm}. Kalau lanjut, kamu tercatat pulang cepat.</p>}
          <button
            type="button" onClick={submit} disabled={!ready}
            className="mt-4 w-full py-4 rounded-2xl border-2 border-ink bg-brand-500 text-lg font-extrabold text-white shadow-cartoon disabled:opacity-50"
          >{sending ? 'Menyimpan…' : action === 'in' ? 'Absen masuk' : early ? 'Ya, absen pulang' : 'Absen pulang'}</button>
        </div>
      </div>
    </div>
  )
}
