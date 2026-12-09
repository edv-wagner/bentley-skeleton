import { expect, test, type Page } from '@playwright/test'

import { csrfToken } from './cookies'

/**
 * The member picker of a group searches the server, and saving it REPLACES the member set.
 *
 * So a member the current search does not show must still be in what is saved, and the rows
 * must not move under the pointer while the admin ticks and un-ticks them — group members
 * inherit the group's roles, so a mis-click grants something.
 *
 * **One sign-in for the whole file**: login is rate-limited to 5 attempts per 15 minutes
 * (ADR-0030).
 */
const SPA = process.env.E2E_SPA_URL ?? 'http://localhost:5173'
const PASSWORD = 'demo-password-not-for-real-use'

/** Unique per run: `make ci` does not reseed between runs, so names must not collide. */
const RUN = String(Date.now()).slice(-8)

async function signIn(page: Page, username: string): Promise<void> {
  await page.goto(`${SPA}/sign-in`)
  await page.getByLabel('Benutzername').fill(username)
  await page.getByLabel('Passwort').fill(PASSWORD)
  await page.getByRole('button', { name: 'Anmelden' }).click()
  await expect(page).toHaveURL(/\/account$/)
}

test.describe.configure({ mode: 'serial' })

test.describe('Group members', () => {
  let page: Page

  test.beforeAll(async ({ browser }) => {
    page = await (await browser.newContext()).newPage()
    await signIn(page, 'admin')
  })

  test.afterAll(async () => {
    await page.context().close()
  })

  test('saving a group after a search keeps members the search did not show', async () => {
    const name = `e2e-members-${RUN}`
    const created = await page.evaluate(
      async ({ name, csrf }) => {
        const headers = {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrf,
        }
        const users = (await (await fetch('/api/v1/admin/users?q=editor')).json()) as {
          items: { id: string; username: string }[]
        }
        const editor = users.items.find((u) => u.username === 'editor')
        const group = (await (
          await fetch('/api/v1/admin/groups', {
            method: 'POST',
            headers,
            body: JSON.stringify({ name, description: 'member picker e2e' }),
          })
        ).json()) as { id: string }
        await fetch(`/api/v1/admin/groups/${group.id}/members`, {
          method: 'PUT',
          headers,
          body: JSON.stringify({ members: [editor?.id] }),
        })
        return group.id
      },
      { name, csrf: await csrfToken(page) },
    )

    await page.goto(`${SPA}/admin/groups`)
    await page.getByRole('button', { name: `Aktionen für ${name}` }).click()
    await page.getByRole('menuitem', { name: 'Mitglieder…' }).click()

    const dialog = page.getByRole('dialog')
    await expect(dialog.getByRole('checkbox', { name: 'editor', exact: true })).toBeChecked()

    // Search for someone else: the existing member is not a hit, and must stay ticked anyway.
    // Wait for the filtered list itself, not just for `viewer`: the dialog opens on every user,
    // so `viewer` is visible before the debounced search has run, and an order read then
    // still holds `admin` — which the search drops a moment later.
    const rows = dialog.locator('label:has(input[type="checkbox"])')
    await dialog.getByLabel('Benutzer suchen').fill('viewer')
    await expect(rows).toHaveText(['editor', 'viewer'])
    await expect(dialog.getByRole('checkbox', { name: 'editor', exact: true })).toBeChecked()

    // A toggle only flips a box: no row moves under the pointer, and a member who is not a
    // search hit stays on screen once un-ticked, so they can be ticked again.
    const order = await rows.allInnerTexts()
    await dialog.getByRole('checkbox', { name: 'viewer', exact: true }).check()
    expect(await rows.allInnerTexts()).toEqual(order)
    await dialog.getByRole('checkbox', { name: 'editor', exact: true }).uncheck()
    await expect(dialog.getByRole('checkbox', { name: 'editor', exact: true })).not.toBeChecked()
    expect(await rows.allInnerTexts()).toEqual(order)
    await dialog.getByRole('checkbox', { name: 'editor', exact: true }).check()

    await dialog.getByRole('button', { name: 'Mitglieder speichern' }).click()
    await expect(dialog).toBeHidden()

    const members = (await (
      await page.request.get(`/api/v1/admin/groups/${created}/members`)
    ).json()) as { items: { username: string }[] }
    expect(members.items.map((m) => m.username).sort()).toEqual(['editor', 'viewer'])

    // Leave nothing behind: the group carries no roles, but other specs count groups.
    await page.evaluate(
      async ({ id, csrf }) => {
        await fetch(`/api/v1/admin/groups/${id}`, {
          method: 'DELETE',
          headers: { 'X-CSRF-Token': csrf },
        })
      },
      { id: created, csrf: await csrfToken(page) },
    )
  })
})
