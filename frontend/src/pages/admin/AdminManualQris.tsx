import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { QrCode, RotateCcw } from 'lucide-react'
import toast from 'react-hot-toast'
import api from '@/lib/axios'
import { formatIDR } from '@/lib/utils'
import type { ManualCharge } from './AdminManualQrisCode'

const MAX_AMOUNT = 10_000_000 // QRIS limit per payment (also checked by the server)
const codeUrl = (orderId: string) => `/admin/qris/${encodeURIComponent(orderId)}`
const inputCls = 'w-full px-4 py-3 rounded-2xl border-2 border-ink text-sm font-semibold text-ink placeholder-gray-300 bg-white shadow-cartoon-sm focus:outline-none focus:ring-2 focus:ring-brand-500/30'
const labelCls = 'block text-xs font-extrabold text-gray-500 uppercase tracking-wider mb-1.5'

/**
 * The team types an amount and what it's for; the code opens in a new tab to show the customer.
 * No other payments on this page: those are under Transaksi, which has its own access.
 */
export default function AdminManualQris() {
  const qc = useQueryClient()
  const [amount, setAmount]   = useState('')
  const [note, setNote]       = useState('')

  const { data: latest } = useQuery<{ order_id: string | null }>({
    queryKey: ['admin', 'manual-qris-latest'],
    queryFn: () => api.get('/admin/manual-qris/latest').then((r) => r.data),
    refetchInterval: 15_000, // the button goes away once the code is paid or expires
    refetchOnWindowFocus: true,
  })

  const create = useMutation({
    mutationFn: async () => {
      // Open the tab now, inside the click, so popup blockers allow it; it gets its address once the code exists
      const tab = window.open('', '_blank')
      if (tab) tab.document.body.textContent = 'Membuat QRIS…'
      try {
        const res = await api.post<ManualCharge>('/admin/manual-qris', { amount: Number(amount), note: note.trim() })
        return { charge: res.data, tab }
      } catch (e) {
        tab?.close()
        throw e
      }
    },
    onSuccess: ({ charge, tab }) => {
      qc.invalidateQueries({ queryKey: ['admin', 'manual-qris-latest'] })
      qc.invalidateQueries({ queryKey: ['admin', 'transactions'] })
      setAmount('')
      setNote('')
      if (tab) tab.location.href = codeUrl(charge.order_id)
      else toast('Browser memblokir tab baru. Klik "Buka QR terakhir".', { icon: 'ℹ️', duration: 9000 })
    },
    onError: (err: any) => toast.error(err.response?.data?.message ?? 'Gagal membuat QRIS.', { duration: 9000 }),
  })

  const value = Number(amount) || 0
  const tooMuch = value > MAX_AMOUNT

  return (
    <div className="space-y-6 max-w-2xl">
      <div>
        <h1 className="text-2xl font-extrabold text-ink">QRIS Manual</h1>
        <p className="text-sm font-semibold text-gray-400 mt-0.5">Untuk pembayaran di luar booking. QR terbuka di tab baru, siap ditunjukkan ke customer.</p>
      </div>

      <form
        onSubmit={(e) => { e.preventDefault(); if (!create.isPending) create.mutate() }}
        className="bg-white rounded-3xl border-2 border-ink shadow-cartoon p-5 md:p-6 space-y-5"
      >
        <div>
          <label htmlFor="mq-amount" className={labelCls}>Nominal</label>
          <div className="relative">
            <span className="absolute left-4 top-1/2 -translate-y-1/2 text-lg font-extrabold text-gray-400">Rp</span>
            <input
              id="mq-amount" inputMode="numeric" autoComplete="off" placeholder="0" value={value ? value.toLocaleString('id-ID') : ''}
              onChange={(e) => setAmount(e.target.value.replace(/\D/g, '').slice(0, 9))}
              className={`${inputCls} pl-12 !text-lg !font-extrabold`}
            />
          </div>
          {tooMuch && <p className="text-xs font-bold text-rose-500 mt-1.5">Maksimal {formatIDR(MAX_AMOUNT)} per QRIS.</p>}
        </div>
        <div>
          <label htmlFor="mq-note" className={labelCls}>Untuk apa?</label>
          <input id="mq-note" autoComplete="off" maxLength={150} value={note} onChange={(e) => setNote(e.target.value)} className={inputCls} placeholder="Mis. Beli frame 4R" />
          <p className="text-xs font-semibold text-gray-400 mt-1.5">Keterangan ini ikut terlihat customer di layar QR.</p>
        </div>
        <button
          type="submit" disabled={create.isPending || !value || tooMuch || !note.trim()}
          className="w-full flex items-center justify-center gap-2 py-3.5 rounded-2xl bg-amber-400 border-2 border-ink text-sm font-extrabold text-ink shadow-cartoon-sm disabled:opacity-50"
        >
          <QrCode className="w-4 h-4" strokeWidth={2.5} /> {create.isPending ? 'Membuat…' : value ? `Buat QRIS ${formatIDR(value)}` : 'Buat QRIS'}
        </button>
      </form>

      {latest?.order_id && (
        <button
          type="button" onClick={() => window.open(codeUrl(latest.order_id!), '_blank')}
          className="inline-flex items-center gap-2 px-4 py-2.5 rounded-2xl border-2 border-ink bg-white text-sm font-extrabold text-ink shadow-cartoon-sm"
        >
          <RotateCcw className="w-4 h-4" strokeWidth={2.5} /> Buka QR terakhir
        </button>
      )}
    </div>
  )
}
