import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { AnimatePresence, motion } from 'framer-motion'
import { Bell } from 'lucide-react'
import { formatDistanceToNow, parseISO } from 'date-fns'
import { id as idLocale } from 'date-fns/locale'
import toast from 'react-hot-toast'
import api from '@/lib/axios'

interface Notif {
  id: number
  level: 'info' | 'warning' | 'error'
  action: string
  description: string
  amount: number | null
  order_id: string | null
  unread: boolean
  created_at: string
}

const ICON: Record<string, string> = {
  'booking.paid': '💰',
  'booking.reserved': '🧾',
  'booking.rescheduled': '🔁',
  'booking.cancelled': '❌',
  'payment.late': '⚠️',
  'payment.manual_paid': '💰',
  'referral.rewarded': '🎁',
}

const TITLE: Record<string, string> = {
  'booking.paid': 'Pembayaran masuk',
  'booking.reserved': 'Reservasi bayar di studio',
  'booking.rescheduled': 'Jadwal diubah customer',
  'booking.cancelled': 'Dibatalkan customer',
  'payment.late': 'Uang masuk, perlu refund',
  'payment.manual_paid': 'QRIS manual dibayar',
  'referral.rewarded': 'Referral berhasil',
}

/**
 * Bell for the admin panel: payments coming in and what customers did, checked every 20 s.
 * A toast pops up when a new payment arrives while the panel is open.
 */
export default function NotificationBell({ align = 'right' }: { align?: 'left' | 'right' }) {
  const qc = useQueryClient()
  const [open, setOpen] = useState(false)
  const box = useRef<HTMLDivElement>(null)
  const lastSeenId = useRef<number | null>(null)

  const { data } = useQuery<{ unread: number; items: Notif[] }>({
    queryKey: ['admin', 'notifications'],
    queryFn: () => api.get('/admin/notifications').then((r) => r.data),
    refetchInterval: 20_000,
    retry: false, // staff without the Bookings page get 403: just show nothing
  })

  // Toast for payments that arrived since the last check (not on first load)
  useEffect(() => {
    if (!data?.items.length) return
    const newest = data.items[0].id
    if (lastSeenId.current !== null && newest > lastSeenId.current) {
      data.items
        .filter((n) => n.id > lastSeenId.current! && (n.action === 'booking.paid' || n.action === 'payment.manual_paid'))
        .forEach((n) => toast.success(n.description, { icon: '💰', duration: 8000 }))
      qc.invalidateQueries({ queryKey: ['admin', 'dashboard'] })
      qc.invalidateQueries({ queryKey: ['admin', 'bookings'] })
      qc.invalidateQueries({ queryKey: ['admin', 'transactions'] })
    }
    lastSeenId.current = newest
  }, [data, qc])

  // Unread count in the browser tab, so it's visible from another tab
  useEffect(() => {
    const base = document.title.replace(/^\(\d+\) /, '')
    document.title = data?.unread ? `(${data.unread}) ${base}` : base
  }, [data?.unread])

  useEffect(() => {
    if (!open) return
    const close = (e: MouseEvent) => { if (!box.current?.contains(e.target as Node)) setOpen(false) }
    const esc = (e: KeyboardEvent) => { if (e.key === 'Escape') setOpen(false) }
    document.addEventListener('mousedown', close)
    document.addEventListener('keydown', esc)
    return () => { document.removeEventListener('mousedown', close); document.removeEventListener('keydown', esc) }
  }, [open])

  const markRead = useMutation({
    mutationFn: () => api.post('/admin/notifications/read'),
    onSuccess: () => qc.setQueryData(['admin', 'notifications'], (d: any) => d && { ...d, unread: 0 }),
  })

  if (!data) return null
  const unread = data.unread

  const toggle = () => {
    setOpen((o) => !o)
    if (!open && unread > 0) markRead.mutate() // opening = seen; items keep their highlight until closed
  }

  return (
    <div ref={box} className="relative">
      <button
        type="button" onClick={toggle} aria-label={unread ? `Notifikasi, ${unread} belum dibaca` : 'Notifikasi'} aria-expanded={open}
        className="relative w-11 h-11 rounded-2xl border-2 border-ink bg-white shadow-cartoon-sm flex items-center justify-center hover:-translate-x-0.5 hover:-translate-y-0.5 transition-transform"
      >
        <Bell className={`w-5 h-5 text-ink ${unread ? 'origin-top animate-[wiggle_1s_ease-in-out_2]' : ''}`} strokeWidth={2.5} />
        {unread > 0 && (
          <span className="absolute -top-1.5 -right-1.5 min-w-5 h-5 px-1 rounded-full bg-rose-500 border-2 border-ink text-[10px] font-extrabold text-white flex items-center justify-center tabular-nums">
            {unread > 99 ? '99+' : unread}
          </span>
        )}
      </button>

      <AnimatePresence>
        {open && (
          <motion.div
            initial={{ opacity: 0, y: -6, scale: 0.97 }} animate={{ opacity: 1, y: 0, scale: 1 }} exit={{ opacity: 0, y: -6, scale: 0.97 }}
            transition={{ duration: 0.12 }}
            className={`absolute z-50 mt-2 w-[min(380px,calc(100vw-2rem))] bg-white rounded-3xl border-2 border-ink shadow-cartoon-lg overflow-hidden ${align === 'right' ? 'right-0' : 'left-0'}`}
          >
            <div className="px-5 py-3.5 border-b-2 border-ink flex items-center justify-between">
              <p className="text-sm font-extrabold text-ink">Notifikasi</p>
              <span className="text-[11px] font-bold text-gray-500">diperbarui otomatis</span>
            </div>
            {data.items.length === 0 ? (
              <p className="px-5 py-10 text-center text-sm font-bold text-gray-500">Belum ada notifikasi.</p>
            ) : (
              <ul className="max-h-[60vh] overflow-y-auto divide-y-2 divide-surface-subtle">
                {data.items.map((n) => {
                  const body = (
                    <div className={`flex gap-3 px-5 py-3 ${n.unread ? 'bg-brand-50' : ''}`}>
                      <span className="w-8 h-8 shrink-0 rounded-xl border-2 border-ink bg-white flex items-center justify-center text-sm" aria-hidden>{ICON[n.action] ?? '•'}</span>
                      <div className="min-w-0 flex-1">
                        <p className="text-xs font-extrabold text-ink flex items-center gap-1.5">
                          {TITLE[n.action] ?? n.action}
                          {n.unread && <span className="w-1.5 h-1.5 rounded-full bg-rose-500" aria-label="baru" />}
                        </p>
                        <p className="text-xs font-semibold text-gray-500 [overflow-wrap:anywhere]">{n.description}</p>
                        <p className="text-[11px] font-bold text-gray-500 mt-0.5">{formatDistanceToNow(parseISO(n.created_at), { addSuffix: true, locale: idLocale })}</p>
                      </div>
                    </div>
                  )
                  return (
                    <li key={n.id}>
                      {n.order_id ? (
                        <Link to={`/admin/bookings?search=${encodeURIComponent(n.order_id)}`} onClick={() => setOpen(false)} className="block hover:bg-surface-muted">
                          {body}
                        </Link>
                      ) : body}
                    </li>
                  )
                })}
              </ul>
            )}
          </motion.div>
        )}
      </AnimatePresence>
    </div>
  )
}
