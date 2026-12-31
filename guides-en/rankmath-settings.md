# Rank Math site-wide settings and modules

## Tools

| Tool | Purpose | Notes |
|---|---|---|
| `ys-mcp__rankmath-settings-get` | Read Rank Math's site-wide settings by group | Without `group`, returns the list of groups; with `group`, returns each key's description, type, current value, choices and the `hash`. |
| `ys-mcp__rankmath-settings-update` | Change the settings of one group | Pass the `hash` of the same group; at most 40 keys at a time; always requires approval by a site administrator. |
| `ys-mcp__rankmath-modules-list` | List Rank Math modules and whether they are on | Modules with `mcp_toggleable=false` can only be turned on or off in the Rank Math admin. |
| `ys-mcp__rankmath-module-toggle` | Turn one module on or off | Pass the `hash` from `modules-list`; always requires approval. |

For the SEO of individual posts and terms use `rankmath-post-seo-*` and `rankmath-term-seo-*` (see the `rankmath` guide); this guide covers the site-wide defaults and templates.

## Groups

| group | Content | Capability |
|---|---|---|
| `general_meta` | Site-wide robots, advanced robots, separator (`%sep%`), title capitalization, default share image, X card type | rank_math_titles |
| `homepage` | Title, description, robots and Facebook sharing of the "latest posts" homepage | rank_math_titles |
| `archives` | Author and date archives, search results page, 404 page | rank_math_titles |
| `post_types` | Templates for each post type (`pt_{type}_…`); give `post_type` to see only one | rank_math_titles |
| `taxonomies` | Templates for each taxonomy (`tax_{taxonomy}_…`); `taxonomy` can be given | rank_math_titles |
| `knowledge_graph` | Person or organization, site name, logo, URL | rank_math_titles |
| `local_seo` | Local business: address, phone, opening hours, coordinates… (requires the local-seo module) | rank_math_titles |
| `social` | Facebook page, App ID, X account, other social URLs | rank_math_titles |
| `breadcrumbs` | Breadcrumbs | rank_math_general |
| `links` | Removing /category/ from category URLs, attachment redirects, nofollow and new window for external links | rank_math_general |
| `images` | Automatically adding image alt and title (requires image-seo) | rank_math_general |
| `webmaster` | Site verification codes for Google, Bing and others | rank_math_general |
| `robots_txt` | robots.txt content (super administrators only) | rank_math_general |
| `llms_txt` | llms.txt (requires llms-txt) | rank_math_general |
| `sitemap` | Sitemap (requires sitemap) | rank_math_sitemap |
| `woocommerce` | Product URLs, WooCommerce structured data (requires the woocommerce module and WooCommerce installed) | rank_math_general |
| `others` | Headless mode, front-end SEO score badge, text before and after RSS items | rank_math_general |

API keys and passwords (Facebook App Secret, Google Maps API key, IndexNow key), Google/Rank Math account connections, Content AI, telemetry, .htaccess, and the settings of the Redirections and 404 Monitor modules are **not on the allowlist**; they can be neither read nor changed.

## Workflow

1. `rankmath-settings-get {"group":"homepage"}`: look at the `type`, `value` and `choices` of each key in `settings`; `types` explains how to give values for each type. Note the `hash`. When `writable=false`, see `not_writable_reason` (e.g. the module is off, or there is a physical robots.txt in the site root).
2. `rankmath-settings-update`: send only the keys to change.

```json
{
  "group": "homepage",
  "settings": {
    "homepage_title": "%sitename% %sep% Handmade desserts",
    "homepage_description": "Handmade desserts baked fresh every day, in our Taipei store and by home delivery.",
    "homepage_robots": ["index"]
  },
  "expected_hash": "(hash returned by get)"
}
```

3. When `approval_required` is returned, ask the user to approve it in the YS MCP admin (the approval request lists "before → after" for each key), then call again with `_ys_approval_id` after approval.
4. On success it returns `before`, `after` and the new `hash`; use the new `hash` to change the same group again.

## How to give values by type

- `bool`: `true`/`false`.
- `enum`: a key from `choices` (e.g. `"twitter_card_type": "summary_large_image"`).
- `text`: plain text; keep the variables in title and description templates (`%title%`, `%sep%`, `%sitename%`, `%excerpt%`…). HTML tags are removed and line breaks become spaces (Rank Math's rule).
- `robots`: `["index"]` or `["noindex","nofollow"]`; follow is the default and need not be written. **noindex makes pages disappear from search engines.**
- `adv_robots`: give only the sub-keys to change, e.g. `{"max-image-preview": "large"}`; `false` = do not output that item.
- `image`: Media Library image ID (integer); `0` = clear.
- `url`: full URL; `breadcrumbs_home_link` and `attachment_redirect_default` can only be on this site.
- `id_list`: `[12, 34]`; `[]` = clear.
- `address`: `{"streetAddress":"…","addressLocality":"Taipei City","addressRegion":"…","postalCode":"100","addressCountry":"TW"}` (replaced as a whole).
- `hours`: `[{"day":"Monday","time":"09:00-18:00"}]`; `phones`: `[{"type":"customer support","number":"+886 2 1234 5678"}]`.

## Notes

- **When the homepage is a static page** ("A static page" selected under Settings → Reading), the `homepage` group does not appear on the front-end homepage; change that page's own SEO instead (`rankmath-post-seo-update`).
- Keys that change the URL structure (`strip_category_base`, `url_author_base`, `disable_author_archives`, `wc_remove_product_base`, `wc_remove_category_base`…) schedule a rebuild of the rewrite rules the way Rank Math does (`flush_scheduled=true`). The indexing of old URLs may be affected, so confirm with the user first.
- `robots_txt`: when there is a physical robots.txt in the site root, the site is set to discourage search engines from indexing it, or file editing is disabled on the site, Rank Math does not apply it, and the tool also rejects it. The content format is checked (each line "Field: value", Sitemap needs a full URL); `User-agent: *` plus `Disallow: /` blocks the entire site.
- Groups whose module is off (`local_seo`, `images`, `llms_txt`, `sitemap`, `woocommerce`) can be read but not changed; turn on the module with `rankmath-module-toggle` first.

## Modules

```json
{ "module": "llms-txt", "enabled": true, "expected_hash": "(hash returned by modules-list)" }
```

- Turning on a module follows Rank Math's own process (it creates the module's database tables; sitemap and llms-txt rebuild the rewrite rules).
- role-manager (changes permissions), analytics, content-ai, ai-visibility, seo-analysis (these need an external account), database-tools and internal modules cannot be turned on or off by YS MCP.
- After instant-indexing is turned on, Rank Math automatically notifies external search engines (IndexNow) when posts are published or updated; confirm with the user first.
- Turning off sitemap makes the sitemap disappear; turning off redirections stops all redirections; turning off rich-snippet stops structured data output.

## Common responses

| Code | Meaning | What to do |
|---|---|---|
| `ys_mcp_rm_content_changed` | The hash is out of date | Run `settings-get` (or `modules-list`) again to get the new hash. |
| `ys_mcp_rm_set_unknown_key` | This group has no such key | Check the keys returned by `settings-get`. |
| `ys_mcp_rm_set_wrong_group` | The key is in another group | Use the group in the message and that group's hash. |
| `ys_mcp_rm_set_excluded_key` | A key that is not allowed (keys, external accounts…) | It cannot be changed with YS MCP. |
| `ys_mcp_rm_set_bad_value` | The value's type or range is wrong | Fix it according to the message and `types`. |
| `ys_mcp_rm_set_not_writable` | This group cannot be written right now | Follow the message (turn on the module, delete the physical robots.txt…). |
| `ys_mcp_rm_set_nothing` | The value is the same as the current one | Nothing to change. |
| `ys_mcp_rm_module_blocked` | This module cannot be turned on or off by YS MCP | Ask the user to do it in the Rank Math admin. |
