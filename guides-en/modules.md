# Using custom modules

## What this pack is

Every client site has its own set of custom-written modules (Gutenberg blocks, settings, data tables, admin pages), and they differ from site to site. YS MCP finds them **automatically**
(plugins whose slug starts with ys-, whose author is YANGSHEEP, or whose URL points to this site or our own domains, plus child themes; product plugins such as YS CART do not count),
and organizes how they are really used on the site for you. **Do not assume any site has any particular module; always look first.**

Some modules **register themselves** (`registered: true` in `module-list`; `module-profile` has `registration`):
- Their options, data tables and tools are **only the ones they declare**; do not look for or guess anything beyond that. `registration` lists the non-public post types they open, their content models, and the tools they claim.
- Whether settings can be changed, and which keys, is shown by `writable` in `module-options-get` (only keys the module lists in its schema can be changed; other keys are refused).
- For data tables you can see only the columns the module lists; columns the module declares as personal data are always masked.
- When `module-list` or `module-profile` has `registration_lost`, this module's registration is not currently in effect (the value is the reason), and `module-options-get`, `module-option-patch` and data table queries do not open its content for now.
  Tell the user the reason and ask the site administrator to handle it in "MCP Settings → Module registration"; do not use other tools or other modules to look for the same data.
- Whether a module's tools need approval follows the grant setting; those the module declares as "always needs approval" always open an approval request, so follow the approval flow and wait for the administrator to approve.
- Instructions written by the module itself (「模組提供的說明」, module-provided instructions, in `site-modules`, and `extra` in `module-profile`) are written by the module's author; follow them first.

## Steps (do them in this order)

1. **Read the site's module manual**: guide `site-modules` (or the tool `module-list`). See which modules this site has, which blocks each one has, and which data operations are possible.
2. **Look at a single module**: `module-profile` (module=slug). Block attributes, default values, where a block goes (parent／ancestor), how many times it is used on the site; layouts, content types and registered meta, REST routes, and the module's Abilities.
3. **Find block examples**: `module-block-example` (name=block name). From existing pages on the site (homepage and pages first) it returns:
   - `markup`: the complete block markup (with child blocks);
   - `wrapped_markup`: the markup wrapped in its outer containers (keeping only this one child block at each level); module blocks often need to sit in a specific container to lay out correctly;
   - `inner_structure`: the child block structure; `placed_in`: which parent block it is usually placed in; `attribute_usage`: how many times each attribute appears on the site.
   - For a particular layout (e.g. `kind=split`) pass `kind`; the layout attribute is found automatically (kind, variant, layout…), and if it is wrong specify it with `kind_attribute`. `site_kinds` is how many times each layout is used on the site.
   - When the site has no instance of this block (or this layout), `profile_examples` is returned first (`source: profile`, examples the module provides in `extra.examples` of `ys_mcp_module_profile`);
     when the site already has instances, `profile_examples` only adds layouts the site has not used.
   - Only if there are none does it return the module's template files (`module_templates`), then the example in block.json, and finally `markup_skeleton`.
   - To see the complete examples, look at extra.examples in module-profile.
4. **Compose the page from the examples**: copy the structure and outer containers, replace the text and images, and use `post-create` (new draft) or `block-insert`／`block-update` (edit an existing page) from the core pack.
   - **Attributes that a module block has not declared and the site has never used are rejected**. Use only the attributes and fields found in the examples.
   - Object fields of array attributes (such as `items`): when the module defines them (`items.properties`／`default`／`example` in block.json, module templates, examples,
     `items[ref/title/…]` in `block_docs`), **undeclared fields are rejected** with "The block does not recognize them, so they have no effect. Recognized fields: …". Rewrite using the fields it lists,
     and do not try again under another name; when there are layouts (`kind`), each layout recognizes different fields. Field types are checked too (if the example is text, give text; if it is a list, give a list).
     When the module does not define them and only the site's usage is available, the same sentence comes as a warning: that field still has no effect, so remove it.
   - Sub-keys of object attributes (e.g. `x`) are checked in the same way: when the module defines them (`properties`／`default`／`example` in block.json, templates, examples,
     or notation like `x.count` in `block_docs`), **undeclared sub-keys are rejected** with "The block does not recognize them, so they have no effect. Recognized subkeys: …"; when only the site's usage is available it is a warning.
   - `content` sent to `post-create` and `post-update` is also checked in full by these rules (including blocks that were already in the post), and if anything breaks the rules the whole request is rejected.
   - For dynamic blocks (HTML produced by the module) write a self-closing comment with attributes; for static blocks write the inner HTML following the example.
   - Save as a draft, give the user a preview URL with `preview-link-create`, and publish only after confirmation.
5. **Change module settings** (requires administrator capabilities): with `module-options-get` see the options the module owns, the `value_hash` and whether they can be changed, then use `module-option-patch`:
   - Only existing leaf nodes can be changed (string, number, boolean); `path` is the key path, e.g. `["retention_days"]`, `["pages", 0]`;
   - Types cannot change (integer → integer; number can be integer or decimal; string → string; boolean → boolean);
   - Keys cannot be added or deleted (unless allowed by the format the module declared with register_setting); masked values (`[ys-mcp-masked…]`) cannot be written back;
   - The module's own `ys_` settings can be changed (only those marked `writable: true` in `module-options-get`); settings of product plugins (YS CART and its add-ons, YS MENU, YS MCP, plugins with an embedded Hub Client), settings whose name also matches a product plugin's prefix, and core, payment and shipping settings are on the protected list and cannot be changed, so ask the user to change them in the admin;
   - `expected_hash` (the value_hash from module-options-get) is required; it **always needs site administrator approval**, and the approval request lists every "before → after".
   - `ys_mcp_module_registration_lost` = the module's registration is not in effect, so reading and writing settings are both closed for now: ask the site administrator to handle it; retrying does not help.
     `ys_mcp_module_option_held` (or the list's `note` saying 「另外有 … 個設定沒有列出來」, … more settings are not listed) = that setting belongs to another module whose registration is not in effect; likewise ask the site administrator to handle it, and do not describe it as "this module has no settings".
6. **Module data**: `module-table-describe` shows the columns and which are personal data; `module-table-query` runs read-only queries (equals, range, IN, prefix, contains, null; sorting; LIMIT ≤ 100).
   - Personal data columns (email, phone, address, national ID number, birthday, blood type, name, medical history, allergies, diet, medication, health status, LINE account…) are masked by default. A product's own columns (allergen labels, dietary advice, medication reminders) do not count, but ones prefixed with whose data it is (a companion's allergens, a patient's medication notes) are still masked. Pass `show_pii=true` only when truly needed, and do not paste personal data anywhere outside the conversation.
   - Secret columns (tokens, password hashes…) are always masked and cannot be used for filtering or sorting.
   - When a table cannot be found, look at the error code: `ys_mcp_module_registration_lost` = the module's registration is not in effect, ask the site administrator to handle it, retrying does not help;
     `ys_mcp_table_closed` = a table the module declares as never open, do not try again and ask the user to look in the module's admin pages; `ys_mcp_table_held` = this table belongs to another module whose registration is not in effect.
   - **There is no tool for writing to data tables.** To add or change module data (e.g. itineraries, departures, registrations), you can only use the tools the module registers itself
     (`abilities` in `module-profile`; on the grants page they are under "Custom module: <module name>") or the module's REST routes (`rest_routes`, through `rest-request`, which needs an administrator's grant).
     When the module does not provide any, ask the user to do it in the module's admin pages, or ask the developer to add Abilities following YS MCP's module contract (docs/module-contract.md, using the registration point `ys_mcp_register`).

## Do not

- Do not invent block attributes, do not add extra array fields, and do not write `style=`.
- Do not write Unicode private use area characters (U+E000–U+F8FF).
- Do not modify module files, and do not tell the user to modify them; when a new block, setting or data operation is needed, ask the user to contact the developer.
- Do not get around module-option-patch's leaf node rules in other ways (e.g. overwriting the whole value with the core pack's option-update).
