/**
 * Refuses to run the suite against a database whose contents matter (ADR-0045).
 *
 * Playwright runs this once, before the first test. Nothing here asserts anything about the
 * application — it decides whether the suite is allowed to start at all.
 *
 * The suite writes: it records and removes Auslage items, and it grants and revokes a role on
 * the `viewer` account. `make fixtures` beforehand purges every table. Against a production
 * database that is data loss, and the only thing standing between the two is an environment
 * variable — `E2E_BASE_URL` — that a person types.
 *
 * So the target has to prove it is disposable, and the proof comes from the database rather
 * than from the URL or the environment: `/health/disposable` answers 200 only where somebody
 * ran `make db-mark-disposable` against that specific database. Production never has that
 * row, an old deployment does not even have the route, and both answers land on "stop".
 *
 * Every failure mode — 404, 500, a redirect to a login page, HTML from an unrelated host, a
 * refused connection, a timeout — ends here with a thrown error and no test executed.
 */
const API = process.env.E2E_BASE_URL ?? 'http://localhost:8080'

const REFUSAL = [
  `Refusing to run the e2e suite against ${API}.`,
  '',
  'This suite destroys data: it purges tables through the fixtures, records and removes',
  'Auslage items, and changes what the viewer account may do. It therefore runs only against',
  'a database that has been marked disposable:',
  '',
  '    make db-mark-disposable',
  '',
  'If that command would be a mistake here, then so would this test run. Check E2E_BASE_URL.',
].join('\n')

export default async function guardTheTarget(): Promise<void> {
  let response: Response

  try {
    response = await fetch(`${API}/health/disposable`, {
      headers: { accept: 'application/json' },
      signal: AbortSignal.timeout(10_000),
    })
  } catch (caught) {
    throw new Error(`${REFUSAL}\n\nThe marker endpoint could not be reached.`, { cause: caught })
  }

  if (response.status !== 200) {
    throw new Error(`${REFUSAL}\n\nGET /health/disposable answered ${response.status}.`)
  }

  // A 200 alone is not enough: an ingress, a login page or an unrelated service can answer
  // 200 to anything. The body has to say the word.
  const body: unknown = await response.json().catch(() => null)

  if (typeof body !== 'object' || body === null || (body as { disposable?: unknown }).disposable !== true) {
    throw new Error(`${REFUSAL}\n\nGET /health/disposable answered 200 without "disposable": true.`)
  }
}
