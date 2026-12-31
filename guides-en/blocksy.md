# Blocksy theme settings and widgets

To change Blocksy's header, footer, color palette, typography, container width, per-page-type layout, or widgets, always follow this order:

1. **Read first**: `blocksy-settings-get` (for widgets, `widgets-list`). Use `section` to look at the summary and find the setting to change, then use `keys` to get that setting's full original value and the `revision`.
2. **Understand the structure**: the header and footer are each one whole builder setting (`header_placements`, `footer_placements`) that contains the elements, rows and cells; first determine which version, which element and which cell you need to touch.
3. **Make small changes**: change one thing at a time. Take the full original value you read, change only what needs changing, and send the whole value back to the draft tool, with `based_on_revision` set to the `revision` returned by the read.
4. **Let a person preview it**: a draft does not change the front end. Ask the user to open the returned `preview_url` (the Customizer in the admin) to confirm the appearance; `front_preview_url` (front end) is only suitable for checking text and colors.
5. **Publish after confirmation**: once the user has seen the preview and said it is fine, publish with `blocksy-changeset-publish`; it takes effect site-wide immediately, and a snapshot is saved automatically before publishing. Whether approval is needed follows the grant setting: new grants are automatic by default, and the administrator can change it to require approval (in which case an approval request number is returned).
6. **Restore if something is wrong**: `blocksy-restore` switches back from a snapshot (always needs site administrator approval). By default it only switches back the keys changed by that publish, and keeps other keys that someone changed afterwards.

What you can change is an allowlist, and any setting not on it is rejected; when a setting outside the allowlist needs changing, ask the user to change it in "Appearance → Customize".

## Tools

| Tool | Risk | Purpose |
|---|---|---|
| `ys-mcp__blocksy-settings-get` | Read | Read Blocksy's theme settings. `section`: `header`, `footer`, `colors`, `layout`, `content`; if omitted, returns the full summary. `keys` reads the full original values of the given settings (for editable settings that were never saved, Blocksy's default value is included). Returns `revision`. |
| `ys-mcp__blocksy-post-options-get` | Read | Read a single post's Blocksy layout settings (`post_id`); returns `revision`. |
| `ys-mcp__blocksy-changeset-draft` | Write | Create or update a theme settings draft (does not change the front end). `settings` is "setting ID → new full value", at most 20 per call; `null` removes that key from the draft. |
| `ys-mcp__widgets-list` | Read | List the widgets in each widget area; block widgets include the full block content. Returns `revision`. |
| `ys-mcp__widgets-changeset-draft` | Write | Create or update a widget draft: `add`, `update`, `move`, `delete`. |
| `ys-mcp__blocksy-changeset-get` | Read | Without `changeset_uuid`: lists the unpublished drafts created by YS MCP (with status, creator and age in days), the snapshots that can be restored (`backups[]`), the current revision, and the Blocksy Pro detection result. With `changeset_uuid`: that draft's content, preview URLs, keys that are out of date (`stale`), creator and expiry time. |
| `ys-mcp__blocksy-changeset-discard` | Write | Discard an unpublished draft (the site does not change). |
| `ys-mcp__blocksy-changeset-publish` | Write (follows the grant setting, automatic by default) | Publish a draft (theme settings or widgets); takes effect site-wide immediately. Before publishing it locks the draft and saves a snapshot; it verifies that what is actually published is the draft that was meant to be published, reads back and compares key by key after publishing, and purges the cache. Can be restored from the snapshot with `blocksy-restore`. |
| `ys-mcp__blocksy-restore` | Destructive, always needs approval | Restore theme settings and widgets from a snapshot: by default only the keys changed by that publish are switched back, and only `full: true` switches everything back; another snapshot of the current state is saved before restoring. |
| `ys-mcp__blocksy-post-options-update` | Write | Change a single post's Blocksy layout settings (allowlisted keys); takes effect directly, without a draft. |

All these tools require `edit_theme_options`; on the grants page they are in the "Change site-wide appearance" group and are not granted by default.

## Draft, preview, publish, restore

- **Draft**: `blocksy-changeset-draft` returns `changeset_uuid`, `changeset_revision`, `preview_url`, `front_preview_url`, `settings` (key-by-key diff: path, old value, new value) and `warnings`.
  - To keep editing the same draft, pass `changeset_uuid` and the latest `changeset_revision`. If someone else changed the draft, `changeset_revision` no longer matches and the call is rejected (`ys_mcp_revision_stale`). A change made between the check and the write is rejected in the same way, so other people's content is never overwritten.
  - Each key in the draft records the site's value at the time the draft was created. If the site is changed afterwards, those keys are listed in `stale` of `blocksy-changeset-get`, and publishing is rejected as well; discard the draft, read again and rebuild it.
  - Drafts more than 7 days old, counted from creation, are discarded automatically by the daily cleanup. In `blocksy-changeset-get`, `created_at`, `age_days` and `expires_at` are the creation time, the age in days and when it will be discarded; `created_by` and `updated_by` are the agent and account that created and last updated it. All returned times are in the site timezone.
- **Preview**: `preview_url` is the Customizer in the admin and requires login; rely on it to confirm the appearance. `front_preview_url` can be viewed without logging in, and the draft UUID in the URL is the key, so give it only to the people who need to review.
  - `front_preview_url` shows text, colors, element placement and widget content. Some Blocksy elements get part of their styles only inside the Customizer, for example the size of social icons, so the layout at this URL may be off and cannot be used to confirm the appearance.
  - When opened from `preview_url`, the top of the Customizer shows 「這是 YS MCP 的外觀草稿，請用 MCP 發布」 (this is an appearance draft from YS MCP; publish it through MCP) and the "Publish" button is disabled; settings changed in the Customizer cannot be saved into this draft either (the server returns `ys_mcp_pending_draft`). Use the draft tools to change the content, and always publish with `blocksy-changeset-publish`.
  - When an administrator opens "Appearance → Customize" themselves (without a draft in the URL), YS MCP's draft is not loaded automatically; they see the site's current settings.
- **Publish**: `blocksy-changeset-publish` takes `changeset_uuid` and `changeset_revision`. Before publishing, have the user look at the preview and confirm that it can be published.
  - Whether approval is needed follows the grant setting (new grants are automatic by default and publish directly). Before 1.4.0 publishing "always needed approval"; now site owners can maintain the site-wide appearance themselves. Restoring (`blocksy-restore`) still always needs site administrator approval.
  - When the grant is set to need approval, the first call returns "Approval request #N". The approval request lists what changed setting by setting, and also the draft's creator and creation time; widget content is truncated on screen, with the full length and sha256 attached so it can be checked against the full text returned by `blocksy-changeset-get`. Who can approve follows the site's approval rules (the user in "Connect AI Assistant → My approval requests", or a site administrator in "MCP Console → Approval requests"). After approval, call again with **exactly the same parameters** plus `_ys_approval_id: N`.
  - Publishing first locks the draft (its status becomes `pending`), after which the draft tools cannot change it; the lock requires that the content is still the one for `changeset_revision`, so if the draft was changed afterwards the lock fails and returns `ys_mcp_revision_stale`.
  - The returned `backup_id` is the snapshot from before publishing, and `readback: "ok"` means the key-by-key read-back matches the draft.
  - If what was actually published differs from what was meant to be published (some other path changed the draft during publishing), the snapshot from before publishing is switched back automatically and `ys_mcp_publish_mismatch` is returned; an error midway through publishing returns `ys_mcp_publish_failed`. Both error messages state the snapshot number, and `details` contains `{"kind":"backup","backup_id":N}`. When the site did not change, the draft is put back to `draft` and can be published again or discarded.
- **Restore**: `blocksy-restore` takes `backup_id` and `based_on_revision`, both from `backups[]` in `blocksy-changeset-get` (`based_on_revision` is `restore_revision`).
  - By default only the keys changed by that publish are switched back (`backups[].changed`); keys changed by someone else after publishing are listed in `backups[].changed_since` and marked with red rows in the approval request: those not changed by that publish are kept, and those that were changed by it are switched back to the snapshot's value.
  - Only `full: true` switches back all the options in the snapshot, which also overwrites other changes made after the snapshot. When the snapshot did not record the state after publishing (`after_recorded: false`), only `full: true` can be used; without it `ys_mcp_restore_needs_full` is returned.
  - Returns `mode` (`partial` or `full`), `restored_keys`, `kept_changes` (other people's changes that were kept) and `overwritten_changes` (those overwritten). `pre_restore_backup_id` is the snapshot from before the restore; if the restore was a mistake, use it to switch back.

## What you can change (allowlist)

| Setting ID | Content |
|---|---|
| `header_placements` | Header builder: settings of allowlisted elements (`items[].values`), which cell they are in, order, adding or removing; for version settings (`settings`), only the sticky header (`has_sticky_header`, `sticky_rows`, `sticky_effect`…), the transparent header (`has_transparent_header`, `transparent_behaviour`) and the header background are open. |
| `footer_placements` | Footer builder: same as above (the footer's cells are `rows[].columns`). |
| `colorPalette` | Color palette (`color` of `color1`…`colorN`). |
| `rootTypography`, `h1Typography`–`h6Typography` | Typography. |
| `maxSiteWidth`, `narrowContainerWidth`, `wideOffset` | Container width. |
| `{page type}_structure`, `{page type}_content_style`, `{page type}_content_area_spacing`, `{page type}_has_sidebar`, `{page type}_sidebar_position` | Content style and sidebar for each page type (e.g. `single_blog_post_content_style`, `single_page_structure`). |

- Open elements: `logo`, `offcanvas-logo`, `menu`, `menu-secondary`, `menu-tertiary`, `mobile-menu`, `button`, `search`, `cart`, `account`, `socials`, `text`, `copyright`, `language-switcher`, `offcanvas`, `trigger`, `widget-area-1`–`widget-area-6`. Settings of existing copies (e.g. `button:2`) can be changed; new copies cannot be added.
- Not open: the rows themselves (`top-row`, `middle-row`…), third-party plugins' elements, adding or deleting header or footer versions, the number of rows and cells, display conditions (`*_conditions`), popups, content blocks, and keys starting with `__` that Blocksy uses internally. The order of elements that are not open cannot change within a cell either.
- A newly placed element must be one registered by Blocksy on this site (extensions that are not active cannot be placed).

### Value rules

- The content of text or HTML elements (`header_text` of `text`, `copyright_text` of `copyright`) goes through the unsafe HTML rules: no `<script>`, event attributes (`onerror`…), `javascript:` URLs and so on. Ones that already existed only produce a warning.
- `menu` of menu elements: only `blocksy_location` (follow the menu location) or a menu that exists on the site (ID or slug).
- Colors: `#hex`, `rgb()`／`rgba()`／`hsl()`, palette variables `var(--theme-palette-color-N)`, `transparent`. On pages prefer palette variables; do not hard-code color values.
- URLs (key names ending in url, link or href): `http(s)://`, paths on this site, `#`, `mailto:`, `tel:`, with an additional dangerous URL check. Images (`attachment_id`) must be images that exist on the site.
- Other strings only accept characters used in CSS values.
- After passing the allowlist, values must also pass Blocksy's own checks; values changed by Blocksy are listed in `warnings`.
- If anything is invalid the whole batch is rejected; the error message states which key, which path and what is wrong, and nothing in the draft is saved.

## Example: change the header button text and add the socials element

1. `blocksy-settings-get`, `{"section": "header"}`: see which version `current_section` uses and which cell `button` is in.
2. `blocksy-settings-get`, `{"keys": ["header_placements"]}`: get the full original value and `revision`.
3. Edit within the original value:
   - Button text: in `sections[version].items`, find the entry whose `id` is `button` and change `values.header_button_text` (if there is no such entry, add `{"id": "button", "values": {"header_button_text": "Book now"}}`).
   - Add the socials element: in `middle-row` of `sections[version].desktop`, in the `end` cell of `placements`, append `"socials"` to the end of the `items` list.
4. `blocksy-changeset-draft`:

```json
{
  "based_on_revision": "<revision from step 2>",
  "settings": { "header_placements": { "...": "the full value edited in step 3" } }
}
```

5. Ask the user to open `preview_url` (the Customizer in the admin) and look; after confirmation run `blocksy-changeset-publish` (when the grant is set to need approval, resend after approval).

## Example: change the footer copyright text

1. `blocksy-settings-get`, `{"keys": ["footer_placements"]}`.
2. The footer's `items` is an object (`{"copyright": {"id": "copyright", "values": {…}}}`); change `values.copyright_text`, e.g. `<p>© 2026 ys-acme</p>`. The copyright element is shown only when it is in the `columns` of some cell in `rows`.
3. Draft → preview → publish after confirmation, as above.

## Example: change the color palette

1. `blocksy-settings-get`, `{"keys": ["colorPalette"]}`.
2. Change only the color you need, e.g. change `color1.color` to `#1e6fd9`, and send the others back with their original values:

```json
{
  "based_on_revision": "<revision>",
  "settings": { "colorPalette": { "color1": { "color": "#1e6fd9" }, "color2": { "color": "#7f715c" } } }
}
```

The palette affects every place on the site that uses `var(--theme-palette-color-N)`, so ask the user to look at several pages when previewing.

## Widgets

- `widgets-list` lists each widget area (including the inactive area `wp_inactive_widgets`); `sidebar` looks at one area only, `widget_ids` reads only the given widgets. Block widgets (`block-<number>`) include the full `content`; legacy widgets include only the title and setting keys, and in this version can only be moved or deleted.
- `ops` in `widgets-changeset-draft` run in order:
  - `add`: add a block widget at `position` in `sidebar` (at the end if omitted); `content` is block markup;
  - `update`: change the `content` of the block widget `widget_id`;
  - `move`: move `widget_id` to `position` in `sidebar`;
  - `delete`: take it out of the widget area (it is moved to the inactive area, its settings remain, and it can be moved back).
- Block content goes through the same checks as `block-update` (unsafe HTML, attribute types, attributes a module block has not declared, className with a module's reserved prefix), and stricter: only block markup is accepted, with no text outside blocks; new or changed blocks cannot use unregistered blocks, undeclared attributes (core blocks included) or inline styles (the `style` attribute, `<style>`, a block's `style` setting). To change colors or spacing, use the palette or the theme settings.
- Publishing, viewing, discarding and restoring are shared with theme settings: `blocksy-changeset-publish`, `blocksy-changeset-get`, `blocksy-changeset-discard`, `blocksy-restore`.
- `rest-request` cannot write to `/wp/v2/widgets` or `/wp/v2/sidebars` (reading is fine): always use the widget tools above.

Example: add a paragraph of text at the end of `sidebar-1`.

```json
{
  "based_on_revision": "<revision from widgets-list>",
  "ops": [
    { "op": "add", "sidebar": "sidebar-1", "content": "<!-- wp:paragraph --><p>ys-acme opening hours: Monday to Friday 9:00–18:00</p><!-- /wp:paragraph -->" }
  ]
}
```

## Layout settings for a single post

`blocksy-post-options-update` only changes these keys: `page_structure_type`, `content_style_source`, `content_style`, `vertical_spacing_source`, `content_area_spacing`, `has_hero_section`, `disable_featured_image`, `disable_share_box`, `disable_post_tags`, `disable_author_box`, `disable_posts_navigation`, `disable_related_posts`, `disable_header`, `disable_footer`. `based_on_revision` takes the `revision` from `blocksy-post-options-get`. It takes effect directly and has no snapshot; the returned `previous` holds the values before the change, so to change back send them again (`null` removes the key and returns to the site-wide setting).

## Reading: header menus and dropdowns

- `header.sections[]` are the header versions (`current_section` is the one in use), and `rows.desktop`／`rows.mobile` show which elements are placed in each zone (start, middle, end…) of each row (top-row, middle-row, bottom-row, offcanvas).
- Menu elements (`menu`, `menu-secondary`, `menu-tertiary`, `mobile-menu`) include:
  - `menu`: whether it is bound to a menu location (`binding: location`, e.g. `menu_1`) or a specific menu; the menu name, number of items, number of top-level items, number of items with submenus, and **number of levels** (`depth`, 1 = no submenu);
  - `dropdown`: the dropdown width `dropdownMenuWidth` (default 200), item style, animation, top offset, item spacing, interaction (hover／click), menu style and so on; `source: default` means it was never saved and Blocksy's default value is used.
- Each element has `placed`: `false` means settings were saved but the element is not currently placed in a row (not shown on the front end), so ignore it when judging the layout. `values_saved: false` means it is placed but its settings were never changed (all default values).
- **When judging how a dropdown menu aligns or flips, look at the dropdown width and the number of menu levels.** The more levels and the greater the width, the more easily submenus near the right edge of the screen go outside the viewport and flip to the left; with only one dropdown level it usually does not flip.

## Reading: colors, widths, content style

- `colors.palette`: the palette (color1…colorN). On pages refer to it with `var(--theme-palette-color-N)`; do not hard-code color values.
- `layout`: `maxSiteWidth` (maximum container width, default 1290), `narrowContainerWidth` (narrow version, default 750), `wideOffset` (wide offset, default 130), `contentAreaSpacing` (top and bottom spacing of the content area).
- `content.pages`: for each page type (`single_blog_post` = posts, `single_page` = pages, `{type}_single`, `blog`, `categories`…):
  `content_style` (`boxed` = content sits in a card box, `wide` = no box; may differ per device), `structure` (sidebar and width), `content_area_spacing` (none／top／bottom／both).
- When a single post has its own settings (`options` in `blocksy-post-options-get`), the single post's settings win.

## When the output is too large

The whole output is limited to about 60 KB, and sections beyond that are replaced with a `truncated` notice; use `section` to read just one section, or `keys` to specify keys. Settings that can be changed through a draft (`header_placements`, `footer_placements` and so on) return the full original value when read with `keys` (limit 256 KB); any other single original value over 16 KB is truncated. Secret fields are masked.

## Common errors

| Error code | Cause | What to do |
|---|---|---|
| `ys_mcp_revision_stale` | The settings were changed after you read them (or keys in the draft were changed on the site) | Read again (`blocksy-settings-get` or `widgets-list`) and redo the work from the new values; if the draft is out of date, discard and rebuild it |
| `ys_mcp_blocksy_not_allowed` | The setting or element is not on the allowlist | Use a setting on the allowlist; for anything outside it, ask the user to change it in "Appearance → Customize" |
| `ys_mcp_blocksy_invalid_value` | Invalid value (color, menu, URL, structure) | Fix it at the path given in the error message |
| `ys_mcp_unsafe_html` | Text or HTML content has unsafe HTML | Remove scripts, event attributes and dangerous URLs |
| `ys_mcp_widget_block_rules` | Widget content breaks the widget rules (text outside blocks, unregistered blocks, undeclared attributes, inline styles) | Use only block markup and attributes declared by registered blocks |
| `ys_mcp_block_attrs_invalid` | Wrong block attribute type, attributes a module block has not declared, className with a module's reserved prefix | Fix it as the error message says |
| `ys_mcp_changeset_closed` | The draft has already been published or discarded, or is being published (`pending`) | Check the status with `blocksy-changeset-get`; `pending` means publishing is in progress or was interrupted, so wait for it to finish or be discarded automatically after 7 days, and create a new draft |
| `ys_mcp_publish_mismatch` | What was actually published differs from what was meant to be published, and the snapshot from before publishing was switched back automatically | Read again, rebuild the draft and publish again; the snapshot number is in `details` |
| `ys_mcp_publish_failed` | An error midway through publishing | Look at the message: if the site did not change, the draft has been put back to `draft` and can be published again; if it did change, restore with the snapshot number in the message |
| `ys_mcp_restore_needs_full` | The snapshot did not record the state after publishing, so it is impossible to tell which keys that publish changed | Resend with `full: true` only when you are sure you want to switch everything back |
| `ys_mcp_customizer_unavailable` | The Customizer in this request is previewing a draft (the URL has `customize_changeset_uuid`) | Remove those URL parameters and call again |
| "Approval request #N" | Restoring always needs site administrator approval; publishing needs it only when the grant is set to need approval | Ask the user to approve (for a restore, ask them to pass it on to a site administrator); after approval, resend with the same parameters plus `_ys_approval_id` |

When someone presses "Publish" or saves in the Customizer, the server always returns `ys_mcp_pending_draft` for YS MCP's drafts (this is for the person operating the Customizer; MCP tools do not receive it).
