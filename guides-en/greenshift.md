# GreenShift guide (YS sites)

> Combines YANGSHEEP's GreenShift global class approach with GreenShift's official block syntax, rewritten for use with the MCP tools. Where the two conflict, the YS approach wins: no Style Manager block, per-block styles, CSSRender or customJs, and no connecting to REST with an application password.
> The sections "Block syntax" and "Rules for writing CSS" draw on the greenlight-vibe skill (MIT) published by WPsoul, the author of GreenShift, restated as key points in our own words; for the source and license see "Third-party licenses" in the plugin README.

## Remember four things first

1. **Check existing classes first**: before doing anything, always call `ys-mcp__greenshift-classes-list` (and `ys-mcp__greenshift-class-get` when needed) and build the page with classes the site already has: global classes, plus classes declared by modules (`source: module`, see "Classes declared by modules" below).
2. **Do not write local when a global class will do**: only things that exist "on this page only" (this page's background image, the aspect ratio of a particular image) become page-local classes.
3. **No inline styles**: no `style="..."`, no `styleAttributes`／`inlineCssStyles`／`CSSRender`／`style` in the block JSON, no `<style>`, `<script>`, or event attributes such as `onclick`. The tools reject them outright.
4. **Use the palette for colors**: write `var(--wp--preset--color--palette-color-N, var(--theme-palette-color-N, #hex))`. If you do not know N, call `ys-mcp__greenshift-palette-get` first; it gives you strings you can paste directly. The old form `var(--theme-palette-color-N, var(--paletteColorN, #hex))` is also accepted, but use the form above for anything new.

## Styles on this site have three layers

| What to change | Where | Tool |
|---|---|---|
| The look of components shared site-wide (headings, cards, hero) | Global classes | `greenshift-class-upsert` (destructive; needs approval by default, the administrator can switch it to automatic) |
| Small adjustments for this page only | Page-local classes | `greenshift-local-css-set` |
| Recoloring the whole site | Blocksy palette | Not open; ask the user to change it in "Appearance › Customize" |
| Design classes that come with a module (e.g. `acme-*`) | The module's own CSS file | Not open for changes; use them directly, and if the look is wrong ask the user to contact the module developer |

How to decide: the whole site should change → global; only this page → local; only a color change → ask the user to change the palette.

## Classes declared by modules

On some sites, custom modules (plugins or themes) declare the design classes in their own front-end CSS to YS MCP with `ys_mcp_register`. These classes:

- Are listed in `classes-list` as `source: module`, `readonly: true`, with `module` (which module), `description` (purpose), `group` (grouping), `parent` (which outer class it must be placed in), `modifiers` (modifier classes that can be added) and `example` (a sample of markup). **CSS values are not included**: the styles live in the module's CSS file, which the front end loads anyway.
- To see only module classes use `source: "module"` (or `module: "<slug>"` for one module only); for only global classes use `source: "global"`. All are listed by default (global first, then legacy global classes, module classes last); giving `prefix` filters all three kinds, and omitting it lists everything.
- `markup-validate` and the write tools treat them (including modifier classes) as known classes and do not report `unknown_class`, and `dynamicGClasses` is not filled in for them (they are not GreenShift classes).
- Their names do not always start with the module slug: some modules declare a separate class prefix of their own (e.g. module ys-acme declares `acme-`, with classes `acme-hero` and `acme-card`). Use the `module` column to tell which module a class belongs to; do not assume it is someone else's or rebuild it yourself because it does not start like the module name.
- `classes-list` returns 20 per page by default, 100 at most (`per_page`); when `has_more` is `true`, page on with `page`, or narrow down with `module` or `search`.
- **Reserved prefixes**: for a module that has declared classes, its class beginnings (e.g. `acme-`, `ys-acme-`) are reserved for the module, and classes with those beginnings are output by the module itself. `reserved_prefixes` in `site-info` and `classes-list` lists which module reserves which beginnings (a module with `active: false` is not in the module list, but its CSS is still on the front end, so its prefixes are reserved all the same). For classes starting with a reserved prefix:
  - Use only those listed in `classes-list` (`source: module`). Writing an unlisted one into `className` or `dynamicGClasses` of any block (GreenShift blocks included) is rejected by the write tools with `ys_mcp_block_attrs_invalid` (`rule: module_reserved_prefix`), and `markup-validate` returns the same error (`ok: false`).
  - **A global class with the same name does not make it allowed either**: the site may have GreenShift global classes created earlier that start with a reserved prefix (`source: global_legacy` or `global`, `conflicts_with_module: true`, e.g. old classes starting with `acme-`). They are not classes declared by the module, so new content using them is rejected all the same; ones already on the page and unchanged this time only produce a warning.
  - They cannot be used as page-local class names (`local_name_is_module_prefix`), nor created or changed with `class-upsert` (`class_is_module_prefix`). Give page styles their own page prefix, e.g. `pg-hero`.

How to use them:

1. Before building or editing a page, run `classes-list` and see whether there are `source: module` classes; where the module has one, prefer the module's, and use global classes for the rest.
2. Compose by `parent`: a class with a `parent` goes inside a block with that outer class (e.g. `acme-card` inside `acme-cards`); when `example` has sample markup, follow its structure.
3. Use `modifiers` for variations: put both the class itself and the modifier class in the same block's `className` (e.g. `acme-cards acme-cards--three`); do not write separate CSS for the same variation.
4. **Do not use local CSS or global classes to rebuild a look the module already has**, and do not use `local-css-set` to change the styles of module classes; `class-upsert` may not create a global class with the same name as a module class (`class_is_module`), and a local class may not share the name either (`local_name_is_module`). When the module's classes are not enough, tell the user what is missing and have the module developer add it; only small adjustments for this one page use local classes with your own prefix.
   When a local class takes the same name as a class the module has not declared but that exists in its front-end `.css`, the warning `local_name_in_module_css` is returned (it says this is a front-end class of module X and changing it will affect the module's block styles): it is still saved, but it usually means you picked the wrong name, so switch to a page prefix.
   When a global class takes such a name (e.g. `ys-sec` in the module's CSS), `class-upsert` always rejects it with `class_in_module_css` (the message says which module and which `.css` file it collides with), because it would take effect site-wide and override the module's own styles: reference the module's class directly in `className`, or, for a site-wide style, pick another name that is not in the module's CSS.

## Legacy global classes (source: global_legacy)

Entries in GreenShift's global settings that are not managed by `class-upsert` (made by the user in the GreenShift interface or during an early build, i.e. not starting with `ys-` and not added through `class-upsert`), or that have no `value` and only CSS, are listed by `classes-list` as `source: global_legacy`:

- `readonly: true`, with `names` (`value` plus the main class of each rule in the CSS; for entries without a `value`, `value` is `null`), `label`, `tag`, `css_length` and `selectors`; `include_css: true` adds the CSS. They are listed by default (`prefix`, `search` and `tag` apply when given); `source: "global_legacy"` lists only them, and `source: "global"` leaves them out.
- When the name is a class declared by a module, or starts with a module's reserved prefix, the entry is marked `conflicts_with_module: true`, with `conflicts` (`reason` is `module_class` or `reserved_prefix`, plus the module and prefix) and `warning`.
- `site-info` returns `legacy_class_count`, `legacy_conflict_count`, `legacy_conflicts`, and `legacy_note`: 「有舊式全域類別，會在含 GreenShift 區塊的頁面輸出」 (there are legacy global classes, which are output on pages containing GreenShift blocks). By default GreenShift outputs the CSS of every global class entry on the front end (regardless of whether any page uses it); entries with colliding names and the module's own CSS override each other, for example the footer suddenly turns white.
- What you should do: **do not change or delete them** (trying to change one returns `class_readonly`, and the tools offer no deletion); those with a `value` that do not collide with a module can be referenced in `className`, as they are the user's own styles and should be reused first. Do not add new references to those that collide with a module (`conflicts_with_module`) (if one uses a reserved prefix and is not declared by the module, the write tools reject it with `module_reserved_prefix`). When there are `conflicts_with_module` entries, tell the user which ones they are and which module they collide with, and ask the site owner to confirm and remove them in GreenShift's global class settings. For a different look, create a new class as described in "When new styles are needed".

## Global classes that collide with a module (source: global)

Global classes managed by `class-upsert` can also collide with a module (e.g. the module was installed later, or it changed its declarations): the name or a class in the CSS is a class declared by the module, or starts with the module's reserved prefix.

- `source: global` rows in `classes-list` carry `conflicts_with_module` (`false` when there is no collision) and `conflicts` (`reason` is `module_class` or `reserved_prefix`) just like legacy ones, plus `warning` when there is a collision.
- `site-info` returns `global_conflict_count`, `global_conflicts` (the first 20) and `global_conflict_note` (an empty string when there is no collision).
- When the name itself collides, `class-upsert` cannot change it (`class_is_module`, `class_is_module_prefix`): tell the user which ones they are and which module they collide with, and ask the site owner to confirm and remove them in GreenShift's global class settings. When only rules in the CSS collide, you can remove those rules with `class-upsert` (approval requests work as usual). Do not reference colliding classes in new content.

## GreenShift's own class list (greenshift_global_classes)

GreenShift's editor and front end only read `global_classes` in `gspb_global_settings`; there is also a separate copy, `greenshift_global_classes`, which the GreenShift settings page writes as a whole when saved, and which only GreenShift's own abilities (`greenshift/get-custom-classes`, `add-custom-classes`) read and write.

- After writing the main settings, `class-upsert` updates this copy as well: following GreenShift's merge method, it replaces the entry with the same `value` (the last one if there are several) or appends it at the end if there is none; entries that exist only in this copy are left alone. `global_classes_copy` in the response: `synced` (already consistent), `absent` (this site does not have the copy; it is not created), `changed` (someone else changed it at the moment of writing, so the copy was not synced; a warning is included), `unreadable` (the format cannot be recognized, so it is not written; a warning is included). The approval request preview has a line saying whether this copy will be updated too.
- If this copy is out of sync, the front end and the editor are not affected; for `changed`, upserting the same class again later fills it in.

## Standard workflow

### Building a new page
1. `greenshift-site-info` (check breakpoints, class counts, validation mode) → `greenshift-classes-list` (find usable classes).
2. Write markup using the block syntax below, with only class names in `className`.
3. Self-check with `greenshift-markup-validate` (write only when there are no errors). The `normalized_markup` it returns is what the tool will actually save.
4. Save as a draft with `greenshift-page-create` and give the user the `preview_url`. Publishing is the user's decision.
   After GreenShift's rules, `page-create`, `page-write` and `block-update` also check each block's attributes like `block-insert` does (invented attributes, array sub-fields and object sub-keys on module blocks are rejected with `ys_mcp_block_attrs_invalid`); `block-update` only checks the block being put in.

### Editing an existing page
1. Get `content_hash` and `css_hash` from `greenshift-page-read` (use `format=raw` for the original text and `block_path` to read just one section when needed).
2. Small changes (text, an image, adding a card) → `greenshift-block-update`, sending only that one block (specified by `block_id` or `block_path`); not a single character of the other content changes.
3. Large changes → `greenshift-page-write` (replaces the whole page, a destructive operation; when the new content has fewer than half the original number of blocks, `allow_shrink: true` is required). The content before the change is saved as a revision.
4. When `content_changed` is reported: read again and redo the work on the new content; do not force the old content over it.
5. Writing triggers other plugins' save actions (e.g. automatic translation, which may incur API costs), so confirm with the user before editing a published page.

### When new styles are needed
1. First confirm that the existing classes really are not enough (use `search` in `classes-list` to find similar ones).
2. Only for this page → `greenshift-local-css-set`; use a page prefix for the class name (e.g. `pg-about-hero`), not the same name as a global or module class, and not starting with a module's reserved prefix (`reserved_prefixes`). It takes effect only after you add it to the block's `className`.
3. For the whole site → `greenshift-class-upsert`, naming the class as in "How to name global classes" below; before changing one, use `class-get` to see how many pages are affected and make that clear in your explanation to the user. Set `expected_class_hash` to `"new"` when adding, or to the `hash` from `class-get` when changing; set `expected_option_hash` to the `hash` from `classes-list`.
4. `class-upsert` is a destructive tool, and new grants need approval by default (the administrator can switch it to automatic): when approval is needed, the first call returns an approval request number; after approval (who can approve follows the site's approval rules; the user may be able to approve it themselves in "My approval requests"), call again with **exactly the same parameters** plus `_ys_approval_id`. When the grant is automatic it writes directly, so confirm with the user before writing; it has no snapshot to restore from, so if a change is wrong you must change it back using the old CSS read from `class-get`.

## How to name global classes

You decide the names; no need to ask the user. Use only one naming system per site.

1. **First see how the site names things**: `class_prefixes` in `site-info` lists the beginnings of the existing classes. If there is already a system (made by the user, or created earlier by an AI, e.g. `ys-`), keep the same beginning and style; do not start another one.
2. **On a new site, set a site prefix yourself**: take 2–8 letters from the site or brand name (e.g. a site called Lumo Studio → `lumo-`), then use it across the whole site.
3. **Format**: `prefix-component`, `prefix-component-part`, with two hyphens for variations.

| Purpose | Example |
|---|---|
| Sections and containers | `lumo-hero`, `lumo-section`, `lumo-container` |
| Components and their parts | `lumo-card`, `lumo-card-title`, `lumo-card-img` |
| Component variations (written together with the base: `lumo-card lumo-card--dark`) | `lumo-card--dark`, `lumo-btn--outline` |
| Text levels | `lumo-h2`, `lumo-text`, `lumo-lead` |

4. **Describe the purpose, not the look**: `lumo-price` is fine; avoid `lumo-blue-text` and `lumo-left20`, because the name becomes wrong once the color or position changes.
5. **Do not use serial numbers or page names** (`lumo-card2`, `lumo-about-title`): something used on only one page should be a page-local class.
6. Use only lowercase letters, digits and hyphens, at least two segments, at most 60 characters. Beginnings that are too generic (`card-`, `btn-`, `text-`, `page-`) and those belonging to WordPress, the theme or GreenShift itself (`wp-`, `is-`, `has-`, `ct-`, `gs-`, `gsbp-`) are rejected with `class_name`.
7. A site can specify prefixes: when `upsert_prefixes` in `site-info` is not empty, only the listed beginnings can be used.

## Block syntax (greenshift-blocks/element)

```
<!-- wp:greenshift-blocks/element {"id":"gsbp-a1b2c3d","localId":"gsbp-a1b2c3d","tag":"h2","type":"text","textContent":"Heading text","className":"lumo-h2","metadata":{"name":"Section heading"}} -->
<h2 class="lumo-h2">Heading text</h2>
<!-- /wp:greenshift-blocks/element -->
```

- `id` and `localId` have the same value, in the format `gsbp-` plus 7 alphanumeric characters, different for every block.
- `type`: `inner` = container (has child blocks); `text` = text only (`textContent` must match the text in the HTML; only `<strong>` and `<em>` are allowed in the text); `no` = no content (img, dividers).
- When there is both text and child blocks, use `inner` and wrap the text in a separate `span` child block.
- `tag`: omitted = div; commonly section, h1–h6, p, a, span, img, svg, button. Use a for buttons, and button only in forms (put type in `formAttributes`).
- `className`: the JSON and the HTML class must match. Put only class names in it; **do not write `dynamicGClasses` yourself**, the tool fills it in from className (global classes by the site's definitions, local classes by the page's definitions). Anything you supply is replaced.
- Full-width sections: add `"align":"full"` to the JSON and `alignfull` to the HTML class.
- `metadata.name`: give logical sections a readable name in the user's language so the user can find them in the editor. Do not write HTML comments; WordPress removes them.
- Images: use a real `<img>` (tag img, type no, src, alt, originalWidth／originalHeight; in the HTML add width／height and loading="lazy"). Do not use a div with a background image to stand in for an image; the user would not be able to replace it.
- Links: `href`, `linkNewWindow` (target=_blank + rel=noopener), `linkNoFollow`.
- Other HTML attributes: `dynamicAttributes` `[{"name":"aria-label","value":"..."}]`. You cannot use style or on* event attributes.
- SVG icons: tag svg; inside `icon.icon.svg`, `<` `>` `"` must be written as `\u003c` `\u003e` `\u0022`, and in the HTML remove xmlns from the svg. When the bound account does not have the `unfiltered_html` capability the svg may be stripped (returns `kses_stripped`); use an image instead.
- `--` inside the JSON must be written as `\u002d\u002d` (e.g. `var(\u002d\u002dtheme-palette-color-2)`); the tool also converts it automatically when saving.
- You can include the `ys-*` in-house blocks registered on this site and `core/*` blocks (look up how to write in-house blocks with the `ys-components` tool pack); `core/html` requires the bound account to have the `unfiltered_html` capability.

## Skeleton of a section

Outer full-width section → inner centered container (usually a class with 92vw and max-width 1280px on the site) → content.
Take the actual class names from `classes-list`; common groups: hero, breadcrumbs, image left with text right／image right with text left, card rows, FAQ, dark CTA, type sizes (h2／h3／body), buttons, icons.
Find the "section" class first, then the "content container", "card" and "title" classes under it, and compose them following their original parent-child relationships.

## Rules for writing CSS (same for local and global)

- Selectors must start with `.class-name` (global classes can use `body .lumo-x:is(h1,h2,h3,h4,h5,h6)` to raise specificity); `:root`, `html`, `body{}` and `*` are not allowed, nor are `@import`, `expression(`, `javascript:`, or `<` followed by a letter, `/`, `!` or `?` (`</style>`, `<!--`); `(width < 600px)` in a media query is fine.
- `css` can only contain rules and `@media`; put `@keyframes` and other constructs in `extra_css`, using `{CURRENT}` to stand for this class.
- Use the breakpoint values reported by `site-info`; if you write 991.98／767.98／575.98, GreenShift also replaces them with the site's breakpoints on the front end.
- Container width: 92vw + max-width:1280px (or follow the site's existing container class).
- When there are h1–h6 or p, set their top and bottom margins; clear the left padding of lists. When you customize the font size, give the line height too.
- Do not make a block's visibility depend on JS (no initial opacity:0 waiting for JS to reveal it); use CSS @keyframes for entrance animations (put them in `extra_css`).
- For sizes, prefer the site's variables: `var(--wp--preset--spacing--50, 1.5rem)`, `var(--wp--preset--font-size--l, 1.55rem)`, `var(--wp--custom--border-radius--medium, 15px)`, `var(--wp--preset--shadow--soft)` and so on (with a fallback).
- Write child element styles as descendant selectors (e.g. `.lumo-x li`); do not create another global class. Attach list link colors to the li (`.lumo-x li a`, `.lumo-x li:hover a`). A global class's descendant selectors go in `selectors` (`value` starts with a space or `:`, `css` holds the complete rule).
- The tool converts the CSS into settings the GreenShift editor understands (so styles are not lost when the user later saves in the editor); anything that cannot be converted goes into `customCSS_Extra` as a fallback.

## Do not

- Do not use GreenShift's Style Manager block, per-block styleAttributes, CSSRender or customJs.
- Do not put `<style>` or `<script>` in core/html.
- Do not change the palette, GreenShift global settings (variables, fonts) or custom JS.
- Do not delete or rename global classes (the tools do not offer it either); to rename, add a new class and then change the pages. Site-level CSS may reference the old name; `external_refs` in `class-get` lists such references.
- Do not touch the definitions of classes such as `gs_*`, `active` (GreenShift component function classes), `gsbp-*` (block hashes), `ct-*`, `wp-*` and `alignfull`.
- Do not write Unicode private use area characters (U+E000–U+F8FF).
- Dynamic loops and charts are not supported in v0.1; ask the user to do them in the editor.
- Do not modify plugin or theme files.

## Common responses and what to do

| Response | Meaning | What to do |
|---|---|---|
| `content_changed` | The page (or global class) was changed after you read it | Run `page-read` again (or `classes-list`／`class-get`) and redo the work on the new content |
| `post_locked` | Someone has this page open in the editor | Tell the user, and wait until that person saves and leaves |
| `inline_style_rejected` | You wrote `style=`, styleAttributes or similar | Use classes instead; for new styles go through `local-css-set` |
| `script_rejected`／`style_tag_rejected` | There is a script, an event attribute or `<style>` | Remove it |
| `unknown_class` (warning) | className has an undefined class (not a global class, a page-local class, or a class or modifier class declared by a module) | Use one from `classes-list` (`source` is `global` or `module`), or define it first with `local_css`／`local-css-set` |
| `class_name` | The global class name breaks the naming rules (too generic, only one segment, or uses a WordPress or theme beginning) | Change the name as the message says; see "How to name global classes" |
| `class_readonly` | What you want to change, or add under the same name, is a class the site already had | Reference it directly in `className`; for a different look pick a new name, or ask the user to change it in the editor |
| `class_is_module` | The global class to create or change has the same name as a class declared by a module | Use the module's class directly; if you really need a site-wide style, pick a new name |
| `local_name_is_module` | The local class has the same name as a class declared by a module | Switch to a name with a page prefix (e.g. `pg-about-hero`); do not override the module's styles |
| `local_name_is_module_prefix` | The local class name starts with a module's reserved prefix (the message says which module) | Switch to the page name suggested in the message (e.g. `acme-hero` → `pg-hero`); if you want the module's look, use the `source: module` classes in `classes-list` |
| `local_name_in_module_css` (warning) | The local class name is a class detected in a module's front-end CSS (the module has not declared it as a style class, but its `.css` has this selector) | This is a front-end class of module X, and changing it will affect the module's block styles; if you only want to change this page, switch to a page name (e.g. `pg-<original name>`); if you really want to change the module's styles, ask the user first |
| `ys_mcp_unsafe_html` | You wrote unsafe HTML (event attributes, script, iframe, `javascript:` URLs…; the message gives the position and attribute) | Remove that part, and do not rewrite it to get around the check; use `core/embed` to embed video |
| `class_is_module_prefix` | The global class to create or change starts with a module's reserved prefix | If you want the module's look, use the module's class directly; if you really need a site-wide style, pick a name that does not start with a reserved prefix |
| `class_in_module_css` | The global class to create or change is a class selector in a module's front-end `.css` (the module has not declared it as a style class; the message gives the module and the file) | Use the module's class directly in `className`; if you really need a site-wide style, pick a name that is not in the module's CSS |
| `unknown_class` mentioning 「保留前綴」 (reserved prefix) (warning) | className has a class that starts with a module's reserved prefix but that the module has not declared (the error in the next row appears at the same time) | Remove it and use the `source: module` classes in `classes-list`; do not patch it with local CSS or a global class |
| `module_reserved_prefix` (the `rule` of `ys_mcp_block_attrs_invalid`; the error `code` in `markup-validate`) | `className` or `dynamicGClasses` of a block (GreenShift blocks included) uses a class that starts with a module's reserved prefix but is not declared by the module; the same applies when the site has a GreenShift global class with that name (the message says 「是 GreenShift 全域類別」, it is a GreenShift global class). Ones already in the old content and unchanged this time only produce a warning | Remove it and use the `source: module` classes in `classes-list` or a module block; for page styles use a local class starting with `pg-` |
| `module_front_class` (warning) | `className` of a non-GreenShift block uses a class from a module's front-end `.css` (not under a reserved prefix, and not declared by the module as a style class) | This is a class output by the module's render, and writing it by hand may cause style collisions; for the module's look use the module's block (follow `module-block-example`), and for custom styles pick another class name |
| `hardcoded_color` (warning) | A color is hard-coded | Replace it with the three-layer string from `palette-get` |
| `class_unused` (warning) | The local class was saved but no block uses it | Add it to the block's `className` |
| `shrink_blocked` | The whole-page replacement would remove more than half of the blocks | Confirm that you really want to delete them, then add `allow_shrink: true` |
| `kses_stripped` | WordPress altered part of the content on save (often svg), and the tool has restored it | Use an image instead or ask the administrator to handle it |
| Approval request number | This call needs approval (the grant is set to need approval, or the tool is destructive) | Tell the user the number and the place to approve given in the message ("My approval requests" or "MCP Console → Approval requests"); after approval, resend with the same parameters plus `_ys_approval_id` |
