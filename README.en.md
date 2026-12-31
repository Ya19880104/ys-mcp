# YS MCP

[繁體中文](README.md) | **English** | [日本語](README.ja.md)

An MCP server inside your WordPress site. ChatGPT, Claude, Claude Code, Codex (desktop app and CLI), Cursor and other MCP clients connect with OAuth 2.1 or an agent key and work on your site with the tools you allow. Everything is off by default: you grant tools one by one, destructive actions need approval, and every tool call is written to the audit log.

- Requirements: WordPress 6.9 or later, PHP 8.0 or later, MySQL 5.7.5 or MariaDB 10.0.2 or later (InnoDB, utf8mb4)
- Your site must be reachable from outside over https, because claude.ai and ChatGPT connect from their own servers
- Languages: Traditional Chinese, English and Japanese

This page covers installation and everyday use. The full reference, including developer notes, is in the [Traditional Chinese README](README.md).

## Install

1. Download `ys-mcp.zip` from [Releases](https://github.com/Ya19880104/ys-mcp/releases/latest).
2. In WordPress, go to **Plugins → Add Plugin → Upload Plugin**, choose the zip, then install and activate it.
3. Three places appear in the admin menu:
   - **Connect AI Assistant**: where each person creates their own connections and finds setup instructions.
   - **MCP Console**: connections, accounts, activity and approval requests for the whole site.
   - **YS Toolbox → MCP Settings**: access policy, approval rules, audit log, OAuth and advanced settings.
4. In **Access policy**, choose which roles and people may use MCP. By default only administrators can.

Updates appear on the WordPress Plugins screen.

## Connect an AI client

The MCP endpoint is `https://your-site/wp-json/ys-mcp/v1/mcp` (Streamable HTTP, POST only). The connection guide in the admin shows the URL and commands already filled in for your site.

### claude.ai and ChatGPT (OAuth, no key to paste)

1. In **Connect AI Assistant**, create a connection and tick the tools it may use.
2. Add a custom connector in the client and paste the MCP endpoint as its URL.
   - claude.ai: **Settings → Connectors → Add custom connector**.
   - ChatGPT: turn on developer mode in the connector settings, create a connector, and choose OAuth. Which plans can use custom MCP is decided by OpenAI.
3. You are sent to your own site. Log in, choose the connection, and allow it.

### Codex (desktop app and CLI)

```bash
codex mcp add <server-name> --url "https://your-site/wp-json/ys-mcp/v1/mcp"
codex mcp login <server-name>
```

The desktop app and the CLI share one configuration file. Restart the app after changing it.

### Claude Code (agent key)

The key starts with `ysmcp_` and is shown only once, when you create it.

```bash
claude mcp add --transport http ys-mcp "https://your-site/wp-json/ys-mcp/v1/mcp" --header "Authorization: Bearer <key>"
```

Always put the URL in double quotes. Keys can have an expiry date and an IP allowlist, and can be disabled, regenerated or revoked.

If a firewall or security plugin blocks anonymous requests, allow the MCP endpoint, `/.well-known/oauth-protected-resource`, `/.well-known/oauth-authorization-server` and `/wp-json/ys-mcp/v1/oauth/`.

## How permissions work

- **Connection**: one AI client, bound to one WordPress account. The AI can do only what all three allow: the tools ticked for the connection, the permission ceiling of the account, and the account's own permissions.
- **Risk**: each tool is marked Read, Write or Destructive, and set to automatic or approval required. Destructive tools need approval by default.
- **Approval**: a call that needs approval creates an approval request. Check the preview and full parameters, then approve or reject it. A request works once, for exactly the same parameters, and expires.
- **Always needs approval**: order status changes, recording refunds, adding accounts, changing roles, activating or deactivating plugins, and similar actions, whatever the grant says.
- **Backup first**: with UpdraftPlus installed, YS MCP can back up the database before an approved destructive action runs.
- **Audit log**: tool calls, authorisations and changes to connections are recorded, with secrets masked.

## What the AI can work with

| Area | Notes |
|---|---|
| WordPress | Posts, pages, blocks, revisions, media, categories and tags, menus, comments, site settings |
| Stores | WooCommerce and YS CART: products, orders, promotions, reports, and product import from Excel or CSV |
| Page building | Elementor, GreenShift, Blocksy |
| SEO and languages | Rank Math, TranslatePress |
| Custom fields | ACF, JetEngine, and other fields you choose to open |
| Maintenance | UpdraftPlus, YS CACHE |

Tools for plugins you have not installed do not appear. Your own plugins can register blocks, settings and tools, and you can add Markdown files (SKILLS) that tell the AI how your site works.

## Languages

- Admin screens, the authorisation page and approval requests follow the language in each person's WordPress profile. Languages other than Chinese and Japanese show English.
- Tool descriptions and guides written for the AI are in Chinese on Chinese sites and in English on all others. The AI still talks to you in your language.
- Messages a tool returns to the AI while it runs, WP-CLI output and error logs are in Traditional Chinese for now.

## Uninstall

Connections, grants and settings are kept by default. To remove everything, turn on the option to delete all data in the advanced settings before you delete the plugin.

## License

GPL-2.0-or-later. Third-party notices are listed in the [Traditional Chinese README](README.md#第三方授權).
