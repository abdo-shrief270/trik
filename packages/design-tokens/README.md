# packages/design-tokens — Trik design tokens

One source for colours, surfaces, type, radius, elevation, layout and motion, used by `apps/web` (CSS variables) and `apps/mobile` (Dart theme).

| File | Use |
|---|---|
| `tokens.json` | Source of truth |
| `tokens.css` | CSS variables for the web apps (`var(--trik-color-indigo)`), generated |
| `theme.css` | The Tailwind theme of the web apps: maps the variables to classes (`bg-indigo`, `text-body`, `rounded-control`…). Imported by `apps/web` (and through it `apps/admin`) and by `apps/landing`, so the three share one set of class names |
| `build.mjs` | `node packages/design-tokens/build.mjs` regenerates `tokens.css`; `--check` fails when it is stale |

Brand rules (from the brand book):
- **Lime** appears only where an order is confirmed: the third tick and the Trik'd label. Always with Ink text.
- White text on Indigo passes contrast at 6.5:1. Never put lime on light backgrounds.

Each entry is `--trik-<group>-<name>`; extra keys become a suffix (`bg` → `-bg`, `line-height` → `-line-height`).
`use` is documentation. `dark` (on `surface.*`) is the reserved value for a future dark theme and is not emitted yet.
The full table, and how the web apps map tokens to Tailwind classes, is in `docs/frontend/ui-kit.md`.

- Form-control borders use `surface.border-control` (at least 3:1 on white and on paper, WCAG 1.4.11);
  `surface.border` is for hairlines only. `apps/web/tests/unit/kit.spec.ts` checks the contrast pairs.
