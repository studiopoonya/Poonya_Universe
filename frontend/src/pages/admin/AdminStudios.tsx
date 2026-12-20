import { useRef, useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { motion, AnimatePresence } from 'framer-motion'
import { Plus, Pencil, Trash2, ImagePlus, X, Users, BadgeCheck, ChevronLeft, ChevronRight, Images } from 'lucide-react'
import toast from 'react-hot-toast'
import api from '@/lib/axios'
import { confirmDialog } from '@/components/ui/ConfirmDialog'
import { formatIDR, peopleLabel } from '@/lib/utils'
import type { Studio } from '@/types'

// ─── api ──────────────────────────────────────────────────────────────────────

function useAdminStudios() {
  return useQuery<Studio[]>({
    queryKey: ['admin', 'studios'],
    queryFn: () => api.get('/admin/studios').then((r) => r.data),
  })
}

// ─── form helpers ─────────────────────────────────────────────────────────────

type StudioType = Studio['type']

const EMPTY_FORM = {
  type: 'studio' as StudioType, session_quota: '', weekend_session_quota: '',
  name: '', description: '', price: '', weekend_price: '', capacity: '',
  features: '', color: '#7C3AED', is_active: true,
}
type FormState = typeof EMPTY_FORM

const TYPE_OPTIONS: { value: StudioType; emoji: string; title: string; desc: string }[] = [
  { value: 'studio',   emoji: '📸', title: 'Self Studio', desc: 'Dihitung per durasi (30 menit). Satu jam untuk satu customer.' },
  { value: 'photobox', emoji: '🎞️', title: 'Photobox',    desc: 'Dihitung per sesi. Customer pilih hari & jam datang.' },
]

function fromStudio(s: Studio): FormState {
  return {
    type:        s.type ?? 'studio',
    session_quota: s.session_quota ? String(s.session_quota) : '',
    weekend_session_quota: s.weekend_session_quota ? String(s.weekend_session_quota) : '',
    name:        s.name,
    description: s.description,
    price:       String(s.price),
    weekend_price: s.weekend_price ? String(s.weekend_price) : '',
    capacity:    String(s.capacity),
    features:    (s.features ?? []).join(', '),
    color:       s.color,
    is_active:   s.is_active,
  }
}

/** Max photos per studio — keep in sync with Studio::MAX_PHOTOS. */
const MAX_PHOTOS = 8
const MAX_MB = 5

/** A photo in the form: one the studio already has (url) or a new upload (file + local preview). */
interface PhotoItem { key: string; preview: string; url?: string; file?: File }

function buildFormData(form: FormState, photos: PhotoItem[]): FormData {
  const fd = new FormData()
  fd.append('type',        form.type)
  if (form.type === 'photobox') {
    fd.append('session_quota', form.session_quota)
    fd.append('weekend_session_quota', form.weekend_session_quota) // empty = same as weekdays
  }
  fd.append('name',        form.name)
  fd.append('description', form.description)
  fd.append('price',       form.price)
  fd.append('weekend_price', form.weekend_price) // empty = same as weekday
  fd.append('capacity',    form.capacity)
  fd.append('color',       form.color)
  fd.append('is_active',   form.is_active ? '1' : '0')
  const features = form.features.split(',').map(s => s.trim()).filter(Boolean)
  // An empty array isn't sent by FormData at all, so send an explicit empty value to clear the list
  if (features.length) features.forEach(f => fd.append('features[]', f))
  else fd.append('features', '')
  // Final order: kept photos by URL, uploads as new:N (N = position in photos[]); empty = remove all
  let n = 0
  if (!photos.length) fd.append('photo_order', '')
  photos.forEach((p) => {
    if (p.file) { fd.append('photos[]', p.file); fd.append('photo_order[]', `new:${n++}`) }
    else if (p.url) fd.append('photo_order[]', p.url)
  })
  return fd
}

// ─── image placeholder ────────────────────────────────────────────────────────

function StudioImage({ studio, className = '' }: { studio: Studio; className?: string }) {
  if (studio.thumbnail_url) {
    return (
      <img
        src={studio.thumbnail_url}
        alt={studio.name}
        className={`w-full h-full object-cover ${className}`}
      />
    )
  }
  return (
    <div
      className={`w-full h-full flex items-center justify-center ${className}`}
      style={{ background: `linear-gradient(135deg, ${studio.color}55 0%, ${studio.color} 100%)` }}
    >
      <span className="text-white font-extrabold text-5xl opacity-60 select-none">
        {studio.name.charAt(0)}
      </span>
    </div>
  )
}

// ─── modal ────────────────────────────────────────────────────────────────────

function StudioModal({ studio, onClose }: { studio: Studio | null; onClose: () => void }) {
  const qc = useQueryClient()
  const [form, setForm]       = useState<FormState>(studio ? fromStudio(studio) : EMPTY_FORM)
  const [photos, setPhotos]   = useState<PhotoItem[]>(() =>
    (studio?.photos?.length ? studio.photos : studio?.thumbnail_url ? [studio.thumbnail_url] : []).map((url) => ({ key: url, url, preview: url })))
  const fileRef               = useRef<HTMLInputElement>(null)

  const set = (k: keyof FormState, v: string | boolean) => setForm(f => ({ ...f, [k]: v }))
  const photobox = form.type === 'photobox'

  const handleFileChange = (e: React.ChangeEvent<HTMLInputElement>) => {
    const files = Array.from(e.target.files ?? [])
    e.target.value = '' // picking the same file again still triggers a change
    const tooBig = files.filter((f) => f.size > MAX_MB * 1024 * 1024)
    if (tooBig.length) toast.error(`${tooBig.length} foto lebih dari ${MAX_MB}MB dan dilewati.`)
    const ok = files.filter((f) => f.size <= MAX_MB * 1024 * 1024)
    const room = MAX_PHOTOS - photos.length
    if (ok.length > room) toast.error(`Maksimal ${MAX_PHOTOS} foto per studio.`)
    const added = ok.slice(0, Math.max(0, room)).map((file) => ({ key: `${file.name}-${file.size}-${Math.random()}`, file, preview: URL.createObjectURL(file) }))
    setPhotos((p) => [...p, ...added])
  }
  const removePhoto = (key: string) => setPhotos((p) => p.filter((x) => x.key !== key))
  const movePhoto = (i: number, dir: -1 | 1) => setPhotos((p) => {
    const j = i + dir
    if (j < 0 || j >= p.length) return p
    const next = [...p]; [next[i], next[j]] = [next[j], next[i]]
    return next
  })

  const mutation = useMutation({
    mutationFn: () => {
      const fd = buildFormData(form, photos)
      if (studio) {
        fd.append('_method', 'PUT')
        return api.post(`/admin/studios/${studio.id}`, fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      }
      return api.post('/admin/studios', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
    },
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin', 'studios'] })
      qc.invalidateQueries({ queryKey: ['studios'] })
      toast.success(studio ? 'Studio diperbarui!' : 'Studio ditambahkan!')
      onClose()
    },
    onError: (err: any) => toast.error(err.response?.data?.message ?? 'Gagal menyimpan.'),
  })

  const inputCls = 'w-full px-4 py-3 rounded-2xl border-2 border-ink text-sm font-semibold text-ink placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-brand-500/30 shadow-cartoon-sm transition-all'

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-ink/40 backdrop-blur-sm">
      <motion.div
        initial={{ opacity: 0, scale: 0.93, y: 16 }}
        animate={{ opacity: 1, scale: 1, y: 0 }}
        exit={{ opacity: 0, scale: 0.93, y: 16 }}
        transition={{ type: 'spring', stiffness: 360, damping: 28 }}
        // Header and buttons stay put; only the fields scroll (the scrollbar no longer runs over the rounded border)
        className="bg-white rounded-3xl border-2 border-ink shadow-cartoon-xl w-full max-w-lg max-h-[92vh] flex flex-col overflow-hidden"
      >
        {/* header */}
        <div className="shrink-0 px-6 py-5 border-b-2 border-ink flex items-center justify-between bg-white">
          <h2 className="text-lg font-extrabold text-ink">
            {studio ? 'Edit Studio' : 'Tambah Studio'}
          </h2>
          <button onClick={onClose} className="w-8 h-8 rounded-xl border-2 border-ink flex items-center justify-center text-gray-500 hover:bg-rose-50 hover:text-rose-500 hover:border-rose-300 transition-all shadow-cartoon-sm">
            <X className="w-4 h-4" />
          </button>
        </div>

        <form onSubmit={e => { e.preventDefault(); mutation.mutate() }} className="flex flex-col min-h-0 flex-1">
         <div className="flex-1 min-h-0 overflow-y-auto overscroll-contain p-6 space-y-5">

          {/* Type: self studio (by length) or photobox (by session) */}
          <div>
            <label className="block text-xs font-extrabold text-gray-500 uppercase tracking-wider mb-2">Tipe</label>
            <div className="grid grid-cols-2 gap-3">
              {TYPE_OPTIONS.map((t) => {
                const on = form.type === t.value
                return (
                  <button
                    key={t.value} type="button" onClick={() => set('type', t.value)} aria-pressed={on}
                    className={`text-left p-3.5 rounded-2xl border-2 border-ink transition-all duration-100 ${
                      on ? 'bg-brand-500 text-white shadow-cartoon-sm -translate-x-0.5 -translate-y-0.5' : 'bg-white text-ink hover:bg-surface-subtle'}`}
                  >
                    <span className="text-xl">{t.emoji}</span>
                    <p className="text-sm font-extrabold mt-1">{t.title}</p>
                    <p className={`text-[11px] font-semibold leading-snug mt-0.5 ${on ? 'text-white/75' : 'text-gray-500'}`}>{t.desc}</p>
                  </button>
                )
              })}
            </div>
            {studio && form.type !== studio.type && (
              <p className="text-[11px] font-semibold text-amber-600 mt-2">
                Jadwal mendatang akan dibuat ulang ({form.type === 'photobox' ? 'per 1 jam' : 'per 30 menit'}). Hanya bisa jika belum ada booking aktif.
              </p>
            )}
          </div>

          {/* Photos: several, the first is the cover; the booking page slides through them */}
          <div>
            <div className="flex items-baseline justify-between mb-2">
              <label className="block text-xs font-extrabold text-gray-500 uppercase tracking-wider">Foto</label>
              <span className="text-[11px] font-bold text-gray-500">{photos.length}/{MAX_PHOTOS}</span>
            </div>
            {photos.length === 0 ? (
              <button
                type="button" onClick={() => fileRef.current?.click()}
                className="w-full h-44 rounded-2xl border-2 border-dashed border-ink flex flex-col items-center justify-center gap-2 text-gray-500 hover:text-brand-500 hover:border-brand-500 transition-colors"
                style={{ background: form.color + '15' }}
              >
                <ImagePlus className="w-8 h-8" strokeWidth={1.5} />
                <span className="text-xs font-bold">Klik untuk upload foto studio (bisa pilih beberapa)</span>
                <span className="text-[10px]">JPG, PNG, WebP · max {MAX_MB}MB per foto · maks {MAX_PHOTOS} foto</span>
              </button>
            ) : (
              <>
                <div className="grid grid-cols-3 sm:grid-cols-4 gap-2">
                  {photos.map((p, i) => (
                    <div key={p.key} className="relative aspect-square rounded-xl border-2 border-ink overflow-hidden group bg-surface-subtle">
                      <img src={p.preview} alt={`Foto ${i + 1}`} className="w-full h-full object-cover" />
                      {i === 0 && (
                        <span className="absolute top-1 left-1 text-[9px] font-extrabold uppercase px-1.5 py-0.5 rounded-full bg-amber-300 border border-ink text-ink">Cover</span>
                      )}
                      <button
                        type="button" onClick={() => removePhoto(p.key)} aria-label={`Hapus foto ${i + 1}`}
                        className="absolute top-1 right-1 w-6 h-6 rounded-lg bg-white border-2 border-ink flex items-center justify-center text-gray-500 hover:text-rose-500"
                      >
                        <X className="w-3.5 h-3.5" strokeWidth={3} />
                      </button>
                      {/* reorder: the first photo is the cover */}
                      <div className="absolute bottom-1 inset-x-1 flex justify-between">
                        <button type="button" disabled={i === 0} onClick={() => movePhoto(i, -1)} aria-label="Geser ke kiri"
                          className="w-6 h-6 rounded-lg bg-white/90 border-2 border-ink flex items-center justify-center disabled:invisible">
                          <ChevronLeft className="w-3.5 h-3.5" strokeWidth={3} />
                        </button>
                        <button type="button" disabled={i === photos.length - 1} onClick={() => movePhoto(i, 1)} aria-label="Geser ke kanan"
                          className="w-6 h-6 rounded-lg bg-white/90 border-2 border-ink flex items-center justify-center disabled:invisible">
                          <ChevronRight className="w-3.5 h-3.5" strokeWidth={3} />
                        </button>
                      </div>
                    </div>
                  ))}
                  {photos.length < MAX_PHOTOS && (
                    <button
                      type="button" onClick={() => fileRef.current?.click()}
                      className="aspect-square rounded-xl border-2 border-dashed border-ink flex flex-col items-center justify-center gap-1 text-gray-500 hover:text-brand-500 hover:border-brand-500 transition-colors"
                    >
                      <ImagePlus className="w-6 h-6" strokeWidth={1.5} />
                      <span className="text-[10px] font-extrabold">Tambah</span>
                    </button>
                  )}
                </div>
                <p className="text-[11px] font-semibold text-gray-500 mt-1.5">Foto pertama jadi cover. Geser dengan ‹ › untuk mengatur urutan banner.</p>
              </>
            )}
            <input ref={fileRef} type="file" multiple accept="image/jpeg,image/png,image/webp" className="hidden" onChange={handleFileChange} />
          </div>

          {/* Name */}
          <div>
            <label className="block text-xs font-extrabold text-gray-500 uppercase tracking-wider mb-1.5">Nama Studio</label>
            <input required value={form.name} onChange={e => set('name', e.target.value)} placeholder="Studio A — Minimalist" className={inputCls} />
          </div>

          {/* Description */}
          <div>
            <label className="block text-xs font-extrabold text-gray-500 uppercase tracking-wider mb-1.5">Deskripsi</label>
            <textarea required rows={2} value={form.description} onChange={e => set('description', e.target.value)} placeholder="Nuansa bersih, putih, dan minimalis..." className={inputCls + ' resize-none'} />
          </div>

          {/* Price + Capacity */}
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-extrabold text-gray-500 uppercase tracking-wider mb-1.5">{photobox ? 'Harga / sesi (Rp)' : 'Harga / 30 menit (Rp)'}</label>
              <input required type="number" min={0} value={form.price} onChange={e => set('price', e.target.value)} placeholder="75000" className={inputCls} />
            </div>
            <div>
              <label className="block text-xs font-extrabold text-gray-500 uppercase tracking-wider mb-1.5">Harga weekend (Rp)</label>
              <input type="number" min={0} value={form.weekend_price} onChange={e => set('weekend_price', e.target.value)} placeholder="Sama" className={inputCls} />
              <p className="text-[11px] font-semibold text-gray-500 mt-1">Sabtu & Minggu. Kosongkan jika sama.</p>
            </div>
            <div className={photobox ? '' : 'col-span-2'}>
              <label className="block text-xs font-extrabold text-gray-500 uppercase tracking-wider mb-1.5">Kapasitas (orang)</label>
              <input required type="number" min={1} value={form.capacity} onChange={e => set('capacity', e.target.value)} placeholder="4" className={inputCls} />
              <p className="text-[11px] font-semibold text-gray-500 mt-1">Orang yang sudah termasuk harga. Tambahan orang diatur lewat Add-on "menambah orang".</p>
            </div>
            {photobox && (
              <div>
                <label className="block text-xs font-extrabold text-gray-500 uppercase tracking-wider mb-1.5">Kuota sesi / jam</label>
                <input required type="number" min={1} max={100} value={form.session_quota} onChange={e => set('session_quota', e.target.value)} placeholder="6" className={inputCls} />
                <p className="text-[11px] font-semibold text-gray-500 mt-1">Maks. sesi yang bisa dijual di tiap jam.</p>
              </div>
            )}
            {photobox && (
              <div className="col-span-2">
                <label className="block text-xs font-extrabold text-gray-500 uppercase tracking-wider mb-1.5">Kuota weekend / jam</label>
                <input type="number" min={1} max={100} value={form.weekend_session_quota} onChange={e => set('weekend_session_quota', e.target.value)} placeholder="Sama" className={inputCls} />
                <p className="text-[11px] font-semibold text-gray-500 mt-1">Sabtu & Minggu, misalnya lebih banyak saat ramai. Kosongkan jika sama.</p>
              </div>
            )}
          </div>

          {/* Features */}
          <div>
            <label className="block text-xs font-extrabold text-gray-500 uppercase tracking-wider mb-1.5">Fitur (pisahkan koma)</label>
            <input value={form.features} onChange={e => set('features', e.target.value)} placeholder="Ring light, Bluetooth speaker, Props box" className={inputCls} />
          </div>

          {/* Color */}
          <div>
            <label className="block text-xs font-extrabold text-gray-500 uppercase tracking-wider mb-1.5">Warna Aksen</label>
            <div className="flex items-center gap-3">
              <input type="color" value={form.color} onChange={e => set('color', e.target.value)}
                className="w-12 h-12 rounded-2xl border-2 border-ink cursor-pointer p-1 shadow-cartoon-sm" />
              <input value={form.color} onChange={e => set('color', e.target.value)} className={inputCls + ' flex-1 font-mono'} placeholder="#7C3AED" />
            </div>
          </div>

          {/* Status */}
          <div>
            <label className="block text-xs font-extrabold text-gray-500 uppercase tracking-wider mb-1.5">Status</label>
            <button type="button" onClick={() => set('is_active', !form.is_active)}
              className={`flex items-center gap-3 px-4 py-2.5 rounded-2xl border-2 border-ink shadow-cartoon-sm transition-colors w-full ${form.is_active ? 'bg-green-50' : 'bg-gray-50'}`}>
              <div className={`relative inline-flex h-6 w-11 items-center rounded-full border-2 border-ink transition-colors ${form.is_active ? 'bg-brand-500' : 'bg-gray-300'}`}>
                <span className={`inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform ${form.is_active ? 'translate-x-5' : 'translate-x-0.5'}`} />
              </div>
              <span className={`text-sm font-extrabold ${form.is_active ? 'text-green-600' : 'text-gray-500'}`}>
                {form.is_active ? 'Aktif' : 'Nonaktif'}
              </span>
            </button>
          </div>

         </div>

          {/* Buttons */}
          <div className="shrink-0 flex gap-3 px-6 py-4 border-t-2 border-ink bg-white">
            <button type="button" onClick={onClose}
              className="flex-1 py-3 rounded-2xl border-2 border-ink text-sm font-extrabold text-gray-600 bg-white shadow-cartoon-sm hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-cartoon active:translate-x-0.5 active:translate-y-0.5 active:shadow-none transition-all duration-100">
              Batal
            </button>
            <button type="submit" disabled={mutation.isPending}
              className="flex-1 py-3 rounded-2xl border-2 border-ink text-sm font-extrabold text-white bg-brand-500 shadow-cartoon hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-cartoon-lg disabled:opacity-50 active:translate-x-0.5 active:translate-y-0.5 active:shadow-none transition-all duration-100">
              {mutation.isPending ? 'Menyimpan…' : 'Simpan Studio'}
            </button>
          </div>
        </form>
      </motion.div>
    </div>
  )
}

// ─── studio card ──────────────────────────────────────────────────────────────

function StudioCard({
  studio,
  onEdit,
  onDelete,
}: {
  studio: Studio
  onEdit: () => void
  onDelete: () => void
}) {
  return (
    <motion.div
      layout
      initial={{ opacity: 0, y: 16 }}
      animate={{ opacity: 1, y: 0 }}
      whileHover={{ y: -4 }}
      transition={{ duration: 0.18 }}
      className="bg-white rounded-3xl border-2 border-ink shadow-cartoon overflow-hidden hover:shadow-cartoon-lg transition-shadow"
    >
      {/* image banner */}
      <div className="relative h-48 w-full overflow-hidden">
        <StudioImage studio={studio} />
        {(studio.photos?.length ?? 0) > 1 && (
          <span className="absolute bottom-3 right-3 inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-white border-2 border-ink text-[11px] font-extrabold text-ink">
            <Images className="w-3 h-3" strokeWidth={2.5} /> {studio.photos!.length}
          </span>
        )}
        {/* status badge */}
        <div className="absolute top-3 left-3 flex flex-col items-start gap-1.5">
          <span className={`inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-extrabold border-2 border-ink shadow-cartoon-sm ${studio.is_active ? 'bg-green-400 text-white' : 'bg-gray-200 text-gray-600'}`}>
            <BadgeCheck className="w-3 h-3" strokeWidth={3} />
            {studio.is_active ? 'Aktif' : 'Nonaktif'}
          </span>
          <span className={`inline-flex items-center px-2.5 py-1 rounded-full text-[11px] font-extrabold border-2 border-ink shadow-cartoon-sm ${studio.type === 'photobox' ? 'bg-amber-300 text-ink' : 'bg-brand-500 text-white'}`}>
            {studio.type === 'photobox' ? '🎞️ Photobox' : '📸 Self Studio'}
          </span>
        </div>
        {/* action buttons */}
        <div className="absolute top-3 right-3 flex gap-1.5">
          <button onClick={onEdit}
            className="w-8 h-8 rounded-xl bg-white border-2 border-ink shadow-cartoon-sm flex items-center justify-center text-gray-600 hover:text-brand-500 hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-cartoon transition-all duration-100">
            <Pencil className="w-3.5 h-3.5" strokeWidth={2.5} />
          </button>
          <button onClick={onDelete}
            className="w-8 h-8 rounded-xl bg-white border-2 border-ink shadow-cartoon-sm flex items-center justify-center text-gray-600 hover:text-rose-500 hover:bg-rose-50 hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-cartoon transition-all duration-100">
            <Trash2 className="w-3.5 h-3.5" strokeWidth={2.5} />
          </button>
        </div>
      </div>

      {/* content */}
      <div className="p-5">
        {/* name + color dot */}
        <div className="flex items-center gap-2 mb-1">
          <span className="w-3 h-3 rounded-full border-2 border-ink shrink-0" style={{ background: studio.color }} />
          <h3 className="font-extrabold text-ink text-base leading-tight">{studio.name}</h3>
        </div>

        <p className="text-xs font-semibold text-gray-500 leading-relaxed mb-3 line-clamp-2">
          {studio.description}
        </p>

        {/* features */}
        <div className="flex flex-wrap gap-1.5 mb-4">
          {studio.features?.slice(0, 3).map((f, i) => (
            <span key={i} className="text-[10px] font-extrabold px-2.5 py-1 rounded-full border-2"
              style={{ background: studio.color + '20', color: '#1a1a2e', borderColor: studio.color }}>
              {f}
            </span>
          ))}
          {(studio.features?.length ?? 0) > 3 && (
            <span className="text-[10px] font-bold text-gray-500 py-1">+{studio.features.length - 3} lagi</span>
          )}
        </div>

        {/* price + capacity */}
        <div className="flex items-end justify-between border-t-2 border-ink pt-3">
          <div>
            <p className="text-2xl font-extrabold text-ink">{formatIDR(studio.price)}</p>
            <p className="text-[11px] font-bold text-gray-500">
              {studio.type === 'photobox' ? `per sesi · kuota ${studio.session_quota ?? 1}/jam${studio.weekend_session_quota ? ` (weekend ${studio.weekend_session_quota})` : ''}` : 'per 30 menit'}
              {studio.weekend_price ? ` · weekend ${formatIDR(studio.weekend_price)}` : ''}
            </p>
          </div>
          <div className="flex items-center gap-1.5 text-gray-500 bg-surface-subtle border-2 border-ink rounded-xl px-3 py-1.5 shadow-cartoon-sm">
            <Users className="w-3.5 h-3.5" strokeWidth={2.5} />
            <span className="text-xs font-extrabold">{peopleLabel(studio)}</span>
          </div>
        </div>
      </div>
    </motion.div>
  )
}

// ─── main page ────────────────────────────────────────────────────────────────

export default function AdminStudios() {
  const { data: studios = [], isLoading } = useAdminStudios()
  const qc = useQueryClient()
  const [modalStudio, setModalStudio] = useState<Studio | null | undefined>(undefined)

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`/admin/studios/${id}`),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin', 'studios'] })
      qc.invalidateQueries({ queryKey: ['studios'] })
      toast.success('Studio dihapus.')
    },
    onError: (err: any) => toast.error(err.response?.data?.message ?? 'Gagal menghapus studio.'),
  })

  const handleDelete = async (studio: Studio) => {
    if (!(await confirmDialog({ title: `Hapus ${studio.name}?`, text: 'Tindakan ini tidak bisa dibatalkan.', action: 'Hapus studio', danger: true }))) return
    deleteMutation.mutate(studio.id)
  }

  return (
    <div>
      {/* header */}
      <div className="flex flex-wrap items-center justify-between gap-3 mb-6 md:mb-8">
        <div>
          <h1 className="text-2xl font-extrabold text-ink">Studio</h1>
          <p className="text-sm font-semibold text-gray-500 mt-1">Kelola booth dan ruang foto kamu.</p>
        </div>
        <button
          onClick={() => setModalStudio(null)}
          className="flex items-center gap-2 px-5 py-3 bg-brand-500 text-white text-sm font-extrabold rounded-2xl border-2 border-ink shadow-cartoon hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-cartoon-lg active:translate-x-0.5 active:translate-y-0.5 active:shadow-none transition-all duration-100"
        >
          <Plus className="w-4 h-4" strokeWidth={3} />
          Tambah Studio
        </button>
      </div>

      {/* grid */}
      {isLoading ? (
        <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
          {[1, 2, 3].map(i => (
            <div key={i} className="rounded-3xl border-2 border-ink shadow-cartoon overflow-hidden animate-pulse">
              <div className="h-48 bg-surface-subtle" />
              <div className="p-5 space-y-3">
                <div className="h-5 bg-surface-subtle rounded-xl w-2/3" />
                <div className="h-4 bg-surface-subtle rounded-xl" />
                <div className="h-4 bg-surface-subtle rounded-xl w-4/5" />
              </div>
            </div>
          ))}
        </div>
      ) : studios.length === 0 ? (
        <div className="text-center py-20 bg-white rounded-3xl border-2 border-ink shadow-cartoon">
          <div className="text-5xl mb-4">🏠</div>
          <p className="font-extrabold text-ink text-lg">Belum ada studio</p>
          <p className="text-sm font-semibold text-gray-500 mt-1 mb-5">Tambahkan studio pertama kamu!</p>
          <button onClick={() => setModalStudio(null)}
            className="inline-flex items-center gap-2 px-5 py-2.5 bg-brand-500 text-white text-sm font-extrabold rounded-2xl border-2 border-ink shadow-cartoon hover:-translate-x-0.5 hover:-translate-y-0.5 transition-all duration-100">
            <Plus className="w-4 h-4" strokeWidth={3} /> Tambah Studio
          </button>
        </div>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
          {studios.map(studio => (
            <StudioCard
              key={studio.id}
              studio={studio}
              onEdit={() => setModalStudio(studio)}
              onDelete={() => handleDelete(studio)}
            />
          ))}
        </div>
      )}

      <AnimatePresence>
        {modalStudio !== undefined && (
          <StudioModal studio={modalStudio} onClose={() => setModalStudio(undefined)} />
        )}
      </AnimatePresence>
    </div>
  )
}
