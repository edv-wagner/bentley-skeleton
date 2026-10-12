#!/usr/bin/env node
// `npm audit` for the SPA, with expiry-dated acceptances — what `.trivyignore` is for Trivy.
//
// npm audit has no way to accept a finding. That leaves a high advisory without any fixed
// release (braces, October 2026) with two bad answers: a CI job that stays red until upstream
// moves, which teaches everyone to ignore it, or switching the audit off. This is the third:
// an advisory listed in `.npm-audit-ignore` with a date is accepted until that date, and fails
// again the day after, so the question is asked again rather than inherited.
//
// Fails on every high or critical advisory that is not accepted, or whose acceptance expired.
// Run from anywhere: `node bin/npm-audit.mjs`.
import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'

const root = new URL('..', import.meta.url)

let report
try {
  report = execFileSync('npm', ['audit', '--json'], { cwd: new URL('frontend/', root), encoding: 'utf8' })
} catch (error) {
  // npm audit exits non-zero whenever it finds anything; the report is on stdout either way.
  report = error.stdout
}
const audit = JSON.parse(report)

const accepted = new Map()
for (const line of readFileSync(new URL('.npm-audit-ignore', root), 'utf8').split('\n')) {
  const entry = line.match(/^(GHSA-[\w-]+)\s+exp:(\d{4}-\d{2}-\d{2})\b/)
  if (entry) accepted.set(entry[1], entry[2])
}

// One finding per advisory, with every package it reaches through.
const findings = new Map()
for (const [name, vulnerability] of Object.entries(audit.vulnerabilities ?? {})) {
  for (const via of vulnerability.via) {
    if (typeof via !== 'object' || !['high', 'critical'].includes(via.severity)) continue
    const id = via.url.split('/').pop()
    const finding = findings.get(id) ?? { title: via.title, packages: new Set() }
    finding.packages.add(name)
    findings.set(id, finding)
  }
}

const today = new Date().toISOString().slice(0, 10)
let failed = false

for (const [id, finding] of findings) {
  const until = accepted.get(id)
  const what = `${id} ${finding.title} (${[...finding.packages].join(', ')})`
  if (until && until >= today) {
    console.log(`accepted until ${until}: ${what}`)
    continue
  }
  failed = true
  console.log(`::error::${until ? `acceptance expired on ${until}` : 'not accepted'}: ${what}`)
}

for (const [id, until] of accepted) {
  if (!findings.has(id)) console.log(`no longer reported — remove it from .npm-audit-ignore: ${id} (exp:${until})`)
}

console.log(failed ? 'npm audit: findings above.' : 'npm audit: no unaccepted high or critical advisories.')
process.exit(failed ? 1 : 0)
