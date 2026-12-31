# YS MCP: WooCommerce tool pack

> If you are not familiar with WooCommerce concepts (product types, variations, order statuses, refunds, coupons, shipping and tax), read `woocommerce-basics` first.
> To create or update many products at once, import from a CSV file, or publish/unpublish in bulk: read `woocommerce-import`.
> From WooCommerce 10.9 there are also official abilities (`woocommerce/products-query`, `woocommerce/product-create` and others), listed in the "WooCommerce official abilities" group once granted. See `woocommerce-basics` for when to use which. This guide covers only YS MCP's own WooCommerce tools.

## What you can and cannot do

- You can: look up products, orders, coupons and sales summaries; change product copy, stock and prices; **create or update products in bulk, import from a CSV file, change the publishing status in bulk or move products to the trash** (see `woocommerce-import`); add order notes; change order statuses; record a refund on an order; create or edit coupons.
- You cannot: permanently delete products, orders or coupons; **actually return money to a customer**; change payment, shipping or tax settings; change the type of an existing product.
- Ask the user to handle these in the WooCommerce admin. Exception: when the site runs WooCommerce 10.9 or later and an administrator has granted the official abilities, you can create or delete products, change the SKU and publish/unpublish with the official `woocommerce/product-create`, `woocommerce/product-delete` and `woocommerce/product-update` (see `woocommerce-basics`). Refund money still cannot be returned through MCP.

## Tool list

| Tool | Purpose | Risk |
|------|------|------|
| `ys-mcp__woocommerce-products-list` | List products (keyword, status, type, category, stock status, SKU) | Read |
| `ys-mcp__woocommerce-product-get` | Read one product (with a variation summary and `date_modified`) | Read |
| `ys-mcp__woocommerce-orders-list` | List orders (status, customer, date, keyword); personal data is masked | Read |
| `ys-mcp__woocommerce-order-get` | Read one order (items, refunds, the statuses it can move to next) | Read |
| `ys-mcp__woocommerce-order-notes-list` | List order notes | Read |
| `ys-mcp__woocommerce-coupons-list` | List coupons | Read |
| `ys-mcp__woocommerce-coupon-get` | Read one coupon | Read |
| `ys-mcp__woocommerce-reports-sales` | Sales summary for a period (up to 366 days) | Read |
| `ys-mcp__woocommerce-product-update` | Change name, description, short description, categories, tags | Write |
| `ys-mcp__woocommerce-product-stock-update` | Change the stock quantity | Write |
| `ys-mcp__woocommerce-order-note-add` | Add an internal note (not visible to the customer) | Write |
| `ys-mcp__woocommerce-product-price-update` | Change the regular price, sale price and sale period | Needs approval |
| `ys-mcp__woocommerce-order-customer-note-add` | Add a note to the customer (sends an email) | Needs approval |
| `ys-mcp__woocommerce-order-status-update` | Change the order status | Always needs approval |
| `ys-mcp__woocommerce-order-refund-create` | Record a refund (does not return money) | Always needs approval |
| `ys-mcp__woocommerce-coupon-upsert` | Create or edit a coupon | Needs approval |
| `ys-mcp__woocommerce-products-import-preview` | See the result before a bulk import (up to 100 rows) | Read |
| `ys-mcp__woocommerce-products-import` | Create or update products in bulk (up to 50 rows) | Write; counts as destructive when it publishes a product or changes a published one, and then needs approval from a site administrator |
| `ys-mcp__woocommerce-products-import-file` | Import from an Excel (`.xlsx`) or CSV file (runs in the background) | The real run always needs approval from a site administrator (dry_run does not) |
| `ys-mcp__woocommerce-import-job-get` | Check the progress of a background import job and the result of each row | Read |
| `ys-mcp__woocommerce-import-job-cancel` | Cancel a background import job | Write |
| `ys-mcp__woocommerce-products-bulk-status` | Change the publishing status of up to 200 products or move them to the trash | Needs approval; publishing, setting to private, or touching products that are already published can only be approved by a site administrator |

## Queries

- Narrow lists with filters first; each page returns at most 100 items. Fetch the next page only when the returned `has_more` is true.
- Customer personal data is masked by default (surname only for names, domain only for emails, last 3 digits only for phone numbers).
- `order-get` returns the full billing and shipping addresses and the customer note only with `include_pii=true`. **The personal data is sent to the AI service**, so use this only when the user clearly needs it (for example, to verify a shipping address).
- Amounts are always strings (e.g. `"1200"`, `"99.50"`). Currency and tax follow the site settings; do not convert them yourself.

## Products

- Changing copy: `product-update`. Send only the fields to change, and include the `date_modified` returned by `product-get`. Category and tag IDs are a "full replacement"; find them with the core `terms-list` (`taxonomy=product_cat`/`product_tag`).
- Descriptions can contain HTML, but not `<script>`, `<style>`, `on*` event attributes or `javascript:` URLs.
- Stock: with `product-stock-update`, prefer `increase`/`decrease` (they do not conflict with customers checking out at the same time). `set` overwrites and requires `expected_quantity` (the current quantity). Only products or variations with "Manage stock" enabled can be changed.
- Prices: `product-price-update` (needs approval). For a variable product, change the variation; the parent product is rejected. The sale price must be lower than the regular price; an empty string for `sale_price` cancels the sale price.

## Orders

- Before changing a status, call `order-get`: take the current status and put it in `expected_status`; check in `next_statuses` which emails this transition sends and whether it is high risk (for example, cancelled back to processing). Tell the user this before sending.
- You cannot change an order to "Refunded" (use the refund tool), to the trash, or to draft.
- Changing a status triggers emails, stock reduction or restoration, subscription and membership access, and external integrations. It always needs approval from a site administrator.
- Internal notes (`order-note-add`) are not visible to the customer and send no email; `[AI]` is added automatically at the start. Notes to the customer (`order-customer-note-add`) are shown to the customer word for word and emailed to them; the email cannot be recalled, so approval is required.

## Refunds

- `order-refund-create` **only records a refund in WooCommerce; it does not return money** and does not call the payment gateway's refund API. When replying to the user, always make this clear: "The refund has been recorded, but the money has not been returned yet. Please return it to the customer in the payment gateway's admin (or with the gateway refund on the WooCommerce order page)."
- `expected_status` and `expected_refunded_total` (`total_refunded` from `order-get`) are required, to avoid refunding twice.
- `line_items` is optional: use `items[].item_id` from `order-get` as the item ID. If you send it, the item amounts must add up to `amount`. To restock, add `restock_items=true`, and give `qty` for every item.
- When the full amount has been refunded, WooCommerce automatically changes the order to "Refunded" and may email the customer.
- Always needs approval from a site administrator.

## Coupons

- Before creating one, use `search` in `coupons-list` to check whether the code already exists; duplicate codes are rejected.
- Creating requires `code` and `amount` (`discount_type` defaults to `fixed_cart`; `percent` cannot exceed 100). A new coupon can be used immediately.
- Editing requires `coupon_id` and the `date_modified` from `coupon-get`; send only the fields to change.
- Deletion is not provided.

## Approval

- The first call to a tool marked "needs approval" returns "Approval request #N was sent". Tell the user to approve it in the WordPress admin under "Connect AI Assistant → My approval requests" (for accounts whose requests only an administrator can approve, a site administrator approves it under "MCP Console → Approval requests"). After approval, call again with **exactly the same parameters** plus `_ys_approval_id: N`.
- Any difference in the parameters (including lock values) is treated as a new request and creates a new approval request.

## Common responses and what to do

An error response is a piece of explanatory text (the reason and the next step); just follow it. Common ones:

| The response says | Meaning | What to do |
|--------|------|--------|
| "The data was changed after you read it" | The product or coupon was changed after you read it | Call `product-get`/`coupon-get` again and make the change on the latest content |
| 「訂單目前狀態是…不是你帶的 expected_status」 (the order's current status is…, not the expected_status you sent) | The status has already changed | Call `order-get` again and tell the user the current status before deciding |
| 「目前已退…跟你帶的 expected_refunded_total 不一樣」 (…already refunded, which differs from the expected_refunded_total you sent) | Someone may already have made a refund | Call `order-get` again to confirm; do not simply resend |
| 「庫存在你讀取之後變了」 (the stock changed after you read it) | Stock differs from `expected_quantity` | Use `increase`/`decrease` instead, or read again |
| 「不能用這個工具把訂單改成…」 (this tool cannot change the order to…) | The target status is not allowed | For refunds use the refund tool; for the trash or draft, ask the user to use the admin |
| 「沒有權限…（需要 …）」 (no permission… (requires …)) | The bound account lacks permission | Tell the user which permission is needed and ask an administrator to adjust it |
| "Approval request #N was sent" | Approval is needed | Follow the steps under "Approval" above |
