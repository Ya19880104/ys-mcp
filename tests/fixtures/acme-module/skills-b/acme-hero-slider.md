---
name: acme-hero-slider
description: 首頁主視覺輪播的寫法：版型、按鈕欄位與常見錯誤。
applies_to:
  blocks: [ys-acme/hero-slider, ys-acme/hero-slide]
order: 20
---

# 主視覺輪播（ys-acme/hero-slider）

外層是 `ys-acme/hero-slider`，每張投影片是 `ys-acme/hero-slide`。投影片的 `layout` 決定版型：`text`（文字）、`image`（整張圖片）、`split`（左文右圖）。按鈕寫在投影片的 `buttons`，每個按鈕只有 `label`、`url`、`newTab`、`variant` 四個欄位。

單張的標題、副標顏色用投影片的 `acmeDesign`（`slideTitle`、`sub`）；整個輪播一次設定用輪播的 `acmeDesign.allSlideTitles`。

## 寫法 1

```
<!-- wp:ys-acme/hero-slider {"kind":"text"} -->
<!-- wp:ys-acme/hero-slide {"layout":"text","title":"標題","sub":"副標","text":"內文","buttons":[{"label":"了解更多","url":"/about/","newTab":false,"variant":"solid"}]} /-->
<!-- /wp:ys-acme/hero-slider -->
```

## 寫法 2

```
<!-- wp:ys-acme/hero-slider {"kind":"text"} -->
<!-- wp:ys-acme/hero-slide {"layout":"text","title":"第一張","buttons":[{"label":"了解更多","url":"/about/","newTab":false,"variant":"solid"},{"label":"逛逛商品","url":"/shop/","newTab":false,"variant":"line"}]} /-->
<!-- wp:ys-acme/hero-slide {"layout":"text","tone":"dark","bgColor":"#111827","title":"第二張","textAlign":"center"} /-->
<!-- /wp:ys-acme/hero-slider -->
```

## 寫法 3

```
<!-- wp:ys-acme/hero-slider {"kind":"image"} -->
<!-- wp:ys-acme/hero-slide {"layout":"image","imageId":101,"imageAlt":"圖片說明","url":"/events/"} /-->
<!-- /wp:ys-acme/hero-slider -->
```

## 寫法 4

```
<!-- wp:ys-acme/hero-slider {"kind":"text"} -->
<!-- wp:ys-acme/hero-slide {"layout":"split","imageId":104,"imageAlt":"商品","title":"左文右圖","buttons":[{"label":"逛逛商品","url":"/shop/","newTab":false,"variant":"line"}]} /-->
<!-- /wp:ys-acme/hero-slider -->
```

## 寫法 5

```
<!-- wp:ys-acme/hero-slider {"kind":"text","heightDesktop":"600px","heightMobile":"480px"} -->
<!-- wp:ys-acme/hero-slide {"layout":"text","photoShade":true,"imageId":105,"title":"照片底","buttons":[{"label":"官方說明","url":"https://example.com/guide/","newTab":true,"variant":"text"}]} /-->
<!-- /wp:ys-acme/hero-slider -->
```

## 寫法 6

```
<!-- wp:ys-acme/hero-slider {"kind":"image","ratio":"16:9","mobileVersion":true} -->
<!-- wp:ys-acme/hero-slide {"layout":"image","imageId":107,"mobileImageId":108,"imageAlt":"橫幅","url":"/sale/","newTab":false} /-->
<!-- /wp:ys-acme/hero-slider -->
```

## 寫法 7

```
<!-- wp:ys-acme/hero-slider {"kind":"text"} -->
<!-- wp:ys-acme/hero-slide {"layout":"text","title":"只有文字","sub":"沒有按鈕","textAlign":"right"} /-->
<!-- /wp:ys-acme/hero-slider -->
```

## 寫法 8

```
<!-- wp:ys-acme/hero-slider {"kind":"text"} -->
<!-- wp:ys-acme/hero-slide {"layout":"text","title":"改標題顏色","buttons":[{"label":"了解更多","url":"/about/","newTab":false,"variant":"solid"}],"acmeDesign":{"slideTitle":{"d":{"color":"#c2410c"}}}} /-->
<!-- /wp:ys-acme/hero-slider -->
```

## 寫法 9

```
<!-- wp:ys-acme/hero-slider {"kind":"text","acmeDesign":{"allSlideTitles":{"d":{"color":"#0f766e"}}}} -->
<!-- wp:ys-acme/hero-slide {"layout":"text","title":"第一張","sub":"副標","acmeDesign":{"sub":{"d":{"color":"#ffffff"}}}} /-->
<!-- /wp:ys-acme/hero-slider -->
```

## 不要這樣寫

按鈕沒有顏色欄位，顏色由按鈕的 `variant` 決定。

```html 反例
<!-- wp:ys-acme/hero-slider {"kind":"text"} -->
<!-- wp:ys-acme/hero-slide {"layout":"text","title":"標題","buttons":[{"label":"了解更多","url":"/about/","color":"orange"}],"acmeDesign":{"box":{"d":{"padding":"10px"}}}} /-->
<!-- /wp:ys-acme/hero-slider -->
```
