import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// The PHP shell (app/index.php) reads app-next/manifest.json at runtime and
// prefixes the entry asset paths itself, so every emitted URL stays relative.
export default defineConfig({
  base: './',
  plugins: [react(), tailwindcss()],
  build: {
    outDir: '../app-next',
    emptyOutDir: true,
    manifest: 'manifest.json',
  },
})
