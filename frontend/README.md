# bentley-skeleton — SPA

The Vue 3 single-page application. It is built and served together with the API: start with the
[README](../README.md) and [`CLAUDE.md`](../CLAUDE.md) in the repository root, and follow
[`docs/cookbook/add-frontend-view.md`](../docs/cookbook/add-frontend-view.md) when adding a screen.

## Content-Security-Policy

In production the web server sends the SPA a Content-Security-Policy (`docker/frankenphp/Caddyfile`,
[ADR-0061](../docs/adr/0061-spa-security-headers-are-set-by-caddy-under-a-policy-with-no-inline-code.md)),
and Vite in development does not, so a violation only shows in the production image. Four things
are blocked there, and each one stops a feature without failing a build:

- **Inline `<script>` and inline `<style>`.** Put the code in a file; the theme script is
  `public/theme-init.js` for this reason. A `style` attribute in a template is blocked as well;
  a binding such as `:style` is not, because Vue sets it through the CSSOM.
- **Another origin** for a script, stylesheet, font, image or request. Nothing is loaded from
  outside today.
- **`eval`, `new Function` and WebAssembly.** A feature that needs WebAssembly adds
  `'wasm-unsafe-eval'` to `script-src`; `eval` stays blocked.
- **Device access.** `Permissions-Policy` denies camera, microphone and geolocation, on the SPA as
  on the API. A screen that needs one of them allows it for `self` in the Caddyfile.

When a change needs one of these, change the Caddyfile deliberately and say why in the pull
request. To check a build against the policy, serve it under the Caddyfile and run
`CSP_BASE_URL=… node scripts/csp-smoke.mjs`; the header of that script lists what it can do, and
CI runs it against the production image.
