// Google Analytics behind an explicit opt-in: gtag.js is fetched only after the visitor
// accepts, so nothing reaches Google and no _ga cookie is set before consent.
// Kept free of Vue so scripts/analytics.test.mjs can run it under plain Node.

export const GA_ID = 'G-BC7D2DYJ8P'

// Google's documented switch: while true, gtag.js sends nothing for this ID, cookieless
// Consent Mode pings included.
const DISABLE = `ga-disable-${GA_ID}`

type GtagWindow = Window & { dataLayer?: unknown[]; gtag?: (...args: unknown[]) => void; [DISABLE]?: boolean }
let loaded = false

/** Starts measuring: loads gtag.js once with analytics storage granted, or resumes after a withdrawal. */
export function grantAnalytics() {
  const w = window as GtagWindow
  if (loaded) {
    w[DISABLE] = false
    w.gtag?.('consent', 'update', { analytics_storage: 'granted' })
    return
  }
  loaded = true
  w.dataLayer = w.dataLayer || []
  // gtag.js reads Arguments objects from the dataLayer, not arrays.
  w.gtag = function () {
    // eslint-disable-next-line prefer-rest-params
    w.dataLayer!.push(arguments)
  }
  w.gtag('consent', 'default', { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied' })
  w.gtag('consent', 'update', { analytics_storage: 'granted' })
  w.gtag('js', new Date())
  w.gtag('config', GA_ID)
  const script = document.createElement('script')
  script.async = true
  script.src = `https://www.googletagmanager.com/gtag/js?id=${GA_ID}`
  document.head.append(script)
}

/** Stops measuring after an earlier grant in this page view. */
export function withdrawAnalytics() {
  if (!loaded) return
  // Withdrawn after granting: stop every hit and storage, and drop the cookies GA set on this
  // host or a parent domain.
  const w = window as GtagWindow
  w[DISABLE] = true
  w.gtag?.('consent', 'update', { analytics_storage: 'denied' })
  const parts = location.hostname.split('.')
  for (const name of document.cookie.split(';').map((c) => c.split('=')[0].trim()).filter((n) => n.startsWith('_ga'))) {
    for (let i = 0; i < parts.length; i++) {
      document.cookie = `${name}=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/; domain=${parts.slice(i).join('.')}`
    }
    document.cookie = `${name}=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/`
  }
}
