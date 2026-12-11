#!/bin/bash
# YS MCP P3-B：woocommerce 與 elementor 工具包的 DEV 端點實測（本機 curl 打 DEV；資料準備、核准、讀回經 ssh 跑 wp-cli）
#
# 前提：DEV 已部署並啟用 ys-mcp（含 tests/）、WooCommerce（HPOS）、Elementor。
# 沒有 Elementor 時：不建 Elementor 測試頁，Elementor 的測項印 SKIP（不算通過也不算失敗），WooCommerce 的照跑。
#
#   URL=https://<DEV 站>/wp-json/ys-mcp/v1/mcp \
#   SSH_HOST=<ssh 主機別名> WP_PATH=<站台根目錄> ADMIN_ID=<管理員的使用者 ID> \
#   TMP_DIR=<本機暫存夾> bash tests/dev-smoke-p3b.sh [run|teardown]
#
# run：建測試資料（全部帶 ysmcptest-p3b 前綴或 meta _ysmcp_p3b_test）、兩個代理（A 綁管理員、E 綁測試帳號）、
#      放探針金流 mu-plugin，逐項印 PASS／FAIL；資料留著（給截圖），狀態寫在 $TMP_DIR/state.env。
# teardown：刪代理、測試資料、探針 mu-plugin，還原 elementor_exclude_user_roles。
#
# 有 FAIL 就以 1 結束。

set -u
: "${URL:?請先設定這個環境變數（用法見檔頭）}" "${SSH_HOST:?請先設定這個環境變數（用法見檔頭）}" "${WP_PATH:?請先設定這個環境變數（用法見檔頭）}" "${ADMIN_ID:?請先設定這個環境變數（用法見檔頭）}" "${TMP_DIR:?請先設定這個環境變數（用法見檔頭）}"
MODE="${1:-run}"
mkdir -p "$TMP_DIR"
PY="${PY:-python}"
# Windows 的 Python 預設用主控台字碼頁輸出，中文會壞：一律帶 -X utf8（-I 會忽略 PYTHONIOENCODING）。
FIX="wp-content/plugins/ys-mcp/tests/fixtures"
MU="wp-content/mu-plugins/ysmcp-p3b-probe-gateway.php"

PASS=0
FAIL=0
SKIP=0
skip() { SKIP=$((SKIP + 1)); echo "SKIP  $1"; }
LAST_CODE=''
LAST_BODY=''

wpcli() {
	# DEV 的 wp-cli phar 在 PHP 8.5 會印 Colors.php 的 Deprecated，濾掉。
	ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp $*" 2>&1 | grep -v 'Colors.php' | tr -d '\r'
}
remote() { ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && $*" 2>&1 | tr -d '\r'; }

# ---------- teardown ----------
if [ "$MODE" = "teardown" ]; then
	# shellcheck disable=SC1091
	[ -f "$TMP_DIR/state.env" ] && . "$TMP_DIR/state.env"
	for AG in ${AGENT_A:-} ${AGENT_E:-}; do
		wpcli ys-mcp agent revoke "$AG" # 啟用中的代理不能直接刪
		wpcli ys-mcp agent delete "$AG"
	done
	wpcli eval-file "$FIX/p3b-teardown.php" ${KEEP_PROBE:+keep-probe}
	remote "rm -f '$MU' && echo mu-plugin-removed"
	if [ "${EXCLUDE_BEFORE:-__none__}" = "__none__" ]; then
		wpcli option delete elementor_exclude_user_roles >/dev/null
	else
		printf '%s' "$EXCLUDE_BEFORE" | ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp option update elementor_exclude_user_roles --format=json" 2>&1 | grep -v 'Colors.php'
	fi
	rm -f "$TMP_DIR/state.env" "$TMP_DIR/body" "$TMP_DIR/request.json" "$TMP_DIR/query.json"
	echo "teardown 完成"
	exit 0
fi

# ---------- helpers ----------
rpc() {
	local key="$1" body="$2"
	printf '%s' "$body" > "$TMP_DIR/request.json"
	LAST_CODE=$(curl -sS --max-time 90 -o "$TMP_DIR/body" -w '%{http_code}' -X POST "$URL" \
		-H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
		-H 'MCP-Protocol-Version: 2025-11-25' -H "Authorization: Bearer $key" \
		--data-binary @"$TMP_DIR/request.json")
	LAST_BODY=$(cat "$TMP_DIR/body")
}
LAST_AGENT=''
call() { # call <key> <tool（不含 ys-mcp__）> <arguments-json>
	if [ "$1" = "$KEY_A" ]; then LAST_AGENT="$AGENT_A"; else LAST_AGENT="$AGENT_E"; fi
	rpc "$1" "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/call\",\"params\":{\"name\":\"ys-mcp__$2\",\"arguments\":$3}}"
}
check() {
	local label="$1" ok="$2"
	if [ "$ok" = "1" ]; then
		PASS=$((PASS + 1))
		echo "PASS  $label"
	else
		FAIL=$((FAIL + 1))
		echo "FAIL  $label"
		echo "      HTTP $LAST_CODE  ${LAST_BODY:0:700}"
	fi
}
has() { case "$LAST_BODY" in *"$1"*) echo 1 ;; *) echo 0 ;; esac; }
hasnt() { case "$LAST_BODY" in *"$1"*) echo 0 ;; *) echo 1 ;; esac; }
both() { [ "$1" = "1" ] && [ "$2" = "1" ] && echo 1 || echo 0; }
ok() { has '"isError":false'; }
# 工具錯誤只回說明文字（代碼不給 AI），代碼從稽核最後一列取。
last_code() { wpcli db query "\"SELECT error_code FROM ${PREFIX}ys_mcp_audit WHERE agent_id=$LAST_AGENT ORDER BY id DESC LIMIT 1\"" --skip-column-names; }
err() { both "$(has '"isError":true')" "$(yes_if "$(last_code)" "$1")"; }
yes_if() { [ "$1" = "$2" ] && echo 1 || echo 0; }

# pyj <運算式>：對最後一個回應求值（b＝整個回應、s＝structuredContent、t＝文字內容）。
pyj() {
	"$PY" -I -X utf8 -c '
import json, sys
b = json.load(open(sys.argv[1], encoding="utf-8"))
r = b.get("result", {}) if isinstance(b, dict) else {}
s = r.get("structuredContent", {}) or {}
t = "".join(c.get("text", "") for c in r.get("content", []) if isinstance(c, dict))
try:
    v = eval(sys.argv[2])
except Exception:
    v = ""
print(json.dumps(v, ensure_ascii=False) if isinstance(v, (dict, list, bool)) or v is None else v)
' "$TMP_DIR/body" "$1" | tr -d '\r'
}
# q <動作> [參數]：跑 p3b-query.php，結果存檔；pyq <運算式> 對結果 d 求值。
q() { wpcli eval-file "$FIX/p3b-query.php" "$@" > "$TMP_DIR/query.json"; }
pyq() {
	"$PY" -I -X utf8 -c '
import json, sys
lines = [l for l in open(sys.argv[1], encoding="utf-8").read().splitlines() if l.strip()]
d = None
for line in reversed(lines):  # 結果在最後一行；前面可能有 PHP 警告
    try:
        d = json.loads(line)
        break
    except Exception:
        continue
try:
    v = eval(sys.argv[2])
except Exception:
    v = ""
print(json.dumps(v, ensure_ascii=False) if isinstance(v, (dict, list, bool)) or v is None else v)
' "$TMP_DIR/query.json" "$1" | tr -d '\r'
}
approval_id() { printf '%s' "$LAST_BODY" | grep -o '核准單 #[0-9]*' | grep -o '[0-9]*' | head -1; }
# approve_resend <key> <tool> <args>：第一次呼叫要開出核准單 → CLI 核准 → 相同參數加單號重送。APPROVAL 留給呼叫端看。
approve_resend() {
	local key="$1" tool="$2" args="$3"
	call "$key" "$tool" "$args"
	APPROVAL=$(approval_id)
	if [ -z "$APPROVAL" ]; then
		return 1
	fi
	wpcli ys-mcp approval approve "$APPROVAL" >/dev/null
	call "$key" "$tool" "${args%\}},\"_ys_approval_id\":$APPROVAL}"
	return 0
}

# ---------- 0. 前置 ----------
echo "== 0. 前置 =="
remote "cp '$FIX/p3b-probe-gateway.php' '$MU' && echo mu-plugin-ok"
EXCLUDE_BEFORE=$(wpcli option get elementor_exclude_user_roles --format=json 2>/dev/null | grep -v '^Error' || true)
[ -z "$EXCLUDE_BEFORE" ] && EXCLUDE_BEFORE="__none__"
SETUP=$(wpcli eval-file "$FIX/p3b-setup.php" "$ADMIN_ID")
echo "$SETUP"
USER_E=$(echo "$SETUP" | sed -n 's/^USER_E=//p')
PRODUCT_ID=$(echo "$SETUP" | sed -n 's/^PRODUCT_ID=//p')
ORDER_ID=$(echo "$SETUP" | sed -n 's/^ORDER_ID=//p')
PAGE_ID=$(echo "$SETUP" | sed -n 's/^PAGE_ID=//p')
HAS_EL=$(echo "$SETUP" | sed -n 's/^ELEMENTOR=//p')
HAS_EL="${HAS_EL:-1}"
A=$(wpcli ys-mcp agent create --name=ysmcptest-p3b-A --bind-user="$ADMIN_ID" --porcelain | tail -1)
E=$(wpcli ys-mcp agent create --name=ysmcptest-p3b-E --bind-user="$USER_E" --porcelain | tail -1)
AGENT_A=$(printf '%s' "$A" | cut -f1)
KEY_A=$(printf '%s' "$A" | cut -f2)
AGENT_E=$(printf '%s' "$E" | cut -f1)
KEY_E=$(printf '%s' "$E" | cut -f2)
cat > "$TMP_DIR/state.env" <<EOF
AGENT_A=$AGENT_A
AGENT_E=$AGENT_E
USER_E=$USER_E
PRODUCT_ID=$PRODUCT_ID
ORDER_ID=$ORDER_ID
PAGE_ID=$PAGE_ID
EXCLUDE_BEFORE='$EXCLUDE_BEFORE'
EOF
check "前置：商品 #$PRODUCT_ID、訂單 #$ORDER_ID、頁面 #$PAGE_ID、代理 A#$AGENT_A E#$AGENT_E" "$([ -n "$PRODUCT_ID" ] && [ -n "$ORDER_ID" ] && [ -n "$PAGE_ID" ] && [ -n "$KEY_A" ] && [ -n "$KEY_E" ] && echo 1 || echo 0)"
PREFIX=$(wpcli db prefix)
AUDIT_START=$(wpcli db query "\"SELECT COALESCE(MAX(id),0) FROM ${PREFIX}ys_mcp_audit\"" --skip-column-names)

# ---------- 1. 授權前看不到 ----------
echo "== 1. 授權前 =="
rpc "$KEY_A" '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
check "未授權：tools/list 沒有 woocommerce／elementor 工具" "$(both "$(hasnt 'ys-mcp__woocommerce-')" "$(hasnt 'ys-mcp__elementor-')")"
call "$KEY_A" woocommerce-products-list '{}'
check "未授權：呼叫 woocommerce-products-list → 沒有被授權" "$(both "$(err not_granted)" "$(has '沒有被授權')")"
if [ "$HAS_EL" = "1" ]; then
	call "$KEY_A" elementor-kit-get '{}'
	check "未授權：呼叫 elementor-kit-get → 沒有被授權" "$(both "$(err not_granted)" "$(has '沒有被授權')")"
else
	skip "未授權：呼叫 elementor-kit-get（這個站沒有 Elementor）"
fi

# ---------- 2. 授權 ----------
echo "== 2. 授權 =="
wpcli ys-mcp grant set "$AGENT_A" --pack=woocommerce >/dev/null
[ "$HAS_EL" = "1" ] && wpcli ys-mcp grant set "$AGENT_A" --pack=elementor >/dev/null
# 永遠要核准的兩個工具，故意授權成 auto，驗證仍然要核准。
wpcli ys-mcp grant set "$AGENT_A" ys-mcp/woocommerce-order-status-update ys-mcp/woocommerce-order-refund-create --mode=auto
rpc "$KEY_A" '{"jsonrpc":"2.0","id":2,"method":"tools/list"}'
NW=$(printf '%s' "$LAST_BODY" | grep -o '"name":"ys-mcp__woocommerce-' | wc -l | tr -d ' ')
NE=$(printf '%s' "$LAST_BODY" | grep -o '"name":"ys-mcp__elementor-' | wc -l | tr -d ' ')
NE_WANT=$([ "$HAS_EL" = "1" ] && echo 12 || echo 0)
check "授權後 tools/list：woocommerce 22 個（$NW）、elementor $NE_WANT 個（$NE）" "$(both "$(yes_if "$NW" 22)" "$(yes_if "$NE" "$NE_WANT")")"
rpc "$KEY_A" '{"jsonrpc":"2.0","id":3,"method":"resources/read","params":{"uri":"ys-mcp://guides/woocommerce"}}'
check "指引 woocommerce 讀得到" "$(has '不會退錢')"
if [ "$HAS_EL" = "1" ]; then
	rpc "$KEY_A" '{"jsonrpc":"2.0","id":4,"method":"resources/read","params":{"uri":"ys-mcp://guides/elementor"}}'
	check "指引 elementor 讀得到" "$(has 'kit-get')"
else
	skip "指引 elementor（這個站沒有 Elementor）"
fi

# ---------- 3. WooCommerce 讀 ----------
echo "== 3. WooCommerce 讀 =="
call "$KEY_A" woocommerce-products-list '{"search":"ysmcptest-p3b-simple","status":"any"}'
check "products-list 找到測試商品" "$(both "$(ok)" "$(yes_if "$(pyj "[i['id'] for i in s['items']].count($PRODUCT_ID)")" 1)")"
call "$KEY_A" woocommerce-product-get "{\"product_id\":$PRODUCT_ID}"
MOD=$(pyj "s['date_modified']")
check "product-get 有 date_modified（$MOD）" "$(both "$(ok)" "$([ -n "$MOD" ] && echo 1 || echo 0)")"
call "$KEY_A" woocommerce-orders-list '{"search":"ysmcptest-p3b-buyer"}'
check "orders-list 找到測試訂單、Email 遮蔽成 ***@example.com、沒有完整 Email" "$(both "$(yes_if "$(pyj "[i['id'] for i in s['items']].count($ORDER_ID)")" 1)" "$(both "$(has '***@example.com')" "$(hasnt 'ysmcptest-p3b-buyer@')")")"
call "$KEY_A" woocommerce-order-get "{\"order_id\":$ORDER_ID}"
check "order-get 預設不回個資" "$(both "$(ok)" "$(both "$(hasnt 'ysmcptest-p3b-buyer@')" "$(hasnt '測試路 1 號')")")"
check "order-get 品項有 item_id、next_statuses 有寄信資訊" "$(both "$(has 'item_id')" "$(has 'next_statuses')")"
call "$KEY_A" woocommerce-order-get "{\"order_id\":$ORDER_ID,\"include_pii\":true}"
check "order-get include_pii=true 才回完整帳單" "$(both "$(has 'ysmcptest-p3b-buyer@example.com')" "$(has '測試路 1 號')")"
call "$KEY_A" woocommerce-order-notes-list "{\"order_id\":$ORDER_ID}"
check "order-notes-list 成功" "$(ok)"
call "$KEY_A" woocommerce-coupons-list '{"search":"ysmcptest-p3b"}'
check "coupons-list 成功" "$(ok)"
TODAY=$(date +%F)
call "$KEY_A" woocommerce-reports-sales "{\"date_from\":\"$TODAY\",\"date_to\":\"$TODAY\"}"
check "reports-sales 成功" "$(both "$(ok)" "$(has 'gross')")"
call "$KEY_A" woocommerce-reports-sales '{"date_from":"2020-01-01","date_to":"2026-01-01"}'
check "reports-sales 超過 366 天 → 拒絕" "$(err 'ys_mcp_range_too_long')"

# ---------- 4. WooCommerce 寫 ----------
echo "== 4. WooCommerce 寫 =="
call "$KEY_A" woocommerce-product-update "{\"product_id\":$PRODUCT_ID,\"name\":\"ysmcptest-p3b-simple 改名\",\"expected_modified\":\"$MOD\"}"
q product "$PRODUCT_ID"
check "product-update 改名成功、讀回一致" "$(both "$(ok)" "$(yes_if "$(pyq "d['name']")" 'ysmcptest-p3b-simple 改名')")"
call "$KEY_A" woocommerce-product-update "{\"product_id\":$PRODUCT_ID,\"name\":\"x\",\"expected_modified\":\"2000-01-01T00:00:00+00:00\"}"
check "product-update 舊鎖值 → content_changed" "$(err 'content_changed')"
call "$KEY_A" woocommerce-product-update "{\"product_id\":$PRODUCT_ID,\"name\":\"x\"}"
check "product-update 缺鎖值 → 參數錯誤" "$(err invalid_input)"
call "$KEY_A" woocommerce-product-get "{\"product_id\":$PRODUCT_ID}"
MOD=$(pyj "s['date_modified']")
call "$KEY_A" woocommerce-product-update "{\"product_id\":$PRODUCT_ID,\"description\":\"<p>x</p><script>alert(1)</script>\",\"expected_modified\":\"$MOD\"}"
check "product-update 描述有 <script> → unsafe_html" "$(err 'unsafe_html')"
q product "$PRODUCT_ID"
STOCK0=$(pyq "d['stock']")
call "$KEY_A" woocommerce-product-stock-update "{\"product_id\":$PRODUCT_ID,\"operation\":\"increase\",\"quantity\":5}"
q product "$PRODUCT_ID"
check "stock-update increase 5（$STOCK0 → $(pyq "d['stock']")）" "$(both "$(ok)" "$(yes_if "$(pyq "d['stock']")" "$((STOCK0 + 5))")")"
call "$KEY_A" woocommerce-product-stock-update "{\"product_id\":$PRODUCT_ID,\"operation\":\"set\",\"quantity\":1,\"expected_quantity\":999}"
check "stock-update set 目前數量不符 → stock_changed" "$(err 'stock_changed')"
call "$KEY_A" woocommerce-order-note-add "{\"order_id\":$ORDER_ID,\"note\":\"ysmcptest 內部筆記\"}"
q order "$ORDER_ID"
check "order-note-add 成功、筆記帶 [AI]、不是給顧客的" "$(both "$(ok)" "$(yes_if "$(pyq "[n for n in d['notes'] if n['content']=='[AI] ysmcptest 內部筆記' and not n['customer_note']] != []")" true)")"

# ---------- 5. WooCommerce 破壞性（核准） ----------
echo "== 5. WooCommerce 破壞性 =="
call "$KEY_A" woocommerce-product-get "{\"product_id\":$PRODUCT_ID}"
MOD=$(pyj "s['date_modified']")
approve_resend "$KEY_A" woocommerce-product-price-update "{\"product_id\":$PRODUCT_ID,\"regular_price\":\"120\",\"sale_price\":\"99\",\"expected_modified\":\"$MOD\"}"
q product "$PRODUCT_ID"
check "price-update 先開核准單（#$APPROVAL），核准後成功、讀回 120／99" "$(both "$([ -n "$APPROVAL" ] && echo 1 || echo 0)" "$(both "$(ok)" "$(yes_if "$(pyq "d['regular_price']+'/'+d['sale_price']")" '120/99')")")"
approve_resend "$KEY_A" woocommerce-coupon-upsert '{"code":"ysmcptest-p3b-c1","amount":"10","discount_type":"fixed_cart"}'
q coupon ysmcptest-p3b-c1
check "coupon-upsert 新增：核准單（#$APPROVAL）→ 成功、讀回金額 10" "$(both "$([ -n "$APPROVAL" ] && echo 1 || echo 0)" "$(both "$(ok)" "$(yes_if "$(pyq "d['amount']")" 10)")")"
call "$KEY_A" woocommerce-coupon-get '{"code":"ysmcptest-p3b-c1"}'
CMOD=$(pyj "s['date_modified']")
CID=$(pyj "s['id']")
approve_resend "$KEY_A" woocommerce-coupon-upsert "{\"coupon_id\":$CID,\"amount\":\"15\",\"expected_modified\":\"$CMOD\"}"
q coupon ysmcptest-p3b-c1
check "coupon-upsert 修改：核准後成功、讀回 15" "$(both "$(ok)" "$(yes_if "$(pyq "d['amount']")" 15)")"
approve_resend "$KEY_A" woocommerce-coupon-upsert '{"code":"ysmcptest-p3b-c1","amount":"10"}'
check "coupon-upsert 代碼重複 → ys_mcp_code_exists" "$(err 'ys_mcp_code_exists')"
approve_resend "$KEY_A" woocommerce-order-customer-note-add "{\"order_id\":$ORDER_ID,\"note\":\"ysmcptest 給顧客\"}"
q order "$ORDER_ID"
check "order-customer-note-add：核准單（#$APPROVAL）→ 成功、是給顧客的筆記" "$(both "$(ok)" "$(yes_if "$(pyq "[n for n in d['notes'] if n['content']=='ysmcptest 給顧客' and n['customer_note']] != []")" true)")"

# ---------- 6. 改訂單狀態、退款（永遠要核准，授權設 auto 也一樣） ----------
echo "== 6. 改狀態、退款 =="
call "$KEY_A" woocommerce-order-status-update "{\"order_id\":$ORDER_ID,\"new_status\":\"completed\",\"expected_status\":\"processing\"}"
APPROVAL=$(approval_id)
q order "$ORDER_ID"
check "order-status-update 授權 auto 仍開核准單（#$APPROVAL）、狀態未變（$(pyq "d['status']")）" "$(both "$([ -n "$APPROVAL" ] && echo 1 || echo 0)" "$(yes_if "$(pyq "d['status']")" processing)")"
wpcli ys-mcp approval approve "$APPROVAL" >/dev/null
call "$KEY_A" woocommerce-order-status-update "{\"order_id\":$ORDER_ID,\"new_status\":\"completed\",\"expected_status\":\"processing\",\"_ys_approval_id\":$APPROVAL}"
q order "$ORDER_ID"
check "order-status-update 核准後成功、讀回 completed、回傳會寄的信" "$(both "$(ok)" "$(both "$(yes_if "$(pyq "d['status']")" completed)" "$(has '"emails"')")")"
approve_resend "$KEY_A" woocommerce-order-status-update "{\"order_id\":$ORDER_ID,\"new_status\":\"on-hold\",\"expected_status\":\"processing\"}"
check "order-status-update 目前狀態不符 → status_changed" "$(err 'status_changed')"
call "$KEY_A" woocommerce-order-refund-create "{\"order_id\":$ORDER_ID,\"amount\":\"50\",\"reason\":\"ysmcptest\",\"expected_status\":\"completed\",\"expected_refunded_total\":\"0\",\"refund_payment\":true}"
check "order-refund-create 不收 refund_payment 參數（schema 拒絕、沒開核准單）" "$(both "$(err invalid_input)" "$([ -z "$(approval_id)" ] && echo 1 || echo 0)")"
q probe_calls
P0=$(pyq "d")
approve_resend "$KEY_A" woocommerce-order-refund-create "{\"order_id\":$ORDER_ID,\"amount\":\"50\",\"reason\":\"ysmcptest 退款\",\"expected_status\":\"completed\",\"expected_refunded_total\":\"0\"}"
check "order-refund-create 授權 auto 仍開核准單（#$APPROVAL），核准後成功、refunded_payment=false" "$(both "$([ -n "$APPROVAL" ] && echo 1 || echo 0)" "$(both "$(ok)" "$(yes_if "$(pyj "s['refunded_payment']")" false)")")"
check "退款回覆有「沒有退錢」提醒" "$(has '沒有退錢')"
q probe_calls
P1=$(pyq "d")
check "探針金流沒有被呼叫（$P0 → $P1）" "$(yes_if "$P1" "$P0")"
q order "$ORDER_ID"
check "WooCommerce 退款紀錄 1 筆 50、原因帶 [AI]、refunded_payment=false" "$(yes_if "$(pyq "[(r['amount'], r['reason'], r['refunded_payment']) for r in d['refunds']] == [('50.00', '[AI] ysmcptest 退款', False)] or [(r['amount'], r['reason'], r['refunded_payment']) for r in d['refunds']] == [('50', '[AI] ysmcptest 退款', False)]")" true)"
approve_resend "$KEY_A" woocommerce-order-refund-create "{\"order_id\":$ORDER_ID,\"amount\":\"10\",\"reason\":\"ysmcptest 重複\",\"expected_status\":\"completed\",\"expected_refunded_total\":\"0\"}"
check "已退金額不符（防重複退款）→ refund_changed" "$(err 'refund_changed')"
q refund_control "$ORDER_ID"
check "對照組：用金流退款時探針會被呼叫（次數 $(pyq "d['probe_calls']")）" "$(both "$(yes_if "$(pyq "d['refunded_payment']")" true)" "$(yes_if "$(pyq "d['probe_calls']")" "$((P1 + 1))")")"

# ---------- 7. 綁 shop_manager／editor 的代理 E ----------
echo "== 7. 能力 =="
wpcli ys-mcp grant set "$AGENT_E" --pack=woocommerce >/dev/null
[ "$HAS_EL" = "1" ] && wpcli ys-mcp grant set "$AGENT_E" --pack=elementor >/dev/null
call "$KEY_E" woocommerce-order-get "{\"order_id\":$ORDER_ID}"
check "E（shop_manager）在 HPOS 讀得到訂單" "$(ok)"
call "$KEY_E" woocommerce-reports-sales "{\"date_from\":\"$TODAY\",\"date_to\":\"$TODAY\"}"
check "E（shop_manager）讀得到銷售摘要" "$(ok)"
wpcli user set-role "$USER_E" editor >/dev/null
rpc "$KEY_E" '{"jsonrpc":"2.0","id":5,"method":"tools/list"}'
if [ "$HAS_EL" = "1" ]; then
	check "E 改成 editor：tools/list 不列 woocommerce 工具、仍列 elementor" "$(both "$(hasnt 'ys-mcp__woocommerce-')" "$(has 'ys-mcp__elementor-page-read')")"
else
	check "E 改成 editor：tools/list 不列 woocommerce 工具（沒有 Elementor，不看 elementor）" "$(hasnt 'ys-mcp__woocommerce-')"
fi
call "$KEY_E" woocommerce-order-get "{\"order_id\":$ORDER_ID}"
check "E（editor）呼叫 order-get → 能力不足" "$(both "$(err forbidden)" "$(has 'edit_shop_orders')")"
call "$KEY_E" woocommerce-products-list '{}'
check "E（editor）呼叫 products-list → 能力不足" "$(both "$(err forbidden)" "$(has 'edit_products')")"
# 沒有 Elementor 時整段略過（到第 12 節前）。
if [ "$HAS_EL" = "1" ]; then
call "$KEY_E" elementor-page-read "{\"post_id\":$PAGE_ID}"
check "E（editor）讀得到 Elementor 測試頁" "$(ok)"
wpcli option update elementor_exclude_user_roles "'[\"editor\"]'" --format=json >/dev/null
call "$KEY_E" elementor-page-read "{\"post_id\":$PAGE_ID}"
check "Elementor 角色管理排除 editor → page-read 被擋" "$(both "$(err forbidden)" "$(has '角色管理')")"
if [ "$EXCLUDE_BEFORE" = "__none__" ]; then wpcli option delete elementor_exclude_user_roles >/dev/null; else printf '%s' "$EXCLUDE_BEFORE" | ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp option update elementor_exclude_user_roles --format=json" >/dev/null 2>&1; fi
call "$KEY_E" elementor-page-read "{\"post_id\":$PAGE_ID}"
check "還原角色管理後 E 又讀得到" "$(ok)"

# ---------- 8. Elementor 讀 ----------
echo "== 8. Elementor 讀 =="
call "$KEY_A" elementor-kit-get '{}'
check "kit-get 有 Kit 顏色 primary 與字型 secondary" "$(both "$(ok)" "$(yes_if "$(pyj "'primary' in [c['id'] for c in s['colors']] and 'secondary' in [c['id'] for c in s['typography']]")" true)")"
call "$KEY_A" elementor-page-read "{\"post_id\":$PAGE_ID}"
HASH=$(pyj "s['lock']['expected_hash']")
EMOD=$(pyj "s['lock']['expected_modified']")
check "page-read：is_elementor、5 個元素、鎖值（$HASH）" "$(both "$(yes_if "$(pyj "s['is_elementor']")" true)" "$(both "$(yes_if "$(pyj "s['element_count']")" 5)" "$([ -n "$HASH" ] && echo 1 || echo 0)")")"
call "$KEY_A" elementor-element-get "{\"post_id\":$PAGE_ID,\"element_id\":\"a1000002\"}"
check "element-get 讀到標題" "$(both "$(ok)" "$(has 'ysmcptest 標題')")"
call "$KEY_A" elementor-widgets-list '{"search":"heading"}'
check "widgets-list 找得到 heading" "$(both "$(ok)" "$(has '"name":"heading"')")"
call "$KEY_A" elementor-widget-schema '{"widget":"heading","tab":"style"}'
check "widget-schema heading style：title_color 可用 Kit" "$(both "$(ok)" "$(yes_if "$(pyj "[c.get('kit_global') for c in s['controls'] if c['name']=='title_color'] == [True]")" true)")"
call "$KEY_A" elementor-page-read '{"post_id":999999999}'
check "page-read 不存在的頁面 → 錯誤" "$(has '"isError":true')"

# ---------- 9. Elementor 寫 ----------
echo "== 9. Elementor 寫 =="
LOCK="\"expected_hash\":\"$HASH\",\"expected_modified\":\"$EMOD\""
relock() { HASH=$(pyj "s['hash']"); EMOD=$(pyj "s['modified_gmt']"); LOCK="\"expected_hash\":\"$HASH\",\"expected_modified\":\"$EMOD\""; }
OLDLOCK="$LOCK"
call "$KEY_A" elementor-element-set-content "{\"post_id\":$PAGE_ID,\"element_id\":\"a1000002\",\"settings\":{\"title\":\"ysmcptest 新標題\"},$LOCK}"
check "set-content 改標題成功、回新 hash 與修訂版" "$(both "$(ok)" "$(has 'revision_before')")"
relock
q page_data "$PAGE_ID"
GOT=$(pyq "d[0]['elements'][0]['settings']['title']")
check "set-content 讀回 meta：標題已改（$GOT）" "$(yes_if "$GOT" 'ysmcptest 新標題')"
call "$KEY_A" elementor-element-set-content "{\"post_id\":$PAGE_ID,\"element_id\":\"a1000002\",\"settings\":{\"title\":\"x\"},$OLDLOCK}"
check "set-content 舊鎖值 → content_changed" "$(err 'content_changed')"
call "$KEY_A" elementor-element-set-content "{\"post_id\":$PAGE_ID,\"element_id\":\"a1000002\",\"settings\":{\"title_color\":\"#000000\"},$LOCK}"
check "set-content 收到樣式控制項 → unknown_control" "$(err 'unknown_control')"
call "$KEY_A" elementor-element-set-content "{\"post_id\":$PAGE_ID,\"element_id\":\"a1000004\",\"settings\":{\"link\":{\"url\":\"javascript:alert(1)\"}},$LOCK}"
check "set-content 連結 javascript: → bad_url" "$(err 'bad_url')"
call "$KEY_A" elementor-element-set-content "{\"post_id\":$PAGE_ID,\"element_id\":\"a1000003\",\"settings\":{\"editor\":\"<p onclick=\\\"x()\\\">hi</p>\"},$LOCK}"
check "set-content 內文有 on* 屬性 → unsafe_html" "$(err 'unsafe_html')"
call "$KEY_A" elementor-element-set-style "{\"post_id\":$PAGE_ID,\"element_id\":\"a1000002\",\"colors\":{\"title_color\":\"primary\"},\"typography\":{\"typography\":\"secondary\"},\"spacing\":{\"_padding\":{\"unit\":\"px\",\"top\":\"10\",\"right\":\"10\",\"bottom\":\"10\",\"left\":\"10\",\"isLinked\":true}},$LOCK}"
check "set-style Kit 色、Kit 字型、間距成功" "$(ok)"
relock
q page_data "$PAGE_ID"
check "set-style 讀回：__globals__ 是 Kit 參照、間距已寫、本地字型（含平板字級）已拿掉" "$(yes_if "$(pyq "d[0]['elements'][0]['settings']['__globals__'].get('title_color')=='globals/colors?id=primary' and d[0]['elements'][0]['settings']['__globals__'].get('typography_typography')=='globals/typography?id=secondary' and d[0]['elements'][0]['settings']['_padding']['top']=='10' and 'typography_font_size_tablet' not in d[0]['elements'][0]['settings'] and 'typography_typography' not in d[0]['elements'][0]['settings']")" true)"
call "$KEY_A" elementor-element-set-style "{\"post_id\":$PAGE_ID,\"element_id\":\"a1000002\",\"device\":\"tablet\",\"spacing\":{\"_margin\":{\"unit\":\"px\",\"top\":\"5\",\"right\":\"0\",\"bottom\":\"5\",\"left\":\"0\",\"isLinked\":false}},$LOCK}"
check "set-style 平板間距成功" "$(ok)"
relock
q page_data "$PAGE_ID"
check "set-style 平板讀回：_margin_tablet 已寫、桌機 _margin 沒動" "$(yes_if "$(pyq "d[0]['elements'][0]['settings']['_margin_tablet']['top']=='5' and '_margin' not in d[0]['elements'][0]['settings']")" true)"
call "$KEY_A" elementor-element-set-style "{\"post_id\":$PAGE_ID,\"element_id\":\"a1000002\",\"colors\":{\"title_color\":\"#ff0000\"},$LOCK}"
check "set-style 寫死色碼 → literal_color_rejected" "$(err 'literal_color_rejected')"
call "$KEY_A" elementor-element-set-style "{\"post_id\":$PAGE_ID,\"element_id\":\"a1000002\",\"colors\":{\"title_color\":\"nosuch\"},$LOCK}"
check "set-style Kit 沒有的色 → unknown_kit_color" "$(err 'unknown_kit_color')"
call "$KEY_A" elementor-element-insert "{\"post_id\":$PAGE_ID,\"element\":{\"elType\":\"widget\",\"widgetType\":\"heading\",\"settings\":{\"title\":\"x\"}},$LOCK}"
check "insert 元件放頂層 → widget_at_root" "$(err 'widget_at_root')"
call "$KEY_A" elementor-element-insert "{\"post_id\":$PAGE_ID,\"parent_id\":\"b2000001\",\"element\":{\"elType\":\"widget\",\"widgetType\":\"text-editor\",\"settings\":{\"editor\":\"<script>alert(1)</script>\"}},$LOCK}"
check "insert 內文有 <script> → unsafe_html" "$(err 'unsafe_html')"
call "$KEY_A" elementor-element-insert "{\"post_id\":$PAGE_ID,\"parent_id\":\"b2000001\",\"element\":{\"elType\":\"widget\",\"widgetType\":\"heading\",\"settings\":{\"title\":\"x\",\"custom_css\":\"body{display:none}\"}},$LOCK}"
check "insert 有 custom_css → forbidden_setting" "$(err 'forbidden_setting')"
call "$KEY_A" elementor-element-insert "{\"post_id\":$PAGE_ID,\"parent_id\":\"b2000001\",\"element\":{\"elType\":\"widget\",\"widgetType\":\"heading\",\"settings\":{\"title\":\"x\",\"title_color\":\"#123456\"}},$LOCK}"
check "insert 寫死色碼 → literal_color_rejected" "$(err 'literal_color_rejected')"
call "$KEY_A" elementor-element-insert "{\"post_id\":$PAGE_ID,\"parent_id\":\"a1000002\",\"element\":{\"elType\":\"container\",\"settings\":{}},$LOCK}"
check "insert 放進一般元件（heading）底下 → bad_parent" "$(err 'bad_parent')"
call "$KEY_A" elementor-element-insert "{\"post_id\":$PAGE_ID,\"parent_id\":\"b2000001\",\"element\":{\"id\":\"a1000002\",\"elType\":\"widget\",\"widgetType\":\"heading\",\"settings\":{\"title\":\"ysmcptest 插入\",\"__globals__\":{\"title_color\":\"globals/colors?id=accent\"}}},$LOCK}"
NEWID=$(pyj "s['element_id']")
check "insert 進 container B 成功、id 由伺服器重給（$NEWID）" "$(both "$(ok)" "$([ -n "$NEWID" ] && [ "$NEWID" != "a1000002" ] && echo 1 || echo 0)")"
relock
call "$KEY_A" elementor-element-move "{\"post_id\":$PAGE_ID,\"element_id\":\"a1000001\",\"to_parent_id\":\"a1000002\",$LOCK}"
check "move 搬進自己的子元素 → move_into_self" "$(err 'move_into_self')"
call "$KEY_A" elementor-element-move "{\"post_id\":$PAGE_ID,\"element_id\":\"a1000004\",\"to_parent_id\":\"b2000001\",\"position\":0,$LOCK}"
check "move 按鈕搬到 container B 第一個" "$(ok)"
relock
q page_data "$PAGE_ID"
check "move 讀回：B 的第一個是按鈕、A 剩 2 個" "$(yes_if "$(pyq "d[1]['elements'][0]['id']=='a1000004' and len(d[0]['elements'])==2")" true)"
call "$KEY_A" elementor-element-duplicate "{\"post_id\":$PAGE_ID,\"element_id\":\"a1000003\",$LOCK}"
COPY=$(pyj "s['copy_id']")
check "duplicate 成功（$COPY）" "$(both "$(ok)" "$([ -n "$COPY" ] && echo 1 || echo 0)")"
relock

# ---------- 10. Elementor 破壞性 ----------
echo "== 10. Elementor 破壞性 =="
approve_resend "$KEY_A" elementor-element-delete "{\"post_id\":$PAGE_ID,\"element_id\":\"$COPY\",$LOCK}"
check "element-delete：核准單（#$APPROVAL）→ 成功、回報被刪的文字" "$(both "$([ -n "$APPROVAL" ] && echo 1 || echo 0)" "$(both "$(ok)" "$(has 'ysmcptest 內文')")")"
relock
q page_data "$PAGE_ID"
check "element-delete 讀回：複本不在了" "$(yes_if "$(pyq "'$COPY' not in json.dumps(d)")" true)"
# page-write：原樹＋一個新容器（用 Kit 參照）。
"$PY" -I -X utf8 -c '
import json, sys
raw = open(sys.argv[1], encoding="utf-8").read()
d = json.loads(raw[raw.find("["):])
d.append({"elType": "container", "settings": {}, "elements": [{"elType": "widget", "widgetType": "heading", "settings": {"title": "ysmcptest 整頁新增", "__globals__": {"title_color": "globals/colors?id=secondary"}}, "elements": []}]})
open(sys.argv[2], "w", encoding="utf-8").write(json.dumps(d, ensure_ascii=False))
' "$TMP_DIR/query.json" "$TMP_DIR/elements.json"
ELEMENTS=$(cat "$TMP_DIR/elements.json")
approve_resend "$KEY_A" elementor-page-write "{\"post_id\":$PAGE_ID,\"elements\":$ELEMENTS,$LOCK}"
check "page-write：核准單（#$APPROVAL）→ 成功" "$(both "$([ -n "$APPROVAL" ] && echo 1 || echo 0)" "$(ok)")"
relock
q page_data "$PAGE_ID"
check "page-write 讀回：3 個頂層容器、新標題在" "$(yes_if "$(pyq "len(d)==3 and 'ysmcptest 整頁新增' in json.dumps(d, ensure_ascii=False)")" true)"
approve_resend "$KEY_A" elementor-page-write "{\"post_id\":$PAGE_ID,\"elements\":[{\"elType\":\"container\",\"settings\":{},\"elements\":[]}],$LOCK}"
check "page-write 刪掉一半以上 → shrink_rejected（核准後仍擋）" "$(err 'shrink_rejected')"

# ---------- 11. 前台輸出 ----------
echo "== 11. 前台輸出 =="
q render "$PAGE_ID"
check "前台 HTML 有新標題、插入的標題、按鈕" "$(yes_if "$(pyq "all(x in d['html'] for x in ['ysmcptest 新標題','ysmcptest 插入','ysmcptest 按鈕','ysmcptest 整頁新增','elementor-element-a1000002'])")" true)"
check "前台 CSS 用 Kit 變數（--e-global-color-primary、--e-global-typography-secondary）" "$(yes_if "$(pyq "d['css_exists'] and '--e-global-color-primary' in d['css'] and '--e-global-typography-secondary' in d['css']")" true)"
q revisions "$PAGE_ID"
check "測試頁有修訂版本（$(pyq "d")）" "$([ "$(pyq "d")" -ge 2 ] 2>/dev/null && echo 1 || echo 0)"
else
	skip "第 7 節 Elementor 四項、第 8～11 節 Elementor 讀寫與前台輸出（這個站沒有 Elementor）"
fi

# ---------- 12. 稽核 ----------
echo "== 12. 稽核 =="
AUD=$(wpcli db query "\"SELECT CONCAT(ability,'|',result,'|',IFNULL(error_code,'')) FROM ${PREFIX}ys_mcp_audit WHERE id>$AUDIT_START\"" --skip-column-names)
check "稽核有退款的 pending 與 success" "$(both "$(echo "$AUD" | grep -q 'woocommerce-order-refund-create|pending' && echo 1 || echo 0)" "$(echo "$AUD" | grep -q 'woocommerce-order-refund-create|success' && echo 1 || echo 0)")"
if [ "$HAS_EL" = "1" ]; then
	check "稽核有 elementor 寫入成功" "$(echo "$AUD" | grep -q 'elementor-element-set-style|success' && echo 1 || echo 0)"
else
	skip "稽核有 elementor 寫入成功（這個站沒有 Elementor）"
fi
check "稽核有 E 的能力不足（denied）" "$(echo "$AUD" | grep -q 'woocommerce-order-get|denied' && echo 1 || echo 0)"

echo
echo "結果：PASS $PASS　FAIL $FAIL　SKIP $SKIP"
echo "資料保留供截圖：頁面 #$PAGE_ID、訂單 #$ORDER_ID、商品 #$PRODUCT_ID；清理：bash tests/dev-smoke-p3b.sh teardown"
[ "$FAIL" = "0" ]
