---
name: woocommerce-basics
description: Introduction for AIs new to WooCommerce, covering product types, attributes and variations, prices and sale prices, stock and SKUs, product categories, order statuses, refunds, gateways, coupons, shipping and tax, how YS MCP tools map to the official WooCommerce abilities, and pitfalls.
applies_to:
  packs: [woocommerce]
  post_types: [product, product_variation, shop_order, shop_coupon]
  abilities: [woocommerce/products-query, woocommerce/orders-query, woocommerce/product-create, woocommerce/product-update, woocommerce/product-delete, woocommerce/order-update-status, woocommerce/order-add-note]
---
# WooCommerce basics (for AI)

> This is a shared-layer skill bundled with YS MCP (`woocommerce-basics`), provided only when the site has WooCommerce. The site owner can override it with a file of the same name in `wp-content/ys-mcp-skills/`.
> Full tool parameters and rules are in the `woocommerce` guide. This guide covers the concepts, the tool for each concept, and when to use which.
> **If the site's store runs on YS CART (tool names `ys-mcp__yscart-*`), it is not WooCommerce: do not use this guide; read the `yscart` guide instead.**
> In the "WooCommerce official abilities" section, the list response convention, the 10.9 loading conditions and the category convention are based on woocommerce/agent-skills (github.com/woocommerce/agent-skills, `skills/abilities-api-implement/references/`, commit `89cc969d2273`, GPL-2.0-or-later, Copyright (C) 2026 WooCommerce Contributors); the ability list, parameters and YS MCP default modes are the results of testing on WooCommerce 10.9.1. The rest was written by YS MCP.

## Remember first

1. **Amounts are always strings**, without a currency symbol or thousands separators: `"1200"`, `"99.50"`. Currency, number of decimals and whether tax is included follow the site settings; do not convert them yourself.
2. **Recording a refund is not returning money**: YS MCP only records a refund in WooCommerce; it does not tell the payment gateway to return money to the customer.
3. **Changing an order status sends emails and moves stock**, and sent emails cannot be recalled; that is why it always needs administrator approval.
4. **The price and stock of a variable product are on its variations**, not on the parent product.
5. **Products, orders and coupons are not posts**: do not use post tools such as `posts-list` or `post-update`; use the store tools listed below.
6. Read before you write: send back the `date_modified`, current status and amount already refunded that you read as lock values, so the change is blocked if someone else made a change in between.

## Product types

| Type | Slug | Description | `product_type_alias` in the official abilities |
|---|---|---|---|
| Simple product | `simple` | One price, one stock. Can be marked "Virtual" (no shipping) and "Downloadable" (gives download files after purchase) | `physical` (needs shipping), `virtual` (no shipping, no download), `digital` (virtual or downloadable) |
| Variable product | `variable` | A product with options to choose from (color, size); each combination is a variation | None (the official abilities cannot create or change variable products or variations) |
| Grouped product | `grouped` | Several separate products sold together on one page; it has no price of its own | `grouped` (`grouped_products` takes the child product IDs) |
| External product | `external` | The button links to another site to buy (affiliate marketing); no checkout on this site | `affiliate` (`external_url`, `button_text`) |

- `ys-mcp__woocommerce-products-list` can filter by type, category, stock status and SKU; `ys-mcp__woocommerce-product-get` reads one product (variable products include a variation summary).

## Attributes and variations

- An attribute is a product option, such as color or size. It can be a global attribute shared across the site (a taxonomy whose name starts with `pa_`, e.g. `pa_color`) or a custom attribute on a single product.
- A variable product combines the attributes marked "Used for variations". Each combination is a variation (post type `product_variation`) with its own price, stock, SKU and image.
- The parent product's price is a range calculated from its variations (e.g. NT$300–500) and cannot be changed directly. Passing a parent product ID to `ys-mcp__woocommerce-product-price-update` is rejected; pass a variation ID (found in the variation summary of `product-get`).
- Stock can be managed on each variation or centrally on the parent product, depending on the product's settings.

## Prices and sale prices

- Regular price `regular_price`, sale price `sale_price`; a sale price can have a period (start and end dates). WooCommerce works out the actual selling price from the two.
- The sale price must be lower than the regular price; an empty string for `sale_price` cancels the sale price.
- Tool: `ys-mcp__woocommerce-product-price-update` (needs approval).
- Changing a price affects customers who have the product in their cart or are checking out (checkout uses the new price), and may stack with the rules of promotion plugins. Confirm the scope with the user before changing.

## Stock and SKUs

- The SKU is a unique code for each product or variation; duplicates are rejected.
- There is a stock quantity only when "Manage stock" (`manage_stock`) is enabled. Otherwise there is only a stock status: `instock` (in stock), `outofstock` (out of stock), `onbackorder` (available on backorder).
- WooCommerce reduces stock when an order becomes Processing (processing), Completed (completed) or On hold (on-hold), and restores it when the order is cancelled (cancelled) or changed back to Pending payment (pending).
- To change a quantity, use `increase` or `decrease` in `ys-mcp__woocommerce-product-stock-update` (they do not conflict with customers checking out at the same time). `set` overwrites directly and requires `expected_quantity`.

## Product categories and product tags

- Product categories `product_cat` and product tags `product_tag` are taxonomies for products only. They are separate from post categories (`category`) and tags (`post_tag`) and are not interchangeable.
- Look up IDs with `ys-mcp__terms-list` (`taxonomy=product_cat` or `product_tag`). Categories and tags in `ys-mcp__woocommerce-product-update` are a "full replacement", so include the ones you want to keep. YS MCP's taxonomy tools are read-only for product categories; ask the user to add new categories in the admin.

## Order statuses

| Status | Slug | Meaning |
|---|---|---|
| Pending payment | `pending` | The order was created but not paid |
| Processing | `processing` | Paid, awaiting shipment (virtual and downloadable orders may go straight to Completed) |
| On hold | `on-hold` | Waiting for payment to be confirmed, e.g. bank transfer or other methods that need manual reconciliation |
| Completed | `completed` | Shipped and delivered |
| Cancelled | `cancelled` | Cancelled by the store or the customer; unpaid orders are also cancelled automatically after a time limit |
| Refunded | `refunded` | Set automatically when refunds add up to the full amount |
| Failed | `failed` | Payment failed or was declined |

- Usual flow: `pending` → `processing` → `completed`. When payment needs manual confirmation: `pending` → `on-hold` → `processing` → `completed`.
- The site may also have custom statuses added by plugins (such as shipping statuses). `next_statuses` in `ys-mcp__woocommerce-order-get` and the status options in the official `orders-query` list the ones this site really has.
- Side effects of a status change: emails (Processing, Completed, On hold and Refunded are emailed to the customer; Cancelled and Failed notify the store, and in some versions the customer too, depending on the email settings), stock reduced or restored, membership and subscription access, and external integrations (shipping, invoicing).
- Tool: `ys-mcp__woocommerce-order-status-update` (always needs approval). First call `ys-mcp__woocommerce-order-get`, put the current status in `expected_status`, and tell the user which emails this transition will send.

## Refunds

- A refund is two things: recording a refund in WooCommerce (shown on the order and deducted in reports), and actually returning the money to the customer (a gateway refund).
- `ys-mcp__woocommerce-order-refund-create` **only records; it does not return money** and does not call the payment gateway's refund API. Always tell the user: "The refund has been recorded, but the money has not been returned yet. Please return it to the customer in the payment gateway's admin, or with the gateway refund feature on the WooCommerce order page."
- `expected_status` and `expected_refunded_total` are required, to avoid refunding twice. When the full amount has been refunded, the order automatically becomes `refunded` and the customer may be emailed. Always needs approval.
- The official WooCommerce abilities (10.9.1) have no refund ability.

## Payment gateways

- Customers pay through payment gateway plugins (credit card, ATM transfer, convenience store payment codes (超商代碼; the customer pays cash at a convenience store counter with a code), mobile payments and so on). The gateway notifies the site of the result, and the site then changes the order status.
- Do not manually change `pending` to `processing` just to make an order "look paid": the money may never have arrived. Ask the user to check the payment gateway's admin first.
- YS MCP does not change gateway settings and does not call gateway APIs.

## Coupons

- Discount types: `percent` (percentage), `fixed_cart` (fixed amount off the whole order), `fixed_product` (fixed amount off each item).
- You can set a minimum spend, a usage limit, a per-user limit, specific products or categories, an expiry date, and whether it can be combined with other offers.
- Tools: `ys-mcp__woocommerce-coupons-list`, `ys-mcp__woocommerce-coupon-get`, `ys-mcp__woocommerce-coupon-upsert` (needs approval; a new coupon can be used immediately). Check for duplicate codes before creating. Deletion is not provided.
- The official WooCommerce abilities (10.9.1) have no coupon ability.

## Shipping and tax

- Shipping: addresses are divided into shipping zones, each with its own shipping methods (flat rate, free shipping, local pickup and so on). Products can have a shipping class that adjusts the shipping cost. Virtual products do not need shipping.
- Tax: the tax rate depends on the address and the tax class; whether prices include tax depends on the settings.
- YS MCP has no tools to change shipping or tax settings; ask the user to use the WooCommerce settings pages. When answering questions about shipping costs or tax, go by the site's actual settings and do not guess.

## Cart and checkout

- The cart follows the customer's browsing session. Prices, stock, coupons and shipping costs are recalculated at checkout. Changing prices or stock, or disabling a coupon, affects customers who are checking out.
- YS MCP does not place orders for customers and does not touch carts.

## YS MCP tool overview (WooCommerce tool pack)

| Task | Tool | Mode |
|---|---|---|
| List and read products | `ys-mcp__woocommerce-products-list`, `ys-mcp__woocommerce-product-get` | Read |
| Change product name, description, categories, tags | `ys-mcp__woocommerce-product-update` | Write |
| Change the stock quantity | `ys-mcp__woocommerce-product-stock-update` | Write |
| Change prices and sale prices | `ys-mcp__woocommerce-product-price-update` | Needs approval |
| List and read orders (personal data masked by default) | `ys-mcp__woocommerce-orders-list`, `ys-mcp__woocommerce-order-get` | Read |
| Add an internal note (not visible to the customer) | `ys-mcp__woocommerce-order-note-add` | Write |
| Add a note to the customer (sends an email) | `ys-mcp__woocommerce-order-customer-note-add` | Needs approval |
| Change the order status | `ys-mcp__woocommerce-order-status-update` | Always needs approval |
| Record a refund (does not return money) | `ys-mcp__woocommerce-order-refund-create` | Always needs approval |
| Coupons | `ys-mcp__woocommerce-coupons-list`, `ys-mcp__woocommerce-coupon-get`, `ys-mcp__woocommerce-coupon-upsert` | Read / needs approval |
| Sales summary | `ys-mcp__woocommerce-reports-sales` | Read |

## WooCommerce official abilities (from 10.9)

WooCommerce has built-in product and order abilities from 10.9 (before 10.9 there are none, and the site only has the YS MCP tools above). YS MCP lists them in the "WooCommerce official abilities" group on the authorization page, and like other tools they must be granted by an administrator. The MCP tool name replaces `/` with `__` (e.g. `woocommerce__products-query`).

| ability | Purpose | YS MCP default mode |
|---|---|---|
| `woocommerce/products-query` | Look up products: `id`, `search`, `sku`, `status`, `product_type_alias`, `stock_status`, pagination | Read-only, automatic |
| `woocommerce/orders-query` | Look up orders: `id`, `status`, `customer_id`, `billing_email`, date range, pagination; can include items | Read-only, automatic |
| `woocommerce/order-add-note` | Add an order note | Write, automatic; needs approval when `customer_note=true` (sent to the customer) |
| `woocommerce/product-create` | Create a product (physical, virtual, digital, affiliate, grouped) | Write, automatic; **without `status`, WooCommerce publishes the product immediately**, so approval is needed when `status` is missing or is not `draft`/`pending`/`private`. To create a draft first without approval, explicitly send `status: "draft"` |
| `woocommerce/product-update` | Change a product | Destructive; needs approval every time by default (if an administrator sets it to automatic, price changes and publishing still need approval) |
| `woocommerce/product-delete` | Delete a product: moves it to the trash by default, `force=true` deletes it permanently | Destructive; needs approval every time by default (if set to automatic, `force=true` still needs approval) |
| `woocommerce/order-update-status` | Change the order status | Destructive; always needs approval |

- Default presets on the authorization page: "Read-only" (and every other preset) includes the two queries; "Store" also includes the other five write and destructive abilities, with the modes in the table above.
- **When both can do the job, prefer `ys-mcp__woocommerce-*`**: these have read-then-lock values (`expected_status`, `date_modified`), personal data masking, and an explanation of which emails a status change sends. Use the official abilities for what YS MCP tools do not offer: creating products, deleting products, and changing the SKU or publishing status.
- `orders-query` returns data in WooCommerce's format, which may include customer names, emails and addresses. YS MCP masks only secrets such as keys and tokens, not personal data. When you only need statuses or amounts, use `ys-mcp__woocommerce-orders-list`.
- The parameters of `product-create` and `product-update` fall into several groups depending on `product_type_alias`. The inputSchema listed by YS MCP is the union of all possible parameters; the server checks against the original rules when you send, and a wrong combination returns an error. For example: the stock fields (`manage_stock`, `stock_quantity`, `stock_status`) work only with `physical`, `virtual` and `digital`; `affiliate` has a price but no stock fields, and also uses `external_url` and `button_text`; `grouped` has no price and uses `grouped_products`; `product-update` without `product_type_alias` can only change the name, SKU, description, short description and status.
- Descriptions can contain safe HTML. YS MCP checks for unsafe HTML and URLs here too (such as `javascript:`, which is rejected).
- By WooCommerce's official convention, list abilities return `{<collection name>: [...], total_pages, page, per_page}`. Page through with `page` and `per_page`; when `page` reaches `total_pages` there is no next page (go by what is actually returned).
- Other WooCommerce extensions, by the official convention, use their own namespace and the category `woocommerce`. YS MCP counts these as store tools as well and decides the mode from their annotations.
- WooCommerce's own old MCP endpoint (`/wp-json/woocommerce/mcp`, deprecated) is not YS MCP; do not call it through `rest-request`.

## Common pitfalls

1. **Changing the parent product's price**: for a variable product, change the variation; the parent is rejected.
2. **Writing amounts as numbers or adding symbols**: use strings, without `NT$` and without thousands separators.
3. **Thinking that recording a refund returns the money**: always tell the user the money has not been returned.
4. **Manually changing an unpaid order to Processing**: first confirm that the gateway really received the money.
5. **Forgetting that a status change sends emails and moves stock**: check `next_statuses` with `order-get` first and tell the user before sending.
6. **Treating products as posts, or product categories as post categories**: use the store tools for products and `product_cat` for categories.
7. **Overwriting stock with `set`**: this overwrites the quantity deducted by customers ordering at the same time; use `increase` or `decrease`.
8. **Deleting a product just to take it off sale**: after permanent deletion the items on old orders remain but no longer link to the product. To take it off sale, change it to draft or private.
9. **Directly changing the price or coupon of a product being checked out**: this affects customers who are checking out; confirm the timing with the user first.

## Other guides

- `woocommerce`: full parameters, approval flow and common error responses for the YS MCP WooCommerce tools.
- `wordpress-basics`: WordPress concepts such as posts, pages, blocks, media and taxonomies.
- `yscart`: read this when the site uses YS CART (YS CART is not WooCommerce).
