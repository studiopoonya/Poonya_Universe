import type { Slot, Studio } from '@/types'

/** Max 30-minute sessions per booking — keep in sync with Booking::MAX_SESSIONS. */
export const MAX_SESSIONS = 4

export const SESSION_OPTIONS = [1, 2, 3, 4].map((n) => ({
  sessions: n,
  label: n === 1 ? '30 menit' : n % 2 === 0 ? `${n / 2} jam` : `${(n / 2).toString().replace('.', ',')} jam`,
}))

/**
 * The `sessions` slots starting at `slots[i]`, if they are all free and back to back
 * (same rule the backend enforces), otherwise null. `slots` must be sorted by time.
 */
export function runFrom(slots: Slot[], i: number, sessions: number): Slot[] | null {
  const run = slots.slice(i, i + sessions)
  if (run.length !== sessions) return null
  const ok = run.every((s, k) => s.is_available && (k === 0 || s.start_time.slice(0, 5) === run[k - 1].end_time.slice(0, 5)))
  return ok ? run : null
}

export const durationLabel = (sessions: number) =>
  SESSION_OPTIONS.find((o) => o.sessions === sessions)?.label ?? `${sessions * 30} menit`

/** Max photobox sessions per booking — keep in sync with Booking::MAX_PHOTOBOX_SESSIONS. */
export const MAX_PHOTOBOX_SESSIONS = 10

export const isPhotobox = (studio?: Pick<Studio, 'type'> | null) => studio?.type === 'photobox'

/** Photobox sessions per hour on that day (yyyy-MM-dd): Sat/Sun may have their own quota. */
export const quotaFor = (studio: Pick<Studio, 'session_quota' | 'weekend_session_quota'>, date?: string) => {
  const day = date ? new Date(`${date}T00:00:00`).getDay() : -1
  const weekend = (day === 0 || day === 6) && !!studio.weekend_session_quota
  return Math.max(1, (weekend ? studio.weekend_session_quota : studio.session_quota) ?? 1)
}

/** Most sessions one booking can take in this studio on that day (photobox: also capped by the hourly quota). */
export const maxSessionsFor = (studio?: Pick<Studio, 'type' | 'session_quota' | 'weekend_session_quota'> | null, date?: string) =>
  studio && isPhotobox(studio) ? Math.min(MAX_PHOTOBOX_SESSIONS, quotaFor(studio, date)) : MAX_SESSIONS

/** "Berlaku untuk" choices for add-ons and promo codes ('all' is stored as null). */
export type StudioScope = 'all' | Studio['type']
export const SCOPE_OPTIONS: { value: StudioScope; label: string }[] = [
  { value: 'all', label: 'Semua studio' },
  { value: 'studio', label: '📸 Self Studio saja' },
  { value: 'photobox', label: '🎞️ Photobox saja' },
]
export const scopeLabel = (t?: Studio['type'] | null) => (t === 'photobox' ? '🎞️ Photobox' : t === 'studio' ? '📸 Self Studio' : null)

/** "30 menit" / "1 jam" for a studio, "2 sesi photobox" for a photobox. */
export const lengthLabel = (sessions: number, photobox: boolean) =>
  photobox ? `${sessions} sesi photobox` : durationLabel(sessions)

/** "14:00 – 15:00 WIB", or just the arrival time "14:00 WIB" when there is no end (photobox). */
export const timeLabel = (start?: string | null, end?: string | null) =>
  start ? `${start.slice(0, 5)}${end ? ` – ${end.slice(0, 5)}` : ''} WIB` : null
