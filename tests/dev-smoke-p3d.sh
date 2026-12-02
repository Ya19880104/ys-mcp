#!/bin/bash
# YS MCP P3-D：yscart、ysmenu 工具包的 DEV 實測（本機 curl 打 DEV；授權、核准、資料讀回經 ssh 跑 wp-cli）
#
# 前置（呼叫端建立，測完由呼叫端清）：
#   - 代理 A 綁新建的管理員（不在 YS MENU「外掛使用權限」名單）、M 綁在名單裡的管理員、E 綁編輯。三個代理一開始都沒有授權。
#   - 自己建的測試商品（草稿）：P_SIMPLE（一般商品、原價 1200、無特價）、P_VARIABLE（多規格）、P_DENIED（一般商品，本腳本用暫時的
#     mu-plugin 讓 YS CART 對它說不）。
#   - 站上既有訂單（只讀）：ORDER_ID（有發票）、ORDER_DENIED（mu-plugin 讓 YS CART 對它說不）、會員 CUSTOMER_ID。
#
#   URL=https://<DEV 站>/wp-json/ys-mcp/v1/mcp SITE=https://<DEV 站> \
#   SSH_HOST=<ssh 主機別名> WP_PATH=<站台根目錄> \
#   KEY_A=… AGENT_A=… KEY_M=… AGENT_M=… KEY_E=… AGENT_E=… \
#   P_SIMPLE=… P_VARIABLE=… P_DENIED=… ORDER_ID=… ORDER_DENIED=… CUSTOMER_ID=… PRODUCT_SLUG=… bash tests/dev-smoke-p3d.sh
#
# 每項印 PASS／FAIL，最後印總數與本次建立的核准單；有 FAIL 就以 1 結束。
# 會改 P_SIMPLE 的描述與價格（只動自己建的測試商品）；不建訂單、不碰 YS CART 設定、不寫 YS MENU 設定。
# 可以重跑（fin）：開頭先讀回 P_SIMPLE 的價格、描述與短描述，不是開頭狀態（原價 1200、無特價、原始描述）就還原；
# 三個代理上一次留下的授權先清掉。
# 商品名稱不含 ysmcptest-p3d、或代理名稱不是 ysmcp 開頭時，中止且什麼都不改。
# YS CART 設定比對排除執行期狀態（cron heartbeat、多溫層 projection progress、付款結算 backfill 游標
# ys_ec_payment_settlement_backfill 等，商品存檔或排程會動到），只比真正的設定。

set -u
: "${URL:?請先設定這個環境變數（用法見檔頭）}" "${SITE:?請先設定這個環境變數（用法見檔頭）}" "${SSH_HOST:?請先設定這個環境變數（用法見檔頭）}" "${WP_PATH:?請先設定這個環境變數（用法見檔頭）}" "${KEY_A:?請先設定這個環境變數（用法見檔頭）}" "${AGENT_A:?請先設定這個環境變數（用法見檔頭）}" "${KEY_M:?請先設定這個環境變數（用法見檔頭）}" "${AGENT_M:?請先設定這個環境變數（用法見檔頭）}" "${KEY_E:?請先設定這個環境變數（用法見檔頭）}" "${AGENT_E:?請先設定這個環境變數（用法見檔頭）}"
: "${P_SIMPLE:?請先設定這個環境變數（用法見檔頭）}" "${P_VARIABLE:?請先設定這個環境變數（用法見檔頭）}" "${P_DENIED:?請先設定這個環境變數（用法見檔頭）}" "${ORDER_ID:?請先設定這個環境變數（用法見檔頭）}" "${ORDER_DENIED:?請先設定這個環境變數（用法見檔頭）}" "${CUSTOMER_ID:?請先設定這個環境變數（用法見檔頭）}" "${PRODUCT_SLUG:?請先設定這個環境變數（用法見檔頭）}"

PASS=0
FAIL=0
LAST_CODE=''
LAST_BODY=''
TMP_DIR="${TMP_DIR:-$(mktemp -d)}"
APPROVALS=''
MU_FILE="$WP_PATH/wp-content/mu-plugins/ysmcptest-p3d-deny.php"
PY="${PY:-python}"

wpcli() {
	# DEV 的 wp-cli phar 在 PHP 8.5 會印 Colors.php 的 Deprecated，濾掉。
	ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp $*" 2>&1 | grep -v 'Colors.php'
}

rpc() { # rpc <key> <json>
	printf '%s' "$2" > "$TMP_DIR/request.json"
	LAST_CODE=$(curl -sS --max-time 90 -o "$TMP_DIR/body" -w '%{http_code}' -X POST "$URL" \
		-H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' -H 'MCP-Protocol-Version: 2025-11-25' \
		-H "Authorization: Bearer $1" --data-binary @"$TMP_DIR/request.json")
	LAST_BODY=$(cat "$TMP_DIR/body")
}

call() { # call <key> <tool> <arguments-json>
	rpc "$1" "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/call\",\"params\":{\"name\":\"$2\",\"arguments\":$3}}"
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
ok() { both "$(has '"isError":false')" "$([ "$LAST_CODE" = "200" ] && echo 1 || echo 0)"; }
err() { has '"isError":true'; }

# jget <a.b.0.c>：從上一個回應的 result.structuredContent 取值（字串原樣、其他印 JSON）。
jget() {
	"$PY" -I -c '
import json, sys
try:
    d = json.load(open(sys.argv[1], encoding="utf-8"))["result"]["structuredContent"]
    for k in sys.argv[2].split("."):
        d = d[int(k)] if isinstance(d, list) else d[k]
    print(d if isinstance(d, str) else json.dumps(d, ensure_ascii=False))
except Exception:
    print("")
' "$TMP_DIR/body" "$1"
}

# tools/list 裡的 yscart／ysmenu 工具數。
count_tools() { printf '%s' "$LAST_BODY" | grep -o "\"name\":\"ys-mcp__$1-" | wc -l | tr -d ' '; }

approval_of() { printf '%s' "$LAST_BODY" | grep -o '核准單 #[0-9]*' | grep -o '[0-9]*' | head -1; }

db1() { wpcli db query "\"$1\"" --skip-column-names | tr -d '\r'; }

cart_settings() { db1 "SELECT CONCAT(option_name, ' ', CRC32(option_value)) FROM ${PREFIX}options WHERE option_name LIKE 'ys\\_ec\\_%' AND option_name NOT LIKE '%transient%' AND option_name NOT REGEXP 'heartbeat|progress|cursor|backfill|queue|_lock|_last_' ORDER BY option_name"; }

menu_md5() { echo "$(wpcli option get ys_admin_menu_config --format=json | md5sum | cut -c1-32) $(wpcli option get ys_ec_menu_config --format=json | md5sum | cut -c1-32)"; }

cleanup_mu() { ssh -o BatchMode=yes "$SSH_HOST" "rm -f '$MU_FILE'"; }
trap cleanup_mu EXIT

PREFIX=$(wpcli db prefix | tr -d '\r')

# 0. 重跑準備（fin）：這支腳本會改 P_SIMPLE 的價格、描述與短描述、會給三個代理授權；第二次跑之前先讀回，不是開頭狀態就還原。
#    只動呼叫端建的測試物件：三個商品名稱都要含 ysmcptest-p3d、三個代理名稱都要 ysmcp 開頭，否則中止、什麼都不改。
echo "== 0. 重跑準備：讀回並還原測試商品價格、清掉測試代理的授權 =="
for pid in "$P_SIMPLE" "$P_VARIABLE" "$P_DENIED"; do
	T=$(db1 "SELECT title FROM ${PREFIX}ys_ec_products WHERE id=$pid")
	case "$T" in
		*ysmcptest-p3d*) ;;
		*) echo "中止：商品 #$pid（${T:-找不到}）不是 ysmcptest-p3d 測試商品，不還原也不測。"; exit 2 ;;
	esac
done
for ag in "$AGENT_A" "$AGENT_M" "$AGENT_E"; do
	N=$(db1 "SELECT name FROM ${PREFIX}ys_mcp_agents WHERE id=$ag")
	case "$N" in
		ysmcp*) ;;
		*) echo "中止：代理 #$ag（${N:-找不到}）名稱不是 ysmcp 開頭，不清授權也不測。"; exit 2 ;;
	esac
done
ROW0=$(db1 "SELECT CONCAT(COALESCE(price,'NULL'),'|',COALESCE(sale_price,''),'|',COALESCE(sale_price_from,''),'|',COALESCE(sale_price_to,'')) FROM ${PREFIX}ys_ec_products WHERE id=$P_SIMPLE")
echo "P_SIMPLE #$P_SIMPLE 價格讀回：$ROW0"
if [ "$ROW0" != "1200.00|||" ]; then
	wpcli eval "\"var_export( \\YangSheep\\Ecommerce\\Models\\YSProduct::update( $P_SIMPLE, [ 'price' => '1200', 'sale_price' => null, 'sale_price_from' => null, 'sale_price_to' => null ] ) );\"" >/dev/null
	ROW0=$(db1 "SELECT CONCAT(COALESCE(price,'NULL'),'|',COALESCE(sale_price,''),'|',COALESCE(sale_price_from,''),'|',COALESCE(sale_price_to,'')) FROM ${PREFIX}ys_ec_products WHERE id=$P_SIMPLE")
	echo "還原成原價 1200、無特價後讀回：$ROW0"
	if [ "$ROW0" != "1200.00|||" ]; then
		echo "中止：P_SIMPLE 價格還原失敗（$ROW0）。"
		exit 2
	fi
fi
# 描述與短描述也要回到開頭狀態：第 4 節的樂觀鎖測項要「改描述」真的改到東西、hash 才會變。
DESC0=$(db1 "SELECT COALESCE(description,'') FROM ${PREFIX}ys_ec_products WHERE id=$P_SIMPLE")
SHORT0=$(db1 "SELECT COALESCE(short_description,'') FROM ${PREFIX}ys_ec_products WHERE id=$P_SIMPLE")
case "$DESC0" in *'原始描述'*) DESC_OK=1 ;; *) DESC_OK=0 ;; esac
echo "P_SIMPLE #$P_SIMPLE 描述讀回：${DESC0:0:60}／短描述：${SHORT0:0:30}"
if [ "$DESC_OK" != "1" ] || [ "$SHORT0" != "原始短描述" ]; then
	# 中文與 HTML 走 stdin（wp eval-file -），不放在命令列參數裡，避免被轉碼。
	printf '<?php var_export( \\YangSheep\\Ecommerce\\Models\\YSProduct::update( %d, [ "description" => "<p>原始描述</p>", "short_description" => "原始短描述" ] ) );\n' "$P_SIMPLE" \
		| ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp eval-file -" >/dev/null 2>&1
	DESC0=$(db1 "SELECT COALESCE(description,'') FROM ${PREFIX}ys_ec_products WHERE id=$P_SIMPLE")
	SHORT0=$(db1 "SELECT COALESCE(short_description,'') FROM ${PREFIX}ys_ec_products WHERE id=$P_SIMPLE")
	echo "還原描述與短描述後讀回：${DESC0:0:60}／${SHORT0:0:30}"
	case "$DESC0" in *'原始描述'*) DESC_OK=1 ;; *) DESC_OK=0 ;; esac
	if [ "$DESC_OK" != "1" ] || [ "$SHORT0" != "原始短描述" ]; then
		echo "中止：P_SIMPLE 描述還原失敗。"
		exit 2
	fi
fi
for ag in "$AGENT_A" "$AGENT_M" "$AGENT_E"; do
	NAMES=$(wpcli ys-mcp grant list "$ag" --format=csv | tr -d '\r' | tail -n +2 | cut -d, -f1 | grep '^ys-mcp/' | tr '\n' ' ')
	if [ -n "$NAMES" ]; then
		# shellcheck disable=SC2086
		wpcli ys-mcp grant remove "$ag" $NAMES >/dev/null
		echo "代理 #$ag：清掉上一次留下的 $(echo $NAMES | wc -w | tr -d ' ') 個授權"
	fi
done
LEFT=$(db1 "SELECT COUNT(*) FROM ${PREFIX}ys_mcp_grants WHERE agent_id IN ($AGENT_A,$AGENT_M,$AGENT_E)")
if [ "${LEFT:-1}" != "0" ]; then
	echo "中止：三個測試代理還有 $LEFT 個授權沒清掉。"
	exit 2
fi

LOG_FILE="$(dirname "$WP_PATH")/php-error.log"
LOG_START=$(ssh -o BatchMode=yes "$SSH_HOST" "wc -l < '$LOG_FILE'" | tr -d '\r ')
AUDIT_START=$(db1 "SELECT COALESCE(MAX(id),0) FROM ${PREFIX}ys_mcp_audit")
YSLOG_START=$(db1 "SELECT COALESCE(MAX(id),0) FROM ${PREFIX}ys_ec_logs")
MENU_BEFORE=$(menu_md5)
cart_settings > "$TMP_DIR/cart-before.txt"

# 逐物件拒絕：只在 MCP 端點的請求裡，讓 YS CART 對 P_DENIED 與 ORDER_DENIED 說不（測完由 trap 刪除）。
ssh -o BatchMode=yes "$SSH_HOST" "cat > '$MU_FILE'" <<EOF
<?php
// ysmcptest-p3d：YS MCP P3-D 逐物件權限測試用，測完刪除。只在 /ys-mcp/v1/mcp 請求生效。
if ( isset( \$_SERVER['REQUEST_URI'] ) && false !== strpos( (string) \$_SERVER['REQUEST_URI'], '/ys-mcp/v1/mcp' ) ) {
	add_filter( 'ys_ec_ai_can_edit_product', static function ( \$allowed, \$id ) { return $P_DENIED === (int) \$id ? false : \$allowed; }, 999, 2 );
	add_filter( 'ys_ec_admin_can_edit_order', static function ( \$allowed, \$id ) { return $ORDER_DENIED === (int) \$id ? false : \$allowed; }, 999, 2 );
}
EOF

echo "== 1. 授權前後的 tools/list =="
rpc "$KEY_A" '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
check "A 授權前看不到 yscart 工具" "$([ "$(count_tools yscart)" = "0" ] && echo 1 || echo 0)"
call "$KEY_A" ys-mcp__yscart-status '{}'
check "A 授權前呼叫 yscart-status → 沒有被授權" "$(both "$(err)" "$(has '沒有被授權')")"
wpcli ys-mcp grant set "$AGENT_A" --pack=yscart >/dev/null
wpcli ys-mcp grant set "$AGENT_A" --pack=ysmenu >/dev/null
rpc "$KEY_A" '{"jsonrpc":"2.0","id":2,"method":"tools/list"}'
N=$(count_tools yscart)
# v0.2 W2：原本 12 個（含兩個 add-on 工具），加上後台工具 44 個（DEV 有分潤、智慧搜尋、內容權限、多溫層，所以含 addon-read／addon-write）。
check "A 授權 yscart 後列出 56 個工具（實際 $N）" "$([ "$N" = "56" ] && echo 1 || echo 0)"
check "price-update 描述帶核准參數 _ys_approval_id" "$(has '_ys_approval_id')"
# v0.2 W2：改庫存、改狀態、加備註、刪除、開發票已開放（都走 YS CART 後台路徑，破壞性的永遠要核准）；動錢的仍然沒有。
BAD=$(printf '%s' "$LAST_BODY" | grep -o '"name":"ys-mcp__yscart-[^"]*"' | grep -c -E 'refund|charge|capture|void|payout|commission|bonus|point|credit-(add|deduct|grant|adjust|issue|revoke)|subscription-(cancel|skip|renew|reschedule)')
check "工具名稱沒有退款、扣款、請款、作廢、撥款、佣金、紅利、購物金寫入、訂閱動作（$BAD 個）" "$([ "$BAD" = "0" ] && echo 1 || echo 0)"
wpcli ys-mcp grant set "$AGENT_E" --pack=yscart >/dev/null
wpcli ys-mcp grant set "$AGENT_E" --pack=ysmenu >/dev/null
rpc "$KEY_E" '{"jsonrpc":"2.0","id":3,"method":"tools/list"}'
check "E（編輯，沒有 manage_options）授權後 tools/list 仍不列 yscart／ysmenu" "$(both "$([ "$(count_tools yscart)" = "0" ] && echo 1 || echo 0)" "$([ "$(count_tools ysmenu)" = "0" ] && echo 1 || echo 0)")"
rpc "$KEY_A" '{"jsonrpc":"2.0","id":4,"method":"resources/read","params":{"uri":"ys-mcp://guides/yscart"}}'
check "yscart 指引可讀" "$(both "$(has 'text/markdown')" "$(has 'YS CART 不是 WooCommerce')")"

echo "== 2. yscart 唯讀工具 =="
call "$KEY_A" ys-mcp__yscart-status '{}'
check "status：版本、add-on、寫入可用性" "$(both "$(ok)" "$(both "$(has '"version":"3.0')" "$(has 'product-price-update')")")"
call "$KEY_A" ys-mcp__yscart-products-list '{"search":"ysmcptest-p3d","per_page":10}'
check "products-list 找到 3 個測試商品" "$(both "$(ok)" "$([ "$(jget total)" = "3" ] && echo 1 || echo 0)")"
call "$KEY_A" ys-mcp__yscart-product-get "{\"product_id\":$P_SIMPLE}"
HASH=$(jget hash)
check "product-get：hash 32 碼、價格 1200.00、可改描述與價格" "$(both "$(ok)" "$(both "$([ ${#HASH} = 32 ] && echo 1 || echo 0)" "$(both "$(has '"price":"1200.00"')" "$([ "$(jget writable.content)" = "true" ] && [ "$(jget writable.price)" = "true" ] && echo 1 || echo 0)")")")"
call "$KEY_A" ys-mcp__yscart-product-get '{"sku":"YSMCPTEST-P3D-S1","include_content":false}'
check "product-get 用 SKU 找到同一個商品、不回描述" "$(both "$(ok)" "$(both "$([ "$(jget id)" = "$P_SIMPLE" ] && echo 1 || echo 0)" "$(hasnt '原始描述')")")"
call "$KEY_A" ys-mcp__yscart-product-get "{\"product_id\":$P_VARIABLE}"
check "多規格商品：writable.price=false、有 variants" "$(both "$(ok)" "$(both "$([ "$(jget writable.price)" = "false" ] && echo 1 || echo 0)" "$(has '"variants"')")")"

EMAIL=$(db1 "SELECT billing_email FROM ${PREFIX}ys_ec_orders WHERE id=$ORDER_ID")
PHONE=$(db1 "SELECT billing_phone FROM ${PREFIX}ys_ec_orders WHERE id=$ORDER_ID")
TRADE=$(db1 "SELECT COALESCE(gateway_trade_no,'') FROM ${PREFIX}ys_ec_orders WHERE id=$ORDER_ID")
call "$KEY_A" ys-mcp__yscart-orders-list '{"per_page":5}'
check "orders-list：5 筆、顧客資料遮蔽" "$(both "$(ok)" "$([ "$(jget items.4.id)" != "" ] && echo 1 || echo 0)")"
call "$KEY_A" ys-mcp__yscart-orders-list "{\"customer_id\":$(db1 "SELECT customer_id FROM ${PREFIX}ys_ec_orders WHERE id=$ORDER_ID"),\"per_page\":50}"
check "orders-list 依會員篩選不帶完整 Email、電話" "$(both "$(ok)" "$(both "$([ -z "$EMAIL" ] && echo 1 || hasnt "$EMAIL")" "$([ ${#PHONE} -lt 6 ] && echo 1 || hasnt "$PHONE")")")"
call "$KEY_A" ys-mcp__yscart-order-get "{\"order_id\":$ORDER_ID}"
check "order-get 預設遮蔽、不回金流交易編號" "$(both "$(ok)" "$(both "$([ -z "$EMAIL" ] && echo 1 || hasnt "$EMAIL")" "$([ ${#TRADE} -lt 4 ] && echo 1 || hasnt "$TRADE")")")"
check "order-get 付款方式回名稱（不是代碼）" "$(hasnt '"method":"ys_ec_')"
call "$KEY_A" ys-mcp__yscart-order-get "{\"order_id\":$ORDER_ID,\"include_pii\":true}"
check "order-get include_pii=true 回完整 Email" "$(both "$(ok)" "$([ -z "$EMAIL" ] && echo 1 || has "$EMAIL")")"
call "$KEY_A" ys-mcp__yscart-order-fulfillment-get "{\"order_id\":$ORDER_ID}"
check "order-fulfillment-get 有發票清單、不回載具與隨機碼" "$(both "$(ok)" "$(both "$(has '"invoices"')" "$(both "$(hasnt 'random_code')" "$(hasnt 'carrier_id')")")")"
call "$KEY_A" ys-mcp__yscart-invoices-list "{\"order_id\":$ORDER_ID,\"per_page\":5}"
check "invoices-list 依訂單篩選" "$(both "$(ok)" "$([ "$(jget items.0.order_id)" = "$ORDER_ID" ] && echo 1 || echo 0)")"
call "$KEY_A" ys-mcp__yscart-customer-get "{\"customer_id\":$CUSTOMER_ID}"
check "customer-get：有購物金餘額、不回身分證與權杖" "$(both "$(ok)" "$(both "$(has '"credit_balance"')" "$(both "$(hasnt 'id_number')" "$(hasnt 'token')")")")"
call "$KEY_A" ys-mcp__yscart-content-access-packages-list '{}'
check "content-access-packages-list（add-on）可用" "$(ok)"
call "$KEY_A" ys-mcp__yscart-smart-search-stats '{"limit":5}'
check "smart-search-stats（add-on）可用" "$(ok)"

echo "== 3. 權限不足被擋 =="
call "$KEY_E" ys-mcp__yscart-status '{}'
check "E 呼叫 yscart-status → manage_options 不足" "$(both "$(err)" "$(has 'manage_options')")"
call "$KEY_E" ys-mcp__yscart-product-content-update "{\"product_id\":$P_SIMPLE,\"description\":\"<p>x</p>\",\"expected_hash\":\"$HASH\"}"
check "E 呼叫 product-content-update → 被擋" "$(err)"
call "$KEY_A" ys-mcp__yscart-product-get "{\"product_id\":$P_DENIED}"
check "YS CART 逐商品判斷說不 → product-get 被擋" "$(both "$(err)" "$(has "#$P_DENIED")")"
call "$KEY_A" ys-mcp__yscart-product-content-update "{\"product_id\":$P_DENIED,\"description\":\"<p>x</p>\",\"expected_hash\":\"00000000000000000000000000000000\"}"
check "YS CART 逐商品判斷說不 → product-content-update 被擋" "$(both "$(err)" "$(has "#$P_DENIED")")"
call "$KEY_A" ys-mcp__yscart-order-get "{\"order_id\":$ORDER_DENIED}"
check "YS CART 逐訂單判斷說不 → order-get 被擋" "$(both "$(err)" "$(has "#$ORDER_DENIED")")"
call "$KEY_A" ys-mcp__yscart-order-fulfillment-get "{\"order_id\":$ORDER_DENIED}"
check "YS CART 逐訂單判斷說不 → order-fulfillment-get 被擋" "$(err)"
call "$KEY_A" ys-mcp__ysmenu-status '{}'
check "A 不在 YS MENU 外掛使用權限名單 → ysmenu-status 被擋" "$(both "$(err)" "$(has '外掛使用權限')")"
call "$KEY_E" ys-mcp__ysmenu-config-get '{}'
check "E 呼叫 ysmenu-config-get → 被擋" "$(err)"

echo "== 4. product-content-update（write，不用核准）=="
call "$KEY_A" ys-mcp__yscart-product-content-update "{\"product_id\":$P_SIMPLE,\"description\":\"<p>新描述</p>\",\"expected_hash\":\"00000000000000000000000000000000\"}"
check "hash 不符 → content_changed" "$(both "$(err)" "$(has 'hash 不符')")"
call "$KEY_A" ys-mcp__yscart-product-content-update "{\"product_id\":$P_SIMPLE,\"description\":\"<p>x</p><script>alert(1)</script>\",\"expected_hash\":\"$HASH\"}"
check "描述帶 script → 拒收" "$(err)"
call "$KEY_A" ys-mcp__yscart-product-content-update "{\"product_id\":$P_SIMPLE,\"description\":\"<p style=\\\"color:red\\\">MCP 改的描述</p>\",\"expected_hash\":\"$HASH\"}"
check "正確 hash → 改描述成功" "$(ok)"
DESC=$(db1 "SELECT description FROM ${PREFIX}ys_ec_products WHERE id=$P_SIMPLE")
SHORT=$(db1 "SELECT short_description FROM ${PREFIX}ys_ec_products WHERE id=$P_SIMPLE")
check "DB 讀回：描述已改、短描述沒動（$SHORT）" "$(both "$(case "$DESC" in *'MCP 改的描述'*) echo 1 ;; *) echo 0 ;; esac)" "$([ "$SHORT" = "原始短描述" ] && echo 1 || echo 0)")"
call "$KEY_A" ys-mcp__yscart-product-content-update "{\"product_id\":$P_SIMPLE,\"short_description\":\"y\",\"expected_hash\":\"$HASH\"}"
check "用舊 hash 再寫 → content_changed（樂觀鎖）" "$(both "$(err)" "$(has 'hash 不符')")"
LOGS=$(db1 "SELECT COUNT(*) FROM ${PREFIX}ys_ec_logs WHERE id>$YSLOG_START AND channel='mcp'")
check "YS CART 系統紀錄有 mcp 通道的修改紀錄（$LOGS 筆）" "$([ "${LOGS:-0}" -ge 1 ] && echo 1 || echo 0)"

echo "== 5. product-price-update（destructive，走核准單）=="
call "$KEY_A" ys-mcp__yscart-product-get "{\"product_id\":$P_SIMPLE,\"include_content\":false}"
HASH=$(jget hash)
PRICE_ARGS="{\"product_id\":$P_SIMPLE,\"price\":1100,\"sale_price\":990,\"expected_hash\":\"$HASH\",\"expected_price\":\"1200.00\",\"expected_sale_price\":null}"
call "$KEY_A" ys-mcp__yscart-product-price-update "$PRICE_ARGS"
AP1=$(approval_of); APPROVALS="$APPROVALS $AP1"
check "第一次呼叫 → 建核准單 #$AP1" "$(both "$(err)" "$([ -n "$AP1" ] && echo 1 || echo 0)")"
check "核准前價格沒動" "$([ "$(db1 "SELECT price FROM ${PREFIX}ys_ec_products WHERE id=$P_SIMPLE")" = "1200.00" ] && echo 1 || echo 0)"
call "$KEY_A" ys-mcp__yscart-product-price-update "${PRICE_ARGS%\}},\"_ys_approval_id\":$AP1}"
check "未核准就帶單號 → 拒絕" "$(err)"
wpcli ys-mcp approval approve "$AP1" >/dev/null
call "$KEY_A" ys-mcp__yscart-product-price-update "${PRICE_ARGS%\}},\"_ys_approval_id\":$AP1}"
check "核准後相同參數重送 → 成功" "$(ok)"
ROW=$(db1 "SELECT CONCAT(price,'|',COALESCE(sale_price,'')) FROM ${PREFIX}ys_ec_products WHERE id=$P_SIMPLE")
check "DB 讀回：原價 1100、特價 990（$ROW）" "$([ "$ROW" = "1100.00|990.00" ] && echo 1 || echo 0)"
call "$KEY_A" ys-mcp__yscart-product-price-update "${PRICE_ARGS%\}},\"_ys_approval_id\":$AP1}"
check "同一張單再用 → 拒絕（一次性）" "$(err)"

# 核准之後、執行之前商品被改（模擬後台同時編輯）→ 執行時重驗擋下。
call "$KEY_A" ys-mcp__yscart-product-get "{\"product_id\":$P_SIMPLE,\"include_content\":false}"
HASH=$(jget hash)
STALE_ARGS="{\"product_id\":$P_SIMPLE,\"sale_price\":null,\"expected_hash\":\"$HASH\",\"expected_price\":\"1100.00\",\"expected_sale_price\":\"990.00\"}"
call "$KEY_A" ys-mcp__yscart-product-price-update "$STALE_ARGS"
AP2=$(approval_of); APPROVALS="$APPROVALS $AP2"
wpcli ys-mcp approval approve "$AP2" >/dev/null
wpcli eval "\"var_export( \\YangSheep\\Ecommerce\\Models\\YSProduct::update( $P_SIMPLE, [ 'price' => '1150' ] ) );\"" >/dev/null
call "$KEY_A" ys-mcp__yscart-product-price-update "${STALE_ARGS%\}},\"_ys_approval_id\":$AP2}"
check "核准後商品被別人改過 → 執行時拒絕（content_changed）" "$(both "$(err)" "$(has '改過')")"
ROW=$(db1 "SELECT CONCAT(price,'|',COALESCE(sale_price,'')) FROM ${PREFIX}ys_ec_products WHERE id=$P_SIMPLE")
check "被拒時特價沒被清掉（$ROW）" "$([ "$ROW" = "1150.00|990.00" ] && echo 1 || echo 0)"

call "$KEY_A" ys-mcp__yscart-product-get "{\"product_id\":$P_VARIABLE,\"include_content\":false}"
VHASH=$(jget hash)
VAR_ARGS="{\"product_id\":$P_VARIABLE,\"price\":500,\"expected_hash\":\"$VHASH\",\"expected_price\":null,\"expected_sale_price\":null}"
# 開單前驗證（ys_validate）：多規格商品改價直接被拒，不開核准單。
call "$KEY_A" ys-mcp__yscart-product-price-update "$VAR_ARGS"
AP3=$(approval_of)
check "多規格商品改價 → 直接拒絕（請到後台改規格），不開核准單" "$(both "$(both "$(err)" "$(has '規格')")" "$([ -z "$AP3" ] && echo 1 || echo 0)")"
check "多規格商品 DB 價格沒動" "$([ "$(db1 "SELECT COALESCE(price,'NULL') FROM ${PREFIX}ys_ec_products WHERE id=$P_VARIABLE")" = "NULL" ] && echo 1 || echo 0)"

echo "== 6. ysmenu（只讀）=="
wpcli ys-mcp grant set "$AGENT_M" --pack=ysmenu >/dev/null
rpc "$KEY_M" '{"jsonrpc":"2.0","id":5,"method":"tools/list"}'
check "M 授權 ysmenu 後列出 3 個工具" "$([ "$(count_tools ysmenu)" = "3" ] && echo 1 || echo 0)"
call "$KEY_M" ys-mcp__ysmenu-status '{}'
check "ysmenu-status：版本 1.11.0、寫入不可用" "$(both "$(ok)" "$(both "$(has '"version":"1.11.0"')" "$(has '"writes_available":false')")")"
call "$KEY_M" ys-mcp__ysmenu-config-get '{"section":"all"}'
check "config-get：有列、hash、不帶角色名單與帳號覆寫" "$(both "$(ok)" "$(both "$([ "$(jget count)" -gt 0 ] 2>/dev/null && echo 1 || echo 0)" "$(both "$(hasnt 'ys_demo')" "$(hasnt 'user_overrides')")")")"
call "$KEY_M" ys-mcp__ysmenu-config-get '{"section":"user_overrides"}'
check "config-get 不收 user_overrides 分段" "$(err)"
EDITOR_ID=$(wpcli user get ysmcptest_p3d_editor --field=ID | tr -d '\r')
call "$KEY_M" ys-mcp__ysmenu-access-check "{\"user_id\":$EDITOR_ID,\"page\":\"admin.php?page=ys-ec-orders\",\"slug\":\"ys-ec-orders\",\"parent\":\"ys-cart\"}"
check "access-check 回 url_allowed 與 sidebar_visible" "$(both "$(ok)" "$(both "$(has '"url_allowed":')" "$(has '"sidebar_visible":')")")"
call "$KEY_M" ys-mcp__ysmenu-access-check "{\"user_id\":$EDITOR_ID}"
check "access-check 沒給 page 或 slug → 拒絕" "$(err)"
MENU_AFTER=$(menu_md5)
check "YS MENU 兩個 option 前後雜湊相同（$MENU_BEFORE）" "$([ "$MENU_BEFORE" = "$MENU_AFTER" ] && echo 1 || echo 0)"

echo "== 7. 稽核、設定、前台、錯誤紀錄 =="
AUD=$(db1 "SELECT CONCAT(result,':',COUNT(*)) FROM ${PREFIX}ys_mcp_audit WHERE id>$AUDIT_START AND (ability LIKE 'ys-mcp/yscart-%' OR ability LIKE 'ys-mcp/ysmenu-%') GROUP BY result ORDER BY result" | tr '\n' ' ')
check "稽核有 success、denied、pending（$AUD）" "$(case "$AUD" in *denied:*pending:*success:*) echo 1 ;; *) echo 0 ;; esac)"
cart_settings > "$TMP_DIR/cart-after.txt"
CHANGED=$(diff "$TMP_DIR/cart-before.txt" "$TMP_DIR/cart-after.txt" | grep -E '^[<>]' | awk '{print $2}' | sort -u | tr '\n' ' ' | sed 's/ $//')
LAST_BODY="$CHANGED"
check "YS CART 設定（ys_ec_ option）前後相同（有變動的：${CHANGED:-無}）" "$([ -z "$CHANGED" ] && echo 1 || echo 0)"
for path in / "/shop/$PRODUCT_SLUG/" /cart/ /checkout/; do
	C=$(curl -s -o /dev/null -w '%{http_code}' --max-time 90 "$SITE$path")
	LAST_CODE=$C; LAST_BODY=''
	check "前台 $path 回 200" "$([ "$C" = "200" ] && echo 1 || echo 0)"
done
NEWERR=$(ssh -o BatchMode=yes "$SSH_HOST" "tail -n +$((LOG_START + 1)) '$LOG_FILE' | grep -c -i -E 'ys-mcp|YangSheep.MCP|ys_mcp'" | tr -d '\r ')
LAST_BODY=$(ssh -o BatchMode=yes "$SSH_HOST" "tail -n +$((LOG_START + 1)) '$LOG_FILE' | grep -i -E 'ys-mcp|YangSheep.MCP|ys_mcp' | tail -3")
check "php-error.log 沒有新的 ys-mcp 錯誤（$NEWERR 行）" "$([ "${NEWERR:-1}" = "0" ] && echo 1 || echo 0)"

echo
echo "核准單：$APPROVALS　YS CART 紀錄起點：$YSLOG_START　稽核起點：$AUDIT_START"
echo "結果：PASS $PASS　FAIL $FAIL"
[ "$FAIL" -eq 0 ]
