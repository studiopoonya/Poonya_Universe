import { formatDistanceToNow, format, parseISO } from 'date-fns'
import { id as idLocale } from 'date-fns/locale'

export interface ActivityItem {
  id: number
  level: 'info' | 'warning' | 'error'
  action: string
  description: string
  actor: string | null
  ip?: string | null
  properties?: Record<string, unknown> | unknown[] | null
  created_at: string
}

/** Icon per kind of event — the first part of the action key (booking.paid → booking). */
const ICON: Record<string, string> = {
  booking: '📅', payment: '💸', promo: '🏷️', referral: '🎁', addon: '➕', studio: '🏠', schedule: '🗓️',
  attendance: '🕘', account: '👤', auth: '🔑', settings: '⚙️', backup: '💾', system: '⚠️',
}
const SPECIFIC: Record<string, string> = {
  'booking.paid': '✅', 'booking.cancelled': '❌', 'booking.payment_failed': '⌛', 'booking.rescheduled': '🔁', 'auth.failed': '🚫',
}

const LEVEL_CLS: Record<ActivityItem['level'], string> = {
  info: 'bg-surface-subtle',
  warning: 'bg-amber-100',
  error: 'bg-rose-100',
}

export function activityIcon(a: ActivityItem): string {
  return SPECIFIC[a.action] ?? ICON[a.action.split('.')[0]] ?? '•'
}

/** One line per event: icon, what happened, who, and how long ago (exact time on hover). */
export default function ActivityFeed({ items, detailed = false }: { items: ActivityItem[]; detailed?: boolean }) {
  if (items.length === 0) {
    return <p className="px-6 py-8 text-center text-sm font-bold text-gray-300">Belum ada aktivitas.</p>
  }

  return (
    <ul className="divide-y-2 divide-surface-subtle">
      {items.map((a) => {
        const at = parseISO(a.created_at)
        return (
          <li key={a.id} className="px-5 md:px-6 py-3 flex items-start gap-3">
            <span className={`w-8 h-8 shrink-0 rounded-xl border-2 border-ink flex items-center justify-center text-sm ${LEVEL_CLS[a.level]}`} aria-hidden>
              {activityIcon(a)}
            </span>
            <div className="min-w-0 flex-1">
              <p className={`text-sm font-bold [overflow-wrap:anywhere] ${a.level === 'error' ? 'text-rose-700' : a.level === 'warning' ? 'text-amber-800' : 'text-ink'}`}>
                {a.description}
              </p>
              <p className="text-[11px] font-semibold text-gray-400 mt-0.5">
                {a.actor ?? 'Sistem'} · <time dateTime={a.created_at} title={format(at, 'd MMM yyyy, HH:mm:ss', { locale: idLocale })}>
                  {detailed ? format(at, 'd MMM yyyy, HH:mm', { locale: idLocale }) : formatDistanceToNow(at, { addSuffix: true, locale: idLocale })}
                </time>
                {detailed && a.ip && <> · IP {a.ip}</>}
              </p>
            </div>
          </li>
        )
      })}
    </ul>
  )
}
