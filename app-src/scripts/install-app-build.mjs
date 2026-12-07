#!/usr/bin/env node
/**
 * Install a Vite build from ../app-build-tmp into ../app.
 *
 * The PHP shell (app/index.php) reads app/manifest.json at runtime, so only the
 * hashed build output is copied. Files that are not build output are never
 * touched: index.php, .htaccess, version, js/telegram-web-app.js and the
 * asset-directory .htaccess guards stay exactly as they are.
 *
 * Order matters: new assets are copied first, then the manifest is swapped,
 * then stale assets are pruned. The served app therefore never points at a
 * missing file, even if this script is interrupted.
 */
import {
  cpSync,
  existsSync,
  mkdirSync,
  readFileSync,
  readdirSync,
  renameSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs'
import { dirname, join, relative, resolve, sep } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))
const srcRoot = resolve(here, '..')
const repoRoot = resolve(srcRoot, '..')
const buildDir = join(repoRoot, 'app-build-tmp')
const appDir = join(repoRoot, 'app')
const assetsDir = join(appDir, 'assets')

/** Files the PHP shell and Telegram SDK depend on; never removed or replaced. */
const protectedFiles = ['index.php', '.htaccess', 'version', 'js/telegram-web-app.js']

function fail(message) {
  console.error(`[install-app-build] ${message}`)
  process.exit(1)
}

function isFile(path) {
  try {
    return statSync(path).isFile()
  } catch {
    return false
  }
}

const manifestPath = join(buildDir, 'manifest.json')
if (!isFile(manifestPath)) {
  fail(`no build found at ${buildDir} (missing manifest.json) - run vite build first`)
}

let manifest
try {
  manifest = JSON.parse(readFileSync(manifestPath, 'utf8'))
} catch (error) {
  fail(`invalid ${manifestPath}: ${error.message}`)
}
if (manifest === null || typeof manifest !== 'object' || Array.isArray(manifest)) {
  fail(`${manifestPath} is not a Vite manifest object`)
}

/** Every file the manifest can point at: entry/chunk files, CSS and assets. */
const referenced = new Set()
for (const entry of Object.values(manifest)) {
  if (entry === null || typeof entry !== 'object') continue
  if (typeof entry.file === 'string') referenced.add(entry.file)
  for (const key of ['css', 'assets']) {
    if (!Array.isArray(entry[key])) continue
    for (const file of entry[key]) {
      if (typeof file === 'string') referenced.add(file)
    }
  }
}
if (referenced.size === 0) {
  fail(`${manifestPath} references no files`)
}

const protectedPaths = new Set(protectedFiles.map((rel) => resolve(appDir, rel)))
protectedPaths.add(resolve(assetsDir, '.htaccess'))

for (const rel of referenced) {
  const normalized = rel.split('/').join(sep)
  const sourcePath = resolve(buildDir, normalized)
  const destination = resolve(appDir, normalized)
  if (sourcePath === buildDir || !sourcePath.startsWith(buildDir + sep)) {
    fail(`manifest references a path outside the build: ${rel}`)
  }
  if (destination === appDir || !destination.startsWith(appDir + sep)) {
    fail(`manifest references a path outside app/: ${rel}`)
  }
  if (protectedPaths.has(destination)) {
    fail(`manifest would overwrite a protected file: ${rel}`)
  }
  if (!isFile(sourcePath)) {
    fail(`manifest references a missing build output: ${rel}`)
  }
}

for (const rel of protectedFiles) {
  if (!isFile(join(appDir, rel))) {
    fail(`refusing to install: protected file app/${rel} is missing`)
  }
}

// 1. Copy the new hashed assets in, keeping anything currently served valid.
for (const rel of referenced) {
  const normalized = rel.split('/').join(sep)
  const destination = join(appDir, normalized)
  mkdirSync(dirname(destination), { recursive: true })
  cpSync(join(buildDir, normalized), destination)
}

// 2. Swap the manifest atomically so the shell picks up the new entry.
const manifestTmp = join(appDir, '.manifest.json.tmp')
writeFileSync(manifestTmp, readFileSync(manifestPath))
renameSync(manifestTmp, join(appDir, 'manifest.json'))

// 3. Prune stale hashed assets (and old build leftovers) from app/assets/.
// Recurses so a future nested assets/<dir>/ layout is never deleted wholesale.
let pruned = 0
const pruneAssets = (dir) => {
  for (const dirent of readdirSync(dir, { withFileTypes: true })) {
    const full = join(dir, dirent.name)
    if (full === resolve(assetsDir, '.htaccess')) continue
    if (dirent.isDirectory()) {
      pruneAssets(full)
      if (readdirSync(full).length === 0) rmSync(full, { recursive: true, force: true })
      continue
    }
    const rel = relative(appDir, full).split(sep).join('/')
    if (dirent.isFile() && referenced.has(rel)) continue
    rmSync(full, { recursive: true, force: true })
    pruned++
  }
}
if (existsSync(assetsDir)) pruneAssets(assetsDir)

// 4. Drop the temporary build tree; it is reproducible from app-src.
rmSync(buildDir, { recursive: true, force: true })

console.log(
  `[install-app-build] installed ${referenced.size} manifest files into app/` +
    (pruned > 0 ? `, pruned ${pruned} stale item(s)` : ''),
)
console.log(`[install-app-build] manifest: ${relative(repoRoot, join(appDir, 'manifest.json'))}`)
