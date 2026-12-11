import { describe, expect, it, vi } from 'vitest'

import { usePaginatedResource } from '@/composables/usePaginatedResource'

const page = (items: string[]) => ({ items, page: 1, perPage: 25, total: items.length })

describe('usePaginatedResource reload', () => {
  it('replaces the rows without raising the loading state', async () => {
    const fetcher = vi.fn().mockResolvedValueOnce(page(['a'])).mockResolvedValueOnce(page(['b']))
    const { items, loading, load, reload } = usePaginatedResource<string>(fetcher)
    await load()

    const pending = reload()
    expect(loading.value).toBe(false)
    await pending

    expect(items.value).toEqual(['b'])
  })

  it('keeps the rows, and raises no error, when the reload fails', async () => {
    const fetcher = vi
      .fn()
      .mockResolvedValueOnce(page(['a']))
      .mockRejectedValueOnce(new TypeError('Failed to fetch'))
    const { items, error, load, reload } = usePaginatedResource<string>(fetcher)
    await load()

    await reload()

    expect(items.value).toEqual(['a'])
    expect(error.value).toBeNull()
  })

  it('still shows the error, and no rows, when a plain load fails', async () => {
    const fetcher = vi
      .fn()
      .mockResolvedValueOnce(page(['a']))
      .mockRejectedValueOnce(new TypeError('Failed to fetch'))
    const { items, error, load } = usePaginatedResource<string>(fetcher)
    await load()

    await load()

    expect(items.value).toEqual([])
    expect(error.value).toBeInstanceOf(TypeError)
  })
})
