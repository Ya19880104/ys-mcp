# YS MCP: controlled REST channel

When a feature provided by another plugin has no dedicated tool, you can call the site's REST API through `ys-mcp__rest-request` (an internal call within the site, made as the WordPress account bound to the agent; the route's own permission checks still apply).

## First see what you can call

1. `ys-mcp__rest-routes-list`: lists the routes granted to this agent (method class, route pattern, mode). If there are no grants, ask a site administrator to open this agent in the admin under "YS Toolbox → MCP Settings → All connections" and grant the needed routes in the "REST route grants" card.
2. `ys-mcp__rest-routes-list route=/wp/v2/posts/{id}`: shows the parameters of each method of a route (type, required, description, allowed values).

## Calling

`ys-mcp__rest-request`:

- `method`: GET, POST, PUT, PATCH, DELETE.
- `path`: the actual path, starting with `/` and without `/wp-json` or a query string, e.g. `/wp/v2/posts/12`.
- `params`: used as query parameters for GET/DELETE, and as the JSON body for the others.
- `fields`: return only the fields you need (same as `_fields`), e.g. `id,title,status`.

Grants are per "method class + route prefix": GET = read, POST/PUT/PATCH = write, DELETE = delete. Granting `/wp/v2/posts` also covers `/wp/v2/posts/{id}`.
The mode follows the administrator's setting: automatic runs directly; requires approval returns an approval request, and after approval you call again with exactly the same parameters plus `_ys_approval_id`. DELETE requires approval by default.

## Response

- Returns `status` and `data`; collections also include `total` and `total_pages`.
- Collections return only 10 items at a time if `per_page` is not given.
- Responses over 100 KB are truncated (lists return only the first items with a `notice`; a single item that is too large returns an error); use `fields` or a smaller `per_page`.
- Values such as passwords, keys and tokens are masked as `[ys-mcp-masked: N chars]`; do not send masked strings back.

## Routes that can never be called

- YS MCP itself, the Abilities API, other MCP servers, batch requests (`/batch`), oEmbed, `/wp/v2/settings` (use the site-* tools), login tokens (JWT), application passwords, autosaves.
- `/wp/v2/plugins`, `/wp/v2/themes`, `/wp/v2/users` and `/wp/v2/font-collections` are GET only (to change accounts, plugins or themes, use the corresponding tools, which require approval).
- `/wp/v2/widgets` and `/wp/v2/sidebars` are GET only: to add, edit, move or delete widgets, read them with `widgets-list` and create a draft with `widgets-changeset-draft` (block content goes through the full block checks); on sites with Blocksy, then publish with `blocksy-changeset-publish` (follows the grant settings, automatic by default; a snapshot is saved before publishing and can be restored with `blocksy-restore`).
- The REST routes of YS's own plugins (YS CART and its add-ons, YS MENU, YS Hub, and other namespaces that start with `ys-` and are not this site's custom modules, such as the YS payment and shipping plugins for WooCommerce) are GET only; to make changes use the dedicated tools such as yscart, or ask the user to go to that plugin's admin. The REST routes of custom modules (those listed by `module-list`) follow the grants.
- Routes whose path contains install, activate, blueprint, refund, capture, charge, payout, void, invoice, credit, subscri, shipment, commission, point, payment, checkout, password, token, secret, api-key or credential cannot be used with write methods.

## Principles

- For things that have dedicated tools (posts, blocks, media, menus, users, settings), use those first: they have read-back verification, approval previews and exclusion of transaction data; the REST channel has none of these protections.
- Read with GET first, then decide whether to write; confirm the target with the user before writing.
