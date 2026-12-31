# DiamondLinks frontend and dashboard design guide

## Instructions for code editors and AI assistants

Read this document before creating or changing a page. Reproduce the existing **DiamondLinks custom dashboard** using the structure, components, colors, typography, and interaction patterns below. This document covers frontend presentation and implementation conventions; application features, database design, and backend business logic are outside its scope.

Use this guide together with `AGENTS.md` and any applicable project rules. Inspect the referenced source files before editing: source code is authoritative if this document becomes outdated. Reuse existing components before creating new ones. Keep changes within the requested page or design scope.

## 1. Which dashboard template to follow

**Template: the repository's custom DiamondLinks Blade dashboard.** Its master template is `resources/views/layouts/dashboard.blade.php`, with reusable UI in `resources/views/components/dashboard/`.

The inspected implementation does not use a packaged AdminLTE, Metronic, Tabler, TailAdmin, or Filament dashboard. Do not install a different dashboard template to reproduce this UI.

The chart primitives in `resources/js/dashboard/charts/ui/chart.jsx` are adapted from **shadcn/ui New York v4** and retain their source attribution and MIT notice. This identifies the origin of the chart primitives, not the entire dashboard. Preserve that notice when reusing the file. Do not interpret it as a requirement to rebuild the application with a full shadcn React dashboard.

The visual direction is a restrained, light admin interface:

- Light neutral canvas, white sidebar, white header, and white content surfaces.
- Outfit sans-serif typography, dark warm text, quiet secondary text, and fine borders.
- Orange primary actions and active-navigation accents.
- Compact controls, readable tables, modest corner rounding, and generous separation between sections.
- Minimal shadows on ordinary cards; stronger shadows are reserved for overlays.
- No dashboard-wide dark theme is implemented. Preserve the light appearance unless a theme change is requested.

## 2. Technology stack and responsibilities

Versions below were read from installed Composer packages and `package-lock.json`. JavaScript dependency ranges are declared in `package.json`. Recheck these files before depending on an API or upgrading anything.

| Technology | Version / requirement | Frontend responsibility |
| --- | --- | --- |
| PHP | Project requirement: `^8.3` | Runs the Blade rendering environment |
| Laravel / Blade | Laravel `13.37.0` installed | Page layouts, reusable Blade components, and server-rendered markup |
| Tailwind CSS | `4.3.3` locked | Utility styling and CSS-first theme tokens |
| Alpine.js | `3.17.5` locked | Sidebar state, dropdowns, forms, drawers, filters, and table interactions |
| React / React DOM | `19.3.1` locked | Isolated chart rendering inside Blade pages |
| Recharts | `3.10.1` locked | Dashboard charts |
| Vite | `8.3.4` locked | Frontend development server and production bundles |
| Laravel Vite plugin | `3.2.0` locked | Blade asset integration and configured font loading |
| Vite React plugin | `6.2.1` locked | JSX transformation and React development support |
| Blade Lucide Icons | `2.0.39` installed | Consistent outline icons through the local `<x-icon>` wrapper |
| `clsx` / `tailwind-merge` | `2.1.1` / `3.7.0` locked | Class composition in chart UI helpers |

Blade owns the page structure. Alpine owns the ordinary interactive UI. React owns only the chart subtrees. Preserve these responsibilities when extending the existing application; a new ordinary page does not need a React root.

`vite.config.js` declares `resources/css/app.css` and `resources/js/app.js` as entry points. The layout loads them through `@vite` and loads configured fonts through `@fonts`.

## 3. Source map

| Path | What to follow or reuse |
| --- | --- |
| `resources/views/layouts/dashboard.blade.php` | Shared document, sidebar, sticky header, main content slot, footer, and toast |
| `resources/views/components/dashboard/` | Navigation, panels, fields, statistics, dropdowns, and workspace UI components |
| `resources/views/admin/dashboard.blade.php` | Overview page composition |
| `resources/views/admin/categories.blade.php` | Reference directory page with a compact header and drawer |
| `resources/views/admin/groups.blade.php` | Another example of the same directory pattern |
| `resources/views/admin/domains.blade.php` | Wider directory pattern with more columns |
| `resources/views/components/dashboard/overview/` | Overview header, metrics, chart panels, table, and activity panel |
| `resources/views/components/auth/` | Separate authentication shell, button, and field components |
| `resources/views/components/icon.blade.php` | Allowed icon names and Lucide mapping |
| `resources/views/components/toast.blade.php` | Shared notification presentation |
| `resources/css/app.css` | Global theme, shell dimensions, navigation, and shell motion |
| `resources/css/dashboard.css` | Overview controls, chart colors, and status styles |
| `resources/css/categories.css`, `groups.css`, `domains.css` | Workspace buttons, tables, drawers, and dialog styles |
| `resources/js/app.js` | Alpine startup, shell/toast stores, and workspace registration |
| `resources/js/categories/`, `groups/`, `domains/` | Workspace interaction modules and table helpers |
| `resources/js/dashboard/overview.js` | Overview state and lazy chart mounting |
| `resources/js/dashboard/charts/` | React chart components and adapted chart primitives |
| `vite.config.js` | Asset entry points, Tailwind/React plugins, and font configuration |

Use these paths relative to this repository. In another project, preserve their responsibilities even if that project's directory names differ.

## 4. Design tokens

The canonical theme lives in the `@theme` block of `resources/css/app.css`. Use its semantic utilities such as `text-ink`, `text-ink-soft`, `bg-logo`, and `border-rule` instead of inventing close alternatives.

| Token / surface | Value | Intended use |
| --- | --- | --- |
| `logo` | `#ff4a17` | Primary orange, brand accent, selected icon, focus indication |
| Primary hover | `#e73e0f` | Directory primary-button hover |
| `ink` | `#1c1612` | Warm dark headings and important text |
| `ink-soft` | `#5c534c` | Secondary text in themed components |
| `signal` | `#00baa7` | Small supporting notification accent |
| `paper` | `#f3eee6` | Warm public/authentication surface |
| `paper-deep` | `#e7dfd2` | Supporting warm surface token |
| `mist` | `#f2f2f2` | Alternate authentication background |
| `rule` | `#d9cfc3` | Warm borders in sidebar and themed components |
| Dashboard canvas | `bg-neutral-100` | Main dashboard background |
| Cards / header / sidebar | White | Primary surfaces |
| Neutral borders | `border-neutral-200`; workspace CSS uses `#e5e5e5` | Panels, controls, and separators |
| Active / hovered navigation | `#ececec` | Subtle row fill |

The existing UI deliberately combines warm semantic tokens with Tailwind neutral colors. Match the nearest sibling component rather than replacing every neutral border with `border-rule`.

Overview chart colors are scoped to `.dashboard-overview` in `dashboard.css`: success `#0d9488`, pending `#ff784f`, failed `#ef7373`, grid `#ececec`, muted text `#737373`, and ink `#1c1612`. Use red for destructive actions and failures, teal for successful outcomes, and orange/amber for intermediate statuses. Always pair status colors with text or another understandable indicator.

### Typography, spacing, and shape

- Dashboard font: **Outfit**, configured at weights 400, 500, and 600. Follow the existing sans-serif/system/emoji fallback stack.
- **Fraunces** is the display font for public/authentication treatments, configured at weights 500, 600, and 700. Do not apply it to ordinary dashboard headings.
- Page title: `text-3xl font-semibold tracking-tight text-ink`; overview uses slightly tighter tracking.
- Standard supporting text: `text-sm`; panel headings: `text-sm font-semibold`; table headings and metadata: usually `text-xs`.
- Use `tabular-nums` for counts, totals, percentages, and pagination numbers.
- Main content padding: `p-6` (24px). Standard panel padding: `p-5` (20px). Directory headers use `mb-6`; overview sections use `space-y-5` and `gap-5`.
- Standard panels: `rounded-lg` (8px). Directory containers: `rounded-xl` (12px). Navigation and small controls often use `rounded-md` (6px).
- Directory buttons have a minimum height of 40px, 8px rounding, 14px medium text, and 8px icon/text gaps. Overview controls are denser at a minimum height of 36px.
- Use gaps for sibling spacing. Preserve a clear title, supporting description, then content hierarchy.

## 5. Shared dashboard page structure

```text
Dashboard document
|-- Global toast
|-- Fixed left sidebar
|   |-- Brand area
|   `-- Navigation sections and links
`-- Main column
    |-- Sticky top header
    |   |-- Sidebar toggle
    |   |-- Search (visible from the md breakpoint)
    |   `-- Notification and account controls
    |-- Main content: page title, description, actions, content
    `-- Footer
```

- Expanded sidebar width: `16.25rem` (260px).
- Collapsed desktop sidebar width: `5.25rem` (84px).
- Desktop starts at 1024px. The main column offsets by the sidebar width.
- Below 1024px, the sidebar becomes an off-canvas drawer with a dark backdrop; the main column has no sidebar offset.
- Header and sidebar brand area are 64px high. The header is sticky, not a second fixed sidebar.
- Preserve shell layering: header `z-20`, mobile backdrop `z-30`, sidebar `z-40`.
- Persist desktop collapse state through the existing `ldms-sidebar` local-storage key. The early layout script restores it before Alpine starts to reduce layout jumps.
- Use the shared Alpine `shell` store for navigation and overlay state. Do not create a second sidebar state controller.
- Active links use a gray row background, orange icon, and small orange marker. Keep their `aria-current="page"` attribute.
- Reuse the existing brand asset `public/enhanced-favicon.webp` and brand component when working in this application.

New dashboard pages extend `layouts.dashboard`, set the `title` section, and fill the `content` section. They must not duplicate the sidebar, header, toast, or footer.

## 6. Page composition patterns

### A. Overview / analytics page

Follow `resources/views/admin/dashboard.blade.php`:

1. Centered wrapper with `max-w-[1800px]`, `space-y-5`, and the `.dashboard-overview` scope.
2. Page heading and compact controls.
3. Metric cards: one column initially, two at `sm`, four at `2xl`, with `gap-4`.
4. Chart row: stacked initially; at `xl`, a three-column grid with the trend panel spanning two columns and the outcome panel one.
5. Lower row: stacked initially; at `2xl`, a wide table and narrower activity panel using `minmax(0,2fr) minmax(300px,1fr)`.

Use `<x-dashboard.panel>` and `<x-dashboard.stat>`. Keep charts in white bordered panels with quiet legends and explicit heights. The current trend chart uses 260px height, increasing to 280px at `sm`; the outcome chart uses 215px.

The current overview is explicitly labeled as demo data. Treat it as a visual reference; reproducing the template does not require copying its metrics, labels, or illustrative records.

### B. Directory / table workspace

Use Categories, Groups, and Domains as the reference family:

```text
Page title [count]                                  [+ Primary action]
Short supporting description

+------------------------------------------------------------------+
| Section title and caption               [Search] [Filters]        |
|------------------------------------------------------------------|
| Column heading | Column heading | ...                  | Actions  |
| Row content    | Row content    | ...                  | Edit ... |
|------------------------------------------------------------------|
| Result range                    Rows per page        Pagination   |
+------------------------------------------------------------------+

Create/edit: right-side drawer
Destructive confirmation: centered dialog
```

Keep the directory as the main page content. Place the create/edit form in a drawer instead of an always-visible large form above the table. Reuse the component split: `*-toolbar`, `*-list`, `*-drawer`, `*-form`, and `*-delete-dialog`.

Tables sit in a white, bordered, rounded container. Put horizontal overflow on an inner wrapper, not the whole page. Preserve semantic table markup, subtle header fill, row separators, quiet hover states, aligned action controls, and clear empty/no-results states. Choose minimum width and columns for the actual content: the category reference uses 960px minimum width, but that number is not a requirement for every table.

Toolbars and page headers wrap on small screens. Search can grow to full width. The category reference uses 18px vertical / 20px horizontal body-cell padding and 12px vertical header-cell padding. Preserve this comfortable density when extending that family.

### C. Authentication and public pages

Use `<x-auth.shell>` for authentication presentation. It has a distinct visual treatment: warm paper or mist background; an optional white, rounded, two-column image/form card up to 1100px wide; or a narrower text/form layout. The image column appears at `lg`. Preserve this separation from the admin dashboard shell.

## 7. Components and interaction rules

- **Panels:** use `<x-dashboard.panel title="..." caption="...">`. Its default surface is white with a neutral border; `tone="theme"` uses warm border/text tokens.
- **Icons:** use `<x-icon name="..." class="size-4" />` with a name supported by `components/icon.blade.php`. Standard inline icons are 16px; prominent controls often use 20px. Preserve scoped stroke widths: shell 2.25, directory workspaces 1.75, chart SVGs 1.
- **Fields:** reuse `<x-dashboard.field>` where its label, state, and error contract fits. Match existing specialized form controls otherwise. Keep visible labels and inline validation messages.
- **Drawers:** follow the native `<dialog>` pattern and existing `showModal()`/`close()` handling. The category drawer is right-aligned, up to 30rem (480px) wide, and `100dvh` tall; it fills the viewport width on small screens.
- **Confirmation dialogs:** follow the centered category reference, up to 27rem wide with 1rem viewport clearance. Keep Cancel and the clearly labeled destructive action together.
- **Focus:** preserve focus on open, focus return on close, error focus, Escape handling, unsaved-change handling, and background scroll locking from the matching workspace module.
- **Feedback:** show meaningful loading, disabled, error, empty, and success states. Reuse the shared toast and existing inline error styling.
- **Accessibility:** retain heading order, labels for icon-only buttons, `aria-expanded`, `aria-sort`, table captions, dialog labeling, and polite live announcements where applicable. Do not convey meaning through color alone.
- **Motion:** shell transitions use `--ease-shell`, generally 200-280ms; the category drawer uses a 180ms entry animation. Respect the existing `prefers-reduced-motion` overrides.

## 8. Frontend implementation conventions

Tailwind is configured in CSS with `@import 'tailwindcss'`, `@source`, and `@theme`. Preserve this v4 approach. Do not introduce a v3-style Tailwind configuration for this project.

Keep common tokens and shell rules in `app.css`. Use a page/workspace scope for custom CSS, following `.dashboard-overview`, `.category-workspace`, `.group-workspace`, and `.domain-workspace`. Avoid global element selectors that change unrelated pages.

`app.js` imports workspace modules, registers Alpine data and stores, and calls `Alpine.start()` once. It also imports the directory CSS files. `app.css` imports `dashboard.css`. Follow these existing entry points when adding styles or interactions.

Keep chart mounts isolated with `x-ignore` so Alpine and React do not both manage the same DOM. Follow the lazy import in `overview.js` and the `update()`/`destroy()` lifecycle in `charts/mount-charts.jsx`. Retain loading/error fallbacks, reduced-motion behavior, and cleanup of chart roots and listeners. Chart pages follow the existing `vite-preamble` stack for `@viteReactRefresh`.

Use complete, discoverable Tailwind class names. If JSX is added outside the currently scanned dashboard directory, review the `@source` declarations so its utilities are included in the build.

Use named routes for navigation in new Blade markup. Reuse the local icon map and existing assets; do not bring in another icon library or remote dashboard stylesheet. Changes to project dependencies require approval under `AGENTS.md`.

## 9. How to implement the same design

### Adding a page in this project

1. Read this guide, the applicable project rules, and the closest existing page and component files.
2. Choose the overview or directory composition based on the page's content.
3. Create the Blade view in the existing page directory and extend the shared layout.
4. Compose existing dashboard components. Add narrowly scoped components only when the existing ones do not fit.
5. Match the documented typography, colors, spacing, borders, and responsive behavior.
6. Add Alpine state through the existing JavaScript module/registration pattern only when interactions need it.
7. Build the frontend and verify desktop, collapsed-sidebar, mobile, keyboard, and relevant loading/error/empty states.

Minimal static page skeleton:

```blade
@extends('layouts.dashboard')

@section('title', 'Page title')

@section('content')
    <div class="min-w-0">
        <header class="mb-6 flex flex-wrap items-center justify-between gap-5">
            <div>
                <h1 class="text-3xl font-semibold tracking-tight text-ink">Page title</h1>
                <p class="mt-2 text-sm text-ink-soft">Short supporting description.</p>
            </div>
        </header>

        <x-dashboard.panel title="Section title" caption="Short section description.">
            <p class="text-sm text-ink-soft">Page content.</p>
        </x-dashboard.panel>
    </div>
@endsection
```

For a directory page, replace the sample panel with the toolbar/table composition and add the matching drawer and confirmation dialog. The sample intentionally has no JavaScript dependencies beyond the shared layout.

### Reproducing the design in another project

1. Use the custom DiamondLinks shell as the reference template. Establish the theme tokens, Outfit font, Lucide outline icons, neutral canvas, and orange accents first.
2. Reproduce the 260px/84px sidebar, 64px header, 1024px navigation breakpoint, 24px content padding, and white footer.
3. Build shared navigation, panel, field, button, table, drawer, dialog, and toast components before assembling pages.
4. Reproduce the overview and directory compositions above. Adapt page names and content to the target application while retaining their visual hierarchy.
5. In another Laravel project, adapt the Blade components, CSS, Alpine stores, Vite setup, and font integration together. Review route references, asset paths, component props, and state dependencies; copying the layout alone is insufficient.
6. If the target uses a different framework, translate these component responsibilities and visual values into that framework. Keep one owner for each interactive subtree and match the same responsive and keyboard behavior.
7. Add React/Recharts only if charting is needed. Preserve the adapted chart primitives' license notice if copying them.
8. Compare the resulting pages against the reference at narrow, desktop, and wide widths before considering the reproduction complete.

## 10. Completion checklist for UI changes

- [ ] The page uses the custom DiamondLinks shell and the appropriate page composition.
- [ ] Existing reusable components and source conventions were checked first.
- [ ] Outfit typography, orange accents, neutral surfaces, and spacing match sibling pages.
- [ ] The expanded, collapsed, and mobile sidebar states work without layout overlap.
- [ ] Narrow layouts wrap controls and confine wide-table scrolling to the table region.
- [ ] Drawers and dialogs retain focus, keyboard, close, and scroll behavior.
- [ ] Loading, disabled, error, and empty states are readable where relevant.
- [ ] Icons, labels, focus indicators, and reduced-motion behavior remain consistent.
- [ ] Charts, if present, have explicit dimensions, fallbacks, and isolated React mounts.
- [ ] `npm run build` succeeds after frontend implementation changes; use `npm run dev` during development.
- [ ] Relevant existing tests are run for behavior changes. Follow `AGENTS.md` for PHP formatting and testing when PHP files change.

To direct another editor, use: **"Read FRONTEND_DESIGN_GUIDE.md and AGENTS.md first. Implement this page using the existing DiamondLinks custom Blade dashboard, its components, Outfit typography, orange/neutral palette, and documented responsive page structure."**
