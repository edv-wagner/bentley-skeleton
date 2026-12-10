# Recipe: add a screen to the SPA

The frontend mirrors the backend's rule: **views contain no business logic**, API calls live
in `src/api/`, one module per topic.

## 1. The API module

`frontend/src/api/notes.ts` — one module per topic, mirroring the backend's single-topic
rule:

```ts
import { api } from './client'

export interface Note { id: string; title: string }

export const listNotes = () => api.get<Note[]>('/api/v1/notes')
```

Always go through `client.ts`. It sends cookies, adds the CSRF double-submit header, converts
`problem+json` into typed errors, and performs the **single-flight** 401 → refresh → replay.
A bare `fetch()` bypasses all four — most importantly the single-flight refresh, and
concurrent refreshes present already-rotated tokens, trip reuse detection, and log the user
out.

## 2. The store, if state is shared

Pinia store in `src/stores/`. Skip it for state that belongs to one component.

## 3. The view

`src/views/`. It renders and dispatches; it does not decide. Anything resembling a rule
belongs in a composable or the store.

Open the screen with `PageHeader` (title, optional `#actions`, at most one short sentence).
Explanations go behind an `InfoTip`, next to what they explain: the `#info` slot of
`PageHeader`, a card title, or a form field's `hint` (which `FormField` renders as an `InfoTip`
and keeps readable for screen readers). Only what a user must know before acting, such as an
irreversible consequence, stays visible. Colours come from the tokens in `style.css`, never
raw values (ADR-0046).

Do not set a width on a data screen (list, table, dashboard): the shell already centres it and
lets it grow to `max-w-page`. A form or settings screen wraps its content in
`mx-auto max-w-reading`, so its lines stay readable on a wide window.

Write UI text in plain, natural German. No long dash "—" in anything a user sees; use a
period, comma, colon or parentheses. A missing value is a word ("nie", "keine", "unbekannt"),
not a dash.

## 4. The route

`src/router/index.ts`, with a guard if the screen requires authentication.

## 5. Permission-dependent UI

```vue
<button v-can="'note.delete'">Delete</button>
```

**This hides UI. It does not authorize anything** (INV-16). The endpoint enforces the
permission; the browser is not a trust boundary. Never treat `v-can` as protection — a hidden
button is still a reachable endpoint, and the IDOR suite exists because that gets forgotten.

## 6. Test

- Vitest for the component and any composable.
- Playwright for a flow that crosses screens.

## 7. Verify

```bash
make front-lint front-test front-build
```

`front-build` now runs the gzipped size budget (400 KB JS, 100 KB CSS) as well, so if you just
added a large dependency this really is where you find out. It used to say so without doing it
— the budget ran only in CI.

## 8. Reuse the shell rather than rebuilding it

An admin screen is normally a list, and `usePaginatedResource` + `DataTable` already own
paging, debounced filters, and the loading, empty and error states — including surfacing
`ApiError.requestId`, which is what makes a support ticket traceable. A list view that does its
own `loading = true` bookkeeping is a view that will drift from the others.

A list screen **never filters, sorts or counts in the browser**. Everything the user can narrow
by goes into the `filters` ref and from there into the query; the server returns the page and
the total. A table pages with `usePaginatedResource` + `DataTablePagination` and shows the total;
`UsersListView` is the reference. Search boxes are debounced (250 ms, as `usePaginatedResource`
does), never one request per keystroke.

A picker whose save **replaces** a set (group members, roles) and whose options come from a
server-side search must keep the current selection visible and selected whatever the search
returns — render selected entries from a directory of everything seen, not from the latest
hits. Pin a row by "touched in this dialog", not by "currently selected", so an entry the
admin just un-ticked stays on screen; and arrange the rows only when a search answers, never
on a toggle, so a click cannot move the row under the pointer. `GroupsListView` is the
reference, `e2e/groups.spec.ts` the proof.

For permission-dependent navigation, use `usePermission()` or `useNavigation()`, **not**
`v-can`. The directive runs once on `mounted` and removes the element, so it cannot show an
entry that a grant made available a moment ago — which is precisely the behaviour INV-13
requires. `v-can` remains correct for a static control on a page the user has already
loaded.

## Checklist

- [ ] API calls in `src/api/<topic>.ts`, going through `client.ts`
- [ ] No `fetch()` outside `client.ts`
- [ ] View has no business logic
- [ ] `PageHeader` on top, explanations in `InfoTip`, no "—" in user-facing text
- [ ] Route guard where authentication is required
- [ ] `v-can` used for display only, with the endpoint enforcing the real check
- [ ] Vitest for the component, Playwright for the flow
- [ ] `make front-lint front-test front-build` green, budget included
- [ ] Permission-gated navigation uses `usePermission()`/`useNavigation()`, not `v-can`
