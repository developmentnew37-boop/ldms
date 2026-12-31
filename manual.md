# LDMS dashboard manual

This file describes the admin shell added for the links app: what was built, which components exist, how the admin page uses them, and which routes are live.

## What was built

`/admin` is a light dashboard layout. The canvas is gray, the cards and header are white, and the sidebar is off-white. The home page `/` is still the Laravel welcome page and still uses its own Outfit styling.

The shell has four regions:

- **Sidebar** — the favicon inside a small rounded frame, the wordmark LDMS, the tagline LINK DISTRIBUTION, and the primary navigation. The dashboard, including the sidebar, uses Outfit. Hovering the brand (or tapping it on a touch screen) shows “Link distribution management system”. A selected or hovered row is a gray wash with dark text. On a large screen the sidebar collapses to an 84px icon rail. Labels fade out, and the open navigation group closes. On a small screen the same menu button opens an overlay drawer instead of collapsing the rail. Widening the window into the large breakpoint closes that drawer.
- **Topbar** — the menu button.
- **Navbar** — a bordered search field (hidden below the medium breakpoint), a notifications menu, and an account menu. Search does not submit. The account trigger shows an icon, the word Admin from the small breakpoint up, and a chevron. The menu rows are buttons and do not link anywhere yet.
- **Footer** — the name LDMS and the current year.

Motion uses a 280ms sidebar width change and 200ms menus, with the easing `cubic-bezier(0.4, 0, 0.2, 1)`. Reduced-motion preferences shorten those transitions. The collapsed choice is stored in `localStorage` under `ldms-sidebar` and applied before paint.

Alpine.js keeps the open and closed state in one store, `shell`.

## Component types

There are 12 Blade component types.

| Component | Role |
| --- | --- |
| `x-dashboard.sidebar` | Rail, brand, and navigation list |
| `x-dashboard.brand` | Framed favicon, LDMS, the tagline, and the full-name tooltip |
| `x-dashboard.nav-link` | One icon and label. A link only when an `href` is passed |
| `x-dashboard.nav-group` | Accordion group with a chevron and a smooth height change |
| `x-dashboard.tooltip` | Shared card. Hover on a pointer; tap only on touch |
| `x-dashboard.topbar` | Menu button |
| `x-dashboard.navbar` | Search and the two menus |
| `x-dashboard.dropdown` | One menu, used for notifications and account |
| `x-dashboard.footer` | Name and year |
| `x-icon` | Lucide outline, chosen by name |
| `x-dashboard.stat` | One empty card: icon, dash, and “No records yet” |
| `x-dashboard.panel` | White card with a title and caption |

The layout file `resources/views/layouts/dashboard.blade.php` is not one of those components. It only assembles the shell around the page content.

## Page `/admin`

The page view is `resources/views/admin/dashboard.blade.php`. It uses the layout, and the layout includes the shell. Counts below are instances, not types.

Layout pieces:

- sidebar 1
- brand 1
- topbar 1
- navbar 1
- footer 1
- nav-group 2 (Links, Distribution)
- nav-link 7 (Dashboard, All links, Campaigns, Queues, Rules, Reports, Settings)
- dropdown 2 (notifications, account)
- tooltip 6 (brand, Dashboard, Links, Distribution, Reports, Settings)
- icon 19

The 19 icons are 5 top-level navigation icons (Dashboard, Links, Distribution, Reports, Settings), 4 child-link icons (All links, Campaigns, Queues, Rules), 2 group chevrons, one each for the menu button, search, bell, and account, the account chevron, and 3 stat-card icons (Links, Campaigns, Queues). Dropdown rows are text only.

Page body, separate from the layout:

- stat 3 (Links, Campaigns, Queues), each showing a dash and “No records yet”
- panel 6 (Dashboard, Insights, Overview, Sources, Activity, Recent links)

Every card spans the full width on a small screen. From the large breakpoint the three stat cards share a row. From the extra-large breakpoint the other cards use the 8- and 4-column split. Sources is its own empty card and does not repeat the three stat labels. Overview is an empty plot. Recent links is a table with Name, Status, and Updated headers and one empty message. There are no sample figures.

Only Dashboard is a real link. It points at `/admin`. The other navigation items, and the notification and account rows, are buttons.

## Routes and endpoints

| Method | Path | Name | Purpose |
| --- | --- | --- | --- |
| GET | `/` | — | Welcome page |
| GET | `/admin` | `admin.dashboard` | Admin dashboard |
| GET | `/up` | — | Health check, registered by the framework |

There are no API routes.
