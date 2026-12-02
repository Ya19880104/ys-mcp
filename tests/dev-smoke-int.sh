#!/bin/bash
# YS MCP：整合收尾（0.1.0-beta.1）DEV 端到端實測（本機 curl 打 DEV；建資料、讀回經 ssh 跑 wp-cli）
#
#   URL=https://<DEV 站>/wp-json/ys-mcp/v1/mcp SSH_HOST=<ssh 主機別名> WP_PATH=<站台根目錄> bash tests/dev-smoke-int.sh
#
# 涵蓋：1 開核准單前先驗證輸入（不合法直接錯、不開單）、2 核准單的人看預覽（摘要、要注意）、
#       3 低權限管理員不能管高權限帳號的代理與核准單（後台 AJAX 與 WP-CLI）、6 核准頁只放摘要、展開時 AJAX 讀內容。
# GreenShift 有啟用時多測 class-upsert／page-write 的驗證與預覽。
# 自己建立、自己清理（結束時 trap）：使用者 ysmcptest-int-adm（管理員）、-op（作者＋manage_options／edit_users／list_users）；
# 名稱 ysmcptest-int- 開頭的代理（連同授權、核准單）；標題 ysmcptest-int- 開頭的頁面；option ysmcptest_int_*；本次的稽核列。
# 核准單一律拒絕，不執行任何寫入。需要 DEV 裝了 wp-cli-login-server（wp login）。每項印 PASS／FAIL，有 FAIL 就以 1 結束。

set -u
: "${URL:?請先設定這個環境變數（用法見檔頭）}" "${SSH_HOST:?請先設定這個環境變數（用法見檔頭）}" "${WP_PATH:?請先設定這個環境變數（用法見檔頭）}"

PASS=0
FAIL=0
LAST_CODE=''
LAST_BODY=''
TMP_DIR="${TMP_DIR:-$(mktemp -d)}"
SITE="${URL%%/wp-json/*}"
AJAX="$SITE/wp-admin/admin-ajax.php"

wpcli() {
	ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp $*" 2>&1 | grep -v 'Colors.php' | tr -d '\r'
}
wpeval() {
	printf '<?php %s\n' "$1" | ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp eval-file -" 2>&1 | grep -v 'Colors.php' | tr -d '\r'
}
check() {
	local label="$1" ok="$2"
	if [ "$ok" = "1" ]; then
		PASS=$((PASS + 1))
		echo "PASS  $label"
	else
		FAIL=$((FAIL + 1))
		echo "FAIL  $label"
		echo "      HTTP $LAST_CODE  ${LAST_BODY:0:600}"
	fi
}
has() { case "$LAST_BODY" in *"$1"*) echo 1 ;; *) echo 0 ;; esac; }
hasnt() { case "$LAST_BODY" in *"$1"*) echo 0 ;; *) echo 1 ;; esac; }
both() { [ "$1" = "1" ] && [ "$2" = "1" ] && echo 1 || echo 0; }
code() { [ "$LAST_CODE" = "$1" ] && echo 1 || echo 0; }
in_text() { case "$1" in *"$2"*) echo 1 ;; *) echo 0 ;; esac; }
rpc() {
	local key="$1" body="$2"
	printf '%s' "$body" > "$TMP_DIR/request.json"
	LAST_CODE=$(curl -sS --max-time 60 -o "$TMP_DIR/body" -w '%{http_code}' \
		-X POST "$URL" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
		-H 'MCP-Protocol-Version: 2025-11-25' -H "Authorization: Bearer $key" --data-binary @"$TMP_DIR/request.json")
	LAST_BODY=$(cat "$TMP_DIR/body")
}
call() { rpc "$1" "{\"jsonrpc\":\"2.0\",\"id\":$2,\"method\":\"tools/call\",\"params\":{\"name\":\"$3\",\"arguments\":$4}}"; }
approval_no() { printf '%s' "$LAST_BODY" | grep -o '核准單 #[0-9]*' | grep -o '[0-9]*' | head -1; }
jstr() { printf '%s' "$LAST_BODY" | grep -o "\"$1\":\"[^\"]*\"" | head -1 | sed "s/^\"$1\":\"//; s/\"$//"; }
fetch() {
	local u="$1"
	shift
	LAST_CODE=$(curl -sS --max-time 60 -o "$TMP_DIR/body" -w '%{http_code}' "$@" "$u")
	LAST_BODY=$(cat "$TMP_DIR/body")
}
ajax() { # ajax <cookie 檔> <nonce> <action> [--data-urlencode k=v…]
	local jar="$1" nonce="$2" action="$3"
	shift 3
	fetch "$AJAX" -b "$jar" --data-urlencode "action=$action" --data-urlencode "nonce=$nonce" "$@"
}
login_as() {
	local link
	link=$(wpcli login create "$1" --url-only | grep -o 'https\?://[^[:space:]]*' | head -1)
	rm -f "$2"
	[ -n "$link" ] && curl -sS --max-time 60 -o /dev/null -c "$2" -b "$2" -L "$link"
	grep -q 'wordpress_logged_in' "$2" 2>/dev/null && echo 1 || echo 0
}
admin_nonce() {
	fetch "$SITE/wp-admin/admin.php?page=ys-mcp&tab=agents" -b "$1"
	printf '%s' "$LAST_BODY" | grep -o 'ysMcpAdmin = {[^}]*' | grep -o '"nonce":"[a-z0-9]*"' | head -1 | sed 's/.*:"//; s/"$//'
}
agent_porcelain() { printf '%s\n' "$1" | grep -E '^[0-9]+	ysmcp_' | head -1; }
sql() { wpcli db query "\"$1\"" --skip-column-names; }
approval_field() { sql "SELECT $2 FROM ${PREFIX}ys_mcp_approvals WHERE id=$1"; }
count_approvals() { sql "SELECT COUNT(*) FROM ${PREFIX}ys_mcp_approvals WHERE agent_id=$1"; }

PREFIX=$(wpcli db prefix)
AUDIT_START=$(sql "SELECT COALESCE(MAX(id),0) FROM ${PREFIX}ys_mcp_audit")
ADM=ysmcptest-int-adm
OP=ysmcptest-int-op
JAR_OP="$TMP_DIR/jar-op"
JAR_ADM="$TMP_DIR/jar-adm"

cleanup() {
	trap - EXIT
	echo "== 清理 =="
	wpeval "
global \$wpdb;
\$uids = array_map( 'intval', (array) \$wpdb->get_col( \"SELECT ID FROM {\$wpdb->users} WHERE user_login LIKE 'ysmcptest-int-%'\" ) );
\$aids = array();
foreach ( \YangSheep\MCP\Agents\YSAgentRepository::all() as \$a ) {
	if ( 0 === strpos( (string) \$a['name'], 'ysmcptest-int-' ) || in_array( (int) \$a['user_id'], \$uids, true ) ) {
		\$aids[] = (int) \$a['id'];
		\YangSheep\MCP\Agents\YSAgentRepository::revoke( (int) \$a['id'] );
		\YangSheep\MCP\Agents\YSAgentRepository::delete( (int) \$a['id'] );
		\$wpdb->delete( \YangSheep\MCP\Database\YSTableMaker::table( 'approvals' ), array( 'agent_id' => (int) \$a['id'] ), array( '%d' ) );
	}
}
foreach ( (array) \$wpdb->get_col( \"SELECT ID FROM {\$wpdb->posts} WHERE post_title LIKE 'ysmcptest-int-%'\" ) as \$p ) {
	wp_delete_post( (int) \$p, true );
}
foreach ( (array) \$wpdb->get_col( \"SELECT option_name FROM {\$wpdb->options} WHERE option_name LIKE 'ysmcptest\\\\_int\\\\_%'\" ) as \$o ) {
	delete_option( \$o );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( \$uids as \$u ) {
	wp_delete_user( \$u );
}
\$in_u = implode( ',', array_merge( \$uids, array( 0 ) ) );
\$in_a = implode( ',', array_merge( \$aids, array( 0 ) ) );
\$n = \$wpdb->query( \"DELETE FROM {\$wpdb->prefix}ys_mcp_audit WHERE id > $AUDIT_START AND ( user_id IN (\$in_u) OR agent_id IN (\$in_a) )\" );
echo 'agents=' . count( \$aids ) . ' users=' . count( \$uids ) . ' audit=' . (int) \$n;
"
	echo
	rm -f "$JAR_OP" "$JAR_ADM"
	LEFT=$(sql "SELECT (SELECT COUNT(*) FROM ${PREFIX}users WHERE user_login LIKE 'ysmcptest-int-%') + (SELECT COUNT(*) FROM ${PREFIX}ys_mcp_agents WHERE name LIKE 'ysmcptest-int-%') + (SELECT COUNT(*) FROM ${PREFIX}posts WHERE post_title LIKE 'ysmcptest-int-%') + (SELECT COUNT(*) FROM ${PREFIX}options WHERE option_name LIKE 'ysmcptest_int_%')")
	check "清理後沒有殘留（使用者＋代理＋頁面＋option：$LEFT）" "$([ "$LEFT" = "0" ] && echo 1 || echo 0)"
	echo "結果：PASS $PASS　FAIL $FAIL"
	[ "$FAIL" -eq 0 ]
	exit $?
}
trap cleanup EXIT

echo "== 0. 準備 =="
ADM_UID=$(wpcli user create "$ADM" "$ADM@example.invalid" --role=administrator --porcelain | grep -E '^[0-9]+$')
OP_UID=$(wpcli user create "$OP" "$OP@example.invalid" --role=author --porcelain | grep -E '^[0-9]+$')
for cap in manage_options edit_users list_users; do wpcli user add-cap "$OP" "$cap" >/dev/null; done
# 0.2.0-beta.2 起有存取政策：op 不是 administrator，加個人設定（上限全部）才能用 MCP；刪帳號時外掛自己拿掉這筆。
wpeval "\YangSheep\MCP\Policy\YSAccessPolicy::add_user_scope( ${OP_UID:-0}, array( 'presets' => array( 'all' ), 'tools' => array() ) ); echo 'policy';" >/dev/null
check "建立測試使用者（adm #$ADM_UID、op #$OP_UID）" "$([ -n "$ADM_UID" ] && [ -n "$OP_UID" ] && echo 1 || echo 0)"
LINE=$(agent_porcelain "$(wpcli ys-mcp agent create --name=ysmcptest-int-adm --bind-user="$ADM" --porcelain)")
AG_ADM=$(printf '%s' "$LINE" | cut -f1)
KEY_ADM=$(printf '%s' "$LINE" | cut -f2)
LINE=$(agent_porcelain "$(wpcli --user="$OP" ys-mcp agent create --name=ysmcptest-int-op --bind-user="$OP" --porcelain)")
AG_OP=$(printf '%s' "$LINE" | cut -f1)
KEY_OP=$(printf '%s' "$LINE" | cut -f2)
check "建立代理（adm #$AG_ADM、op #$AG_OP）" "$([ -n "$AG_ADM" ] && [ -n "$AG_OP" ] && echo 1 || echo 0)"
wpcli ys-mcp grant set "$AG_ADM" ys-mcp/option-update ys-mcp/post-trash >/dev/null
wpcli ys-mcp grant set "$AG_OP" ys-mcp/option-update >/dev/null
GS=0
rpc "$KEY_ADM" '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
wpcli ys-mcp grant set "$AG_ADM" --pack=greenshift >/dev/null 2>&1 && GS=1
rpc "$KEY_ADM" '{"jsonrpc":"2.0","id":2,"method":"tools/list"}'
[ "$(has 'ys-mcp__greenshift-class-upsert')" = "1" ] || GS=0
echo "      GreenShift 工具：$([ "$GS" = "1" ] && echo 有 || echo 沒有)"

echo "== 1. 開核准單前先驗證 =="
N0=$(count_approvals "$AG_ADM")
call "$KEY_ADM" 10 ys-mcp__option-update '{"name":"widget_text","value":"x"}'
check "option-update 封鎖的 option → 工具錯誤、不提核准單" "$(both "$(has '"isError":true')" "$(both "$(has '保護清單')" "$(hasnt '核准單')")")"
call "$KEY_ADM" 11 ys-mcp__option-update '{"name":"ysmcptest_int_opt","value":"[ys-mcp-masked: 9 chars]"}'
check "option-update 值有遮蔽字串 → 錯誤、不開單" "$(both "$(has '"isError":true')" "$(hasnt '核准單')")"
call "$KEY_ADM" 12 ys-mcp__post-trash '{"post_id":999999999}'
check "post-trash 不存在的文章 → 錯誤、不開單" "$(both "$(has '"isError":true')" "$(hasnt '核准單')")"
N1=$(count_approvals "$AG_ADM")
check "被擋的呼叫沒有建核准單（$N0 → $N1）" "$([ "$N0" = "$N1" ] && echo 1 || echo 0)"
BIG="ysmcpint-bigmarker-$(head -c 3000 < /dev/zero | tr '\0' 'x')<b>粗</b>"
call "$KEY_ADM" 13 ys-mcp__option-update "{\"name\":\"ysmcptest_int_opt\",\"value\":\"$BIG\"}"
AP_OPT=$(approval_no)
check "合法的 option-update → 開核准單（#$AP_OPT）" "$([ -n "$AP_OPT" ] && echo 1 || echo 0)"
VAL=$(wpcli option get ysmcptest_int_opt 2>&1 | head -1)
check "…還沒寫入（$(printf '%s' "$VAL" | cut -c1-40)）" "$(in_text "$VAL" 'Error')"

if [ "$GS" = "1" ]; then
	call "$KEY_ADM" 20 ys-mcp__greenshift-classes-list '{"prefix":""}'
	OPT_HASH=$(jstr hash)
	N0=$(count_approvals "$AG_ADM")
	call "$KEY_ADM" 21 ys-mcp__greenshift-class-upsert "{\"value\":\"Bad Name\",\"css\":\".x{display:block}\",\"expected_class_hash\":\"new\",\"expected_option_hash\":\"$OPT_HASH\"}"
	check "class-upsert 名稱不合規 → 錯誤、不開單" "$(both "$(has '"isError":true')" "$(hasnt '核准單')")"
	call "$KEY_ADM" 22 ys-mcp__greenshift-class-upsert "{\"value\":\"ys-mcp-int-note\",\"css\":\".ys-mcp-int-note{display:block}\",\"expected_class_hash\":\"new\",\"expected_option_hash\":\"stale\"}"
	check "class-upsert 舊的 option hash → content_changed、不開單" "$(both "$(has 'content_changed')" "$(hasnt '核准單')")"
	N1=$(count_approvals "$AG_ADM")
	check "GreenShift 被擋的呼叫沒有建核准單（$N0 → $N1）" "$([ "$N0" = "$N1" ] && echo 1 || echo 0)"

	echo "== 2. 核准單的人看預覽（GreenShift） =="
	call "$KEY_ADM" 23 ys-mcp__greenshift-class-upsert "{\"value\":\"ys-mcp-int-note\",\"css\":\".ys-mcp-int-note{display:block;padding:4px}\",\"expected_class_hash\":\"new\",\"expected_option_hash\":\"$OPT_HASH\"}"
	AP_GS=$(approval_no)
	SUM=$(approval_field "$AP_GS" preview_summary)
	check "class-upsert 開單（#$AP_GS）、摘要「$SUM」" "$(both "$([ -n "$AP_GS" ] && echo 1 || echo 0)" "$(in_text "$SUM" '新增全域類別 ys-mcp-int-note')")"
	HP=$(approval_field "$AP_GS" "LEFT(human_preview, 400)")
	check "…human_preview 有表格列（類別、CSS）" "$(both "$(in_text "$HP" '"rows"')" "$(in_text "$HP" 'ys-mcp-int-note')")"
	PAGE_ID=$(wpeval "echo wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'ysmcptest-int-gs', 'post_content' => '<!-- wp:paragraph --><p>a</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>b</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>c</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>d</p><!-- /wp:paragraph -->' ) );" | grep -E '^[0-9]+$')
	check "建 GreenShift 測試頁（#$PAGE_ID）" "$([ -n "$PAGE_ID" ] && echo 1 || echo 0)"
	call "$KEY_ADM" 24 ys-mcp__greenshift-page-read "{\"post_id\":$PAGE_ID}"
	H1=$(jstr content_hash)
	call "$KEY_ADM" 25 ys-mcp__greenshift-page-write "{\"post_id\":$PAGE_ID,\"markup\":\"<!-- wp:paragraph --><p>only</p><!-- /wp:paragraph -->\",\"expected_hash\":\"$H1\"}"
	check "page-write 縮減超過一半沒帶 allow_shrink → 錯誤、不開單" "$(both "$(has 'shrink_blocked')" "$(hasnt '核准單')")"
	call "$KEY_ADM" 26 ys-mcp__greenshift-page-write "{\"post_id\":$PAGE_ID,\"markup\":\"<!-- wp:paragraph --><p>only</p><!-- /wp:paragraph -->\",\"expected_hash\":\"$H1\",\"allow_shrink\":true}"
	AP_PW=$(approval_no)
	SUM=$(approval_field "$AP_PW" preview_summary)
	ALERT=$(approval_field "$AP_PW" preview_alert)
	check "page-write 開單（#$AP_PW）、摘要「$SUM」、要注意=$ALERT" "$(both "$(in_text "$SUM" '4 → 1')" "$([ "$ALERT" = "1" ] && echo 1 || echo 0)")"
	CONTENT=$(wpcli post get "$PAGE_ID" --field=post_content)
	check "…頁面沒被改（預覽與驗證都是唯讀）" "$(in_text "$CONTENT" '<p>d</p>')"
fi

echo "== 3. 低權限管理員 =="
call "$KEY_OP" 30 ys-mcp__option-update '{"name":"ysmcptest_int_op","value":"x"}'
AP_OP=$(approval_no)
check "op 自己的代理開單（#$AP_OP）" "$([ -n "$AP_OP" ] && echo 1 || echo 0)"
check "op 用一次性連結登入後台" "$(login_as "$OP" "$JAR_OP")"
NONCE_OP=$(admin_nonce "$JAR_OP")
check "op 拿到後台 AJAX nonce" "$([ -n "$NONCE_OP" ] && echo 1 || echo 0)"
ajax "$JAR_OP" "$NONCE_OP" ys_mcp_agent_status --data-urlencode "agent_id=$AG_ADM" --data-urlencode "status=disabled"
check "AJAX：op 停用管理員的代理 → 403" "$(both "$(code 403)" "$(has '"success":false')")"
ajax "$JAR_OP" "$NONCE_OP" ys_mcp_agent_revoke --data-urlencode "agent_id=$AG_ADM"
check "AJAX：op 撤銷管理員的代理 → 403" "$(code 403)"
ajax "$JAR_OP" "$NONCE_OP" ys_mcp_agent_delete --data-urlencode "agent_id=$AG_ADM"
check "AJAX：op 刪除管理員的代理 → 403" "$(code 403)"
ajax "$JAR_OP" "$NONCE_OP" ys_mcp_grants_save --data-urlencode "agent_id=$AG_ADM" --data-urlencode "grants[ys-mcp/site-overview]=1"
check "AJAX：op 改管理員代理的授權 → 403" "$(code 403)"
ajax "$JAR_OP" "$NONCE_OP" ys_mcp_oauth_revoke --data-urlencode "agent_id=$AG_ADM" --data-urlencode "family=all"
check "AJAX：op 撤銷管理員代理的 OAuth → 403" "$(code 403)"
ajax "$JAR_OP" "$NONCE_OP" ys_mcp_agent_update --data-urlencode "agent_id=$AG_ADM" --data-urlencode "name=ysmcptest-int-hijack" --data-urlencode "user_id=$ADM_UID"
check "AJAX：op 改管理員代理的名稱 → 拒絕" "$(both "$(has '"success":false')" "$(has 'ysmcptest-int-adm')")"
STATE=$(sql "SELECT CONCAT(status,'|',name) FROM ${PREFIX}ys_mcp_agents WHERE id=$AG_ADM")
# 不用 wp db query：查詢字串裡有 update 字樣時 wp-cli 會當成寫入查詢、不印結果。
GRANTS=$(wpeval "echo isset( \YangSheep\MCP\Agents\YSGrantRepository::for_agent( $AG_ADM )['ys-mcp/option-update'] ) ? 1 : 0;")
check "…管理員的代理沒被改（$STATE、授權還在 $GRANTS）" "$(both "$([ "$STATE" = "active|ysmcptest-int-adm" ] && echo 1 || echo 0)" "$([ "$GRANTS" = "1" ] && echo 1 || echo 0)")"
ajax "$JAR_OP" "$NONCE_OP" ys_mcp_approval_decide --data-urlencode "approval_id=$AP_OPT" --data-urlencode "decision=approve"
check "AJAX：op 核准綁管理員的單 → 403" "$(code 403)"
ajax "$JAR_OP" "$NONCE_OP" ys_mcp_approval_decide --data-urlencode "approval_id=$AP_OPT" --data-urlencode "decision=reject"
check "AJAX：op 拒絕綁管理員的單 → 403" "$(code 403)"
ajax "$JAR_OP" "$NONCE_OP" ys_mcp_approval_detail --data-urlencode "approval_id=$AP_OPT"
check "AJAX：op 展開綁管理員的單 → 403、沒有內容" "$(both "$(code 403)" "$(hasnt 'ysmcpint-bigmarker')")"
check "…單還是待核准（$(approval_field "$AP_OPT" status)）" "$([ "$(approval_field "$AP_OPT" status)" = "pending" ] && echo 1 || echo 0)"
ajax "$JAR_OP" "$NONCE_OP" ys_mcp_approval_detail --data-urlencode "approval_id=$AP_OP"
check "AJAX：op 展開自己的單 → 成功" "$(both "$(code 200)" "$(has '"success":true')")"
ajax "$JAR_OP" "$NONCE_OP" ys_mcp_agent_status --data-urlencode "agent_id=$AG_OP" --data-urlencode "status=disabled"
check "AJAX：op 停用自己的代理 → 成功" "$(both "$(code 200)" "$(has '"success":true')")"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp&tab=approvals&status=pending" -b "$JAR_OP"
check "核准頁（op）：管理員的單顯示權限不足、沒有核准鈕" "$(both "$(has '權限不足')" "$(hasnt "data-approval_id=\"$AP_OPT\"")")"
OUT=$(wpcli --user="$OP" ys-mcp agent disable "$AG_ADM")
check "CLI --user=op：停用管理員的代理 → 拒絕" "$(in_text "$OUT" 'Error')"
OUT=$(wpcli --user="$OP" ys-mcp grant set "$AG_ADM" ys-mcp/site-overview)
check "CLI --user=op：改管理員代理的授權 → 拒絕" "$(in_text "$OUT" 'Error')"
OUT=$(wpcli --user="$OP" ys-mcp approval approve "$AP_OPT")
check "CLI --user=op：核准綁管理員的單 → 拒絕" "$(in_text "$OUT" 'Error')"
OUT=$(wpcli --user="$OP" ys-mcp agent revoke "$AG_ADM")
check "CLI --user=op：撤銷管理員的代理 → 拒絕" "$(in_text "$OUT" 'Error')"
check "…單還是待核准、代理還是啟用（$(approval_field "$AP_OPT" status)／$(sql "SELECT status FROM ${PREFIX}ys_mcp_agents WHERE id=$AG_ADM")）" "$(both "$([ "$(approval_field "$AP_OPT" status)" = "pending" ] && echo 1 || echo 0)" "$([ "$(sql "SELECT status FROM ${PREFIX}ys_mcp_agents WHERE id=$AG_ADM")" = "active" ] && echo 1 || echo 0)")"

echo "== 6. 核准頁只放摘要、展開時讀內容 =="
check "管理員用一次性連結登入後台" "$(login_as "$ADM" "$JAR_ADM")"
NONCE_ADM=$(admin_nonce "$JAR_ADM")
fetch "$SITE/wp-admin/admin.php?page=ys-mcp&tab=approvals&status=pending" -b "$JAR_ADM"
check "核准頁（管理員）：有展開區塊與核准鈕，HTML 裡沒有完整參數" "$(both "$(has "data-ys-mcp-detail=\"$AP_OPT\"")" "$(both "$(has "data-approval_id=\"$AP_OPT\"")" "$(hasnt 'ysmcpint-bigmarker')")")"
if [ "$GS" = "1" ]; then
	check "核准頁：顯示 GreenShift 的摘要與「要注意」" "$(both "$(has '新增全域類別 ys-mcp-int-note')" "$(has '要注意')")"
fi
ajax "$JAR_ADM" "$NONCE_ADM" ys_mcp_approval_detail --data-urlencode "approval_id=$AP_OPT"
check "AJAX 展開：管理員拿到完整參數（已跳脫）" "$(both "$(has 'ysmcpint-bigmarker')" "$(both "$(hasnt '<b>粗')" "$(has '&lt;b&gt;')")")"
fetch "$AJAX" -b "$JAR_ADM" --data-urlencode "action=ys_mcp_approval_detail" --data-urlencode "nonce=bad" --data-urlencode "approval_id=$AP_OPT"
check "AJAX 展開：nonce 錯 → 403、沒有內容" "$(both "$(code 403)" "$(hasnt 'ysmcpint-bigmarker')")"
fetch "$AJAX" --data-urlencode "action=ys_mcp_approval_detail" --data-urlencode "nonce=$NONCE_ADM" --data-urlencode "approval_id=$AP_OPT"
check "AJAX 展開：沒登入 → 沒有內容" "$(hasnt 'ysmcpint-bigmarker')"
if [ "$GS" = "1" ]; then
	ajax "$JAR_ADM" "$NONCE_ADM" ys_mcp_approval_detail --data-urlencode "approval_id=$AP_PW"
	check "AJAX 展開 page-write：有預覽表格與警告" "$(both "$(has 'ys-mcp-human-preview')" "$(has 'allow_shrink')")"
fi
for ap in $AP_OPT ${AP_GS:-} ${AP_PW:-}; do
	wpcli ys-mcp approval reject "$ap" --note=ysmcptest-int >/dev/null
done
check "測試開的單全部拒絕（沒有執行任何寫入）" "$([ "$(approval_field "$AP_OPT" status)" = "rejected" ] && echo 1 || echo 0)"
