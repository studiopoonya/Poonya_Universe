import { useEffect } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { ExternalLink, X } from 'lucide-react'
import toast from 'react-hot-toast'
import api from '@/lib/axios'
import { openSnap } from '@/lib/snap'
import { formatIDR } from '@/lib/utils'
import QrisPanel from '@/components/ui/QrisPanel'

export interface ManualCharge {
  order_id: string
  note: string
  provider: 'midtrans' | 'xendit'
  amount: number
  status: 'pending' | 'paid' | 'failed'
  method: string | null
  qr_string: string | null
  payment_token: string | null
  payment_url: string | null
  expires_at: string | null
  paid_at: string | null
}

/**
 * The code for the customer to scan, in its own tab. Outside the admin layout on purpose: no menu,
 * bell or payment pop-ups, so nothing about other customers shows while the screen is turned to them.
 */
export default function AdminManualQrisCode() {
  const { orderId = '' } = useParams()
  const navigate = useNavigate()

  // Browsers only let a page close a tab that a script opened; otherwise go back to the form
  const onClose = () => {
    window.close()
    setTimeout(() => navigate('/admin/qris', { replace: true }), 200)
  }

  // Read straight from the gateway every few seconds until it's paid or closed
  const { data: charge, isError } = useQuery<ManualCharge>({
    queryKey: ['admin', 'manual-qris', orderId],
    queryFn: () => api.get(`/admin/manual-qris/${orderId}`).then((r) => r.data),
    refetchInterval: (q) => (q.state.data && q.state.data.status !== 'pending' ? false : 3000),
  })

  const status = charge?.status

  useEffect(() => { document.title = 'QRIS | Poonya Studio' }, [])

  const openPage = () => {
    if (charge?.payment_url) window.open(charge.payment_url, '_blank')
    else if (charge?.payment_token) openSnap(charge.payment_token).catch(() => toast.error('Gagal membuka popup Midtrans.'))
  }

  const btn = 'inline-flex items-center gap-1.5 px-5 py-2.5 rounded-2xl border-2 border-ink bg-white text-sm font-extrabold text-ink shadow-cartoon-sm'

  return (
    <div className="min-h-screen bg-surface-muted">
      <button type="button" onClick={onClose} aria-label="Tutup" className="fixed top-4 right-4 z-10 w-11 h-11 rounded-2xl border-2 border-ink bg-white shadow-cartoon-sm grid place-items-center text-ink">
        <X className="w-5 h-5" strokeWidth={2.5} />
      </button>

      <div className="min-h-screen flex flex-col items-center justify-center text-center px-5 py-16">
        <p className="text-xs font-extrabold text-brand-600 uppercase tracking-[0.2em]">Poonya Studio</p>
        {!charge ? (
          <p className="py-16 text-sm font-bold text-gray-400">{isError ? 'QRIS tidak bisa dimuat. Tutup lalu coba lagi.' : 'Memuat…'}</p>
        ) : (
          <>
            <h1 className="text-xl md:text-2xl font-extrabold text-ink mt-1 mb-5 max-w-xl [overflow-wrap:anywhere]">{charge.note}</h1>
            {status === 'paid' ? (
              <div className="bg-green-50 border-2 border-ink rounded-3xl shadow-cartoon px-10 py-10" role="status">
                <p className="text-5xl">✅</p>
                <p className="text-2xl font-extrabold text-green-700 mt-4">Pembayaran diterima</p>
                <p className="text-3xl font-extrabold text-ink tabular-nums mt-1">{formatIDR(charge.amount)}</p>
                <p className="text-sm font-bold text-gray-500 mt-2">Terima kasih!</p>
              </div>
            ) : status === 'failed' ? (
              <div className="bg-white border-2 border-ink rounded-3xl shadow-cartoon px-8 py-8">
                <p className="text-lg font-extrabold text-rose-600">QRIS sudah kedaluwarsa</p>
                <p className="text-sm font-bold text-gray-500 mt-1">Minta tim kami membuat yang baru.</p>
              </div>
            ) : charge.qr_string ? (
              <QrisPanel qrString={charge.qr_string} amount={charge.amount} expiresAt={charge.expires_at ?? undefined} orderId={charge.order_id} />
            ) : (
              <>
                <p className="text-3xl font-extrabold text-brand-600">{formatIDR(charge.amount)}</p>
                <button type="button" onClick={openPage} className={`${btn} mt-4`}>
                  <ExternalLink className="w-4 h-4" strokeWidth={2.5} /> Buka halaman pembayaran
                </button>
              </>
            )}
            {status !== 'pending' && <button type="button" onClick={onClose} className={`${btn} mt-6`}>Selesai</button>}
          </>
        )}
      </div>
    </div>
  )
}
