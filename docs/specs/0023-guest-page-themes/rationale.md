# 0023. Themes for guest pages: reasoning

## Context

PayHub runs on ten sites from one code base. Each has its own database, but every guest page looks the same apart from the brand's colors and logo. There is no setting for this today, and no table for site wide settings.

Some facts shape the work. Sixteen files use one shared pay layout, so the frame around the content can change in one place. The content of those pages has about 280 fixed gray and hex colors, written for a light background. Several providers mount their own card frames as soon as the page opens, and those frames cannot be restyled freely. The thank you page also takes a picture of itself, which depends on the page's structure and class names.

The pay page takes real money through 13 providers. PCI rules (card security rules) apply to the pages around card fields, so a visual change must not touch card handling. If nothing is done, the sites stay identical and any difference needs separate code per site.

## Options considered

### Option 1: Themes in code, one saved choice per site

Six layouts live in the code base. The database holds only the chosen name.

**Pros**:
- Layouts can be truly different, not just recolored.
- Each theme is reviewed and tested before anyone can pick it.
- Payment logic stays in one copy.

**Cons**:
- A new theme needs a developer and a deploy.
- Six layouts to check on each change.

### Option 2: One layout with different colors and fonts

Keep today's structure and change CSS variables only.

**Pros**:
- Least work and least risk.

**Cons**:
- Every site keeps the same shape, which is the complaint.
- Brand pages already use brand colors, so they would barely change.

### Option 3: Choose the theme in each server's `.env` file

Same layouts, but no settings page or table.

**Pros**:
- No table, page or permission to build.

**Cons**:
- An admin cannot change it, which was the request.
- No preview, and a server edit for each change.

### Option 4: Separate pages per theme

Copy each pay page for each theme.

**Pros**:
- Full freedom in every design.

**Cons**:
- About 100 pay page files. A payment fix would have to be made six times, and one would be missed.

## Rationale

Option 1 is the only one that gives different layouts, lets an admin choose, and keeps one copy of the payment logic. The shared pay layout makes it practical: the frame changes and the 13 provider pages keep their logic and structure.

The brand keeps its colors on pay pages because the client is paying that brand. The engineer chose this over theme colors. The theme's own colors are used only where there is no brand.

The form stays on a light surface in every theme, even `midnight`. Provider frames are light, and the pages' fixed colors assume it. Changing 280 colors would add risk for little gain.

Smaller calls:
- **A small key and value table** over a column on another table, because no table represents the site. It also has room for later settings.
- **No cache** over a cached value, because it is one primary key read and a stale theme would confuse the admin.
- **Direct imports** over loading a theme on demand, because a late layout can break card fields that mount at page open.
- **Colors worked out in script** over CSS `color-mix`, for older phones and a dependable screenshot.
- **A new tab for preview** over a frame inside the settings page, because PayHub blocks its pages from being framed.
- **Second brand color for buttons in new themes only**, chosen by the engineer. Providers differ today, and changing `classic` would alter live sites.
- **One reload rule in the browser** over server side reloads at login and logout, because it also covers a session that runs out.
- **No change history**, as the engineer asked. The row's `updated_at` is only a side effect and is not shown.
