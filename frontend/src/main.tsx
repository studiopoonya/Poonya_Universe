import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import './index.css'
import App from './App.tsx'

// Pages load as separate files whose names change on every deploy. A tab opened before a deploy
// asks for files that no longer exist: reload once to get the new version instead of a blank page.
window.addEventListener('vite:preloadError', (event) => {
  try {
    const last = Number(sessionStorage.getItem('chunk-reload-at') ?? 0)
    if (Date.now() - last < 10_000) return // just reloaded and it still fails: don't loop
    sessionStorage.setItem('chunk-reload-at', String(Date.now()))
  } catch { /* storage blocked: reload anyway */ }
  event.preventDefault()
  window.location.reload()
})

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <App />
  </StrictMode>,
)
