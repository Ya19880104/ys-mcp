---
name: wp-block-markup
description: 區塊標記（block markup）參考：註解語法與常用核心區塊（group、columns、heading、paragraph、image、cover、buttons、spacer、separator、media-text、query）的標記範例、style 屬性結構、preset class、鎖定與對齊。
applies_to:
  blocks: [core/*]
---
# 區塊標記參考（block markup）

> 這份是 YS MCP 內附的共用層 skill（`wp-block-markup`）。站方可以在 `wp-content/ys-mcp-skills/` 放同名檔覆蓋。
> 來源：WordPress/agent-skills（github.com/WordPress/agent-skills）的 `skills/wp-patterns/references/block-markup-reference.md`，commit `32ea909f7d01`，GPL-2.0-or-later，Copyright (C) 2026 WordPress Contributors。
> 「官方原文」一節照原文收錄（英文，沒有修改）；前面的「在 YS MCP 使用前先看」是 YS MCP 加的說明。

## 在 YS MCP 使用前先看

- 區塊標記＝HTML 加上區塊註解。註解裡的 JSON 是區塊屬性（attributes）；HTML 是 WordPress 依屬性存下來的樣子（序列化，serialization）。兩邊要對得上，例如屬性 `"fontSize":"x-large"` 對應 HTML 的 `has-x-large-font-size` class；對不上時編輯器會顯示區塊內容無效（block validation 失敗）。
- 範例 HTML 裡的 `style="flex-basis:66.66%"`、`style="min-height:500px"`、`style="height:var(--wp--preset--spacing--50)"` 是 WordPress 依屬性（column 的 `width`、cover 的 `minHeight`、spacer 的 `height`）產生的，要跟屬性一致；不是讓你自己手寫 inline style。要加樣式就改屬性，優先用主題的 preset，見 `wp-block-style`。
- 範例的 `https://example.com/image.jpg` 只是示意。這個網站的圖片一律用媒體庫：先 `media-list` 找，或用 `media-upload`、`media-sideload` 放進媒體庫，拿到 ID 與網址，再寫進屬性 `"id"` 與 img 的 `wp-image-<ID>` class：

  ```html
  <!-- wp:image {"id":123,"sizeSlug":"large","linkDestination":"none"} -->
  <figure class="wp-block-image size-large"><img src="（媒體庫給的網址）" alt="說明圖片內容" class="wp-image-123"/></figure>
  <!-- /wp:image -->
  ```

- 註解裡核心區塊省略 `core/`（寫 `wp:heading`）；YS MCP 工具的參數與回傳（`block-types-list` 的 `name`、`blocks-get` 的區塊名）用完整名稱 `core/heading`。
- 屬性名稱與型別以這個網站的 `block-types-list` 為準（WordPress 版本不同會有差異）；範例裡的 preset slug（`primary`、`contrast`、`x-large`、`50`）要換成這個主題實際有的。
- 寫入用 `block-insert`、`block-update`（改一塊），或 `post-create`、`post-update`（整篇）。不收 `<script>`、`<style>`、`onclick` 這類事件屬性、`javascript:` 網址；嵌入外部內容用 `core/embed`，不寫 `<iframe>`。
- 原文的「Block Locking」（`lock`、`templateLock`）會限制使用者在編輯器裡修改；使用者沒要求就不要加。
- 原文標題寫「in Patterns」，但這些標記在文章、頁面內容裡也一樣用。

---

以下到檔尾是官方原文。

## 官方原文（block-markup-reference.md）
# Block Markup Reference

## Comment Syntax

WordPress blocks are serialized as HTML comments with JSON attributes.

```html
<!-- wp:block-name {"attr":"value"} -->
<div class="wp-block-block-name">Inner content</div>
<!-- /wp:block-name -->

<!-- wp:block-name {"attr":"value"} /-->  (self-closing, no inner content)
```

Rules:
- Opening tag: `<!-- wp:namespace/name {JSON} -->`
- Core blocks omit namespace: `<!-- wp:heading -->` (not `core/heading`)
- JSON must be valid — no trailing commas, strings double-quoted
- Self-closing blocks (spacer, separator, image with no caption): end with `/-->`
- Every opening comment **must** have a matching closing comment

## Most-Used Blocks in Patterns

### Layout Blocks

**Group** — primary container, supports all layout types:
```html
<!-- wp:group {"layout":{"type":"constrained"}} -->
<div class="wp-block-group">
  <!-- inner blocks -->
</div>
<!-- /wp:group -->
```

Layout types:
- `{"type":"constrained"}` — centered with max-width (default for sections)
- `{"type":"constrained","contentSize":"800px","wideSize":"1200px"}` — custom widths
- `{"type":"flex","flexWrap":"nowrap"}` — horizontal row
- `{"type":"flex","orientation":"vertical"}` — vertical stack
- `{"type":"grid","columnCount":3}` — CSS grid with fixed columns
- `{"type":"grid","minimumColumnWidth":"250px"}` — responsive auto-fill grid

Tag name override: `{"tagName":"section"}`, `{"tagName":"header"}`, `{"tagName":"footer"}`

**Columns / Column:**
```html
<!-- wp:columns -->
<div class="wp-block-columns">
  <!-- wp:column {"width":"66.66%"} -->
  <div class="wp-block-column" style="flex-basis:66.66%">
    <!-- inner blocks -->
  </div>
  <!-- /wp:column -->
  <!-- wp:column {"width":"33.33%"} -->
  <div class="wp-block-column" style="flex-basis:33.33%">
    <!-- inner blocks -->
  </div>
  <!-- /wp:column -->
</div>
<!-- /wp:columns -->
```

### Content Blocks

**Heading:**
```html
<!-- wp:heading {"level":2,"fontSize":"x-large"} -->
<h2 class="wp-block-heading has-x-large-font-size">Heading text</h2>
<!-- /wp:heading -->
```

**Paragraph:**
```html
<!-- wp:paragraph {"fontSize":"medium","textColor":"contrast"} -->
<p class="has-contrast-color has-text-color has-medium-font-size">Body text</p>
<!-- /wp:paragraph -->
```

**Image:**
```html
<!-- wp:image {"sizeSlug":"full","linkDestination":"none"} -->
<figure class="wp-block-image size-full">
  <img src="https://example.com/image.jpg" alt="Descriptive alt text"/>
</figure>
<!-- /wp:image -->
```

**Cover:**
```html
<!-- wp:cover {"url":"https://example.com/bg.jpg","dimRatio":60,"overlayColor":"contrast","minHeight":500,"minHeightUnit":"px","layout":{"type":"constrained"}} -->
<div class="wp-block-cover" style="min-height:500px">
  <span aria-hidden="true" class="wp-block-cover__background has-contrast-background-color has-background-dim-60 has-background-dim"></span>
  <img class="wp-block-cover__image-background" alt="" src="https://example.com/bg.jpg" data-object-fit="cover"/>
  <div class="wp-block-cover__inner-container">
    <!-- inner blocks -->
  </div>
</div>
<!-- /wp:cover -->
```

**Buttons / Button:**
```html
<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} -->
<div class="wp-block-buttons">
  <!-- wp:button {"backgroundColor":"primary","textColor":"base"} -->
  <div class="wp-block-button"><a class="wp-block-button__link has-base-color has-primary-background-color has-text-color has-background wp-element-button">Click me</a></div>
  <!-- /wp:button -->
  <!-- wp:button {"className":"is-style-outline"} -->
  <div class="wp-block-button is-style-outline"><a class="wp-block-button__link wp-element-button">Secondary</a></div>
  <!-- /wp:button -->
</div>
<!-- /wp:buttons -->
```

**Spacer:**
```html
<!-- wp:spacer {"height":"var:preset|spacing|50"} -->
<div style="height:var(--wp--preset--spacing--50)" aria-hidden="true" class="wp-block-spacer"></div>
<!-- /wp:spacer -->
```

**Separator:**
```html
<!-- wp:separator {"backgroundColor":"contrast","className":"is-style-wide"} -->
<hr class="wp-block-separator has-text-color has-contrast-color has-alpha-channel-opacity has-contrast-background-color has-background is-style-wide"/>
<!-- /wp:separator -->
```

**Media & Text:**
```html
<!-- wp:media-text {"mediaPosition":"right","mediaType":"image","mediaWidth":40} -->
<div class="wp-block-media-text has-media-on-the-right is-stacked-on-mobile" style="grid-template-columns:auto 40%">
  <div class="wp-block-media-text__content">
    <!-- inner blocks -->
  </div>
  <figure class="wp-block-media-text__media">
    <img src="https://example.com/image.jpg" alt="Description"/>
  </figure>
</div>
<!-- /wp:media-text -->
```

**Query Loop (post listing):**
```html
<!-- wp:query {"queryId":0,"query":{"perPage":3,"pages":0,"offset":0,"postType":"post","order":"desc","orderBy":"date","inherit":false}} -->
<div class="wp-block-query">
  <!-- wp:post-template {"layout":{"type":"grid","columnCount":3}} -->
    <!-- wp:post-featured-image {"isLink":true} /-->
    <!-- wp:post-title {"isLink":true,"fontSize":"large"} /-->
    <!-- wp:post-excerpt {"excerptLength":20} /-->
  <!-- /wp:post-template -->
</div>
<!-- /wp:query -->
```

## Style Attribute Structure

The `style` attribute holds custom values (not preset slugs):

```json
{
  "style": {
    "spacing": {
      "padding": {"top":"var:preset|spacing|50","right":"var:preset|spacing|50","bottom":"var:preset|spacing|50","left":"var:preset|spacing|50"},
      "margin": {"top":"0","bottom":"0"},
      "blockGap": "var:preset|spacing|30"
    },
    "border": {
      "radius": "8px",
      "width": "1px",
      "color": "var:preset|color|contrast",
      "style": "solid"
    },
    "color": {
      "background": "#1a1a2e",
      "text": "#ffffff",
      "gradient": "linear-gradient(135deg,rgb(6,147,227) 0%,rgb(155,81,224) 100%)"
    },
    "typography": {
      "fontSize": "clamp(1rem, 2vw, 1.5rem)",
      "lineHeight": "1.4",
      "letterSpacing": "-0.02em"
    }
  }
}
```

Preset reference syntax in style values: `var:preset|{type}|{slug}` (not CSS `var()`)

## Preset Class Naming Convention

When using preset slugs (not inline style), blocks get CSS classes:
- `"backgroundColor":"primary"` → `has-primary-background-color has-background`
- `"textColor":"contrast"` → `has-contrast-color has-text-color`
- `"fontSize":"large"` → `has-large-font-size`
- `"fontFamily":"heading"` → `has-heading-font-family`
- `"gradient":"vivid-cyan-blue-to-vivid-purple"` → `has-vivid-cyan-blue-to-vivid-purple-gradient-background has-background`

## Block Locking

Prevent users from modifying pattern structure:

```json
{
  "lock": {"move": true, "remove": true}
}
```

On container blocks, `templateLock` constrains children:
- `"templateLock":"all"` — no insert, move, or remove
- `"templateLock":"insert"` — no adding/removing, can move
- `"templateLock":"contentOnly"` — only text/media editable, structure locked

## Block Alignment

Use `align` attribute for wide/full-width:
```json
{"align":"wide"}   <!-- respects wideSize -->
{"align":"full"}   <!-- breaks out to viewport edge -->
```
