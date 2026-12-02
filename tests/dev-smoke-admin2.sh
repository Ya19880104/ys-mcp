#!/bin/bash
# YS MCP：後台改版（admin-v2，0.2.0-beta.2）DEV 端到端實測（本機 curl 打 DEV；建資料、讀回經 ssh 跑 wp-cli）
#
#   URL=https://<DEV 站>/wp-json/ys-mcp/v1/mcp SSH_HOST=<ssh 主機別名> WP_PATH=<站台根目錄> bash tests/dev-smoke-admin2.sh
#
# 涵蓋：1 選單看得到／看不到、沒權限開網址 403、選單位置在 YS 工具箱之後；2 存取政策允許立即生效、ys_mcp_connect 不寫進角色資料；
#       3 一般使用者只能綁自己、動不了別人的代理、不能叫系統設定的 AJAX；4 權限上限擋工具（tools/list 看不到、tools/call 拒絕、稽核 policy_tool_denied）；
#       5 拿掉政策立即生效（代理保留、稽核 policy_user_denied、個人頁 403）；6 核准規則（只有管理員能核准 → 本人不能核准、破壞性工具鎖要核准）；
#       7 快速建立最高權限（要確認、no-store、授權全部工具）；8 專用帳號精靈（角色只有 read、沒有禁止的能力、不能登入、刪除要確認）；
#       9 OAuth 同意頁照政策；10 各分頁沒有 PHP 錯誤；11 關掉快速建立後分頁消失、AJAX 拒絕。
# 自己建立、自己清理（結束時 trap）：使用者 ysmcpadm-sm- 開頭；名稱 ysmcpadm-sm- 開頭的代理（連同授權、核准單、稽核列）；
# 客戶端名稱 ysmcpadm-sm- 開頭；設定表 access_policy、approval_rules、quick_create_enabled、policy_version 先備份、結束時還原。
# 核准單一律不重送，不執行任何寫入。需要 DEV 裝了 wp-cli-login-server（wp login）。每項印 PASS／FAIL，有 FAIL 就以 1 結束。

set -u
: "${URL:?請先設定這個環境變數（用法見檔頭）}" "${SSH_HOST:?請先設定這個環境變數（用法見檔頭）}" "${WP_PATH:?請先設定這個環境變數（用法見檔頭）}"

PASS=0
FAIL=0
LAST_CODE=''
LAST_BODY=''
LAST_HEADERS=''
TMP_DIR="${TMP_DIR:-$(mktemp -d)}"
SITE="${URL%%/wp-json/*}"
AJAX="$SITE/wp-admin/admin-ajax.php"
ADMIN_POST="$SITE/wp-admin/admin-post.php"
OAUTH_BASE="$SITE/wp-json/ys-mcp/v1/oauth"
REDIRECT='https://client.ysmcpadm.invalid/callback'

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
# wp_send_json 的中文是 \uXXXX；比對不到時只把 \uXXXX 解開再比一次（其他反斜線先加倍，避免 %b 吃掉 \c 之類）。
body_decoded() {
	local LC_ALL=C.UTF-8
	printf '%b' "$(printf '%s' "$LAST_BODY" | sed 's/\\\([^u]\)/\\\\\1/g')"
}
has() {
	case "$LAST_BODY" in *"$1"*) echo 1; return ;; esac
	case "$LAST_BODY" in *'\u'*) case "$(body_decoded)" in *"$1"*) echo 1; return ;; esac ;; esac
	echo 0
}
hasnt() { [ "$(has "$1")" = 1 ] && echo 0 || echo 1; }
both() { [ "$1" = "1" ] && [ "$2" = "1" ] && echo 1 || echo 0; }
code() { [ "$LAST_CODE" = "$1" ] && echo 1 || echo 0; }
in_text() { case "$1" in *"$2"*) echo 1 ;; *) echo 0 ;; esac; }
eq() { [ "$1" = "$2" ] && echo 1 || echo 0; }
rpc() {
	local key="$1" body="$2"
	printf '%s' "$body" > "$TMP_DIR/request.json"
	LAST_CODE=$(curl -sS --max-time 60 -o "$TMP_DIR/body" -w '%{http_code}' \
		-X POST "$URL" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
		-H 'MCP-Protocol-Version: 2025-11-25' -H "Authorization: Bearer $key" --data-binary @"$TMP_DIR/request.json")
	LAST_BODY=$(cat "$TMP_DIR/body")
}
call() { rpc "$1" "{\"jsonrpc\":\"2.0\",\"id\":$2,\"method\":\"tools/call\",\"params\":{\"name\":\"$3\",\"arguments\":$4}}"; }
tools() { rpc "$1" '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'; }
tool_count() { printf '%s' "$LAST_BODY" | grep -o '"name":"[a-z0-9_-]*__[a-z0-9-]*"' | wc -l | tr -d ' '; }
approval_no() { printf '%s' "$LAST_BODY" | grep -o '核准單 #[0-9]*' | grep -o '[0-9]*' | head -1; }
jstr() { printf '%s' "$LAST_BODY" | grep -o "\"$1\":\"[^\"]*\"" | head -1 | sed "s/^\"$1\":\"//; s/\"$//"; }
jnum() { printf '%s' "$LAST_BODY" | grep -o "\"$1\":[0-9]*" | head -1 | sed "s/^\"$1\"://"; }
fetch() {
	local u="$1"
	shift
	LAST_CODE=$(curl -sS --max-time 60 -o "$TMP_DIR/body" -D "$TMP_DIR/headers" -w '%{http_code}' "$@" "$u")
	LAST_BODY=$(cat "$TMP_DIR/body")
	LAST_HEADERS=$(tr -d '\r' < "$TMP_DIR/headers")
}
hdr() { printf '%s\n' "$LAST_HEADERS" | grep -i "^$1:" | tail -1 | sed 's/^[^:]*:[[:space:]]*//'; }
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
page_nonce() { printf '%s' "$LAST_BODY" | grep -o 'ysMcpAdmin = {[^}]*' | grep -o '"nonce":"[a-z0-9]*"' | head -1 | sed 's/.*:"//; s/"$//'; }
sql() { wpcli db query "\"$1\"" --skip-column-names; }
audit_has() { # audit_has <代理 ID> <error_code>
	sql "SELECT COUNT(*) FROM ${PREFIX}ys_mcp_audit WHERE id>$AUDIT_START AND agent_id=$1 AND error_code='$2'"
}
# 頁面沒有 PHP 錯誤（WP_DEBUG_DISPLAY 開著時錯誤會印在頁面上）。
clean_page() { both "$(hasnt 'Fatal error')" "$(both "$(hasnt '<b>Warning</b>')" "$(both "$(hasnt '<b>Notice</b>')" "$(hasnt '<b>Deprecated</b>')")")"; }

PREFIX=$(wpcli db prefix)
AUDIT_START=$(sql "SELECT COALESCE(MAX(id),0) FROM ${PREFIX}ys_mcp_audit")
JAR_ADM="$TMP_DIR/jar-adm"
JAR_ED="$TMP_DIR/jar-ed"
JAR_CO="$TMP_DIR/jar-co"

# 設定表四列先備份（base64 的 JSON；原本沒有的列記 null）。
BACKUP=$(wpeval "
global \$wpdb;
\$t = \YangSheep\MCP\Database\YSTableMaker::table( 'settings' );
\$out = array();
foreach ( array( 'access_policy', 'approval_rules', 'quick_create_enabled', 'policy_version' ) as \$k ) {
	\$out[ \$k ] = \$wpdb->get_var( \$wpdb->prepare( \"SELECT setting_value FROM {\$t} WHERE setting_key = %s\", \$k ) );
}
echo 'BACKUP=' . base64_encode( wp_json_encode( \$out ) );" | grep '^BACKUP=' | sed 's/^BACKUP=//')
[ -n "$BACKUP" ] || { echo "設定備份失敗，停止"; exit 1; }

cleanup() {
	trap - EXIT
	echo "== 清理 =="
	wpeval "
global \$wpdb;
require_once ABSPATH . 'wp-admin/includes/user.php';
\$uids = array();
foreach ( (array) \$wpdb->get_results( \"SELECT ID, user_login FROM {\$wpdb->users} WHERE user_login LIKE 'ysmcpadm-sm-%'\" ) as \$u ) {
	if ( 0 === strpos( (string) \$u->user_login, 'ysmcpadm-sm-' ) ) { \$uids[] = (int) \$u->ID; }
}
\$aids = array();
foreach ( \YangSheep\MCP\Agents\YSAgentRepository::all() as \$a ) {
	if ( 0 === strpos( (string) \$a['name'], 'ysmcpadm-sm-' ) || in_array( (int) \$a['user_id'], \$uids, true ) ) { \$aids[] = (int) \$a['id']; }
}
foreach ( \$aids as \$id ) {
	\YangSheep\MCP\Agents\YSAgentRepository::revoke( \$id );
	\YangSheep\MCP\Agents\YSAgentRepository::delete( \$id );
	\$wpdb->delete( \YangSheep\MCP\Database\YSTableMaker::table( 'approvals' ), array( 'agent_id' => \$id ) );
	\$wpdb->delete( \YangSheep\MCP\Database\YSTableMaker::table( 'grants' ), array( 'agent_id' => \$id ) );
	\$wpdb->query( \$wpdb->prepare( 'DELETE FROM ' . \YangSheep\MCP\Database\YSTableMaker::table( 'audit' ) . ' WHERE id > %d AND agent_id = %d', $AUDIT_START, \$id ) );
}
foreach ( \$uids as \$uid ) {
	\$wpdb->query( \$wpdb->prepare( 'DELETE FROM ' . \YangSheep\MCP\Database\YSTableMaker::table( 'audit' ) . ' WHERE id > %d AND user_id = %d', $AUDIT_START, \$uid ) );
	wp_delete_user( \$uid );
}
foreach ( (array) \$wpdb->get_col( \"SELECT client_id FROM {\$wpdb->prefix}ys_mcp_clients WHERE client_name LIKE 'ysmcpadm-sm-%'\" ) as \$c ) { \YangSheep\MCP\OAuth\YSClientRepository::delete( \$c ); }
if ( get_role( 'ys_mcp_assistant' ) && 0 === count( get_users( array( 'role' => 'ys_mcp_assistant', 'fields' => 'ID', 'number' => 1 ) ) ) ) { remove_role( 'ys_mcp_assistant' ); }
\$t = \YangSheep\MCP\Database\YSTableMaker::table( 'settings' );
foreach ( (array) json_decode( base64_decode( '$BACKUP' ), true ) as \$k => \$v ) {
	\$wpdb->delete( \$t, array( 'setting_key' => \$k ) );
	if ( null !== \$v ) { \$wpdb->insert( \$t, array( 'setting_key' => \$k, 'setting_value' => \$v ) ); }
}
\YangSheep\MCP\Policy\YSAccessPolicy::flush();
echo 'cleaned: agents ' . count( \$aids ) . ', users ' . count( \$uids );"
	rm -f "$JAR_ADM" "$JAR_ED" "$JAR_CO"
	echo "總計：PASS $PASS  FAIL $FAIL"
	[ "$FAIL" -eq 0 ] || exit 1
}
trap cleanup EXIT

ADM_UID=$(wpcli user create ysmcpadm-sm-adm ysmcpadm-sm-adm@example.invalid --role=administrator --porcelain | grep -E '^[0-9]+$')
ED_UID=$(wpcli user create ysmcpadm-sm-ed ysmcpadm-sm-ed@example.invalid --role=editor --porcelain | grep -E '^[0-9]+$')
CO_UID=$(wpcli user create ysmcpadm-sm-co ysmcpadm-sm-co@example.invalid --role=contributor --porcelain | grep -E '^[0-9]+$')
echo "測試帳號：adm #$ADM_UID ed #$ED_UID co #$CO_UID"
# 已知的起點：只有管理員、上限全部；核准規則預設。
wpeval "\YangSheep\MCP\Policy\YSAccessPolicy::save( array( 'roles' => array( 'administrator' => array( 'presets' => array( 'all' ), 'tools' => array() ) ), 'users' => array() ) ); \YangSheep\MCP\Policy\YSApprovalRules::save( array( 'administrator' => 'self' ) ); \YangSheep\MCP\Database\YSSettings::set( 'quick_create_enabled', 1 ); echo 'baseline';" >/dev/null

echo "== 1. 選單與 403 =="
check "管理員用一次性連結登入" "$(login_as ysmcpadm-sm-adm "$JAR_ADM")"
check "編輯用一次性連結登入" "$(login_as ysmcpadm-sm-ed "$JAR_ED")"
check "投稿者用一次性連結登入" "$(login_as ysmcpadm-sm-co "$JAR_CO")"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp" -b "$JAR_ADM"
ADM_NONCE=$(page_nonce)
check "管理員：MCP 系統設定 200、標題與分頁" "$(both "$(code 200)" "$(both "$(has 'MCP 系統設定')" "$(both "$(has '存取政策')" "$(has '核准規則')")")")"
check "管理員：左側有「連線 AI 助理」選單" "$(has 'toplevel_page_ys-mcp-connect')"
POS_TB=$(printf '%s' "$LAST_BODY" | grep -bo 'toplevel_page_ys-toolbox' | head -1 | cut -d: -f1)
POS_CN=$(printf '%s' "$LAST_BODY" | grep -bo 'toplevel_page_ys-mcp-connect' | head -1 | cut -d: -f1)
POS_AP=$(printf '%s' "$LAST_BODY" | grep -bo 'id="menu-appearance"' | head -1 | cut -d: -f1)
check "選單位置：連線 AI 助理在 YS 工具箱之後（$POS_TB／$POS_CN）" "$( [ -n "$POS_TB" ] && [ -n "$POS_CN" ] && [ "$POS_TB" -lt "$POS_CN" ] && echo 1 || echo 0)"
# YS MENU（YAM）會照它的設定重排選單（沒設定到的項目排到最後），這時外觀的位置不是本外掛決定的，只比上面那條。
if [ "$(has 'ys-am-section-label')" = 1 ]; then
	echo "      （YS MENU 重排選單中，略過「在外觀之前」的比較）"
else
	check "選單位置：連線 AI 助理在外觀之前（$POS_CN／$POS_AP）" "$( [ -n "$POS_CN" ] && [ -n "$POS_AP" ] && [ "$POS_CN" -lt "$POS_AP" ] && echo 1 || echo 0)"
fi
fetch "$SITE/wp-admin/index.php" -b "$JAR_ED"
check "編輯（不在政策）：沒有「連線 AI 助理」選單" "$(both "$(code 200)" "$(hasnt 'toplevel_page_ys-mcp-connect')")"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp-connect" -b "$JAR_ED"
check "編輯（不在政策）：直接開個人頁網址 → 403" "$(code 403)"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp" -b "$JAR_ED"
check "編輯：開系統設定網址 → 403" "$(code 403)"

echo "== 2. 存取政策允許立即生效 =="
ajax "$JAR_ADM" "$ADM_NONCE" ys_mcp_policy_allowed_save --data-urlencode "roles[]=administrator" --data-urlencode "users[]=$ED_UID"
check "管理員 AJAX：加入指定使用者 ed → 成功" "$(has '"success":true')"
POL=$(wpeval "\$p = \YangSheep\MCP\Policy\YSAccessPolicy::policy(); echo wp_json_encode( \$p['users'][ $ED_UID ] ?? null );")
check "ed 的上限預設＝唯讀（$POL）" "$(in_text "$POL" '"presets":["read"]')"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp-connect" -b "$JAR_ED"
ED_NONCE=$(page_nonce)
check "編輯：個人頁 200、有「我的連線」與連線說明分頁" "$(both "$(code 200)" "$(both "$(has '我的連線')" "$(has '連線說明')")")"
check "編輯：左側出現「連線 AI 助理」" "$(has 'toplevel_page_ys-mcp-connect')"
CAPS=$(wpcli user meta get "$ED_UID" "${PREFIX}capabilities" --format=json)
ROLECAPS=$(wpcli cap list editor --format=csv)
check "ys_mcp_connect 沒有寫進使用者或角色資料" "$( [ "$(in_text "$CAPS" ys_mcp_connect)" = 0 ] && [ "$(in_text "$ROLECAPS" ys_mcp_connect)" = 0 ] && [ -n "$ROLECAPS" ] && echo 1 || echo 0)"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp-connect" -b "$JAR_CO"
check "投稿者（不在政策）仍然 403" "$(code 403)"

echo "== 3. 一般使用者只能綁自己 =="
ajax "$JAR_ED" "$ED_NONCE" ys_mcp_connect_agent_create --data-urlencode "name=ysmcpadm-sm-ed1" --data-urlencode "user_id=$ADM_UID"
ED1=$(jnum agent_id)
ED1_KEY=$(jstr key)
check "編輯建立連線（偷帶 user_id＝管理員）→ 成功、有金鑰、no-store" "$(both "$(has '"success":true')" "$(both "$(in_text "$ED1_KEY" 'ysmcp_')" "$(in_text "$(hdr cache-control)" 'no-store')")")"
check "…實際綁定的是自己（#$(sql "SELECT user_id FROM ${PREFIX}ys_mcp_agents WHERE id=${ED1:-0}")）" "$(eq "$(sql "SELECT user_id FROM ${PREFIX}ys_mcp_agents WHERE id=${ED1:-0}")" "$ED_UID")"
ADMA=$(wpcli ys-mcp agent create --name=ysmcpadm-sm-admA --bind-user=ysmcpadm-sm-adm --porcelain | grep -E '^[0-9]+	ysmcp_' | head -1 | cut -f1)
ajax "$JAR_ED" "$ED_NONCE" ys_mcp_connect_agent_status --data-urlencode "agent_id=$ADMA" --data-urlencode "status=disabled"
check "編輯停用管理員的代理 → 403" "$(both "$(code 403)" "$(has '"success":false')")"
ajax "$JAR_ED" "$ED_NONCE" ys_mcp_connect_grants_save --data-urlencode "agent_id=$ADMA" --data-urlencode "grants[ys-mcp/posts-list]=1"
check "編輯改管理員代理的授權 → 403" "$(code 403)"
ajax "$JAR_ED" "$ED_NONCE" ys_mcp_agent_create --data-urlencode "name=ysmcpadm-sm-x" --data-urlencode "user_id=$ED_UID"
check "編輯叫系統設定的 AJAX（個人頁 nonce）→ 403" "$(code 403)"
ajax "$JAR_ED" "$ED_NONCE" ys_mcp_quick_full --data-urlencode "confirm=1" --data-urlencode "name=ysmcpadm-sm-x"
check "編輯叫快速建立 → 403" "$(code 403)"
check "管理員代理還是啟用（$(sql "SELECT status FROM ${PREFIX}ys_mcp_agents WHERE id=$ADMA")）" "$(eq "$(sql "SELECT status FROM ${PREFIX}ys_mcp_agents WHERE id=$ADMA")" active)"

echo "== 4. 權限上限擋工具 =="
ajax "$JAR_ED" "$ED_NONCE" ys_mcp_connect_grants_save --data-urlencode "agent_id=$ED1" --data-urlencode "grants[ys-mcp/posts-list]=1" --data-urlencode "modes[ys-mcp/posts-list]=auto" --data-urlencode "grants[ys-mcp/post-create]=1" --data-urlencode "modes[ys-mcp/post-create]=auto"
check "編輯勾唯讀上限外的 post-create → 只存 posts-list、告知 1 個沒加入" "$(both "$(has '"success":true')" "$(has '1 個工具超出')")"
check "…授權表只有 posts-list（$(sql "SELECT GROUP_CONCAT(ability) FROM ${PREFIX}ys_mcp_grants WHERE agent_id=$ED1")）" "$(eq "$(sql "SELECT GROUP_CONCAT(ability) FROM ${PREFIX}ys_mcp_grants WHERE agent_id=$ED1")" 'ys-mcp/posts-list')"
wpcli ys-mcp grant set "$ED1" ys-mcp/post-create >/dev/null
tools "$ED1_KEY"
check "主機管理者硬塞 post-create：tools/list 仍看不到（上限擋）、看得到 posts-list" "$(both "$(has 'ys-mcp__posts-list')" "$(hasnt 'ys-mcp__post-create')")"
call "$ED1_KEY" 2 ys-mcp__post-create '{"title":"ysmcpadm-sm-never","status":"draft"}'
check "tools/call post-create → 拒絕、訊息指向存取政策" "$(both "$(has '"isError":true')" "$(has '存取政策')")"
check "稽核記 policy_tool_denied" "$(eq "$(audit_has "$ED1" policy_tool_denied)" 1)"
ajax "$JAR_ADM" "$ADM_NONCE" ys_mcp_policy_entry_save --data-urlencode "type=user" --data-urlencode "key=$ED_UID" --data-urlencode "presets[]=content"
check "管理員把 ed 的上限改成內容編輯 → 成功" "$(has '"success":true')"
tools "$ED1_KEY"
check "下一個請求就生效：tools/list 看得到 post-create" "$(has 'ys-mcp__post-create')"

echo "== 5. 拿掉政策立即生效 =="
ajax "$JAR_ADM" "$ADM_NONCE" ys_mcp_policy_allowed_save --data-urlencode "roles[]=administrator"
check "管理員拿掉 ed → 成功" "$(has '"success":true')"
tools "$ED1_KEY"
check "ed 的連線 tools/list 一個工具都沒有（$(tool_count)）" "$(both "$(code 200)" "$(eq "$(tool_count)" 0)")"
call "$ED1_KEY" 3 ys-mcp__posts-list '{}'
check "tools/call → 拒絕、稽核 policy_user_denied" "$(both "$(has '"isError":true')" "$(eq "$(audit_has "$ED1" policy_user_denied)" 1)")"
check "代理與授權保留（狀態 $(sql "SELECT status FROM ${PREFIX}ys_mcp_agents WHERE id=$ED1")、授權 $(sql "SELECT COUNT(*) FROM ${PREFIX}ys_mcp_grants WHERE agent_id=$ED1") 筆）" "$(both "$(eq "$(sql "SELECT status FROM ${PREFIX}ys_mcp_agents WHERE id=$ED1")" active)" "$(eq "$(sql "SELECT COUNT(*) FROM ${PREFIX}ys_mcp_grants WHERE agent_id=$ED1")" 2)")"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp-connect" -b "$JAR_ED"
check "ed 個人頁 → 403" "$(code 403)"
ajax "$JAR_ED" "$ED_NONCE" ys_mcp_connect_agent_status --data-urlencode "agent_id=$ED1" --data-urlencode "status=disabled"
check "ed 個人頁 AJAX → 403" "$(code 403)"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp&tab=connections" -b "$JAR_ADM"
check "全站連線：ed 的連線標「不在政策」" "$(both "$(has 'ysmcpadm-sm-ed1')" "$(has '不在政策')")"
# 加回來（上限＝內容編輯）給後面用。
ajax "$JAR_ADM" "$ADM_NONCE" ys_mcp_policy_allowed_save --data-urlencode "roles[]=administrator" --data-urlencode "users[]=$ED_UID"
ajax "$JAR_ADM" "$ADM_NONCE" ys_mcp_policy_entry_save --data-urlencode "type=user" --data-urlencode "key=$ED_UID" --data-urlencode "presets[]=content"
tools "$ED1_KEY"
check "加回來後 ed 的連線恢復（post-create 看得到）" "$(has 'ys-mcp__post-create')"

echo "== 6. 核准規則 =="
fetch "$SITE/wp-admin/admin.php?page=ys-mcp-connect" -b "$JAR_ED"
ED_NONCE=$(page_nonce)
ajax "$JAR_ED" "$ED_NONCE" ys_mcp_connect_grants_save --data-urlencode "agent_id=$ED1" --data-urlencode "grants[ys-mcp/posts-list]=1" --data-urlencode "modes[ys-mcp/posts-list]=auto" --data-urlencode "grants[ys-mcp/post-create]=1" --data-urlencode "modes[ys-mcp/post-create]=approval" --data-urlencode "grants[ys-mcp/post-trash]=1" --data-urlencode "modes[ys-mcp/post-trash]=auto"
check "ed（只有管理員能核准）存 post-trash＝自動 → 存成要核准" "$(eq "$(sql "SELECT mode FROM ${PREFIX}ys_mcp_grants WHERE agent_id=$ED1 AND ability='ys-mcp/post-trash'")" approval)"
call "$ED1_KEY" 4 ys-mcp__post-create '{"title":"ysmcpadm-sm-approval","status":"draft"}'
AP=$(approval_no)
check "post-create（要核准）→ 開核准單 #$AP" "$([ -n "$AP" ] && echo 1 || echo 0)"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp-connect&tab=approvals" -b "$JAR_ED"
check "我的核准單：有這張單、提示只有管理員能核准、沒有核准鈕、有拒絕鈕" "$(both "$(has "data-ys-mcp-detail=\"$AP\"")" "$(both "$(has '只有管理員能核准')" "$(both "$(hasnt 'data-decision="approve"')" "$(has 'data-decision="reject"')")")")"
ajax "$JAR_ED" "$ED_NONCE" ys_mcp_connect_approval_detail --data-urlencode "approval_id=$AP"
check "ed 展開自己的單 → 成功" "$(has '"success":true')"
ajax "$JAR_ED" "$ED_NONCE" ys_mcp_connect_approval_decide --data-urlencode "approval_id=$AP" --data-urlencode "decision=approve"
check "ed 自己核准 → 403" "$(both "$(code 403)" "$(has '只有管理員能核准')")"
ajax "$JAR_ADM" "$ADM_NONCE" ys_mcp_rules_save --data-urlencode "rules[administrator]=self" --data-urlencode "rules[editor]=self"
check "管理員把編輯設成自己核准 → 成功" "$(has '"success":true')"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp-connect&tab=approvals" -b "$JAR_ED"
check "我的核准單出現核准鈕" "$(has 'data-decision="approve"')"
ajax "$JAR_ED" "$ED_NONCE" ys_mcp_connect_approval_decide --data-urlencode "approval_id=$AP" --data-urlencode "decision=approve"
check "ed 自己核准 → 成功（不重送，不會建立文章）" "$(both "$(has '"success":true')" "$(eq "$(sql "SELECT status FROM ${PREFIX}ys_mcp_approvals WHERE id=$AP")" approved)")"
ajax "$JAR_ED" "$ED_NONCE" ys_mcp_connect_grants_save --data-urlencode "agent_id=$ED1" --data-urlencode "grants[ys-mcp/post-trash]=1" --data-urlencode "modes[ys-mcp/post-trash]=auto"
check "可以自己核准後，破壞性工具可以設自動" "$(eq "$(sql "SELECT mode FROM ${PREFIX}ys_mcp_grants WHERE agent_id=$ED1 AND ability='ys-mcp/post-trash'")" auto)"
ajax "$JAR_ADM" "$ADM_NONCE" ys_mcp_rules_save --data-urlencode "rules[administrator]=self"
ajax "$JAR_ED" "$ED_NONCE" ys_mcp_connect_approval_detail --data-urlencode "approval_id=999999999"
check "ed 展開不存在／別人的單 → 403" "$(code 403)"

echo "== 7. 快速建立：最高權限 =="
ajax "$JAR_ADM" "$ADM_NONCE" ys_mcp_quick_full --data-urlencode "name=ysmcpadm-sm-full"
check "沒勾確認 → 拒絕" "$(both "$(code 400)" "$(has '"success":false')")"
ajax "$JAR_ADM" "$ADM_NONCE" ys_mcp_quick_full --data-urlencode "name=ysmcpadm-sm-full" --data-urlencode "confirm=1"
FULL=$(jnum agent_id)
FULL_KEY=$(jstr key)
check "勾確認 → 建立、有金鑰、no-store" "$(both "$(has '"success":true')" "$(both "$(in_text "$FULL_KEY" 'ysmcp_')" "$(in_text "$(hdr cache-control)" 'no-store')")")"
NABIL=$(wpeval "echo count( wp_get_abilities() );")
NGRANT=$(sql "SELECT COUNT(*) FROM ${PREFIX}ys_mcp_grants WHERE agent_id=${FULL:-0} AND resource_type='ability'")
check "授權＝全部已註冊工具（$NGRANT／$NABIL）、綁管理員自己" "$(both "$(eq "$NGRANT" "$NABIL")" "$(eq "$(sql "SELECT user_id FROM ${PREFIX}ys_mcp_agents WHERE id=${FULL:-0}")" "$ADM_UID")")"
check "破壞性工具預設要核准（post-trash：$(sql "SELECT mode FROM ${PREFIX}ys_mcp_grants WHERE agent_id=${FULL:-0} AND ability='ys-mcp/post-trash'")）" "$(eq "$(sql "SELECT mode FROM ${PREFIX}ys_mcp_grants WHERE agent_id=${FULL:-0} AND ability='ys-mcp/post-trash'")" approval)"
tools "$FULL_KEY"
check "最高權限金鑰 tools/list 看得到 option-update 與 posts-list（$(tool_count) 個）" "$(both "$(has 'ys-mcp__option-update')" "$(has 'ys-mcp__posts-list')")"

echo "== 8. 專用帳號精靈 =="
ajax "$JAR_ADM" "$ADM_NONCE" ys_mcp_wizard_preview --data-urlencode "presets[]=content"
check "精靈預覽（內容編輯）：要給 edit_posts、不給 manage_options／unfiltered_html" "$(both "$(has '"edit_posts"')" "$(both "$(hasnt '"manage_options"')" "$(hasnt '"unfiltered_html"')")")"
ajax "$JAR_ADM" "$ADM_NONCE" ys_mcp_quick_wizard --data-urlencode "login=ysmcpadm-sm-bot" --data-urlencode "display_name=ysmcpadm-sm-bot" --data-urlencode "agent_name=ysmcpadm-sm-bot-agent" --data-urlencode "presets[]=content" --data-urlencode "presets[]=all"
BOT_UID=$(jnum user_id)
BOT_AG=$(jnum agent_id)
BOT_KEY=$(jstr key)
check "精靈建立（內容編輯＋全部）→ 帳號 #$BOT_UID、代理 #$BOT_AG、金鑰" "$(both "$(has '"success":true')" "$(in_text "$BOT_KEY" 'ysmcp_')")"
BOT_ROLES=$(wpcli user get "${BOT_UID:-0}" --field=roles)
BOT_CAPS=$(wpcli user meta get "${BOT_UID:-0}" "${PREFIX}capabilities" --format=json)
ROLE_CAPS=$(wpcli cap list ys_mcp_assistant --format=csv)
check "角色＝ys_mcp_assistant（$BOT_ROLES）、角色只有 read（$(printf '%s' "$ROLE_CAPS" | tr '\n' ' ')）" "$(both "$(eq "$BOT_ROLES" ys_mcp_assistant)" "$(eq "$(printf '%s' "$ROLE_CAPS" | grep -v '^name$' | tr -d ' \n')" read)")"
FORBID=0
for cap in manage_options edit_users promote_users unfiltered_html install_plugins edit_plugins edit_files create_users delete_users list_users activate_plugins update_plugins update_core manage_woocommerce; do
	case "$BOT_CAPS" in *"\"$cap\""*) FORBID=$((FORBID + 1)); echo "      帳號有禁止的能力：$cap" ;; esac
done
check "即使勾了「全部」，帳號也沒有任何禁止的能力（$BOT_CAPS）" "$(eq "$FORBID" 0)"
check "信箱是 .invalid、帳號標記為專用帳號" "$(both "$(in_text "$(wpcli user get "${BOT_UID:-0}" --field=user_email)" '@ys-mcp-assistant.invalid')" "$(eq "$(wpcli user meta get "${BOT_UID:-0}" _ys_mcp_assistant)" 1)")"
tools "$BOT_KEY"
check "專用帳號的金鑰 tools/list：有 post-create、沒有 option-update（$(tool_count) 個）" "$(both "$(has 'ys-mcp__post-create')" "$(hasnt 'ys-mcp__option-update')")"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp&tab=connections" -b "$JAR_ADM"
check "全站連線列出專用帳號與刪除鈕" "$(both "$(has 'ysmcpadm-sm-bot')" "$(has "data-ys-mcp-action=\"ys_mcp_assistant_delete\" data-user_id=\"$BOT_UID\"")")"
# 登入測試：先把這個自建帳號設成已知密碼（改密碼會讓它的金鑰作廢，所以放在金鑰測完之後）。
BOT_PW="ysmcpadm-$(openssl rand -hex 12)"
wpcli user update "${BOT_UID:-0}" --user_pass="$BOT_PW" --skip-email >/dev/null
# 站上的登入網址可能被改掉（例如 YS MENU 的自訂登入頁），所以直接跑 authenticate 濾鏡鏈：帳密驗證（優先序 20）過了，本外掛（100）要擋下。
# 不呼叫 wp_authenticate()，避免觸發 wp_login_failed 讓其他外掛記一筆登入失敗。
LAST_BODY=$(wpeval "\$u = apply_filters( 'authenticate', null, 'ysmcpadm-sm-bot', '$BOT_PW' ); \$pw = wp_check_password( '$BOT_PW', get_userdata( ${BOT_UID:-0} )->user_pass, ${BOT_UID:-0} ) ? 'pw-ok' : 'pw-bad'; echo \$pw . ' ' . ( is_wp_error( \$u ) ? 'ERR:' . \$u->get_error_code() . ' ' . \$u->get_error_message() : 'USER:' . ( \$u instanceof WP_User ? \$u->ID : 'none' ) ) . ' app:' . ( wp_is_application_passwords_available_for_user( get_userdata( ${BOT_UID:-0} ) ) ? 'yes' : 'no' );")
LAST_CODE='cli'
check "專用帳號用正確密碼登入 → 被擋（密碼正確、authenticate 回 ys_mcp_assistant_login、不能用應用程式密碼）" "$(both "$(has 'pw-ok ERR:ys_mcp_assistant_login')" "$(both "$(has 'AI 助理專用帳號')" "$(has 'app:no')")")"
ajax "$JAR_ADM" "$ADM_NONCE" ys_mcp_assistant_delete --data-urlencode "user_id=$BOT_UID"
check "刪除專用帳號沒確認 → 拒絕" "$(has '"success":false')"
ajax "$JAR_ADM" "$ADM_NONCE" ys_mcp_assistant_delete --data-urlencode "user_id=$ED_UID" --data-urlencode "confirm=1"
check "刪除不是專用帳號的帳號 → 拒絕、帳號還在" "$(both "$(has '"success":false')" "$(eq "$(wpcli user get "$ED_UID" --field=user_login)" ysmcpadm-sm-ed)")"
ajax "$JAR_ADM" "$ADM_NONCE" ys_mcp_assistant_delete --data-urlencode "user_id=$BOT_UID" --data-urlencode "confirm=1"
check "確認後刪除 → 成功、帳號不在、代理停用" "$(both "$(has '"success":true')" "$(both "$(eq "$(sql "SELECT COUNT(*) FROM ${PREFIX}users WHERE ID=${BOT_UID:-0}")" 0)" "$(eq "$(sql "SELECT status FROM ${PREFIX}ys_mcp_agents WHERE id=${BOT_AG:-0}")" disabled)")")"
ROLE_LEFT=$(wpeval "echo get_role( 'ys_mcp_assistant' ) ? 'role-yes' : 'role-no'; echo ' others-' . count( \YangSheep\MCP\Agents\YSAssistantAccount::all() );" | grep -o 'role-[a-z]* others-[0-9]*' | head -1)
# 站上還有別的專用帳號時角色要留著；一個都沒有了才移除。
case "$ROLE_LEFT" in *' others-0') ROLE_WANT='role-no others-0' ;; *) ROLE_WANT="role-yes ${ROLE_LEFT#* }" ;; esac
check "刪掉最後一個專用帳號才移除 ys_mcp_assistant 角色（$ROLE_LEFT）" "$(eq "$ROLE_LEFT" "$ROLE_WANT")"

echo "== 9. OAuth 同意頁照政策 =="
printf '%s' "{\"client_name\":\"ysmcpadm-sm-client\",\"redirect_uris\":[\"$REDIRECT\"],\"grant_types\":[\"authorization_code\",\"refresh_token\"],\"response_types\":[\"code\"],\"token_endpoint_auth_method\":\"none\"}" > "$TMP_DIR/reg.json"
fetch "$OAUTH_BASE/register" -X POST -H 'Content-Type: application/json' --data-binary @"$TMP_DIR/reg.json"
CLIENT_ID=$(jstr client_id)
check "登記測試客戶端 → 201" "$(code 201)"
VERIFIER=$(openssl rand -hex 32)
CHALLENGE=$(printf '%s' "$VERIFIER" | openssl dgst -sha256 -binary | base64 | tr '+/' '-_' | tr -d '=\n')
AUTHZ=( --data-urlencode "action=ys_mcp_authorize" --data-urlencode "response_type=code" --data-urlencode "client_id=$CLIENT_ID"
	--data-urlencode "redirect_uri=$REDIRECT" --data-urlencode "scope=mcp" --data-urlencode "state=ysmcpadm-st"
	--data-urlencode "code_challenge=$CHALLENGE" --data-urlencode "code_challenge_method=S256" --data-urlencode "resource=$URL" )
fetch "$ADMIN_POST" -G -b "$JAR_CO" -c "$JAR_CO" "${AUTHZ[@]}"
CO_NONCE=$(printf '%s' "$LAST_BODY" | grep -o 'name="_ys_mcp_nonce" value="[^"]*"' | head -1 | sed 's/.*value="//; s/"$//')
check "投稿者（不在政策）開同意頁：顯示不能使用 MCP、沒有代理可選" "$(both "$(code 200)" "$(both "$(has '你的帳號目前不能使用 MCP')" "$(hasnt 'name="agent_id"')")")"
fetch "$ADMIN_POST" -b "$JAR_CO" -c "$JAR_CO" "${AUTHZ[@]}" --data-urlencode "_ys_mcp_nonce=$CO_NONCE" --data-urlencode "decision=approve" --data-urlencode "agent_id=$ED1" --data-urlencode "trust_site=1"
check "投稿者硬送允許 → 403、不發碼" "$(both "$(code 403)" "$([ -z "$(hdr location)" ] && echo 1 || echo 0)")"
check "稽核記 oauth_authorize_refused（訊息帶 policy_user_denied）" "$(eq "$(sql "SELECT COUNT(*) FROM ${PREFIX}ys_mcp_audit WHERE id>$AUDIT_START AND user_id=$CO_UID AND error_code='oauth_authorize_refused' AND message LIKE '%policy_user_denied%'")" 1)"
fetch "$ADMIN_POST" -G -b "$JAR_ED" -c "$JAR_ED" "${AUTHZ[@]}"
check "編輯（在政策）開同意頁：列出自己的連線" "$(both "$(code 200)" "$(has "name=\"agent_id\" value=\"$ED1\"")")"

echo "== 10. 各分頁沒有 PHP 錯誤 =="
for tab in overview policy "policy&edit=user:$ED_UID" "policy&edit=role:administrator" rules connections "connections&agent=$ED1" "agents&agent=$ED1" quick approvals audit settings; do
	fetch "$SITE/wp-admin/admin.php?page=ys-mcp&tab=$tab" -b "$JAR_ADM"
	check "系統設定 tab=$tab：200、沒有 PHP 錯誤" "$(both "$(code 200)" "$(clean_page)")"
done
for tab in connections "connections&agent=$ED1" guide approvals activity; do
	fetch "$SITE/wp-admin/admin.php?page=ys-mcp-connect&tab=$tab" -b "$JAR_ED"
	check "個人頁 tab=$tab：200、沒有 PHP 錯誤" "$(both "$(code 200)" "$(clean_page)")"
done
fetch "$SITE/wp-admin/admin.php?page=ys-mcp-connect&tab=connections&agent=$ADMA" -b "$JAR_ED"
check "個人頁開別人的代理 → 回列表、提示不是你的、不顯示對方名稱" "$(both "$(has '不是你的')" "$(hasnt 'ysmcpadm-sm-admA')")"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp-connect&tab=activity" -b "$JAR_ED"
check "我的使用紀錄只有自己的（有 ysmcpadm-sm-ed1、沒有管理員的代理）" "$(both "$(has 'ysmcpadm-sm-ed1')" "$(hasnt 'ysmcpadm-sm-full')")"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp&tab=connections&agent=$ED1" -b "$JAR_ADM"
check "系統設定的代理頁：上限提示、REST 路由授權卡片" "$(both "$(has '權限上限')" "$(has 'REST 路由授權')")"

echo "== 11. 關掉快速建立 =="
wpeval "\YangSheep\MCP\Database\YSSettings::set( 'quick_create_enabled', 0 ); echo 'off';" >/dev/null
fetch "$SITE/wp-admin/admin.php?page=ys-mcp" -b "$JAR_ADM"
check "分頁列沒有「快速建立」" "$(hasnt 'tab=quick')"
ajax "$JAR_ADM" "$ADM_NONCE" ys_mcp_quick_full --data-urlencode "name=ysmcpadm-sm-off" --data-urlencode "confirm=1"
check "快速建立 AJAX → 拒絕" "$(has '"success":false')"
wpeval "\YangSheep\MCP\Database\YSSettings::set( 'quick_create_enabled', 1 ); echo 'on';" >/dev/null
