# Bracelance Wheel — working notes

Read README.md first.

- Work on a branch and open a pull request; `main` is what gets packaged.
- After changing `ui/src/`, run `npm run ui` and commit the built `plugin/assets/*`.
- Bump the plugin version (header + `BRACELANCE_WHEEL_VERSION`) in every release.
- Check the popup at 390px wide first, then desktop. It runs on top of the Flatsome
  theme: style only through `ui/src/bracelance.css` tokens and `lw-` classes.
- Never put secrets in code, commits or chat.
