---
name: wordpress-basics
description: For AI not familiar with WordPress - posts and pages, statuses, revisions, blocks, categories and tags, Media Library, menus and navigation, templates, widgets, permalinks, homepage settings, custom post types and common pitfalls, each with the matching YS MCP tools.
applies_to:
  post_types: [post, page, attachment, wp_block, wp_template, wp_template_part, wp_navigation]
---
# WordPress basics (for AI)

> This is a shared-layer skill bundled with YS MCP (`wordpress-basics`). The site can override it with a file of the same name in `wp-content/ys-mcp-skills/`; `skill-get` returns the version in use.
> The tool names below omit the prefix `ys-mcp__` (e.g. `posts-list` is actually `ys-mcp__posts-list`). Whether a tool can be used depends on this agent's grants: a tool not listed in tools/list is not granted, so ask the user to contact the site administrator.
> The sections "Templates and template parts" and "Style hierarchy and theme.json" are adapted from WordPress/agent-skills (github.com/WordPress/agent-skills, `skills/wp-block-themes`, commit `32ea909f7d01`, GPL-2.0-or-later, Copyright (C) 2026 WordPress Contributors); the rest was written for YS MCP.

## Remember first

1. **Read before you change**: before changing anything, read the current content with `post-get` or `blocks-get` and edit what you read; do not rewrite the whole post from memory.
2. **Visitors see published things immediately**: before changing published (publish) posts, pages, menus or homepage settings, confirm with the user. For big changes, you can first copy it to a draft with `post-duplicate`, finish the changes there, and then let the user decide.
3. **Deleting goes to the trash first**: after `post-trash` you can restore with `post-restore`; by default WordPress empties the trash automatically after 30 days. Permanent deletion (`post-delete`) cannot be recovered.
4. **No inline styles, no scripts**: for styling use block attributes and the design tokens of the theme (theme.json), see `wp-block-style`; `<script>`, event attributes such as `onclick`, and `javascript:` URLs are always rejected. Do not rewrite them to get around this.
5. **Send only the fields to change**: fields not sent to `post-update` are not touched; sending an empty string clears that field.
6. **Products, orders and coupons are not posts**: the post tools do not cover transaction data. For WooCommerce see `woocommerce-basics`, for YS CART see the `yscart` guide.
7. **Ask when unsure**: a request may be done in two ways (e.g. "change the homepage" may mean changing the content of the page used as the homepage, or changing the setting for "which page the homepage shows"); ask before you act.

## Posts and pages

| | Post (post) | Page (page) |
|---|---|---|
| Purpose | Content ordered by time: news, blog | Fixed content: about us, contact us, services |
| Categories, tags | Yes (`category`, `post_tag`) | Not by default |
| Hierarchy | No | Has a parent page (`parent`); the URL includes the parent's slug |
| Where it appears | Post list page, category pages, RSS | Visible only when added to a menu or linked |
| Layout | The theme's single post template | Can use a separate page template (`post-templates-list`) |

- Tools: `posts-list` (`post_type=post` or `page`; `status=any` does not include the trash), `post-get` (`content` is the raw block markup), `post-create` (creates a draft by default), `post-update`, `post-duplicate`.
- **Custom post types** (CPT): content types registered by a plugin or theme, such as portfolio, events or FAQs. First use `post-types-list` to see which types this site has and which fields and taxonomies they support, then use the same post tools (`post_type` takes the type slug).
- Types the post tools do not cover: attachments (use the media tools), templates and navigation (see below), synced patterns `wp_block` (not allowed by default), transaction data (products, orders, coupons, subscriptions, and YS CART data).

## Status (post_status)

| Status | Slug | Meaning | How |
|---|---|---|---|
| Draft | `draft` | Visible only in the admin | `post-create` creates a draft by default |
| Pending | `pending` | Written and waiting for an editor's review (contributors can only get this far) | `status=pending` in `post-update` |
| Published | `publish` | Public, visible to visitors | `status=publish` |
| Scheduled | `future` | Published automatically at a set time | `post-schedule` (`date` in the site's timezone `YYYY-MM-DD HH:MM:SS`, must be in the future) |
| Private | `private` | Visible only to logged-in accounts with permission to view private content (usually editors and administrators) | `status=private` |
| Trash | `trash` | Deleted but can still be restored | `post-trash`, `post-restore` |

- To let people who are not logged in see draft, pending or scheduled content: `preview-link-create` creates a time-limited preview URL that needs no login.
- Changing published, scheduled or private content back to draft always requires administrator approval in YS MCP.
- Scheduled posts are published by WordPress's scheduling mechanism (WP-Cron); if nobody visits the site for a long time, they may be published a little late.

## Revisions

- Each time a post or page is saved, WordPress keeps a revision; `post-update` also saves one before changing the content.
- `revisions-list` lists revisions, `revision-compare` compares differences (you can compare with the current content, `current`), and `revision-restore` restores (the current content is saved before restoring, so a wrong restore can be undone).
- If something breaks, first look for a revision to restore; do not rewrite it from memory. The site may limit the number of revisions, so not every version is necessarily kept.

## Blocks

- Content is HTML plus block comments (block markup): `<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->`. For the full syntax and examples see `wp-block-markup`.
- In the comments, core blocks omit `core/` (write `wp:heading`); tool parameters, `block-types-list` and a skill's applies_to use the full name `core/heading`.

| Block | Purpose |
|---|---|
| `core/paragraph` | Paragraph |
| `core/heading` | Heading. The page title is already h1, so body headings start at h2 and go down in order without skipping levels |
| `core/image` | Image (use images from the Media Library, see below) |
| `core/list` | List |
| `core/group` | Container: wraps a set of blocks to set background, spacing and layout |
| `core/columns`, `core/column` | Columns; `core/column` can only be placed inside `core/columns` |
| `core/buttons`, `core/button` | Buttons; `core/button` can only be placed inside `core/buttons` |
| `core/cover` | Text over a background image or color (banner) |
| `core/media-text` | Image and text side by side |
| `core/embed` | Embeds external content such as YouTube: just give the URL, do not write an `<iframe>` |
| `core/query` | Automatically lists posts (for lists that change, such as latest news) |
| `core/spacer`, `core/separator` | Spacing, separator line |
| `core/html` | Custom HTML: also has to pass the unsafe HTML check; do not use it if other blocks can do the job |

- To change one block, do not rewrite the whole post: `blocks-get` reads the block tree (each block has a `path`) → `block-update` changes, `block-insert` adds, `block-move` moves, `block-delete` deletes. Pass the `expected_hash` you just read on every write.
- Look up attribute names and types first with `block-types-list` (give `name=core/heading`, for example).
- Plugin blocks (e.g. `greenshift-blocks/*`, `woocommerce/*`) have their own rules; first read the `related_skills` attached to the tool response and the corresponding guides.
- Use the theme's presets for color, font size and spacing (`"backgroundColor":"primary"`, `"fontSize":"large"`); do not hard-code color values or write inline styles, see `wp-block-style`.

## Categories and tags

- Category `category`: hierarchical (can have child categories); every post belongs to at least one, and goes to the default category when none is specified (often called "Uncategorized"; the default category cannot be deleted).
- Tag `post_tag`: free keywords without hierarchy.
- Both are taxonomies, and each item in a taxonomy is called a term. Product categories `product_cat` and product tags `product_tag` are a separate set, not connected to post categories.
- Tools: `terms-list` (`taxonomy=category` or `post_tag`), `terms-assign` (`mode=replace`, `append`, `remove`; tags can be given by name and are created if missing), `term-create`, `term-update`, `term-delete` (requires approval). `categories` and `tags` in `post-create` take IDs.
- Do not create a new category for every post: first look at the existing ones with `terms-list`, and ask the user if none fits.

## Media Library and featured images

- Images and files are kept in the Media Library; each file is an attachment (`attachment`) with its own ID.
- Steps to place an image: find an existing one with `media-list` → if there is none, `media-upload` (base64, small files) or `media-sideload` (download from a public URL) → get the ID and URL → insert `core/image` (attribute `"id":ID`, and `class="wp-image-ID"` on the img).
- Do not reference image URLs on external sites or placeholder image services directly: external sites change, block and slow down.
- Alternative text (alt) must describe the image; leave it empty only for purely decorative images. `media-update` can change alt, title, caption and description.
- The featured image is the representative image used in post lists and share cards: `post-featured-image-set` (`media_id=0` removes it).
- `media-delete` deletes the file and all its sizes, and pages using it will show a broken image; check where it is used with `media-get` before deleting.

## Menus and navigation

- Classic menu: used by classic themes, attached to the theme's menu locations. Tools: `menus-list`, `menu-get`, `menu-create`, `menu-item-add`, `menu-item-update`, `menu-items-reorder`, `menu-item-delete`, `menu-location-set`.
- Navigation (post type `wp_navigation`): used by block themes; the `core/navigation` block in the header points to a `wp_navigation` post with `ref`. Tools: `navigations-list`, `navigation-get`, `navigation-create`, `navigation-update`, `navigation-link-add`.
- First check `block_theme` of the current theme with `themes-list`: `true` usually means change the navigation, `false` means change the classic menu. If you change the wrong kind, the front end does not change.
- Menus are shared across the whole site and a change affects every page; confirm with the user first.

## Templates and template parts

- The layout of a block theme is made of templates. A template `wp_template` determines the full-page layout of one kind of page (`index`, `single`, `page`, `archive`, `home`, `front-page`, `404`, `search` and so on); a template part `wp_template_part` is a shared piece, such as `header` or `footer`, referenced in templates with `core/template-part`.
- The templates in the theme files are the defaults; once changed in the Site Editor, they are stored in the database as a `wp_template` or `wp_template_part` post that overrides the theme file. "Clear customizations" goes back to the version in the theme file.
- YS MCP's post tools do not cover templates. To change them, use `rest-request` to call `/wp/v2/templates` and `/wp/v2/template-parts` (an administrator must first grant these routes in this agent's "REST route grants"). Template IDs look like `theme_slug//slug` (e.g. `twentytwentyfive//single`).
- Changing a template changes every page of that kind on the site. To change only one page, change that page's content, or switch its page template with `template` in `post-update`; do not change the template.
- Classic themes (`block_theme` is `false`) do not have this kind of template; the layout is written in the theme's code files, and YS MCP does not change theme files.

## Style hierarchy and theme.json

- The site-wide design of a block theme is written in the theme's `theme.json`: `settings` determines which options the editor offers (color palette, font sizes, spacing scale), and `styles` determines the default look.
- Order of application: WordPress defaults → the theme's theme.json → child theme → user customizations (global styles in the Site Editor, stored in the database). Later ones override earlier ones, so after the user has changed styles in the Site Editor, the defaults in the theme's theme.json may look as if they have no effect.
- When a style change has no effect, first check: whether you changed a theme that is not active, whether user customizations override it, and whether the preset slug is misspelled (see `wp-block-style`).
- After the user has picked a style variation, the choice is stored in the database; when the theme files change, what the user sees does not necessarily change with them.
- Which design tokens this site has: if granted, read `GET /wp/v2/global-styles/themes/<theme_slug>` with `rest-request` (look at `settings.color.palette`, `settings.typography.fontSizes`, `settings.spacing.spacingSizes`), or use `blocks-get` to see which slugs existing pages use.

## Widgets

- The sidebar and footer columns of classic themes are called widget areas (sidebars), and they hold widgets. Since WordPress 5.8, widget areas are also edited with blocks (some sites use a plugin to go back to classic widgets).
- Block themes have no widgets: the same things go in template parts (e.g. `footer`).
- Read with `widgets-list` and prepare changes with `widgets-changeset-draft`; `/wp/v2/sidebars` and `/wp/v2/widgets` are read only through `rest-request`. Read first, and confirm with the user before publishing.

## Slugs and permalinks

- The slug is the part of the URL that identifies this post (e.g. `about-us` in `/about-us/`). Use lowercase letters, numbers and hyphens; Chinese slugs are encoded into a very long `%E4%B8%AD…`, so changing them to English is recommended.
- Slugs cannot be repeated at the same level; WordPress automatically appends `-2`.
- The permalink structure is under "Settings → Permalinks" (readable with `site-settings-get`). Changing the structure breaks all old URLs on the site; do not change it on your own.
- Changing the slug of a post: WordPress remembers the old slug and automatically redirects the old URL to the new one. Changing the slug of pages and other hierarchical types does **not redirect**, and old links return 404; confirm with the user before changing, and ask them to add a redirection if needed.
- When URLs of a new custom post type or taxonomy return 404: `permalinks-flush` rebuilds the rewrite rules.

## Homepage and posts page

- "Settings → Reading" determines what the homepage shows: `show_on_front=posts` (latest posts) or `page` (a specific page as the homepage, `page_on_front`); with `page`, you can also specify the posts page `page_for_posts`.
- Tools: `site-settings-get` reads; `site-front-page-update` changes the homepage and posts page; `site-reading-update` changes reading settings such as posts per page. The homepage is the face of the whole site, so confirm with the user first.
- Block themes also have templates: if there is a `front-page` template, the homepage always uses it; the `home` template is used for the posts page. If the setting changed but the front end did not, check the templates first.

## WordPress official abilities

- WordPress has the Abilities API from 6.9. YS MCP also lists the abilities registered by WordPress core and other plugins as tools; on the authorization page, those of WordPress core are in the "WordPress official abilities" group. The tool name is the ability name with `/` replaced by `__`, e.g. `core/get-site-info` is `core__get-site-info`.
- Core currently provides the read-only `core/get-site-info` (site name, URL, language, version), `core/get-user-info` (the currently bound account) and `core/get-environment-info` (PHP, database and WordPress versions).
- Third-party abilities also need to be granted by an administrator, and writes also go through the unsafe HTML and URL checks and require approval according to the mode. YS MCP does not provide a tool that "runs any ability on your behalf" (e.g. `mcp-adapter/execute-ability` of the official MCP Adapter).

## Common pitfalls

1. **Rewriting the whole post**: sending the full `content` with `post-update` to change just one section easily loses content others just changed or the settings of plugin blocks. Use the block tools to change one section.
2. **Skipped heading levels, multiple h1s**: body headings start at h2 and go h2 → h3 → h4 in order.
3. **Images with external URLs**: put them in the Media Library first and then insert them; write the alt text.
4. **Changing the wrong kind of menu**: changing a classic menu in a block theme, or the navigation in a classic theme, does not change the front end.
5. **Changing a page slug without knowing it causes a 404**: pages are not redirected automatically.
6. **Changing a template for one page**: templates affect all pages of the same kind on the site.
7. **Hard-coded colors, inline styles**: they break when the theme or color scheme changes and may also be rejected; use presets.
8. **Treating products and orders as posts**: use the store tools (the `woocommerce-basics` or `yscart` guide).
9. **Working around checks**: when something is rejected, remove that part as the error message says and resend; do not write it another way to get around the check.

## Other guides

- `core`: full parameters and rules of the core tools.
- `wp-block-markup`: block markup syntax and examples of common core blocks.
- `wp-block-style`: using the theme's design tokens, common mistakes and accessibility.
- `rest`: grants and limits of `rest-request`.
- Sites with WooCommerce: `woocommerce-basics`, `woocommerce`; sites with YS CART: `yscart`.
