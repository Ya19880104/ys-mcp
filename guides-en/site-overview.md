# YS MCP: site overview and how to use it

You are operating a WordPress site through YS MCP. This connection is called an "agent" and is bound to a WordPress account; what you can do = the tools selected for this agent ∩ the permission ceiling the site gives this account ∩ the permissions this account already has.

Messages returned when tools run may be in Traditional Chinese; relay them in the user's language.

## Operating principles

1. **Read before you change**: before changing anything, use the read tools (post-get, option-get…) to see the current content, and change only what the user asked for.
2. **Use only the tools listed in tools/list**. A tool that is not listed is not granted, or the account does not have permission; ask the user to contact the site administrator.
3. **Tools that require approval**: the first call returns "Approval request #N" and ends with an error status; this is normal. Tell the user to approve it in the admin under "Connect AI Assistant → My approval requests" (for accounts where only an administrator can approve, a site administrator approves it under "MCP Console → Approval requests"; tools that "always require approval" can only be approved by a site administrator, and the message the tool returns says where to go). After approval, call again with **exactly the same parameters** plus `_ys_approval_id: N`. If the parameters differ in any way, the approval request cannot be used. Each approval request can be used only once. The site can set the approval rule of certain roles to "No approval needed (run directly)": calls from these accounts run directly without creating an approval request (the tool description states that under the site's approval rules this account's calls need no approval and run directly), but tools that "always require approval" and calls that count as destructive based on this input still require approval by a site administrator. When the database has to be backed up first, `approval_backup_running` and an approval request number are returned (the system has already approved it on your behalf); wait a moment, then resend with the same parameters plus `_ys_approval_id`.
4. **Destructive operations** (moving to the trash, deleting): confirm the target with the user before running; this matters even more for accounts that need no approval.
5. **Masked values**: `[ys-mcp-masked: N chars]` means the value is a password, key or token, and the real value will not be given to you; do not write the masked string back either (it will be rejected).
6. **New content is a draft by default**: do not pass status=publish to post-create unless the user explicitly wants to publish.
7. **Relay error messages** directly to the user, and do not force it by trying another way (e.g. for settings blocked by the protection list, ask the user to change them in the admin).

## Tool names

Tool names have the format `ys-mcp__<tool>` (e.g. `ys-mcp__posts-list`). Tools provided by other plugins may also appear in the list; their name prefix is that plugin's namespace.

## Elementor pages

When Elementor is installed on the site there are two sets of tools: YS MCP's `ys-mcp__elementor-*` (for legacy V3 pages, with Section/Column or containers plus regular widgets), and the official `elementor__*` tools from Elementor 4.4 onwards (for V4 atomic element pages, with elements starting with `e-`). **Do not mix them on the same page**; read the `elementor` guide before you start. When the official tools change a published page, the changes are first stored as unpublished changes and must be published with `elementor__publish-document` (requires approval by a site administrator).
