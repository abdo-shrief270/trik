# packages/design-tokens — Trik design tokens

One source for colours, surfaces, type, radius, elevation, layout and motion, used by `apps/web` (CSS variables) and `apps/mobile` (Dart theme).

| File | Use |
|---|---|
| `tokens.json` | Source of truth |
| `tokens.css` | CSS variables for the web apps (`var(--trik-color-indigo)`), generated |
| `theme.css` | The Tailwind theme of the web apps: maps the variables to classes (`bg-indigo`, `text-body`, `rounded-control`…). Imported by `apps/web` (and through it `apps/admin`) and by `apps/landing`, so the three share one set of class names |
| `build.mjs` | `node packages/design-tokens/build.mjs` regenerates `tokens.css`; `--check` fails when it is stale |

Brand rules:
- **Lime** appears only where an order is confirmed: the third tick and the Trik'd chip. Always with ink text
  (`color.on-lime`), in both themes.
- White text on indigo passes contrast in both themes.

Each entry is `--trik-<group>-<name>`; extra keys become a suffix (`bg` → `-bg`, `text` → `-text`, `border` →
`-border`, `line-height` → `-line-height`). `use` is documentation. `dark` is the value in the dark theme: a string
replaces `value`, an object replaces the keys it names. Light values are generated into `:root`, dark ones into
`[data-theme="dark"]` (the web apps set the attribute on `<html>` before the first paint).

A colour can paint differently by role: `value` is the fill, `text` the text colour, `border` the line. `theme.css`
maps them to `--color-*` (`bg-*`), `--text-color-*` (`text-*`) and `--border-color-*` (`border-*`), so a class is
the same in both themes. The tables, and the rules that follow from the roles, are in
`docs/frontend/ui-foundation.md`. The font names are repeated in `theme.css` on purpose: `@nuxt/fonts` reads them
from `--font-*` declarations and does not follow a `var()`.

- Form-control borders use `surface.border-control` (at least 3:1 on white and on paper, WCAG 1.4.11);
  `surface.border` is for hairlines only. `apps/web/tests/unit/kit.spec.ts` checks the contrast pairs.
