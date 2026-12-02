# Blocksy 主題設定（唯讀）

## 工具

| 工具 | 用途 | 注意 |
|---|---|---|
| `ys-mcp__blocksy-settings-get` | 讀 Blocksy 的主題設定 | `section`：`header`、`footer`、`colors`、`layout`、`content`；不給回全部摘要。`keys` 直接讀指定的 theme_mod 原值。要 `edit_theme_options`。 |
| `ys-mcp__blocksy-post-options-get` | 讀單篇的 Blocksy 版面設定 | 給 `post_id`；沒設定的欄位照主題的全站設定。 |

這一版只有讀取工具，不能改 Blocksy 設定；要改請使用者到「外觀 → 自訂」。

## 頁首選單與下拉

- `header.sections[]` 是各個頁首版本（`current_section` 是目前用的），`rows.desktop`／`rows.mobile` 是每一列（top-row、middle-row、bottom-row、offcanvas）各區塊（start、middle、end…）放了哪些元件。
- 選單元件（`menu`、`menu-secondary`、`menu-tertiary`、`mobile-menu`）附：
  - `menu`：綁的是選單位置（`binding: location`，例 `menu_1`）還是指定選單；選單名稱、項目數、頂層數、有子選單的項目數、**層數**（`depth`，1＝沒有子選單）；
  - `dropdown`：下拉寬度 `dropdownMenuWidth`（預設 200）、項目樣式、動畫、上方偏移、項目間距、互動方式（hover／click）、選單樣式等，`source: default` 是沒存過、用 Blocksy 預設值。
- 每個元件有 `placed`：`false` 是存過設定、但現在沒有擺在列上（前台不顯示），判斷版面時略過。`values_saved: false` 是擺上了但從沒改過設定（全部用預設值）。
- **判斷下拉選單對齊或翻轉時，看 dropdown 寬度與選單層數。** 層數越多、寬度越大，越靠近畫面右邊的子選單越容易超出視窗而往左翻；只有一層下拉時通常不會翻。

## 顏色、寬度、內容樣式

- `colors.palette`：調色盤（color1…colorN）。頁面上用 `var(--theme-palette-color-N)` 引用，不要寫死色碼。
- `layout`：`maxSiteWidth`（容器最大寬度，預設 1290）、`narrowContainerWidth`（窄版，預設 750）、`wideOffset`（寬版外擴，預設 130）、`contentAreaSpacing`（內容區上下間距）。
- `content.pages`：各頁型（`single_blog_post`＝文章、`single_page`＝頁面、`{類型}_single`、`blog`、`categories`…）的
  `content_style`（`boxed`＝內容放在卡片框裡、`wide`＝不加框；可能分裝置）、`structure`（側欄與寬度）、`content_area_spacing`（none／top／bottom／both）。
- 單篇另有設定時（`blocksy-post-options-get` 的 `options`），以單篇為準。

## 輸出太大時

整份輸出上限約 60 KB，超過的段落會換成 `truncated` 提示；改用 `section` 只讀一段，或 `keys` 指定鍵（單一原值超過 16 KB 會截斷）。秘密欄位會被遮蔽。
