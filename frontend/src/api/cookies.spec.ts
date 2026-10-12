import { describe, expect, it } from 'vitest'

import { CSRF_COOKIE, readCsrfCookie } from './cookies'

/**
 * The SPA's copy of the CSRF cookie name. The server derives it from `app.cookie_prefix`
 * (ADR-0059) and AuthenticationFlowTest pins the same literal on that side.
 */
describe('CSRF cookie', () => {
  it('is the name the server sets', () => {
    expect(CSRF_COOKIE).toBe('__Host-frische_csrf')
  })

  it('reads nothing before sign-in, and nothing from a cookie that merely looks alike', () => {
    expect(readCsrfCookie()).toBeNull()

    // __Host- requires Secure and Path=/; a DOM that enforces the prefix rules drops the
    // cookie otherwise, which is the same reason the real cookies are set that way.
    document.cookie = '__Host-other_csrf=not-ours; path=/; secure'
    document.cookie = 'x__Host-frische_csrf=not-ours-either; path=/; secure'

    expect(readCsrfCookie()).toBeNull()
  })

  it('reads the value the server set, decoded', () => {
    document.cookie = '__Host-frische_csrf=a%2Fb; path=/; secure'

    expect(readCsrfCookie()).toBe('a/b')
  })
})
