#!/bin/bash
# YS MCP fix2：交易資料排除、會給顧客看的工具拒收遮蔽值、核准單遮蔽標記、改訂單狀態預覽的 DEV 端點實測
# （本機 curl 打 DEV；資料準備、讀回、清理經 ssh 跑 wp-cli）
#
# 前提：DEV 已部署並啟用 ys-mcp（含 tests/）。有 WooCommerce 的站會多測商品、優惠券、訂單與改狀態預覽。
#
#   URL=https://<DEV 站>/wp-json/ys-mcp/v1/mcp \
#   SSH_HOST=<ssh 主機別名> WP_PATH=<站台根目錄> ADMIN_ID=<管理員的使用者 ID> \
#   TMP_DIR=<本機暫存夾> bash tests/dev-smoke-fix2.sh [run|teardown]
#
# run：放暫時 mu-plugin（註冊 ys_ec_e2etest 等測試類型）、建測試物件（標題帶 ysmcptest-fix2-e2e）、
#      一個綁 ADMIN_ID 的代理，逐項印 PASS／FAIL，最後自動 teardown（KEEP=1 時保留）。
# teardown：刪代理（含核准單）、測試物件、mu-plugin、這個代理的稽核列。
#
# 有 FAIL 就以 1 結束。

set -u
: "${URL:?請先設定這個環境變數（用法見檔頭）}" "${SSH_HOST:?請先設定這個環境變數（用法見檔頭）}" "${WP_PATH:?請先設定這個環境變數（用法見檔頭）}" "${ADMIN_ID:?請先設定這個環境變數（用法見檔頭）}" "${TMP_DIR:?請先設定這個環境變數（用法見檔頭）}"
MODE="${1:-run}"
mkdir -p "$TMP_DIR"
PY="${PY:-python}"
FIX="wp-content/plugins/ys-mcp/tests/fixtures"
MU="wp-content/mu-plugins/ysmcptest-fix2-cpt.php"
TAG="ysmcptest-fix2-e2e"

PASS=0
FAIL=0
LAST_CODE=''
LAST_BODY=''

wpcli() {
	ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp $*" 2>&1 | grep -v 'Colors.php' | tr -d '\r'
}
remote() { ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && $*" 2>&1 | tr -d '\r'; }
fx() { wpcli eval-file "$FIX/fix2-e2e.php" "$@" | tail -1; }

do_teardown() {
	# shellcheck disable=SC1091
	[ -f "$TMP_DIR/state.env" ] && . "$TMP_DIR/state.env"
	local prefix
	prefix=$(wpcli db prefix)
	if [ -n "${AGENT:-}" ]; then
		wpcli ys-mcp agent revoke "$AGENT" >/dev/null
		wpcli ys-mcp agent delete "$AGENT" >/dev/null
		wpcli db query "\"DELETE FROM ${prefix}ys_mcp_approvals WHERE agent_id=$AGENT\"" >/dev/null
		wpcli db query "\"DELETE FROM ${prefix}ys_mcp_audit WHERE agent_id=$AGENT\"" >/dev/null
	fi
	echo "teardown 物件：$(fx teardown ${IDS:-} "$TAG")"
	remote "rm -f '$MU' && echo mu-plugin-removed"
	rm -f "$TMP_DIR/state.env" "$TMP_DIR/body" "$TMP_DIR/request.json" "$TMP_DIR/query.json"
}

if [ "$MODE" = "teardown" ]; then
	do_teardown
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
call() { # call <工具（不含 ys-mcp__）> <arguments-json>
	rpc "$KEY" "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/call\",\"params\":{\"name\":\"ys-mcp__$1\",\"arguments\":$2}}"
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
yes_if() { [ "$1" = "$2" ] && echo 1 || echo 0; }
is_err() { has '"isError":true'; }
ok() { has '"isError":false'; }
last_code() { wpcli db query "\"SELECT error_code FROM ${PREFIX}ys_mcp_audit WHERE agent_id=$AGENT ORDER BY id DESC LIMIT 1\"" --skip-column-names; }
approval_id() { printf '%s' "$LAST_BODY" | grep -o '核准單 #[0-9]*' | grep -o '[0-9]*' | head -1; }
# pyf <檔案> <運算式>：對 JSON 檔（最後一行）求值，d＝資料。
pyf() {
	"$PY" -I -X utf8 -c '
import json, sys
lines = [l for l in open(sys.argv[1], encoding="utf-8").read().splitlines() if l.strip()]
d = None
for line in reversed(lines):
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
' "$1" "$2" | tr -d '\r'
}

# ---------- 0. 前置 ----------
echo "== 0. 前置 =="
remote "cp '$FIX/fix2-cpt-mu.php' '$MU' && echo mu-plugin-ok"
fx setup "$TAG" > "$TMP_DIR/setup.json"
cat "$TMP_DIR/setup.json"
WOO=$(pyf "$TMP_DIR/setup.json" "d['woo']")
YSEC=$(pyf "$TMP_DIR/setup.json" "d['ysec']")
EXTRA=$(pyf "$TMP_DIR/setup.json" "d['extra']")
PLAIN=$(pyf "$TMP_DIR/setup.json" "d['plain']")
PRODUCT=$(pyf "$TMP_DIR/setup.json" "d.get('product', '')")
COUPON=$(pyf "$TMP_DIR/setup.json" "d.get('coupon', '')")
ORDER=$(pyf "$TMP_DIR/setup.json" "d.get('order', '')")
ORDER_TYPE=$(pyf "$TMP_DIR/setup.json" "d.get('order_post_type', '')")
A=$(wpcli ys-mcp agent create --name=ysmcptest-fix2-e2e --bind-user="$ADMIN_ID" --porcelain | tail -1)
AGENT=$(printf '%s' "$A" | cut -f1)
KEY=$(printf '%s' "$A" | cut -f2)
IDS="$YSEC $EXTRA $PLAIN $PRODUCT $COUPON $ORDER"
cat > "$TMP_DIR/state.env" <<EOF
AGENT=$AGENT
IDS="$IDS"
EOF
check "前置：測試物件（$IDS）、代理 #$AGENT" "$([ -n "$YSEC" ] && [ -n "$EXTRA" ] && [ -n "$PLAIN" ] && [ -n "$KEY" ] && echo 1 || echo 0)"
PREFIX=$(wpcli db prefix)

wpcli ys-mcp grant set "$AGENT" ys-mcp/posts-list ys-mcp/post-get ys-mcp/post-update ys-mcp/post-trash --mode=auto >/dev/null
wpcli ys-mcp grant set "$AGENT" ys-mcp/post-create --mode=approval >/dev/null
if [ "$WOO" = "true" ]; then
	wpcli ys-mcp grant set "$AGENT" ys-mcp/woocommerce-order-customer-note-add ys-mcp/woocommerce-order-status-update --mode=approval >/dev/null
fi

# ---------- 1. F1：core 文章工具不碰交易資料、YS CART 類型、filter 補排除的類型 ----------
echo "== 1. F1 =="
TARGETS="$YSEC:ys_ec_e2etest $EXTRA:ysmcpf2_e2extra"
if [ "$WOO" = "true" ]; then
	TARGETS="$TARGETS $PRODUCT:product $COUPON:shop_coupon $ORDER:$ORDER_TYPE"
fi
STATE_IDS="$YSEC $EXTRA $PRODUCT $COUPON $ORDER"
fx state $STATE_IDS > "$TMP_DIR/before.json"
for T in $TARGETS; do
	ID="${T%%:*}"
	TYPE="${T#*:}"
	call post-get "{\"post_id\":$ID}"
	check "post-get #$ID（$TYPE）→ 擋" "$(both "$(is_err)" "$(has '不開放給 YS MCP')")"
	call post-update "{\"post_id\":$ID,\"title\":\"ysmcpf2-hacked\",\"status\":\"publish\"}"
	check "post-update #$ID（$TYPE）→ 擋" "$(both "$(is_err)" "$(has '不開放給 YS MCP')")"
	call post-trash "{\"post_id\":$ID}"
	check "post-trash #$ID（$TYPE）→ 擋、沒開核准單" "$(both "$(is_err)" "$(yes_if "$(approval_id)" '')")"
	call posts-list "{\"post_type\":\"$TYPE\"}"
	check "posts-list $TYPE → 擋" "$(both "$(is_err)" "$(has '不開放給 YS MCP')")"
	call post-create "{\"post_type\":\"$TYPE\",\"title\":\"$TAG-create-$TYPE\"}"
	check "post-create $TYPE → 擋、沒開核准單" "$(both "$(is_err)" "$(yes_if "$(approval_id)" '')")"
	fx count_title "$TAG-create-$TYPE" > "$TMP_DIR/query.json"
	check "post-create $TYPE → 沒建出東西" "$(yes_if "$(pyf "$TMP_DIR/query.json" 'd')" 0)"
done
if [ "$WOO" = "true" ]; then
	for TYPE in shop_order shop_order_refund shop_order_placehold product_variation shop_subscription; do
		call posts-list "{\"post_type\":\"$TYPE\"}"
		check "posts-list $TYPE → 擋" "$(both "$(is_err)" "$(has '不開放給 YS MCP')")"
	done
fi
fx state $STATE_IDS > "$TMP_DIR/after.json"
check "F1 全部呼叫後測試物件完全沒變（標題、狀態、修改時間、訂單狀態）" "$(yes_if "$(cat "$TMP_DIR/before.json" | tail -1)" "$(cat "$TMP_DIR/after.json" | tail -1)")"
call post-get "{\"post_id\":$PLAIN}"
check "對照組 ysmcpf2_e2plain：post-get 讀得到" "$(ok)"
fx approvals "$AGENT" > "$TMP_DIR/query.json"
check "F1 沒開出任何核准單" "$(yes_if "$(pyf "$TMP_DIR/query.json" 'len(d)')" 0)"

# ---------- 2. F2：核准單遮蔽標記、會給顧客看的工具拒收遮蔽值 ----------
echo "== 2. F2 =="
call post-create "{\"title\":\"$TAG-masked\",\"content\":\"{\\\"api_token\\\":\\\"tok-fix2-secret\\\"}\"}"
AP=$(approval_id)
check "post-create 內容帶 JSON 秘密 → 開核准單 #$AP" "$([ -n "$AP" ] && echo 1 || echo 0)"
fx approvals "$AGENT" > "$TMP_DIR/query.json"
check "核准單 #$AP 的預覽有「內容有遮蔽」標記、看不到秘密原文" "$(both "$(yes_if "$(pyf "$TMP_DIR/query.json" "[a['masked'] for a in d if a['id']==int('${AP:-0}')][0]")" true)" "$(yes_if "$(pyf "$TMP_DIR/query.json" "any('tok-fix2-secret' in (a['preview'] or '') for a in d)")" false)")"
[ -n "$AP" ] && wpcli ys-mcp approval reject "$AP" --note=fix2-test >/dev/null
call post-create "{\"title\":\"$TAG-plain\",\"content\":\"hello\"}"
AP2=$(approval_id)
fx approvals "$AGENT" > "$TMP_DIR/query.json"
check "對照：一般內容的核准單 #$AP2 沒有遮蔽標記" "$(both "$([ -n "$AP2" ] && echo 1 || echo 0)" "$(yes_if "$(pyf "$TMP_DIR/query.json" "[a['masked'] for a in d if a['id']==int('${AP2:-0}')][0]")" false)")"
[ -n "$AP2" ] && wpcli ys-mcp approval reject "$AP2" --note=fix2-test >/dev/null

if [ "$WOO" = "true" ]; then
	N_BEFORE=$(fx approvals "$AGENT" > "$TMP_DIR/query.json"; pyf "$TMP_DIR/query.json" 'len(d)')
	call woocommerce-order-customer-note-add "{\"order_id\":$ORDER,\"note\":\"{\\\"api_token\\\":\\\"x\\\"}\"}"
	check "order-customer-note-add 帶 {\"api_token\":\"x\"} → 直接拒絕（masked_customer_content）、沒開核准單" "$(both "$(both "$(is_err)" "$(has '遮蔽')")" "$(both "$(yes_if "$(approval_id)" '')" "$(yes_if "$(last_code)" masked_customer_content)")")"
	call woocommerce-order-customer-note-add "{\"order_id\":$ORDER,\"note\":\"x [ys-mcp-masked: 12 chars] y\"}"
	check "order-customer-note-add 帶遮蔽字串 → 直接拒絕、沒開核准單" "$(both "$(is_err)" "$(yes_if "$(approval_id)" '')")"
	fx approvals "$AGENT" > "$TMP_DIR/query.json"
	check "核准單數沒增加" "$(yes_if "$(pyf "$TMP_DIR/query.json" 'len(d)')" "$N_BEFORE")"
	fx state "$ORDER" > "$TMP_DIR/query.json"
	check "訂單沒有新增任何筆記" "$(yes_if "$(pyf "$TMP_DIR/query.json" "d['$ORDER']['all_notes']")" "$(pyf "$TMP_DIR/before.json" "d['$ORDER']['all_notes']")")"

	# ---------- 3. 改訂單狀態的預覽 ----------
	echo "== 3. 改狀態預覽 =="
	call woocommerce-order-status-update "{\"order_id\":$ORDER,\"new_status\":\"completed\",\"expected_status\":\"pending\"}"
	AP3=$(approval_id)
	check "order-status-update → 開核准單 #$AP3" "$([ -n "$AP3" ] && echo 1 || echo 0)"
	fx approvals "$AGENT" > "$TMP_DIR/query.json"
	H="[a['human'] for a in d if a['id']==int('${AP3:-0}')][0]"
	echo "      頂端警示：$(pyf "$TMP_DIR/query.json" "$H['warnings'][0]")"
	echo "      改狀態時會執行的外掛：$(pyf "$TMP_DIR/query.json" "[r['value'] for r in $H['rows'] if r['label']=='改狀態時會執行的外掛'][0]")"
	check "預覽第一則警示是「改狀態可能觸發外部金流或物流動作」" "$(yes_if "$(pyf "$TMP_DIR/query.json" "$H['warnings'][0].startswith('改狀態可能觸發外部金流或物流動作')")" true)"
	check "預覽有「改狀態時會執行的外掛」列、列出 WooCommerce" "$(yes_if "$(pyf "$TMP_DIR/query.json" "'WooCommerce' in [r['value'] for r in $H['rows'] if r['label']=='改狀態時會執行的外掛'][0]")" true)"
	[ -n "$AP3" ] && wpcli ys-mcp approval reject "$AP3" --note=fix2-test >/dev/null
	fx state "$ORDER" > "$TMP_DIR/query.json"
	check "訂單狀態仍是 pending（預覽沒有執行任何回呼）" "$(yes_if "$(pyf "$TMP_DIR/query.json" "d['$ORDER']['order_status']")" pending)"
fi

# ---------- 收尾 ----------
if [ "${KEEP:-0}" != "1" ]; then
	echo "== teardown =="
	do_teardown
fi
echo
echo "合計：$PASS 通過，$FAIL 失敗"
[ "$FAIL" -eq 0 ]
