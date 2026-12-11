import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { disableMfa, eraseMyAccount } from './auth'

/**
 * The two requests that ask for the current password again (ADR-0052). The server reads the
 * credentials from the JSON body of a DELETE, so the client has to send one.
 */
function lastRequest(): { url: string; init: RequestInit } {
  const call = vi.mocked(fetch).mock.calls.at(-1)
  expect(call).toBeDefined()
  return { url: String(call![0]), init: (call![1] ?? {}) as RequestInit }
}

describe('re-authenticated requests', () => {
  beforeEach(() => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(null, { status: 204 })))
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('sends the password and the code with the request to disable the second factor', async () => {
    await disableMfa('current-password', '123456')

    const { url, init } = lastRequest()
    expect(url).toBe('/api/v1/account/mfa')
    expect(init.method).toBe('DELETE')
    expect(JSON.parse(String(init.body))).toEqual({ password: 'current-password', code: '123456' })
    expect(new Headers(init.headers).get('Content-Type')).toBe('application/json')
  })

  it('sends the password alone when the account has no second factor', async () => {
    vi.mocked(fetch).mockResolvedValue(
      new Response(JSON.stringify({ erased: true, sessionsRevoked: 1 }), { status: 200 }),
    )

    await eraseMyAccount('current-password')

    const { url, init } = lastRequest()
    expect(url).toBe('/api/v1/me')
    expect(init.method).toBe('DELETE')
    expect(JSON.parse(String(init.body))).toEqual({ password: 'current-password' })
  })

  it('sends the code with the request to erase the account when there is one', async () => {
    vi.mocked(fetch).mockResolvedValue(
      new Response(JSON.stringify({ erased: true, sessionsRevoked: 1 }), { status: 200 }),
    )

    await eraseMyAccount('current-password', '654321')

    expect(JSON.parse(String(lastRequest().init.body))).toEqual({ password: 'current-password', code: '654321' })
  })
})
