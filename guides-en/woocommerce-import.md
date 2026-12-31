# YS MCP: WooCommerce bulk product creation and import

> Replaces the built-in WooCommerce CSV import, WebToffee and WP All Import. For product concepts (types, variations, prices, stock) read `woocommerce-basics` first; for small changes to a single product use the tools in `woocommerce`.

## Which tool to use

| Situation | Tool |
|------|------|
| You already have the data (conversation, web page, table content), up to 50 products per batch | `woocommerce-products-import-preview` → `woocommerce-products-import` |
| The user has an Excel (`.xlsx`) or CSV file (their own table, a WooCommerce export, a WebToffee export), up to 5000 rows | `spreadsheet-read` to look at the content → `woocommerce-products-import-file` (`dry_run` first) → `woocommerce-import-job-get` |
| Only changing the publishing status or moving to the trash | `woocommerce-products-bulk-status` (up to 200) |

More than 50 products and no file: send in batches of 50 rows (variations of variable products add up to at most 300 per batch).

## Row format (each row in rows = one product)

- Basics: `type` (simple, variable, external, grouped; defaults to simple when creating; the type of an existing product cannot be changed), `name`, `slug`, `status` (defaults to draft when creating), `catalog_visibility`, `featured`, `description`, `short_description`, `purchase_note`, `menu_order`, `reviews_allowed`.
- Identification: `sku`, `global_unique_id` (GTIN/EAN/UPC/ISBN), `import_key` (custom import key, e.g. the source URL), `id`.
- Prices: `regular_price`, `sale_price` (amount strings, e.g. `"1200"`), `sale_from`, `sale_to` (`YYYY-MM-DD`; start = 00:00 that day, end = 23:59:59 that day), `tax_status`, `tax_class`.
- Stock: `manage_stock`, `stock_quantity` (requires `manage_stock: true`), `stock_status`, `backorders`, `low_stock_amount`, `sold_individually`.
- Shipping: `weight`, `dimensions { length, width, height }`, `shipping_class` (slug or name; never created automatically), `virtual`, `downloadable`.
- Taxonomies: `categories`, `tags`, `brands`: term ids or names; categories can be written as a path, `"Clothing > Tops"`. Not found is an error by default (similar names are listed); terms are created automatically only with `create_missing_terms: true` (missing levels in a path are created too). Full replacement.
- Attributes: `attributes: [ { name, options, visible, variation, global } ]`. For a global attribute, use a slug starting with `pa_` (e.g. `pa_color`) or give `global: true`. Global attributes themselves are never created automatically (add them first in the admin under Products → Attributes); their options can be created with `create_missing_terms`.
- If the site uses "WooMP" (好用版擴充, a Taiwanese WooCommerce extension) with "Show variable product options as labels by default" (可變商品規格預設為標籤式) turned on, the import also sets attributes used for variations to the label style; attributes whose style the store has already chosen in the admin are left alone. For products imported earlier that still show a dropdown on the storefront, importing once more with the original `attributes` adds the setting.
- Variations (variable products): `variations: [ { attributes: { Color: "Red" }, sku, regular_price, stock_quantity, image, enabled, fields… } ]`. Existing variations are matched by id → sku → attribute combination; unmatched ones are created; **existing variations not listed are left alone** (not deleted). `default_attributes` sets the default options.
- Links: `upsell_skus`, `cross_sell_skus`, `grouped_skus` (child products of a grouped product): SKUs or `id:PRODUCT_ID`; they can point to SKUs created later in the same batch.
- External products: `external_url`, `button_text`.
- Images: `images: [ { url | attachment_id, alt, title } ]`; the first is the main image. Variations use `image`. URLs are downloaded in the background (a URL already downloaded is reused); on published products the old images stay until the new ones have been downloaded.
- Custom fields: `fields { name: value }` (the field layer: registered meta, module declarations, ACF, JetEngine, and fields opened by a site administrator). Look up names with `fields-schema` (`object_type=post`, `subtype=product`; for variations `product_variation`). Prices calculated by a compute declared in a module are applied to the product as well; if the row also gives a price and it differs from the calculated one, `on_price_conflict` decides (see below).
- SEO: `rank_math { title, description, focus_keywords, robots, advanced_robots, canonical_url, primary_category, breadcrumb_title, pillar_content, facebook_*, twitter_*, rich_snippet, schema }` (same rules as `rankmath`; skipped with a warning when Rank Math is not active).
  - `rich_snippet`: the legacy Rank Math Schema type field (`off`, `product`, `article`…, following the Rank Math options on the site).
  - `schema`: Rank Math structured data, `{ "WooCommerceProduct": { "@type": "WooCommerceProduct", "metadata": { … }, … } }` or an array of schema objects; each must have `@type` and `metadata` (the format Rank Math exports). It is sanitized the way Rank Math stores it and saved as `rank_math_schema_<type>`, replacing any existing schema of the same type completely. `null` for a type deletes that type; `schema: null` for the whole field deletes all Rank Math schema on the product. The approval request lists before → after for each type. Requires Rank Math's "Schema" edit permission.

## Matching and updating only some fields

- `match_by`: `sku` (default), `id`, `global_unique_id`, `import_key`. Rows whose match value is empty are always created (importing again would create duplicate products, so give a SKU or import_key whenever possible).
- `on_existing`: `update` (default) or `skip` (create only; leave existing products alone). `on_missing`: `create` (default) or `skip` (update existing products only).
- `update_fields`: when updating existing products, change only these field groups (newly created products are not affected): `content`, `status`, `identifiers`, `price`, `inventory`, `shipping`, `taxonomies`, `attributes`, `variations`, `linked`, `external`, `images`, `fields`, `rank_math`. Fields on variations are grouped by the same table.
- `on_price_conflict`: when the row gives a regular or sale price, a module's calculation also produces a price, and the two differ, this decides which one to use (the same value written differently, such as `1740` and `1740.00`, does not count as different):
  - `error` (default): the row is invalid, and the message lists both prices.
  - `row`: use what the row (file) gives; the calculated price is not applied, and custom fields are still saved. A row with both the regular price and sale price blank counts as giving no price, so the calculated one is written. When `update_fields` does not include `price`, the selling price is not touched at all (whether or not the row gives a price).
  - `computed`: use the calculated price; the row carries a note of the price originally given.
  - If it is unclear which one to use, ask the user first. If the user brings a file previously imported with another plugin and wants to sell at the prices in the file, use `row`. When `row` or `computed` is chosen, the approval request says so.
- Optional optimistic lock: include `expected_modified` (the `date_modified` from `product-get`) in the row; if the product has been changed since, that row is not written.

## Approval

- `products-import`: if any row would become published (publish, private) or change a product that is already published (including scheduled) → the batch counts as a destructive operation, needs approval, and **can only be approved by a site administrator** (anyone else who clicks Approve under "Connect AI Assistant → My approval requests" is refused; ask that person to tell a site administrator to approve it under "MCP Console → Approval requests"). If it only creates or changes drafts and pending products → it runs directly.
- When approval is needed (or an administrator set the grant to require approval), **no approval request is created if any row is invalid**: fix it with preview until there are no errors. When approval is not needed, invalid rows return errors and the other rows are written as usual.
- An approval request is bound not only to the parameters but also to the match result of each row at preview time (create or update, which product and variation, and its modified time then). On execution after approval, matching is done again. Any row that no longer matches (the product was changed or deleted after approval, or another product took the same SKU) is not written and returns 「核准之後這一列比對到的商品變了…請重新預覽並送核准」 (the product matched by this row changed after approval… preview again and resubmit for approval); the other rows are written as usual.
- Each row succeeds or fails on its own. If a row fails halfway, the whole row is rolled back (only the fields this row really changed: product, variations, taxonomies, fields and SEO return to what they were, and newly created items are deleted; stock deducted by customers ordering at the same time is not overwritten), without affecting other rows. If the process is interrupted while writing a row (timeout, out of memory), a half-created product carries a signed marker and the job records it too. Before the next import they are checked: those that pass (marker, job and creation time all match, and nobody has changed the product since) are moved to the **trash** (not permanently deleted); for those that do not pass, only the marker is removed and the product stays. An existing product that was half-changed is not rolled back automatically; the result marks it as failed and asks you to check that product.
- The real run of `products-import-file` always needs approval, and only a site administrator can approve it (`dry_run` does not need approval). In the background, each row is likewise compared with the result at approval time; rows that do not match are marked failed and not written.
- `products-bulk-status`: changing to published (publish) or private (private), or any product that is currently published, private or scheduled → always needs approval, and only a site administrator can approve it (even if the grant is set to automatic; you cannot get around this by "creating drafts first and then publishing in bulk"). Changing only between draft, pending and trash → follows the grant setting (needs approval by default).

## Importing Excel and CSV files

1. Put the file in the media library (`attachment_id`) or give a URL (`url`, public URLs only). Accepts `.xlsx`, `.csv`, `.txt`, `.tsv`; CSV encoding is detected automatically by default (UTF-8, otherwise treated as Big5).
   - Simplest approach: ask the user to upload the file in the admin under "Media → Add New Media File", then find the ID with `media-list` (`search` with the file name, or `mime_type: "text/csv"`, `"application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"`). If you already have the file content and it is smaller than about 750 KB, you can also send it with `media-upload`.
   - Files in the media library have a public URL. If the file contains data such as costs or purchase prices, remind the user to delete it from the media library after the import is finished.
   - Look at the worksheets, column names and first rows with `spreadsheet-read` first, and confirm the column mapping with the user (for the store's own table use `format: "custom"` with `mapping`).
2. `dry_run: true`: returns `total_rows` (the number of products after variations are merged into their parent products), `file_hash`, the recognized and ignored columns, an estimate for the whole file (create/update/skip), and the parsed result and before → after of the first 20 rows. `estimate.invalid_in_preview` is how many of the first 20 rows are invalid and will not be written. **Tell the user about the ignored columns and the errors first.** If nothing in the file can be written (all rows skipped or invalid), no approval request is created and the reason is given directly.
3. Real run: the same parameters without `dry_run`, plus `expected_rows` and `file_hash` → approval → returns `job_id` and runs in the background in segments. Rows after the first 20 are validated one by one only during execution; invalid ones are skipped and recorded in the results.
4. `woocommerce-import-job-get`: `status` (queued, running, done, cancelled, failed), `progress`, image download progress and failure reasons, and the result of each row. `next` says how things stand and roughly how much longer it will take; pass it on to the user and do not keep polling. Results are paged with `cursor`; by default only rows with errors or warnings are listed (`only: all` lists every row); `next_cursor` is null at the end. The job is done only when all images have been downloaded (when everything is written and all images are handled but the status has not changed yet, it shows 「收尾中」 (finishing up), and the background job changes it to done).
5. To stop: `woocommerce-import-job-cancel` (products already written stay).

- `.xlsx`: when there are several worksheets, choose one with `sheet`; otherwise the first visible one is used. If the column names are not in the first row, the row is found automatically; if it finds the wrong one, set `header_row` (the row number on the left in Excel). The worksheet and header row used are shown in the `dry_run` result and on the approval request; **the real run must send the same `sheet` and `header_row`**. The first items in `warnings` are things to note about the file (error values, formulas without a stored result, hidden rows, merged cells, barcodes longer than 15 digits…); tell the user about them.
- Numbers in `.xlsx` use the stored value (without currency or thousands separators) and dates are `YYYY-MM-DD`, giving the same result as importing the same data as CSV. Images placed inside the file cannot be read; the image column needs URLs or media IDs.
- "Row N" (第 N 行) in row results and error messages is the row number on the left in Excel for `.xlsx`; for CSV it is the physical line number in the file (when cells contain line breaks, one record spans several lines, and the number is the line where that record starts), so it matches what you see in a text editor.
- A background job remembers the AI assistant that created it: if that assistant is revoked, disabled or expired, the job is cancelled automatically at the start of the next segment and the reason is written in the results.
- Job records are stored in YS MCP's own data table (not in the WordPress options table) and removed 7 days after completion.

By default a blank cell = no change (it is cleared only with `empty_cells: clear`). With `clear`, if an `.xlsx` contains error values, formulas without a stored result, images placed in cells, or blanks covered by merged cells, the whole file is blocked first and the cells are listed, so that existing product data is not cleared by mistake. In number, price and date columns, `null` also counts as blank. The status column accepts codes (`publish`) and Chinese or English labels (`已發佈` (published), `草稿` (draft), `待審` (pending), `私人` (private), `Published`…). Downloadable file columns are not supported.

If the file has an ID column use `match_by: "id"`; if it has SKUs use `sku`. **Rows with neither create a new product on every import**, so do not import the same file twice.

When there are more focus keywords than the site's limit (5 only on the free version of Rank Math; 100 on PRO), rows from a file are saved as in the file with a warning; rows you send directly (`products-import`) are blocked when over the limit.

### format: woocommerce (built-in WooCommerce export)

Column names are recognized in English or in the site language's translation. `Type` (`variation` rows attach to the parent product through `Parent`: `id:123` or the parent SKU), `Published` (1 published, 0 draft, -1 private), `In stock?`, `Stock` (blank = stock not managed), `Categories` (comma-separated, `Parent > Child`; write a comma inside a name as `\,`), `Images` (comma-separated URLs; URLs from this site's media library reuse the original attachment), `Attribute N name/value(s)/visible/global/default`, `Upsells`, `Cross-sells`, `Grouped products`, `Brands`, `Meta: field`.

### format: webtoffee (WebToffee export)

`post_title`, `post_status`, `post_content`, `post_excerpt`, `sku`, `regular_price`, `stock`…; `tax:product_cat`/`tax:product_tag`/`tax:product_brand` (separated by `|`, `Parent > Child`), `tax:product_type` (`variation` rows attach to the parent product through `parent_sku` or `post_parent`), `tax:product_visibility`; `attribute:pa_color` (options separated by `|`), `attribute_data:pa_color` (`position|visible|used for variations`), `attribute_default:`; `meta:attribute_pa_color` on variations; `images` (`URL ! alt : text ! title : text | next image`; URLs from this site's media library reuse the original attachment; when a URL has no file name, such as an image host's `…/public`, a title made of letters and digits is used as the file name); `meta:field`.

### format: custom (your own table)

`mapping: { "column name": "row format field" }`. The example below is for a Taiwanese store's Excel file with Chinese column names: 商品編號 (product number), 品名 (product name), 售價 (price), 分類 (category), 圖片 (images), 原幣價格 (price in original currency), SEO標題 (SEO title), 顏色 (color), 父商品 (parent product), 備註 (remarks). Always write the column names exactly as they appear in the file:

```json
{ "format": "custom", "list_separator": "|", "match_by": "sku",
  "mapping": { "商品編號": "sku", "品名": "name", "售價": "regular_price", "分類": "categories",
               "圖片": "images", "原幣價格": "fields.source_price", "SEO標題": "rank_math.title",
               "顏色": "attribute.顏色", "父商品": "parent", "備註": "skip" } }
```

Rows with `parent` (the parent SKU or `id:ID`) are variations. `attribute.NAME` is a value on variation rows and a list of options on product rows.

When the table has a stock quantity but no "manage stock" column, mapping `stock_quantity` alone is enough (1.6.0): rows with a number (including 0) also turn on stock management, blank rows are left alone, and variation rows work the same way. When `manage_stock` is mapped, that column is followed.

Exception: **the product row** of a product with several variations. Stock is counted on each variation, so a product-level stock quantity is not written (writing 0 would make the whole product out of stock). If a number other than 0 was entered, `warnings` says how many products were not written. If product-level stock is really wanted, ask the user to add a "manage stock" column and map it to `manage_stock`.

Several values in one cell (categories, tags, images, attribute options) are split by `list_separator`, `|` by default. If the table uses another separator, `warnings` says which column and which separator it seems to use. If you do not change it, `上衣、外套` ("tops, jackets", separated by the Chinese enumeration comma 、) becomes a single category.

Column names used in `mapping` must not be duplicated in the file (it would be unclear which column to use, so the whole file is not imported); duplicates among unmapped column names do not matter. A cell containing only spaces (including full-width spaces) counts as blank.

How values can be written in the table (1.6.0; only `format: custom`):

| Column | Accepted | Not accepted (the row reports an error, and the message says how to fill it in) |
|----|----|------|
| Prices | `1200`, `1,200`, `NT$1,200`, `$80`, `80元` (NT$80) | `1,20`, `100 起` (from 100) |
| Stock, sort order, low stock threshold | `1,200`, `5.00` | `10.5`, `約 20` (about 20) |
| Weight, length, width, height | `1.5`, `1,200` | With units: `500g`, `10 cm` |
| Sale start and end | `2027-01-31`, `2027/1/31`, `2027年1月31日` (year-month-day in Chinese); a time may follow | `1/31/2027` (month and day are ambiguous) |
| Yes/no columns such as featured, manage stock, virtual… | 是／否 (yes/no), Y/N, 啟用／停用 (enabled/disabled), 開／關 (on/off), 1/0 | Anything else |
| `stock_status` | 有貨, 有庫存, 尚有庫存, 現貨 (all "in stock"); 缺貨, 無庫存, 沒有庫存, 售完, 完售 (all "out of stock" or "sold out"); 可延期交貨, 允許延期交貨 (both "on backorder") | 預購 (pre-order; stores mean different things by it, so ask the user) |
| `backorders` | 是／否 (yes/no), or the three options in the WooCommerce admin (allow; do not allow; allow, but notify customer) | Anything else |

- A sale price of 0, or equal to the regular price, is treated as no sale price (any existing sale price on the product is removed). A sale price higher than the regular price still reports an error.
- A new product row without a type that has variations under it is created as a variable product. If the product already exists on the site and is not a variable product, an error is reported: change the product type to variable in the admin first, then import.
- If there is only a low stock threshold or a backorder setting and the product does not manage stock, WooCommerce cannot store those two columns. The row's warning says "not saved: the product does not manage stock"; a stock quantity is needed first. **Tell the user.**

How many rows are affected by the cases above is written in the `dry_run` `warnings`. The woocommerce and webtoffee formats import the file as is, without these conversions; the number of rows with a sale price of 0 is written in `warnings`, and you must ask the user whether they really want to sell at 0.

### Where meta columns go (woocommerce and webtoffee formats)

- `rank_math_*` → `rank_math`: `rank_math_rich_snippet` → `rich_snippet`, `rank_math_schema_<type>` (e.g. `rank_math_schema_WooCommerceProduct`, where the cell holds the PHP-serialized data or JSON exported by Rank Math) → `schema.<type>`, written the way Rank Math stores it after the type is validated (scores calculated by Rank Math itself, OG images, `rank_math_shortcode_schema_*` and so on are skipped).
- Recognized by the field layer → `fields`: matched by the meta key where the field is really stored (`storage` of each field in `fields-schema`), not by field name, and then written using the field name.
- ACF field groups that appear only for certain product categories or types: they are not visible for a new product, so each row is matched again based on that product (and the category and type planned in that row).
- `_ys_mcp_import_key` → `import_key`.
- Anything else is skipped with a warning. To import it, ask a site administrator to open it under "MCP Settings → Custom fields", or register it as meta with `show_in_rest`, or declare it in a module, ACF or JetEngine.

## Export → change prices → import back (price update template)

1. The user exports from the admin with WooCommerce (or WebToffee), selecting only the ID, SKU and price columns, edits the prices and saves the file (CSV or `.xlsx`).
2. `products-import-file`: `match_by: "sku"` (or `id`), `on_missing: "skip"`, `update_fields: ["price"]`, `dry_run: true` → check before → after and the estimate.
3. Real run (it changes published products, so approval is needed) → check the results with `import-job-get`.

Without a file, you can use `products-import` directly, 50 rows at a time: `rows: [ { sku, regular_price, sale_price } ]` + `update_fields: ["price"]`, `on_missing: "skip"`.

## Equivalents for WebToffee / WP All Import

| Setting there | Here |
|------------|------|
| Match existing products by ID/SKU | `match_by: id`/`sku` |
| Skip if found (create only) | `on_existing: skip` |
| Update only, do not create | `on_missing: skip` |
| Choose which data to update | `update_fields` |
| Unique identifier (WP All Import) | `import_key` + `match_by: import_key` |
| Create categories automatically | `create_missing_terms: true` |
| Download images | `images[].url` (downloaded in the background) |
| Custom fields/ACF | `fields` |
| Write prices as in the file, whatever the custom fields calculate | `on_price_conflict: "row"` |
| Rank Math fields | `rank_math` (`meta:rank_math_*` in a CSV is converted automatically) |
| Scheduled import, Cron | Not provided: each run is triggered by the AI or the user |

## Common responses and what to do

| The response says | What to do |
|--------|--------|
| 「有 N 列不合格，這批要核准，所以整批不開單」 (N rows are invalid; this batch needs approval, so no approval request is created for any of it) | Fix them according to `details.rows`, or remove those rows and resend |
| 「核准之後這一列比對到的商品變了…」 (the product matched by this row changed after approval…) | The product was changed after approval: preview again, show the user the new before → after, then resubmit for approval |
| 「上次處理這一列時程序中斷…」 (the process was interrupted while handling this row last time…) | That row was interrupted partway: the message lists half-created products moved to the trash (if none are listed, there is no record of how far it got). For updates, check the product with `product-get`, then resend only that row |
| "fields: the values in this row differ from the values calculated by the custom fields…" | Ask the user whether to use the price in the file or the calculated price, then resend with `on_price_conflict: "row"` or `"computed"`. Do not edit the prices in the file yourself to make them match |
| 「找不到分類…（名稱相近：…）」 (category not found… (similar names: …)) | Use the correct name, or add `create_missing_terms: true` (ask the user first) |
| "The site has no global attribute…" | Ask the user to add the attribute in the admin first, or remove `global` to use a custom attribute |
| "…is already used by product #N" | Duplicate SKU, GTIN or import_key: use another one, or match and update instead |
| 「file_hash 對不上」 (file_hash does not match) / 「expected_rows 是…」 (expected_rows is…) | The file was replaced: run `dry_run` again |
| 「找不到這個匯入工作」 (import job not found) | The job has expired (removed 7 days after completion) or was not created by this account |
