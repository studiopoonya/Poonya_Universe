import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { motion, AnimatePresence } from 'framer-motion'
import { Plus, Pencil, Trash2, X, PackagePlus } from 'lucide-react'
import toast from 'react-hot-toast'
import api from '@/lib/axios'
import { confirmDialog } from '@/components/ui/ConfirmDialog'
import { formatIDR } from '@/lib/utils'
import Select from '@/components/ui/Select'
import { SCOPE_OPTIONS, scopeLabel, type StudioScope } from '@/lib/sessions'
import type { Addon } from '@/types'

const EMPTY = { name: '', description: '', price: '', max_qty: '1', scope: 'all' as StudioScope, adds_people: false, is_active: true, sort_order: '0' }
type Form = typeof EMPTY

const inputCls = 'w-full px-4 py-3 rounded-2xl border-2 border-ink text-sm font-semibold text-ink placeholder-gray-400 bg-white shadow-cartoon-sm focus:outline-none focus:ring-2 focus:ring-brand-500/30'
const labelCls = 'block text-xs font-extrabold text-gray-500 uppercase tracking-wider mb-1.5'

/** Ideas shown when the list is empty, so the admin sees what add-ons are for. */
const IDEAS = ['Cetak foto 4R', 'Tambah 1 orang', 'Sewa kostum / properti', 'Semua file asli (soft copy)', 'Bingkai foto']

function AddonModal({ addon, onClose }: { addon: Addon | null; onClose: () => void }) {
  const qc = useQueryClient()
  const [form, setForm] = useState<Form>(addon ? {
    name: addon.name, description: addon.description ?? '', price: String(addon.price),
    max_qty: String(addon.max_qty), scope: addon.studio_type ?? 'all', adds_people: addon.adds_people ?? false, is_active: addon.is_active ?? true, sort_order: String(addon.sort_order ?? 0),
  } : EMPTY)
  const set = <K extends keyof Form>(k: K, v: Form[K]) => setForm((f) => ({ ...f, [k]: v }))

  const save = useMutation({
    mutationFn: () => {
      const { scope, ...rest } = form
      const body = { ...rest, studio_type: scope === 'all' ? null : scope, price: Number(form.price), max_qty: Number(form.max_qty), sort_order: Number(form.sort_order || 0), description: form.description || null }
      return addon ? api.put(`/admin/addons/${addon.id}`, body) : api.post('/admin/addons', body)
    },
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin', 'addons'] })
      qc.invalidateQueries({ queryKey: ['booking-extras'] })
      qc.invalidateQueries({ queryKey: ['studios'] }) // cards show "2–6 orang"
      qc.invalidateQueries({ queryKey: ['admin', 'studios'] })
      toast.success(addon ? 'Add-on diperbarui!' : 'Add-on ditambahkan!')
      onClose()
    },
    onError: (err: any) => toast.error(err.response?.data?.message ?? 'Gagal menyimpan.'),
  })

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-ink/40 backdrop-blur-sm">
      <motion.form
        initial={{ opacity: 0, scale: 0.93, y: 16 }} animate={{ opacity: 1, scale: 1, y: 0 }} exit={{ opacity: 0, scale: 0.93, y: 16 }}
        onSubmit={(e) => { e.preventDefault(); save.mutate() }}
        className="bg-white rounded-3xl border-2 border-ink shadow-cartoon-xl w-full max-w-xl max-h-[94vh] overflow-y-auto p-6 md:p-8 space-y-5"
      >
        <div className="flex items-center justify-between">
          <h2 className="text-lg font-extrabold text-ink">{addon ? 'Edit Add-on' : 'Add-on Baru'}</h2>
          <button type="button" onClick={onClose} aria-label="Tutup" className="text-gray-500 hover:text-ink"><X className="w-5 h-5" /></button>
        </div>

        <div>
          <label className={labelCls}>Nama</label>
          <input required maxLength={100} value={form.name} onChange={(e) => set('name', e.target.value)} className={inputCls} placeholder="Cetak foto 4R" />
        </div>
        <div>
          <label className={labelCls}>Keterangan (opsional)</label>
          <input maxLength={255} value={form.description} onChange={(e) => set('description', e.target.value)} className={inputCls} placeholder="Dicetak langsung, bisa dibawa pulang" />
        </div>

        <div className="grid grid-cols-2 gap-3">
          <div>
            <label className={labelCls}>Harga (Rp)</label>
            <input required type="number" min={0} value={form.price} onChange={(e) => set('price', e.target.value)} className={inputCls} placeholder="10000" />
          </div>
          <div>
            <label className={labelCls}>Maks. jumlah</label>
            <input required type="number" min={1} max={20} value={form.max_qty} onChange={(e) => set('max_qty', e.target.value)} className={inputCls} />
          </div>
        </div>
        <p className="text-xs font-semibold text-gray-500 -mt-3">
          Maks. 1 = tombol "Tambah" biasa. Lebih dari 1 = customer bisa pilih jumlahnya (misal cetak 3 lembar).
        </p>

        <div>
          <label className={labelCls}>Berlaku untuk</label>
          <Select value={form.scope} onChange={(v) => set('scope', v)} ariaLabel="Berlaku untuk" options={SCOPE_OPTIONS} />
          <p className="text-xs font-semibold text-gray-500 mt-1.5">Misalnya "Cetak tambahan" hanya untuk photobox, "Kostum" hanya untuk self studio.</p>
        </div>

        <label className="flex items-start gap-3 rounded-2xl border-2 border-ink/15 bg-surface-subtle px-4 py-3 cursor-pointer">
          <input type="checkbox" checked={form.adds_people} onChange={(e) => set('adds_people', e.target.checked)} className="w-4 h-4 mt-0.5 accent-brand-500" />
          <span>
            <span className="block text-sm font-extrabold text-ink">Add-on ini menambah orang</span>
            <span className="block text-xs font-semibold text-gray-500 mt-0.5">
              Untuk "Tambah Orang". Kapasitas studio = orang yang sudah termasuk harga, jadi kartu studio tampil "2–6 orang" (kapasitas 2 + maks. jumlah 4).
            </span>
          </span>
        </label>

        <div className="grid grid-cols-2 gap-3 items-end">
          <div>
            <label className={labelCls}>Urutan</label>
            <input type="number" min={0} value={form.sort_order} onChange={(e) => set('sort_order', e.target.value)} className={inputCls} />
          </div>
          <label className="flex items-center gap-3 text-sm font-extrabold text-ink pb-3">
            <input type="checkbox" checked={form.is_active} onChange={(e) => set('is_active', e.target.checked)} className="w-4 h-4 accent-brand-500" />
            Tampil di booking
          </label>
        </div>

        <button type="submit" disabled={save.isPending} className="w-full py-3.5 bg-brand-500 text-white font-extrabold text-sm rounded-2xl border-2 border-ink shadow-cartoon disabled:opacity-50">
          {save.isPending ? 'Menyimpan…' : 'Simpan'}
        </button>
      </motion.form>
    </div>
  )
}

export default function AdminAddons() {
  const qc = useQueryClient()
  const [editing, setEditing] = useState<Addon | null | 'new'>(null)

  const { data: addons = [], isLoading } = useQuery<Addon[]>({
    queryKey: ['admin', 'addons'],
    queryFn: () => api.get('/admin/addons').then((r) => r.data),
  })

  const remove = useMutation({
    mutationFn: (a: Addon) => api.delete(`/admin/addons/${a.id}`),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin', 'addons'] }); qc.invalidateQueries({ queryKey: ['booking-extras'] }); qc.invalidateQueries({ queryKey: ['studios'] }); qc.invalidateQueries({ queryKey: ['admin', 'studios'] }); toast.success('Add-on dihapus.') },
    onError: (err: any) => toast.error(err.response?.data?.message ?? 'Gagal menghapus.'),
  })

  return (
    <div>
      <div className="flex flex-wrap items-center justify-between gap-3 mb-6 md:mb-8">
        <div>
          <h1 className="text-2xl font-extrabold text-ink">Add-on</h1>
          <p className="text-sm font-semibold text-gray-500 mt-0.5">Tambahan berbayar yang bisa dipilih customer saat booking.</p>
        </div>
        <button onClick={() => setEditing('new')} className="flex items-center gap-2 px-5 py-3 rounded-2xl bg-brand-500 text-white text-sm font-extrabold border-2 border-ink shadow-cartoon-sm">
          <Plus className="w-4 h-4" strokeWidth={3} /> Add-on Baru
        </button>
      </div>

      {isLoading ? (
        <div className="h-32 rounded-3xl bg-surface-subtle animate-pulse border-2 border-ink" />
      ) : addons.length === 0 ? (
        <div className="bg-white rounded-3xl border-2 border-ink shadow-cartoon py-14 px-6 text-center">
          <PackagePlus className="w-8 h-8 text-gray-500 mx-auto mb-3" />
          <p className="text-sm font-extrabold text-gray-500">Belum ada add-on.</p>
          <p className="text-xs font-semibold text-gray-500 mt-2">Ide: {IDEAS.join(' · ')}</p>
        </div>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          {addons.map((a) => (
            <div key={a.id} className="bg-white rounded-3xl border-2 border-ink shadow-cartoon p-5">
              <div className="flex items-start justify-between gap-3 mb-2">
                <div className="min-w-0">
                  <p className="text-lg font-extrabold text-ink truncate">{a.name}</p>
                  <p className="text-sm font-bold text-brand-500">{formatIDR(a.price)}{a.max_qty > 1 ? ` / pcs · maks ${a.max_qty}` : ''}</p>
                </div>
                <span className={`shrink-0 text-[10px] font-extrabold uppercase px-2.5 py-1 rounded-full border-2 border-ink ${a.is_active ? 'bg-green-100 text-green-700' : 'bg-gray-100 text-gray-500'}`}>
                  {a.is_active ? 'Tampil' : 'Disembunyikan'}
                </span>
              </div>
              {a.description && <p className="text-xs font-semibold text-gray-500">{a.description}</p>}
              <p className="text-[11px] font-extrabold text-gray-500 mt-1.5">{scopeLabel(a.studio_type) ? `Hanya ${scopeLabel(a.studio_type)}` : 'Semua studio'}{a.adds_people ? ' · 👥 menambah orang' : ''}</p>
              <div className="flex gap-2 mt-4">
                <button onClick={() => setEditing(a)} className="flex items-center gap-1 text-xs font-extrabold px-3 py-1.5 rounded-xl border-2 border-ink bg-white shadow-cartoon-sm">
                  <Pencil className="w-3.5 h-3.5" /> Edit
                </button>
                <button
                  onClick={async () => { if (await confirmDialog({ title: `Hapus add-on ${a.name}?`, text: 'Booking lama tetap menyimpan add-on ini.', action: 'Hapus add-on', danger: true })) remove.mutate(a) }}
                  className="flex items-center gap-1 text-xs font-extrabold px-3 py-1.5 rounded-xl border-2 border-red-300 bg-red-50 text-red-500"
                >
                  <Trash2 className="w-3.5 h-3.5" /> Hapus
                </button>
              </div>
            </div>
          ))}
        </div>
      )}

      <AnimatePresence>
        {editing && <AddonModal addon={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
      </AnimatePresence>
    </div>
  )
}
