/**
 * Opens the SPA in a real browser and fails if its Content-Security-Policy blocks anything.
 *
 * The policy is set by the web server (docker/frankenphp/Caddyfile, FD-69), so it only exists in
 * the production image: Vite in development sends none, and the e2e suite runs against Vite. A
 * header assertion proves the policy is there; this proves the application still works under it.
 * A blocked script does not break the build — it silently stops a feature, and a blocked theme
 * script only shows as a white flash.
 *
 * "No violations" alone would also pass for a blank page, so each page must render something,
 * and the theme script must have run.
 *
 *   CSP_BASE_URL   where the SPA is served, e.g. http://rehearsal.invalid (required)
 *   CSP_RESOLVE    "host=ip:port" to reach CSP_BASE_URL's host at that address (Chromium
 *                  host-resolver rule). The production container publishes no port and its
 *                  TRUSTED_HOSTS refuses any other Host header, so CI reaches it by its network
 *                  address under the configured name.
 *   CSP_PATHS      comma-separated paths to open, default "/,/sign-in"
 *   CSP_USER, CSP_PASSWORD
 *                  when both are set, sign in first, then open CSP_AUTH_PATHS
 *   CSP_AUTH_PATHS comma-separated paths to open signed in
 *   CSP_CAMERA     "1" gives the browser a fake camera and grants it, for the capture screens
 *
 * Run with `node scripts/csp-smoke.mjs`. Plain JavaScript on purpose: it has to run on any
 * Node that has Playwright, not only on one that can strip types.
 */
/* global process, console, document, window, localStorage, URL */
import { chromium } from "@playwright/test";

const baseUrl = process.env.CSP_BASE_URL;
if (!baseUrl) {
    console.error("CSP_BASE_URL is required.");
    process.exit(2);
}

/** @param {string | undefined} value @param {string[]} fallback */
const list = (value, fallback) =>
    value ? value.split(",").map((path) => path.trim()) : fallback;

/** @type {string[]} */
const args = [];
if (process.env.CSP_RESOLVE) {
    const [host, address] = process.env.CSP_RESOLVE.split("=");
    args.push(`--host-resolver-rules=MAP ${host} ${address}`);
}
if (process.env.CSP_CAMERA === "1") {
    args.push(
        "--use-fake-device-for-media-stream",
        "--use-fake-ui-for-media-stream",
    );
}

/** @type {string[]} */
const problems = [];

/** Chromium words every blocked load "Refused to …" or "Content Security Policy" in the console. */
/**
 * @param {import('@playwright/test').Page} page
 * @param {() => string} where
 */
function watch(page, where) {
    /** @param {import('@playwright/test').ConsoleMessage} message */
    const onConsole = (message) => {
        const text = message.text();
        if (/content security policy|refused to/i.test(text)) {
            problems.push(`${where()}: ${text}`);
        }
    };
    page.on("console", onConsole);
    page.on("pageerror", (error) =>
        problems.push(`${where()}: uncaught ${error.message}`),
    );
    // A violation inside the Web Worker is reported to the worker, not to the page.
    page.on("worker", (worker) => {
        worker.on("console", onConsole);
    });
}

/**
 * @param {import('@playwright/test').Page} page
 * @param {string} path
 * @param {boolean} signedIn whether the page needs a session; landing on /sign-in is then a failure
 */
async function open(page, path, signedIn = false) {
    await page.goto(new URL(path, baseUrl).toString());

    // The router has handed over to a view: a blank #app is a page the policy broke. Not
    // `networkidle`: it waits for a quiet that a polling SPA may never give.
    let rendered = 0;
    try {
        await page.locator("#app > *").first().waitFor({ timeout: 15_000 });
        rendered = await page.locator("#app > *").count();
    } catch {
        problems.push(`${path}: the page rendered nothing`);
    }
    // Lazy route chunks and the worker load after the first paint; give their violations time.
    await page.waitForTimeout(1500);

    /** @type {string[]} */
    const violations = await page.evaluate(() => window.__csp ?? []);
    for (const violation of violations) {
        problems.push(`${path}: ${violation}`);
    }
    // Without this, a failed sign-in would "pass": every protected route renders the sign-in form.
    const landed = new URL(page.url()).pathname;
    if (signedIn && landed.startsWith("/sign-in")) {
        problems.push(`${path}: not signed in, redirected to ${landed}`);
    }
    console.log(
        `${path}: ${rendered > 0 ? "rendered" : "BLANK"}, ${violations.length} violation(s)`,
    );
}

const browser = await chromium.launch({ args });
try {
    const context = await browser.newContext({
        permissions: process.env.CSP_CAMERA === "1" ? ["camera"] : [],
    });
    // Dark stored before any page script runs, so that the theme script has something to apply.
    await context.addInitScript(() => {
        try {
            localStorage.setItem("bentley-theme", "dark");
        } catch {
            /* storage unavailable: the theme check below then reports it */
        }
        window.__csp = [];
        document.addEventListener("securitypolicyviolation", (event) => {
            window.__csp.push(
                `${event.violatedDirective} blocked ${event.blockedURI || "inline"} (${event.sourceFile ?? "page"}:${event.lineNumber})`,
            );
        });
    });

    const page = await context.newPage();
    let current = "";
    watch(page, () => current);

    for (const path of list(process.env.CSP_PATHS, ["/", "/sign-in"])) {
        current = path;
        await open(page, path);
    }

    // theme-init.js is the one script the policy forced out of index.html. If it was blocked or
    // never ran, the stored "dark" is not applied and the page paints white first.
    const dark = await page.evaluate(() =>
        document.documentElement.classList.contains("dark"),
    );
    if (!dark) {
        problems.push("theme-init.js did not apply the stored theme");
    }

    if (process.env.CSP_USER && process.env.CSP_PASSWORD) {
        current = "/sign-in";
        await page.goto(new URL("/sign-in", baseUrl).toString());
        await page.getByLabel("Benutzername").fill(process.env.CSP_USER);
        await page.getByLabel("Passwort").fill(process.env.CSP_PASSWORD);
        await page.getByRole("button", { name: "Anmelden" }).click();
        await page.waitForURL((url) => !url.pathname.startsWith("/sign-in"));

        for (const path of list(process.env.CSP_AUTH_PATHS, [])) {
            current = path;
            await open(page, path, true);
        }
    }
} finally {
    await browser.close();
}

if (problems.length > 0) {
    console.error(
        `\n${problems.length} problem(s) under the Content-Security-Policy:`,
    );
    for (const problem of problems) {
        console.error(`  - ${problem}`);
    }
    process.exit(1);
}
console.log("No policy violations.");
