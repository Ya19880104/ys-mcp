---
name: acme-photo-carousel
description: 照片輪播的寫法。
applies_to:
  blocks: [ys-acme/photo-carousel, ys-acme/photo]
order: 30
---

# 照片輪播

外層 `ys-acme/photo-carousel` 裝多張 `ys-acme/photo`；每排張數寫在 `vis`（`d` 桌機、`t` 平板、`m` 手機）。

```
<!-- wp:ys-acme/photo-carousel {"eyebrow":"WORKS","title":"作品集"} -->
<!-- wp:ys-acme/photo {"imageId":201,"imageAlt":"作品一","title":"作品一","description":"一句說明"} /-->
<!-- wp:ys-acme/photo {"imageId":202,"imageAlt":"作品二"} /-->
<!-- /wp:ys-acme/photo-carousel -->
```
