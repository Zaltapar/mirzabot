import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'

import { App } from './app'
import { normalizeAppLocation } from './lib/app-path'
import { initTelegram } from './lib/telegram'
import './styles.css'

// /app/index.php and /app/ are the same shell; normalize before the router reads it.
normalizeAppLocation()

// Fire-and-forget: the CSS fallbacks paint immediately, then the Telegram
// theme/viewport variables are applied once the host is ready.
void initTelegram()

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <App />
  </StrictMode>,
)
