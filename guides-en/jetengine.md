# YS MCP: JetEngine tool pack

These tools are available only when JetEngine is installed and active on the site. They read and write JetEngine **data**: items of content types (CCT), values of options pages, connections of Relations, and meta box fields on posts, terms and users (through the field-layer tools). Query Builder queries and Listing documents can only be listed for viewing.

Changing structure is **not provided**: creating or editing the configuration of post types, taxonomies, meta boxes, content types, options pages, relations and queries must be done by the user in the JetEngine admin.

## Tools

| Tool | Risk | Approval | Purpose |
|------|------|------|------|
| `ys-mcp__jetengine-cct-list` | Read-only | No | Which content types exist, with field definitions (type, required, write format, whether writable) |
| `ys-mcp__jetengine-cct-items-list` | Read-only | No | Read a content type's items (pagination, search, specific IDs); each item comes with a `hash` |
| `ys-mcp__jetengine-cct-item-save` | Write | Requires approval by default; always requires administrator approval when clearing a field that had a value or when a repeater ends up with fewer items | Add or edit one content type item |
| `ys-mcp__jetengine-cct-item-delete` | Destructive | Always requires administrator approval | Delete one content type item (cannot be undone) |
| `ys-mcp__jetengine-options-pages-list` | Read-only | No | Which options pages exist, with field definitions |
| `ys-mcp__jetengine-options-get` | Read-only | No | Read an options page's current values and `hash` |
| `ys-mcp__jetengine-options-update` | Write | Requires approval by default; always requires administrator approval when clearing values or when a repeater ends up with fewer items | Change an options page's values |
| `ys-mcp__jetengine-relations-list` | Read-only | No | Which relations exist (ID, name, parent and child object types, one-to-one / one-to-many / many-to-many, number of connections) |
| `ys-mcp__jetengine-relation-get` | Read-only | No | An object's children (or parents) in a relation, with a `hash` |
| `ys-mcp__jetengine-relation-update` | Write | Requires approval by default; always requires administrator approval when connections are removed or replaced | Add or remove connections of a relation |
| `ys-mcp__jetengine-queries-list` | Read-only | No | Query Builder queries (requires an administrator account) |
| `ys-mcp__jetengine-listings-list` | Read-only | No | Listing documents: ID, name, status, which editor they were made with (elementor, blocks, bricks, twig), data source |

- Content type tools follow JetEngine's content type permissions (the capability in its settings), and options pages follow the options page's capability; relations and listings require being able to edit posts (`edit_posts`).
- The first call to a write tool returns an approval request number (`approval_required`). Ask the user to approve it in the admin, then call again with **exactly the same parameters** plus `_ys_approval_id`. If the parameters change, a new request must be created.
- The preview before writing lists every change ("before → after", added, removed); you can show it to the user before sending.

## Meta box fields (posts, terms, users)

Fields that come with JetEngine post types and taxonomies, and meta boxes created on the Meta Boxes page, are all read and written with the field-layer tools (`fields-schema`, `fields-get`, `fields-update`; the field's `provider` is `jetengine`; when a name clashes with another source, prefix it with `jet:`).

- Which fields apply to an object: determined by the post types (`allowed_post_type`), taxonomies (`allowed_tax`) or users the meta box applies to, and then by the meta box's visibility conditions:
  - "Include posts" and "Exclude posts" check the object ID; for a new object (ID 0), meta boxes with "Include posts" do not apply.
  - The "User roles" condition: when editing a user, the edited user is checked; otherwise the bound account's role is checked (same as in the admin, so a different account may see different fields).
  - "Post has terms" checks the post's current terms; for a new object it is treated as met for now. So **set the terms first, then write the fields of this kind of meta box**.
- The format you read is the format writes accept; you can send back what you read as is:
  - Switcher `true`/`false`; checkbox takes an array of the selected keys; select takes the key (an array for multiple); radio takes the key.
  - Date `YYYY-MM-DD`, datetime `YYYY-MM-DDTHH:MM`, time `HH:MM`. For date fields set to save as a timestamp, JetEngine converts to a timestamp using the site's timezone; reading and writing still use date strings.
  - Images take an attachment ID; fields stored as a URL or `{id, url}` are read as `{id, url}` and can be sent back as is. Galleries take an array of attachment IDs. For a new image, upload it first with `media-sideload` or `media-upload` to get the ID. The attachment must be an image.
  - Posts fields take a post ID (an array for multiple).
  - Repeaters take an array of objects and are **replaced as a whole**; the array order is the stored order.
  - `null` or an empty string = clear (JetEngine stores an empty string; checkbox is stored with nothing selected).
- Plain text fields go through JetEngine's `wp_kses_post` filter, and `&` is stored as `&amp;` (it looks the same on the front end); the preview reminds you. wysiwyg automatically adds paragraph tags.
- Read-only cases (`writable: false`, reason in `readonly_reason`): repeaters set to store sub-fields separately, fields JetEngine stores in its own way (e.g. advanced date), fields whose name looks like a password or key (including repeater sub-fields), and unsupported field types such as maps. Ask the user to change them in the admin.
- Writing with the field tools does not trigger the side effects of saving in the admin (e.g. the maps module converting an address into coordinates); for fields that rely on such features, ask the user to click update once in the admin.

## Content types (CCT)

1. Use `jetengine-cct-list` with `cct` to see the field definitions: which are required, each field's write format (`input`), and `writable`.
2. Add: `jetengine-cct-item-save` without `item_id`:
   ```json
   {
     "cct": "news",
     "status": "publish",
     "fields": { "title": "Title", "date": "2026-12-01", "link": "https://example.com/news/1", "img": 1205 }
   }
   ```
   Fields you do not give are stored as empty; `status` defaults to `publish`; use `draft` to keep it unpublished for now.
3. Edit: pass `item_id` and `expected_hash` (the `hash` of that item returned by `jetengine-cct-items-list`), and put only the fields to change in `fields`. When saving, JetEngine also runs the fields you did not send through its filters again (same as clicking save in the admin); treat the returned `item` as the final result.
4. Delete: `jetengine-cct-item-delete` with `cct`, `item_id` and `expected_hash`. Cannot be undone; for content types with a corresponding single post, that post is deleted too.

## Options pages

1. Call `jetengine-options-get` with `page` and note the `hash`. Repeater values are objects keyed by `item-0`, `item-1`…; `media` lists each image's position, attachment ID and URL.
2. `jetengine-options-update`:
   ```json
   {
     "page": "site-settings",
     "expected_hash": "<hash returned by options-get>",
     "values": {
       "slides": [
         { "image": 1201, "link": "https://example.com/sale" },
         { "image": 1188, "link": "/shop/" }
       ]
     }
   }
   ```
   Repeaters are replaced as a whole: if you send only one item, only that item remains. Fields not given in `values` are not touched.
3. When the option an options page stores to is protected by YS MCP's option protection (WordPress core, WooCommerce, settings starting with `ys_`), those fields are `writable: false`.

## Relations

1. Use `jetengine-relations-list` to see the relation ID, the parent and child object types (`posts::post_type`, `terms::taxonomy`, `mix::users`, `cct::content_type`) and the type (`one_to_one`, `one_to_many`, `many_to_many`).
2. `jetengine-relation-get`: `relation`, `object_id`, `side` (`children` = object_id is the parent, list its children; `parents` = object_id is the child, list its parents). Returns `items` and `hash`. For users only the ID is returned, not the name.
3. `jetengine-relation-update`:
   ```json
   {
     "relation": 12,
     "add": [ { "parent_id": 101, "child_id": 205 } ],
     "remove": [ { "parent_id": 101, "child_id": 198 } ],
     "expected_hash": "<hash returned by relation-get>",
     "hash_for": { "object_id": 101, "side": "children" }
   }
   ```
   - The objects on both sides must exist, be of the right type, and be editable by the bound account; if not, the response only says 「不能用」 (cannot be used).
   - The parent's existing child in a one-to-one relation, and the child's existing parent in a one-to-one or one-to-many relation, are **replaced** by the new connection (the old connection is removed). When a replacement would happen, you must pass `allow_replace: true`; otherwise `ys_mcp_jet_relation_replace` is returned, listing the connections that would be removed.
   - The relation meta of removed or replaced connections is deleted with them (cannot be undone). These tools do not read or write relation meta.
   - Adding a connection that already exists or removing one that never existed is not an error; the result lists them separately.
   - The result is read back after writing; if it differs from what was expected, this change is reverted and `ys_mcp_jet_relation_failed` is returned.

## Query Builder and Listings

- `jetengine-queries-list`: each query's ID, name, type and which pages use it; to change a query, go to the JetEngine admin.
- `jetengine-listings-list`: can be filtered with `builder`, `source` and `search`. The content of Listing documents made with Elementor can be read and written with the Elementor tool pack (post type `jet-engine`).

## Field flags and errors

| Flag | Meaning |
|---|---|
| `writable: false` | Cannot be written with the tools; see `blocked_reason`, `note` or `readonly_reason`. |
| `pii: true` | Personal data (email, phone, address, name…). Masked by default as `[ys-mcp-masked: N chars]`; the original value is returned only with `include_pii: true`, which requires a site administrator account and sends the original value to the AI service. Do not use it unless needed. |
| `secret: true` | The name looks like a password, key or token. Always masked when read, and cannot be written. |
| `readable: false` | A field the site has restricted with the filter `ys_mcp_jetengine_readable_fields`: not returned when reading, and cannot be written either. |

- Do not write masked values back.
- Plain text fields (text, textarea, option values) do not accept `<` and cannot be URLs such as `javascript:`. Put formatted content in a wysiwyg field: ordinary HTML is allowed, but newly added `script`, `iframe`, attributes starting with `on` and `javascript:` URLs are rejected; ones that were already there only trigger a warning. No field that stores strings (text, textarea, wysiwyg, repeater sub-fields, choices that allow custom values) accepts shortcodes that read data (`[jet_engine …]`, `[acf …]`…; returns `ys_mcp_data_shortcode`, rules in `core.md`): values of options pages and CCT are output as is by dynamic fields, and the front end would still run them. Ones that were already there and unchanged are accepted with a warning.
- `ys_mcp_jet_stale`: the data was changed after you read it. Read it again, confirm with the user, then resend with the new `hash`.
- `ys_mcp_jet_invalid_fields`: field values are wrong; the message says what is wrong field by field. Fix them as described and resend.
- `ys_mcp_jet_readback_mismatch`: the value read back after saving differs from what was expected (usually another plugin changed the data on save), and the value from before the write has been put back. Tell the user what the message says; do not keep resending.
