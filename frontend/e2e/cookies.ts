/**
 * The auth cookie names the suite inspects. The server derives them from `app.cookie_prefix`
 * (ADR-0059); the SPA's copy of the CSRF name lives in src/api/cookies.ts and is re-exported
 * here rather than spelled out a third time.
 *
 * A name used inside `page.evaluate()` must be passed in as an argument: that callback runs in
 * the browser, where the imports of this file do not exist.
 */
export { CSRF_COOKIE } from '../src/api/cookies'

/** HttpOnly: the suite sees it in Set-Cookie and in the browser context, never in document.cookie. */
export const ACCESS_COOKIE = '__Host-frische_at'
