# 0046. Ink & Violet design and help texts behind an info icon

- **Status:** accepted
- **Date:** 2026-12-10
- **Deciders:** Sebastian Wagner

## Context

The SPA used the stock shadcn-vue look: grey on white, system font, every screen opened with a
paragraph explaining itself. It worked, but it read as unfinished, and the explanations made each
screen long before it showed anything the user came for. Many of those paragraphs also had the
tone of generated text, joined with long dashes ("—") and phrased the way no colleague would say
it.

A clickable mockup ("Ink & Violet") was built first and approved before any code changed, so the
look was decided on screens rather than in a token file.

Two constraints from earlier decisions shape how the look is built:

- The Content-Security-Policy (ADR-0044) allows fonts and styles only from `'self'`, with no
  inline styles. A web font has to be shipped with the bundle, and nothing may set a `style`
  attribute.
- The bundle budget (`bin/bundle-budget.mjs`) caps JavaScript and CSS. Fonts do not count, but
  a heavy component library would.

## Decision

The SPA uses the "Ink & Violet" design: a dark ink sidebar in both themes, a violet primary,
rounded cards with a soft shadow, and Geist and Geist Mono, self-hosted through `@fontsource`.
All of it lives in the tokens in `frontend/src/style.css`; components reference tokens, never
raw colours. Page content is centred next to the sidebar: data screens grow with the window up
to `max-w-page` (100rem), form screens stop at `max-w-reading` (64rem), so a wide window shows
the page in the middle instead of an empty right half.

Explanations sit behind a small "i" (`InfoTip`), next to the heading, label or control they
explain. The visible text on a screen is a title, at most one short sentence, and the data.
A form field's `hint` renders as an `InfoTip` and also stays in the DOM as `sr-only` text bound
through `aria-describedby`, so screen readers announce it without anyone opening it.

User-facing text is plain, natural German. It never uses the long dash "—"; a period, comma,
colon or parentheses does the job. A missing value is said in words ("nie", "keine",
"unbekannt", "System"), not shown as a dash.

## Consequences

### Positive

- Screens are shorter and show the data first; help is one click away and still accessible.
- One place (`style.css`) defines the look, light and dark, so a later rebrand is a token edit.
- `PageHeader` and `InfoTip` give new screens the same structure without copying markup.

### Negative

- Help hidden behind an icon is seen less often. Anything a user *must* know before acting
  (a destructive consequence, a required step) stays visible as a sentence or a banner, not an
  `InfoTip`. Choosing which is which is a judgment call on each screen.
- The ink sidebar does not follow the theme, so its colours are separate tokens
  (`--sidebar-*`) that have to be kept legible by hand.
- The fonts add about 100 KB of woff2 to the first load (cached afterwards).

## Alternatives rejected and why

- **Tooltips on hover.** They do not open on touch screens and disappear while the user reads.
  `InfoTip` is a popover that opens on click or tap and stays until dismissed.
- **A help page or side panel.** Separates the explanation from the control it is about; nobody
  goes looking for it at the moment they need it.
- **Google Fonts from the CDN.** Blocked by `font-src 'self'` (ADR-0044), and it would send every
  visitor's IP address to a third party.
- **Keeping the long dash in UI copy.** It is grammatical, but it was the clearest marker of the
  stilted, generated tone the rewrite set out to remove.

## Reversal cost

Cheap. The look is tokens in `style.css` plus classes on the vendored components; the copy is
strings in the views. Removing `InfoTip` means putting its slot text back into paragraphs.
No API, data or test contract depends on any of it.

## Implemented by

- `frontend/src/style.css`: tokens, fonts, both themes.
- `frontend/public/favicon.svg`: the brand mark ("b" on violet) as the tab icon.
- `frontend/src/components/InfoTip.vue` and `InfoTip.spec.ts`.
- `frontend/src/components/app/PageHeader.vue`, `AppSidebar.vue`, `AppTopbar.vue`,
  `CommandPalette.vue`.
- `frontend/src/components/FormField.vue`: `hint` as `InfoTip` plus `aria-describedby`.
- `docs/cookbook/add-frontend-view.md`: the convention for new screens.
