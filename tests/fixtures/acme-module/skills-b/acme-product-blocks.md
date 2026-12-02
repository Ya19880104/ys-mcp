---
name: acme-product-blocks
description: 商品相關區塊：清單、輪播、商品頁組合與購物車按鈕。
applies_to:
  blocks: [ys-acme/product-grid, ys-acme/product-carousel, ys-acme/product-hero, ys-acme/product-tabs, ys-acme/product-sticky-bar, ys-acme/cart-button]
order: 40
---

# 商品區塊

- `product-grid`：`source` 是 `latest`、`category`（配 `catId`）或 `manual`（配 `ids`）。
- `product-carousel`：同上，每排張數寫在 `vis`。
- 商品頁：`product-hero`、`product-tabs`、`product-sticky-bar` 都用 `source: current`。
- `cart-button`：`action` 是 `add` 或 `buy`。

範例見 `examples/product-blocks.json`。
