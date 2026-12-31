# YS MCP: YS MENU tool pack

YS MENU controls the order, names and visibility of the WordPress admin sidebar menus, and who can see which menus. The tools in this version are **read-only; they cannot change anything**.

## Tools

| Tool | Purpose | Notes |
|------|------|------|
| `ys-mcp__ysmenu-status` | Version and status | `writes_available` is currently always false. |
| `ys-mcp__ysmenu-config-get` | Read the menu configuration | `section` can be `wp_native` (native WordPress menus), `ys_cart` (YS CART menus), `top_copies` (items copied to the top-level menu), `custom_items` (custom links) or `all`. |
| `ys-mcp__ysmenu-access-check` | Work out whether an account can see a given menu or open a given page | `page` tests opening the URL directly; `slug` (plus `parent` for a submenu) tests the sidebar. This is only a simulation; no settings change. |

## What to know when reading the configuration

- For rows that were never renamed, `title_override` is `null`. The original sidebar title is not available here, so identify the item by `slug` (for example, `edit.php` is Posts and `ys-ec-orders` is YS CART orders).
- Permissions are returned as flags only: `has_access_rule` (there is a "who can see this" restriction), `roles_limited` (limited to certain roles), `self_only` (limited to one specific account). Role lists and accounts are not returned.
- **`hide=true` does more than hide the menu**: opening the URL directly is blocked too, so it is effectively a permission setting.
- The simulation only takes YS MENU settings into account. Cases where the account itself lacks a WordPress capability (for example, it cannot edit posts) are not covered here.

## What you cannot do

Reordering, renaming, hiding, who can see a menu, role restrictions, "only me" restrictions, per-account overrides, the custom login page and login URL, Turnstile, plugin access permissions, white labeling, and admin themes. All of these involve permissions or login. If the user wants to change them, ask the user to do it on the YS MENU settings page.

## Common responses and what to do

| Response | What to do |
|------|--------|
| No permission | The bound account is not an administrator, or is not on the YS MENU "plugin access permissions" (外掛使用權限) list. Ask the user to check on the YS MENU settings page. |
| Account not found | Check the account ID. |
| The simulation returns false | A setting may be blocking it, or the page format may not be recognized. Try again with `admin.php?page=slug` or the full admin URL. |
