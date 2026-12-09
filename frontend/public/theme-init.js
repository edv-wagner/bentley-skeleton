// Applies the stored theme before the first paint. Loaded synchronously from <head> in
// index.html; see the comment there for why this is a file and not an inline script.
/* global localStorage, window, document */
(function () {
  try {
    var stored = localStorage.getItem("bentley-theme");
    var dark =
      stored === "dark" ||
      ((stored === "system" || stored === null) &&
        window.matchMedia("(prefers-color-scheme: dark)").matches);
    document.documentElement.classList.toggle("dark", dark);
    document.documentElement.style.colorScheme = dark ? "dark" : "light";
  } catch {
    /* Private modes throw on storage access. A light page is a fine fallback. */
  }
})();
