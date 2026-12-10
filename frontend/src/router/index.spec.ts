import { describe, expect, it } from 'vitest'

import { router } from '@/router'

/**
 * The user detail address takes a UUID and nothing else (F-52bb01c083).
 *
 * `/admin/users/:id` used to accept any text, including `<uuid>%3F`, which vue-router decodes to
 * `<uuid>?` before the view reads it. Narrowing the route means such an address never reaches
 * the view: it falls through to the not-found screen, like any other address that names nothing.
 */
describe('admin user route', () => {
  const uuid = '0190aaaa-0000-7000-8000-000000000001'

  it('opens the detail view for a UUID', () => {
    const resolved = router.resolve(`/admin/users/${uuid}`)

    expect(resolved.name).toBe('admin-user')
    expect(resolved.params.id).toBe(uuid)
  })

  it.each([
    ['a trailing question mark', `${uuid}%3F`],
    ['a fragment', `${uuid}%23`],
    ['an encoded slash', `${uuid}%2Froles`],
    ['text that is not an id', 'admin'],
    ['an id with a space', `${uuid}%20`],
  ])('does not open the detail view for %s', (_label, segment) => {
    const resolved = router.resolve(`/admin/users/${segment}`)

    expect(resolved.name).toBe('not-found')
  })
})
