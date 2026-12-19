import { useSearchParams } from 'react-router-dom'
import DayTab from '@/components/admin/attendance/DayTab'
import RecapTab from '@/components/admin/attendance/RecapTab'
import StaffTab from '@/components/admin/attendance/StaffTab'
import TabletTab from '@/components/admin/attendance/TabletTab'

const TABS = [
  { key: 'hari', label: 'Harian' },
  { key: 'rekap', label: 'Rekap' },
  { key: 'staff', label: 'Staff' },
  { key: 'tablet', label: 'Tablet' },
]

/** Staff attendance. Clocking in itself happens on the studio tablet, at /absen. */
export default function AdminAttendance() {
  const [params, setParams] = useSearchParams()
  const tab = TABS.find((t) => t.key === params.get('tab'))?.key ?? 'hari'
  const open = (key: string) => setParams(key === 'hari' ? {} : { tab: key }, { replace: true })

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-extrabold text-ink">Absen Staff</h1>
        <p className="text-sm font-semibold text-gray-500 mt-0.5">Staff absen di tablet studio, hasilnya masuk ke sini.</p>
      </div>
      <div className="inline-flex max-w-full rounded-2xl border-2 border-ink bg-white shadow-cartoon-sm overflow-hidden">
        {TABS.map((t) => (
          <button
            key={t.key} type="button" aria-pressed={tab === t.key} onClick={() => open(t.key)}
            className={`px-4 sm:px-5 py-2.5 text-sm font-extrabold ${tab === t.key ? 'bg-ink text-white' : 'text-gray-500'}`}
          >{t.label}</button>
        ))}
      </div>
      {tab === 'hari' && <DayTab onAddStaff={() => open('staff')} />}
      {tab === 'rekap' && <RecapTab />}
      {tab === 'staff' && <StaffTab />}
      {tab === 'tablet' && <TabletTab />}
    </div>
  )
}
