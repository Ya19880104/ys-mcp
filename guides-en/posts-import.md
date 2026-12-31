# YS MCP: batch importing posts (posts-import)

Use `posts-import` to import up to 20 posts or custom post type items at once, replacing WP All Import for posts. Title, content, excerpt, slug, status, date, author, categories, featured image, in-content images, custom fields and Rank Math are written together in the same row.

## Workflow

1. Organize the source data (spreadsheet, CSV, export from the old site) into `rows`, one post per row. Give every row an `import_key` (the source's unique ID, e.g. the post ID or URL on the original site).
2. First call `posts-import-preview` (same parameters as `posts-import`, writes nothing): see whether each row will be created, updated or skipped, which categories will be created, which images will be downloaded, whether there are errors, and whether the batch needs approval.
3. Fix errors first: **if any row fails validation, the whole batch does not run** (and no approval request is opened). Error messages start with 「第 N 列：」 (row N:).
4. Call `posts-import`. If everything is draft or pending, it runs directly according to the grant; if any row publishes, schedules or makes private, or changes a post that is already live, the batch needs administrator approval (after approval, resend with the same parameters plus `_ys_approval_id`).
5. Look at `status` in the result:
   - `ok`: everything is done.
   - `partial`: some rows failed (`results[].status=failed`, see `error`), or the time budget ran out (`complete=false`, `next_index`).
6. When the time budget runs out, send the rows in `rows` from `next_index` onward again (same `match_by` and `on_existing`). Rows already created are matched by `import_key` and are not created twice.

For more than 20 posts, split into batches of 20 rows. The whole request is limited to 1 MB, so use fewer rows per batch when the content is long.

## Options

| Parameter | Default | Description |
|------|------|------|
| `match_by` | `import_key` | How to find existing posts: `import_key` (stored in meta `_ys_mcp_import_key`; **unique within the same type**, items in the trash do not count, case-sensitive), `slug` (the URL slug within the same type), `id` (can only change existing ones). |
| `on_existing` | `skip` | When an existing post is found: `skip` skips it; `update` changes only the fields given in this row and leaves the others alone. |
| `create_missing_terms` | `false` | `true` = automatically create categories and tags that are not found (requires permission to manage categories). |
| `time_budget_seconds` | `20` | The most seconds to spend this time (2–40). Mostly spent on downloading images. When the host limits PHP execution time, it is further reduced to within the limit minus 15 seconds. |

For rows without `post_type`, `import_key` is looked up as `post`; when importing pages or custom post types, give `post_type` as well. Within one batch, an `import_key` can appear only once per type.

When the matched post cannot be edited by the current account (e.g. an author account matches someone else's post), then whether it is `skip` or `update`, that row is the error 「比對到的文章找不到或沒有權限」 (the matched post was not found or you do not have permission), and that post's ID, title, status and link are not returned.

## Row format

| Field | Description |
|------|------|
| `post_type` | `post` (default), `page`, or an open custom post type. |
| `import_key` | The source's unique ID. Required when `match_by=import_key`; can also be given with other matching methods (it is stored, so you can match by import_key later). |
| `id` | The ID of the post to change when `match_by=id`. |
| `title` | Title, required when creating. |
| `slug` | URL slug; required when `match_by=slug`. |
| `content` | Content: block editor HTML or ordinary HTML. Checked like `post-create`: unsafe HTML (script, on* event attributes, javascript: URLs…) is rejected. |
| `download_content_images` | `true` = download `<img>` images from external sites in the content to the media library and switch to this site's URLs. |
| `excerpt` | Excerpt. |
| `status` | `draft` (default when creating), `pending`, `publish`, `future`, `private`. Not given on update = unchanged. |
| `date` | Publish time in the site timezone, `YYYY-MM-DD HH:MM:SS`; required for `future`. |
| `author` | User ID; accounts with the "list users" capability (`list_users`, usually administrators) can also give a login name or email. Setting it to someone else requires the "edit others' posts" capability; the author must be able to edit this type. Not given = the bound account when creating, unchanged when updating. |
| `taxonomies` | `{taxonomy: [terms…]}`, see the next section. |
| `featured_image` | Featured image: `{ "url": "https://…" }` to download, or `{ "attachment_id": 123 }` (`0` = remove); `alt` and `title` can be added. |
| `fields` | Custom fields `{field name: value}` (ACF, JetEngine, registered meta, fields opened by the site administrator). Look up field names and formats with `fields-schema` first. |
| `rank_math` | Rank Math SEO, see the section below. |
| `expected_hash` | Optional: the `hash` returned by `posts-import-preview`. If someone changed the post after the preview, this batch is refused. |

## Categories (taxonomies)

- A term can be an ID, a name, or, for hierarchical taxonomies, a path `"Parent > Child > Grandchild"` (e.g. `"News > World"`). Name matching is case-insensitive and also recognizes slugs.
- For a taxonomy you give, the terms are **replaced as a whole**; `[]` clears them; taxonomies you do not give are left alone.
- Terms not found: created when `create_missing_terms: true` (whichever levels of the path are missing are created), otherwise it is an error.
- Tags (`post_tag`) are not hierarchical; give names directly, and `>` cannot be used.
- The taxonomy must be attached to this row's type; the writable taxonomies are the same as for `terms-assign`.

## Images

- Downloads go through the same security checks as `media-sideload`: only http／https on standard ports; internal networks, reserved addresses and cloud metadata addresses are always blocked; only images are accepted; there is a size limit.
- The same URL is downloaded only once: repeated URLs in the same batch are reused, and ones downloaded in earlier batches (the attachment records the source URL) are reused too, so resending does not download again.
- If the **featured image** fails to download, the row counts as failed (the whole row is restored).
- **In-content images**: at most 10 per row (distinct URLs); ones that fail to download or are blocked keep the original URL and return a warning, and the post is still written. An `<img>` whose URL was switched loses `srcset` and `sizes` (which pointed to other sizes on the external site). Images on this site are not touched.
- URLs are switched only where "the whole value is that image's URL": `src`, `href`, URLs in `srcset`, and block settings (e.g. the Cover block's background image URL). URLs mentioned in the body text, and other longer URLs that contain it, are not changed.
- Newly downloaded images are attached to this post.

## Rank Math (rank_math)

Written only when Rank Math is active; if it is not, a warning is returned and the other fields are imported as usual. Writing uses the same checks as the Rank Math tool pack (length, plain text, read-back verification). **An empty string or empty array = leave this field unchanged** (import data often has empty fields). To clear Rank Math fields, use `reset` in `rankmath-post-seo-update`.

| Field | Description |
|------|------|
| `title`, `description` | SEO title (≤120 characters) and description (≤320 characters); `%title%`, `%sep%` and `%sitename%` can be used. |
| `focus_keyword` | A comma-separated string or an array; the first is the primary keyword. The maximum number follows the site's Rank Math (5 with only the free version, 100 with PRO). |
| `primary_terms` | Primary category `{taxonomy: ID or path}`; must be in this row's `taxonomies` (or already assigned to this post when updating). |
| `pillar_content` | Pillar content. |
| `robots`, `canonical_url` | E.g. `["noindex","follow"]`; canonical can only be a URL on this site. noindex makes this post disappear from search engines (the preview shows a warning). |
| `facebook_*`, `twitter_*` | Social sharing title, description, image (media ID) and X card type. |

Permissions: title and description fields need Rank Math's "On-Page General Settings" capability, robots／canonical need "On-Page Advanced Settings", and social fields need "On-Page Social Settings".

## Approval

- Needs approval: any row (skipped ones do not count) that writes `publish`, `future` or `private`, or changes a post that is currently published, scheduled or private.
- No approval needed (follows the grant): everything is a new draft or pending post, or only draft and pending posts are changed.
- When the content has raw HTML within the scope of the "allow raw HTML" setting, it always needs approval (same as `post-create`).
- The approval request states for each row the "old value → new value" of the status, title, categories, featured image, Rank Math and custom fields.
- Destructive operations (always need approval, only a site administrator can approve, drafts included): `fields` in any row would clear a field that had a value on an existing post, or leave a list-type field (repeater, flexible content, gallery, relationship, multi-select, array-type meta) with fewer items. The judgment is the same as in `fields-update`; `clears_fields` in each row of the preview tool lists these fields. Rank Math (including changing robots to `noindex`) does not count as destructive.
- Approval is tied to the matching result: the approval request records whether each row at that time was a create, a skip or an update of which post (including that post's modified time), and for update rows also the current values the row would touch (author, categories, featured image, Rank Math, import key, custom fields) and the fields that would be cleared. If the matching result or these current values change after approval (e.g. after approving "create and publish slug x", someone creates a post with slug x before you resend; the post to be updated was changed after approval; only a custom field value was changed; at approval nothing would be cleared, but now some field would be cleared or shortened), the whole batch is aborted, nothing is written, and `ys_mcp_import_approval_changed` is returned. Preview again with `posts-import-preview`, then send once more (a new approval request is opened).
- Recommendation: import everything as drafts first and check, then publish in one go (with `on_existing: update` and only `import_key` and `status: publish`).
- Rows to be published, scheduled or made private are saved as drafts first; categories, featured image, Rank Math and custom fields are all written, and only at the end is the status changed (so plugins that notify or auto-post to social media on publish see the complete post). When updating a post that is already live, the write keeps the original status, and if the status changes, that is also done last.

## Failures and restoring

- Validation errors (any row): the whole batch does not run, and nothing is written.
- A row fails during execution (e.g. the featured image failed to download, or the write was blocked by another plugin): that row is restored. A newly created post is deleted entirely; an updated one gets back its original title, content, status, categories, featured image, Rank Math and custom fields; images newly downloaded and categories newly created for this row are deleted. Other rows continue as usual.
- When every row fails, the whole call returns an error (everything has been restored).
- Time runs out: the row being processed is restored and marked 「未處理」 (not processed), and it and the rows after it wait for the next call.
- A site runs only one `posts-import` batch at a time; while another batch is running, `ys_mcp_import_busy` is returned, so wait a few seconds and send again.
- After the import lock is obtained, everything is checked again; if it differs from what was seen at validation or approval (e.g. while waiting for the lock another request created the same post, or a post was changed to published), the whole batch is aborted, nothing is written, and `ys_mcp_import_changed` is returned. Preview again before sending.
- The process is interrupted midway (timeout, out of memory): a newly created post carries its import key and a "partially written" marker from the moment it is created, and the batch also records which post it is and when it was created and last modified; the marker is removed only when the whole row has been written. On resend, a post whose marker checks out (the marker was signed by the site, this batch's record is for this very post, and nobody has changed it since the interruption) is treated as not existing: once the import lock is obtained it is first moved to the trash (not deleted permanently; left alone when the site has the trash turned off) and the row is created again, so nothing is duplicated and a half-finished post is not mistaken for an existing one and skipped; `cleaned_partial` in the response lists the posts moved to the trash. Only the post types in this import are cleaned up. For markers that do not check out (not written by the import, changed after the interruption, or with an expired record) and posts interrupted only after being changed to published, scheduled or private, only the marker is removed; the post is left alone and handled as an ordinary existing post.

## WP All Import field mapping

| WP All Import | posts-import |
|---------------|--------------|
| Unique Identifier | `import_key` (`match_by: import_key`) |
| Title | `title` |
| Content | `content` |
| Excerpt | `excerpt` |
| Post Status | `status` |
| Post Dates | `date` |
| Slug | `slug` |
| Author | `author` |
| Taxonomies, Categories, Tags (including the "Parent > Child" hierarchy) | `taxonomies` (`create_missing_terms` corresponds to "create when not found") |
| Images → Featured image (download) | `featured_image.url` (`alt` corresponds to Alt Text) |
| Images → download images in the content | `download_content_images: true` |
| Custom Fields | `fields` |
| Rank Math custom fields such as `rank_math_focus_keyword` | `rank_math.focus_keyword`, `rank_math.title`, `rank_math.description`… |
| Record Matching → Update existing / Skip | `on_existing: update` / `skip` |
| Choose which data to update (update only some fields) | With `on_existing: update`, send only the fields to change |

WP All Import's "delete posts that are not in the source file" is not provided; to delete, use `post-trash`.

## Example

```json
{
  "match_by": "import_key",
  "on_existing": "skip",
  "create_missing_terms": true,
  "rows": [
    {
      "import_key": "source-1024",
      "title": "First post",
      "content": "<!-- wp:paragraph --><p>Content…</p><!-- /wp:paragraph --><!-- wp:image --><figure class=\"wp-block-image\"><img src=\"https://example.com/a.jpg\" alt=\"\"/></figure><!-- /wp:image -->",
      "download_content_images": true,
      "status": "draft",
      "taxonomies": { "category": ["News > World"], "post_tag": ["AI", "WordPress"] },
      "featured_image": { "url": "https://example.com/cover.jpg", "alt": "Cover" },
      "rank_math": { "focus_keyword": "AI news, world news", "title": "%title% %sep% %sitename%", "primary_terms": { "category": "News > World" } }
    }
  ]
}
```

Each row in the result's `results[]` has `status` (`created`, `updated`, `skipped`, `failed`, `not_processed`), `post_id`, `link`, `warnings`, `error` when it failed, and statistics on the images downloaded.
