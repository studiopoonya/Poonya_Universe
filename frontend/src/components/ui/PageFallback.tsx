/** Shown while a lazily loaded page's code downloads. */
export default function PageFallback() {
  return (
    <div className="min-h-[50vh] grid place-items-center">
      <div className="w-8 h-8 rounded-full border-[3px] border-brand-200 border-t-brand-500 animate-spin" />
    </div>
  )
}
