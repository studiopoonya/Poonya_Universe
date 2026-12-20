import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { format } from 'date-fns'
import { id as idLocale } from 'date-fns/locale'
import { ExternalLink, Send } from 'lucide-react'
import toast from 'react-hot-toast'
import api from '@/lib/axios'

interface ReviewSettings {
  enabled: boolean
  url: string
  message: string
  default_message: string
  sent_30_days: number
  last_sent_at: string | null
}

const CARD  = 'bg-white rounded-3xl border-2 border-ink shadow-cartoon p-5 md:p-6'
const INPUT = 'w-full px-4 py-3 rounded-2xl border-2 border-ink text-base font-semibold text-ink bg-white placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-brand-500/30'
const LABEL = 'block text-sm font-extrabold text-ink mb-1.5'
const HINT  = 'text-sm font-semibold text-gray-600 mt-1.5'
const BTN   = 'px-5 py-3 rounded-2xl border-2 border-ink text-sm font-extrabold shadow-cartoon-sm active:translate-x-0.5 active:translate-y-0.5 active:shadow-none disabled:opacity-50 disabled:pointer-events-none transition-all duration-100'

/** Day-after email that thanks customers and asks for a Google review. */
export default function AdminReview() {
  const qc = useQueryClient()
  const { data, isError } = useQuery<ReviewSettings>({
    queryKey: ['admin', 'review'],
    queryFn: () => api.get('/admin/review').then((r) => r.data),
  })

  const [url, setUrl]         = useState('')
  const [message, setMessage] = useState('')
  const [testTo, setTestTo]   = useState('')

  useEffect(() => {
    if (!data) return
    setUrl(data.url)
    setMessage(data.message)
  }, [data])

  const link     = url.trim()
  const linkOk   = /^https:\/\/\S+\.\S+/.test(link)
  const changed  = !!data && (link !== data.url || message !== data.message)

  const save = useMutation({
    mutationFn: (enabled: boolean) => api.put('/admin/review', {
      enabled, url: link,
      message: message.trim() === data?.default_message ? null : message.trim() || null,
    }),
    onSuccess: (r) => { toast.success(r.data.message); qc.invalidateQueries({ queryKey: ['admin', 'review'] }) },
    onError: (err: any) => toast.error(err.response?.data?.message ?? 'Gagal menyimpan.'),
  })

  const test = useMutation({
    mutationFn: () => api.post('/admin/review/test', { to: testTo.trim(), url: link, message: message.trim() || null }),
    onSuccess: (r) => toast.success(r.data.message),
    onError: (err: any) => toast.error(err.response?.data?.message ?? 'Gagal mengirim contoh.', { duration: 8000 }),
  })

  return (
    <div className="max-w-2xl space-y-5">
      <div>
        <h1 className="text-2xl font-extrabold text-ink">Review Bisnis</h1>
        <p className="text-sm font-semibold text-gray-600 mt-1">Ajak customer menulis review di Google setelah mereka selesai foto.</p>
      </div>

      {isError && !data ? <p className={`${CARD} text-sm font-bold text-rose-600`}>Gagal dimuat. Coba refresh halaman.</p>
        : !data ? <div className="h-64 rounded-3xl bg-surface-subtle animate-pulse border-2 border-ink" /> : (
        <>
          <section className={CARD}>
            <div className="flex items-center justify-between gap-4">
              <div>
                <h2 className="text-lg font-extrabold text-ink">Email review {data.enabled ? 'aktif' : 'mati'}</h2>
                <p className="text-sm font-semibold text-gray-600">
                  {data.enabled ? 'Terkirim otomatis jam 10.00, sehari setelah customer check-in.'
                    : linkOk ? 'Belum ada email yang dikirim. Nyalakan kalau sudah siap.'
                    : 'Isi link review di bawah dulu, lalu nyalakan.'}
                </p>
              </div>
              <button
                type="button" role="switch" aria-checked={data.enabled} aria-label="Email review"
                disabled={save.isPending || (!data.enabled && !linkOk)} onClick={() => save.mutate(!data.enabled)}
                className={`relative shrink-0 inline-flex h-9 w-16 items-center rounded-full border-2 border-ink shadow-cartoon-sm transition-colors disabled:opacity-50 ${data.enabled ? 'bg-green-500' : 'bg-gray-300'}`}
              >
                <span className={`inline-block h-6 w-6 rounded-full bg-white border-2 border-ink transition-transform ${data.enabled ? 'translate-x-8' : 'translate-x-1'}`} />
              </button>
            </div>
            <p className="text-sm font-bold text-ink mt-4 pt-4 border-t-2 border-surface-subtle">
              {data.last_sent_at
                ? `${data.sent_30_days} email terkirim dalam 30 hari terakhir. Terakhir ${format(new Date(data.last_sent_at.replace(' ', 'T')), 'd MMMM yyyy', { locale: idLocale })}.`
                : 'Belum pernah ada email review yang terkirim.'}
            </p>
          </section>

          <form onSubmit={(e) => { e.preventDefault(); save.mutate(data.enabled) }} className={`${CARD} space-y-5`}>
            <div>
              <label htmlFor="review-url" className={LABEL}>Link review Google</label>
              <input id="review-url" type="url" value={url} onChange={(e) => setUrl(e.target.value)} placeholder="https://g.page/r/…/review" className={INPUT} autoComplete="off" />
              <p className={HINT}>Buka Google Business Profile studio kamu, pilih "Minta ulasan", lalu salin linknya ke sini.</p>
              {linkOk && (
                <a href={link} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1.5 text-sm font-extrabold text-brand-600 underline underline-offset-2 mt-2">
                  Coba buka linknya <ExternalLink className="w-4 h-4" strokeWidth={2.5} />
                </a>
              )}
            </div>
            <div>
              <label htmlFor="review-message" className={LABEL}>Isi pesan</label>
              <textarea id="review-message" rows={6} maxLength={1000} value={message} onChange={(e) => setMessage(e.target.value)} className={INPUT} />
              <p className={HINT}>
                Sapaan dengan nama customer dan tombol "Tulis Review" ditambahkan otomatis.
                {message !== data.default_message && (
                  <button type="button" onClick={() => setMessage(data.default_message)} className="ml-1 font-extrabold text-brand-600 underline underline-offset-2">Pakai teks awal</button>
                )}
              </p>
            </div>
            <button type="submit" disabled={!changed || save.isPending} className={`${BTN} w-full bg-brand-500 text-white`}>{save.isPending ? 'Menyimpan…' : 'Simpan'}</button>
          </form>

          <form onSubmit={(e) => { e.preventDefault(); test.mutate() }} className={CARD}>
            <label htmlFor="review-test" className={LABEL}>Kirim contoh ke emailmu</label>
            <div className="flex flex-col sm:flex-row gap-3">
              <input id="review-test" type="email" required value={testTo} onChange={(e) => setTestTo(e.target.value)} placeholder="email-kamu@gmail.com" className={INPUT} />
              <button type="submit" disabled={!linkOk || test.isPending} className={`${BTN} shrink-0 bg-amber-400 text-ink flex items-center justify-center gap-2`}>
                <Send className="w-4 h-4" strokeWidth={2.5} /> {test.isPending ? 'Mengirim…' : 'Kirim contoh'}
              </button>
            </div>
          </form>

          <p className="text-sm font-semibold text-gray-600">
            Yang dikirimi hanya customer yang sudah di-check-in. Customer yang sama paling sering diminta 90 hari sekali.
          </p>
        </>
      )}
    </div>
  )
}
