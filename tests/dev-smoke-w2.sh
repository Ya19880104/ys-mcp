#!/bin/bash
# YS MCP v0.2 W2：YS CART 全支援的 DEV 實測（本機 curl 打 DEV；核准、資料讀回經 ssh 跑 wp-cli）
#
# 前置（呼叫端建立、測完由呼叫端用 tests/w2-fixture.php teardown 清）：
#   - wp eval-file tests/w2-fixture.php setup <管理員ID>：管理員 ysmcptest_w2_admin 等測試帳號。
#   - 代理 W 綁 ysmcptest_w2_admin，授權整個 yscart 工具包（wp ys-mcp grant set <W> --pack=yscart）。
#   - wp eval-file tests/w2-fixture.php buyer <密碼>：瀏覽器下單用的測試會員 ysmcptest_w2_buyer。
#
# 分兩段，中間用真的瀏覽器下單（tests/w2-browser-order.cjs）：
#   PHASE=1：工具清單、分類、品牌（建立→刪除，核准）、多規格商品（圖片網址＋分類）建立與上架、前台、圖片網址防護、庫存、
#            商品內容、規格改價（核准）、優惠券建立（一律停用）→ 修改（核准）→ 啟用（核准）、add-on 關鍵字建立→刪除（核准）。
#            最後印 W2_* 給瀏覽器與第二段用。
#   PHASE=2（要 W2_ORDER、W2_PRODUCT、W2_COUPON、W2_CATEGORY、W2_SLUG）：訂單折扣讀回、追蹤號、備註、帳單地址、
#            測試會員的生日與等級（核准）、改狀態（核准）、取消後丟垃圾桶被 YS CART 擋、優惠券停用→刪除（核准）、
#            設定來回（核准、先備份原值）、金流秘密與憑證、其他讀取工具、商品複製→垃圾桶→還原→永久刪除、分類刪除（核准）、
#            稽核、錯誤紀錄。
#
#   URL=https://<DEV 站>/wp-json/ys-mcp/v1/mcp SITE=https://<DEV 站> SSH_HOST=… WP_PATH=… KEY_W=… AGENT_W=… PHASE=1 bash tests/dev-smoke-w2.sh
#
# 每項印 PASS／FAIL，最後印總數；有 FAIL 就以 1 結束。只動自己建的測試商品、分類、品牌、優惠券、關鍵字、訂單與測試會員；設定只改 shop_phone 並改回原值。

set -u
: "${URL:?請先設定這個環境變數（用法見檔頭）}" "${SITE:?請先設定這個環境變數（用法見檔頭）}" "${SSH_HOST:?請先設定這個環境變數（用法見檔頭）}" "${WP_PATH:?請先設定這個環境變數（用法見檔頭）}" "${KEY_W:?請先設定這個環境變數（用法見檔頭）}" "${AGENT_W:?請先設定這個環境變數（用法見檔頭）}" "${PHASE:?請先設定這個環境變數（用法見檔頭）}"

PASS=0
FAIL=0
LAST_CODE=''
LAST_BODY=''
LAST_AP=''
APPROVALS=''
TMP_DIR="${TMP_DIR:-$(mktemp -d)}"
PY="${PY:-python}"
IMG_URL="${IMG_URL:-https://www.google.com/images/branding/googlelogo/2x/googlelogo_color_272x92dp.png}"

wpcli() {
	# DEV 的 wp-cli phar 在 PHP 8.5 會印 Colors.php 的 Deprecated，濾掉。
	ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp $*" 2>&1 | grep -v -E 'Colors.php|^Deprecated: *$|^$'
}

rpc() { # rpc <json>
	printf '%s' "$1" > "$TMP_DIR/request.json"
	LAST_CODE=$(curl -sS --max-time 120 -o "$TMP_DIR/body" -w '%{http_code}' -X POST "$URL" \
		-H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' -H 'MCP-Protocol-Version: 2025-11-25' \
		-H "Authorization: Bearer $KEY_W" --data-binary @"$TMP_DIR/request.json")
	LAST_BODY=$(cat "$TMP_DIR/body")
}

call() { # call <tool（不含前綴）> <arguments-json>
	rpc "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/call\",\"params\":{\"name\":\"ys-mcp__yscart-$1\",\"arguments\":$2}}"
}

check() {
	if [ "$2" = "1" ]; then
		PASS=$((PASS + 1))
		echo "PASS  $1"
	else
		FAIL=$((FAIL + 1))
		echo "FAIL  $1"
		echo "      HTTP $LAST_CODE  ${LAST_BODY:0:700}"
	fi
}

has() { case "$LAST_BODY" in *"$1"*) echo 1 ;; *) echo 0 ;; esac; }
hasnt() { case "$LAST_BODY" in *"$1"*) echo 0 ;; *) echo 1 ;; esac; }
both() { [ "$1" = "1" ] && [ "$2" = "1" ] && echo 1 || echo 0; }
eq() { [ "$1" = "$2" ] && echo 1 || echo 0; }
ok() { both "$(has '"isError":false')" "$(eq "$LAST_CODE" 200)"; }
err() { has '"isError":true'; }
# 被擋（工具回錯誤，或參數不合 schema 被 MCP 層擋下）。
rejected() { { [ "$(has '"isError":true')" = 1 ] || [ "$(has '"error":{')" = 1 ]; } && echo 1 || echo 0; }

# jget <a.b.0.c>：上一個回應的 result.structuredContent 取值（字串原樣、其他印 JSON）。
jget() {
	"$PY" -I -c '
import json, sys
sys.stdout.reconfigure(encoding="utf-8")
try:
    d = json.load(open(sys.argv[1], encoding="utf-8"))["result"]["structuredContent"]
    for k in sys.argv[2].split("."):
        d = d[int(k)] if isinstance(d, list) else d[k]
    print(d if isinstance(d, str) else json.dumps(d, ensure_ascii=False))
except Exception:
    print("")
' "$TMP_DIR/body" "$1"
}

approval_of() { printf '%s' "$LAST_BODY" | grep -o '核准單 #[0-9]*' | grep -o '[0-9]*' | head -1; }
db1() { wpcli db query "\"$1\"" --skip-column-names | tr -d '\r'; }
max_approval() { db1 "SELECT COALESCE(MAX(id),0) FROM ${PREFIX}ys_mcp_approvals"; }
preview_of() { db1 "SELECT human_preview FROM ${PREFIX}ys_mcp_approvals WHERE id=$1"; }

# approved <tool> <args>：第一次呼叫開核准單（PREVIEW 存預覽）→ 核准 → 帶單號重送。
approved() {
	call "$1" "$2"
	LAST_AP=$(approval_of)
	PREVIEW=''
	if [ -z "$LAST_AP" ]; then
		return 1
	fi
	APPROVALS="$APPROVALS $LAST_AP"
	PREVIEW=$(preview_of "$LAST_AP")
	wpcli ys-mcp approval approve "$LAST_AP" >/dev/null
	call "$1" "${2%\}},\"_ys_approval_id\":$LAST_AP}"
}
pv_has() { case "$PREVIEW" in *"$1"*) echo 1 ;; *) echo 0 ;; esac; }

PREFIX=$(wpcli db prefix | tr -d '\r')
LOG_FILE="$(dirname "$WP_PATH")/php-error.log"
LOG_START=$(ssh -o BatchMode=yes "$SSH_HOST" "wc -l < '$LOG_FILE'" | tr -d '\r ')
AUDIT_START=$(db1 "SELECT COALESCE(MAX(id),0) FROM ${PREFIX}ys_mcp_audit")

if [ "$PHASE" = "1" ]; then
	echo "== 1. 工具清單 =="
	rpc '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
	N=$(printf '%s' "$LAST_BODY" | grep -o '"name":"ys-mcp__yscart-' | wc -l | tr -d ' ')
	check "yscart 工具 56 個（DEV 有分潤、智慧搜尋、內容權限、多溫層；實際 $N）" "$(eq "$N" 56)"
	BAD=$(printf '%s' "$LAST_BODY" | grep -o '"name":"ys-mcp__yscart-[^"]*"' | grep -c -E 'refund|charge|capture|void|payout|commission|bonus|point|credit-(add|deduct|grant|adjust|issue|revoke)|subscription-(cancel|skip|renew|reschedule)')
	check "沒有退款、扣款、請款、作廢、撥款、佣金、紅利、購物金寫入、訂閱動作的工具（$BAD 個）" "$(eq "$BAD" 0)"
	for t in product-create product-variants-update product-stock-update order-status-update order-note-add order-tracking-update promotion-create promotion-set-active settings-update addon-read; do
		check "有 $t" "$(has "\"name\":\"ys-mcp__yscart-$t\"")"
	done

	echo "== 2. 分類 =="
	call category-save '{"fields":{"name":"ysmcptest-w2-分類","slug":"ysmcptest-w2-cat"}}'
	W2_CATEGORY=$(jget id)
	check "category-save 新增分類 #$W2_CATEGORY" "$(both "$(ok)" "$(eq "$(db1 "SELECT name FROM ${PREFIX}ys_ec_categories WHERE id=${W2_CATEGORY:-0}")" 'ysmcptest-w2-分類')")"
	call categories-list '{"search":"ysmcptest"}'
	check "categories-list 找到測試分類" "$(both "$(ok)" "$(has 'ysmcptest-w2-分類')")"
	call brand-save '{"fields":{"brand_name":"ysmcptest-w2-品牌","brand_slug":"ysmcptest-w2-brand"}}'
	W2_BRAND=$(jget id)
	check "brand-save 新增品牌 #$W2_BRAND" "$(both "$(ok)" "$(eq "$(db1 "SELECT name FROM ${PREFIX}ys_ec_brands WHERE id=${W2_BRAND:-0}")" 'ysmcptest-w2-品牌')")"
	call brands-list '{"search":"ysmcptest"}'
	check "brands-list 找到測試品牌" "$(both "$(ok)" "$(has 'ysmcptest-w2-品牌')")"
	approved brand-delete "{\"ids\":[${W2_BRAND:-0}]}"
	# YS CART 的品牌刪除是軟刪除（YSBrand::delete_checked 改成停用、資料列留著）；工具要照實回 deactivated。
	check "brand-delete 走核准單 #$LAST_AP（預覽列出品牌名與停用保留）" "$(both "$(pv_has 'ysmcptest-w2-品牌')" "$(pv_has '停用保留')")"
	check "brand-delete 後 YS CART 停用保留（DB is_active=0），工具回 deactivated" "$(both "$(both "$(ok)" "$(has 'deactivated')")" "$(eq "$(db1 "SELECT is_active FROM ${PREFIX}ys_ec_brands WHERE id=${W2_BRAND:-0}")" 0)")"

	echo "== 3. 多規格商品（圖片網址、分類）=="
	call product-create "{\"title\":\"ysmcptest-w2-x\",\"image\":{\"url\":\"http://127.0.0.1/a.png\"}}"
	check "圖片網址指向內網 → 拒絕" "$(err)"
	call product-create "{\"title\":\"ysmcptest-w2-x\",\"image\":{\"url\":\"http://169.254.169.254/latest/meta-data/\"}}"
	check "圖片網址指向雲端中繼資料位址 → 拒絕" "$(err)"
	call product-create "{\"title\":\"ysmcptest-w2-x\",\"image\":{\"url\":\"https://www.google.com/robots.txt\"}}"
	check "圖片網址不是圖片 → 拒絕" "$(err)"
	check "被拒時沒有建商品" "$(eq "$(db1 "SELECT COUNT(*) FROM ${PREFIX}ys_ec_products WHERE title='ysmcptest-w2-x'")" 0)"
	ARGS="{\"title\":\"ysmcptest-w2-多規格\",\"slug\":\"ysmcptest-w2-variable\",\"type\":\"variable\",\"description\":\"<p>W2 測試商品</p>\",\"short_description\":\"W2 短描述\",\"category_ids\":[$W2_CATEGORY],\"image\":{\"url\":\"$IMG_URL\"},\"attributes\":[{\"name\":\"顏色\",\"values\":[\"紅\",\"藍\"]},{\"name\":\"尺寸\",\"values\":[\"S\",\"M\"]}],\"variants\":[{\"attributes\":{\"顏色\":\"紅\",\"尺寸\":\"S\"},\"price\":500,\"sku\":\"YSMCPTEST-W2-RS\",\"stock_qty\":10},{\"attributes\":{\"顏色\":\"紅\",\"尺寸\":\"M\"},\"price\":520,\"sku\":\"YSMCPTEST-W2-RM\",\"stock_qty\":10},{\"attributes\":{\"顏色\":\"藍\",\"尺寸\":\"S\"},\"price\":500,\"sale_price\":450,\"sku\":\"YSMCPTEST-W2-BS\",\"stock_qty\":5},{\"attributes\":{\"顏色\":\"藍\",\"尺寸\":\"M\"},\"price\":520,\"sku\":\"YSMCPTEST-W2-BM\",\"stock_qty\":0}],\"seo_title\":\"ysmcptest W2 SEO\"}"
	call product-create "$ARGS"
	W2_PRODUCT=$(jget id)
	W2_SLUG=$(jget slug)
	V0=$(jget variants.items.0.id); V1=$(jget variants.items.1.id); V3=$(jget variants.items.3.id)
	check "product-create：#$W2_PRODUCT 草稿、4 個規格、圖片已下載到媒體庫" "$(both "$(ok)" "$(both "$(eq "$(jget status)" draft)" "$(both "$(eq "$(jget media.image.sideloaded)" true)" "$([ -n "$V3" ] && echo 1 || echo 0)")")")"
	ATT=$(jget media.image.attachment_id)
	check "附件 #$ATT 是圖片" "$(eq "$(db1 "SELECT post_mime_type FROM ${PREFIX}posts WHERE ID=${ATT:-0}")" image/png)"
	check "DB：分類關聯、4 個規格" "$(both "$(eq "$(db1 "SELECT COUNT(*) FROM ${PREFIX}ys_ec_product_categories WHERE product_id=$W2_PRODUCT AND category_id=$W2_CATEGORY")" 1)" "$(eq "$(db1 "SELECT COUNT(*) FROM ${PREFIX}ys_ec_product_variants WHERE product_id=$W2_PRODUCT")" 4)")"
	# sec2：上架一律要核准，預覽列出各規格的價格與特價。
	approved product-status-update "{\"product_id\":$W2_PRODUCT,\"status\":\"publish\"}"
	check "product-status-update 上架走核准單 #$LAST_AP，預覽列出各規格價格與特價" "$(both "$(pv_has '價格 500.00、特價 450.00')" "$(pv_has '價格 520.00')")"
	check "核准後上架、DB 狀態 publish" "$(both "$(ok)" "$(eq "$(db1 "SELECT status FROM ${PREFIX}ys_ec_products WHERE id=$W2_PRODUCT")" publish)")"
	C=$(curl -s -o "$TMP_DIR/front.html" -w '%{http_code}' --max-time 90 "$SITE/shop/$W2_SLUG/")
	LAST_CODE=$C; LAST_BODY=$(cat "$TMP_DIR/front.html")
	check "前台 /shop/$W2_SLUG/ 回 200" "$(eq "$C" 200)"
	check "前台顯示 4 個規格 SKU 與屬性按鈕" "$(both "$(both "$(has 'YSMCPTEST-W2-RS')" "$(has 'YSMCPTEST-W2-BM')")" "$(both "$(has 'data-value="紅"')" "$(has 'data-value="M"')")")"
	check "前台有主圖" "$(has 'googlelogo_color_272x92dp')"

	echo "== 4. 庫存 =="
	call product-stock-update "{\"product_id\":$W2_PRODUCT,\"variant_id\":$V0,\"mode\":\"adjust\",\"delta\":-2}"
	check "adjust -2 → 8" "$(both "$(ok)" "$(eq "$(db1 "SELECT stock_qty FROM ${PREFIX}ys_ec_product_variants WHERE id=$V0")" 8)")"
	call product-stock-update "{\"product_id\":$W2_PRODUCT,\"variant_id\":$V3,\"mode\":\"set\",\"quantity\":7,\"expected_stock\":3}"
	check "set 帶錯的 expected_stock → 拒絕" "$(both "$(err)" "$(eq "$(db1 "SELECT stock_qty FROM ${PREFIX}ys_ec_product_variants WHERE id=$V3")" 0)")"
	call product-stock-update "{\"product_id\":$W2_PRODUCT,\"variant_id\":$V3,\"mode\":\"set\",\"quantity\":7,\"expected_stock\":0}"
	check "set 0 → 7" "$(both "$(ok)" "$(eq "$(db1 "SELECT stock_qty FROM ${PREFIX}ys_ec_product_variants WHERE id=$V3")" 7)")"
	call product-stock-update "{\"product_id\":$W2_PRODUCT,\"variant_id\":$V1,\"mode\":\"adjust\",\"delta\":-50}"
	check "不夠減 → 拒絕、庫存不動" "$(both "$(err)" "$(eq "$(db1 "SELECT stock_qty FROM ${PREFIX}ys_ec_product_variants WHERE id=$V1")" 10)")"
	call product-stock-update "{\"product_id\":$W2_PRODUCT,\"mode\":\"adjust\",\"delta\":1}"
	check "多規格商品沒給 variant_id → 拒絕" "$(err)"

	echo "== 5. 商品內容與規格價格 =="
	call product-get "{\"product_id\":$W2_PRODUCT,\"include_content\":false}"
	HASH=$(jget hash)
	call product-update "{\"product_id\":$W2_PRODUCT,\"expected_hash\":\"$HASH\",\"short_description\":\"W2 短描述（MCP 改）\",\"seo_description\":\"ysmcptest SEO 描述\"}"
	check "product-update 改短描述與 SEO 描述" "$(both "$(ok)" "$(eq "$(db1 "SELECT CONCAT(short_description,'|',seo_description) FROM ${PREFIX}ys_ec_products WHERE id=$W2_PRODUCT")" 'W2 短描述（MCP 改）|ysmcptest SEO 描述')")"
	call product-update "{\"product_id\":$W2_PRODUCT,\"expected_hash\":\"00000000000000000000000000000000\",\"short_description\":\"x\"}"
	check "product-update hash 不符 → 拒絕" "$(err)"
	call product-get "{\"product_id\":$W2_PRODUCT,\"include_content\":false}"
	HASH=$(jget hash)
	B=$(max_approval)
	call product-variants-update "{\"product_id\":$W2_PRODUCT,\"expected_hash\":\"$HASH\",\"update\":[{\"variant_id\":$V1,\"price\":530,\"expected_price\":999}]}"
	check "規格改價 expected_price 不符 → 開單前就拒絕" "$(both "$(err)" "$(eq "$(max_approval)" "$B")")"
	approved product-variants-update "{\"product_id\":$W2_PRODUCT,\"expected_hash\":\"$HASH\",\"update\":[{\"variant_id\":$V1,\"price\":530,\"expected_price\":520}]}"
	check "規格改價走核准單 #$LAST_AP，預覽列出 520.00 → 530" "$(pv_has '520.00 → 530')"
	check "核准後改價成功、DB 讀回 530.00" "$(both "$(ok)" "$(eq "$(db1 "SELECT price FROM ${PREFIX}ys_ec_product_variants WHERE id=$V1")" 530.00)")"

	echo "== 6. 優惠券：建立一律停用 → 啟用（核准）=="
	call promotion-create '{"kind":"coupon","fields":{"code":"YSMCPTEST-W2","discount_type":"fixed","discount_value":"50","is_active":true}}'
	check "建立時帶啟用 → 拒絕" "$(err)"
	call promotion-create "{\"kind\":\"coupon\",\"fields\":{\"code\":\"YSMCPTEST-W2\",\"description\":\"ysmcptest W2\",\"discount_type\":\"fixed\",\"discount_value\":\"50\",\"product_ids[]\":[\"$W2_PRODUCT\"]}}"
	W2_COUPON=$(jget id)
	check "promotion-create 建立優惠券 #$W2_COUPON、停用" "$(both "$(ok)" "$(eq "$(db1 "SELECT CONCAT(is_active,'|',discount_value,'|',product_ids) FROM ${PREFIX}ys_ec_coupons WHERE id=${W2_COUPON:-0}")" "0|50.00|[$W2_PRODUCT]")")"
	call promotions-list '{"kind":"coupon","search":"YSMCPTEST"}'
	check "promotions-list 找到測試優惠券" "$(both "$(ok)" "$(has 'YSMCPTEST-W2')")"
	B=$(max_approval)
	call promotion-update "{\"kind\":\"coupon\",\"id\":$W2_COUPON,\"changes\":{\"is_active\":true},\"expected\":{\"is_active\":false}}"
	check "promotion-update 夾帶啟用欄位 → 開單前就拒絕" "$(both "$(err)" "$(eq "$(max_approval)" "$B")")"
	B=$(max_approval)
	call promotion-update "{\"kind\":\"coupon\",\"id\":$W2_COUPON,\"changes\":{\"description\":\"ysmcptest W2（MCP 改）\"},\"expected\":{\"description\":\"ysmcptest W2\"}}"
	check "promotion-update 沒讀過那一筆 → 不開核准單" "$(both "$(err)" "$(eq "$(max_approval)" "$B")")"
	call admin-form-get "{\"kind\":\"coupon\",\"id\":$W2_COUPON}"
	approved promotion-update "{\"kind\":\"coupon\",\"id\":$W2_COUPON,\"changes\":{\"description\":\"ysmcptest W2（MCP 改）\"},\"expected\":{\"description\":\"ysmcptest W2\"}}"
	check "promotion-update 走核准單 #$LAST_AP，預覽列出新值" "$(pv_has 'ysmcptest W2（MCP 改）')"
	check "核准後 DB 讀回新說明、仍是停用" "$(both "$(ok)" "$(eq "$(db1 "SELECT CONCAT(description,'|',is_active) FROM ${PREFIX}ys_ec_coupons WHERE id=$W2_COUPON")" 'ysmcptest W2（MCP 改）|0')")"
	approved promotion-set-active "{\"kind\":\"coupon\",\"ids\":[$W2_COUPON],\"active\":true}"
	check "啟用走核准單 #$LAST_AP，預覽寫停用 → 啟用" "$(pv_has '停用 → 啟用')"
	check "核准後啟用、DB is_active=1" "$(both "$(ok)" "$(eq "$(db1 "SELECT is_active FROM ${PREFIX}ys_ec_coupons WHERE id=$W2_COUPON")" 1)")"

	echo "== 6b. add-on：智慧搜尋熱門關鍵字 新增 → 刪除（核准）=="
	approved addon-write '{"action":"smart_search.keyword_create","body":{"keyword":"ysmcptest-kw","sort_order":99}}'
	KW=$(db1 "SELECT id FROM ${PREFIX}ys_ss_keywords WHERE keyword='ysmcptest-kw'")
	check "addon-write 新增關鍵字（核准單 #$LAST_AP，預覽列出送出內容）→ DB #$KW" "$(both "$(both "$(ok)" "$(pv_has 'ysmcptest-kw')")" "$([ -n "$KW" ] && echo 1 || echo 0)")"
	approved addon-write "{\"action\":\"smart_search.keyword_delete\",\"id\":${KW:-0}}"
	check "addon-write 刪除關鍵字（核准單 #$LAST_AP）、DB 沒有了" "$(both "$(ok)" "$(eq "$(db1 "SELECT COUNT(*) FROM ${PREFIX}ys_ss_keywords WHERE keyword='ysmcptest-kw'")" 0)")"
	B=$(max_approval)
	call addon-write '{"action":"affiliate.payout_approve","id":1}'
	check "白名單外的 add-on 動作（撥款）→ 拒絕、沒開核准單" "$(both "$(rejected)" "$(eq "$(max_approval)" "$B")")"

	echo
	echo "W2_PRODUCT=$W2_PRODUCT"
	echo "W2_SLUG=$W2_SLUG"
	echo "W2_CATEGORY=$W2_CATEGORY"
	echo "W2_COUPON=$W2_COUPON"
	echo "W2_VARIANT_RS=$V0"
fi

if [ "$PHASE" = "2" ]; then
	: "${W2_ORDER:?請先設定這個環境變數（用法見檔頭）}" "${W2_PRODUCT:?請先設定這個環境變數（用法見檔頭）}" "${W2_COUPON:?請先設定這個環境變數（用法見檔頭）}" "${W2_CATEGORY:?請先設定這個環境變數（用法見檔頭）}"

	echo "== 7. 瀏覽器下的單：折扣讀回 =="
	call order-get "{\"order_id\":$W2_ORDER}"
	check "order-get：優惠券折 50.00、商品是 #$W2_PRODUCT" "$(both "$(ok)" "$(both "$(eq "$(jget amounts.coupon_discount)" 50.00)" "$(eq "$(jget items.0.product_id)" "$W2_PRODUCT")")")"
	ST=$(jget status)
	check "DB：優惠券使用紀錄指向這張單" "$(eq "$(db1 "SELECT COUNT(*) FROM ${PREFIX}ys_ec_coupon_usage WHERE coupon_id=$W2_COUPON AND order_id=$W2_ORDER")" 1)"

	echo "== 8. 訂單：追蹤號、備註、改狀態 =="
	call order-tracking-update "{\"order_id\":$W2_ORDER,\"tracking_number\":\"YSMCPTEST-TRK-001\",\"carrier\":\"ysmcptest 物流\"}"
	check "order-tracking-update、DB 讀回追蹤號" "$(both "$(ok)" "$(eq "$(db1 "SELECT tracking_number FROM ${PREFIX}ys_ec_orders WHERE id=$W2_ORDER")" YSMCPTEST-TRK-001)")"
	call order-note-add "{\"order_id\":$W2_ORDER,\"note\":\"ysmcptest W2：MCP 加的管理員備註\"}"
	NOTE=$(db1 "SELECT COALESCE(admin_note,'') FROM ${PREFIX}ys_ec_orders WHERE id=$W2_ORDER")
	if [ "$(ok)" = "1" ]; then
		check "order-note-add 成功、DB 有備註" "$(case "$NOTE" in *'MCP 加的管理員備註'*) echo 1 ;; *) echo 0 ;; esac)"
	else
		# YS CART 3.0.1 後台備註寫 admin_notes、資料表欄位是 admin_note，後台顯示「已新增」但沒存；工具要照實回報失敗。
		check "order-note-add：YS CART 沒存進去 → 工具照實回報失敗（不謊報成功），DB 沒有半筆" "$(both "$(has '讀回訂單沒有這則備註')" "$(eq "$NOTE" '')")"
	fi
	# sec2：有追蹤號（已出貨）的訂單改帳單收件資料一律要核准，預覽列出改前 → 改後。
	approved order-customer-update "{\"order_id\":$W2_ORDER,\"fields\":{\"billing_address\":\"ysmcptest 測試路 2 號\"}}"
	check "order-customer-update（有追蹤號）走核准單 #$LAST_AP，預覽列出追蹤號與改前 → 改後" "$(both "$(pv_has '追蹤號 YSMCPTEST-TRK-001')" "$(pv_has ' → ysmcptest 測試路 2 號')")"
	check "order-customer-update 改帳單地址、工具與 DB 讀回一致" "$(both "$(ok)" "$(both "$(eq "$(jget verified)" true)" "$(eq "$(db1 "SELECT billing_address FROM ${PREFIX}ys_ec_orders WHERE id=$W2_ORDER")" 'ysmcptest 測試路 2 號')")")"
	call order-customer-update "{\"order_id\":$W2_ORDER,\"fields\":{\"status\":\"completed\"}}"
	check "order-customer-update 只收 billing_*、shipping_*" "$(rejected)"

	echo "== 8b. 測試會員：生日、等級（核准）=="
	CID=$(db1 "SELECT customer_id FROM ${PREFIX}ys_ec_orders WHERE id=$W2_ORDER")
	BD=$(db1 "SELECT COALESCE(birthday,'') FROM ${PREFIX}ys_ec_customers WHERE id=${CID:-0}")
	TIER=$(db1 "SELECT COALESCE(tier_id,0) FROM ${PREFIX}ys_ec_customers WHERE id=${CID:-0}")
	EXP_BD=''
	[ -n "$BD" ] && EXP_BD=",\"expected_birthday\":\"$BD\""
	# 生日挑不是本月的月份，避免當場觸發生日購物金。
	approved customer-birthday-update "{\"customer_id\":${CID:-0},\"birthday\":\"1990-03-15\",\"reason\":\"ysmcptest W2 測試\"$EXP_BD}"
	check "customer-birthday-update 走核准單 #$LAST_AP（預覽列出新生日）、DB 讀回" "$(both "$(pv_has '1990-03-15')" "$(both "$(ok)" "$(eq "$(db1 "SELECT birthday FROM ${PREFIX}ys_ec_customers WHERE id=${CID:-0}")" 1990-03-15)")")"
	NEW_TIER=$(db1 "SELECT id FROM ${PREFIX}ys_ec_member_tiers WHERE is_active=1 AND id<>${TIER:-0} ORDER BY level ASC, id ASC LIMIT 1")
	B=$(max_approval)
	call customer-tier-assign "{\"customer_id\":${CID:-0},\"tier_id\":${NEW_TIER:-0},\"expected_tier_id\":999}"
	check "customer-tier-assign expected_tier_id 不符 → 開單前就拒絕" "$(both "$(err)" "$(eq "$(max_approval)" "$B")")"
	approved customer-tier-assign "{\"customer_id\":${CID:-0},\"tier_id\":${NEW_TIER:-0},\"expected_tier_id\":${TIER:-0}}"
	check "customer-tier-assign 走核准單 #$LAST_AP、DB 等級 $TIER → $NEW_TIER" "$(both "$(ok)" "$(eq "$(db1 "SELECT tier_id FROM ${PREFIX}ys_ec_customers WHERE id=${CID:-0}")" "$NEW_TIER")")"

	B=$(max_approval)
	call order-status-update "{\"order_id\":$W2_ORDER,\"status\":\"cancelled\",\"expected_status\":\"processing-not-this\"}"
	check "expected_status 不符 → 開單前就拒絕" "$(both "$(err)" "$(eq "$(max_approval)" "$B")")"
	call order-status-update "{\"order_id\":$W2_ORDER,\"status\":\"refunded\",\"expected_status\":\"$ST\"}"
	check "改成已退款 → 拒絕（不提供）" "$(both "$(err)" "$(eq "$(max_approval)" "$B")")"
	approved order-status-update "{\"order_id\":$W2_ORDER,\"status\":\"cancelled\",\"expected_status\":\"$ST\"}"
	check "改狀態走核准單 #$LAST_AP，預覽列出寄信與會執行的動作" "$(both "$(pv_has '寄信')" "$(pv_has '會執行')")"
	check "ATM 代碼單：預覽說明會先向 PayUni 查詢、原代碼仍可能有效" "$(both "$(pv_has '先向 PayUni 查詢')" "$(pv_has '原本的繳費代碼仍可能有效')")"
	check "核准後取消成功、DB 狀態 cancelled" "$(both "$(ok)" "$(eq "$(db1 "SELECT status FROM ${PREFIX}ys_ec_orders WHERE id=$W2_ORDER")" cancelled)")"
	call order-status-update "{\"order_id\":$W2_ORDER,\"status\":\"cancelled\",\"expected_status\":\"$ST\",\"_ys_approval_id\":$LAST_AP}"
	check "同一張核准單再用 → 拒絕" "$(err)"
	# 取消後 YS CART 會監控原繳費代碼，監控結束前不准丟垃圾桶；工具要照實轉告，不能繞過。
	approved order-trash "{\"order_id\":$W2_ORDER}"
	check "order-trash（核准單 #$LAST_AP）：繳費代碼監控中 → YS CART 拒絕、工具照實轉告，DB 仍是 cancelled" "$(both "$(both "$(err)" "$(has '監控')")" "$(eq "$(db1 "SELECT status FROM ${PREFIX}ys_ec_orders WHERE id=$W2_ORDER")" cancelled)")"

	echo "== 9. 優惠券：停用 → 刪除（核准）=="
	approved promotion-set-active "{\"kind\":\"coupon\",\"ids\":[$W2_COUPON],\"active\":false}"
	check "停用（核准單 #$LAST_AP）、DB is_active=0" "$(both "$(ok)" "$(eq "$(db1 "SELECT is_active FROM ${PREFIX}ys_ec_coupons WHERE id=$W2_COUPON")" 0)")"
	approved promotion-delete "{\"kind\":\"coupon\",\"ids\":[$W2_COUPON]}"
	LEFT=$(db1 "SELECT COUNT(*) FROM ${PREFIX}ys_ec_coupons WHERE id=$W2_COUPON AND is_active=1")
	check "刪除（核准單 #$LAST_AP）：YS CART 對用過的券保留並停用，工具照實回報" "$(both "$(ok)" "$(both "$(has 'deactivated')" "$(eq "$LEFT" 0)")")"

	echo "== 10. 設定：讀、改、改回（核准）=="
	call settings-get '{"section":"store_general"}'
	ORIG=$("$PY" -I -c 'import json,sys; d=json.load(open(sys.argv[1],encoding="utf-8"))["result"]["structuredContent"]; print(next((f.get("value") or "") for f in d["fields"] if f["name"]=="shop_phone"))' "$TMP_DIR/body")
	DBORIG=$(db1 "SELECT setting_value FROM ${PREFIX}ys_ec_settings WHERE setting_key='shop_phone'")
	printf '%s' "$DBORIG" > "$TMP_DIR/backup-shop_phone.txt"
	check "settings-get 讀到 shop_phone，和 DB 一致（原值已備份到 $TMP_DIR）" "$(both "$(ok)" "$(eq "$ORIG" "$DBORIG")")"
	SET_MD5=$(db1 "SELECT MD5(GROUP_CONCAT(setting_key,'=',COALESCE(setting_value,'') ORDER BY setting_key SEPARATOR '|')) FROM ${PREFIX}ys_ec_settings WHERE setting_key<>'shop_phone'")
	approved settings-update "{\"section\":\"store_general\",\"changes\":{\"shop_phone\":\"02-2345-6789\"},\"expected\":{\"shop_phone\":\"$ORIG\"}}"
	check "改設定走核准單 #$LAST_AP，預覽列出前後值" "$(pv_has '02-2345-6789')"
	check "核准後改好、讀回一致" "$(both "$(ok)" "$(both "$(eq "$(jget readback.verified)" true)" "$(eq "$(db1 "SELECT setting_value FROM ${PREFIX}ys_ec_settings WHERE setting_key='shop_phone'")" 02-2345-6789)")")"
	check "同一張表單的其他設定沒被動到" "$(eq "$(db1 "SELECT MD5(GROUP_CONCAT(setting_key,'=',COALESCE(setting_value,'') ORDER BY setting_key SEPARATOR '|')) FROM ${PREFIX}ys_ec_settings WHERE setting_key<>'shop_phone'")" "$SET_MD5")"
	approved settings-update "{\"section\":\"store_general\",\"changes\":{\"shop_phone\":\"$ORIG\"},\"expected\":{\"shop_phone\":\"02-2345-6789\"}}"
	check "改回原值（核准單 #$LAST_AP）、DB 讀回原值" "$(both "$(ok)" "$(eq "$(db1 "SELECT setting_value FROM ${PREFIX}ys_ec_settings WHERE setting_key='shop_phone'")" "$DBORIG")")"

	echo "== 11. 金流秘密與憑證 =="
	call settings-get '{"section":"payuni"}'
	check "payuni：Hash Key 標 secret、不能改" "$(both "$(ok)" "$("$PY" -I -c 'import json,sys; d=json.load(open(sys.argv[1],encoding="utf-8"))["result"]["structuredContent"]; f=[x for x in d["fields"] if x["name"]=="payuni_hash_key"]; print(1 if f and f[0].get("secret") and f[0]["writable"] is False and (f[0].get("value") is None or str(f[0]["value"]).startswith("[ys-mcp-masked")) else 0)' "$TMP_DIR/body")")"
	check "payuni：商店代號遮蔽到剩後 4 碼、不能改" "$("$PY" -I -c 'import json,sys; d=json.load(open(sys.argv[1],encoding="utf-8"))["result"]["structuredContent"]; f=[x for x in d["fields"] if x["name"]=="payuni_merchant_id"]; print(1 if f and f[0].get("masked") and f[0]["writable"] is False and str(f[0]["value"]).startswith("••••") else 0)' "$TMP_DIR/body")"
	B=$(max_approval)
	call settings-update '{"section":"payuni","changes":{"payuni_hash_key":"attacker"},"expected":{"payuni_hash_key":null}}'
	check "改 Hash Key → 拒絕、沒開核准單" "$(both "$(both "$(err)" "$(has '秘密欄位')")" "$(eq "$(max_approval)" "$B")")"
	call settings-update '{"section":"payuni","changes":{"payuni_merchant_id":"X1"},"expected":{"payuni_merchant_id":"x"}}'
	check "改商店代號 → 拒絕、沒開核准單" "$(both "$(err)" "$(eq "$(max_approval)" "$B")")"
	call settings-update '{"section":"payuni","changes":{"payuni_test_mode":false,"payuni_hash_iv":"x"},"expected":{"payuni_test_mode":true,"payuni_hash_iv":null}}'
	check "一般欄位夾帶秘密欄位 → 整筆拒絕" "$(both "$(err)" "$(eq "$(max_approval)" "$B")")"

	echo "== 12. 其他讀取工具 =="
	call customers-list '{"search":"ysmcptest","per_page":5}'
	check "customers-list 找到測試會員、Email 遮蔽" "$(both "$(ok)" "$(hasnt 'ysmcptest-w2-buyer@example.com')")"
	call customer-credit-ledger "{\"customer_id\":$CID}"
	check "customer-credit-ledger 唯讀可用" "$(ok)"
	call reports-get '{"report":"sales"}'
	check "reports-get sales" "$(ok)"
	call logs-list '{"channel":"mcp","per_page":5}'
	check "logs-list：有 YS MCP 寫的紀錄" "$(both "$(ok)" "$(has 'YS MCP')")"
	call email-logs-list "{\"order_id\":$W2_ORDER}"
	check "email-logs-list 收件人遮蔽" "$(both "$(ok)" "$(hasnt 'ysmcptest-w2-buyer@example.com')")"
	call subscriptions-list '{"per_page":2}'
	check "subscriptions-list" "$(ok)"
	SUB=$(jget items.0.id)
	if [ -n "$SUB" ]; then
		call subscription-get "{\"subscription_id\":$SUB}"
		check "subscription-get #$SUB 唯讀" "$(both "$(ok)" "$(eq "$(jget id)" "$SUB")")"
	fi
	call admin-form-get "{\"kind\":\"product\",\"id\":$W2_PRODUCT,\"max_choices\":5}"
	check "admin-form-get product：欄位與 hash" "$(both "$(ok)" "$([ -n "$(jget hash)" ] && [ -n "$(jget fields.0.name)" ] && echo 1 || echo 0)")"
	call addon-read '{"action":"affiliate.overview"}'
	check "addon-read 分潤總覽" "$(ok)"
	call settings-sections '{}'
	check "settings-sections 有 payuni 與 store_general" "$(both "$(has '"payuni"')" "$(has '"store_general"')")"

	echo "== 13. 商品：複製 → 垃圾桶 → 還原 → 垃圾桶 → 永久刪除 =="
	call product-duplicate "{\"product_id\":$W2_PRODUCT}"
	DUP=$(jget id)
	check "product-duplicate → #$DUP 草稿" "$(both "$(ok)" "$(eq "$(db1 "SELECT status FROM ${PREFIX}ys_ec_products WHERE id=${DUP:-0}")" draft)")"
	B=$(max_approval)
	call product-delete "{\"product_id\":$DUP}"
	check "沒在垃圾桶就永久刪除 → 開單前就拒絕" "$(both "$(err)" "$(eq "$(max_approval)" "$B")")"
	approved product-trash "{\"product_id\":$DUP}"
	check "移到垃圾桶（核准單 #$LAST_AP）" "$(both "$(ok)" "$(eq "$(db1 "SELECT status FROM ${PREFIX}ys_ec_products WHERE id=$DUP")" trash)")"
	call product-restore "{\"product_id\":$DUP}"
	check "還原、不在垃圾桶" "$(both "$(ok)" "$([ "$(db1 "SELECT status FROM ${PREFIX}ys_ec_products WHERE id=$DUP")" != trash ] && echo 1 || echo 0)")"
	approved product-trash "{\"product_id\":$DUP}" >/dev/null
	approved product-delete "{\"product_id\":$DUP}"
	check "永久刪除（核准單 #$LAST_AP）、DB 沒有這個商品與它的規格" "$(both "$(ok)" "$(eq "$(db1 "SELECT (SELECT COUNT(*) FROM ${PREFIX}ys_ec_products WHERE id=$DUP)+(SELECT COUNT(*) FROM ${PREFIX}ys_ec_product_variants WHERE product_id=$DUP)")" 0)")"
	approved category-delete "{\"ids\":[$W2_CATEGORY]}"
	# YS CART 3.0.1 的分類刪除是軟刪除：分類改停用、商品移出這個分類（商品不刪）、子分類改掛上一層。
	check "category-delete 走核准單 #$LAST_AP（預覽寫明停用保留）" "$(pv_has '停用保留')"
	check "category-delete 後分類停用、測試商品移出分類但還在，工具回 deactivated" "$(both "$(both "$(ok)" "$(has 'deactivated')")" "$(eq "$(db1 "SELECT CONCAT((SELECT is_active FROM ${PREFIX}ys_ec_categories WHERE id=$W2_CATEGORY),'|',(SELECT COUNT(*) FROM ${PREFIX}ys_ec_product_categories WHERE category_id=$W2_CATEGORY),'|',(SELECT COUNT(*) FROM ${PREFIX}ys_ec_products WHERE id=$W2_PRODUCT))")" '0|0|1')")"

	echo "== 14. 稽核 =="
	AUD=$(db1 "SELECT CONCAT(result,':',COUNT(*)) FROM ${PREFIX}ys_mcp_audit WHERE id>$AUDIT_START AND agent_id=$AGENT_W GROUP BY result ORDER BY result" | tr '\n' ' ')
	LAST_BODY="$AUD"
	check "稽核有 success 與 pending（$AUD）" "$(case "$AUD" in *pending:*success:*) echo 1 ;; *) echo 0 ;; esac)"
fi

NEWERR=$(ssh -o BatchMode=yes "$SSH_HOST" "tail -n +$((LOG_START + 1)) '$LOG_FILE' | grep -c -i -E 'ys-mcp|YangSheep.MCP|ys_mcp'" | tr -d '\r ')
LAST_BODY=$(ssh -o BatchMode=yes "$SSH_HOST" "tail -n +$((LOG_START + 1)) '$LOG_FILE' | grep -i -E 'ys-mcp|YangSheep.MCP|ys_mcp' | tail -3")
check "php-error.log 沒有新的 ys-mcp 錯誤（$NEWERR 行）" "$(eq "${NEWERR:-1}" 0)"

echo
echo "核准單：$APPROVALS"
echo "結果：PASS $PASS　FAIL $FAIL"
[ "$FAIL" -eq 0 ]
