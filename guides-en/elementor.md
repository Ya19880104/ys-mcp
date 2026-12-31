# YS MCP: Elementor tool pack

## First decide which set of tools to use

When the site has Elementor 4.4 or later with its MCP turned on, the tool list contains two sets:

- **V3 pages** (legacy Section/Column, or containers with regular widgets): use the `ys-mcp__elementor-*` tools in this guide.
- **V4 pages** (atomic elements, element types starting with `e-`, e.g. `e-heading`, `e-flexbox`): use Elementor's official `elementor__*` tools (see "Elementor official tools" below).
- **Do not mix the two sets on the same page.** First use `ys-mcp__elementor-page-read` (or the official `elementor__get-page-structure`) to check the element types, then decide.
## Order of work

1. `ys-mcp__elementor-kit-get`: see which global colors and fonts this site has (the Kit).
2. `ys-mcp__elementor-page-read`: read the summary of the page's element tree and note `lock.expected_hash` and `lock.expected_modified`.
3. When you need details: `ys-mcp__elementor-element-get` (full settings of one element), `ys-mcp__elementor-widget-schema` (which controls a widget has), `ys-mcp__elementor-widgets-list` (which widgets are available).
4. Write: every write tool needs `post_id`, `expected_hash` and `expected_modified`. A successful write returns a new `hash` and `modified_gmt`; **use the new values for the next write**.

If `page-read` returns `is_elementor:false`, the page is not edited with Elementor: do not convert it on your own; let the user decide.

## Tool overview

| Tool | Purpose | Risk |
|------|------|------|
| `ys-mcp__elementor-page-read` | Element tree summary and lock values | Read |
| `ys-mcp__elementor-element-get` | Full settings of one element | Read |
| `ys-mcp__elementor-widgets-list` | Available widgets and layout elements | Read |
| `ys-mcp__elementor-widget-schema` | A widget's controls | Read |
| `ys-mcp__elementor-kit-get` | Global colors and fonts | Read |
| `ys-mcp__elementor-dynamic-tags-list` | Dynamic tags you can bind, their settings and selectable fields | Read |
| `ys-mcp__elementor-element-set-content` | Change text, links, images, options; bind or remove dynamic tags | Write |
| `ys-mcp__elementor-element-set-style` | Change colors, fonts (Kit only), spacing | Write |
| `ys-mcp__elementor-element-insert` | Insert a new element | Write |
| `ys-mcp__elementor-element-move` | Move an element within the same page | Write |
| `ys-mcp__elementor-element-duplicate` | Duplicate an element | Write |
| `ys-mcp__elementor-element-delete` | Delete an element | Requires approval |
| `ys-mcp__elementor-page-write` | Replace the whole page | Requires approval |

A revision is saved automatically before every write (returned as `revision_before`); the user can restore it from this page's "Revisions" in the admin.

## Style principles

- **Always use Kit ids for colors and fonts**; do not hard-code color values or font names. That way the page follows when the user changes the global colors.
- `element-set-style`:
  - `colors`: `{ "title_color": "primary" }`. Color control names differ by widget (`title_color`, `text_color`, `button_text_color`…). Look them up with `widget-schema` plus `tab=style`; only those with `kit_global` true can use Kit colors.
  - `typography`: `{ "typography": "secondary" }`. The key is the typography group prefix (the group name in `widget-schema` without `_typography`). Applying a Kit font also removes the hard-coded font settings that group had.
  - `spacing`: `{ "_padding": { "unit": "px", "top": "20", "right": "20", "bottom": "20", "left": "20", "isLinked": true } }`. The unit can only be px, em, rem, %, vw or vh.
  - `device`: `tablet` or `mobile` changes the control for that device (`_tablet` or `_mobile` is appended automatically); Kit fonts are not per device.
- Hard-coded colors and fonts are rejected by default (`literal_color_rejected`, `literal_font_rejected`). When a new color or font is needed, ask the user to add it in Elementor under "Site Settings → Global Colors / Global Fonts", then get the id with `kit-get`. When the administrator allows hard-coded colors (`allow_literal`), only numeric forms are accepted: `#hex`, `rgb()`, `rgba()`, `hsl()`, `hsla()`.
- When writing new elements with `element-insert` or `page-write`, colors and fonts must also be Kit references: put `"title_color": "globals/colors?id=primary"` and `"typography_typography": "globals/typography?id=secondary"` in `settings.__globals__`.
- Elementor 4 atomic widgets (`is_atomic: true` in `widgets-list`) store their styles in styles/classes; this tool pack does not change their styles.

## When to use which tool

- Change text, swap a link or image: `element-set-content`. Send only the controls you want to change in `settings` (only controls found on the content tab of `widget-schema` are accepted).
- Change colors, fonts, spacing: `element-set-style`.
- Add a section: `element-insert`.
- Use `page-write` only to redo the whole page (requires approval). A new tree with less than half of the original elements is rejected; add `allow_shrink=true` only after the user confirms they really want to remove that much.
- Text, links or images that should follow post fields, ACF or JetEngine fields: use dynamic tags, see the guide `elementor-dynamic` (the `dynamic` parameter of `element-set-content`; do not write `__dynamic__` yourself).

## Element structure

- An element: `{ "elType": "widget", "widgetType": "heading", "settings": { … }, "elements": [] }`.
- Layout elements: `container` (new style) can hold widgets or containers; the legacy style is `section > column > widget`. **Do not mix them on the same page**; follow the page's existing structure.
- Widgets cannot be at the top level; they must be inside a container (or column).
- `element-insert` ids are always regenerated by the server; `page-write` can keep elements by reusing their existing ids, and the server fills in any that are missing.
- Nesting is limited to 64 levels; `element-insert` and `element-duplicate` handle at most 200 elements at a time.

## Images and links

- Image controls take a Media Library attachment `{ "id": attachment ID }`; the server fills in the URL. Find the attachment first with the core `media-list`; external URLs are not accepted.
- Links only accept `http(s)`, `mailto:`, `tel:`, site paths and `#anchor`, in the format `{ "url": "…", "is_external": false, "nofollow": false }`.

## Common responses and what to do

An error response is an explanatory text (the reason and the next step); when element validation fails, the `[code]` at the start of each line shows which element has which problem. Common ones:

| Response says | Meaning | What to do |
|--------|------|--------|
| 「這頁在你讀取之後被改過了」 (this page was changed after you read it) | The hash or modified time differs | Run `page-read` again and make the change on the latest version |
| 「正在編輯器開著這頁」 (someone has this page open in the editor) / 「有還沒存的變更」 (there are unsaved changes) | Someone is editing in the Elementor editor | Ask the user to save or leave the editor first, then `page-read` again |
| 「這頁不是用 Elementor 編輯的」 (this page is not edited with Elementor) | Not an Elementor page | Do not convert it; let the user decide |
| 「不收寫死的色碼」 (hard-coded colors are not accepted), `[literal_color_rejected]`, `[literal_font_rejected]` | A color or font was hard-coded | Use a Kit id instead; if none fits, ask the user to add one in "Site Settings" |
| 「Kit 沒有顏色／字型…」 (the Kit has no such color/font…) | The id does not exist | Use an id returned by `kit-get` |
| 「不是這個元素…的控制項」 (not a control of this element…) | This control cannot be changed | Look it up with `widget-schema` (content tab for content, style for styles) |
| `[widget_at_root]`, `[bad_parent]` | The element is in the wrong place | Adjust the parent as described in "Element structure" |
| `[unsafe_html]`, `[forbidden_setting]` | Contains script, style or event attributes, or custom CSS or custom attributes | Remove them; these are not allowed |
| `[masked_value]` | A masked string you read was written back | Do not send that field (fields you do not send are not changed) |
| `[ys_mcp_data_shortcode]` | The settings contain a shortcode that reads data (`[jet_engine]`, `[acf]`…); one that was already on the page also counts as new when moved to another element or setting | Remove it; use dynamic tags to display fields. One that was already there and stays in its original element and setting is still accepted (`element-duplicate` accepts copying it whole, with a warning) |
| `[dynamic_tag_rejected]` | A new `__dynamic__` string was written directly | Use `dynamic` instead (the `element-set-content` parameter, or the `dynamic` key on the element object for insert/page-write); an existing `__dynamic__` sent back unchanged is kept |
| Errors starting with `dynamic_*` | The dynamic tag failed validation (tag not allowed, control not supported, field does not exist…) | See the error table in the guide `elementor-dynamic` |
| Errors starting with `datasource_*` | In widgets that fetch data themselves, such as JetEngine Dynamic Field/Image/Link and Listing Grid, the data source settings failed validation (source, callback, macro or query not allowed, field does not exist…) | See "Widgets that fetch data themselves" in the guide `elementor-dynamic`; existing settings sent back unchanged are kept |
| 「新的樹只有…少了一半以上」 (the new tree only has…, more than half is missing) | Replacing the whole page would delete more than half of the elements | Add `allow_shrink=true` only after confirming with the user |
| 「已還原」 (restored) | The read-back after saving did not match, so it was restored automatically | Run `page-read` again to confirm; if needed, ask the user to handle it in the editor |
| 「這頁有比正式版新的待發布內容」 (this page has unpublished changes newer than the published version) | The official tools or the editor left changes that are not published yet; changing the published version now would be overwritten by a later publish | To keep them, publish with `elementor__publish-document` (requires approval); otherwise ask the user to discard the unpublished changes in the Elementor editor; then `page-read` again |
| 「這份待發布內容是 某某（使用者 #N）留下的」 (these unpublished changes were left by so-and-so (user #N)) | Unpublished changes left by someone else: `publish-document` only publishes the bound account's own changes, and the bound account cannot discard them either | Ask the user to contact that person and have them open this page in the Elementor editor to publish or discard; then `page-read` again |
| "Approval request #N was sent" | Deleting and replacing the whole page require approval | Ask the user to approve it in the admin under "Connect AI Assistant → My approval requests" (for accounts where only an administrator can approve, a site administrator approves it under "MCP Console → Approval requests"), then call again with exactly the same parameters plus `_ys_approval_id` |

## Elementor official tools (V4 pages)

From Elementor 4.4, when its MCP is turned on, the official abilities appear in the tool list as `elementor__<name>` (the "Elementor official abilities" group on the authorization page, separate from "YS MCP: Elementor"). When called through YS MCP they are still subject to per-tool grants, approval and the audit log.

- **Read the resources first**: `elementor__list-resources` lists the resources; then read them with `elementor__read-resource` and `uri`. Before starting work, reading these 7 is recommended: `elementor://global-classes` (global classes), `elementor://global-variables` (global variables), `elementor://interactions/schema`, `elementor://dynamic-tags`, `elementor://variables/tools/manage-global-variable-guide`, `elementor://style/best-practices`, `elementor://wordpress/best-practices`. These are read-only and need no approval.
- **Read the structure**: `elementor__get-page-structure` (`post_id`), `elementor__list-widget-schemas`, `elementor__get-widget-schemas`.
- **Change the page**: `elementor__build-composition` (add a piece of structure), `elementor__manage-elements` (update/move/duplicate/delete).
- **Published pages must be published again after changes**: when the official tools change a published (or private) page, the changes are first stored as unpublished changes and the front end still shows the old version; publish them with `elementor__publish-document`. Publishing always requires approval by a site administrator (under "MCP Console → Approval requests"; people who are not site administrators cannot approve it under "My approval requests"). While unpublished changes exist, the YS `ys-mcp__elementor-*` write tools refuse this page.
- **Preview**: links created by `elementor__create-preview-link` can be viewed without logging in and expire after 5 minutes; just give them to the user to look at, and do not post them anywhere public. This tool always requires approval by a site administrator.

When approval is required (when called through YS MCP):

| Situation | Handling |
|------|------|
| `operations` of `manage-elements` contains `delete` | Destructive; always requires approval, and only a site administrator can approve (people who are not site administrators cannot approve it under "My approval requests") |
| `build-composition` with `mode: replace_children` | Destructive (it first deletes the existing elements under parent_id); only a site administrator can approve |
| A write tool (e.g. `update-page-settings`, `manage-elements`, `build-composition`, `manage-revisions`, `manage-component`) targets a post that is a site-wide part (headers, footers, single and archive templates, popups and the Kit in the template library; components, floating buttons; for a revision, its parent post is checked) | Destructive; only a site administrator can approve |
| `publish-document`, `manage-revisions`, `manage-classes`, `manage-global-variable`, `manage-default-styles`, `manage-component`, `manage-experiments`, `clear-cache`, `upload-media`, `request-media-upload`, `enable-agent-ready`, `create-preview-link`, `get-system-info`, `reorder-classes`, `manage-site-parts`, `manage-form-submissions` | Always requires approval, and only a site administrator can approve. Elementor marks `manage-site-parts` (changes site-wide parts such as headers and footers) and `manage-form-submissions` (moves form submissions to the trash and overwrites field values) as read-only; YS MCP treats them as destructive, based on their descriptions |
| Ordinary `manage-elements` update/move/duplicate, `build-composition` with `append` | Follows the grant settings (runs directly if set to automatic) |

- Parameters such as post IDs (`post_id`, `component_id`, `revision_id`, `operations[].post_id`…) must always be positive integers (e.g. `12` or `"12"`). `"12.0"`, `" 12"`, `"+12"`, `1.2e1`, `0` and negative numbers all return `invalid_input` and no approval request is created: Elementor would convert them to a different number, and YS MCP cannot tell which post is to be changed.
- Writes with `post_id`: if the bound account cannot edit that post (or it does not exist), the call is rejected directly and no approval request is created.
- `publish-document` returns `elementor_stale_autosave`: the bound account's unpublished changes are older than the published version (the published version was changed again afterwards). Publishing would overwrite the newer changes, so it was not executed and no approval request was created (the same check runs again when you resend after approval). Ask the user to open this page in the Elementor editor, confirm which version to keep, and publish or discard it themselves; do not resend.
- When the response says only a site administrator can approve ("Only a site administrator can approve"), ask the user to have a site administrator approve it under "MCP Console → Approval requests"; people who are not site administrators cannot approve this kind of request under "My approval requests".
- When a tool returns `status: error` (nothing in the batch was applied), YS MCP returns an error; do not treat it as success. `partial_error` means partial success; check the returned results to see what was not applied.
- When the site has turned on YS MCP's "Single entry mode", Elementor's `/elementor/mcp`, `mcp-proxy` and `mcp-media-upload` endpoints and `/wp-abilities/…/run` are all disabled, and these tools can only be used through YS MCP. The upload URL given by `request-media-upload` therefore cannot be used either; for images use `upload-media` with `source_url`, or YS MCP's media tools.

## Do not

- Change the Kit (global colors, fonts, content width): this tool pack does not offer it; ask the user to change it in Elementor's "Site Settings".
- Write custom CSS (`custom_css`) or custom attributes, or put `<script>`/`<style>` in an HTML widget.
- Move elements across pages: first `element-insert` on the target page, then delete the one on the original page after confirming.
- When a translation plugin is active, changing the original text makes existing translations no longer match; remind the user before changing it.
