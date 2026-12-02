import { useLayoutEffect, useRef, useState } from 'react'
import { AnimatePresence, motion, useReducedMotion } from 'framer-motion'
import { useQuery } from '@tanstack/react-query'
import { studiosQuery } from '@/hooks/useStudios'
import type { Studio } from '@/types'

const INK = '#1A1A2E'

/** The scene is laid out at this size and scaled as a whole, so it looks the same on every screen. */
const DESIGN = 400

// Shown on the wall until the real studios load (or if there are none)
const FALLBACK = [
  { name: 'Minimalist', color: '#6366F1' },
  { name: 'Aesthetic', color: '#F59E0B' },
  { name: 'Moody', color: '#7C3AED' },
]
const FACES = ['😄', '🥰', '😎', '🤪', '😆', '🤩']

// Where the wall photos hang (% of the scene) and how they tilt
const WALL = [
  { left: '6%', top: '20%', rotate: -8 },
  { left: '30%', top: '11%', rotate: 4 },
  { left: '54%', top: '22%', rotate: -3 },
]
// Spots new snapshots land on, cycled in order
const SPOTS = [
  { left: '6%', top: '52%', rotate: 9 },
  { left: '28%', top: '40%', rotate: -6 },
  { left: '15%', top: '66%', rotate: -12 },
  { left: '44%', top: '58%', rotate: 7 },
]

function Polaroid({ color, label, face, photo, size = 'md' }: {
  color: string; label: string; face: string; photo?: string; size?: 'sm' | 'md'
}) {
  const w = size === 'sm' ? 'w-20' : 'w-24'
  return (
    <div className={`${w} bg-white border-2 border-ink rounded-md p-1 pb-0 shadow-cartoon-sm`}>
      <div
        className="aspect-square rounded-sm border-2 border-ink grid place-items-center text-3xl overflow-hidden"
        style={{ background: `linear-gradient(150deg, ${color}66, ${color})` }}
      >
        {photo ? <img src={photo} alt="" className="w-full h-full object-cover" draggable={false} /> : face}
      </div>
      <p className="text-[10px] font-extrabold text-ink text-center truncate py-1">{label}</p>
    </div>
  )
}

function Bulb({ on }: { on: boolean }) {
  return (
    <svg viewBox="0 0 60 92" className="w-14 drop-shadow-sm" aria-hidden>
      <rect x="19" y="2" width="22" height="20" rx="4" fill="#4B4B6B" stroke={INK} strokeWidth="3" />
      <path d="M22 13h16M22 18h16" stroke={INK} strokeWidth="2" />
      <path
        d="M21 22h18v6c0 4 14 10 14 25a23 23 0 1 1-46 0c0-15 14-21 14-25z"
        fill={on ? '#FDE68A' : '#E5E7EB'} stroke={INK} strokeWidth="3" style={{ transition: 'fill .3s' }}
      />
      <path d="M23 54q3.5-8 7 0t7 0" fill="none" stroke={on ? '#F59E0B' : '#9CA3AF'} strokeWidth="3" strokeLinecap="round" />
      <path d="M17 47a13 13 0 0 1 6-10" fill="none" stroke="#fff" strokeWidth="3.5" strokeLinecap="round" opacity=".8" />
    </svg>
  )
}

function Camera() {
  return (
    <svg viewBox="0 0 120 156" className="w-full h-full" aria-hidden>
      {/* tripod */}
      <path d="M60 86 24 152M60 86l36 66M60 86v66" stroke={INK} strokeWidth="5" strokeLinecap="round" />
      <rect x="50" y="82" width="20" height="10" rx="3" fill="#4B4B6B" stroke={INK} strokeWidth="3" />
      {/* body */}
      <rect x="36" y="16" width="32" height="18" rx="5" fill="#F472B6" stroke={INK} strokeWidth="4" />
      <rect x="20" y="20" width="12" height="9" rx="3" fill="#FDE68A" stroke={INK} strokeWidth="3" />
      <rect x="12" y="28" width="96" height="58" rx="13" fill="#7C3AED" stroke={INK} strokeWidth="4" />
      <rect x="12" y="44" width="96" height="10" fill="#6D28D9" />
      <rect x="12" y="28" width="96" height="58" rx="13" fill="none" stroke={INK} strokeWidth="4" />
      <rect x="84" y="35" width="16" height="10" rx="3" fill="#FDE68A" stroke={INK} strokeWidth="3" />
      {/* lens */}
      <circle cx="56" cy="57" r="23" fill="#fff" stroke={INK} strokeWidth="4" />
      <circle cx="56" cy="57" r="14" fill={INK} />
      <circle cx="56" cy="57" r="7" fill="#4B4B6B" />
      <circle cx="51" cy="52" r="4" fill="#fff" />
    </svg>
  )
}

/**
 * The homepage's playful photo-studio corner: a swinging bulb that switches the studio
 * light, a camera that takes snapshots, and the real studios pinned to the wall.
 */
export default function StudioScene() {
  const reduce = useReducedMotion()
  const { data: studios = [] } = useQuery(studiosQuery)
  const [lightOn, setLightOn] = useState(true)
  const [flash, setFlash] = useState(0)
  const [shots, setShots] = useState<{ id: number; spot: number }[]>([])
  const frame = useRef<HTMLDivElement>(null)
  const shotId = useRef(0)
  const [scale, setScale] = useState(1)

  useLayoutEffect(() => {
    const el = frame.current
    if (!el) return
    setScale(el.clientWidth / DESIGN)
    const ro = new ResizeObserver(([e]) => setScale(e.contentRect.width / DESIGN))
    ro.observe(el)
    return () => ro.disconnect()
  }, [])

  const wall: { name: string; color: string; photo?: string }[] = studios.length
    ? studios.slice(0, 3).map((s: Studio) => ({ name: s.name.split(' — ')[0], color: s.color, photo: s.thumbnail_url }))
    : FALLBACK

  const snap = () => {
    setFlash((f) => f + 1)
    setLightOn(true)
    // Keep the four newest; each lands on the next spot
    setShots((s) => [...s, { id: ++shotId.current, spot: (s.length ? s[s.length - 1].spot + 1 : 0) }].slice(-SPOTS.length))
  }

  const bob = (i: number) => reduce ? {} : {
    animate: { y: [0, -5, 0] },
    transition: { duration: 3.2 + i * 0.6, repeat: Infinity, ease: 'easeInOut' as const },
  }

  return (
    <div ref={frame} className="relative w-full h-full rounded-[2rem] border-2 border-ink shadow-cartoon-lg overflow-hidden bg-gradient-to-br from-brand-100 via-pink-100 to-amber-100 select-none">
      <div className="absolute left-0 top-0 origin-top-left" style={{ width: DESIGN, height: DESIGN, transform: `scale(${scale})` }}>
      {/* paper backdrop sweeping onto the floor */}
      <div className="absolute inset-x-[6%] top-[6%] bottom-[18%] rounded-t-[1.6rem] bg-surface-muted/80 border-2 border-ink/15" />
      <div className="absolute inset-x-0 bottom-0 h-[20%] bg-[#F3D9C4] border-t-2 border-ink" />
      <div className="absolute inset-x-0 bottom-[8%] h-[3px] bg-ink/10" />

      {/* sparkles */}
      {[['82%', '9%', '✦', 0], ['8%', '8%', '✧', 1.2], ['90%', '48%', '✧', .6], ['52%', '36%', '✦', 1.8]].map(([l, t, c, d]) => (
        <motion.span
          key={`${l}${t}`}
          className="absolute text-brand-500 text-xl font-black"
          style={{ left: l as string, top: t as string }}
          animate={reduce ? undefined : { opacity: [0.2, 1, 0.2], scale: [0.8, 1.15, 0.8] }}
          transition={{ duration: 2.4, repeat: Infinity, delay: d as number }}
        >{c}</motion.span>
      ))}

      {/* studios pinned to the wall */}
      {wall.map((s, i) => (
        <motion.div key={s.name + i} className="absolute" style={{ left: WALL[i].left, top: WALL[i].top }} {...bob(i)}>
          <div style={{ transform: `rotate(${WALL[i].rotate}deg)` }}>
            <span className="absolute -top-1.5 left-1/2 -translate-x-1/2 w-3 h-3 rounded-full bg-pink-400 border-2 border-ink z-10" />
            <Polaroid color={s.color} label={s.name} face={FACES[i]} photo={s.photo} size="sm" />
          </div>
        </motion.div>
      ))}

      {/* snapshots from the camera */}
      <AnimatePresence>
        {shots.map((shot, i) => {
          const p = SPOTS[shot.spot % SPOTS.length]
          return (
            <motion.div
              key={shot.id}
              className="absolute z-20"
              style={{ left: p.left, top: p.top }}
              initial={{ opacity: 0, scale: 0.2, x: 120, y: 60, rotate: 0 }}
              animate={{ opacity: 1, scale: 1, x: 0, y: 0, rotate: p.rotate }}
              exit={{ opacity: 0, scale: 0.6, y: 30 }}
              transition={{ type: 'spring', stiffness: 220, damping: 16 }}
            >
              <Polaroid color={['#F472B6', '#F59E0B', '#6366F1', '#10B981'][shot.spot % 4]} label="Cheese! 📸" face={FACES[(shot.spot + 3) % FACES.length]} />
              <span className="sr-only">Foto ke-{i + 1}</span>
            </motion.div>
          )
        })}
      </AnimatePresence>

      {/* lights off: the studio goes dusky */}
      <div
        className="absolute inset-0 z-30 pointer-events-none bg-ink transition-opacity duration-500"
        style={{ opacity: lightOn ? 0 : 0.55 }}
      />

      {/* hanging bulb — tap to switch the studio light */}
      <motion.button
        type="button"
        onClick={() => setLightOn((v) => !v)}
        aria-label={lightOn ? 'Matikan lampu studio' : 'Nyalakan lampu studio'}
        aria-pressed={lightOn}
        className="absolute z-40 top-0 right-[7%] flex flex-col items-center cursor-pointer focus-visible:outline-none group"
        style={{ originY: 0 }}
        animate={reduce ? undefined : { rotate: [-5, 5, -5] }}
        transition={{ duration: 3.6, repeat: Infinity, ease: 'easeInOut' }}
        whileTap={{ scale: 0.92 }}
      >
        <span className="w-[3px] h-14 bg-ink" />
        <span className="relative">
          <span
            className="absolute left-1/2 top-[62%] -translate-x-1/2 -translate-y-1/2 w-36 h-36 rounded-full transition-opacity duration-500 pointer-events-none"
            style={{ background: 'radial-gradient(circle, rgba(253,230,138,.85), rgba(253,230,138,0) 65%)', opacity: lightOn ? 1 : 0 }}
          />
          <span className="relative block group-focus-visible:ring-4 group-focus-visible:ring-brand-500 rounded-full">
            <Bulb on={lightOn} />
          </span>
        </span>
      </motion.button>

      {!lightOn && (
        <motion.p
          initial={{ opacity: 0, y: 6 }} animate={{ opacity: 1, y: 0 }}
          className="absolute z-40 left-[5%] bottom-[5%] text-ink text-sm font-extrabold bg-white border-2 border-ink rounded-full px-3 py-1 shadow-cartoon-sm pointer-events-none"
        >
          Psst… nyalakan lampunya lagi 💡
        </motion.p>
      )}

      {/* camera — tap to take a snapshot */}
      <motion.button
        type="button"
        onClick={snap}
        aria-label="Ambil foto"
        className="absolute z-40 right-[5%] bottom-[3%] w-[30%] aspect-[120/156] cursor-pointer rounded-2xl focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-brand-500"
        whileHover={reduce ? undefined : { rotate: -3, y: -3 }}
        whileTap={{ scale: 0.9 }}
      >
        <Camera />
        <span className="absolute -top-3 -left-10 whitespace-nowrap text-xs font-extrabold bg-white border-2 border-ink rounded-full px-2 py-0.5 shadow-cartoon-sm rotate-[-8deg]">
          Klik aku! 📸
        </span>
      </motion.button>

      {/* camera flash */}
      <AnimatePresence>
        {flash > 0 && (
          <motion.div
            key={flash}
            className="absolute inset-0 z-50 bg-white pointer-events-none"
            initial={{ opacity: 0.95 }} animate={{ opacity: 0 }} exit={{ opacity: 0 }}
            transition={{ duration: reduce ? 0.15 : 0.45 }}
          />
        )}
      </AnimatePresence>
      </div>
    </div>
  )
}
