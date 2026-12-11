import { ApiError } from '@/api/problem'
import { useAsyncAction, type ActionResult } from '@/composables/useAsyncAction'

/**
 * The status the server answered with, when it answered at all.
 */
const statusOf = (result: ActionResult<unknown>): number | null =>
  !result.ok && result.error instanceof ApiError ? result.error.status : null

/**
 * The server decided against this change (not allowed, gone or not visible, or in conflict with a
 * guard), as opposed to a failure to reach it: asking again will not help, and whatever the
 * screen showed about the thing is no longer the whole truth.
 */
export const wasRefused = (result: ActionResult<unknown>): boolean =>
  [403, 404, 409].includes(statusOf(result) ?? 0)

/**
 * The thing itself is no longer this caller's, or is gone. A conflict is not in this: a taken name
 * is a reason to correct the form, not to throw it away.
 */
export const lostTheTarget = (result: ActionResult<unknown>): boolean =>
  [403, 404].includes(statusOf(result) ?? 0)

/**
 * `useAsyncAction` for a list screen: a failed write reads the list again, quietly.
 *
 * A refused action means the row (or the dialog's idea of it) was showing something that is no
 * longer true, and the truthful screen is the one read back from the server. The reason is the
 * toast `run` already raised, with the server's own English text; this adds only what the screen
 * does next. Pass the list's `reload` (see `usePaginatedResource`).
 */
export function useListAction(reload: () => Promise<void>) {
  const { busy, run: runAction } = useAsyncAction()

  async function run<T>(
    action: () => Promise<T>,
    successMessage: string,
  ): Promise<ActionResult<T>> {
    const result = await runAction(action, successMessage)

    if (!result.ok) {
      await reload()
    }

    return result
  }

  return { busy, run }
}
