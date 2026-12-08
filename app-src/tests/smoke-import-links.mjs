#!/usr/bin/env node
/**
 * Unit smoke test for the VPN client import links and subscription-link
 * hardening. No browser or dev server needed: Node's type stripping imports
 * the TypeScript sources directly.
 *
 * The Happ contract is the interesting one: Happ consumes the tail of
 * happ://add/<url> verbatim, so the subscription URL must never be encoded.
 */
import assert from 'node:assert/strict'

import { IMPORT_CLIENTS } from '../src/lib/import-links.ts'
import { safeSubscriptionLink } from '../src/lib/subscription-link.ts'

const byId = (id) => {
  const client = IMPORT_CLIENTS.find((item) => item.id === id)
  assert.ok(client, `missing import client ${id}`)
  return client
}

const plain = 'https://sub.example.com/alpha'

// Plain URL: the Happ tail is the raw subscription URL, not an encoded one.
assert.equal(byId('happ').build(plain), `happ://add/${plain}`)

// Edge URLs with ?&=%# and Unicode/spaces. A single encode happens to be
// lossless for some of them, but the contract is the raw tail, so pin that.
const edgeUrls = [
  'https://sub.example.com/sub?token=abc&flag=1&pct=%25#frag',
  'https://sub.example.com/sub?next=https%3A%2F%2Fexample.com%2Fa%3Fb%3Dc%26d%3De#a%23b',
  'https://sub.example.com/اشتراک?name=کاربر&x=ü#بخش',
  'https://sub.example.com/path with spaces/?q=a b&r=%20#hash with space',
]
for (const url of edgeUrls) {
  assert.equal(byId('happ').build(url), `happ://add/${url}`, `Happ tail must stay raw for ${url}`)
}

// The other client links keep their own schemes and encoding (literal
// expectations so the suite cannot mirror the implementation).
assert.equal(
  byId('v2rayng').build(plain),
  'v2rayng://install-sub?url=https%3A%2F%2Fsub.example.com%2Falpha&name=ZaltiVPN',
)
assert.equal(byId('streisand').build(plain), 'streisand://import/https%3A%2F%2Fsub.example.com%2Falpha')
assert.equal(byId('hiddify').build(plain), 'hiddify://import/https://sub.example.com/alpha#ZaltiVPN')
assert.equal(
  byId('singbox').build(plain),
  'sing-box://import-remote-profile?url=https%3A%2F%2Fsub.example.com%2Falpha#ZaltiVPN',
)

// Subscription links are panel-supplied: only absolute http(s) URLs pass, and
// the original string (not the URL-normalized one) is returned.
assert.equal(safeSubscriptionLink(plain), plain)
assert.equal(safeSubscriptionLink('http://sub.example.com/alpha'), 'http://sub.example.com/alpha')
assert.equal(
  safeSubscriptionLink('HTTPS://sub.example.com/alpha'),
  'HTTPS://sub.example.com/alpha',
  'scheme matching must be case-insensitive',
)
assert.equal(safeSubscriptionLink(`  ${plain}  `), plain)
assert.equal(safeSubscriptionLink(edgeUrls[2]), edgeUrls[2])
assert.equal(safeSubscriptionLink(''), '')
assert.equal(safeSubscriptionLink('   '), '')
for (const bad of [
  'javascript:alert(1)',
  'data:text/html,<script>alert(1)</script>',
  'file:///etc/passwd',
  'tg://resolve?domain=evil',
  '/relative/path',
  'sub.example.com/no-scheme',
  'not a url',
]) {
  assert.equal(safeSubscriptionLink(bad), '', `unsafe subscription link must be rejected: ${bad}`)
}

console.log('ok   Happ keeps the raw tail; unsafe subscription links are rejected')
