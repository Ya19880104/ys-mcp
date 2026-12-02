# YS MCP：YS MENU 工具包

YS MENU 管後台側欄選單的排序、改名、隱藏，以及誰看得到哪些選單。這個版本的工具**只能看，不能改**。

## 工具

| 工具 | 用途 | 注意 |
|------|------|------|
| `ys-mcp__ysmenu-status` | 版本與狀態 | `writes_available` 目前一律是 false。 |
| `ys-mcp__ysmenu-config-get` | 看選單設定 | `section` 可選 `wp_native`（WordPress 原生選單）、`ys_cart`（YS CART 選單）、`top_copies`（複製到主選單）、`custom_items`（自訂連結）或 `all`。 |
| `ys-mcp__ysmenu-access-check` | 試算某帳號看不看得到某選單、進不進得去某頁 | `page` 試算直接開網址；`slug`（子選單再給 `parent`）試算側欄。只是試算，不改設定。 |

## 看設定時要知道

- 沒改過名的列 `title_override` 是 `null`。這裡拿不到側欄的原始標題，請用 `slug` 判斷（例如 `edit.php` 是文章、`ys-ec-orders` 是 YS CART 訂單）。
- 權限只回旗標：`has_access_rule`（有「誰看得到」的限制）、`roles_limited`（限定角色）、`self_only`（僅限某個帳號）。不回角色名單或帳號。
- **`hide=true` 不只是藏選單**：直接開網址也進不去，等於權限設定。
- 試算結果只照 YS MENU 的設定算；帳號本身沒有 WordPress 能力（例如不能編輯文章）的情況不在這裡算。

## 不能做

排序、改名、隱藏，以及誰看得到、角色限制、僅限本人、個別帳號的覆寫、自訂登入頁與登入網址、Turnstile、外掛使用權限、白標、後台主題。這些都牽涉權限或登入，使用者要改時請他到 YS MENU 的設定頁自己改。

## 常見回覆與處理

| 回覆 | 怎麼做 |
|------|--------|
| 沒有權限 | 綁定的帳號不是管理員，或不在 YS MENU「外掛使用權限」名單裡。請使用者到 YS MENU 設定頁確認。 |
| 找不到帳號 | 確認帳號 ID。 |
| 試算回 false | 可能是設定擋住，也可能是頁面寫法認不得；換成 `admin.php?page=代稱` 或完整後台網址再試。 |
