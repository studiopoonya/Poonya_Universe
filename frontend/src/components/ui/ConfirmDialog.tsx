import { useEffect, useState } from 'react'
import { AnimatePresence, motion } from 'framer-motion'
import { CircleHelp, TriangleAlert } from 'lucide-react'

interface Options {
  title: string
  text?: string
  /** What the confirm button does, e.g. "Hapus promo" */
  action: string
  /** Red: deletes something or can't be undone */
  danger?: boolean
}

type Pending = Options & { resolve: (ok: boolean) => void }

let show: ((p: Pending) => void) | null = null

/** Our own version of window.confirm(): `if (await confirmDialog({ … })) …` */
export const confirmDialog = (options: Options): Promise<boolean> =>
  new Promise((resolve) => (show ? show({ ...options, resolve }) : resolve(false)))

/** Draws the dialog; mounted once in the admin layout. */
export function ConfirmHost() {
  const [pending, setPending] = useState<Pending | null>(null)

  useEffect(() => {
    show = setPending
    return () => { show = null }
  }, [])

  const close = (ok: boolean) => { pending?.resolve(ok); setPending(null) }

  useEffect(() => {
    if (!pending) return
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') close(false) }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  })

  return (
    <AnimatePresence>
      {pending && (
        <div className="fixed inset-0 z-[60] flex items-center justify-center p-4 bg-ink/40 backdrop-blur-sm">
          <motion.div
            role="alertdialog" aria-modal="true" aria-labelledby="confirm-title" aria-describedby="confirm-text"
            initial={{ opacity: 0, scale: 0.9, y: 16 }} animate={{ opacity: 1, scale: 1, y: 0 }} exit={{ opacity: 0, scale: 0.9, y: 16 }}
            transition={{ type: 'spring', stiffness: 380, damping: 30 }}
            className="bg-white rounded-3xl border-2 border-ink shadow-cartoon-xl w-full max-w-sm max-h-full overflow-y-auto p-6 text-center"
          >
            <div className={`w-14 h-14 rounded-2xl border-2 border-ink shadow-cartoon-sm flex items-center justify-center mx-auto mb-4 ${pending.danger ? 'bg-red-100' : 'bg-brand-50'}`}>
              {pending.danger
                ? <TriangleAlert className="w-7 h-7 text-red-600" strokeWidth={2.5} />
                : <CircleHelp className="w-7 h-7 text-brand-600" strokeWidth={2.5} />}
            </div>
            <p id="confirm-title" className="font-extrabold text-ink text-lg [overflow-wrap:anywhere]">{pending.title}</p>
            <p id="confirm-text" className="text-sm font-semibold text-gray-600 mt-2 mb-6 [overflow-wrap:anywhere]">{pending.text}</p>
            <div className="flex gap-3">
              <button
                type="button" autoFocus onClick={() => close(false)}
                className="flex-1 py-3 rounded-2xl border-2 border-ink text-sm font-extrabold text-ink bg-white shadow-cartoon-sm active:translate-x-0.5 active:translate-y-0.5 active:shadow-none transition-all duration-100"
              >Batal</button>
              <button
                type="button" onClick={() => close(true)}
                className={`flex-1 py-3 px-2 rounded-2xl border-2 border-ink text-sm font-extrabold text-white shadow-cartoon-sm active:translate-x-0.5 active:translate-y-0.5 active:shadow-none transition-all duration-100 ${pending.danger ? 'bg-red-600' : 'bg-brand-500'}`}
              >{pending.action}</button>
            </div>
          </motion.div>
        </div>
      )}
    </AnimatePresence>
  )
}
