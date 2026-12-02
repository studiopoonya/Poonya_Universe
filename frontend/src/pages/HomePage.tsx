import { useEffect } from 'react'
import { motion } from 'framer-motion'
import { Link } from 'react-router-dom'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import api from '@/lib/axios'
import { studiosQuery } from '@/hooks/useStudios'
import StudioScene from '@/components/home/StudioScene'

// Only show the count once it's big enough to be convincing
const SOCIAL_PROOF_MIN = 10

const RIBBON = ['📸 Booth pribadi', '💡 Pencahayaan pro', '⚡ Hasil instan', '💳 Bayar online', '🎉 Ajak bestie', '✨ Langsung jepret']

export default function HomePage() {
  const queryClient = useQueryClient()
  const { data: stats } = useQuery<{ sessions_this_week: number }>({
    queryKey: ['public-stats'],
    queryFn: () => api.get('/stats').then((r) => r.data),
    staleTime: 5 * 60 * 1000,
  })
  const sessions = stats?.sessions_this_week ?? 0

  // Most visitors tap "Book" next: fetch that page's code and the studio list while they read
  useEffect(() => {
    const t = setTimeout(() => {
      import('@/pages/BookingPage').catch(() => {}) // only a warm-up; the real visit retries
      queryClient.prefetchQuery(studiosQuery)
    }, 800)
    return () => clearTimeout(t)
  }, [queryClient])

  return (
    <div
      className="h-full bg-surface-muted overflow-hidden flex flex-col"
      // faint dot grid so the page never reads as empty
      style={{ backgroundImage: 'radial-gradient(rgba(26,26,46,.09) 1.5px, transparent 1.5px)', backgroundSize: '22px 22px' }}
    >
      <section className="flex-1 min-h-0 w-full max-w-5xl mx-auto px-4 py-4 md:py-8 flex flex-col-reverse md:flex-row items-center justify-center gap-5 md:gap-12">
        {/* copy + CTA */}
        <div className="relative z-10 w-full md:w-auto text-center md:text-left md:flex-1 shrink-0">
          <motion.div
            initial={{ opacity: 0, y: -12, scale: 0.9 }}
            animate={{ opacity: 1, y: 0, scale: 1 }}
            transition={{ type: 'spring', stiffness: 300, damping: 20 }}
            className="hidden sm:inline-flex [@media(max-height:500px)]:hidden items-center gap-2 px-4 py-2 rounded-full bg-white border-2 border-ink shadow-cartoon-sm text-xs font-extrabold text-brand-500 uppercase tracking-wider mb-5"
          >
            ✨ Poonya Studio · Booking Online
          </motion.div>

          <motion.h1
            initial={{ opacity: 0, y: 16 }}
            animate={{ opacity: 1, y: 0 }}
            transition={{ delay: 0.08, type: 'spring', stiffness: 260, damping: 22 }}
            className="text-4xl xs:text-[2.6rem] md:text-6xl lg:text-7xl font-extrabold text-ink tracking-tight leading-[1.05]"
          >
            Foto yang{' '}
            <span className="relative inline-block">
              <span className="relative z-10 text-brand-500">Bercerita</span>
              <span className="absolute inset-x-0 bottom-1 h-3 md:h-4 bg-amber-300 border-b-2 border-ink -z-0 rounded" />
            </span>
            .
          </motion.h1>

          <motion.p
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            transition={{ delay: 0.18 }}
            className="text-gray-500 text-sm md:text-lg mt-3 md:mt-5 max-w-sm mx-auto md:mx-0 font-semibold"
          >
            Sewa booth foto per sesi, bayar online, langsung masuk tanpa ribet!
          </motion.p>

          <motion.div
            initial={{ opacity: 0, y: 12 }}
            animate={{ opacity: 1, y: 0 }}
            transition={{ delay: 0.26, type: 'spring', stiffness: 280, damping: 22 }}
            className="mt-5 md:mt-8 flex flex-wrap items-center justify-center md:justify-start gap-3"
          >
            <Link
              to="/booking"
              className="inline-flex items-center gap-2 px-7 py-3.5 md:px-8 md:py-4 rounded-2xl bg-brand-500 text-white font-extrabold text-base border-2 border-ink shadow-cartoon-lg hover:-translate-x-1 hover:-translate-y-1 hover:shadow-cartoon-xl active:translate-x-1.5 active:translate-y-1.5 active:shadow-none transition-all duration-100"
            >
              📸 Booking Sekarang
            </Link>
            <Link
              to="/cek-booking"
              className="hidden md:inline-flex items-center px-5 py-3.5 rounded-2xl bg-white text-ink font-extrabold text-sm border-2 border-ink shadow-cartoon-sm hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-cartoon transition-all duration-100"
            >
              Cek Booking
            </Link>
          </motion.div>

          {/* social proof — real confirmed sessions this week */}
          {sessions >= SOCIAL_PROOF_MIN && (
            <motion.p
              initial={{ opacity: 0 }}
              animate={{ opacity: 1 }}
              className="mt-3 md:mt-4 text-xs font-bold text-gray-400"
            >
              🌟 {sessions} sesi foto sudah dibooking minggu ini
            </motion.p>
          )}
        </div>

        {/* playful studio corner */}
        <motion.div
          initial={{ opacity: 0, scale: 0.92, rotate: 2 }}
          animate={{ opacity: 1, scale: 1, rotate: 0 }}
          transition={{ delay: 0.12, type: 'spring', stiffness: 200, damping: 20 }}
          className="aspect-square h-[min(40dvh,88vw)] md:h-[min(460px,100%)] md:flex-none shrink min-h-0 [@media(max-height:500px)]:hidden"
        >
          <StudioScene />
        </motion.div>
      </section>

      {/* ribbon */}
      <div className="shrink-0 border-t-2 border-ink bg-amber-300 overflow-hidden py-2" aria-hidden>
        <div className="flex w-max motion-safe:animate-marquee">
          {[0, 1].map((k) => (
            <p key={k} className="flex shrink-0 text-sm font-extrabold text-ink whitespace-nowrap">
              {RIBBON.map((t) => <span key={t} className="px-4">{t} <span className="text-brand-600 pl-4">✦</span></span>)}
            </p>
          ))}
        </div>
      </div>
    </div>
  )
}
