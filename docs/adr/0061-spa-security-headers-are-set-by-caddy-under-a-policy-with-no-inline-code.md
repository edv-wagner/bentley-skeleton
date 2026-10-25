# 0061. SPA security headers are set by Caddy, under a policy with no inline code

- **Status:** accepted
- **Date:** 2026-10-25
- **Deciders:** Sebastian Wagner

## Context

`SecurityHeadersSubscriber` is a PHP event listener, so it only sees responses PHP produced.
The SPA is a static bundle that Caddy serves straight from `/app/public` (the `handle` block in
`docker/frankenphp/Caddyfile`); those responses never reach PHP. For months they carried a
`Cache-Control` header and nothing else: no Content-Security-Policy, no `nosniff`, no
`X-Frame-Options`, no `Referrer-Policy`, no HSTS. The security audit of 30.09.2026 confirmed it
on the production server, and the login page could be embedded in a foreign frame.

The subscriber's comment said the SPA "gets a nonce-based policy from the web server". There was
none. A reader trusting that comment would have believed the SPA protected.

Three things in the SPA constrain the policy:

- **One inline script.** `index.html` applied the stored theme before the first paint, inline,
  because anything deferred paints white first.
- **WebAssembly in a worker.** The live barcode scan runs zbar as WebAssembly in a Web Worker
  (ADR-0057), which needs `'wasm-unsafe-eval'` and `worker-src`.
- **The camera and `blob:` images.** The capture screens call `getUserMedia`, and the photo
  preview is a `blob:` URL. The API's own headers forbid the camera (`camera=()`), so they
  cannot be copied onto the SPA.

## Decision

Caddy sets the SPA's security headers in the `handle` block that serves it, and the policy has
no inline code: `script-src` is `'self' 'wasm-unsafe-eval'` and `style-src` is `'self'`, with
`worker-src 'self'`, `img-src 'self' blob: data:`, `object-src 'none'` and
`frame-ancestors 'none'`. Nothing is loaded from another origin.

The theme script moves out of `index.html` into `frontend/public/theme-init.js`, loaded as a
classic synchronous `<script src>` in `<head>`. It still blocks rendering, so the page does not
flash, and no hash has to be kept in step with it.

The other headers match the API's, except `Permissions-Policy`, which allows `camera=(self)`.
HSTS follows the two settings the API uses: it is sent when `SECURITY_HSTS_ENABLED` is 1 and
carries `SECURITY_HSTS_MAX_AGE`. Caddy reads them from the container's environment, which
production fills from `backend/.env`; development leaves them unset, so `http://localhost` is
never pinned to https.

Two checks in `deploy-smoke` keep this true: one asserts the headers on the page, a deep link,
the theme script and a bundle, and that HSTS equals the API's; the other opens the SPA in a
browser against the production image and fails on any policy violation
(`frontend/scripts/csp-smoke.mjs`).

## Consequences

### Positive

- An injected script in the SPA is stopped by the browser, not just unlikely. The login page can
  no longer be framed.
- One value controls HSTS for the API and the SPA, and the smoke test fails when they differ.
- A change that needs an inline script, an inline style or a third-party host now fails a
  named check instead of silently stopping a feature in the browser.
- `style-src` needs no `'unsafe-inline'`. Measured against the built SPA with menus, dialogs
  and every route opened: no violation. The UI library positions elements through the CSSOM,
  which a policy does not block.

### Negative

- The SPA headers and the API headers live in two places and are no longer the same list.
  Adding a header to the subscriber does not add it to the SPA; this ADR and the comment in
  the subscriber say so, and the smoke asserts the ones that matter.
- `index.html` costs one extra request, to `theme-init.js` (a few hundred bytes, `no-cache`).
- HSTS in Caddy reads `SECURITY_HSTS_ENABLED` as text. `1` (what `bin/install` and
  `.env.example` write), `true`, `on` and `yes` switch it on. Any other spelling leaves the
  SPA without HSTS while PHP, which parses booleans differently, might still send it on the
  API. The smoke compares the two and fails.
- `'wasm-unsafe-eval'` allows WebAssembly compilation from the SPA's own origin. It does not
  allow `eval`, but it is a wider door than the policy would otherwise have.
- `img-src` allows `data:` although nothing in the SPA uses it today. It was kept for images
  a library may inline, and can be removed once a measurement says nothing needs it.
- Development is not covered. Vite sends no policy and the Playwright e2e suite runs against
  Vite, so only the production image shows a violation.
- The shared ingress in front of production may add or overwrite headers of its own. This
  decision does not depend on it, and the smoke test cannot see it either.

## Alternatives rejected and why

- **A hash of the inline theme script in `script-src`.** It works, and keeps the script in
  `index.html`. It loses because every edit of those lines has to be mirrored into the
  Caddyfile, and the failure when someone forgets is a white flash on dark-mode loads that no
  test would name.
- **A nonce.** A nonce needs the server to rewrite `index.html` per response. Caddy serves the
  file as is, and having PHP render it would put the SPA's entry point back on the dynamic path
  the static split exists to avoid.
- **Copy the API's headers onto the SPA unchanged.** `camera=()` would block the capture
  screens, and `default-src 'none'` would block the SPA altogether.
- **Set the headers in the shared ingress.** It is outside this repository, so a change could
  not be reviewed or tested here, and the application would be unprotected wherever it runs
  without that ingress.
- **Serve `index.html` through Symfony to reuse the subscriber.** That sends every page load
  through PHP and the session machinery to add headers that never change.
- **`style-src 'unsafe-inline'`** (the first draft). Dropped after the measurement above.
- **Send HSTS from the SPA unconditionally.** In development it would pin `http://localhost`
  to https in the developer's browser, which the browser remembers for as long as the
  `max-age`.
- **Do not send HSTS from the SPA at all.** The browser learns it from the first API call on
  the same host, so this loses little in practice. It loses on the audit finding: `/` is
  what a scanner requests, and a header it cannot see is a header it reports missing.

## Reversal cost

Cheap. Remove the `header` block and the `@hsts` matcher from the Caddyfile and the two steps
from `deploy-smoke.yml`. `theme-init.js` can stay or go back inline into `index.html`; nothing
else reads it. No data and no client contract is involved. A browser that has already stored
HSTS keeps honouring it until its `max-age` runs out, as with the API.

## Implemented by

- `docker/frankenphp/Caddyfile` (the `header` block and `@hsts` in the SPA `handle`)
- `frontend/public/theme-init.js`, `frontend/index.html`
- `backend/src/Api/Listener/SecurityHeadersSubscriber.php` (the corrected comment)
- `frontend/scripts/csp-smoke.mjs`
- `.github/workflows/deploy-smoke.yml` (the SPA header and policy steps)
- `docs/SECURITY.md` (A05)
