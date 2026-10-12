import type { Page } from '@playwright/test'

import { CSRF_COOKIE } from '../src/api/cookies'

/**
 * The auth cookie names the suite inspects. The server derives them from `app.cookie_prefix`
 * (ADR-0059); the SPA's copy of the CSRF name lives in src/api/cookies.ts and is re-exported
 * here rather than spelled out a third time.
 */
export { CSRF_COOKIE }

/**
 * The double-submit CSRF value of a page's session, decoded as the SPA's readCsrfCookie()
 * decodes it. Read here, on the Node side, and passed into `page.evaluate()` as a value: that
 * callback runs in the browser, so otherwise every spec would parse document.cookie itself.
 * Empty before sign-in, which the server then refuses as it would refuse the SPA.
 */
export async function csrfToken(page: Page): Promise<string> {
  const cookie = (await page.context().cookies(page.url())).find((c) => c.name === CSRF_COOKIE)
  return cookie ? decodeURIComponent(cookie.value) : ''
}

/** HttpOnly: the suite sees it in Set-Cookie and in the browser context, never in document.cookie. */
export const ACCESS_COOKIE = '__Host-frische_at'
