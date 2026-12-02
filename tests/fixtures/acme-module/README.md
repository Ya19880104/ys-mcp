# 假模組 ys-acme 夾具（selftest-040b3、selftest-040b4 用）

自己寫的假模組資料，不是任何網站的資料，不進打包（`.distignore` 排除 `/tests`）。

| 檔案 | 內容 |
|------|------|
| `blocks.json` | 假模組 `ys-acme` 的 22 個區塊（屬性、`parent`、`supports`、block.json 的 `example`，含巢狀的 `innerBlocks`）。每個區塊都有設計用的物件屬性 `acmeDesign`（`type: object`、預設空物件）。 |
| `skills-a/` | 給 selftest-040b3：7 個 `.md`（有區塊標記的 fence 8 段，另有 1 段標「反例」）、`.json` 範例 17 個（hero-slider 9、photo-carousel 2、product-blocks 6）。`acmeDesign` 沒有任何範例。 |
| `skills-b/` | 給 selftest-040b4：同上，多 3 個 `.json` 範例與 2 段 fence（共 20 個範例、10 段 fence），用到 `acmeDesign` 的 `slideTitle`、`sub`（投影片）與 `allSlideTitles`（輪播）。反例那段另寫了 `acmeDesign.box`。 |
| `generate.py` | 產生上面這些檔案的腳本：`python generate.py <輸出資料夾>`。產生前核對範例用到的屬性都有宣告、列舉值都合法。 |

測試執行時把這些內容寫進暫時模組（`wp-content/plugins/ysmcp03-040b3-acme`、`ysmcp03-040b4-acme`），區塊命名空間 `ys-acme/` 換成 `ysmcp03acme/`、`ysmcp03ac4/`，跑完刪掉。

涵蓋的規則：

- 巢狀範例：`.json` 範例的 `block` 是外層輪播時，`markup` 裡每張投影片的子欄位也算定義；block.json 的 `example.innerBlocks` 一樣。
- `.md` 的 fence：資訊字串標「反例」的那段不算定義（按鈕的 `color`、`acmeDesign.box` 照樣拒收）。
- 宣告過的頂層物件屬性：`acmeDesign` 沒有範例時（skills-a）寫任何子鍵都不算自創；有範例時（skills-b）範例聯集以外的子鍵拒收。
- 保留前綴：測試替假模組宣告類別前綴 `acme-`，手寫在 `className` 的 `acme-` 類別拒收。
