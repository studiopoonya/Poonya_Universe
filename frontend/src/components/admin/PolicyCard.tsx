import { useEffect, useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { CalendarX2 } from 'lucide-react'
import toast from 'react-hot-toast'
import api from '@/lib/axios'

interface PolicySettings {
  cancellation: { customer_cancel: boolean; full_hours: number; partial_hours: number; partial_percent: number }
  cancellation_summary: string
  error_alerts_enabled: boolean
}

const inputCls = 'w-full px-3 py-2.5 rounded-xl border-2 border-ink text-sm font-semibold text-ink bg-white focus:outline-none focus:ring-2 focus:ring-brand-500/30'

function Toggle({ on, onClick, label }: { on: boolean; onClick: () => void; label: string }) {
  return (
    <button
      type="button" role="switch" aria-checked={on} aria-label={label} onClick={onClick}
      className={`relative shrink-0 w-12 h-7 rounded-full border-2 border-ink transition-colors ${on ? 'bg-green-500' : 'bg-gray-200'}`}
    >
      <span className={`absolute top-0.5 w-5 h-5 rounded-full bg-white border-2 border-ink transition-all ${on ? 'left-[22px]' : 'left-0.5'}`} />
    </button>
  )
}

/** Cancellation & refund rules customers see (and get), plus the server-error email switch. */
export default function PolicyCard() {
  const qc = useQueryClient()
  const { data } = useQuery<PolicySettings>({
    // Own cache key: saving the payment settings on the same page must not wipe unsaved edits here (and vice versa)
    queryKey: ['admin', 'policy'],
    queryFn: () => api.get('/admin/settings').then((r) => r.data),
  })

  const [f, setF] = useState({ customer_cancel: true, full_hours: '48', partial_hours: '24', partial_percent: '50', error_alerts: true })
  useEffect(() => {
    if (!data?.cancellation) return
    const c = data.cancellation
    setF({ customer_cancel: c.customer_cancel, full_hours: String(c.full_hours), partial_hours: String(c.partial_hours), partial_percent: String(c.partial_percent), error_alerts: data.error_alerts_enabled })
  }, [data])

  const save = useMutation({
    mutationFn: () => api.put('/admin/settings', {
      cancel_customer_enabled: f.customer_cancel,
      cancel_full_refund_hours: Number(f.full_hours),
      cancel_partial_refund_hours: Number(f.partial_hours),
      cancel_partial_refund_percent: Number(f.partial_percent),
      error_alerts_enabled: f.error_alerts,
    }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin', 'policy'] }); qc.invalidateQueries({ queryKey: ['booking-extras'] }); toast.success('Kebijakan disimpan.') },
    onError: (err: any) => toast.error(err.response?.data?.message ?? 'Gagal menyimpan.'),
  })

  const set = (k: keyof typeof f, v: string | boolean) => setF((x) => ({ ...x, [k]: v }))

  return (
    <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon p-5 md:p-6 space-y-4">
      <div className="flex items-start gap-3">
        <div className="w-11 h-11 rounded-2xl bg-rose-400 border-2 border-ink shadow-cartoon-sm flex items-center justify-center shrink-0">
          <CalendarX2 className="w-5 h-5 text-white" strokeWidth={2.5} />
        </div>
        <div className="flex-1 min-w-0">
          <p className="font-extrabold text-ink">Kebijakan Pembatalan & Refund</p>
          <p className="text-xs font-semibold text-gray-500">Ditampilkan saat booking, di invoice, email, dan Cek Booking. Refund dihitung otomatis.</p>
        </div>
      </div>

      <div className="flex items-center justify-between gap-3 rounded-2xl bg-surface-subtle px-4 py-3">
        <div>
          <p className="text-sm font-extrabold text-ink">Customer bisa batalkan sendiri</p>
          <p className="text-xs font-semibold text-gray-500">Lewat menu Cek Booking. Kalau mati, hanya admin yang bisa membatalkan.</p>
        </div>
        <Toggle on={f.customer_cancel} onClick={() => set('customer_cancel', !f.customer_cancel)} label="Customer bisa batalkan" />
      </div>

      <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <label className="block">
          <span className="block text-sm font-extrabold text-ink mb-1">Refund penuh</span>
          <input type="number" min={0} max={720} value={f.full_hours} onChange={(e) => set('full_hours', e.target.value)} className={inputCls} />
          <span className="block text-xs font-semibold text-gray-500 mt-1">Batal paling lambat sekian jam sebelum sesi</span>
        </label>
        <label className="block">
          <span className="block text-sm font-extrabold text-ink mb-1">Refund sebagian</span>
          <input type="number" min={0} max={720} value={f.partial_hours} onChange={(e) => set('partial_hours', e.target.value)} className={inputCls} />
          <span className="block text-xs font-semibold text-gray-500 mt-1">Batal paling lambat sekian jam sebelum sesi</span>
        </label>
        <label className="block">
          <span className="block text-sm font-extrabold text-ink mb-1">Besar refund sebagian</span>
          <input type="number" min={0} max={100} value={f.partial_percent} onChange={(e) => set('partial_percent', e.target.value)} className={inputCls} />
          <span className="block text-xs font-semibold text-gray-500 mt-1">Persen dari harga yang dibayar</span>
        </label>
      </div>
      {data?.cancellation_summary && (
        <p className="text-xs font-semibold text-gray-500 bg-surface-subtle rounded-xl px-3 py-2">
          <span className="font-extrabold">Yang dilihat customer:</span> {data.cancellation_summary}
        </p>
      )}

      <div className="flex items-center justify-between gap-3 rounded-2xl bg-surface-subtle px-4 py-3">
        <div>
          <p className="text-sm font-extrabold text-ink">Email kalau ada error di server</p>
          <p className="text-xs font-semibold text-gray-500">Dikirim ke email notifikasi admin, maksimal sekali per jam untuk error yang sama.</p>
        </div>
        <Toggle on={f.error_alerts} onClick={() => set('error_alerts', !f.error_alerts)} label="Email error server" />
      </div>

      <button
        type="button" disabled={save.isPending} onClick={() => save.mutate()}
        className="w-full py-3 rounded-2xl bg-brand-500 text-white text-sm font-extrabold border-2 border-ink shadow-cartoon-sm disabled:opacity-50"
      >
        {save.isPending ? 'Menyimpan…' : 'Simpan Kebijakan'}
      </button>
    </div>
  )
}
