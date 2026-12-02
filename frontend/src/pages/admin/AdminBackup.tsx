import { useEffect, useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { format, parseISO } from 'date-fns'
import { id as idLocale } from 'date-fns/locale'
import { DatabaseBackup, Download, HeartPulse, Mail, RefreshCw } from 'lucide-react'
import toast from 'react-hot-toast'
import api from '@/lib/axios'
import { downloadFile } from '@/lib/utils'

interface BackupInfo {
  backups: { name: string; size: number; created_at: string }[]
  keep: number
  backup_email: string | null
}

interface Health {
  status: 'ok' | 'degraded'
  checks: { database: boolean; queue_worker?: boolean; scheduler: boolean; backup_recent: boolean }
}

const CHECK_LABEL: Record<string, [string, string]> = {
  database:      ['Database', 'Server tidak bisa membaca database.'],
  queue_worker:  ['Pengirim email (queue worker)', 'Email menumpuk dan tidak terkirim. Cek daemon di aaPanel → Supervisor.'],
  scheduler:     ['Jadwal otomatis (cron)', 'Pengingat H-1, backup, dan pembatalan otomatis tidak jalan. Cek cron "schedule:run" di aaPanel.'],
  backup_recent: ['Backup 36 jam terakhir', 'Belum ada backup baru. Klik "Backup Sekarang" atau cek cron.'],
}

const kb = (n: number) => (n > 1024 * 1024 ? `${(n / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`)

/** Database backups, where they're emailed, and whether the background jobs are alive. */
export default function AdminBackup() {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery<BackupInfo>({
    queryKey: ['admin', 'backups'],
    queryFn: () => api.get('/admin/backups').then((r) => r.data),
  })
  // /health answers 503 when something is down; that's still a result to show, not an error
  const { data: health, refetch: recheck, isFetching: checking } = useQuery<Health>({
    queryKey: ['health'],
    queryFn: () => api.get('/health', { validateStatus: (s) => s === 200 || s === 503 }).then((r) => r.data),
  })

  const [email, setEmail] = useState('')
  useEffect(() => { if (data) setEmail(data.backup_email ?? '') }, [data])

  const run = useMutation({
    mutationFn: () => api.post('/admin/backups'),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin', 'backups'] }); recheck(); toast.success('Backup selesai!') },
    onError: (err: any) => toast.error(err.response?.data?.message ?? 'Backup gagal.'),
  })
  const saveEmail = useMutation({
    mutationFn: () => api.put('/admin/backups/settings', { backup_email: email.trim() || null }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin', 'backups'] }); toast.success('Disimpan.') },
    onError: (err: any) => toast.error(err.response?.data?.message ?? 'Gagal menyimpan.'),
  })

  return (
    <div className="max-w-3xl space-y-5">
      <div>
        <h1 className="text-2xl font-extrabold text-ink">Backup & Monitoring</h1>
        <p className="text-sm font-semibold text-gray-400 mt-0.5">Cadangan database otomatis setiap hari jam 02.30, dan status layanan di server.</p>
      </div>

      {/* Health */}
      <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon p-5 md:p-6">
        <div className="flex items-center gap-3 mb-4">
          <div className={`w-11 h-11 rounded-2xl border-2 border-ink shadow-cartoon-sm flex items-center justify-center shrink-0 ${health?.status === 'ok' ? 'bg-green-500' : health ? 'bg-rose-400' : 'bg-gray-200'}`}>
            <HeartPulse className="w-5 h-5 text-white" strokeWidth={2.5} />
          </div>
          <div className="flex-1 min-w-0">
            <p className="font-extrabold text-ink">Status Server</p>
            <p className="text-xs font-semibold text-gray-400">{!health ? 'Mengecek…' : health.status === 'ok' ? 'Semua berjalan normal.' : 'Ada yang perlu dicek.'}</p>
          </div>
          <button onClick={() => recheck()} disabled={checking} aria-label="Cek ulang" className="w-10 h-10 rounded-xl border-2 border-ink bg-white shadow-cartoon-sm flex items-center justify-center disabled:opacity-50">
            <RefreshCw className={`w-4 h-4 ${checking ? 'animate-spin' : ''}`} strokeWidth={2.5} />
          </button>
        </div>
        {health && (
          <ul className="space-y-2">
            {Object.entries(health.checks).map(([key, ok]) => (
              <li key={key} className="flex items-start gap-2.5 text-sm">
                <span className={`mt-0.5 w-5 h-5 shrink-0 rounded-full border-2 border-ink text-[10px] font-extrabold flex items-center justify-center ${ok ? 'bg-green-100 text-green-700' : 'bg-rose-100 text-rose-600'}`}>{ok ? '✓' : '!'}</span>
                <div>
                  <p className="font-extrabold text-ink">{CHECK_LABEL[key]?.[0] ?? key}</p>
                  {!ok && <p className="text-xs font-semibold text-rose-600">{CHECK_LABEL[key]?.[1]}</p>}
                </div>
              </li>
            ))}
          </ul>
        )}
        <p className="text-xs font-semibold text-gray-400 mt-4 leading-relaxed">
          Supaya kamu dapat notifikasi kalau server mati, daftarkan alamat <span className="font-mono text-ink break-all">{new URL(`${api.defaults.baseURL}/health`, window.location.origin).href}</span> di{' '}
          <a href="https://uptimerobot.com" target="_blank" rel="noreferrer" className="underline text-brand-600">UptimeRobot</a> (gratis, cek tiap 5 menit, kirim email/Telegram kalau down).
        </p>
      </div>

      {/* Backups */}
      <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon p-5 md:p-6">
        <div className="flex flex-wrap items-center gap-3 mb-4">
          <div className="w-11 h-11 rounded-2xl bg-brand-500 border-2 border-ink shadow-cartoon-sm flex items-center justify-center shrink-0">
            <DatabaseBackup className="w-5 h-5 text-white" strokeWidth={2.5} />
          </div>
          <div className="flex-1 min-w-0">
            <p className="font-extrabold text-ink">Backup Database</p>
            <p className="text-xs font-semibold text-gray-400">Disimpan di server, {data?.keep ?? 14} hari terakhir.</p>
          </div>
          <button
            onClick={() => run.mutate()} disabled={run.isPending}
            className="w-full sm:w-auto px-5 py-2.5 rounded-2xl bg-brand-500 text-white text-sm font-extrabold border-2 border-ink shadow-cartoon-sm disabled:opacity-50"
          >
            {run.isPending ? 'Membackup…' : 'Backup Sekarang'}
          </button>
        </div>

        {isLoading ? (
          <div className="h-20 bg-surface-subtle rounded-2xl animate-pulse" />
        ) : !data?.backups.length ? (
          <p className="text-sm font-bold text-gray-300 text-center py-6">Belum ada backup.</p>
        ) : (
          <ul className="divide-y-2 divide-surface-subtle">
            {data.backups.map((b) => (
              <li key={b.name} className="py-2.5 flex items-center gap-3">
                <div className="flex-1 min-w-0">
                  <p className="text-sm font-extrabold text-ink">{format(parseISO(b.created_at), 'EEEE, d MMM yyyy · HH:mm', { locale: idLocale })}</p>
                  <p className="text-[11px] font-semibold text-gray-400 font-mono truncate">{b.name} · {kb(b.size)}</p>
                </div>
                <button
                  onClick={() => downloadFile(`/admin/backups/${b.name}/download`, {}, b.name).catch(() => toast.error('Gagal mengunduh.'))}
                  aria-label={`Unduh ${b.name}`}
                  className="shrink-0 w-10 h-10 rounded-xl border-2 border-ink bg-white shadow-cartoon-sm flex items-center justify-center"
                >
                  <Download className="w-4 h-4" strokeWidth={2.5} />
                </button>
              </li>
            ))}
          </ul>
        )}
      </div>

      {/* Off-server copy */}
      <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon p-5 md:p-6">
        <div className="flex items-center gap-3 mb-3">
          <div className="w-11 h-11 rounded-2xl bg-amber-400 border-2 border-ink shadow-cartoon-sm flex items-center justify-center shrink-0">
            <Mail className="w-5 h-5 text-ink" strokeWidth={2.5} />
          </div>
          <div className="min-w-0">
            <p className="font-extrabold text-ink">Kirim Backup ke Email</p>
            <p className="text-xs font-semibold text-gray-400">Salinan di luar server, jadi data tetap aman kalau VPS bermasalah.</p>
          </div>
        </div>
        <div className="flex flex-col sm:flex-row gap-2">
          <input
            value={email} onChange={(e) => setEmail(e.target.value)} inputMode="email" placeholder="backup@gmail.com (kosongkan = tidak dikirim)"
            className="flex-1 min-w-0 px-4 py-3 rounded-2xl border-2 border-ink text-sm font-semibold bg-white shadow-cartoon-sm focus:outline-none"
          />
          <button
            onClick={() => saveEmail.mutate()} disabled={saveEmail.isPending}
            className="shrink-0 px-5 py-3 rounded-2xl bg-amber-400 text-ink text-sm font-extrabold border-2 border-ink shadow-cartoon-sm disabled:opacity-50"
          >
            Simpan
          </button>
        </div>
        <p className="text-xs font-semibold text-gray-400 mt-2">
          Isinya data customer, jadi pakai email milik studio sendiri. Untuk memulihkan: <span className="font-mono">gunzip -c file.sql.gz | mysql -u USER -p DATABASE</span>
        </p>
      </div>
    </div>
  )
}
