# YS MCP: custom fields (field layer)

Custom fields on posts, pages, custom post types, products and variations, terms, users and ACF PRO options pages are read and written with one set of tools:
`fields-schema` (which fields exist), `fields-get` (read values and the hash), `fields-update` (change). Tool names are always `ys-mcp__<tool>`.

Where fields come from (`provider`):

| Source | Which fields | Notes |
|------|----------|------|
| `meta` | Meta registered with `register_meta` and with `show_in_rest` on | Validated against the registered schema; per-key permissions follow WordPress (`auth_callback`). |
| `module:<slug>` | `fields` that a custom module declares in `ys_mcp_register` | A module can declare "input fields" and a calculation (compute); see "Module calculations" below. |
| `acf` | Fields in ACF field groups whose location rules match this object | Written by field key; for formats see "Value formats" below. |
| Others | Added by other tool packs (e.g. JetEngine) | See each tool pack's guide. |
| `site` | Meta that other plugins write themselves without registering it, opened by the site administrator in the admin under "MCP Settings → Custom fields" (1.6.0) | Read only or read and write, the `label` and the type are set by the administrator; see "Fields opened by the administrator" below. |

When the same meta key is claimed by several sources, it is listed only once: module declaration > ACF (and other plugins) > registered meta > opened by the administrator. When names are the same but stored in different places, the first listed keeps the original name and later ones get a prefix (`acf:`, `jet:`, `<module slug>:`, `site:`); **when writing, use the `name` returned by `fields-schema`**, prefix included.

## Objects

| `object_type` | `subtype` | `object_id` |
|---------------|-----------|-------------|
| `post` | Post type (`post`, `page`, `product`, `product_variation`, open custom post types); can be omitted when `object_id` is given | Post ID |
| `term` | Taxonomy (e.g. `category`, `product_cat`); can be omitted when `object_id` is given | Term ID |
| `user` | Leave empty | User ID |
| `option` | post_id of the ACF PRO options page (usually `options`) | Not needed |

- Transactional data (orders, refunds, coupons, subscriptions, YS CART's types) is not open. Restore posts in the trash with `post-restore` first.
- Options pages: first see which exist with `fields-schema` (`object_type=option`, without `subtype`) (requires ACF PRO; the bound account needs permission for that page).

## Workflow

1. `fields-schema`: see which fields this object has, with `type`, `options`, `schema`, `writable` (those that cannot be written include `readonly_reason`), `pii` and `secret`.
   **ACF is judged by location rules, so you must give `object_id`** (e.g. a field group that applies only to posts in a certain category cannot be seen without an ID).
2. `fields-get`: read the current values and get the `hash`. `names` can limit it to a few fields (the `hash` is still for the whole object).
3. `fields-update`: `values` takes `{ name: new value }`; **send only what you want to change**; `expected_hash` takes the `hash` from step 2.
   - Someone changed it after the read → `content_changed` (`ys_mcp_fields_content_changed`), and nothing was written: run `fields-get` again, confirm the current values, then change.
   - Everything is validated first; if one field fails, the whole batch is not written, and the errors are listed field by field in `data.errors` (`name`, `code`, `message`); fix them as the messages say and resend.
     ACF fields also go through ACF's own validation (the same as saving in the admin: required, field settings, validation rules added by the site); failures have the `code` `ys_mcp_fields_invalid`, with the message as written by ACF or the site.
   - If writing fails halfway (blocked by another plugin, database error), what was already written is restored and `ys_mcp_fields_write_failed` is returned.
   - On success it returns `before`, `after` (the values read back after writing) and a new `hash`; when what is read back differs from what was sent (rewritten by a plugin), `warnings` is included.

## Approval and risk

- **Objects that are already live always need approval**: published, private and scheduled posts (for variations, look at the parent product), existing terms and users, and options pages. Who can approve follows the site's approval rules (roles set to self-approval can approve it themselves; others are approved by a site administrator). For draft and pending posts, an automatic grant writes directly.
- **Clearing a field is a destructive operation**: changing a field that has a value to `null`, `""` or `[]`; list-type fields (repeater, flexible, gallery, multi-select, checkbox, multiple posts／terms／users, array-type meta) ending up with fewer items; in a `group` or in a repeater／flexible row, a sub-field you sent (nested ones included) going from having a value to empty, a sub-list getting shorter, or a flexible row changing its layout at the same position when the old row had values; in an object value that is replaced as a whole (ACF link, object-type meta, a module's json), leaving out a key that had a value (masked personal data sub-fields also count as having a value). The risk rises to destructive: whatever the grant setting is, it needs approval, and only a site administrator can approve it (drafts included).
- The approval request preview lists "before → after" for every field, with cleared rows in red, and lists changes to product prices separately; the before and after values of personal data and secret fields are masked in the approval request too.
- If the product's price, sale dates, weight or dimensions were changed after the read, the `hash` also differs (returns `content_changed`).
- Once an approval request is opened, follow the approval flow: wait for approval, then resend with the same parameters plus `_ys_approval_id`.

## Value formats

| `type` | What to give | Notes |
|--------|--------|------|
| `text`, `textarea`, `wysiwyg`, `email`, `url`, `color` | String | `wysiwyg` is checked by the "unsafe HTML" rules (see guide `core`). `url` must be `http(s)://`, start with `/`, or be `mailto:` or `tel:` (ACF URL fields follow ACF's rule and need `://`); `color` is `#RRGGBB` or `rgba(…)`. |
| `number` | Number | See `minimum` and `maximum` in `schema`. |
| `boolean` | `true`／`false` | |
| `select`, `radio` | One option value (a key of `options`, not the label) | |
| `multiselect`, `checkbox` | Array of option values | Replaces the whole set. |
| `date` | `YYYY-MM-DD` | The tool converts to and from the `Ymd` that ACF stores. |
| `datetime` | `YYYY-MM-DD HH:MM:SS` (site timezone) | Seconds can be omitted. |
| `time` | `HH:MM:SS` | Seconds can be omitted. |
| `image`, `file` | Media library attachment ID | `image` must be an image; upload it with the media tools first. It must be an attachment you can read (not one attached to someone else's private post). |
| `gallery` | Array of image attachment IDs | Replaces the whole set. |
| `post`, `posts` | Post ID／array of IDs | Must match the post types the field is limited to; cannot link to transactional data; must be ones you can read (not someone else's private posts or drafts). |
| `term`, `terms` | Term ID／array of IDs | Must be in the taxonomy the field specifies. When the description says 「也會改文章的分類」 (also changes the post's terms; ACF's save_terms), writing also switches the post's terms to this value; if the write fails, the terms are restored as well. |
| `user`, `users` | User ID／array of IDs | Must match the roles the field is limited to. |
| `group` | `{ sub-field name: value }` | **Only the sub-fields you send are written**; the others stay as they are. |
| `repeater` | Array of rows, each `{ sub-field name: value }` | **Rows are matched by position**: if you send fewer rows than before, the extra rows are deleted; in each row, **sub-fields you do not send keep the original value at the same position** (in newly added rows, unsent ones are empty), and to clear one send `null`; required sub-fields must be sent in every row. When deleting a row in the middle or reordering, send the complete sub-fields for every row (otherwise the values of the old row at the same position remain). To add a row, get all rows with `fields-get` first and then add to them. |
| `flexible` | Array of rows, each with `acf_fc_layout` (layout name, see `options`) | Matched by position like `repeater`; when the layout at a position is unchanged, unsent sub-fields keep their original values, and **for a row whose layout changes, the values of the old row are cleared**. |
| `json` | Follow `schema` (e.g. ACF's link `{ url, title?, target? }`, map `{ lat, lng, address?, zoom? }`) | Types that cannot be written yet are also marked `json` with `writable: false`; see `readonly_reason`. |

- `null` = clear (delete this field's value); required fields (`required: true`) cannot be cleared.
- **Secret fields are always masked** (e.g. ACF password fields, names that look like a key or token), with the value `[ys-mcp-masked: N chars]`. **Personal data fields** (phone, address, email, medical history, dietary restrictions, medication status…, `pii: true`; a product's allergen labels, dietary advice and medication reminders do not count) are also masked without `include_pii`; `include_pii` requires manage_options. A masked string cannot be written back (`ys_mcp_masked_value`): to change the field give the real new value, and if you are not changing it do not send it.
- Module fields on users (e.g. membership level) can be changed only when the bound account can edit other users (`edit_users`); changing your own is limited to fields the module opens, and the others are `writable: false`; see `readonly_reason`.
- **ACF bidirectional relationships** (post, term and user fields whose description says 「ACF 雙向關聯」, ACF bidirectional): when writing, ACF also changes the reverse field on the other object, so **you must be able to edit every object being added or removed this time** (for posts, able to edit that post; for users, able to edit that user; for terms, able to both assign and edit), otherwise `ys_mcp_fields_invalid` is returned. The other object's reverse field is restored together with it. When there is a bidirectional relationship inside a group, repeater or flexible field, the whole field is read-only (edit it in the admin).
- ACF fields such as clone, icon picker and message are read-only or not listed. Internal meta of WordPress, WooCommerce, Rank Math, Elementor and YS MCP itself (`_wp_*`, `_price`, `_sku`, `rank_math_*`, `_elementor_*`…) cannot be changed with the field tools: use the woocommerce tools for prices and the rankmath tools for SEO.

## Fields opened by the administrator

For fields whose source is `site`, `name` is the meta key and `label` is the name chosen by the administrator.

- Give values as in "Value formats" above; when saved they are converted to the way the site originally stores them: yes/no values follow the original form such as `yes`／`no` or `1`／`0`, and dates follow the original format (e.g. `20261231`).
- When `writable: false`, see `readonly_reason`: the administrator opened it for reading only, or the existing value is an array, a packed block of data, or several entries for the same field. Fields that store code (CSS, JavaScript, PHP) are only ever opened for reading.
- When this field is text across the whole site and only the item you want to change stores an array, that item is read-only too.
- You cannot write arrays, JSON, serialized data or keys; `ys_mcp_fields_invalid` is returned.
- Fields on users can be read and changed only when the bound account can edit other users (`edit_users`), even when looking at your own; without this capability `fields-schema` does not list them.
- For fields starting with `_`, when the plugin that writes them specifies who can change them, that rule applies; without sufficient permission they are listed as `writable: false`.
- Phone numbers and emails inside arrays and JSON are masked even without a key name; pass `include_pii` to see the original values.
- When you cannot find the field you need, ask the site administrator to open it in "MCP Settings → Custom fields"; you cannot open it yourself. Passwords, keys, login verification and payment data, a product variation's `attribute_*`, and fields used internally by WordPress, WooCommerce, Rank Math and Elementor cannot be opened.

## Module calculations

A field group declared by a module can have:

- **Input fields** (`storage.kind` is `input`): used only for the calculation and not stored, so `fields-get` has no value. Example: give the original price in USD, and the module calculates the selling price in TWD.
- **Calculated fields** (`writable: false`, with `readonly_reason` saying 「由模組的計算產生」, produced by the module's calculation): cannot be written directly; change other fields or inputs in the same group and the module recalculates.
- **compute**: sending any field or input in a group recalculates the whole group (the description notes 「送這組任何欄位都會重算」, sending any field in this group triggers a recalculation). Calculated values override values you send under the same name; when the module refuses, `ys_mcp_fields_compute` is returned with the reason written by the module. In a WooCommerce batch import, when the price given in the row differs from the calculated one, `on_price_conflict` decides which to follow (see `woocommerce-import`).
- **props**: a module can also change a WooCommerce product's `regular_price`, `sale_price`, `date_on_sale_from`, `date_on_sale_to`, `weight`, `length`, `width` and `height` along the way. The preview lists the product's regular_price as "before → after"; the product is changed only after the fields are written, and if the product cannot be saved the fields are restored too (`ys_mcp_fields_props_failed`). props can only be used on products and variations.

## New objects

`fields-update` needs an object that already exists. For a new post, create it first with `post-create` (or the product tools), then write the fields using the new ID; when a product's price is calculated by a module, likewise create the product first and then write the fields.

## How this divides with other tools

- `post-meta-get`／`post-meta-update` still work (registered meta only); for ACF, module-declared and administrator-opened fields use the tools in this guide.
- For types with a content model (`content-models-list`), write with the content model tools (`content-get`, `content-update`); the field layer does not replace them.
- For Rank Math SEO fields, Elementor data, and WooCommerce prices and stock, use their own tool packs.
