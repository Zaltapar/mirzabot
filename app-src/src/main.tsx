import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'

import { App } from './app'
import { initTelegram } from './lib/telegram'
import './styles.css'

// Fire-and-forget: the CSS fallbacks paint immediately, then the Telegram
// theme/viewport variables are applied once the host is ready.
void initTelegram()

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <App />
  </StrictMode>,
)
