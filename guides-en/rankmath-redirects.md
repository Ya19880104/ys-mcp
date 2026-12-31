# Rank Math redirections, 404 Monitor and Instant Indexing guide

These tools appear only when the corresponding Rank Math module is on: Redirections, 404 Monitor, Instant Indexing.

## Tools

| Tool | Purpose | Approval |
|---|---|---|
| `ys-mcp__rankmath-redirects-list` | List redirections (pagination, `search`, `status`: any/active/inactive/trashed) | No |
| `ys-mcp__rankmath-redirects-get` | Read one and get its `hash` | No |
| `ys-mcp__rankmath-redirects-create` | Add a redirection | Required when: the source is a regex; the source matches the homepage (including the homepage with a query string); a `contains`/`start`/`end` source has fewer than 4 characters; the destination is the homepage or an external site |
| `ys-mcp__rankmath-redirects-update` | Edit a redirection (pass `expected_hash`) | Required when the result after the change meets any of the conditions above |
| `ys-mcp__rankmath-redirects-delete` | Delete a redirection (goes to the trash by default) | Always required |
| `ys-mcp__rankmath-404-list` | List the 404 log (by default sorted by hits, highest first) | No |
| `ys-mcp__rankmath-404-delete` | Delete 404 log entries (`ids` or `all: true`) | Required for `all: true` |
| `ys-mcp__rankmath-indexnow-submit` | Notify search engines through IndexNow that URLs have been updated | Always required |

## Adding a redirection

```json
{
  "sources": [ { "pattern": "/old-page", "comparison": "exact" } ],
  "url_to": "/new-page/",
  "header_code": 301
}
```

- `sources` can contain several; matching any one of them redirects.
- `pattern` can be a path on this site or a full URL of this site; the tool automatically removes the domain, the site's subdirectory and the leading and trailing slashes. Other sites are not allowed.
- `comparison`:
  - `exact` (default): the whole URL is the same. `ignore_case: true` ignores case.
  - `contains`: the URL contains this text.
  - `start`: the URL starts with this text.
  - `end`: the URL ends with this text.
  - `regex`: regular expression; always requires approval.
- Text for `contains`, `start` and `end` with fewer than 4 characters (not counting leading and trailing slashes) would match a large number of URLs and requires approval; be more specific, e.g. for `start` use `/old-blog/` rather than `/b`.
- `contains`, `start` and `end` cannot contain `&`, `<`, `>`, `"`, `'` or a backtick; if they do, use regex instead.
- `url_to`: a path on this site starting with `/`, or a full URL starting with `https://`. For external sites the response is marked `target_type: "external"`, and approval is required.
- `header_code`:
  - `301`: moved permanently; SEO value is passed on. Use this when changing URLs.
  - `302`, `307`: temporary redirect.
  - `410`: deleted and not coming back.
  - `451`: unavailable for legal reasons.
  - `410` and `451` do not redirect, so do not give `url_to`.
- `status`: `active` (default) or `inactive` (create it now without it taking effect).

### Writing a regex

- Write only the rule itself, without delimiters such as `/…/`.
- It is matched against the path without the domain and the leading and trailing slashes, e.g. `blog/2024/hello`. The query string is handled separately; do not put it in the regex.
- It cannot contain `@`; to match `@`, write `\x40`.
- `<` and `>` cannot be used, nor can named groups `(?<name>…)`: Rank Math removes them as HTML when saving. To match `<` or `>`, write `\x3c` or `\x3e`.
- To ignore case, add `(?i)` at the beginning.
- Text captured by parentheses can be carried into the destination as `$1`, `$2`, e.g.:

```json
{
  "sources": [ { "pattern": "^blog/(\\d+)/(.+)$", "comparison": "regex" } ],
  "url_to": "/news/$2/"
}
```

- If the range is too broad, URLs that should not be redirected are redirected too. Rank Math matches the regex once on every front-end request.
- Patterns that can easily slow down the site are rejected, e.g. nested repetition such as `(a+)+`.

### Cases that are rejected

- The destination itself matches this redirection's source, which would redirect endlessly (redirect loop).
- The destination is already redirected back to this redirection's source by another one (two-step loop).
- The same source already has another redirection: edit that one with `redirects-update` instead.
- The homepage as an exact source: to change the homepage, use WordPress "Settings → Reading".

### Warnings

Pass these entries in `warnings` on to the user:

- `soft_404`: the destination is the homepage. Google treats large numbers of URLs redirected to the homepage as "soft 404s"; it is better to redirect to the page with the closest content, and if there really is no replacement page, use `410`.
- `redirect_chain`: the destination itself is redirected again, so visitors are redirected twice; pointing directly to the final URL is recommended.
- `source_is_live`: the source is currently a published page; visitors will not be able to see it once the redirection takes effect.
- `external_target`: the destination is an external site.
- `no_regex`: the destination has `$1`, but there is no regex source.

## Editing and deleting

- First get the `hash` with `redirects-get` (or `redirects-list`), then call `redirects-update` with `expected_hash`, sending only the fields to change.
- `sources` is replaced as a whole, not appended to.
- Changing to `410`/`451` clears the destination; when changing from `410` back to `301`, give `url_to` as well.
- `redirects-delete` moves to Rank Math's trash by default: redirecting stops immediately, and Rank Math clears it automatically after 30 days.
- It can be recovered within 30 days: use `redirects-update` to change `status` to `active`, remembering to pass the new `hash` from `redirects-get`.
- `permanent: true` deletes permanently and cannot be undone.

## Creating redirections from the 404 log

1. Use `404-list` to see which URLs are requested often; `hits` is the count.
   - `search` can only search for a piece of text in the URL, e.g. `old-page`, and cannot contain `/`.
   - If an entry's `redirection` is not null, it already has a redirection and there is no need to create one.
2. Find the new page with the closest content, then call `redirects-create` with `from_404_id` and `url_to`, without `sources`:

```json
{ "from_404_id": 123, "url_to": "/new-page/", "header_code": 301 }
```

3. Rank Math does not delete the 404 log entry just because a redirection was created; to clear it, use `404-delete` with `ids`.
4. For old URLs without a suitable page, do not redirect them all to the homepage (they become soft 404s):
   - Those that no longer exist and will not come back: create a `410`.
   - Leave the rest as 404.

`all: true` in `404-delete` clears the entire 404 log and requires approval; it deletes only the log and does not affect the site or the redirections.

## Instant Indexing (IndexNow)

```json
{ "urls": [ "https://this-site/new-page/", "https://this-site/updated-post/" ] }
```

- Only full URLs of this site are accepted, at most 100 at a time; duplicates are merged. Always requires approval.
- It uses Rank Math's own submission code, and submissions are recorded in Rank Math's submission history.
- Google does not use IndexNow; Bing, Yandex and others do.
- Pages with `noindex` will not be indexed even if submitted; the response reminds you.
- Do not submit the same batch of URLs repeatedly within a short time; it may return `429` (too frequent).
- Rejected when no API key is set: ask the user to generate one under Rank Math → General Settings → Instant Indexing.

## Common responses

| Response | Meaning | What to do |
|---|---|---|
| `ys_mcp_rm_table_missing` | Rank Math's database table does not exist | Ask an administrator to go to Rank Math → Dashboard → Modules and turn that module off and on again |
| `ys_mcp_rm_redirect_duplicate` | This source already has a redirection | Edit that one with `redirects-update` |
| `ys_mcp_rm_redirect_loop` | It would redirect endlessly | Change the destination or the source |
| `ys_mcp_rm_regex_invalid` | The regex has a syntax error, contains `@`, `<` or `>`, or is too slow | Fix it as described above |
| `ys_mcp_rm_content_changed` | Changed after you read it | Run `redirects-get` again to get the new `hash` |
| `ys_mcp_rm_readback_failed` | The read-back after saving did not match, so it was restored | Tell the user; another plugin may be rewriting redirections |
| `ys_mcp_rm_404_search` | The 404 search contains `/` | Search for a piece of text in the URL instead |
| `ys_mcp_rm_indexnow_failed` | IndexNow did not accept it | 403 = key verification failed, 422 = the URL does not belong to this site, 429 = too frequent |
| Approval request number | Requires administrator approval | Tell the user the number; after approval, resend with the same parameters plus `_ys_approval_id` |
