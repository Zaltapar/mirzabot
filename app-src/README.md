# Mirza Mini App (frontend)

Telegram Mini App frontend for Mirza VPN, served by `app/index.php` through the
Vite manifest. Source lives in `app-src/`; the production build is committed to
`app/` (via `npm run build:app`) and served by default. Tester builds go to
`app-next/` and are served only when the shell is opened with `?next=1`.

## Stack

Vite + React 19 + TypeScript + Tailwind CSS v4, with owned shadcn-style
components, React Router, TanStack Query, Sonner and the
`@tma.js/sdk-react` Telegram host integration (raw `window.Telegram.WebApp`
fallback for old clients). API calls go through `src/lib/api.ts` to
`/api/verify` + `/api/miniapp`.

## Commands

```bash
cd app-src
npm install        # install dependencies (package-lock.json is committed)
npm run dev        # Vite dev server on http://localhost:5173
npm run build      # type-check + tester build into ../app-next
npm run build:app  # type-check + install the production build into ../app
npm run typecheck  # TypeScript only
npm run preview    # preview the built bundle
```

## Smoke test

`tests/smoke.mjs` boots the dev server, mocks the Telegram WebApp and the API,
and drives the home, services and service-detail flows in both languages with
headless Chrome. Playwright is not a dependency of this package; install it or
point `PLAYWRIGHT_MODULE` at an existing install:

```bash
PLAYWRIGHT_MODULE=/path/to/node_modules/playwright/index.mjs node tests/smoke.mjs
# optional: SMOKE_SCREENSHOTS=/tmp/shots to save screenshots
```

The build writes `manifest.json` plus hashed assets; the PHP shell reads that
manifest at runtime, so no PHP file needs editing after a build.

## Notes

- Fonts are self-hosted from `src/assets/fonts` (Vazir woff2 copied from `app/fonts`).
- RTL/LTR follows the i18n language (fa = RTL, en = LTR); layout uses logical
  CSS properties only.
- No secrets belong in this tree; the Telegram bot token stays server-side.
