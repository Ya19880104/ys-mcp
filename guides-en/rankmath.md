# Rank Math SEO guide

## Tools

| Tool | Purpose | Notes |
|---|---|---|
| `ys-mcp__rankmath-post-seo-get` | Read a post's SEO settings | Each field is marked with `source`: `meta` = customized on this post, `template` = site-wide template, `default` = default. The returned `hash` is the lock value needed for writing. `seo_score` is Rank Math's SEO score (read-only). |
| `ys-mcp__rankmath-post-seo-update` | Change title, description, focus keywords, breadcrumb title, pillar content, primary terms | Send only the fields to change; `reset` clears a field back to the site-wide template or default. |
| `ys-mcp__rankmath-post-indexing-update` | Change robots, canonical | Destructive; confirm with the user before running. |
| `ys-mcp__rankmath-post-schema-get` | Read structured data | Available only when Rank Math's Schema module is on. `blocks` lists the FAQ and HowTo blocks in the content. |
| `ys-mcp__rankmath-post-schema-update` | Change or add structured data | Same as above. |
| `ys-mcp__rankmath-post-schema-delete` | Delete one structured data entry | Same as above; destructive, always requires approval. |
| `ys-mcp__rankmath-term-seo-get` | Read the SEO settings of a term (category, tag, product category, custom taxonomy…) | Give `taxonomy` and `term_id` (find them with `terms-list`). For `source`, `template` means the taxonomy template. |
| `ys-mcp__rankmath-term-seo-update` | Change a term's title, description, focus keywords, breadcrumb title, robots, advanced robots, canonical | Pass the `hash` from `term-seo-get`; changing robots, advanced robots or canonical always requires approval. |
| `ys-mcp__rankmath-author-seo-get` | Read the SEO settings of an author's archive page | Give `user_id` (find it with `users-list`). |
| `ys-mcp__rankmath-author-seo-update` | Change an author archive's title, description, focus keywords, breadcrumb title, robots, advanced robots, canonical | Pass the `hash` from `author-seo-get`; changing robots, advanced robots or canonical always requires approval. |
| `ys-mcp__rankmath-social-get` | Read social sharing settings (Facebook, X) | Give one of `post_id`, `taxonomy` + `term_id` (term) or `user_id` (author page). |
| `ys-mcp__rankmath-social-update` | Change the Facebook and X title, description and image | Pass the `hash` from `social-get`; requires Rank Math's "On-Page Social Settings" capability. |

## Terms (term archives)

- Taxonomies you can work with: those for which Rank Math shows SEO fields on the edit screen (taxonomies visible on the front end, minus those with "Add SEO Controls" turned off for that taxonomy under Rank Math → "Titles & Meta" and those that are excluded), plus the front-end public taxonomies that have always been available, such as categories, tags and product categories. Custom taxonomies of custom post types can be changed as long as Rank Math shows SEO fields for them. A taxonomy that does not exist, is not public on the front end or is not allowed returns `taxonomy_not_allowed`, and the message lists the available taxonomies.
- `rank_math_metabox: false` in `term-seo-get` means the Rank Math admin does not show SEO fields for this taxonomy; values you write are still used on the front end, they just cannot be seen on the edit screen.
- The rules for title, description and focus keywords are the same as for posts (variables, length, plain text).
- `robots` only accepts `index`, `noindex`, `follow`, `nofollow`, `noarchive`, `noimageindex`, `nosnippet`, and cannot contain opposite values at the same time; to go back to the taxonomy template or site-wide settings use `reset: ["robots"]`.
- `advanced_robots` uses the same format as for posts: `{"max-snippet": 160, "max-video-preview": -1, "max-image-preview": "large"}`; send only the keys to set. `-1` = no limit, `max-snippet: 0` = show no snippet; `max-image-preview` can only be `none`, `standard` or `large`. To go back to the taxonomy template or site-wide settings use `reset: ["advanced_robots"]`. When robots has `noindex` or `nosnippet`, Rank Math does not output advanced robots (the tool returns an `advanced_robots` warning).
- `canonical_url` can only be a URL of this site; to clear it use `reset: ["canonical_url"]`.
- Changing robots, advanced robots or canonical requires Rank Math's "On-Page Advanced Settings" capability, and always creates an approval request (which lists "before → after" for each field).

## Author archives

- `author-seo-get` takes `user_id` and returns the author archive's title, description, focus keywords, breadcrumb title, robots, advanced robots and canonical; for `source`, `template` means the author archive settings under Rank Math's "Titles & Meta → Authors". Personal data such as email is not returned.
- Field rules are the same as for terms (length, plain text, how to write robots and advanced robots, `reset`); an unset canonical = the author page URL, an unset breadcrumb title = the display name.
- You must be able to edit that user (WordPress edit_user) and also have the Rank Math capability: changing title, description, focus keywords or breadcrumb title requires "On-Page General Settings"; changing robots, advanced robots or canonical requires "On-Page Advanced Settings" and always creates an approval request.
- **When Rank Math's author archives are off (Titles & Meta → Authors → Author Archives disabled): reading works, writing is rejected** (`author_archive_disabled`). In this state Rank Math redirects author pages to the homepage and does not show the author's SEO fields, so anything written would not be used on the front end. `author_archive.enabled` and `note` in `author-seo-get` describe the current state; to make changes, ask the user to turn on author archives in Rank Math first.
- Writing is also rejected (`author_metabox_off`) when the author's SEO fields are off (Titles & Meta → Authors → Add SEO Controls); Rank Math itself does not accept them either.
- When this user has no published posts, WordPress returns a 404 for the author archive: the settings can still be written, but they are visible on the front end only once there are posts (`notes` and the `no_posts` warning remind you).
- Changing robots or canonical clears Rank Math's author sitemap cache.

## Workflow

1. First `post-seo-get`: see which fields use the template and which are customized; `rendered` is the text that will actually appear in search results after variables are expanded.
2. Write the title and description: preferably keep the variables (e.g. `%title% %sep% %sitename%`). To go back to the site-wide template use `reset: ["title"]`; **do not write the expanded text back** — once it is fixed text, this post will not follow when the site name or template changes later (the tool returns a `frozen_template` warning).
3. Recommended length: title 50–60 characters, description 120–160 characters (about half of each for Chinese); the upper limits are 120 characters for the title and 320 for the description. The maximum number of focus keywords follows the site's Rank Math (5 with only the free version, 100 with PRO; going over is blocked and the limit is stated); the first one is the primary keyword.
4. Plain text only: HTML tags are removed and line breaks become spaces.

## Social sharing (Facebook, X)

- For fields that are not set, the front end automatically uses something else: the share title uses the SEO title, the share description uses the SEO description, and the share image uses the featured image (terms use the site-wide default share image). Set them only when you want something different from the search results.
- Images take a Media Library image ID (find it with `media-list`); 1200×630 is recommended, and one that is too small returns a `small_image` warning.
- By default X reuses Facebook's title, description and image (`twitter_use_facebook` not set = reuse). For X to use its own values, send `twitter_use_facebook: false` along with them; if you change only X fields without turning off reuse, the tool warns that the front end will not use them.
- Card type (`twitter_card_type`) is available for posts only: `summary_large_image` = large image, `summary` = small image.
- Author pages (`user_id`): the front end uses the Facebook title, description and image. But for "whether X reuses Facebook" on author pages, Rank Math does not look at this user's setting (it reads the setting of a post on the page, which is usually reuse), so X's own title, description and image will mostly not be used on the front end (the tool returns an `author_page` warning). The sharing settings of author pages cannot be changed while Rank Math's author archives are off.
- Platforms such as Facebook and LINE cache shared content, so changes may only be visible after a while or after using the platform's debugging tool to fetch it again.

## Breadcrumb title, pillar content, primary terms

- `breadcrumb_title`: the name shown in breadcrumbs; not set = the post title (for terms = the term name). You can set a shorter one when the title is long.
- `pillar_content: true`: marks the post as pillar content; Rank Math's internal link suggestions will recommend it first.
- `primary_terms`: when a post has several categories, specifies which one is primary, e.g. `{"category": 12}`, or `{"product_cat": 30}` for products. Only terms already assigned to this post can be chosen (assign them first with `terms-assign`); `0` clears it. `primary_terms` in `post-seo-get` lists, for each selectable taxonomy, the current primary term, the terms assigned to this post, and whether Rank Math breadcrumbs and URLs use this taxonomy (`used_by_rank_math`). When URLs contain the category (e.g. `/%category%/%postname%/`), changing the primary category changes the URL.
- The selectable taxonomies follow the Rank Math edit screen: the hierarchical taxonomies of this post type (including custom taxonomies of custom post types), plus the one set as "Primary Taxonomy" for that post type under Rank Math → "Titles & Meta". `used_by_rank_math` is true only for the one set as "Primary Taxonomy"; when it is set to "None", all are false (Rank Math does not use a primary term).

## SEO score

- `seo_score` in `post-seo-get` is the SEO score (0–100) calculated on the Rank Math edit screen; `null` if it was never calculated.
- Read-only: the score is calculated when saving on the Rank Math edit screen, and changing the title, description or content through MCP does not recalculate it. For a new score, ask the user to open the post on the edit screen and save it again. The score is only a reference; do not rewrite real content for the sake of the score.

## Structured data

- Change an existing entry: give `meta_id`; fields in `data` overwrite the original values. `metadata` can only change `title` and `isPrimary`; `@type` cannot be changed.
- Add a built-in type: give `type` without `meta_id`. The available types follow the schema templates of Rank Math's free version:
  - Articles: `Article`, `BlogPosting`, `NewsArticle`
  - Events: `Event`, and the subtypes `BusinessEvent`, `ChildrensEvent`, `ComedyEvent`, `DanceEvent`, `DeliveryEvent`, `EducationEvent`, `ExhibitionEvent`, `Festival`, `FoodEvent`, `LiteraryEvent`, `MusicEvent`, `PublicationEvent`, `SaleEvent`, `ScreeningEvent`, `SocialEvent`, `SportsEvent`, `TheaterEvent`, `VisualArtsEvent`
  - Others: `Book`, `Course`, `JobPosting`, `MusicGroup`, `MusicAlbum`, `Person`, `Product`, `Recipe`, `Restaurant`, `Service`, `SoftwareApplication`, `VideoObject`
  - Already available in earlier versions: `FAQPage`, `LocalBusiness`
- When adding, leaving out fields that the Rank Math template marks as required (e.g. `name` and `url` for Book, `name` and `startDate` for Event, `title` for JobPosting) returns a `missing_fields` warning; it is still written, but search engines may not recognize it. Fields can use Rank Math variables (e.g. `%seo_title%`, `%date(Y-m-d)%`).
- Custom JSON-LD is not accepted; structured data for products (WooCommerce, EDD) is generated automatically by Rank Math from the product data, so there is no need to add it.
- A post can have only one primary (`isPrimary`) entry; to change the primary one, first set the original entry to false.
- FAQ questions and answers must match what is actually on the page (`mainEntity` is an array, each item `{"@type":"Question","name":"Question","acceptedAnswer":{"@type":"Answer","text":"Answer"}}`).
- When a post has no custom entries, the front end uses the default type from Rank Math's site-wide settings; adding an entry changes the output.

### FAQ and HowTo blocks

In Rank Math's free version, HowTo (and the FAQ block) is not a structured data entry but a block in the content: the block attributes generate the JSON-LD. Giving `type: "HowTo"` to `post-schema-update` returns `schema_block_type` and asks you to use the block instead. `blocks` in `post-schema-get` lists these two kinds of blocks in the content and how many questions/steps they will output.

- Insert them with `block-insert` (first get `content_hash` with `blocks-get`); change the content with `block-update`.
- Only blocks at the top level, or inside `core/group`, `core/columns` or `core/column`, output JSON-LD; Rank Math does not output it for blocks inside other containers.
- FAQ block: each question in the `questions` attribute is `{"id","title","content","visible"}`; only those with a question, an answer and `visible: true` are output. The block HTML must match the attributes:

```html
<!-- wp:rank-math/faq-block {"questions":[{"id":"faq-q-1","title":"Question","content":"Answer","visible":true}]} -->
<div class="wp-block-rank-math-faq-block"><div class="rank-math-faq-item"><h3 class="rank-math-question">Question</h3><div class="rank-math-answer">Answer</div></div></div>
<!-- /wp:rank-math/faq-block -->
```

- HowTo block: each step in the `steps` attribute is `{"id","title","content","visible"}`, and you can also give `description`; only those with `visible: true` are output:

```html
<!-- wp:rank-math/howto-block {"description":"Description","steps":[{"id":"howto-step-1","title":"Step one","content":"Do this first","visible":true}]} -->
<div class="wp-block-rank-math-howto-block"><div class="rank-math-howto-step"><h3 class="rank-math-howto-title">Step one</h3><div class="rank-math-howto-content">Do this first</div></div></div>
<!-- /wp:rank-math/howto-block -->
```

- When a post already has an FAQ block, do not add an `FAQPage` entry as well, or the same post will have two FAQs.

### Deleting an entry

- `post-schema-delete` takes the `meta_id` and `hash` from `post-schema-get`; it deletes only that entry of this post and leaves the others alone. A `meta_id` from another post returns `schema_not_found`.
- Destructive; always creates an approval request (listing the type, title and fields to be deleted). Deletion cannot be undone.
- It deletes the way the Rank Math admin does: it also clears that entry's shortcut and sets this post's `rank_math_rich_snippet` to `off`. After everything is deleted, the front end does **not** go back to the site-wide default type; to output structured data again, add an entry. Deleting the primary entry returns an `isPrimary` warning, and deleting the last entry returns a `no_schema` warning.
- FAQ and HowTo blocks in the content are not deleted with this tool; use the block tools.

## Indexing and canonical

- `robots`: `index`/`noindex`, `follow`/`nofollow`, optionally with `noarchive`, `noimageindex`, `nosnippet`; `[]` goes back to the site-wide settings.
- `noindex` makes a page disappear from search engines, and recovering means waiting to be indexed again. Do not set `noindex` on the homepage, product pages or main service pages; the homepage is rejected outright.
- `canonical_url` can only be a URL of this site; an empty string = clear. Pointing it to another page transfers this page's ranking there.
- The bound account needs Rank Math's "On-Page Advanced Settings" capability (editors usually do not have it).

## Multilingual sites

Rank Math stores the original text; the SEO text for each language is in the translation plugin's dictionary, and changing the original does not automatically change the translations.

## Common responses and what to do

| Response | Meaning | What to do |
|---|---|---|
| `content_changed` | Changed after you read it (or `expected_hash` is wrong) | Call the corresponding read tool again (`post-seo-get`, `post-schema-get`, `term-seo-get`, `author-seo-get`, `social-get`) to get the new `hash` |
| `taxonomy_not_allowed` | The taxonomy does not exist, is not public on the front end or is not allowed | Use one of the available taxonomies listed in the message; for a taxonomy without Rank Math SEO fields, ask the user to turn them on in Rank Math first |
| `author_archive_disabled` | Rank Math's author archives are off | Reading works; to make changes, ask the user to turn on author archives in Rank Math first |
| `author_metabox_off` | Rank Math's author SEO fields are off | Ask the user to turn on "Add SEO Controls" in Rank Math |
| `user_not_found` | This user was not found | Find the ID with `users-list` |
| `schema_type` | This type cannot be added | Use a type listed under "Structured data"; to change an existing entry, give `meta_id` |
| `schema_block_type` | HowTo is a block, not an entry | Insert a HowTo block with `block-insert` |
| `schema_not_found` | This post has no such `meta_id` | Run `post-schema-get` again |
| `missing_fields` (warning) | Fields required by the Rank Math template are missing | Add the fields |
| `readback_failed` | The read-back after writing did not match, so it was restored | Another plugin may have rewritten it; tell the user |
| `frozen_template` (warning) | The value sent equals the expanded template | Use `reset` instead |
| `too_long` (warning) | Longer than the recommended length | Shorten it |
| `not_writable_status` | The post's status does not allow changes (e.g. in the trash) | Tell the user |
| `not_a_post` | Not a WordPress post (e.g. when YS CART products are not posts) | Not applicable to this kind of content |
| Approval request number | Requires administrator approval | Tell the user the number; after approval, resend with the same parameters plus `_ys_approval_id` |
