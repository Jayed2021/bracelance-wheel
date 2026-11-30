// Builds the popup into the plugin: ../plugin/assets/wheel.js + wheel.css.
// The code is written against React (shared with the Lunettes storefront's wheel);
// the bundle uses Preact's React layer instead, which is ~27 KB gzipped instead of ~88 KB.
import { build } from "esbuild";

await build({
  entryPoints: { wheel: "src/main.tsx" },
  outdir: "../plugin/assets",
  bundle: true,
  minify: true,
  format: "iife",
  target: ["es2019", "safari13"],
  jsx: "automatic",
  jsxImportSource: "preact",
  alias: {
    react: "preact/compat",
    "react-dom/client": "preact/compat/client",
    "react-dom": "preact/compat",
    "react/jsx-runtime": "preact/jsx-runtime",
  },
  define: { "process.env.NODE_ENV": '"production"' },
  legalComments: "none",
  logLevel: "info",
});
