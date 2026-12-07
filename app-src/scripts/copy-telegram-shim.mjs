#!/usr/bin/env node
/**
 * Copy the canonical Telegram WebApp shim into a Vite build output.
 *
 * The PHP shell loads <build>/js/telegram-web-app.js, including the ?next=1
 * tester shell that serves app-next/. The shim is a protected, hand-maintained
 * file in app/js, so it is copied at build time instead of being edited,
 * duplicated in git, or served from the wrong directory.
 */
import { copyFileSync, existsSync, mkdirSync } from 'node:fs'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))
const source = resolve(here, '../../app/js/telegram-web-app.js')
const outDir = process.argv[2]

if (!outDir) {
  console.error('[copy-telegram-shim] usage: node scripts/copy-telegram-shim.mjs <build-dir>')
  process.exit(1)
}

const target = resolve(process.cwd(), outDir, 'js/telegram-web-app.js')
if (!existsSync(source)) {
  console.error(`[copy-telegram-shim] missing source ${source}`)
  process.exit(1)
}
mkdirSync(dirname(target), { recursive: true })
copyFileSync(source, target)
console.log(`[copy-telegram-shim] copied to ${join(outDir, 'js/telegram-web-app.js')}`)
