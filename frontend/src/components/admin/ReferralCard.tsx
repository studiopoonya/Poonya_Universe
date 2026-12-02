import { useEffect, useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { Gift } from 'lucide-react'
import toast from 'react-hot-toast'
import api from '@/lib/axios'

interface ReferralData {
  enabled: boolean
  friend_percent: number
  reward_percent: number
  stats: { codes: number; referred_paid: number; rewards_issued: number; rewards_used: number }
  recent: { id: number; order_id: string; customer_name: string; status: string; promo_code: { code: string; owner_email: string } | null }[]
}

const inputCls = 'w-full px-3 py-2.5 rounded-xl border-2 border-ink text-sm font-semibold text-ink bg-white focus:outline-none focus:ring-2 focus:ring-brand-500/30'

/** "Ajak teman" switch, the two discounts, and how well it's doing. */
export default function ReferralCard() {
  const qc = useQueryClient()
  const { data } = useQuery<ReferralData>({
    queryKey: ['admin', 'referral'],
    queryFn: () => api.get('/admin/referral').then((r) => r.data),
  })

  const [form, setForm] = useState({ enabled: false, friend_percent: '10', reward_percent: '10' })
  useEffect(() => {
    if (data) setForm({ enabled: data.enabled, friend_percent: String(data.friend_percent), reward_percent: String(data.reward_percent) })
  }, [data])

  const save = useMutation({
    mutationFn: () => api.put('/admin/referral', { enabled: form.enabled, friend_percent: Number(form.friend_percent), reward_percent: Number(form.reward_percent) }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin', 'referral'] }); toast.success('Pengaturan referral disimpan.') },
    onError: (err: any) => toast.error(err.response?.data?.message ?? 'Gagal menyimpan.'),
  })

  return (
    <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon p-5 md:p-6 mb-6">
      <div className="flex items-start gap-3 mb-4">
        <div className="w-11 h-11 rounded-2xl bg-amber-400 border-2 border-ink shadow-cartoon-sm flex items-center justify-center shrink-0">
          <Gift className="w-5 h-5 text-ink" strokeWidth={2.5} />
        </div>
        <div className="min-w-0 flex-1">
          <p className="font-extrabold text-ink">Program Referral "Ajak Teman"</p>
          <p className="text-xs font-semibold text-gray-400">
            Setiap customer yang sudah bayar dapat kode pribadi. Teman yang booking pertama kali pakai kode itu dapat diskon,
            dan pemilik kode dapat kode diskon (1× pakai, berlaku 90 hari) setelah temannya bayar.
          </p>
        </div>
        <button
          type="button" role="switch" aria-checked={form.enabled} aria-label="Aktifkan referral"
          onClick={() => setForm((f) => ({ ...f, enabled: !f.enabled }))}
          className={`relative shrink-0 w-12 h-7 rounded-full border-2 border-ink transition-colors ${form.enabled ? 'bg-green-500' : 'bg-gray-200'}`}
        >
          <span className={`absolute top-0.5 w-5 h-5 rounded-full bg-white border-2 border-ink transition-all ${form.enabled ? 'left-[22px]' : 'left-0.5'}`} />
        </button>
      </div>

      <div className="grid grid-cols-2 gap-3">
        <label className="block">
          <span className="block text-[11px] font-extrabold text-gray-500 uppercase tracking-wider mb-1">Diskon teman (%)</span>
          <input type="number" min={1} max={100} value={form.friend_percent} onChange={(e) => setForm((f) => ({ ...f, friend_percent: e.target.value }))} className={inputCls} />
        </label>
        <label className="block">
          <span className="block text-[11px] font-extrabold text-gray-500 uppercase tracking-wider mb-1">Hadiah pemilik kode (%)</span>
          <input type="number" min={1} max={100} value={form.reward_percent} onChange={(e) => setForm((f) => ({ ...f, reward_percent: e.target.value }))} className={inputCls} />
        </label>
      </div>

      {data && (
        <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 mt-4">
          {[
            ['Kode dibagikan', data.stats.codes],
            ['Teman yang bayar', data.stats.referred_paid],
            ['Hadiah dikirim', data.stats.rewards_issued],
            ['Hadiah dipakai', data.stats.rewards_used],
          ].map(([label, n]) => (
            <div key={label} className="rounded-2xl bg-surface-subtle px-3 py-2.5">
              <p className="text-lg font-extrabold text-ink tabular-nums">{n}</p>
              <p className="text-[11px] font-bold text-gray-400">{label}</p>
            </div>
          ))}
        </div>
      )}

      {!!data?.recent.length && (
        <div className="mt-4">
          <p className="text-[11px] font-extrabold text-gray-500 uppercase tracking-wider mb-1.5">Booking dari referral</p>
          <ul className="divide-y divide-surface-subtle">
            {data.recent.map((r) => (
              <li key={r.id} className="py-1.5 flex items-center justify-between gap-3 text-xs">
                <span className="font-bold text-ink truncate">{r.customer_name}</span>
                <span className="text-gray-400 truncate">diajak {r.promo_code?.owner_email ?? '—'}</span>
              </li>
            ))}
          </ul>
        </div>
      )}

      <button
        type="button" disabled={save.isPending} onClick={() => save.mutate()}
        className="mt-4 w-full sm:w-auto px-5 py-2.5 rounded-2xl bg-brand-500 text-white text-sm font-extrabold border-2 border-ink shadow-cartoon-sm disabled:opacity-50"
      >
        {save.isPending ? 'Menyimpan…' : 'Simpan Referral'}
      </button>
    </div>
  )
}
