#!/bin/bash
# YS MCP：安全修正（sec1）DEV 端到端實測（本機 curl 打 DEV；建資料、核准、讀回經 ssh 跑 wp-cli）
#
#   URL=https://<DEV 站>/wp-json/ys-mcp/v1/mcp SSH_HOST=<ssh 主機別名> WP_PATH=<站台根目錄> bash tests/dev-smoke-sec.sh
#
# 涵蓋：1 綁定權限（CLI 與後台 AJAX）、2 改綁（金鑰作廢、核准單關閉）、3 option-update（永遠核准、kses、封鎖、跳脫的秘密欄位）、
#       8 OAuth 回呼主機（不信任主機要勾選、允許清單）、9 改密碼（撤銷 OAuth、金鑰作廢）。
# 自己建立、自己清理（結束時 trap）：使用者 ysmcptest-sec-adm／-adm2（管理員）、-op（作者＋manage_options／edit_users／list_users，
# 沒有 unfiltered_html）、-ed（編輯）；名稱 ysmcptest-sec- 開頭的代理與 OAuth 客戶端（連同授權、權杖、核准單）；
# option ysmcptest_sec_*；本次測試期間這些使用者與代理的稽核列。oauth_redirect_hosts 設定測完還原。
# 需要 DEV 裝了 wp-cli-login-server（wp login）；本機要有 curl、openssl。每項印 PASS／FAIL，有 FAIL 就以 1 結束。

set -u
: "${URL:?請先設定這個環境變數（用法見檔頭）}" "${SSH_HOST:?請先設定這個環境變數（用法見檔頭）}" "${WP_PATH:?請先設定這個環境變數（用法見檔頭）}"

PASS=0
FAIL=0
LAST_CODE=''
LAST_BODY=''
LAST_HEADERS=''
TMP_DIR="${TMP_DIR:-$(mktemp -d)}"
SITE="${URL%%/wp-json/*}"
OAUTH_BASE="$SITE/wp-json/ys-mcp/v1/oauth"
ADMIN_POST="$SITE/wp-admin/admin-post.php"
AJAX="$SITE/wp-admin/admin-ajax.php"
BS='\'

wpcli() {
	# DEV 的 wp-cli phar 在 PHP 8.5 會印 Colors.php 的 Deprecated，濾掉。
	ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp $*" 2>&1 | grep -v 'Colors.php' | tr -d '\r'
}
# wpeval <PHP 程式碼>：經 stdin 傳給 wp eval-file。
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
	LAST_CODE=$(curl -sS --max-time 60 -o "$TMP_DIR/body" -D "$TMP_DIR/headers" -w '%{http_code}' \
		-X POST "$URL" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
		-H 'MCP-Protocol-Version: 2025-11-25' -H "Authorization: Bearer $key" --data-binary @"$TMP_DIR/request.json")
	LAST_BODY=$(cat "$TMP_DIR/body")
}
call() { rpc "$1" "{\"jsonrpc\":\"2.0\",\"id\":$2,\"method\":\"tools/call\",\"params\":{\"name\":\"$3\",\"arguments\":$4}}"; }
ping_with() { rpc "$1" '{"jsonrpc":"2.0","id":9,"method":"ping"}'; }
approval_no() { printf '%s' "$LAST_BODY" | grep -o '核准單 #[0-9]*' | grep -o '[0-9]*' | head -1; }
fetch() {
	local u="$1"
	shift
	LAST_CODE=$(curl -sS --max-time 60 -o "$TMP_DIR/body" -D "$TMP_DIR/headers" -w '%{http_code}' "$@" "$u")
	LAST_BODY=$(cat "$TMP_DIR/body")
	LAST_HEADERS=$(tr -d '\r' < "$TMP_DIR/headers")
}
hdr() { printf '%s\n' "$LAST_HEADERS" | grep -i "^$1:" | tail -1 | sed 's/^[^:]*:[[:space:]]*//'; }
qparam() { printf '%s' "$1" | grep -o "[?&]$2=[^&]*" | head -1 | sed 's/^[?&][^=]*=//'; }
jfield() { printf '%s' "$LAST_BODY" | grep -o "\"$1\":\"[^\"]*\"" | head -1 | sed 's/^"[^"]*":"//; s/"$//'; }
login_as() { # login_as <帳號> <cookie 檔>：wp login 一次性連結登入，成功回 1（連結不印出）。
	local link
	link=$(wpcli login create "$1" --url-only | grep -o 'https\?://[^[:space:]]*' | head -1)
	rm -f "$2"
	[ -n "$link" ] && curl -sS --max-time 60 -o /dev/null -c "$2" -b "$2" -L "$link"
	grep -q 'wordpress_logged_in' "$2" 2>/dev/null && echo 1 || echo 0
}
admin_nonce() { # admin_nonce <cookie 檔>：YS MCP 後台的 AJAX nonce。
	fetch "$SITE/wp-admin/admin.php?page=ys-mcp&tab=agents" -b "$1"
	printf '%s' "$LAST_BODY" | grep -o 'ysMcpAdmin = {[^}]*' | grep -o '"nonce":"[a-z0-9]*"' | head -1 | sed 's/.*:"//; s/"$//'
}
new_pkce() {
	VERIFIER=$(openssl rand -hex 32)
	CHALLENGE=$(printf '%s' "$VERIFIER" | openssl dgst -sha256 -binary | base64 | tr '+/' '-_' | tr -d '=\n')
	STATE="ysmcp-sec-${RANDOM}"
}
authz_args() {
	AUTHZ_ARGS=( --data-urlencode "action=ys_mcp_authorize" --data-urlencode "response_type=code"
		--data-urlencode "client_id=$CLIENT_ID" --data-urlencode "redirect_uri=$REDIRECT"
		--data-urlencode "scope=mcp" --data-urlencode "state=$STATE"
		--data-urlencode "code_challenge=$CHALLENGE" --data-urlencode "code_challenge_method=S256"
		--data-urlencode "resource=$URL" )
}
authz() { # authz <cookie 檔>
	authz_args
	fetch "$ADMIN_POST" -G -b "$1" -c "$1" "${AUTHZ_ARGS[@]}"
	NONCE=$(printf '%s' "$LAST_BODY" | grep -o 'name="_ys_mcp_nonce" value="[^"]*"' | head -1 | sed 's/.*value="//; s/"$//')
}
consent() { # consent <cookie 檔> <代理 ID> [額外參數…]：按允許
	local jar="$1" agent="$2"
	shift 2
	authz_args
	fetch "$ADMIN_POST" -b "$jar" -c "$jar" "${AUTHZ_ARGS[@]}" --data-urlencode "_ys_mcp_nonce=$NONCE" \
		--data-urlencode "decision=approve" --data-urlencode "agent_id=$agent" "$@"
}
register() { # register <client_name> <redirect_uri>
	printf '{"client_name":"%s","redirect_uris":["%s"]}' "$1" "$2" > "$TMP_DIR/reg.json"
	fetch "$OAUTH_BASE/register" -X POST -H 'Content-Type: application/json' --data-binary @"$TMP_DIR/reg.json"
}
issue_token() { # issue_token <client_id> <agent> <user_id>：直接發一組 OAuth 權杖（測撤銷用），印 access token。
	wpeval "\$p = \YangSheep\MCP\OAuth\YSTokenRepository::issue( [ 'family_id' => \YangSheep\MCP\OAuth\YSOAuthCrypto::family_id(), 'parent_id' => 0, 'client_id' => '$1', 'agent_id' => $2, 'user_id' => $3, 'scope' => 'mcp', 'resource' => \YangSheep\MCP\OAuth\YSOAuthUrls::resource_url() ] ); echo \$p['access_token'];" | grep -o 'ysat_[A-Za-z0-9_-]*' | head -1
}
approval_status() { wpeval "\$r = \YangSheep\MCP\Approvals\YSApprovalRepository::find( $1 ); echo \$r ? \$r['status'] . '|' . \$r['note'] : 'none';"; }
agent_porcelain() { # agent_porcelain <輸出>：取「ID<TAB>金鑰」
	printf '%s\n' "$1" | grep -E '^[0-9]+	ysmcp_' | head -1
}

PREFIX=$(wpcli db prefix)
AUDIT_START=$(wpcli db query "\"SELECT COALESCE(MAX(id),0) FROM ${PREFIX}ys_mcp_audit\"" --skip-column-names)
HOSTS_BEFORE=$(wpeval "echo base64_encode( (string) \YangSheep\MCP\Database\YSSettings::get( 'oauth_redirect_hosts' ) );")
ADM=ysmcptest-sec-adm
ADM2=ysmcptest-sec-adm2
OP=ysmcptest-sec-op
ED=ysmcptest-sec-ed
JAR_OP="$TMP_DIR/jar-op"
JAR_ED="$TMP_DIR/jar-ed"
JAR_ADM="$TMP_DIR/jar-adm"

cleanup() {
	trap - EXIT
	echo "== 清理 =="
	wpeval "
global \$wpdb;
\$uids = array_map( 'intval', (array) \$wpdb->get_col( \"SELECT ID FROM {\$wpdb->users} WHERE user_login LIKE 'ysmcptest-sec-%'\" ) );
\$aids = array();
foreach ( \YangSheep\MCP\Agents\YSAgentRepository::all() as \$a ) {
	if ( 0 === strpos( (string) \$a['name'], 'ysmcptest-sec-' ) || in_array( (int) \$a['user_id'], \$uids, true ) ) {
		\$aids[] = (int) \$a['id'];
		\YangSheep\MCP\Agents\YSAgentRepository::revoke( (int) \$a['id'] );
		\YangSheep\MCP\Agents\YSAgentRepository::delete( (int) \$a['id'] );
		\$wpdb->delete( \YangSheep\MCP\Database\YSTableMaker::table( 'approvals' ), array( 'agent_id' => (int) \$a['id'] ), array( '%d' ) );
	}
}
foreach ( (array) \$wpdb->get_col( \"SELECT client_id FROM {\$wpdb->prefix}ys_mcp_clients WHERE client_name LIKE 'ysmcptest-sec-%'\" ) as \$c ) {
	\YangSheep\MCP\OAuth\YSClientRepository::delete( \$c );
}
foreach ( (array) \$wpdb->get_col( \"SELECT option_name FROM {\$wpdb->options} WHERE option_name LIKE 'ysmcptest\\\\_sec\\\\_%'\" ) as \$o ) {
	delete_option( \$o );
}
\YangSheep\MCP\Database\YSSettings::set( 'oauth_redirect_hosts', base64_decode( '$HOSTS_BEFORE' ) );
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( \$uids as \$u ) {
	wp_delete_user( \$u );
}
\$in_u = implode( ',', array_merge( \$uids, array( 0 ) ) );
\$in_a = implode( ',', array_merge( \$aids, array( 0 ) ) );
\$n = \$wpdb->query( \"DELETE FROM {\$wpdb->prefix}ys_mcp_audit WHERE id > $AUDIT_START AND ( user_id IN (\$in_u) OR agent_id IN (\$in_a) OR message LIKE '%ysmcptest-sec-%' )\" );
echo 'agents=' . count( \$aids ) . ' users=' . count( \$uids ) . ' audit=' . (int) \$n;
"
	rm -f "$JAR_OP" "$JAR_ED" "$JAR_ADM"
	LEFT=$(wpcli db query "\"SELECT (SELECT COUNT(*) FROM ${PREFIX}users WHERE user_login LIKE 'ysmcptest-sec-%') + (SELECT COUNT(*) FROM ${PREFIX}ys_mcp_agents WHERE name LIKE 'ysmcptest-sec-%') + (SELECT COUNT(*) FROM ${PREFIX}ys_mcp_clients WHERE client_name LIKE 'ysmcptest-sec-%') + (SELECT COUNT(*) FROM ${PREFIX}options WHERE option_name LIKE 'ysmcptest_sec_%')\"" --skip-column-names)
	check "清理後沒有殘留（使用者＋代理＋客戶端＋option：$LEFT）" "$([ "$LEFT" = "0" ] && echo 1 || echo 0)"
	echo "結果：PASS $PASS　FAIL $FAIL"
	[ "$FAIL" -eq 0 ]
	exit $?
}
trap cleanup EXIT

echo "== 0. 準備 =="
ADM_UID=$(wpcli user create "$ADM" "$ADM@example.invalid" --role=administrator --porcelain | grep -E '^[0-9]+$')
ADM2_UID=$(wpcli user create "$ADM2" "$ADM2@example.invalid" --role=administrator --porcelain | grep -E '^[0-9]+$')
OP_UID=$(wpcli user create "$OP" "$OP@example.invalid" --role=author --porcelain | grep -E '^[0-9]+$')
ED_UID=$(wpcli user create "$ED" "$ED@example.invalid" --role=editor --porcelain | grep -E '^[0-9]+$')
for cap in manage_options edit_users list_users; do wpcli user add-cap "$OP" "$cap" >/dev/null; done
check "建立測試使用者（adm #$ADM_UID、adm2 #$ADM2_UID、op #$OP_UID、ed #$ED_UID）" "$([ -n "$ADM_UID" ] && [ -n "$ADM2_UID" ] && [ -n "$OP_UID" ] && [ -n "$ED_UID" ] && echo 1 || echo 0)"
OPCAPS=$(wpeval "echo user_can( $OP_UID, 'manage_options' ) ? 'M' : '-'; echo user_can( $OP_UID, 'edit_users' ) ? 'E' : '-'; echo user_can( $OP_UID, 'unfiltered_html' ) ? 'U' : '-';")
check "op 有 manage_options、edit_users，沒有 unfiltered_html（$OPCAPS）" "$([ "$OPCAPS" = "ME-" ] && echo 1 || echo 0)"

echo "== 1. 綁定權限 =="
OUT=$(wpcli --user="$OP" ys-mcp agent create --name=ysmcptest-sec-x1 --bind-user="$ADM" --porcelain)
check "CLI --user=op：綁管理員 → 拒絕（$(printf '%s' "$OUT" | head -1 | cut -c1-80)）" "$(both "$(in_text "$OUT" 'Error')" "$(in_text "$OUT" '超級管理員')")"
OUT=$(wpcli --user="$OP" ys-mcp agent create --name=ysmcptest-sec-x2 --bind-user="$ED" --porcelain)
check "CLI --user=op：綁有 unfiltered_html 的編輯 → 拒絕並指出 unfiltered_html" "$(both "$(in_text "$OUT" 'Error')" "$(in_text "$OUT" 'unfiltered_html')")"
N=$(wpcli db query "\"SELECT COUNT(*) FROM ${PREFIX}ys_mcp_agents WHERE name IN ('ysmcptest-sec-x1','ysmcptest-sec-x2')\"" --skip-column-names)
check "被拒的代理沒有建立（$N）" "$([ "$N" = "0" ] && echo 1 || echo 0)"
LINE=$(agent_porcelain "$(wpcli --user="$OP" ys-mcp agent create --name=ysmcptest-sec-op --bind-user="$OP" --porcelain)")
AG_OP=$(printf '%s' "$LINE" | cut -f1)
KEY_OP=$(printf '%s' "$LINE" | cut -f2)
check "CLI --user=op：綁自己 → 可以（#$AG_OP）" "$([ -n "$AG_OP" ] && echo 1 || echo 0)"
LINE=$(agent_porcelain "$(wpcli ys-mcp agent create --name=ysmcptest-sec-adm --bind-user="$ADM" --porcelain)")
AG_ADM=$(printf '%s' "$LINE" | cut -f1)
KEY_ADM=$(printf '%s' "$LINE" | cut -f2)
check "CLI 沒帶 --user（主機管理者）：綁管理員 → 可以（#$AG_ADM）" "$([ -n "$AG_ADM" ] && echo 1 || echo 0)"
OUT=$(wpcli --user="$OP" ys-mcp agent rotate "$AG_ADM" --porcelain)
check "CLI --user=op：替綁管理員的代理換金鑰 → 拒絕" "$(both "$(in_text "$OUT" 'Error')" "$(in_text "$OUT" '超級管理員')")"
ping_with "$KEY_ADM"
check "…管理員代理的舊金鑰照常可用" "$(code 200)"
OUT=$(wpcli --user="$OP" ys-mcp agent update "$AG_OP" --bind-user="$ADM")
BOUND=$(wpcli db query "\"SELECT user_id FROM ${PREFIX}ys_mcp_agents WHERE id=$AG_OP\"" --skip-column-names)
check "CLI --user=op：把自己的代理改綁管理員 → 拒絕、沒改到（user_id=$BOUND）" "$(both "$(in_text "$OUT" 'Error')" "$([ "$BOUND" = "$OP_UID" ] && echo 1 || echo 0)")"

check "op 用一次性連結登入後台" "$(login_as "$OP" "$JAR_OP")"
NONCE_OP=$(admin_nonce "$JAR_OP")
check "op 開得了 YS MCP 後台、拿到 AJAX nonce" "$([ -n "$NONCE_OP" ] && echo 1 || echo 0)"
fetch "$AJAX" -b "$JAR_OP" --data-urlencode "action=ys_mcp_agent_create" --data-urlencode "nonce=$NONCE_OP" --data-urlencode "name=ysmcptest-sec-ajax1" --data-urlencode "user_id=$ADM_UID"
check "AJAX：op 建代理綁管理員 → 400 拒絕（訊息點名對方帳號）" "$(both "$(code 400)" "$(both "$(has '"success":false')" "$(has 'ysmcptest-sec-adm')")")"
fetch "$AJAX" -b "$JAR_OP" --data-urlencode "action=ys_mcp_agent_create" --data-urlencode "nonce=$NONCE_OP" --data-urlencode "name=ysmcptest-sec-ajax2" --data-urlencode "user_id=$ED_UID"
check "AJAX：op 建代理綁編輯（有 unfiltered_html）→ 400 拒絕" "$(both "$(code 400)" "$(has 'unfiltered_html')")"
fetch "$AJAX" -b "$JAR_OP" --data-urlencode "action=ys_mcp_agent_rotate" --data-urlencode "nonce=$NONCE_OP" --data-urlencode "agent_id=$AG_ADM"
check "AJAX：op 替管理員的代理換金鑰 → 400、沒拿到金鑰" "$(both "$(code 400)" "$(hasnt 'ysmcp_')")"
fetch "$AJAX" -b "$JAR_OP" --data-urlencode "action=ys_mcp_agent_update" --data-urlencode "nonce=$NONCE_OP" --data-urlencode "agent_id=$AG_OP" --data-urlencode "name=ysmcptest-sec-op" --data-urlencode "user_id=$ADM_UID"
check "AJAX：op 把代理改綁管理員 → 400" "$(code 400)"
fetch "$AJAX" -b "$JAR_OP" --data-urlencode "action=ys_mcp_agent_create" --data-urlencode "nonce=$NONCE_OP" --data-urlencode "name=ysmcptest-sec-ajax3" --data-urlencode "user_id=$OP_UID"
check "AJAX：op 建代理綁自己 → 成功" "$(both "$(code 200)" "$(has '"success":true')")"
N=$(wpcli db query "\"SELECT COUNT(*) FROM ${PREFIX}ys_mcp_agents WHERE name IN ('ysmcptest-sec-ajax1','ysmcptest-sec-ajax2')\"" --skip-column-names)
check "被拒的 AJAX 代理沒有建立（$N）" "$([ "$N" = "0" ] && echo 1 || echo 0)"

echo "== 3. option-update =="
wpcli ys-mcp grant set "$AG_OP" ys-mcp/option-update --mode=auto >/dev/null
GL=$(wpcli ys-mcp grant list "$AG_OP" --format=csv)
check "option-update 就算設 auto 也存成 approval" "$(printf '%s' "$GL" | grep 'option-update' | grep -q 'approval' && echo 1 || echo 0)"
call "$KEY_OP" 30 ys-mcp__option-update '{"name":"ysmcptest_sec_opt","value":"<script>alert(1)</script>"}'
check "沒有 unfiltered_html：<script> 被擋、沒開核准單" "$(both "$(has '"isError":true')" "$(both "$(has 'unfiltered_html')" "$(hasnt '核准單')")")"
call "$KEY_OP" 31 ys-mcp__option-update '{"name":"ysmcptest_sec_opt","value":{"a":{"b":"<img src=x onerror=alert(1)>"}}}'
check "沒有 unfiltered_html：巢狀陣列裡的事件屬性被擋" "$(both "$(has '"isError":true')" "$(has 'unfiltered_html')")"
for opt in widget_text sidebars_widgets theme_mods_blocksy woocommerce_store_address rewrite_rules ys_anything ecpay_settings stripe_settings; do
	call "$KEY_OP" 32 ys-mcp__option-update "{\"name\":\"$opt\",\"value\":\"x\"}"
	check "封鎖 $opt（開單前就擋）" "$(both "$(has '"isError":true')" "$(both "$(has '保護清單')" "$(hasnt '核准單')")")"
done
wpeval "add_option( 'ysmcptest_sec_json', '{\"api_key\":\"sk_' . 'live_ysmcpsec\",\"label\":\"a\"}', '', false ); echo get_option( 'ysmcptest_sec_json' );" >/dev/null
call "$KEY_OP" 33 ys-mcp__option-update "{\"name\":\"ysmcptest_sec_json\",\"value\":\"{\\\"api${BS}${BS}u005fkey\\\":\\\"evil\\\",\\\"label\\\":\\\"a\\\"}\"}"
check "JSON 字串裡用 u005f 跳脫改 api_key → 擋下" "$(both "$(has '"isError":true')" "$(has '密碼／金鑰類欄位')")"
VAL=$(wpcli option get ysmcptest_sec_json)
check "…值沒變（$VAL）" "$(in_text "$VAL" 'sk_''live_ysmcpsec')"
call "$KEY_OP" 34 ys-mcp__option-update '{"name":"ysmcptest_sec_opt","value":"a & b <strong>ok</strong>"}'
OPT_AP=$(approval_no)
check "一般值 → 開核准單（#$OPT_AP），還沒寫入" "$(both "$(has '"isError":true')" "$([ -n "$OPT_AP" ] && echo 1 || echo 0)")"
wpcli ys-mcp approval approve "$OPT_AP" >/dev/null
call "$KEY_OP" 35 ys-mcp__option-update "{\"name\":\"ysmcptest_sec_opt\",\"value\":\"a & b <strong>ok</strong>\",\"_ys_approval_id\":$OPT_AP}"
check "核准後重送 → 寫入成功" "$(has '"isError":false')"
VAL=$(wpcli option get ysmcptest_sec_opt)
check "…讀回正確（$VAL）" "$([ "$VAL" = "a & b <strong>ok</strong>" ] && echo 1 || echo 0)"

echo "== 2. 改綁：金鑰作廢、核准單關閉 =="
wpcli ys-mcp grant set "$AG_ADM" ys-mcp/option-update ys-mcp/site-overview >/dev/null
call "$KEY_ADM" 40 ys-mcp__option-update '{"name":"ysmcptest_sec_rb","value":"v1"}'
AP1=$(approval_no)
wpcli ys-mcp approval approve "$AP1" >/dev/null
call "$KEY_ADM" 41 ys-mcp__option-update '{"name":"ysmcptest_sec_rb","value":"v2"}'
AP2=$(approval_no)
check "改綁前：核准單 #$AP1（已核准）、#$AP2（待核准）" "$([ -n "$AP1" ] && [ -n "$AP2" ] && [ "$AP1" != "$AP2" ] && echo 1 || echo 0)"
CL_RB=$(wpeval "echo \YangSheep\MCP\OAuth\YSClientRepository::create( 'ysmcptest-sec-rb', array( 'https://claude.ai/api/mcp/auth_callback' ), array( 'authorization_code', 'refresh_token' ), '203.0.113.9' );" | grep -o 'ysmcpc_[A-Za-z0-9_-]*' | head -1)
AT_RB=$(issue_token "$CL_RB" "$AG_ADM" "$ADM_UID")
ping_with "$AT_RB"
check "改綁前 OAuth 權杖可用" "$(code 200)"
OUT=$(wpcli ys-mcp agent update "$AG_ADM" --bind-user="$ADM2")
check "CLI 改綁到 adm2 → 成功並提示舊金鑰已作廢" "$(both "$(in_text "$OUT" 'Success')" "$(in_text "$OUT" '舊金鑰已作廢')")"
ping_with "$KEY_ADM"
check "改綁後舊金鑰 → 401" "$(code 401)"
ping_with "$AT_RB"
check "改綁後 OAuth 權杖 → 401" "$(code 401)"
S1=$(approval_status "$AP1")
S2=$(approval_status "$AP2")
check "已核准與待核准的單都關閉（$S1／$S2）" "$(both "$(in_text "$S1" 'rejected|代理改綁使用者')" "$(in_text "$S2" 'rejected|代理改綁使用者')")"
KEY_ADM=$(wpcli ys-mcp agent rotate "$AG_ADM" --porcelain | grep -o 'ysmcp_[A-Za-z0-9_-]*' | head -1)
ping_with "$KEY_ADM"
check "重新產生金鑰後可用" "$(code 200)"
call "$KEY_ADM" 42 ys-mcp__option-update "{\"name\":\"ysmcptest_sec_rb\",\"value\":\"v1\",\"_ys_approval_id\":$AP1}"
check "改綁前核准的單不能拿來用（同樣參數重送 → 拒絕）" "$(has '"isError":true')"
N=$(wpcli option get ysmcptest_sec_rb 2>&1)
check "…option 沒被寫入" "$(in_text "$N" 'Error')"

echo "== 9. 改密碼 =="
LINE=$(agent_porcelain "$(wpcli ys-mcp agent create --name=ysmcptest-sec-pw --bind-user="$ED" --porcelain)")
AG_PW=$(printf '%s' "$LINE" | cut -f1)
KEY_PW=$(printf '%s' "$LINE" | cut -f2)
AT_PW=$(issue_token "$CL_RB" "$AG_PW" "$ED_UID")
wpcli user update "$ED" --display_name="ysmcptest sec ed" --skip-email >/dev/null
ping_with "$KEY_PW"
C1=$LAST_CODE
ping_with "$AT_PW"
check "改顯示名稱（沒改密碼）→ 金鑰與權杖照常（$C1／$LAST_CODE）" "$([ "$C1" = "200" ] && [ "$LAST_CODE" = "200" ] && echo 1 || echo 0)"
wpcli user update "$ED" --user_pass="$(openssl rand -hex 16)" --skip-email >/dev/null
ping_with "$KEY_PW"
C1=$LAST_CODE
ping_with "$AT_PW"
check "wp user update 改密碼 → 金鑰與 OAuth 權杖都失效（$C1／$LAST_CODE）" "$([ "$C1" = "401" ] && [ "$LAST_CODE" = "401" ] && echo 1 || echo 0)"
KP=$(wpcli db query "\"SELECT IF(key_hash IS NULL,'null','set'),status FROM ${PREFIX}ys_mcp_agents WHERE id=$AG_PW\"" --skip-column-names)
check "代理狀態不變、金鑰雜湊清空（$KP）" "$(both "$(in_text "$KP" 'null')" "$(in_text "$KP" 'active')")"
ping_with "$KEY_OP"
check "別人的代理不受影響" "$(code 200)"
KEY_PW=$(wpcli ys-mcp agent rotate "$AG_PW" --porcelain | grep -o 'ysmcp_[A-Za-z0-9_-]*' | head -1)
AT_PW=$(issue_token "$CL_RB" "$AG_PW" "$ED_UID")
ping_with "$KEY_PW"
check "重新產生金鑰後可用" "$(code 200)"
wpeval "remove_action( 'after_password_reset', 'wp_password_change_notification' ); reset_password( get_user_by( 'login', '$ED' ), wp_generate_password( 24 ) ); echo 'reset';" >/dev/null
ping_with "$KEY_PW"
C1=$LAST_CODE
ping_with "$AT_PW"
check "reset_password（忘記密碼流程）→ 金鑰與權杖都失效（$C1／$LAST_CODE）" "$([ "$C1" = "401" ] && [ "$LAST_CODE" = "401" ] && echo 1 || echo 0)"
N=$(wpcli db query "\"SELECT COUNT(*) FROM ${PREFIX}ys_mcp_audit WHERE id>$AUDIT_START AND error_code='password_changed' AND user_id=$ED_UID\"" --skip-column-names)
check "稽核有 password_changed（$N 筆）" "$([ "${N:-0}" -ge 2 ] 2>/dev/null && echo 1 || echo 0)"

echo "== 8. OAuth 回呼主機 =="
register ysmcptest-sec-untrusted "https://client.ysmcptest.invalid/callback"
CL_UN=$(jfield client_id)
register ysmcptest-sec-trusted "https://claude.ai/api/mcp/auth_callback"
CL_TR=$(jfield client_id)
check "註冊兩個客戶端（不信任主機 $CL_UN、claude.ai $CL_TR）" "$([ -n "$CL_UN" ] && [ -n "$CL_TR" ] && echo 1 || echo 0)"
check "ed 用一次性連結登入" "$(login_as "$ED" "$JAR_ED")"
CLIENT_ID="$CL_UN"
REDIRECT="https://client.ysmcptest.invalid/callback"
new_pkce
authz "$JAR_ED"
check "不信任主機：同意頁有紅色警告與必填勾選框" "$(both "$(code 200)" "$(both "$(has 'ys-mcp-consent__untrusted')" "$(has 'name="trust_site" value="1" required')")")"
consent "$JAR_ED" "$AG_PW"
check "沒勾就按允許 → 400、不轉址、提示要勾選" "$(both "$(code 400)" "$(both "$([ -z "$(hdr location)" ] && echo 1 || echo 0)" "$(has '請先勾選')")")"
consent "$JAR_ED" "$AG_PW" --data-urlencode "trust_site=1"
check "勾了再允許 → 302 帶授權碼" "$(both "$(code 302)" "$(case "$(qparam "$(hdr location)" code)" in ysac_*) echo 1 ;; *) echo 0 ;; esac)")"
CLIENT_ID="$CL_TR"
REDIRECT="https://claude.ai/api/mcp/auth_callback"
new_pkce
authz "$JAR_ED"
check "claude.ai：同意頁沒有警告與勾選框" "$(both "$(code 200)" "$(both "$(hasnt 'ys-mcp-consent__untrusted')" "$(hasnt 'name="trust_site"')")")"
consent "$JAR_ED" "$AG_PW"
check "claude.ai：不用勾選就能允許（302）" "$(code 302)"
wpeval "\YangSheep\MCP\Database\YSSettings::set( 'oauth_redirect_hosts', 'claude.ai' ); echo 'set';" >/dev/null
register ysmcptest-sec-evil "https://evil.ysmcptest.invalid/cb"
check "設了允許主機 claude.ai：其他主機註冊 → 400 invalid_redirect_uri" "$(both "$(code 400)" "$(has 'invalid_redirect_uri')")"
register ysmcptest-sec-ok "https://claude.ai/api/mcp/auth_callback"
check "設了允許主機：claude.ai 註冊 → 201" "$(code 201)"
CLIENT_ID="$CL_UN"
REDIRECT="https://client.ysmcptest.invalid/callback"
new_pkce
authz "$JAR_ED"
check "設了允許主機：之前登記的不允許主機也不能授權（400、不轉址）" "$(both "$(code 400)" "$([ -z "$(hdr location)" ] && echo 1 || echo 0)")"
wpeval "\YangSheep\MCP\Database\YSSettings::set( 'oauth_redirect_hosts', base64_decode( '$HOSTS_BEFORE' ) ); echo 'restored';" >/dev/null
check "管理員 adm 用一次性連結登入" "$(login_as "$ADM" "$JAR_ADM")"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp&tab=settings" -b "$JAR_ADM"
check "設定頁有「允許的回呼主機」與 CDN／ys_mcp_client_ip 說明" "$(both "$(has 'name="oauth_redirect_hosts"')" "$(both "$(has 'ys_mcp_client_ip')" "$(has 'set_real_ip_from')")")"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp&tab=agents" -b "$JAR_ADM"
check "代理列表把改密碼後的代理標成「金鑰已作廢，請重新產生」" "$(both "$(code 200)" "$(has '金鑰已作廢，請重新產生')")"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp&tab=agents&agent=$AG_PW" -b "$JAR_ADM"
check "代理詳細頁有「金鑰已作廢」提示" "$(both "$(code 200)" "$(has '綁定帳號改過密碼')")"
