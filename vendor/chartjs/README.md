# Chart.js (bundled)

**Version:** 4.6.2
**Upstream:** https://github.com/chartjs/Chart.js — release tag `v4.6.2` (https://github.com/chartjs/Chart.js/releases/tag/v4.6.2)
**Licence:** MIT (`LICENSE.md` here is the upstream file from the `chart.js@4.6.2` npm package)

## Files here

- `chart.umd.min.js` — the UMD build enqueued by the plugin (handle `sadanalytics-chartjs`), the same file as `dist/chart.umd.min.js` from the `chart.js@4.6.2` npm package, line endings aside.
- `chart.umd.min.js.map` — the **source map** for that build; `chart.umd.min.js` ends with `//# sourceMappingURL=chart.umd.min.js.map`, and the map embeds the full text of every original source file (TypeScript and JavaScript under `src/`, plus the one bundled dependency, `@kurkle/color`), so browser dev tools (and any reviewer) can read the human-readable source directly from the shipped bundle.

## Why there is no separate non-minified `.js` here

Chart.js is authored in TypeScript. Its npm `dist/` does ship readable ES-module and CommonJS builds, but they import other chunks and a dependency, so they need a module loader and cannot be enqueued as one script. Both UMD builds, which can, are minified (`dist/chart.umd.js` is the same code). There is no non-minified single-file UMD to bundle. The human-readable source is therefore provided two ways, per the WordPress.org guideline that a bundled minified library must make its non-obfuscated source available:

1. the bundled **source map** above (it carries the exact readable source), and
2. this link to the **exact upstream release** (`v4.6.2`), whose `src/` tree is the canonical readable source.

No SadAnalytics code is minified; this note covers only the third-party Chart.js bundle.
