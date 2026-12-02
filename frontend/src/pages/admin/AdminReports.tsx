import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { format, parseISO } from 'date-fns'
import { id as idLocale } from 'date-fns/locale'
import { Download, Wallet, Smartphone, Banknote, Undo2 } from 'lucide-react'
import toast from 'react-hot-toast'
import api from '@/lib/axios'
import { formatIDR, downloadFile } from '@/lib/utils'
import { MonthPicker } from '@/components/ui/DatePicker'

interface FinanceReport {
  month: string
  summary: {
    gross: number; transactions: number
    online: number; online_count: number
    cash: number; cash_count: number
    refunded: number; net: number
    discounts: number; addons: number
    refund_pending: number; refund_pending_count: number
  }
  by_method: { method: string; count: number; total: number }[]
  by_studio: { name: string; color: string; count: number; total: number }[]
  daily: { date: string; online: number; cash: number; refunds: number }[]
}

const THIS_MONTH = format(new Date(), 'yyyy-MM')

const METHOD_LABEL: Record<string, string> = {
  qris: 'QRIS', cash: 'Tunai', bank_transfer: 'Transfer Bank', credit_card: 'Kartu Kredit',
  gopay: 'GoPay', shopeepay: 'ShopeePay', echannel: 'Mandiri Bill', midtrans: 'Online (Midtrans)', xendit: 'Online (Xendit)',
}

function Card({ label, value, sub, icon, accent }: { label: string; value: string; sub?: string; icon: React.ReactNode; accent: string }) {
  return (
    <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon p-5">
      <div className="flex items-start justify-between gap-2 mb-3">
        <p className="text-[11px] font-extrabold text-gray-400 uppercase tracking-widest">{label}</p>
        <div className={`w-8 h-8 shrink-0 rounded-xl border-2 border-ink shadow-cartoon-sm flex items-center justify-center ${accent}`}>{icon}</div>
      </div>
      <p className="text-xl md:text-2xl font-extrabold text-ink tabular-nums [overflow-wrap:anywhere]">{value}</p>
      {sub && <p className="text-xs font-bold text-gray-400 mt-1">{sub}</p>}
    </div>
  )
}

/** Monthly money report: online vs cash, refunds, and a per-transaction export for matching Midtrans. */
export default function AdminReports() {
  const [month, setMonth] = useState(THIS_MONTH)
  const [exporting, setExporting] = useState(false)

  const { data, isLoading } = useQuery<FinanceReport>({
    queryKey: ['admin', 'reports', 'finance', month],
    queryFn: () => api.get('/admin/reports/finance', { params: { month } }).then((r) => r.data),
  })

  const exportCsv = async () => {
    setExporting(true)
    try {
      await downloadFile('/admin/reports/finance/export', { month }, `laporan-keuangan-${month}.csv`)
    } catch {
      toast.error('Gagal mengunduh laporan.')
    } finally {
      setExporting(false)
    }
  }

  const s = data?.summary
  const monthLabel = format(parseISO(`${month}-01`), 'MMMM yyyy', { locale: idLocale })

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-2xl font-extrabold text-ink">Laporan Keuangan</h1>
          <p className="text-sm font-semibold text-gray-400 mt-0.5">Uang masuk & refund {monthLabel}, dihitung dari tanggal bayar.</p>
        </div>
        <div className="flex gap-2">
          <MonthPicker value={month} max={THIS_MONTH} onChange={setMonth} className="w-48" />
          <button
            onClick={exportCsv} disabled={exporting}
            className="flex items-center gap-1.5 px-4 py-2.5 rounded-2xl border-2 border-ink bg-amber-400 text-sm font-extrabold text-ink shadow-cartoon-sm disabled:opacity-50"
          >
            <Download className="w-4 h-4" strokeWidth={2.5} /> {exporting ? 'Menyiapkan…' : 'Excel'}
          </button>
        </div>
      </div>

      {isLoading || !s ? (
        <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
          {Array.from({ length: 4 }).map((_, i) => <div key={i} className="h-28 bg-white rounded-3xl border-2 border-ink shadow-cartoon animate-pulse" />)}
        </div>
      ) : (
        <>
          {s.refund_pending_count > 0 && (
            <Link to="/admin/bookings?status=refund" className="flex items-center justify-between gap-3 bg-orange-50 border-2 border-orange-400 rounded-2xl px-5 py-4">
              <p className="text-sm font-extrabold text-orange-700">💸 {s.refund_pending_count} refund belum dikembalikan · {formatIDR(s.refund_pending)}</p>
              <span className="text-xs font-extrabold text-orange-600 shrink-0">Lihat →</span>
            </Link>
          )}

          <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
            <Card label="Uang Masuk" value={formatIDR(s.gross)} sub={`${s.transactions} transaksi`} accent="bg-brand-500" icon={<Wallet className="w-4 h-4 text-white" strokeWidth={2.5} />} />
            <Card label="Online" value={formatIDR(s.online)} sub={`${s.online_count} transaksi`} accent="bg-sky-400" icon={<Smartphone className="w-4 h-4 text-white" strokeWidth={2.5} />} />
            <Card label="Tunai" value={formatIDR(s.cash)} sub={`${s.cash_count} transaksi`} accent="bg-green-500" icon={<Banknote className="w-4 h-4 text-white" strokeWidth={2.5} />} />
            <Card label="Refund Keluar" value={formatIDR(s.refunded)} sub="dikembalikan bulan ini" accent="bg-rose-400" icon={<Undo2 className="w-4 h-4 text-white" strokeWidth={2.5} />} />
          </div>

          <div className="bg-ink text-white rounded-3xl border-2 border-ink shadow-cartoon p-5 md:p-6 flex flex-wrap items-center justify-between gap-4">
            <div>
              <p className="text-xs font-extrabold uppercase tracking-widest text-white/60">Bersih (masuk − refund)</p>
              <p className="text-3xl font-extrabold tabular-nums mt-1">{formatIDR(s.net)}</p>
            </div>
            <div className="text-sm font-bold text-white/70 space-y-0.5 text-right">
              <p>Dari add-on: <span className="text-white">{formatIDR(s.addons)}</span></p>
              <p>Diskon promo diberikan: <span className="text-white">{formatIDR(s.discounts)}</span></p>
            </div>
          </div>

          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon p-5">
              <p className="text-sm font-extrabold text-ink mb-3">Per Metode Bayar</p>
              {data.by_method.length === 0 ? <p className="text-sm font-bold text-gray-300 py-4 text-center">Belum ada transaksi.</p> : (
                <ul className="divide-y-2 divide-surface-subtle">
                  {data.by_method.map((m) => (
                    <li key={m.method} className="flex items-center justify-between gap-3 py-2 text-sm">
                      <span className="font-extrabold text-ink">{METHOD_LABEL[m.method] ?? m.method}</span>
                      <span className="text-gray-400 font-bold text-xs">{m.count}×</span>
                      <span className="ml-auto font-extrabold text-ink tabular-nums">{formatIDR(m.total)}</span>
                    </li>
                  ))}
                </ul>
              )}
            </div>
            <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon p-5">
              <p className="text-sm font-extrabold text-ink mb-3">Per Studio</p>
              {data.by_studio.length === 0 ? <p className="text-sm font-bold text-gray-300 py-4 text-center">Belum ada transaksi.</p> : (
                <ul className="divide-y-2 divide-surface-subtle">
                  {data.by_studio.map((st) => (
                    <li key={st.name} className="flex items-center gap-3 py-2 text-sm">
                      <span className="w-3 h-3 rounded-full border-2 border-ink shrink-0" style={{ background: st.color || '#7C3AED' }} />
                      <span className="font-extrabold text-ink truncate">{st.name}</span>
                      <span className="text-gray-400 font-bold text-xs shrink-0">{st.count}×</span>
                      <span className="ml-auto font-extrabold text-ink tabular-nums shrink-0">{formatIDR(st.total)}</span>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </div>

          <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon overflow-hidden">
            <div className="px-5 md:px-6 py-4 border-b-2 border-ink">
              <p className="text-sm font-extrabold text-ink">Rincian Harian</p>
              <p className="text-xs font-semibold text-gray-400">Untuk dicocokkan dengan laporan Midtrans: unduh Excel untuk detail per Order ID (SELFSTUDIO-…).</p>
            </div>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-left text-[10px] font-extrabold text-gray-400 uppercase tracking-widest bg-surface-muted">
                    <th className="px-5 py-3">Tanggal</th>
                    <th className="px-5 py-3 text-right">Online</th>
                    <th className="px-5 py-3 text-right">Tunai</th>
                    <th className="px-5 py-3 text-right">Refund</th>
                    <th className="px-5 py-3 text-right">Bersih</th>
                  </tr>
                </thead>
                <tbody className="divide-y-2 divide-surface-subtle tabular-nums">
                  {data.daily.map((d) => (
                    <tr key={d.date}>
                      <td className="px-5 py-2.5 font-bold text-gray-700 whitespace-nowrap">{format(parseISO(d.date), 'EEE, d MMM', { locale: idLocale })}</td>
                      <td className="px-5 py-2.5 text-right">{d.online ? formatIDR(d.online) : '—'}</td>
                      <td className="px-5 py-2.5 text-right">{d.cash ? formatIDR(d.cash) : '—'}</td>
                      <td className="px-5 py-2.5 text-right text-rose-500">{d.refunds ? `− ${formatIDR(d.refunds)}` : '—'}</td>
                      <td className="px-5 py-2.5 text-right font-extrabold text-ink">{formatIDR(d.online + d.cash - d.refunds)}</td>
                    </tr>
                  ))}
                  {data.daily.length === 0 && (
                    <tr><td colSpan={5} className="px-5 py-10 text-center text-sm font-bold text-gray-300">Belum ada transaksi di {monthLabel}.</td></tr>
                  )}
                </tbody>
              </table>
            </div>
          </div>
        </>
      )}
    </div>
  )
}
