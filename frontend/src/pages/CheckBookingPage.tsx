import { useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { motion } from 'framer-motion'
import { format, parseISO } from 'date-fns'
import { id as idLocale } from 'date-fns/locale'
import toast from 'react-hot-toast'
import api from '@/lib/axios'
import { formatIDR, downloadFile } from '@/lib/utils'
import PrimaryButton from '@/components/ui/PrimaryButton'
import DateTimeStep from '@/components/booking/DateTimeStep'
import { lengthLabel, timeLabel } from '@/lib/sessions'

interface LookupResult {
  order_id: string
  status: 'pending' | 'onsite' | 'confirmed' | 'cancelled' | 'expired'
  customer_name: string
  studio_id: number
  studio: string | null
  date: string | null
  start_time: string | null
  end_time: string | null
  sessions: number
  photobox: boolean
  /** Used at the studio (checked in) */
  checked_in_at: string | null
  amount: number | null
  payment_status: string | null
  refund_amount: number | null
  addons: { name: string; qty: number; total: number }[]
  rescheduled: boolean
  reschedule_error: string | null
  cancel: { allowed: boolean; reason: string | null; paid: number; refund_percent: number; refund_amount: number }
  cancellation_policy: string
  referral_code: string | null
}

const STATUS_LABEL: Record<LookupResult['status'], { text: string; cls: string }> = {
  confirmed: { text: 'Dikonfirmasi', cls: 'bg-green-100 text-green-700' },
  pending:   { text: 'Menunggu pembayaran', cls: 'bg-amber-100 text-amber-700' },
  onsite:    { text: 'Bayar di tempat', cls: 'bg-sky-100 text-sky-700' },
  cancelled: { text: 'Dibatalkan', cls: 'bg-rose-100 text-rose-600' },
  expired:   { text: 'Kadaluarsa', cls: 'bg-gray-100 text-gray-500' },
}

const inputCls = 'w-full px-4 py-3 rounded-xl bg-surface-subtle border border-transparent text-base md:text-sm font-medium text-gray-900 placeholder:text-gray-300 focus:outline-none focus:border-brand-500 focus:bg-white transition-all'

/** Customer self-service: find a booking by Order ID + email, reschedule it once, or cancel it. */
export default function CheckBookingPage() {
  const [params] = useSearchParams()
  const [orderId, setOrderId] = useState(params.get('order_id') ?? '')
  const [email, setEmail]     = useState('')
  const [loading, setLoading] = useState(false)
  const [booking, setBooking] = useState<LookupResult | null>(null)
  const [picking, setPicking] = useState(false)
  const [confirmCancel, setConfirmCancel] = useState(false)
  const [cancelling, setCancelling] = useState(false)

  const creds = () => ({ order_id: orderId.trim(), email: email.trim() })
  const errMsg = (err: any) =>
    err.response?.status === 429 ? 'Terlalu banyak percobaan. Tunggu 1 menit lalu coba lagi.' : err.response?.data?.message ?? 'Terjadi kesalahan.'

  const lookup = async (e: React.FormEvent) => {
    e.preventDefault()
    setLoading(true)
    try {
      setBooking((await api.post<LookupResult>('/bookings/lookup', creds())).data)
    } catch (err: any) {
      setBooking(null)
      toast.error(errMsg(err))
    } finally {
      setLoading(false)
    }
  }

  const reschedule = async (slotId: number) => {
    try {
      const res = await api.post<LookupResult & { message: string }>('/bookings/reschedule', { ...creds(), slot_id: slotId })
      setBooking(res.data)
      setPicking(false)
      toast.success(res.data.message, { duration: 6000 })
    } catch (err: any) {
      toast.error(errMsg(err), { duration: 6000 })
    }
  }

  const cancel = async () => {
    setCancelling(true)
    try {
      const res = await api.post<LookupResult & { message: string }>('/bookings/cancel', creds())
      setBooking(res.data)
      setConfirmCancel(false)
      toast.success(res.data.message, { duration: 7000 })
    } catch (err: any) {
      toast.error(errMsg(err), { duration: 6000 })
    } finally {
      setCancelling(false)
    }
  }

  const copyReferral = (code: string) =>
    navigator.clipboard?.writeText(code).then(() => toast.success('Kode disalin!'), () => toast.error('Gagal menyalin. Salin manual ya.'))

  return (
    <div className="flex justify-center px-4 pt-6 pb-12 md:py-16">
      <div className="w-full max-w-2xl">
        <div className="text-center mb-6">
          <h1 className="text-2xl md:text-3xl font-extrabold text-ink tracking-tight">Cek Booking</h1>
          <p className="text-sm text-gray-400 font-semibold mt-1">Lihat status, ubah jadwal, atau batalkan booking kamu.</p>
        </div>

        <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon-lg p-5 md:p-8">
          {picking && booking ? (
            <DateTimeStep
              studioId={booking.studio_id}
              fixedSessions={booking.sessions}
              onBack={() => setPicking(false)}
              onNext={({ slot_id }) => reschedule(slot_id)}
            />
          ) : (
            <>
              <form onSubmit={lookup} className="space-y-3">
                <div>
                  <label className="block text-xs font-semibold text-gray-500 mb-1.5">Order ID</label>
                  <input required value={orderId} onChange={(e) => setOrderId(e.target.value.toUpperCase())} placeholder="SELFSTUDIO-XXXXXXXX-…" className={`${inputCls} font-mono uppercase`} autoCapitalize="characters" />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-gray-500 mb-1.5">Email saat booking</label>
                  <input required type="email" inputMode="email" autoComplete="email" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="nama@gmail.com" className={inputCls} />
                </div>
                <PrimaryButton type="submit" loading={loading}>Cari Booking</PrimaryButton>
                <p className="text-xs text-gray-400 text-center">Order ID ada di email konfirmasi booking.</p>
              </form>

              {booking && (
                <motion.div initial={{ opacity: 0, y: 8 }} animate={{ opacity: 1, y: 0 }} className="mt-6 pt-6 border-t-2 border-surface-subtle">
                  <div className="flex items-center justify-between gap-3 mb-3">
                    <p className="font-extrabold text-ink truncate">{booking.customer_name}</p>
                    {booking.checked_in_at ? (
                      <span className="shrink-0 text-[11px] font-extrabold px-2.5 py-1 rounded-full border-2 border-ink bg-ink text-white">✓ Sudah dipakai</span>
                    ) : (
                      <span className={`shrink-0 text-[11px] font-extrabold px-2.5 py-1 rounded-full border-2 border-ink ${STATUS_LABEL[booking.status].cls}`}>
                        {STATUS_LABEL[booking.status].text}
                      </span>
                    )}
                  </div>
                  <div className="bg-surface-subtle rounded-2xl px-4 py-2 mb-4">
                    {[
                      ['Studio',   booking.studio],
                      ['Tanggal',  booking.date && format(parseISO(booking.date), 'EEEE, d MMMM yyyy', { locale: idLocale })],
                      [booking.photobox ? 'Jam datang' : 'Jam', timeLabel(booking.start_time, booking.end_time)],
                      [booking.photobox ? 'Jumlah' : 'Durasi', lengthLabel(booking.sessions ?? 1, booking.photobox)],
                      ['Add-on',   booking.addons.length ? booking.addons.map((a) => (a.qty > 1 ? `${a.name} ×${a.qty}` : a.name)).join(', ') : null],
                      ['Total',    booking.amount != null ? formatIDR(booking.amount) : null],
                      ['Order ID', booking.order_id],
                    ].map(([label, value]) => value && (
                      <div key={label} className="flex justify-between items-start gap-4 py-2.5 border-b border-white last:border-0">
                        <span className="text-sm text-gray-400 shrink-0">{label}</span>
                        <span className="text-sm font-semibold text-gray-900 text-right min-w-0 [overflow-wrap:anywhere]">{value}</span>
                      </div>
                    ))}
                  </div>
                  {booking.payment_status === 'paid' && booking.status === 'confirmed' && (
                    <PrimaryButton
                      variant="ghost" className="w-full mb-2"
                      onClick={() => downloadFile('/bookings/receipt', {}, `Invoice-${booking.order_id}.pdf`, creds()).catch(() => toast.error('Gagal mengunduh invoice. Coba lagi.'))}
                    >
                      🧾 Unduh Invoice (PDF)
                    </PrimaryButton>
                  )}
                  {booking.payment_status === 'refund_pending' && (
                    <p className="text-xs font-semibold text-orange-600 mb-3">
                      💸 Refund {booking.refund_amount != null ? formatIDR(booking.refund_amount) : ''} sedang diproses admin.
                    </p>
                  )}
                  {booking.payment_status === 'refunded' && (
                    <p className="text-xs font-semibold text-green-600 mb-3">✓ Refund sudah dikembalikan.</p>
                  )}
                  {booking.reschedule_error ? (
                    booking.status === 'confirmed' && <p className="text-xs font-semibold text-gray-400">{booking.reschedule_error}</p>
                  ) : (
                    <PrimaryButton variant="ghost" className="w-full" onClick={() => setPicking(true)}>
                      📅 Ubah Jadwal
                    </PrimaryButton>
                  )}

                  {/* Referral: share and earn */}
                  {booking.referral_code && (
                    <div className="mt-4 rounded-2xl border-2 border-ink bg-amber-50 p-4">
                      <p className="text-sm font-extrabold text-ink">🎁 Ajak teman, dapat diskon!</p>
                      <p className="text-xs font-semibold text-gray-500 mt-0.5">
                        Temanmu dapat diskon untuk booking pertamanya, kamu dapat kode diskon setelah dia bayar.
                      </p>
                      <button
                        type="button" onClick={() => copyReferral(booking.referral_code!)}
                        className="mt-3 w-full flex items-center justify-between gap-3 px-4 py-2.5 rounded-xl border-2 border-dashed border-ink bg-white"
                      >
                        <span className="font-mono font-extrabold text-ink tracking-wider">{booking.referral_code}</span>
                        <span className="text-xs font-extrabold text-brand-600">Salin</span>
                      </button>
                    </div>
                  )}

                  {/* Cancellation, with the refund shown before the customer commits */}
                  {booking.cancel.allowed && (
                    <div className="mt-4">
                      {!confirmCancel ? (
                        <button type="button" onClick={() => setConfirmCancel(true)} className="w-full text-xs font-extrabold text-rose-500 underline underline-offset-2 py-2">
                          Batalkan booking
                        </button>
                      ) : (
                        <div className="rounded-2xl border-2 border-rose-300 bg-rose-50 p-4">
                          <p className="text-sm font-extrabold text-rose-700">Yakin batalkan booking ini?</p>
                          <p className="text-xs font-semibold text-rose-700/80 mt-1">
                            {booking.cancel.paid === 0
                              ? 'Belum ada pembayaran, jadi tidak ada refund.'
                              : booking.cancel.refund_amount > 0
                                ? `Kamu dapat refund ${formatIDR(booking.cancel.refund_amount)} (${booking.cancel.refund_percent}% dari ${formatIDR(booking.cancel.paid)}).`
                                : `Sudah terlalu mepet ke jadwal sesi, jadi pembayaran ${formatIDR(booking.cancel.paid)} tidak bisa di-refund.`}
                            {' '}Jadwal yang dibatalkan tidak bisa dikembalikan.
                          </p>
                          <div className="flex gap-2 mt-3">
                            <button type="button" onClick={() => setConfirmCancel(false)} className="flex-1 py-2.5 rounded-xl border-2 border-ink bg-white text-xs font-extrabold text-ink">
                              Tidak jadi
                            </button>
                            <button type="button" disabled={cancelling} onClick={cancel} className="flex-1 py-2.5 rounded-xl border-2 border-ink bg-rose-500 text-xs font-extrabold text-white disabled:opacity-50">
                              {cancelling ? 'Membatalkan…' : 'Ya, batalkan'}
                            </button>
                          </div>
                        </div>
                      )}
                      <p className="text-[11px] font-semibold text-gray-400 text-center mt-2 leading-relaxed">{booking.cancellation_policy}</p>
                    </div>
                  )}
                </motion.div>
              )}
            </>
          )}
        </div>
      </div>
    </div>
  )
}
