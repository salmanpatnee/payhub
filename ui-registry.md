# UI registry

The visual patterns this app already uses. Read it before building a component, and match the closest entry.

### Selectable picture tile (theme picker)

File: `resources/js/pages/settings/Theme.vue`
Last updated: 2026-12-29

| Property         | Class |
| ---------------- | ----- |
| Background       | none on the tile (page background shows), `bg-muted` behind the picture |
| Border           | `border` on the tile, `border-b` under the picture |
| Border radius    | `rounded-lg` with `overflow-hidden` |
| Text, primary    | `text-sm font-medium` (tile name) |
| Text, secondary  | none, the tile shows no description |
| Text, link       | `text-sm underline-offset-4` |
| Spacing          | `gap-5` between tiles, `p-4` inside, `gap-3` radio to name, `gap-2` name to badge, `px-4 pb-4` and `gap-1.5` on the link, `space-y-6` between form sections |
| Selected state   | `has-checked:border-primary has-checked:ring-1 has-checked:ring-primary` |
| Focus state      | `has-focus-visible:ring-2 has-focus-visible:ring-ring` |
| Hover state      | `hover:underline` on the link, `cursor-pointer` on the label, none on the tile |
| Shadow           | none |
| Accent usage     | `accent-primary` on the radio, primary border and ring when selected |

**Pattern notes:**
- The tile is a real radio button inside a `label`, so the keyboard and screen readers work. Keep the radio visible.
- The selected and focus styles sit on the tile through `has-*`, not on the radio.
- "In use" is `<Badge variant="secondary">`. It marks the saved choice, which can differ from the selected one.
- Keep the link outside the `label`, so opening a preview does not change the choice.
- The page heading is `<Heading variant="small">` with a title only. Do not add a description here: the user asked for both texts to be removed.
- Link icons are `size-3.5` with `aria-hidden="true"`.
- Use theme tokens only (`primary`, `ring`, `muted`), no hex values.
- The shared `Card` is `rounded-xl` with `shadow-sm` and `bg-card`. This tile is flatter. Use `Card` for content panels and this pattern for choices.
