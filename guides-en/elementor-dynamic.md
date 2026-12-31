# YS MCP: Elementor dynamic tags (post fields, ACF, JetEngine)

Dynamic tags make a widget's text, links and images follow the data, for example a heading that shows "this post's title", a price that shows an ACF field, or a button that links to the post URL.
Tags are provided by plugins such as Elementor Pro and JetEngine; if none is installed on the site, `elementor-dynamic-tags-list` is empty.

**Do not write `settings.__dynamic__` yourself** (that is the raw string Elementor stores; writing it directly is rejected with `[dynamic_tag_rejected]`).
Send the structured `dynamic` instead; the server validates the tag, settings and fields, then builds the string and writes it.

## Order of work

1. `ys-mcp__elementor-dynamic-tags-list`: see which tags can be bound on this site (`items`), and which tags are not allowed and why (`denied`).
2. `ys-mcp__elementor-dynamic-tags-list` with `tag` (e.g. `acf-text`): see which settings and options the tag has and which fields can be selected (`choices`).
3. `ys-mcp__elementor-widget-schema`: see which of the widget's controls can be bound (only those with `dynamic`); `dynamic` lists the tag categories it accepts.
   The tag's `categories` must overlap with the control's `dynamic`, e.g. heading text accepts `text`, links accept `url`, images accept `image`.
4. Write with `ys-mcp__elementor-element-set-content` and `dynamic` (`post_id`, `expected_hash` and `expected_modified` are required as usual).
5. To confirm, use `ys-mcp__elementor-element-get`: the returned `dynamic` is the parsed bindings `{ control: { tag, settings } }`.

## How to write it

```json
{
  "post_id": 123,
  "element_id": "a1b2c3d",
  "dynamic": {
    "title": { "tag": "post-title" },
    "link": { "tag": "post-url" }
  },
  "expected_hash": "…",
  "expected_modified": "…"
}
```

- The keys of `dynamic` are control names; the value is `{ "tag": tag name, "settings": { … } }`. Without `settings`, the tag's defaults are used.
- `null` removes the binding: `{ "title": null }`; the front end goes back to showing the control's original fixed value. Passing `null` for a control that is not bound returns `dynamic_not_set`.
- The same control cannot appear in both `settings` and `dynamic` (returns `dynamic_conflict`). If you change the fixed value while a tag is bound, the front end still shows the tag's value; the response reminds you.
- Resending the same binding changes nothing (the tag ID is reused).
- At most 20 bindings at a time.
- `element-insert`, `page-write`: put a `dynamic` key on the element object in the same format, e.g. `{ "elType": "widget", "widgetType": "heading", "settings": { "title": "Default heading" }, "dynamic": { "title": { "tag": "post-title" } } }`.
- With `page-write`, a `settings.__dynamic__` that already exists on the page is kept when sent back unchanged; always use the `dynamic` key for new ones.
- Elementor 4 atomic widgets (starting with `e-`) and fields inside repeaters are not supported.

## How to fill in fields

| Tag | Setting | What to give |
|------|------|------|
| ACF family (`acf-text`, `acf-image`, `acf-url`…, Elementor Pro) | `key` | `"field_key:field_name"`, e.g. `"field_6123abc:price"`; pick from `choices` in `dynamic-tags-list` with `tag`, which only lists field types this tag supports |
| `jet-post-custom-field` | `meta_field` | Field name from a JetEngine meta box, e.g. `"price"` |
| `jet-post-custom-image` | `img_field` | Name of a media field, or `"post_thumbnail"` (featured image) |
| `jet-post-custom-gallery` | `gallery_field` | Name of a gallery field |
| `jet-term-field`, `jet-term-image` | `meta_field` | The term's meta key |
| `post-custom-field` (Elementor Pro) | `key` | The post's meta key (the key must really exist on the site) |
| `jet-options-page`, `jet-options-image`, `jet-options-gallery` | `option_field` | A field on a JetEngine options page, `"options_page_slug::field_name"`; pick from `choices` |
| `jet-repeater-field-data` | `context`, `repeater_field`, `repeater_subfield` | `context` is `repeater_item` (the listing's current item, no `repeater_field` needed), `repeater_field` or `nth_repeater_item` (`repeater_field` is required, pick from `choices`; write nested ones as `outer.inner`); `repeater_subfield` is the sub-field name |

- The field must exist; otherwise `dynamic_field_not_found` is returned. A field of the wrong type (e.g. a text field for an image tag) returns `dynamic_setting_invalid`.
- Fields whose name looks like a password, key, token or personal data (email, phone, address…) are never allowed (returns `dynamic_field_denied`); ACF, JetEngine, meta keys and repeater sub-fields all follow the same standard.
- Meta keys you type in yourself (`key` of `post-custom-field`, `meta_field` of the term tags): private keys starting with an underscore are not allowed either.
- For JetEngine, only meta box fields and repeaters of post types and taxonomies are allowed; user meta box fields are personal data and are not allowed. ACF field groups whose location rules are users (user form, user role) are not allowed either.
- The repeater sub-field must really exist: when `repeater_field` is specified, it must be a sub-field of that repeater; for `repeater_item`, it must be a sub-field of some allowed repeater on the site (or `_index`, `_item_ID`).
- Options page fields (JetEngine options pages, ACF `options:`): the bound account must have the capability that options page requires (same as `jetengine-options-get`); otherwise `dynamic_field_denied` is returned and `choices` does not list them.
- Give other settings (`before`, `after`, `fallback`, date formats, select options) in the types shown by `dynamic-tags-list` (`before`/`after` are joined directly to the field's value: `before` cannot end with `[` or with `[` plus the beginning of a shortcode name, and `after` cannot start with a shortcode name, or the last few characters of one, followed by attributes, e.g. `ngine component=…]`; none of the three can start with a name plus attributes such as `jet_engine component=…` or `acf field=…`; the text is also checked as it looks after removing tags and backslashes and decoding entities, e.g. `<i></i>ngine component=…]`; returns `ys_mcp_data_shortcode`): select values must be in `options`, switches take `"yes"` or `""`, images take a Media Library attachment `{ "id": attachment ID }`, and links follow the usual link rules.
- Settings that pick a post through a search dropdown (e.g. `product_id` of the WooCommerce tags) are not supported; leave them out to use the current post or product.

## JetEngine listing templates

Each cell of a JetEngine Listing Grid is a listing template (post type `jet-engine`), which can be edited with this tool pack:

1. Find the Listing Grid widget (`jet-listing-grid`) on the page and check `settings.lisitng_id` with `element-get` (this is JetEngine's own spelling); that is the template's post ID.
2. Use that ID as `post_id` and follow the same flow: `page-read`, `element-set-content`, `element-insert`…
3. Dynamic tags in the template read the post (or term) of the "current cell". JetEngine's own widgets `jet-listing-dynamic-field`, `jet-listing-dynamic-image` and `jet-listing-dynamic-link` can also be used; look up their controls with `widget-schema`.

When a template is changed, every Listing Grid that uses it changes too; confirm with the user first.

## Widgets that fetch data themselves

JetEngine's `jet-listing-dynamic-field`, `-dynamic-image`, `-dynamic-link`, `-dynamic-terms`, `-dynamic-meta`, `-dynamic-repeater` and `jet-listing-grid` (including Calendar and Maps Listing), as well as Elementor Pro's `post-info`, do not rely on dynamic tags; the data source is chosen in their own settings. When you add or change these settings, the server checks them with the same rules as dynamic tags:

| Setting | Allowed | Not allowed |
|------|--------|----------|
| `dynamic_field_source` of Dynamic Field | `object`, `meta`, `options_page`, `repeater_field`, `acf_field_groups` | `query_var` (URL parameter), `relations_hierarchy`, others |
| Object field `dynamic_field_post_object` (also `dynamic_field_post_meta_custom` when the source is object) | Post and term fields (`post_title`, `post_excerpt`, `name`…), WooCommerce `get_` getter methods in the dropdown | User and comment fields; arbitrary names you type in |
| JetEngine fields (`dynamic_field_post_meta`, fields chosen as image or link source) | Meta box fields of post types and taxonomies, of a matching type (images only accept media fields) | User meta box fields |
| Custom meta keys (`…_custom`, `meta_query_key` and `meta_key` of Listing Grid…) | Ordinary meta keys that really exist on the site | Private keys starting with an underscore, keys that look like secrets or personal data |
| Image and link sources | Featured image, post link, file link, options pages, ACF, WooCommerce product image and add to cart | `user_avatar`, `delete_post_link` |
| `object_context` | `default_object`, `wp_object`, `parent_object` | Contexts such as the logged-in user, the user being viewed, or the post author |
| `filter_callback` | JetEngine's built-in conversions such as dates, numbers, ID to title or link, option value to label (the error message lists all of them) | `do_shortcode`, `wp_oembed_get`, `jet_engine_icon_html`, anything that reads user data, custom functions added by plugins or themes |
| Text that runs macros or shortcodes (`dynamic_field_format`, repeater formats, `query_args`, `link_label`, query values, `not_found_message`, `start_year_select`/`end_year_select` of Calendar, `event_content` and the `dynamic_badge_*` colors of Multi-day Calendar, `custom_center`, `marker_icon_color_dynamic`, `marker_label_custom_output` and `multiple_markers[].field_value` of Maps Listing…) | Plain text, `%s` (field formats and `marker_label_custom_output` are sprintf formats: sprintf runs first, then macros are replaced; the only accepted uses of `%` are `%s`, `%1$s` and `%%`, and a literal % is written `%%`; macros cannot be written directly, because the `%c` of `%current_id%` would be treated by sprintf as a conversion, so write them as `%%title%%`); the only accepted macros are the current object's ID, title, terms and dates, such as `%current_id%`, `%title%`, `%current_terms%`, `%queried_term%`, `%current_date%` | Registered shortcodes (including the `[jet-engine` spelling and spellings with backslashes); spellings that can be assembled into a shortcode name (the name after `[` has HTML tags, `%` or backslashes inside, e.g. `[jet<x></x>_engine …]`, `[jet%title% …]`, `[%s …]`; to show a literal `[`, write `&#x5B;` or put a space after `[`); spellings that become a blocked shortcode if the value of a macro or `%s` supplies `[` and part of the name (e.g. `%title%ngine component=…]`, the field format `%%title%%jet_engine …]%s`; characters right after a macro may also be treated as part of a name, e.g. `%title%e`, so just put a space between the macro and the text); two macros (or a macro and `%s`) right next to each other or separated only by whitespace (e.g. `%%title%%%%title%%%s`, `%title% %current_id%`; put other characters in between); other sprintf conversions (`%c`, `%d`, `%5s`, `%'[11s`…); other macros (`%current_user_meta%`, `%query_var%`, `%current_meta%`, `%option_value%`…); `{…}` settings after a macro (including those hidden after parameters, e.g. `%current_id\|[x%y]%{…}`) |
| `lisitng_id`, `custom_query_id` of Listing Grid | Listing templates that are published and have no password (or that the bound account can edit), whose source is posts or terms (or their repeaters), and whose listed post types and taxonomies are public; Query Builder queries of the posts, terms and WooCommerce products types | Listings or queries of users, comments, SQL or CCT; templates that are draft, private or password-protected and that the account cannot edit; listings that list non-public post types or taxonomies; listings that list an options page repeater when the account does not have that options page's capability |
| WooCommerce product queries (`wc-product-query`, the same for Listing Grid and the `query_id` of dynamic tags) | Only `publish` selected as status, and visibility set to `visible`, `catalog` or `search`; Specific only filters product traits (`featured`, `virtual`…) | No status selected (WooCommerce would also query drafts and private products), empty or `hidden` visibility, dynamic parameters that change status or visibility |
| Post status and post type of Listing Grid | `publish` (`inherit` for attachments); public post types | Draft, private, `any`; non-public types |
| Listing Injections of Listing Grid (`injection_items`) | `item` follows the same rules as `lisitng_id`; `meta_key`, used to match on an item's meta value, follows the custom meta key rules, and `meta_key_val` the rules for text that runs macros and shortcodes; `static_item_context` follows the same rules as `object_context`; `tax` must be public | Templates that are not public or whose source is not allowed, meta keys that are private or look like personal data, shortcodes or disallowed macros in the value, user-type contexts |
| Other Listing Grid settings | `hide_widget_if` empty or `empty_query` (compared as is: must be lowercase, no leading or trailing whitespace) | User queries (`users_…`), `jet_cct_query`, `meta_query_request_val` (URL parameter as query value), any other `hide_widget_if` (e.g. `EMPTY_QUERY`, ` empty_query `) |
| Maps Listing fields | Address fields (`address_field`, `lat_lng_address_field`, each one separated by `+`), marker image and marker text fields (`marker_image_field…`, `marker_label_field…`), `field_name…` of conditional markers: JetEngine post or term meta box fields, or ordinary meta keys that exist on the site; `marker_label_type` only accepts `post_title`, `meta_field`, `static_text`; `marker_label_format_cb` uses the same list as `filter_callback`; `apply_type` of conditional markers only accepts `meta_field`, `post_term`, `has_dynamic_color` | Private keys, keys that look like secrets or personal data (address fields are accepted even if the name looks like an address, because the value is only used to place the marker); `user_data_to_get` changed to anything other than the default `display_name` |
| `from_tax` of Dynamic Terms, term items of Post Info | Public taxonomies | Non-public taxonomies |

- Types must match: select, text and switch settings take text (or numbers, `"yes"`), not arrays or objects; multi-selects such as `post_status` and `custom_post_types` take an array of text; repeaters such as `posts_query` take an array of objects. A wrong type returns `datasource_invalid`.
- Options page fields, sub-fields of the `repeater_field` source and ACF fields follow the same rules as dynamic tags (capability, user groups, sub-field exists).
- Settings that already exist on the page are kept when sent back unchanged: a widget's data source settings are let through if the whole set is identical to a set on the page in a widget of the same type. If any one of them is changed (including switches), the whole set is checked again, and old settings that break the rules must be corrected or cleared at the same time.
- `element-insert` inserts a new element, so there is no "already existing" set to compare with; the whole set is checked against the rules.
- Text settings of any widget (e.g. `editor` of `text-editor`, `shortcode` of the `shortcode` widget) cannot contain shortcodes that read data: `[jet_engine]`, `[jet_engine_data]`, `[jet_engine_condition]`, `[acf]`, `[elementor-element]`, and `[elementor-template]` for unpublished templates (returns `ys_mcp_data_shortcode`; rules in `core.md`). Those already on the page and not touched are still accepted, with a warning in the response.
- For the `repeater_field` source (current repeater item), a sub-field name is not allowed when it is the same as a sub-field in a user meta box, an ACF user group, or a repeater on an options page the account cannot read (there is no way to tell which repeater is being listed).
- Known limitation: in text that runs macros or shortcodes, macros (e.g. `%title%`) are replaced with data that already exists on the site. Titles, excerpts, fields and options written through MCP are first blocked if they contain shortcodes that read data (including unclosed openings), but data that was already on the site, or written in the admin by other accounts, is not checked; if such data contains a shortcode, JetEngine still runs it after replacing the macro.
- When the data source you need is not allowed, ask the user to set it up themselves in the Elementor editor.
- JetEngine's Gutenberg blocks (`jet-engine/dynamic-field`, `jet-engine/listing-grid`…) cannot be written through the post or block tools (`ys_mcp_data_shortcode`): MCP does not check their block attributes. To display JetEngine fields, use Elementor's JetEngine widgets or dynamic tags (following the rules above).

### Page settings of listing templates (Elementor's official `update-page-settings`)

When you change the page settings of a listing template (post type `jet-engine`) with Elementor's official `update-page-settings`, this plugin checks the keys changed this time before sending (existing ones are still accepted):

- Source (`listing_source`, `listing_post_type`, `listing_tax`, `_query_id`, `repeater_*`) follows the same rules as `lisitng_id` of Listing Grid.
- The link that makes the whole item clickable: `listing_link_source` follows the same rules as the link source of Dynamic Link (`object_prop` and `jet_popup` are additionally allowed); `listing_link_object_prop` only accepts post and term fields; `listing_link_option` and `acf_field_key` follow the same rules as options page and ACF fields; `listing_link_custom_url` and `listing_link_url_anchor` cannot contain shortcodes or disallowed macros, and `listing_link_query_args` cannot contain disallowed macros.
- `__dynamic__` cannot be changed in the page settings of any document (ask the user to set dynamic tags in the editor).
- `post-meta-update` and `rest-request` cannot directly write meta starting with `_elementor_` (`ys_mcp_meta_builder_owned`).

## Tags that are not allowed

`denied` in `dynamic-tags-list` lists the tags not allowed on this site and the reasons. Broadly:

- Running code or shortcodes: `shortcode`, `jet-dynamic-function`, `jet-macros`.
- Printing URL parameters or submitted data on the page: `request-arg`.
- Personal data of the logged-in user or the author: `user-info`, `user-profile-picture`, `author-info`, `author-meta`, `jet-user-custom-field`…; the author and comments groups are not allowed at all.
- Tags whose name contains words such as shortcode, php, function, macro, request, user, login or menu, and tags in other plugins' own groups.
- Subclasses of the tags above (another plugin extends one and registers it under a different name) are not allowed either; the reason says 「繼承不開放的標籤」 (extends a tag that is not allowed).

Some settings are not allowed in any tag, or only some of their options are allowed (`dynamic-tags-list` with `tag` marks them as `denied` or lists only the allowed options):

- `custom_object_prop` (custom object property: when JetEngine finds no property with that name, it directly calls the object's method of the same name) and `custom_key` (any meta key): not allowed. `object_prop` of the `jet-object-property` and `jet-object-property-image` family can only be post and term fields, or the WooCommerce `get_` getter methods in the dropdown.
- `object_context`: only `default_object`, `wp_object`, `parent_object`.
- `rel_object_from`, `rel_parent_from` and `rel_child_from` of the JetEngine relation tags only accept the current object (`current_object`, `wp_object`); `rel_*_var` (URL parameters, object variables) is not allowed.
- `query_id` (Query Builder query) follows the same rules as Listing Grid; `query_property` and the CCT `content_type_field` are not allowed when the name looks like a secret or personal data.

When the data you need is not allowed, ask the user to set it up themselves in the Elementor editor; do not try to work around it.

## Common errors

| Code | Meaning | What to do |
|------|------|--------|
| `dynamic_tag_unknown` | The site does not have this tag | Look up the name with `dynamic-tags-list` |
| `dynamic_tag_denied`, `dynamic_group_denied` | The tag is not allowed | Use an allowed tag, or ask the user to set it in the editor |
| `dynamic_not_supported` | The control cannot be bound to a dynamic tag (or it is an atomic widget) | The response lists the controls of this widget that can be bound |
| `dynamic_category_mismatch` | The tag category does not match the control (e.g. a text tag on a link) | Use a tag with a matching category |
| `dynamic_setting_unknown` | The tag has no such setting | The response lists the settings you can give |
| `dynamic_setting_denied` | This setting is not allowed | Use the setting suggested in the message |
| `dynamic_setting_invalid` | Wrong value (not in the options, wrong type, wrong field type) | Follow the description from `dynamic-tags-list` with `tag` |
| `dynamic_setting_unsupported` | MCP does not accept this kind of setting (e.g. search dropdowns) | Leave it out and use the default |
| `dynamic_field_required` | A field must be specified | Fill in the field setting, such as `key` or `meta_field` |
| `dynamic_field_not_found`, `dynamic_field_denied` | The field does not exist, or is a private, secret or personal data field | Pick from `choices`; personal data fields are not allowed |
| `dynamic_not_set` | The control you want to remove the binding from was not bound | Nothing to remove |
| `dynamic_conflict` | The same control is in both `settings` and `dynamic` | Send only one |
| `dynamic_invalid` | The format of `dynamic` is wrong | Follow "How to write it" |
| `datasource_denied` | A widget that fetches data itself uses a source, callback, macro, shortcode, context or query that is not allowed | Switch to an allowed one as described in "Widgets that fetch data themselves"; if that is not possible, ask the user to set it in the editor |
| `datasource_field_not_found`, `datasource_field_denied` | The field or meta key does not exist, is a private key, or looks like a secret or personal data | Pick from the dropdown options in `widget-schema`; personal data fields are not allowed |
| `datasource_not_found`, `datasource_invalid` | The listing template, query, taxonomy or post type does not exist, or the field type does not match | Check what exists on the site first, then fill it in |
| `ys_mcp_data_shortcode` | The text contains a shortcode that reads data (`[jet_engine]`, `[jet_engine_data]`, `[acf]`…) | Remove it; use dynamic tags or JetEngine widgets to display fields |
| `ys_mcp_meta_builder_owned` | A meta tool was used to directly write data starting with `_elementor_` | Use the elementor tools or the official `update-page-settings` |
| `verify_failed` | The read-back after saving did not match, so it was restored | Run `page-read` again to confirm; a plugin may have changed it on save, so ask the user to handle it in the editor |
