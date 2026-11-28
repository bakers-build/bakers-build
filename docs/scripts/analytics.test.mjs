// node --test docs/scripts/analytics.test.mjs
// Consent changes within one page view, observed where gtag.js looks: the loaded script,
// the dataLayer consent commands and Google's documented `ga-disable-<ID>` switch.
import assert from 'node:assert/strict'
import { beforeEach, test } from 'node:test'

const ID = 'G-BC7D2DYJ8P'
const DISABLE = `ga-disable-${ID}`
let scripts
let fresh = 0

beforeEach(() => {
  scripts = []
  const jar = new Map()
  globalThis.window = globalThis
  delete globalThis.dataLayer
  delete globalThis.gtag
  delete globalThis[DISABLE]
  globalThis.location = { hostname: 'bakers.build' }
  globalThis.document = {
    head: { append: (el) => scripts.push(el) },
    createElement: () => ({}),
    get cookie() {
      return [...jar].map(([k, v]) => `${k}=${v}`).join('; ')
    },
    set cookie(line) {
      const [pair] = line.split(';')
      const [k, v] = pair.split('=')
      if (/expires=Thu, 01 Jan 1970/.test(line)) jar.delete(k.trim())
      else jar.set(k.trim(), v)
    },
  }
})

// A new module instance per test: the loaded state lives for one page view.
const analytics = () => import(`../.vitepress/theme/components/analytics.ts?view=${++fresh}`)

/** The analytics_storage value of the newest consent command gtag.js would apply. */
function analyticsStorage() {
  const consent = globalThis.dataLayer.map((a) => Array.from(a)).filter(([cmd]) => cmd === 'consent')
  return consent.at(-1)[2].analytics_storage
}

test('accepting loads gtag.js once with analytics granted', async () => {
  const { grantAnalytics } = await analytics()
  grantAnalytics()
  assert.equal(scripts.length, 1)
  assert.match(scripts[0].src, new RegExp(`id=${ID}$`))
  assert.equal(analyticsStorage(), 'granted')
  assert.notEqual(globalThis[DISABLE], true)
})

test('declining without an earlier accept loads nothing', async () => {
  const { withdrawAnalytics } = await analytics()
  withdrawAnalytics()
  assert.equal(scripts.length, 0)
  assert.equal(globalThis.dataLayer, undefined)
})

test('declining after accepting stops every hit and drops the _ga cookies', async () => {
  const { grantAnalytics, withdrawAnalytics } = await analytics()
  grantAnalytics()
  document.cookie = '_ga=GA1.1.1; path=/'
  document.cookie = `_ga_${ID.slice(2)}=GS1.1; path=/`
  withdrawAnalytics()
  assert.equal(globalThis[DISABLE], true)
  assert.equal(analyticsStorage(), 'denied')
  assert.doesNotMatch(document.cookie, /_ga/)
})

test('accepting again after declining resumes measuring without a second script', async () => {
  const { grantAnalytics, withdrawAnalytics } = await analytics()
  grantAnalytics()
  withdrawAnalytics()
  grantAnalytics()
  assert.equal(scripts.length, 1)
  assert.equal(globalThis[DISABLE], false)
  assert.equal(analyticsStorage(), 'granted')
})
