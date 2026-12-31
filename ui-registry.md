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

### Admin list table (provider accounts)

File: `resources/js/pages/admin/ziina-accounts/Index.vue`
Last updated: 2026-12-31

| Property         | Class |
| ---------------- | ----- |
| Page             | `space-y-6 p-6`, title `text-2xl font-semibold tracking-tight` with the add button opposite |
| Background       | `bg-card` wrapper, header row `bg-[#F7F5F2]` |
| Border           | `border border-border/70` wrapper, `border-b border-border/50` rows, `last:border-0` |
| Border radius    | `rounded-xl` with `overflow-hidden` |
| Text, header     | `text-[11px] font-semibold tracking-widest text-muted-foreground uppercase` |
| Text, primary    | `text-sm`, name `font-medium` |
| Text, secondary  | `text-muted-foreground`, codes `font-mono text-xs` |
| Spacing          | `px-5 py-3.5` cells, `gap-1` between actions, `px-5 py-16` empty row |
| Hover state      | `hover:bg-muted/40` on rows |
| Shadow           | `shadow-sm` |
| Accent usage     | active `text-green-600`, inactive `text-red-500`, test mode `text-amber-600`, remove icons `text-destructive` |

**Pattern notes:**
- Row actions are `Button variant="ghost" size="icon"` with `size-4` icons and an `aria-label` naming the row.
- Activate and deactivate ask in a `Dialog`. Delete uses `ConfirmDeleteDialog`.

### Admin form card (add and edit account)

File: `resources/js/pages/admin/ziina-accounts/Create.vue`, `Edit.vue`
Last updated: 2026-12-31

| Property         | Class |
| ---------------- | ----- |
| Page             | `p-6`, back button above with `mb-6` (`variant="ghost" size="sm"`, `-ml-2`) |
| Container        | shared `Card` with its header, content and footer |
| Fields           | `space-y-4` form, each field `grid gap-2` (label, input, help, `InputError`) |
| Text, help       | `text-xs text-muted-foreground` |
| Native select    | `h-9 rounded-md border border-input bg-background px-3 text-sm shadow-xs` |
| Masked saved key | `h-9 rounded-md border border-input bg-muted/30 px-3 font-mono text-muted-foreground` |
| Warning text     | `text-amber-600 dark:text-amber-400` |
| Footer           | `flex justify-between`: `Button variant="outline"` "Test connection" left, submit right, each with a `mr-1 size-4` icon |
| Test result      | `flex items-center gap-2 rounded-md px-3 py-2 text-sm`, ok `bg-green-50 text-green-700 dark:bg-green-950 dark:text-green-400`, fail `bg-destructive/10 text-destructive` |

**Pattern notes:**
- A saved secret is never sent to the page. Show dots and an empty password input to replace it.
- "Test connection" shows a spinning `Loader2` and is disabled while testing. A typed key is tested first, else the saved one.
- The choice field is labelled "Environment", with "Sandbox" and "Production". A sandbox warning starts "Sandbox:".

### Client pay page (redirect provider)

File: `resources/js/pages/ClientPayment/PayZiina.vue`
Last updated: 2026-12-31

| Property         | Class |
| ---------------- | ----- |
| Frame            | `PaymentLayout` with `wide`, content `space-y-6` |
| Heading          | `text-2xl font-bold tracking-tight text-slate-900` |
| Text, secondary  | `text-sm text-slate-500 leading-relaxed` |
| Amount box       | `rounded-lg border border-slate-200 px-4 py-3`, amount `text-lg font-semibold` |
| Pay button       | `w-full bg-[var(--btn-color)] font-semibold`, color from `var(--guest-button, ...)`, text `var(--guest-button-text, #fff)` |
| Consent          | `border-t border-slate-100 pt-5`, `text-[11px] text-slate-400`, checkbox `size-3.5` |
| Messages         | `Alert`, `variant="destructive"` for a failed try |
| Timed out state  | centered `py-12`, `Button variant="outline"` "Check again" |

**Pattern notes:**
- Pay pages never style for one theme. The layout and the guest button variables do that.
- Client messages are fixed text. "Check again" must run the check again, not only reload the page.
