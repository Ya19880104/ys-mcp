# YS MCP: YS CACHE settings

These tools exist only when YS CACHE is active on the site. Use them to read every YS CACHE setting and to change the ones that can be changed. Purging the cache is not done here: use `ys-mcp__cache-purge` (one page) or `ys-mcp__cache-flush` (the whole site).

## Tools

| Tool | Purpose | Approval |
|------|------|------|
| `ys-mcp__yscache-settings-get` | Lists every field by admin tab: name, current value, options, minimum and maximum, what the field is, and whether it can be changed. `page_cache` tells you what currently handles page caching; a value in `blocked_by` means another cache is doing it and YS CACHE has no effect. Use `tab` to read a single tab | Not needed |
| `ys-mcp__yscache-settings-update` | Changes settings: `changes` holds the fields to change, `expected` holds the current values you read | Always needs approval from a site administrator |

## How to make a change

1. Read `yscache-settings-get` first, and use `label` (the name shown in the admin) to confirm with the user which field to change.
2. Put only the fields you are changing in `changes`, and copy the `value` you read, exactly as is, into `expected`. Leave out anything you are not changing.
3. Resend after approval. The returned `readback` is the value that was stored. If there are `warnings`, tell the user exactly what they say (for example, that some lines were not saved).

Example: "Customers with items in their cart should also get cached pages" and "The /news/ section only needs to be cached for 5 minutes"

```json
{
  "changes": { "serve_cart_visitors": true, "ttl_paths": "/news/* 300" },
  "expected": { "serve_cart_visitors": false, "ttl_paths": "" }
}
```

- Switches take `true`/`false`. Options take the `value`, not the `label`. Times are in seconds.
- For multi-line fields (paths, cookies, parameters, alias domains), send the **complete content after the change**. If you send only the new line, the existing lines disappear.
- Paths (`exclude_paths`, `public_cf7_paths`, `ttl_paths`) go one per line and start with `/` or `*`, for example `/members/*`. Do not include a domain, `?`, `#` or spaces, and do not put two paths on one line separated by an enumeration comma (、), comma or semicolon. Only `*` works as a wildcard for any text; regular expressions (`(.*)`, `[a-z]+`, `^`, `$`) are not supported. A badly written path matches no page at all, so member pages would still be cached; that is why such paths are rejected. If the message contains the correct form, use it; if not, ask the user to confirm which page is meant. If a title contains a full-width "／" or "＊", or ends with a full-width comma "，", the URL contains it too (for example `/上衣／外套/`, "tops／jackets"). Copy it as it appears in the URL and do not convert it to half-width. If a path copied this way is still rejected, ask the user to paste the encoded URL copied from the address bar (`/%E9%97%9C…/`). Lines that were already there are not checked.
- Cookie names and parameter names go one per line and cannot contain spaces, commas, semicolons or equals signs (write `vip_=1` as `vip_`). Cookie names cannot contain Chinese characters and can be at most 128 characters long: ask the user to enter the name exactly as shown in the browser developer tools, where Chinese usually looks like `%E6…`. A User-Agent can contain spaces and `;`; to list two, put them on two lines.
- Parameter names accept only letters, digits and `_ . - [ ]` (`cache_query_params` accepts only lowercase letters, digits and `_ -`), up to 64 characters, without the `?`. `*` is not allowed; list each one separately. YS CACHE already ignores parameters starting with `utm_`, so there is no need to add them.
- Each line in `ttl_paths` is "path seconds", and the time can only be shorter than the site-wide lifetime.
- Multi-line fields cannot contain "<" or invisible characters (tabs). YS CACHE would delete the "<" together with every line after it.
- Before an approval request is created, the change is tried out with YS CACHE's own code. If the stored result would differ (for example, a `preload_exclude` line is missing its leading `/`), the message tells you which line; fix it as the message says.
- The name of each CDN field includes that layer's identifier (`providers.cdn[1-3f9a2c].scope`). Copy it from `yscache-settings-get` every time; do not build it yourself.

## What cannot be changed (ask the user to do it in the admin, and give them the `page_url`)

- Keys, IDs, account emails, control panel URLs, and deleting keys. For keys you can only see whether they are filled in; for the others you only see the last 4 characters. Do not send back the •••• you see.
- "I have confirmed…" (我已確認…) checkboxes: they mean a person has actually checked something, so you cannot tick them on someone's behalf.
- For a CDN layer whose "I have confirmed…" box is ticked, the delivery scope cannot be widened or narrowed: once the scope changes, that confirmation no longer counts.
- Switching page caching over to YS CLOUD, Nginx or LiteSpeed; adding or removing CDN layers; changing their order.
- YS CLOUD connection details whose `note` says 「由 wp-config.php 設定」 (set by wp-config.php): that file has to be edited.
- The `other` tab holds fields YS MCP does not recognize (added by a newer YS CACHE version): values are shown for switches and numbers, while text fields only show whether they are filled in. When you change other fields, YS CACHE may clear these. The approval request warns "Saving removes the contents of these fields"; if they are still needed, ask the user not to approve yet.
- Changes that would also clear any of the items above are blocked too.
- The per-post "Do not cache this page" (不要快取這個頁面) option is on that post's edit screen. You can also add the path to `exclude_paths`.

## Tell the user before changing

- Saving most settings purges the page cache for the whole site, and the site may be temporarily slower until pages are regenerated. Changing only preloading, off-peak cleanup, or "Always purge these pages" (永遠清除這些頁面) does not purge it.
- Turning off "Purge the cache automatically after public content changes" (公開內容變更後自動清除快取): after products, prices or posts are changed, the site will not update automatically.
- Delaying JavaScript execution (including changing only the list of scripts to delay) and minifying JavaScript can affect the cart and checkout. After saving, ask the user to actually go through adding to cart and checking out once.
- Excluding a User-Agent string that every browser contains, such as `Mozilla` or `Chrome`, or excluding the cookie `*` or `_ga`: almost no visitor will get cached pages and the site will slow down. The User-Agent field does not accept `*`.

## Common responses and what to do

| Response | What to do |
|------|--------|
| `ys_mcp_yscache_unreadable` | The settings could not be read this time and nothing was changed. Read again with `yscache-settings-get` and make the change only once reading works; do not force it through with values read earlier. |
| `ys_mcp_yscache_changed`, `…_layer_changed` | Someone changed the settings after you read them. Read again, confirm with the user, then resend. |
| `ys_mcp_yscache_bad_value`, `…_not_kept` | The value is not acceptable. Fix it as the message says; do not try to force it through written another way. |
| `ys_mcp_yscache_side_effect` | If the message says the change would also clear something else (「…會一起清掉…」): ask the user to make the change in the admin. If it says YS CACHE would rewrite the content already stored (「原本存的內容 YS CACHE 會改寫」): ask the user to click Save once in the admin first, or include that field in `changes`. |
| `ys_mcp_yscache_unknown_field` | YS CACHE on this site does not have this field (fields differ between versions). Use the `name` returned by `yscache-settings-get`. |
| `ys_mcp_yscache_blocked`, `…_refused` | YS CACHE did not accept the change; the message is the reason (for example, another caching plugin handles page caching). Tell the user. |
| `ys_mcp_yscache_uncertain` | The change was sent but no result came back, or the settings could not be read again afterwards. Read the current values first; do not resend straight away. |
| `ys_mcp_yscache_update_needed` | YS CACHE is too old, so settings are read-only. Ask the user to update it first. |
