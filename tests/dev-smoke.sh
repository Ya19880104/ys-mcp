#!/bin/bash
# YS MCP：DEV 端點實測（本機 curl 打 DEV；授權、核准、稽核查詢經 ssh 跑 wp-cli）
#
# 先在 DEV 建好兩個代理（A 綁管理員、E 綁編輯）與測試 option，然後：
#   URL=https://<DEV 站>/wp-json/ys-mcp/v1/mcp \
#   SSH_HOST=<ssh 主機別名> WP_PATH=<站台根目錄，可用相對於 ssh 家目錄的路徑> \
#   KEY_A=ysmcp_… AGENT_A=<代理 A 的 ID> KEY_E=ysmcp_… AGENT_E=<代理 E 的 ID> ADMIN_LOGIN=<A 綁定的管理員帳號> bash tests/dev-smoke.sh
# 站台、主機與路徑都由參數決定，腳本裡沒有寫死任何站；登入一律用 wp login 一次性連結（不依賴改過的登入網址）。
#
# 每項印 PASS／FAIL，最後印總數；有 FAIL 就以 1 結束。會建立一篇測試草稿（標題 ysmcptest-）並移到垃圾桶，
# 結束時印出 ID，清理由呼叫端做。
# 第 11～19 節是 OAuth（P2）：需要 DEV 裝了 wp-cli-login-server（wp login），本機要有 curl、openssl、sha256sum；
# 該節自己建立與清理測試使用者、代理與客戶端（見該節開頭）。

set -u
: "${URL:?請先設定這個環境變數（用法見檔頭）}" "${SSH_HOST:?請先設定這個環境變數（用法見檔頭）}" "${WP_PATH:?請先設定這個環境變數（用法見檔頭）}" "${KEY_A:?請先設定這個環境變數（用法見檔頭）}" "${AGENT_A:?請先設定這個環境變數（用法見檔頭）}" "${KEY_E:?請先設定這個環境變數（用法見檔頭）}" "${AGENT_E:?請先設定這個環境變數（用法見檔頭）}"

PASS=0
FAIL=0
LAST_CODE=''
LAST_BODY=''
LAST_HEADERS=''
TMP_DIR="${TMP_DIR:-$(mktemp -d)}"

wpcli() {
	# DEV 的 wp-cli phar 在 PHP 8.5 會印 Colors.php 的 Deprecated，濾掉。
	ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp $*" 2>&1 | grep -v 'Colors.php'
}

# rpc <key|-> <json> [額外 curl 參數…]
rpc() {
	local key="$1" body="$2"
	shift 2
	local auth=()
	if [ "$key" != "-" ]; then
		auth=( -H "Authorization: Bearer $key" )
	fi
	# 內容先寫成檔案再送：Windows 上把中文當命令列參數傳給 curl 會被轉碼，變成無效的 UTF-8。
	printf '%s' "$body" > "$TMP_DIR/request.json"
	LAST_CODE=$(curl -sS --max-time 60 -o "$TMP_DIR/body" -D "$TMP_DIR/headers" -w '%{http_code}' \
		-X POST "$URL" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
		"${auth[@]}" "$@" --data-binary @"$TMP_DIR/request.json")
	LAST_BODY=$(cat "$TMP_DIR/body")
	LAST_HEADERS=$(cat "$TMP_DIR/headers")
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

call() { # call <key> <id> <tool> <arguments-json>
	rpc "$1" "{\"jsonrpc\":\"2.0\",\"id\":$2,\"method\":\"tools/call\",\"params\":{\"name\":\"$3\",\"arguments\":$4}}" -H 'MCP-Protocol-Version: 2025-11-25'
}

# 本次測試開始前最後一筆稽核的 ID（第 9 節只看這之後寫入的列）。
PREFIX=$(wpcli db prefix | tr -d '\r')
AUDIT_START=$(wpcli db query "\"SELECT COALESCE(MAX(id),0) FROM ${PREFIX}ys_mcp_audit\"" --skip-column-names | tr -d '\r')

echo "== 1. 驗證 =="
rpc - '{"jsonrpc":"2.0","id":1,"method":"ping"}'
check "沒有金鑰 → 401 + WWW-Authenticate" "$(both "$(code 401)" "$(echo "$LAST_HEADERS" | grep -qi '^www-authenticate: Bearer realm="ys-mcp"' && echo 1 || echo 0)")"
rpc "ysmcp_$(printf '%048d' 0)" '{"jsonrpc":"2.0","id":1,"method":"ping"}'
check "錯金鑰 → 401 + invalid_token + JSON-RPC 錯誤" "$(both "$(code 401)" "$(both "$(echo "$LAST_HEADERS" | grep -qi 'error="invalid_token"' && echo 1 || echo 0)" "$(has '"code":-32001')")")"
rpc - '{"jsonrpc":"2.0","id":1,"method":"ping"}' -u 'admin:xxxx xxxx xxxx xxxx xxxx xxxx'
check "Application Password（Basic）不被接受 → 401" "$(code 401)"

echo "== 2. 傳輸 =="
LAST_CODE=$(curl -sS --max-time 30 -o "$TMP_DIR/body" -w '%{http_code}' -H "Authorization: Bearer $KEY_A" "$URL"); LAST_BODY=$(cat "$TMP_DIR/body")
check "GET → 405" "$(code 405)"
rpc "$KEY_A" '{"jsonrpc":"2.0","method":"notifications/initialized"}'
check "通知 → 202 沒有內容" "$(both "$(code 202)" "$([ -z "$LAST_BODY" ] && echo 1 || echo 0)")"
rpc "$KEY_A" '[{"jsonrpc":"2.0","id":1,"method":"ping"}]'
check "批次 → 400" "$(code 400)"
rpc "$KEY_A" '{"jsonrpc":"2.0","id":1,'
check "壞 JSON → 400 -32700" "$(both "$(code 400)" "$(has '-32700')")"
rpc "$KEY_A" '{"jsonrpc":"2.0","id":1,"method":"ping"}' -H 'MCP-Protocol-Version: 1999-01-01'
check "不支援的 MCP-Protocol-Version → 400" "$(code 400)"
rpc "$KEY_A" '{"jsonrpc":"2.0","id":1,"method":"ping"}' -H 'Origin: https://evil.example'
check "外來 Origin → 403" "$(code 403)"
head -c 1100000 /dev/zero | tr '\0' 'a' > "$TMP_DIR/big.json"
LAST_CODE=$(curl -sS --max-time 60 -o "$TMP_DIR/body" -w '%{http_code}' -X POST "$URL" -H "Authorization: Bearer $KEY_A" -H 'Content-Type: application/json' --data-binary @"$TMP_DIR/big.json"); LAST_BODY=$(cat "$TMP_DIR/body")
check "超過 1 MB → 413" "$(code 413)"
rpc "$KEY_A" '{"jsonrpc":"2.0","id":1,"method":"ping"}'
check "no-cache 標頭" "$(echo "$LAST_HEADERS" | grep -qi '^cache-control: .*no-store' && echo 1 || echo 0)"

echo "== 3. initialize =="
rpc "$KEY_A" '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"smoke","version":"1"}}}'
check "initialize 協商 2025-06-18" "$(both "$(code 200)" "$(has '"protocolVersion":"2025-06-18"')")"
rpc "$KEY_A" '{"jsonrpc":"2.0","id":2,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"smoke","version":"1"}}}'
check "initialize 協商 2025-11-25" "$(has '"protocolVersion":"2025-11-25"')"
rpc "$KEY_A" '{"jsonrpc":"2.0","id":3,"method":"initialize","params":{"protocolVersion":"2024-11-05","capabilities":{},"clientInfo":{"name":"smoke","version":"1"}}}'
check "initialize 不支援的版本 → 回伺服器最新版" "$(has '"protocolVersion":"2025-11-25"')"
rpc "$KEY_A" '{"jsonrpc":"2.0","id":4,"method":"nope"}'
check "未知方法 → -32601" "$(has '-32601')"

echo "== 4. tools/list 與授權 =="
CORE_TOOLS="ys-mcp/site-overview ys-mcp/guide-get ys-mcp/posts-list ys-mcp/post-get ys-mcp/post-create ys-mcp/post-update ys-mcp/post-trash ys-mcp/terms-list ys-mcp/media-list ys-mcp/option-get ys-mcp/option-update ys-mcp/cache-flush"
wpcli ys-mcp grant remove "$AGENT_A" $CORE_TOOLS >/dev/null
rpc "$KEY_A" '{"jsonrpc":"2.0","id":5,"method":"tools/list"}'
check "未授權 → tools 為空" "$(has '"tools":[]')"
wpcli ys-mcp grant set "$AGENT_A" --pack=core
rpc "$KEY_A" '{"jsonrpc":"2.0","id":6,"method":"tools/list"}'
N=$(printf '%s' "$LAST_BODY" | grep -o '"name":"ys-mcp__' | wc -l | tr -d ' ')
check "授權 core 後 tools/list 有 90 個工具（實際 $N）" "$([ "$N" = "90" ] && echo 1 || echo 0)"
check "post-trash 描述帶核准說明、approval 參數" "$(has '_ys_approval_id')"
rpc "$KEY_A" '{"jsonrpc":"2.0","id":7,"method":"prompts/list"}'
check "prompts/list 有 guide-site-overview" "$(has 'guide-site-overview')"
rpc "$KEY_A" '{"jsonrpc":"2.0","id":8,"method":"resources/read","params":{"uri":"ys-mcp://guides/core"}}'
check "resources/read core 指引" "$(has 'text/markdown')"
rpc "$KEY_A" '{"jsonrpc":"2.0","id":9,"method":"resources/read","params":{"uri":"ys-mcp://guides/../../wp-config"}}'
check "resources/read 路徑穿越 → 錯誤" "$(has '-32602')"

echo "== 5. tools/call =="
call "$KEY_A" 10 ys-mcp__site-overview '{}'
check "site-overview 成功" "$(both "$(has '"isError":false')" "$(has 'structuredContent')")"
call "$KEY_A" 11 ys-mcp__posts-list '{"post_type":"page","per_page":2}'
check "posts-list 成功" "$(has '"isError":false')"
call "$KEY_A" 12 ys-mcp__post-create '{"title":"ysmcptest-草稿","content":"<!-- wp:paragraph --><p>原文</p><!-- /wp:paragraph -->","excerpt":"原摘要"}'
POST_ID=$(printf '%s' "$LAST_BODY" | grep -o '"post":{"id":[0-9]*' | grep -o '[0-9]*$' | head -1)
check "post-create 預設草稿（#$POST_ID）" "$(both "$(has '"status":"draft"')" "$([ -n "$POST_ID" ] && echo 1 || echo 0)")"
call "$KEY_A" 13 ys-mcp__post-update "{\"post_id\":$POST_ID,\"title\":\"ysmcptest-改過\"}"
check "post-update 成功" "$(has '"isError":false')"
call "$KEY_A" 14 ys-mcp__post-get "{\"post_id\":$POST_ID}"
check "post-update 只改送的欄位（摘要與內文還在）" "$(both "$(has 'ysmcptest-改過')" "$(both "$(has '原摘要')" "$(has '原文')")")"
REVS=0
if [ -n "$POST_ID" ]; then
	REVS=$(wpcli post list --post_type=revision --post_status=inherit --post_parent="$POST_ID" --format=count | tr -d '\r')
fi
check "post-update 有修訂版本（$REVS）" "$([ "${REVS:-0}" -ge 1 ] 2>/dev/null && echo 1 || echo 0)"
call "$KEY_A" 15 ys-mcp__post-get '{"post_id":999999999}'
check "post-get 不存在的文章 → isError" "$(has '"isError":true')"

echo "== 6. 未授權、能力不足 =="
wpcli ys-mcp grant set "$AGENT_E" ys-mcp/posts-list ys-mcp/option-update >/dev/null
call "$KEY_E" 20 ys-mcp__option-get '{"name":"blogname"}'
check "未授權的工具（E 呼叫 option-get）→ 拒絕" "$(both "$(has '"isError":true')" "$(has '沒有被授權')")"
rpc "$KEY_E" '{"jsonrpc":"2.0","id":21,"method":"tools/list"}'
check "E 的 tools/list 不列 option-update（編輯沒有 manage_options）" "$(both "$(has 'ys-mcp__posts-list')" "$(hasnt 'ys-mcp__option-update')")"
call "$KEY_E" 22 ys-mcp__option-update '{"name":"ysmcptest_option","value":"x"}'
check "E 呼叫 option-update → 能力不足" "$(both "$(has '"isError":true')" "$(has 'manage_options')")"
call "$KEY_E" 23 ys-mcp__no-such-tool '{}'
check "不存在的工具 → -32602" "$(has '-32602')"

echo "== 7. 核准佇列 =="
call "$KEY_A" 30 ys-mcp__post-trash "{\"post_id\":$POST_ID}"
APPROVAL=$(printf '%s' "$LAST_BODY" | grep -o '核准單 #[0-9]*' | grep -o '[0-9]*' | head -1)
check "post-trash 建核准單（#$APPROVAL）並回 isError" "$(both "$(has '"isError":true')" "$([ -n "$APPROVAL" ] && echo 1 || echo 0)")"
call "$KEY_A" 31 ys-mcp__post-trash "{\"post_id\":$POST_ID}"
check "同一請求再呼叫 → 沿用同一張單" "$(has "#$APPROVAL")"
call "$KEY_A" 32 ys-mcp__post-trash "{\"post_id\":$POST_ID,\"_ys_approval_id\":$APPROVAL}"
check "未核准就帶單號 → 拒絕" "$(has '"isError":true')"
wpcli ys-mcp approval approve "$APPROVAL"
call "$KEY_A" 33 ys-mcp__post-trash "{\"post_id\":999999998,\"_ys_approval_id\":$APPROVAL}"
check "參數不同（輸入雜湊不符）→ 拒絕" "$(has '"isError":true')"
call "$KEY_A" 34 ys-mcp__post-trash "{\"post_id\":$POST_ID,\"_ys_approval_id\":$APPROVAL}"
check "核准後相同參數重送 → 執行成功" "$(both "$(has '"isError":false')" "$(has '"status":"trash"')")"
call "$KEY_A" 35 ys-mcp__post-trash "{\"post_id\":$POST_ID,\"_ys_approval_id\":$APPROVAL}"
check "再重送同一張單 → 拒絕（一次性）" "$(has '"isError":true')"

echo "== 8. 秘密遮蔽與 option 封鎖 =="
# 前置（呼叫端建立，見 tests/w2-fixture.php）：ysmcptest_settings 有 api_key（假的 Stripe 格式金鑰）與 label "ysmcptest-label"、ysmcptest_api_token = "tok_ysmcptest_abcdef"
call "$KEY_A" 40 ys-mcp__option-get '{"name":"ysmcptest_settings"}'
check "option-get 遮蔽 api_key、保留一般欄位" "$(both "$(has 'ys-mcp-masked')" "$(both "$(hasnt 'sk_''live_ysmcptest')" "$(has 'ysmcptest-label')")")"
call "$KEY_A" 41 ys-mcp__option-get '{"name":"ysmcptest_api_token"}'
check "名稱是秘密的 option 整段遮蔽" "$(both "$(has 'ys-mcp-masked')" "$(hasnt 'tok_ysmcptest')")"
call "$KEY_A" 42 ys-mcp__option-update '{"name":"ysmcptest_settings","value":{"api_key":"[ys-mcp-masked: 25 chars]","label":"x"}}'
check "遮蔽字串不能寫回去" "$(both "$(has '"isError":true')" "$(has '遮蔽字串')")"
call "$KEY_A" 43 ys-mcp__option-update '{"name":"ysmcptest_settings","value":{"api_key":"attacker","label":"x"}}'
check "不能改陣列裡的金鑰欄位" "$(both "$(has '"isError":true')" "$(has '密碼／金鑰類欄位')")"
call "$KEY_A" 47 ys-mcp__option-update '{"name":"ysmcptest_api_token","value":"attacker"}'
check "名稱是秘密的 option 不能寫" "$(has '"isError":true')"
LEFT=$(wpcli option get ysmcptest_settings --format=json | tr -d '\r')
check "被拒的寫入沒有改到值（$LEFT）" "$(case "$LEFT" in *sk_''live_ysmcptest_123456*ysmcptest-label*) echo 1 ;; *) echo 0 ;; esac)"
call "$KEY_A" 44 ys-mcp__option-update '{"name":"SiteURL","value":"https://evil.example"}'
check "封鎖 SiteURL（大小寫不同）" "$(has '"isError":true')"
call "$KEY_A" 45 ys-mcp__option-update '{"name":"ys_cart_settings","value":"x"}'
check "封鎖 ys_cart_ 前綴" "$(has '"isError":true')"
call "$KEY_A" 46 ys-mcp__option-update '{"name":"ysmcptest_option","value":"hello"}'
OPT_APPROVAL=$(printf '%s' "$LAST_BODY" | grep -o '核准單 #[0-9]*' | grep -o '[0-9]*' | head -1)
check "option-update 永遠要核准：一般 option 也先開核准單（#$OPT_APPROVAL）" "$(both "$(has '"isError":true')" "$([ -n "$OPT_APPROVAL" ] && echo 1 || echo 0)")"
call "$KEY_A" 48 ys-mcp__option-update '{"name":"widget_text","value":"x"}'
check "封鎖 widget_ 前綴（在開核准單之前就擋）" "$(both "$(has '"isError":true')" "$(hasnt '核准單')")"
wpcli ys-mcp approval approve "$OPT_APPROVAL" >/dev/null
call "$KEY_A" 49 ys-mcp__option-update "{\"name\":\"ysmcptest_option\",\"value\":\"hello\",\"_ys_approval_id\":$OPT_APPROVAL}"
check "核准後重送 → 一般 option 可寫" "$(has '"isError":false')"
VAL=$(wpcli option get ysmcptest_option | tr -d '\r')
check "寫入結果正確（$VAL）" "$([ "$VAL" = "hello" ] && echo 1 || echo 0)"

echo "== 9. 稽核 =="
AUD=$(wpcli ys-mcp audit list --agent="$AGENT_A" --limit=200 --format=csv)
check "稽核有 success" "$(echo "$AUD" | grep -q ',success,' && echo 1 || echo 0)"
check "稽核有 pending（核准單）" "$(echo "$AUD" | grep -q ',pending,' && echo 1 || echo 0)"
check "稽核有 denied（approval_invalid）" "$(echo "$AUD" | grep -q 'approval_invalid' && echo 1 || echo 0)"
check "稽核輸入已遮蔽（送出的 api_key 值 attacker 沒有進紀錄）" "$(echo "$AUD" | grep -q 'attacker' && echo 0 || echo 1)"
BADMSG=$(wpcli db query "\"SELECT COUNT(*) FROM ${PREFIX}ys_mcp_audit WHERE agent_id=$AGENT_A AND result='success' AND message<>'' AND id>$AUDIT_START\"" --skip-column-names | tr -d '\r')
check "成功的稽核不帶錯誤訊息（本次有訊息的 success：$BADMSG 筆）" "$([ "$BADMSG" = "0" ] && echo 1 || echo 0)"
AUDE=$(wpcli ys-mcp audit list --agent="$AGENT_E" --limit=50 --format=csv)
check "稽核有 E 的 not_granted 與 forbidden" "$(both "$(echo "$AUDE" | grep -q 'not_granted' && echo 1 || echo 0)" "$(echo "$AUDE" | grep -q 'forbidden' && echo 1 || echo 0)")"

echo "== 10. 金鑰正確但被拒（停用）=="
count_disabled() {
	wpcli ys-mcp audit list --agent="$AGENT_E" --result=denied --limit=1000 --format=csv | grep -c 'agent_disabled'
}
BEFORE=$(count_disabled)
wpcli ys-mcp agent disable "$AGENT_E" >/dev/null
rpc "$KEY_E" '{"jsonrpc":"2.0","id":50,"method":"ping"}'
check "停用的代理 → 401" "$(code 401)"
AFTER=$(count_disabled)
wpcli ys-mcp agent enable "$AGENT_E" >/dev/null
check "一次被拒的請求只寫一筆稽核（$BEFORE → $AFTER）" "$([ "$((AFTER - BEFORE))" = "1" ] && echo 1 || echo 0)"
rpc "$KEY_E" '{"jsonrpc":"2.0","id":51,"method":"ping"}'
check "重新啟用 → 200" "$(code 200)"


# ───────────────────────────── OAuth 2.1（P2）─────────────────────────────
# 自己建立、自己清理（結束時 trap）：使用者 ysmcptest-oauth、ysmcptest-oauthdel（編輯），
# 代理 ysmcptest-OA、OB、OC，名稱 ysmcptest- 開頭的 OAuth 客戶端（連同它們的授權碼與權杖）。
# 需要 ADMIN_LOGIN（綁代理 A 的管理員帳號，用來看後台頁、測後台撤銷）。登入一律用 wp login 一次性連結，連結不印出。

: "${ADMIN_LOGIN:?需要 ADMIN_LOGIN（管理員帳號）}"
SITE="${URL%%/wp-json/*}"
OAUTH_BASE="$SITE/wp-json/ys-mcp/v1/oauth"
ADMIN_POST="$SITE/wp-admin/admin-post.php"
REDIRECT="https://client.ysmcptest.invalid/callback"
LOOPBACK="http://127.0.0.1:33418/callback"
HOST_ONLY="${SITE#https://}"
OA_LOGIN=ysmcptest-oauth
OD_LOGIN=ysmcptest-oauthdel
JAR_U="$TMP_DIR/jar-user"
JAR_D="$TMP_DIR/jar-del"
JAR_ADMIN="$TMP_DIR/jar-admin"
OA='' OB='' OC='' OA_UID='' OD_UID=''

# fetch <url> [curl 參數…]：不跟隨轉址；結果放 LAST_CODE／LAST_BODY／LAST_HEADERS（標頭去掉 CR）。
fetch() {
	local u="$1"
	shift
	LAST_CODE=$(curl -sS --max-time 60 -o "$TMP_DIR/body" -D "$TMP_DIR/headers" -w '%{http_code}' "$@" "$u")
	LAST_BODY=$(cat "$TMP_DIR/body")
	LAST_HEADERS=$(tr -d '\r' < "$TMP_DIR/headers")
}
jfield() { printf '%s' "$LAST_BODY" | grep -o "\"$1\":\"[^\"]*\"" | head -1 | sed 's/^"[^"]*":"//; s/"$//'; }
hdr() { printf '%s\n' "$LAST_HEADERS" | grep -i "^$1:" | tail -1 | sed 's/^[^:]*:[[:space:]]*//'; }
qparam() { printf '%s' "$1" | grep -o "[?&]$2=[^&]*" | head -1 | sed 's/^[?&][^=]*=//'; }
yes_if() { if eval "$1"; then echo 1; else echo 0; fi; }

# wpeval <PHP 程式碼>：在 DEV 上用 wp eval-file 跑（程式碼經 stdin 傳，不放命令列）。
wpeval() {
	printf '<?php %s\n' "$1" | ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp eval-file -" 2>&1 | grep -v 'Colors.php' | tr -d '\r'
}
sha() { printf '%s' "$1" | sha256sum | cut -d' ' -f1; }

new_pkce() {
	VERIFIER=$(openssl rand -hex 32)
	CHALLENGE=$(printf '%s' "$VERIFIER" | openssl dgst -sha256 -binary | base64 | tr '+/' '-_' | tr -d '=\n')
	STATE="ysmcp-St_${RANDOM}.~x"
}

# login_as <帳號> <cookie 檔>：wp login 一次性連結登入，成功回 1。
login_as() {
	local link
	link=$(wpcli login create "$1" --url-only | grep -o 'https\?://[^[:space:]]*' | head -1)
	rm -f "$2"
	[ -n "$link" ] && curl -sS --max-time 60 -o /dev/null -c "$2" -b "$2" -L "$link"
	grep -q 'wordpress_logged_in' "$2" 2>/dev/null && echo 1 || echo 0
}

# 授權請求的參數（後面的同名參數會蓋掉前面的，用來做錯誤案例）。
authz_args() {
	AUTHZ_ARGS=( --data-urlencode "action=ys_mcp_authorize" --data-urlencode "response_type=code"
		--data-urlencode "client_id=$CLIENT_ID" --data-urlencode "redirect_uri=$REDIRECT"
		--data-urlencode "scope=mcp" --data-urlencode "state=$STATE"
		--data-urlencode "code_challenge=$CHALLENGE" --data-urlencode "code_challenge_method=S256"
		--data-urlencode "resource=$URL" )
}
# authz <cookie 檔|-> [額外參數…]：GET 授權端點。
authz() {
	local jar="$1"
	shift
	local c=()
	[ "$jar" != "-" ] && c=( -b "$jar" -c "$jar" )
	authz_args
	fetch "$ADMIN_POST" -G "${c[@]}" "${AUTHZ_ARGS[@]}" "$@"
	NONCE=$(printf '%s' "$LAST_BODY" | grep -o 'name="_ys_mcp_nonce" value="[^"]*"' | head -1 | sed 's/.*value="//; s/"$//')
}
# consent <cookie 檔> <approve|deny> <代理 ID> [額外參數…]：POST 同意頁。
# 測試用的回呼主機不是內建信任的，預設帶 trust_site=1（勾了「我確認信任這個網站」）；NO_TRUST=1 時不帶。
consent() {
	local jar="$1" decision="$2" agent="$3"
	shift 3
	local trust=( --data-urlencode "trust_site=1" )
	[ "${NO_TRUST:-0}" = "1" ] && trust=()
	authz_args
	fetch "$ADMIN_POST" -b "$jar" -c "$jar" "${AUTHZ_ARGS[@]}" --data-urlencode "_ys_mcp_nonce=$NONCE" \
		--data-urlencode "decision=$decision" --data-urlencode "agent_id=$agent" "${trust[@]}" "$@"
}
# exchange <code> <verifier> [redirect_uri] [額外參數…]
exchange() {
	local c="$1" v="$2" r="${3:-$REDIRECT}"
	shift 2
	[ $# -gt 0 ] && shift
	fetch "$OAUTH_BASE/token" -X POST --data-urlencode "grant_type=authorization_code" --data-urlencode "code=$c" \
		--data-urlencode "code_verifier=$v" --data-urlencode "redirect_uri=$r" --data-urlencode "client_id=$CLIENT_ID" \
		--data-urlencode "resource=$URL" "$@"
}
refresh() {
	fetch "$OAUTH_BASE/token" -X POST --data-urlencode "grant_type=refresh_token" --data-urlencode "refresh_token=$1" \
		--data-urlencode "client_id=$CLIENT_ID" "${@:2}"
}
# get_code <cookie 檔> <代理 ID>：授權→同意，CODE＝授權碼。
get_code() {
	new_pkce
	authz "$1"
	consent "$1" approve "$2"
	CODE=$(qparam "$(hdr location)" code)
}
# flow <cookie 檔> <代理 ID>：完整流程，AT／RT＝權杖。
flow() {
	get_code "$1" "$2"
	exchange "$CODE" "$VERIFIER"
	AT=$(jfield access_token)
	RT=$(jfield refresh_token)
}
ping_with() { rpc "$1" '{"jsonrpc":"2.0","id":90,"method":"ping"}'; }
register() { # register <JSON>
	printf '%s' "$1" > "$TMP_DIR/reg.json"
	fetch "$OAUTH_BASE/register" -X POST -H 'Content-Type: application/json' --data-binary @"$TMP_DIR/reg.json"
}
audit_count() { # audit_count <error_code>：本次測試開始後的筆數
	wpcli db query "\"SELECT COUNT(*) FROM ${PREFIX}ys_mcp_audit WHERE id>$AUDIT_START AND error_code='$1'\"" --skip-column-names | tr -d '\r'
}

oauth_cleanup() {
	trap - EXIT
	echo "== OAuth 清理 =="
	for id in $OA $OB $OC; do
		wpcli ys-mcp agent disable "$id" >/dev/null 2>&1
		wpcli ys-mcp agent delete "$id" >/dev/null 2>&1
	done
	wpeval "global \$wpdb; foreach ( \$wpdb->get_col( \"SELECT client_id FROM {\$wpdb->prefix}ys_mcp_clients WHERE client_name LIKE 'ysmcptest-%'\" ) as \$c ) { \YangSheep\MCP\OAuth\YSClientRepository::delete( \$c ); } \YangSheep\MCP\Database\YSSettings::set( 'oauth_dcr_enabled', 1 ); echo 'clients cleaned';"
	for login in $OA_LOGIN $OD_LOGIN; do
		uid=$(wpcli user get "$login" --field=ID 2>/dev/null | tr -d '\r' | grep -E '^[0-9]+$')
		[ -n "$uid" ] && wpcli user delete "$uid" --yes --reassign="$ADMIN_UID" >/dev/null 2>&1
	done
	rm -f "$JAR_U" "$JAR_D" "$JAR_ADMIN"
	echo "OAuth 代理 $OA $OB $OC、測試使用者與客戶端已清掉"
}
trap oauth_cleanup EXIT

ADMIN_UID=$(wpcli user get "$ADMIN_LOGIN" --field=ID | tr -d '\r')
OA_UID=$(wpcli user create "$OA_LOGIN" "$OA_LOGIN@example.invalid" --role=editor --porcelain | tr -d '\r' | grep -E '^[0-9]+$')
OD_UID=$(wpcli user create "$OD_LOGIN" "$OD_LOGIN@example.invalid" --role=editor --porcelain | tr -d '\r' | grep -E '^[0-9]+$')
# 0.2.0-beta.2 起有存取政策：兩個編輯加個人設定（上限全部）才能在同意頁選代理、用權杖；刪帳號時外掛自己拿掉這兩筆。
wpeval "foreach ( array( ${OA_UID:-0}, ${OD_UID:-0} ) as \$u ) { \YangSheep\MCP\Policy\YSAccessPolicy::add_user_scope( (int) \$u, array( 'presets' => array( 'all' ), 'tools' => array() ) ); } echo 'policy';" >/dev/null
OA=$(wpcli ys-mcp agent create --name=ysmcptest-OA --bind-user="$OA_LOGIN" --porcelain | tr -d '\r' | cut -f1)
OB=$(wpcli ys-mcp agent create --name=ysmcptest-OB --bind-user="$OA_LOGIN" --porcelain | tr -d '\r' | cut -f1)
OC=$(wpcli ys-mcp agent create --name=ysmcptest-OC --bind-user="$OD_LOGIN" --porcelain | tr -d '\r' | cut -f1)
wpcli ys-mcp grant set "$OA" ys-mcp/site-overview ys-mcp/posts-list ys-mcp/option-update >/dev/null
wpcli ys-mcp grant set "$OB" ys-mcp/site-overview >/dev/null
wpcli ys-mcp grant set "$OC" ys-mcp/site-overview >/dev/null
echo "OAuth 測試：使用者 #$OA_UID #$OD_UID，代理 OA=#$OA OB=#$OB OC=#$OC"

echo "== 11. OAuth 探索文件 =="
fetch "$SITE/.well-known/oauth-protected-resource"
check "受保護資源中繼資料（根路徑）resource＝MCP 端點" "$(both "$(code 200)" "$(has "\"resource\":\"$URL\"")")"
check "受保護資源中繼資料列出授權伺服器" "$(has "\"authorization_servers\":[\"$SITE\"]")"
fetch "$SITE/.well-known/oauth-protected-resource/wp-json/ys-mcp/v1/mcp"
check "受保護資源中繼資料（路徑版）" "$(both "$(code 200)" "$(has "\"resource\":\"$URL\"")")"
check "探索文件是 JSON、no-store、允許跨來源" "$(both "$(yes_if "printf '%s' \"\$LAST_HEADERS\" | grep -qi '^content-type: application/json'")" "$(yes_if "printf '%s' \"\$LAST_HEADERS\" | grep -qi '^access-control-allow-origin: \*'")")"
fetch "$SITE/.well-known/oauth-authorization-server"
check "授權伺服器中繼資料 issuer" "$(both "$(code 200)" "$(has "\"issuer\":\"$SITE\"")")"
check "授權端點在 admin-post、token 與註冊端點在 REST" "$(both "$(has 'admin-post.php?action=ys_mcp_authorize')" "$(both "$(has "\"token_endpoint\":\"$OAUTH_BASE/token\"")" "$(has "\"registration_endpoint\":\"$OAUTH_BASE/register\"")")")"
check "只宣告 S256、public client、iss 參數" "$(both "$(has '"code_challenge_methods_supported":["S256"]')" "$(both "$(has '"token_endpoint_auth_methods_supported":["none"]')" "$(has '"authorization_response_iss_parameter_supported":true')")")"
fetch "$SITE/.well-known/oauth-authorization-server" -X POST
check "探索文件不收 POST → 405" "$(code 405)"
fetch "$OAUTH_BASE/protected-resource"
check "REST 備援的受保護資源中繼資料" "$(both "$(code 200)" "$(has "\"resource\":\"$URL\"")")"
rpc - '{"jsonrpc":"2.0","id":1,"method":"ping"}'
check "401 的 WWW-Authenticate 帶 resource_metadata" "$(yes_if "printf '%s' \"\$LAST_HEADERS\" | tr -d '\r' | grep -qi '^www-authenticate: .*resource_metadata=\"$SITE/.well-known/oauth-protected-resource/wp-json/ys-mcp/v1/mcp\"'")"

echo "== 12. 動態註冊（DCR）=="
register "{\"client_name\":\"ysmcptest-client\",\"redirect_uris\":[\"$REDIRECT\"],\"grant_types\":[\"authorization_code\",\"refresh_token\"],\"response_types\":[\"code\"],\"token_endpoint_auth_method\":\"none\"}"
CLIENT_ID=$(jfield client_id)
check "註冊成功 → 201、client_id 前綴 ysmcpc_（$CLIENT_ID）" "$(both "$(code 201)" "$(case "$CLIENT_ID" in ysmcpc_*) echo 1 ;; *) echo 0 ;; esac)")"
check "註冊回應 public client、no-store" "$(both "$(has '"token_endpoint_auth_method":"none"')" "$(yes_if "printf '%s' \"\$LAST_HEADERS\" | grep -qi '^cache-control: .*no-store'")")"
register '{"client_name":"ysmcptest-x","redirect_uris":["http://evil.example/cb"]}'
check "非本機的 http redirect → 400 invalid_redirect_uri" "$(both "$(code 400)" "$(has 'invalid_redirect_uri')")"
register '{"client_name":"ysmcptest-x","redirect_uris":["cursor://anysphere.cursor-retrieval/oauth/callback"]}'
check "自訂 scheme → 400" "$(code 400)"
register '{"client_name":"ysmcptest-x","redirect_uris":["https://a.example/cb#frag"]}'
check "帶 #片段 → 400" "$(code 400)"
register '{"client_name":"ysmcptest-x","redirect_uris":["https://a.example/1","https://a.example/2","https://a.example/3","https://a.example/4","https://a.example/5","https://a.example/6"]}'
check "redirect_uris 超過 5 個 → 400" "$(code 400)"
LONG=$(head -c 600 /dev/zero | tr '\0' 'a')
register "{\"client_name\":\"ysmcptest-x\",\"redirect_uris\":[\"https://a.example/$LONG\"]}"
check "redirect_uri 超過 512 字 → 400" "$(code 400)"
register '{"client_name":"ysmcptest-x","redirect_uris":["https://a.example/cb"],"grant_types":["client_credentials"]}'
check "grant_types 不支援 → 400 invalid_client_metadata" "$(both "$(code 400)" "$(has 'invalid_client_metadata')")"
register "{\"client_name\":\"ysmcptest-secret\",\"redirect_uris\":[\"$LOOPBACK\"],\"token_endpoint_auth_method\":\"client_secret_post\"}"
check "要求 client_secret_post 也只登記成 public client、不發 secret；本機 http 回呼可用" "$(both "$(code 201)" "$(both "$(has '"token_endpoint_auth_method":"none"')" "$(hasnt 'client_secret')")")"
wpeval "\YangSheep\MCP\Database\YSSettings::set( 'oauth_dcr_enabled', 0 ); echo 'off';" >/dev/null
register '{"client_name":"ysmcptest-x","redirect_uris":["https://a.example/cb"]}'
check "關閉 DCR → 403" "$(code 403)"
wpeval "\YangSheep\MCP\Database\YSSettings::set( 'oauth_dcr_enabled', 1 ); echo 'on';" >/dev/null

echo "== 13. 授權端點與同意頁 =="
new_pkce
authz -
check "未登入 → 302 到登入頁（wp_login_url，可能被改過網址；登入後回到授權端點）" "$(both "$(code 302)" "$(yes_if "hdr location | grep -q '^$SITE/.*redirect_to=.*admin-post.php'")")"
check "使用者 $OA_LOGIN 用一次性連結登入" "$(login_as "$OA_LOGIN" "$JAR_U")"
authz "$JAR_U" --data-urlencode "client_id=ysmcpc_AAAAAAAAAAAAAAAAAAAAAA"
check "不存在的 client_id → 400、不轉址" "$(both "$(code 400)" "$([ -z "$(hdr location)" ] && echo 1 || echo 0)")"
authz "$JAR_U" --data-urlencode "redirect_uri=https://evil.example/callback"
check "redirect_uri 與登錄值不符 → 400、不轉址" "$(both "$(code 400)" "$([ -z "$(hdr location)" ] && echo 1 || echo 0)")"
authz "$JAR_U" --data-urlencode "redirect_uri=$REDIRECT/"
check "redirect_uri 只差結尾斜線也不行 → 400" "$(code 400)"
authz "$JAR_U" --data-urlencode "code_challenge_method=plain"
check "PKCE plain → 400、不轉址" "$(both "$(code 400)" "$([ -z "$(hdr location)" ] && echo 1 || echo 0)")"
authz "$JAR_U" --data-urlencode "code_challenge="
check "沒有 code_challenge → 400" "$(code 400)"
authz "$JAR_U" --data-urlencode "resource=https://evil.example/wp-json/ys-mcp/v1/mcp"
check "resource 不是本站 MCP 端點 → 400" "$(code 400)"
authz "$JAR_U" --data-urlencode "response_type=token"
check "response_type=token → 400" "$(code 400)"
authz "$JAR_U"
check "同意頁 200，顯示客戶端名稱與回呼主機" "$(both "$(code 200)" "$(both "$(has 'ysmcptest-client')" "$(has 'client.ysmcptest.invalid')")")"
check "同意頁只列綁定自己的代理（OA、OB，沒有 A）" "$(both "$(both "$(has "value=\"$OA\"")" "$(has "value=\"$OB\"")")" "$(hasnt "name=\"agent_id\" value=\"$AGENT_A\"")")"
check "同意頁不准嵌入（X-Frame-Options DENY、frame-ancestors 'none'）、不快取" "$(both "$(both "$(yes_if "hdr x-frame-options | grep -qi deny")" "$(yes_if "hdr content-security-policy | grep -q \"frame-ancestors 'none'\"")")" "$(yes_if "hdr cache-control | grep -qi no-store")")"
check "同意頁有 nonce" "$([ -n "$NONCE" ] && echo 1 || echo 0)"
check "回呼主機不是內建信任的 → 紅色警告與「我確認信任這個網站」勾選框（必填）" "$(both "$(has 'ys-admin-note--error ys-mcp-consent__untrusted')" "$(has 'name="trust_site" value="1" required')")"
GOOD_NONCE="$NONCE"
NO_TRUST=1 consent "$JAR_U" approve "$OA"
check "沒勾「我確認信任這個網站」就允許 → 400、重新顯示同意頁、不發碼" "$(both "$(code 400)" "$(both "$([ -z "$(hdr location)" ] && echo 1 || echo 0)" "$(has '請先勾選')")")"
consent "$JAR_U" approve "$AGENT_A"
check "選不是綁定自己的代理 → 403、不發碼" "$(both "$(code 403)" "$([ -z "$(hdr location)" ] && echo 1 || echo 0)")"
NONCE="bad${GOOD_NONCE:3}"
consent "$JAR_U" approve "$OA"
check "nonce 錯 → 403" "$(code 403)"
NONCE="$GOOD_NONCE"
consent "$JAR_U" approve "$OA" --data-urlencode "state=changed"
check "換了參數（state）就不能沿用 nonce → 403" "$(code 403)"
consent "$JAR_U" deny "$OA"
LOC=$(hdr location)
check "拒絕 → 302 回客戶端 error=access_denied、state 原樣、帶 iss" "$(both "$(code 302)" "$(both "$(yes_if "printf '%s' \"\$LOC\" | grep -q '^$REDIRECT?error=access_denied'")" "$(both "$([ "$(qparam "$LOC" state)" = "$STATE" ] && echo 1 || echo 0)" "$(yes_if "printf '%s' \"\$LOC\" | grep -q 'iss='")")")")"
consent "$JAR_U" approve "$OA"
LOC=$(hdr location)
CODE=$(qparam "$LOC" code)
check "允許 → 302 帶授權碼（ysac_）、state 原樣" "$(both "$(code 302)" "$(both "$(case "$CODE" in ysac_*) echo 1 ;; *) echo 0 ;; esac)" "$([ "$(qparam "$LOC" state)" = "$STATE" ] && echo 1 || echo 0)")")"

echo "== 14. token 端點 =="
exchange "$CODE" "$(openssl rand -hex 32)"
check "PKCE verifier 錯 → 400 invalid_grant" "$(both "$(code 400)" "$(has 'invalid_grant')")"
exchange "$CODE" "$VERIFIER"
check "同一個碼再兌換（重用）→ invalid_grant" "$(has 'invalid_grant')"
get_code "$JAR_U" "$OA"
exchange "$CODE" "$VERIFIER" "https://client.ysmcptest.invalid/other"
check "token 端 redirect_uri 不符 → invalid_grant" "$(has 'invalid_grant')"
get_code "$JAR_U" "$OA"
exchange "$CODE" "$VERIFIER" "$REDIRECT" --data-urlencode "resource=https://evil.example/wp-json/ys-mcp/v1/mcp"
check "token 端 resource 不符 → invalid_target" "$(has 'invalid_target')"
get_code "$JAR_U" "$OA"
wpeval "global \$wpdb; echo \$wpdb->query( \$wpdb->prepare( \"UPDATE {\$wpdb->prefix}ys_mcp_codes SET expires_at = %s WHERE code_hash = %s\", '2000-01-01 00:00:00', '$(sha "$CODE")' ) );" >/dev/null
exchange "$CODE" "$VERIFIER"
check "過期的授權碼 → invalid_grant" "$(has 'invalid_grant')"
fetch "$OAUTH_BASE/token" -X POST --data-urlencode "grant_type=authorization_code" --data-urlencode "code=x" --data-urlencode "client_id=ysmcpc_AAAAAAAAAAAAAAAAAAAAAA"
check "不認得的 client → 401 invalid_client" "$(both "$(code 401)" "$(has 'invalid_client')")"
fetch "$OAUTH_BASE/token" -X POST --data-urlencode "grant_type=password" --data-urlencode "client_id=$CLIENT_ID"
check "不支援的 grant_type → unsupported_grant_type" "$(has 'unsupported_grant_type')"
get_code "$JAR_U" "$OA"
exchange "$CODE" "$VERIFIER"
AT=$(jfield access_token)
RT=$(jfield refresh_token)
check "兌換成功：ysat_／ysrt_、Bearer、3600 秒" "$(both "$(code 200)" "$(both "$(case "$AT$RT" in ysat_*ysrt_*) echo 1 ;; *) echo 0 ;; esac)" "$(both "$(has '"token_type":"Bearer"')" "$(has '"expires_in":3600')")")")"
check "token 回應 no-store" "$(yes_if "hdr cache-control | grep -qi no-store")"
ping_with "$AT"
check "剛發的 access token 可用" "$(code 200)"
exchange "$CODE" "$VERIFIER"
check "成功後同一個碼再兌換 → invalid_grant" "$(has 'invalid_grant')"
ping_with "$AT"
check "授權碼被重用 → 這次發出的權杖一起撤銷（401）" "$(code 401)"

echo "== 15. 用 OAuth 權杖呼叫 MCP =="
flow "$JAR_U" "$OA"
AT1="$AT"
RT1="$RT"
rpc "$AT1" '{"jsonrpc":"2.0","id":100,"method":"tools/list"}'
N=$(printf '%s' "$LAST_BODY" | grep -o '"name":"ys-mcp__' | wc -l | tr -d ' ')
check "tools/list：代理授權 ∩ 使用者權限＝2 個（實際 $N；編輯沒有 manage_options，不列 option-update）" "$(both "$([ "$N" = "2" ] && echo 1 || echo 0)" "$(hasnt 'ys-mcp__option-update')")"
call "$AT1" 101 ys-mcp__site-overview '{}'
check "tools/call site-overview 成功" "$(has '"isError":false')"
call "$AT1" 102 ys-mcp__option-get '{"name":"blogname"}'
check "沒授權的工具 → 拒絕" "$(both "$(has '"isError":true')" "$(has '沒有被授權')")"
call "$AT1" 103 ys-mcp__option-update '{"name":"ysmcptest_option","value":"x"}'
check "授權了但使用者沒有能力 → 拒絕" "$(both "$(has '"isError":true')" "$(has 'manage_options')")"
OA_SUCCESS=$(wpcli db query "\"SELECT COUNT(*) FROM ${PREFIX}ys_mcp_audit WHERE id>$AUDIT_START AND agent_id=$OA AND ability='ys-mcp/site-overview' AND result='success'\"" --skip-column-names | tr -d '\r')
check "工具呼叫的稽核記在代理 OA（$OA_SUCCESS 筆）" "$([ "${OA_SUCCESS:-0}" -ge 1 ] 2>/dev/null && echo 1 || echo 0)"

echo "== 16. refresh 輪替與重用偵測 =="
refresh "$RT1"
AT2=$(jfield access_token)
RT2=$(jfield refresh_token)
check "refresh 輪替 → 新的一組" "$(both "$(code 200)" "$([ -n "$RT2" ] && [ "$RT2" != "$RT1" ] && echo 1 || echo 0)")"
ping_with "$AT1"
check "輪替後舊 access token 失效" "$(code 401)"
ping_with "$AT2"
check "新 access token 可用" "$(code 200)"
refresh "$RT1" --data-urlencode "resource=https://evil.example/wp-json/ys-mcp/v1/mcp"
check "refresh 帶不同 resource → invalid_target" "$(has 'invalid_target')"
refresh "$RT1"
AT3=$(jfield access_token)
RT3=$(jfield refresh_token)
check "寬限期內重送舊 refresh（回應遺失的重試）→ 換發新的一組" "$(both "$(code 200)" "$([ -n "$RT3" ] && [ "$RT3" != "$RT2" ] && echo 1 || echo 0)")"
ping_with "$AT2"
check "重試後前一次發的那組作廢" "$(code 401)"
refresh "$RT2"
check "被重試換掉的 refresh 又出現 → invalid_grant" "$(has 'invalid_grant')"
ping_with "$AT3"
check "重用偵測 → 整條鏈撤銷（最新的 access 也 401）" "$(code 401)"
refresh "$RT3"
check "整條鏈撤銷後最新的 refresh 也不能用" "$(has 'invalid_grant')"
flow "$JAR_U" "$OA"
RTA="$RT"
refresh "$RTA"
RTB=$(jfield refresh_token)
refresh "$RTB"
ATC=$(jfield access_token)
refresh "$RTA"
check "接手的 refresh 已用過後舊的又出現（寬限期內）→ invalid_grant" "$(has 'invalid_grant')"
ping_with "$ATC"
check "…而且整條鏈撤銷" "$(code 401)"
flow "$JAR_U" "$OA"
RTX="$RT"
refresh "$RTX"
ATY=$(jfield access_token)
wpeval "global \$wpdb; echo \$wpdb->query( \$wpdb->prepare( \"UPDATE {\$wpdb->prefix}ys_mcp_tokens SET rotated_at = %s WHERE refresh_hash = %s\", gmdate( 'Y-m-d H:i:s', time() - 120 ), '$(sha "$RTX")' ) );" >/dev/null
refresh "$RTX"
check "寬限期過後舊 refresh 又出現 → invalid_grant" "$(has 'invalid_grant')"
ping_with "$ATY"
check "…整條鏈撤銷" "$(code 401)"

echo "== 17. 代理與使用者變動 =="
flow "$JAR_U" "$OA"
ATD="$AT"
RTD="$RT"
wpcli ys-mcp agent update "$OA" --ip=203.0.113.250 >/dev/null
ping_with "$ATD"
check "代理的 IP 白名單也套用到 OAuth → 401" "$(code 401)"
wpcli ys-mcp agent update "$OA" --ip= >/dev/null
ping_with "$ATD"
check "IP 白名單不符不撤銷權杖（改回後可用）" "$(code 200)"
wpcli ys-mcp agent disable "$OA" >/dev/null
ping_with "$ATD"
check "停用代理 → access token 立即失效" "$(code 401)"
refresh "$RTD"
check "停用代理 → refresh 也失效" "$(has 'invalid_grant')"
wpcli ys-mcp agent enable "$OA" >/dev/null
ping_with "$ATD"
check "重新啟用代理，舊權杖不會復活" "$(code 401)"
flow "$JAR_U" "$OB"
ATE="$AT"
ping_with "$ATE"
check "代理 OB 的權杖可用" "$(code 200)"
wpcli ys-mcp agent update "$OB" --bind-user="$ADMIN_LOGIN" >/dev/null
ping_with "$ATE"
check "代理改綁其他使用者 → 權杖立即失效" "$(code 401)"
new_pkce
authz "$JAR_U"
check "改綁後同意頁不再列 OB" "$(both "$(code 200)" "$(hasnt "value=\"$OB\"")")"
wpcli ys-mcp agent update "$OB" --bind-user="$OA_LOGIN" >/dev/null
wpcli ys-mcp agent disable "$OA" >/dev/null
wpcli ys-mcp agent disable "$OB" >/dev/null
new_pkce
authz "$JAR_U"
check "沒有可用代理 → 同意頁只有說明、沒有允許按鈕" "$(both "$(has '沒有可以連線的代理')" "$(hasnt 'value="approve"')")"
consent "$JAR_U" approve "$OA"
check "沒有可用代理時硬送允許 → 403" "$(code 403)"
wpcli ys-mcp agent enable "$OA" >/dev/null
wpcli ys-mcp agent enable "$OB" >/dev/null
CLIENT_ROW="$CLIENT_ID"
EVIL_AT=$(wpeval "\$p = \YangSheep\MCP\OAuth\YSTokenRepository::issue( [ 'family_id' => \YangSheep\MCP\OAuth\YSOAuthCrypto::family_id(), 'parent_id' => 0, 'client_id' => '$CLIENT_ROW', 'agent_id' => $OA, 'user_id' => $OA_UID, 'scope' => 'mcp', 'resource' => 'https://evil.example/wp-json/ys-mcp/v1/mcp', 'last_used_at' => gmdate( 'Y-m-d H:i:s' ) ] ); echo \$p['access_token'];" | grep -o 'ysat_[A-Za-z0-9_-]*')
ping_with "$EVIL_AT"
check "audience（resource）不是本站的權杖 → 401" "$(code 401)"
HTTP_AT=$(wpeval "\$p = \YangSheep\MCP\OAuth\YSTokenRepository::issue( [ 'family_id' => \YangSheep\MCP\OAuth\YSOAuthCrypto::family_id(), 'parent_id' => 0, 'client_id' => '$CLIENT_ROW', 'agent_id' => $OA, 'user_id' => $OA_UID, 'scope' => 'mcp', 'resource' => 'http://$HOST_ONLY/wp-json/ys-mcp/v1/mcp/', 'last_used_at' => gmdate( 'Y-m-d H:i:s' ) ] ); echo \$p['access_token'];" | grep -o 'ysat_[A-Za-z0-9_-]*')
ping_with "$HTTP_AT"
check "audience 只差 http／https 與結尾斜線 → 視為相同（200）" "$(code 200)"
check "使用者 $OD_LOGIN 用一次性連結登入" "$(login_as "$OD_LOGIN" "$JAR_D")"
flow "$JAR_D" "$OC"
ATF="$AT"
ping_with "$ATF"
check "代理 OC 的權杖可用" "$(code 200)"
wpcli user delete "$OD_UID" --yes --reassign="$ADMIN_UID" >/dev/null
ping_with "$ATF"
check "綁定的使用者被刪 → 權杖立即失效" "$(code 401)"
LEFT_OC=$(wpcli db query "\"SELECT COUNT(*) FROM ${PREFIX}ys_mcp_tokens WHERE user_id=$OD_UID AND status<>'revoked'\"" --skip-column-names | tr -d '\r')
check "使用者被刪時他的權杖全數撤銷（剩 $LEFT_OC 組有效）" "$([ "$LEFT_OC" = "0" ] && echo 1 || echo 0)"

echo "== 18. 後台 =="
flow "$JAR_U" "$OA"
ATG="$AT"
check "管理員 $ADMIN_LOGIN 用一次性連結登入" "$(login_as "$ADMIN_LOGIN" "$JAR_ADMIN")"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp&tab=agents&agent=$OA" -b "$JAR_ADMIN"
FAMILY=$(printf '%s' "$LAST_BODY" | grep -o 'data-family="[a-f0-9]\{32\}"' | head -1 | sed 's/.*="//; s/"$//')
ADMIN_NONCE=$(printf '%s' "$LAST_BODY" | grep -o 'ysMcpAdmin = {[^}]*' | grep -o '"nonce":"[a-z0-9]*"' | head -1 | sed 's/.*:"//; s/"$//')
check "代理頁列出 OAuth 連線（客戶端名稱、回呼主機、撤銷按鈕）" "$(both "$(code 200)" "$(both "$(has 'ysmcptest-client')" "$(both "$(has 'client.ysmcptest.invalid')" "$([ -n "$FAMILY" ] && echo 1 || echo 0)")")")"
fetch "$SITE/wp-admin/admin-ajax.php" -b "$JAR_ADMIN" --data-urlencode "action=ys_mcp_oauth_revoke" --data-urlencode "nonce=bad" --data-urlencode "agent_id=$OA" --data-urlencode "family=$FAMILY"
check "後台撤銷：nonce 錯 → 403" "$(code 403)"
fetch "$SITE/wp-admin/admin-ajax.php" -b "$JAR_ADMIN" --data-urlencode "action=ys_mcp_oauth_revoke" --data-urlencode "nonce=$ADMIN_NONCE" --data-urlencode "agent_id=$OB" --data-urlencode "family=$FAMILY"
check "後台撤銷：連線不屬於這個代理 → 拒絕" "$(both "$(code 400)" "$(has '"success":false')")"
ping_with "$ATG"
check "…權杖還能用" "$(code 200)"
fetch "$SITE/wp-admin/admin-ajax.php" -b "$JAR_ADMIN" --data-urlencode "action=ys_mcp_oauth_revoke" --data-urlencode "nonce=$ADMIN_NONCE" --data-urlencode "agent_id=$OA" --data-urlencode "family=$FAMILY"
check "後台撤銷這條連線 → 成功" "$(has '"success":true')"
ping_with "$ATG"
check "撤銷後權杖失效" "$(code 401)"
flow "$JAR_U" "$OA"
ATH="$AT"
fetch "$SITE/wp-admin/admin-ajax.php" -b "$JAR_ADMIN" --data-urlencode "action=ys_mcp_oauth_revoke" --data-urlencode "nonce=$ADMIN_NONCE" --data-urlencode "agent_id=$OA" --data-urlencode "family=all"
ping_with "$ATH"
check "後台「全部撤銷」→ 權杖失效" "$(code 401)"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp" -b "$JAR_ADMIN"
check "總覽頁有 claude.ai、ChatGPT 與 Codex 的設定說明與 MCP 網址" "$(both "$(has 'claude.ai、ChatGPT 與 Codex（OAuth）')" "$(has "$URL")")"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp&tab=settings" -b "$JAR_ADMIN"
check "設定頁有「關閉 DCR」開關" "$(has 'name="oauth_dcr_enabled"')"
check "設定頁有「允許的回呼主機」與 CDN／ys_mcp_client_ip 說明" "$(both "$(has 'name="oauth_redirect_hosts"')" "$(has 'ys_mcp_client_ip')")"

echo "== 19. OAuth 稽核與儲存 =="
for ec in oauth_authorized oauth_denied oauth_authorize_refused oauth_token_issued oauth_code_reuse oauth_refresh_reuse oauth_revoked audience_mismatch; do
	n=$(audit_count "$ec")
	check "稽核有 $ec（$n 筆）" "$([ "${n:-0}" -ge 1 ] 2>/dev/null && echo 1 || echo 0)"
done
LEAK=$(wpcli db query "\"SELECT COUNT(*) FROM ${PREFIX}ys_mcp_audit WHERE id>$AUDIT_START AND (message LIKE '%ysat\\_%' OR message LIKE '%ysrt\\_%' OR message LIKE '%ysac\\_%' OR input_summary LIKE '%ysat\\_%' OR input_summary LIKE '%ysrt\\_%' OR input_summary LIKE '%ysac\\_%')\"" --skip-column-names | tr -d '\r')
check "稽核不含權杖或授權碼（$LEAK 筆）" "$([ "$LEAK" = "0" ] && echo 1 || echo 0)"
PLAIN=$(wpcli db query "\"SELECT (SELECT COUNT(*) FROM ${PREFIX}ys_mcp_tokens WHERE CHAR_LENGTH(access_hash)<>64 OR CHAR_LENGTH(refresh_hash)<>64 OR access_hash LIKE 'ysat%' OR refresh_hash LIKE 'ysrt%') + (SELECT COUNT(*) FROM ${PREFIX}ys_mcp_codes WHERE CHAR_LENGTH(code_hash)<>64 OR code_hash LIKE 'ysac%')\"" --skip-column-names | tr -d '\r')
check "資料庫只存 sha256（不合格的列：$PLAIN）" "$([ "$PLAIN" = "0" ] && echo 1 || echo 0)"
HASHED=$(wpcli db query "\"SELECT COUNT(*) FROM ${PREFIX}ys_mcp_tokens WHERE access_hash='$(sha "$ATH")'\"" --skip-column-names | tr -d '\r')
check "access token 以 sha256 找得到（$HASHED）" "$([ "$HASHED" = "1" ] && echo 1 || echo 0)"
echo
echo "測試草稿 ID：$POST_ID　核准單：$APPROVAL"
echo "結果：PASS $PASS　FAIL $FAIL"
[ "$FAIL" -eq 0 ]
