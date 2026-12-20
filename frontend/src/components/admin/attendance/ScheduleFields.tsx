import { INPUT, LABEL, type Shift } from './shared'

/** Keys 1 (Monday) to 7 (Sunday); a missing day is a day off. */
export type Schedule = Record<string, Shift>

export const DAYS = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu']
const DEFAULT_SHIFT: Shift = { start: '10:00', end: '18:00' }

/** Working days and hours of one person. */
export default function ScheduleFields({ schedule, onChange }: { schedule: Schedule; onChange: (s: Schedule) => void }) {
  const toggleDay = (day: number) => {
    const next = { ...schedule }
    if (next[day]) delete next[day]
    else next[day] = Object.values(schedule)[0] ?? DEFAULT_SHIFT // same hours as the other days, usually right
    onChange(next)
  }
  const setHours = (day: number, key: keyof Shift, value: string) => onChange({ ...schedule, [day]: { ...schedule[day], [key]: value } })

  return (
    <fieldset>
      <legend className={LABEL}>Hari dan jam kerja</legend>
      <ul className="space-y-2">
        {DAYS.map((label, i) => {
          const day = i + 1
          const s = schedule[day]
          return (
            <li key={day} className="flex items-center gap-2 min-h-[44px]">
              <label className="flex items-center gap-2 w-24 shrink-0 text-sm font-bold text-ink">
                <input type="checkbox" checked={!!s} onChange={() => toggleDay(day)} className="w-5 h-5 accent-brand-500" /> {label}
              </label>
              {s ? (
                <>
                  <input type="time" required aria-label={`Jam masuk ${label}`} value={s.start} onChange={(e) => setHours(day, 'start', e.target.value)} className={`${INPUT} !px-2 !py-2 min-w-0`} />
                  <input type="time" required aria-label={`Jam pulang ${label}`} value={s.end} onChange={(e) => setHours(day, 'end', e.target.value)} className={`${INPUT} !px-2 !py-2 min-w-0`} />
                </>
              ) : <span className="text-sm font-semibold text-gray-500">Libur</span>}
            </li>
          )
        })}
      </ul>
    </fieldset>
  )
}
