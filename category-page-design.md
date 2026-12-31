# Categories page: design and implementation guide

This guide describes the implemented Categories workspace at `/admin/categories`, including its visual design, component structure, interactions, and maintenance rules.

## 1. Design direction

The category directory is the main focus of the page. The previous large creation form has been replaced by a compact header and a create/edit drawer that opens only when needed.

The design follows the existing DiamondLinks theme: Outfit typography, a light gray page background, white surfaces, dark text, thin neutral borders, and orange primary actions. It uses real category records supplied by Laravel, without demo rows, decorative avatars, or unrelated summary cards.

The sidebar, branding, navbar, footer, dashboard charts, database schema, and authorization rules were not changed by this redesign.

## 2. Page layout

```text
Categories [total count]                         [+ New category]
Organize your domains. Keep every destination easy to find.

+------------------------------------------------------------------+
| Category directory             [Search...] [All categories v]      |
| A shared structure for your domains.                              |
|------------------------------------------------------------------|
| Name        | Slug          | Owner   | Description       | Actions |
| Default     | default [copy]| System  | No description    | Protected|
| Category    | slug [copy]   | Owner   | Description...    | Edit  Del|
|------------------------------------------------------------------|
| 1-10 of N categories           Rows per page [10]     < 1 / N >     |
+------------------------------------------------------------------+
```

The heading count shows the total number of categories available to the current user. The table footer shows the filtered result range and also shows the total when filters narrow the list.

### Table columns

| Column | Presentation and behavior |
| --- | --- |
| Name | Medium-weight text; sortable. The default category also shows a small lock and “System default.” |
| Slug | Quiet monospace text with a copy button; sortable. Long slugs can wrap. |
| Owner | Shows the returned owner name, “System” for the default category, or “You” when an owner is omitted; sortable. |
| Description | Receives the remaining column space. Text longer than 140 characters is shortened with a Show more / Show less control. Missing text displays “No description.” |
| Actions | A pencil-and-Edit button plus a separate delete icon. The default row instead explains that it cannot be edited or deleted. |

Name and Slug each occupy 20% of the table width, Owner occupies 13%, and Actions uses 154px. Description receives the remainder. These columns stay separate on mobile.

## 3. Visual specifications

| Element | Implemented styling |
| --- | --- |
| Typography | Existing Outfit font; 30px semibold page heading; 14px table text; 12px table headings and supporting labels |
| Brand accent | Existing `--color-logo`: `#ff4a17` |
| Main surface | White, 1px neutral border, 12px corner radius |
| Table heading | `#fafafa` background, sentence-case labels, 12px vertical padding |
| Table cells | 18px vertical and 20px horizontal padding; top-aligned content |
| Row separators | Fine `#f0efed` borders |
| Row hover | Subtle warm `#fffcf8` background |
| Saved row highlight | `#fff1e6` background for approximately 2.4 seconds |
| Primary button | Orange background, white text, 40px minimum height, 8px corner radius |
| Search field | 40px height, visible neutral border, leading search icon |
| Destructive action | Restrained red; filled red is reserved for the explicit confirmation action |
| Keyboard focus | Orange 2px outline with a 3px offset on workspace controls; fields also retain their existing focus styles |
| Drawer | Right-aligned, up to 480px wide, full viewport height, white surface |
| Modal backdrop | Dark overlay at 30% opacity |
| Motion | 150–180ms control/row transitions and drawer entry; disabled under reduced-motion preferences |

## 4. Table interactions

- **Search:** searches names, slugs, displayed owners, and descriptions locally, with a 200ms debounce. Matching ignores case and surrounding query whitespace.
- **Type filter:** All categories, Custom, or System default. Search and type filters work together.
- **Sort:** clicking Name, Slug, or Owner toggles ascending/descending order. The initial order is default first, then newest ID first. The default category remains first among matching results for every sort order.
- **Pagination:** 10 rows initially, with 10/25/50 options. Search, filter, sort, and page-size controls reset to page one.
- **Empty states:** an empty library offers category creation; zero matching results offers Clear filters.
- **Copy:** the slug button shows a check and “Copied” after success. Clipboard failure displays an inline explanation so the user can copy the slug manually.
- **Long descriptions:** expansion is controlled independently per category through a keyboard-accessible button.

All filtering and sorting operate on the records already returned by the server. They do not fetch additional records or broaden access permissions.

## 5. Create and edit drawer

New category and Edit open the same native modal `<dialog>`, with the Name field focused initially. The form reuses the existing Name and Description field component.

The drawer contains a title, close button, fields, inline errors, a description character count, and a sticky footer with Cancel and Create category / Save changes.

- Name is required and checked against the existing 255-character limit.
- Description is optional and checked against the existing 500-character limit.
- The server remains responsible for full validation, including slug uniqueness and valid names.
- The slug is generated by the existing backend from the name; it is not an editable field.
- Cancel, the close button, and Escape request dismissal. If either field changed, an inline **Discard changes?** choice appears, offering Keep editing or Discard changes.
- Backdrop clicks do not dismiss the drawer.
- While saving, fields and closing controls are disabled and repeated submission is blocked.
- Validation and connection errors remain inside the drawer; entered values are preserved.
- After success, the returned category updates the local list. The drawer closes, the affected row is focused and revealed on its correct page, and its background is briefly highlighted.
- The chosen sort remains intact. Search or type filters are cleared individually only when they exclude the saved row.

## 6. Delete confirmation

The delete icon opens a separate native confirmation dialog that names the category and initially focuses Cancel. Opening it does not send a delete request.

Only the explicit Delete category button sends the request. During deletion, repeat requests and dismissal are blocked. On failure, including “This category is in use,” the dialog remains open and shows the server message; the row remains in the table.

After success, the row is removed, the page number is clamped to the remaining pages, and the result is announced. Focus moves to a remaining row action or the table heading when no action is available.

The default category cannot open either the edit or delete flow. Existing server-side protections remain authoritative.

## 7. Component and file structure

```text
resources/views/admin/categories.blade.php
resources/views/components/dashboard/
    category-list.blade.php
    category-toolbar.blade.php
    category-drawer.blade.php
    category-form.blade.php
    category-delete-dialog.blade.php
    field.blade.php                      (existing shared fields)
resources/views/components/icon.blade.php (existing icon component)

resources/js/categories/
    workspace.js
    category-table.js
resources/js/app.js

resources/css/categories.css
```

| File | Responsibility |
| --- | --- |
| `admin/categories.blade.php` | Composes the page, header, count, table, dialogs, and live announcement region. Supplies initial category data and URLs. |
| `category-list.blade.php` | Composes the table surface, toolbar, rows, empty states, and pagination. |
| `category-toolbar.blade.php` | Directory title, search, type filter, and clear-filter control. |
| `category-drawer.blade.php` | Modal drawer shell, heading, and close behavior. |
| `category-form.blade.php` | Fields, errors, unsaved-change prompt, and sticky action footer. |
| `category-delete-dialog.blade.php` | Named delete confirmation, pending state, and request errors. |
| `workspace.js` | Alpine state, dialog lifecycle, validation, requests, pagination, copy feedback, and focus restoration. |
| `category-table.js` | Pure owner-label, matching, and sorting functions. |
| `categories.css` | Category-prefixed control, table, dialog, responsive, and motion styles. |
| `app.js` | Retains the `categoryForm` registration and imports the category stylesheet. |

The page uses Blade, Alpine.js, Tailwind utilities, and the existing Lucide icon component. It adds no dependencies and uses no React for category rendering or state.

## 8. Data and request contracts

The initial records are serialized into `data-categories` and read by Alpine. Category values are displayed through `x-text`, not injected as HTML.

| Operation | Existing endpoint | Payload |
| --- | --- | --- |
| Load | `GET /admin/categories` | Server-rendered page and permitted category records |
| Create | `POST /admin/categories` | FormData containing Name and Description fields |
| Update | `PATCH /admin/categories/{id}` | JSON containing `name` and `description` |
| Delete | `DELETE /admin/categories/{id}` | No request body |

Requests retain same-origin credentials, JSON response headers, and the XSRF token from the existing cookie. Authentication responses redirect to login or the server-provided redirect. Successful create/update responses supply the category used to update the table.

## 9. Responsive and accessibility behavior

- The table has a 960px minimum width and scrolls horizontally inside its own container. Columns are not merged into cards on small screens.
- The heading and toolbar controls wrap when needed.
- Below 640px, the drawer occupies the full viewport width.
- Native modal dialogs provide modal focus behavior. The implementation sets initial focus, handles Escape, and restores focus after closing.
- Column sorting uses `aria-sort`; icon buttons have category-specific accessible names.
- Description expansion exposes `aria-expanded` and `aria-controls`.
- Result counts and action outcomes use polite live regions. Form and delete errors use alert regions.
- Motion is disabled when the user requests reduced motion.

## 10. Asset loading and the missing-style fix

The category stylesheet is explicitly imported in `resources/js/app.js`:

```js
import categoryWorkspace from './categories/workspace.js';
import '../css/categories.css';
```

It is no longer imported through `resources/css/app.css`. During development, Vite was serving an older direct CSS response without the category rules, while its JavaScript CSS module response and production bundle contained them. The explicit JavaScript import loads the category styles through Vite's style injection path.

If buttons appear as plain text, table padding disappears, or search icons overlap their input text, check stylesheet loading before changing the design:

1. Confirm the stylesheet import above is present.
2. Confirm the Vite server referenced by `public/hot` is running when using development assets.
3. Refresh the browser with Ctrl + Shift + R after asset changes.
4. Use `npm.cmd run dev` for development or `npm.cmd run build` for production assets. On this Windows environment, use `npm.cmd` if PowerShell blocks the `npm` shim.

## 11. Verification and maintenance

Checks completed during implementation:

- Production asset build passed, including after the stylesheet-loading fix.
- 13 category JavaScript tests passed.
- 2 category Blade rendering tests and 4 existing dashboard tests passed together.
- Blade compilation passed; modified PHP/Blade files received targeted Pint formatting.
- Development asset responses were checked for the explicit CSS import and category styling rules.

Limitations recorded during implementation:

- The existing 25 category database feature tests could not run successfully because PostgreSQL database `ldms_testing` was missing. Their CRUD, ownership, and protection coverage was not reverified.
- Browser access was unavailable, so desktop/mobile appearance, real keyboard navigation, and the post-fix visual result still require browser verification.
- `pint --dirty` was unavailable because this workspace has no Git metadata; targeted Pint formatting was used instead.

Relevant commands from the project root:

```powershell
node --test tests/Unit/category-workspace.test.js
php artisan test --compact tests/Feature/CategoryWorkspaceViewTest.php tests/Feature/AdminDashboardTest.php
php artisan test --compact tests/Feature/CategoryTest.php
npm.cmd run build
```

For future changes, keep markup in the focused Blade components, interactions in `workspace.js`, and filtering/sorting rules in `category-table.js`. Reuse existing fields and icons, keep category selectors isolated from the shared shell, preserve the real endpoint and permission contracts, and check both development and production asset loading when modifying styles.
