// The visitor's analytics choice: stored per browser, asked for once, changeable through
// "Cookie settings". analytics.ts does the measuring.
import { ref } from 'vue'
import { grantAnalytics, withdrawAnalytics } from './analytics'

const KEY = 'bb-analytics-consent'

/** Whether the consent banner is shown. */
export const consentOpen = ref(false)

/** Reopens the banner so a visitor can change an earlier choice. */
export function openConsent() {
  consentOpen.value = true
}

function stored(): string | null {
  try {
    return localStorage.getItem(KEY)
  } catch {
    return null
  }
}

/** Client start: restores a stored choice, or asks. */
export function initConsent() {
  const choice = stored()
  if (choice === 'granted') grantAnalytics()
  else if (choice !== 'denied') consentOpen.value = true
}

export function setConsent(granted: boolean) {
  try {
    localStorage.setItem(KEY, granted ? 'granted' : 'denied')
  } catch {
    // No storage: the choice holds for this page view only.
  }
  consentOpen.value = false
  if (granted) grantAnalytics()
  else withdrawAnalytics()
}
