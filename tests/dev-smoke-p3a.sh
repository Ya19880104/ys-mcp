#!/bin/bash
# YS MCP P3-A：greenshift／rankmath／ys-components 工具包的 DEV 端點實測（本機 curl 打 DEV；授權、核准、清理經 ssh 跑 wp-cli）
#
# 前置（呼叫端建立）：代理 A 綁管理員、代理 E 綁編輯帳號，兩把金鑰；DEV 裝有 GreenShift、Rank Math、Blocksy 與至少一個 ys-* 元件外掛。
# 元件外掛的資料由呼叫端給：COMP_PLUGIN（外掛代稱）、COMP_BLOCK（它的一個區塊名，要有 kind 屬性）、
# COMP_POST_TYPE、COMP_TAXONOMY（它註冊的文章類型與分類法）。
#   URL=https://<DEV 站>/wp-json/ys-mcp/v1/mcp SSH_HOST=<ssh 主機別名> WP_PATH=<站台根目錄> \
#   KEY_A=ysmcp_… AGENT_A=<代理 A 的 ID> KEY_E=ysmcp_… AGENT_E=<代理 E 的 ID> BACKUP_DIR=<本機備份夾> \
#   COMP_PLUGIN=<元件外掛代稱> COMP_BLOCK=<命名空間/區塊> COMP_POST_TYPE=<文章類型> COMP_TAXONOMY=<分類法> bash tests/dev-smoke-p3a.sh
#
# 只動自己建的東西：一篇測試草稿（標題 ysmcptest-）與全域類別 ys-mcp-test-note。
# 開始前把 gspb_global_settings 原值（或「不存在」）備份到本機 BACKUP_DIR；結束時刪草稿、還原 option，
# 並比對還原後的 md5 與開始前相同。主機上不留備份。CLEANUP=0 可保留草稿與類別（之後要自己清）。
# 每項印 PASS／FAIL，最後印總數；有 FAIL 就以 1 結束。

set -u
: "${URL:?請先設定這個環境變數（用法見檔頭）}" "${SSH_HOST:?請先設定這個環境變數（用法見檔頭）}" "${WP_PATH:?請先設定這個環境變數（用法見檔頭）}" "${KEY_A:?請先設定這個環境變數（用法見檔頭）}" "${AGENT_A:?請先設定這個環境變數（用法見檔頭）}" "${KEY_E:?請先設定這個環境變數（用法見檔頭）}" "${AGENT_E:?請先設定這個環境變數（用法見檔頭）}" "${BACKUP_DIR:?請先設定這個環境變數（用法見檔頭）}"
: "${COMP_PLUGIN:?請先設定這個環境變數（用法見檔頭）}" "${COMP_BLOCK:?請先設定這個環境變數（用法見檔頭）}" "${COMP_POST_TYPE:?請先設定這個環境變數（用法見檔頭）}" "${COMP_TAXONOMY:?請先設定這個環境變數（用法見檔頭）}"
CLEANUP="${CLEANUP:-1}"
FRONT_PAGE_ID="${FRONT_PAGE_ID:-}"

PASS=0
FAIL=0
LAST_CODE=''
LAST_BODY=''
TMP_DIR="${TMP_DIR:-$(mktemp -d)}"
mkdir -p "$BACKUP_DIR"

wpcli() {
	ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp $*" 2>&1 | grep -v 'Colors.php'
}

# 在 DEV 跑一段 PHP（從 stdin 傳，避免引號問題）。
wpphp() {
	ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp eval-file -" 2>&1 | grep -v 'Colors.php'
}

rpc() {
	local key="$1" body="$2"
	printf '%s' "$body" > "$TMP_DIR/request.json"
	LAST_CODE=$(curl -sS --max-time 90 -o "$TMP_DIR/body" -w '%{http_code}' \
		-X POST "$URL" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
		-H 'MCP-Protocol-Version: 2025-11-25' -H "Authorization: Bearer $key" --data-binary @"$TMP_DIR/request.json")
	LAST_BODY=$(cat "$TMP_DIR/body")
}

call() { # call <key> <id> <tool> <arguments-json>
	rpc "$1" "{\"jsonrpc\":\"2.0\",\"id\":$2,\"method\":\"tools/call\",\"params\":{\"name\":\"$3\",\"arguments\":$4}}"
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
ok() { both "$(has '"isError":false')" "$(hasnt '"error":{')"; }
err() { has '"isError":true'; }
# 取 structuredContent 裡第一個字串欄位（跳脫過的 text 內容不會對到）。
jstr() { printf '%s' "$LAST_BODY" | grep -o "\"$1\":\"[^\"]*\"" | head -1 | sed "s/^\"$1\":\"//; s/\"$//"; }
jnum() { printf '%s' "$LAST_BODY" | grep -o "\"$1\":[0-9]*" | head -1 | sed "s/^\"$1\"://"; }
ntools() { printf '%s' "$LAST_BODY" | grep -o "\"name\":\"ys-mcp__$1" | wc -l | tr -d ' '; }

GS_TOOLS="site-info classes-list class-get palette-get page-read markup-validate local-css-audit page-create block-update local-css-set page-write class-upsert"
RM_TOOLS="post-seo-get post-schema-get post-seo-update post-schema-update post-indexing-update"
YC_TOOLS="list blocks-list block-get block-usages shortcodes-list post-types-list patterns-list plugin-files"
ALL=""
for t in $GS_TOOLS; do ALL="$ALL ys-mcp/greenshift-$t"; done
for t in $RM_TOOLS; do ALL="$ALL ys-mcp/rankmath-$t"; done
for t in $YC_TOOLS; do ALL="$ALL ys-mcp/ys-components-$t"; done

SITEURL=$(wpcli option get siteurl | tr -d '\r')
echo "站台：$SITEURL"

echo "== 0. 備份 GreenShift 全域設定（本機） =="
printf '%s' '<?php
global $wpdb;
$v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", "gspb_global_settings" ) );
echo null === $v ? "ABSENT" : "PRESENT " . md5( $v ) . " " . base64_encode( $v );
' | wpphp > "$BACKUP_DIR/gspb_global_settings.before.txt"
GS_BEFORE=$(awk 'NR==1 { if ($1 == "ABSENT") print "ABSENT"; else print $1 " " $2 }' "$BACKUP_DIR/gspb_global_settings.before.txt" | tr -d '\r')
echo "      開始前：$GS_BEFORE（完整值存在 $BACKUP_DIR/gspb_global_settings.before.txt）"
check "備份成功" "$(grep -qE '^(ABSENT|PRESENT [0-9a-f]{32} )' "$BACKUP_DIR/gspb_global_settings.before.txt" && echo 1 || echo 0)"

echo "== 1. 授權前看不到工具 =="
wpcli ys-mcp grant remove "$AGENT_A" $ALL >/dev/null
wpcli ys-mcp grant remove "$AGENT_E" $ALL >/dev/null
rpc "$KEY_A" '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
check "A 未授權 → 沒有 greenshift／rankmath／ys-components 工具" "$(both "$(hasnt 'ys-mcp__greenshift-')" "$(both "$(hasnt 'ys-mcp__rankmath-')" "$(hasnt 'ys-mcp__ys-components-')")")"
call "$KEY_A" 2 ys-mcp__greenshift-site-info '{}'
check "A 未授權呼叫 greenshift-site-info → 拒絕" "$(err)"

echo "== 2. 授權後 =="
wpcli ys-mcp grant set "$AGENT_A" --pack=greenshift >/dev/null
wpcli ys-mcp grant set "$AGENT_A" --pack=rankmath >/dev/null
wpcli ys-mcp grant set "$AGENT_A" --pack=ys-components >/dev/null
# 測試用：整頁替換與索引設定改成自動。class-upsert 維持工具包預設的要核准（1.4.0 起不在永遠要核准，破壞性預設要核准），下面的核准流程照測。
wpcli ys-mcp grant set "$AGENT_A" ys-mcp/greenshift-page-write ys-mcp/rankmath-post-indexing-update --mode=auto >/dev/null
rpc "$KEY_A" '{"jsonrpc":"2.0","id":3,"method":"tools/list"}'
check "A 授權後 greenshift 12、rankmath 5、ys-components 8（$(ntools greenshift-)／$(ntools rankmath-)／$(ntools ys-components-)）" "$([ "$(ntools greenshift-)" = "12" ] && [ "$(ntools rankmath-)" = "5" ] && [ "$(ntools ys-components-)" = "8" ] && echo 1 || echo 0)"
check "class-upsert 授權要核准 → 帶核准參數" "$(has '_ys_approval_id')"

echo "== 3. 唯讀工具 =="
call "$KEY_A" 10 ys-mcp__greenshift-site-info '{}'
check "greenshift-site-info" "$(both "$(ok)" "$(has '"breakpoints"')")"
call "$KEY_A" 11 ys-mcp__greenshift-classes-list '{"prefix":""}'
OPT_HASH=$(jstr hash)
check "greenshift-classes-list 回 hash（$OPT_HASH）" "$(both "$(ok)" "$([ -n "$OPT_HASH" ] && echo 1 || echo 0)")"
call "$KEY_A" 12 ys-mcp__greenshift-palette-get '{}'
check "greenshift-palette-get 有三層字串" "$(both "$(ok)" "$(has 'var(--wp--preset--color--palette-color-1, var(--theme-palette-color-1, #')")"
call "$KEY_A" 13 ys-mcp__greenshift-markup-validate '{"markup":"<!-- wp:greenshift-blocks/element {\"id\":\"gsbp-ysmv001\",\"tag\":\"p\",\"type\":\"text\",\"textContent\":\"x\"} --><p onclick=\"alert(1)\">x</p><!-- /wp:greenshift-blocks/element --><script>alert(1)</script>"}'
check "markup-validate 抓到 script 與事件屬性（不寫入）" "$(both "$(has '"ok":false')" "$(has 'script_rejected')")"
call "$KEY_A" 14 ys-mcp__ys-components-list '{}'
check "ys-components-list 自動找到 ${COMP_PLUGIN}、排除 ys-admin-menu""$(both "$(has "\"slug\":\"$COMP_PLUGIN\"")" "$(has '"slug":"ys-admin-menu"')")"
call "$KEY_A" 15 ys-mcp__ys-components-blocks-list "{\"plugin\":\"$COMP_PLUGIN\"}"
check "ys-components-blocks-list 有 $COMP_BLOCK" "$(both "$(ok)" "$(has "\"name\":\"$COMP_BLOCK\"")")"
call "$KEY_A" 16 ys-mcp__ys-components-block-get "{\"name\":\"$COMP_BLOCK\"}"
check "ys-components-block-get 讀到 block.json 與 kind 實際值" "$(both "$(has '"source":"block.json"')" "$(has '"kind_like":{"kind"')")"
call "$KEY_A" 17 ys-mcp__ys-components-block-usages "{\"name\":\"$COMP_BLOCK\",\"samples_per_group\":1}"
check "ys-components-block-usages 依 kind 分組" "$(both "$(ok)" "$(has '"group_by":"kind"')")"
call "$KEY_A" 18 ys-mcp__ys-components-post-types-list '{}'
check "ys-components-post-types-list 有 $COMP_POST_TYPE 與 $COMP_TAXONOMY" "$(both "$(has "\"name\":\"$COMP_POST_TYPE\"")" "$(has "\"name\":\"$COMP_TAXONOMY\"")")"
call "$KEY_A" 19 ys-mcp__ys-components-shortcodes-list '{}'
check "ys-components-shortcodes-list" "$(ok)"
call "$KEY_A" 20 ys-mcp__ys-components-patterns-list '{}'
check "ys-components-patterns-list" "$(ok)"
call "$KEY_A" 21 ys-mcp__ys-components-plugin-files "{\"plugin\":\"$COMP_PLUGIN\"}"
check "ys-components-plugin-files 檔案樹" "$(both "$(ok)" "$(has '"files"')")"
call "$KEY_A" 22 ys-mcp__ys-components-plugin-files "{\"plugin\":\"$COMP_PLUGIN\",\"path\":\"../ys-mcp/ys-mcp.php\"}"
check "ys-components-plugin-files 路徑穿越 → 拒絕" "$(err)"

echo "== 4. GreenShift 寫入：拒收 inline style =="
MARKUP_STYLE='<!-- wp:greenshift-blocks/element {\"id\":\"gsbp-ysm0009\",\"localId\":\"gsbp-ysm0009\",\"tag\":\"p\",\"type\":\"text\",\"textContent\":\"x\"} --><p style=\"color:red\">x</p><!-- /wp:greenshift-blocks/element -->'
call "$KEY_A" 30 ys-mcp__greenshift-page-create "{\"title\":\"ysmcptest-inline\",\"markup\":\"$MARKUP_STYLE\"}"
check "page-create 帶 style= → inline_style_rejected" "$(both "$(err)" "$(has 'inline_style_rejected')")"
N_INLINE=$(wpcli post list --post_type=page --post_status=any --title=ysmcptest-inline --format=count | tr -d '\r')
check "被拒的 page-create 沒有建頁（$N_INLINE）" "$([ "$N_INLINE" = "0" ] && echo 1 || echo 0)"
MARKUP_SA='<!-- wp:greenshift-blocks/element {\"id\":\"gsbp-ysm0008\",\"localId\":\"gsbp-ysm0008\",\"tag\":\"p\",\"type\":\"text\",\"textContent\":\"x\",\"styleAttributes\":{\"color\":[\"red\"]}} --><p>x</p><!-- /wp:greenshift-blocks/element -->'
call "$KEY_A" 31 ys-mcp__greenshift-page-create "{\"title\":\"ysmcptest-inline\",\"markup\":\"$MARKUP_SA\"}"
check "page-create 帶 styleAttributes → inline_style_rejected" "$(both "$(err)" "$(has 'inline_style_rejected')")"
call "$KEY_A" 32 ys-mcp__greenshift-page-create '{"title":"ysmcptest-inline","markup":"<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->","local_css":[{"name":"pg-ysmcptest-bad","css":".pg-ysmcptest-bad{color:red}</style><script>"}]}'
check "local_css 含 < → 拒收" "$(err)"

echo "== 5. GreenShift 寫入：建草稿、改區塊、local 類別 =="
HERO_CSS='.pg-ysmcptest-hero{padding:48px 24px;border:6px dashed var(--wp--preset--color--palette-color-1, var(--theme-palette-color-1, #2872fa));background-color:var(--wp--preset--color--palette-color-6, var(--theme-palette-color-6, #f2f5f7))}@media (max-width: 767.98px){.pg-ysmcptest-hero{padding:24px 16px}}'
TITLE_CSS='.pg-ysmcptest-title{font-size:32px;line-height:1.3;margin-top:0;margin-bottom:16px;color:var(--wp--preset--color--palette-color-1, var(--theme-palette-color-1, #2872fa))}'
MARKUP1='<!-- wp:greenshift-blocks/element {\"id\":\"gsbp-ysm0001\",\"localId\":\"gsbp-ysm0001\",\"tag\":\"section\",\"type\":\"inner\",\"className\":\"pg-ysmcptest-hero\",\"metadata\":{\"name\":\"測試區段\"}} -->\n<section class=\"pg-ysmcptest-hero\"><!-- wp:greenshift-blocks/element {\"id\":\"gsbp-ysm0002\",\"localId\":\"gsbp-ysm0002\",\"tag\":\"h2\",\"type\":\"text\",\"textContent\":\"YS MCP 測試標題\",\"className\":\"pg-ysmcptest-title\"} -->\n<h2 class=\"pg-ysmcptest-title\">YS MCP 測試標題</h2>\n<!-- /wp:greenshift-blocks/element --></section>\n<!-- /wp:greenshift-blocks/element -->'
call "$KEY_A" 40 ys-mcp__greenshift-page-create "{\"title\":\"ysmcptest-greenshift\",\"markup\":\"$MARKUP1\",\"local_css\":[{\"name\":\"pg-ysmcptest-hero\",\"css\":\"$HERO_CSS\",\"tag\":\"section\"},{\"name\":\"pg-ysmcptest-title\",\"css\":\"$TITLE_CSS\",\"tag\":\"h2\"}]}"
PAGE_ID=$(jnum post_id)
check "page-create 建草稿（#$PAGE_ID）" "$(both "$(ok)" "$(both "$(has '"status":"draft"')" "$([ -n "$PAGE_ID" ] && echo 1 || echo 0)")")"
STATUS=$(wpcli post get "$PAGE_ID" --field=post_status | tr -d '\r')
check "DB 狀態是 draft（$STATUS）" "$([ "$STATUS" = "draft" ] && echo 1 || echo 0)"
META_CSS=$(wpcli post meta get "$PAGE_ID" _gspb_post_css | tr -d '\r')
check "_gspb_post_css 有兩個 local 類別" "$(case "$META_CSS" in *pg-ysmcptest-hero*pg-ysmcptest-title*) echo 1 ;; *) echo 0 ;; esac)"
CONTENT=$(wpcli post get "$PAGE_ID" --field=post_content | tr -d '\r')
check "區塊補上 local dynamicGClasses（伺服器補、-- 已跳脫）" "$(case "$CONTENT" in *'"dynamicGClasses":[{"value":"pg-ysmcptest-hero","type":"local"'*'\u002d\u002dwp\u002d\u002dpreset'*) echo 1 ;; *) echo 0 ;; esac)"

call "$KEY_A" 41 ys-mcp__greenshift-page-read "{\"post_id\":$PAGE_ID}"
H1=$(jstr content_hash)
C1=$(jstr css_hash)
check "page-read 回鎖值與 local 類別" "$(both "$(ok)" "$(both "$([ -n "$H1" ] && echo 1 || echo 0)" "$(has 'pg-ysmcptest-title')")")"

NEW_TITLE='<!-- wp:greenshift-blocks/element {\"id\":\"gsbp-ysm0002\",\"localId\":\"gsbp-ysm0002\",\"tag\":\"h2\",\"type\":\"text\",\"textContent\":\"YS MCP 測試標題（已改）\",\"className\":\"pg-ysmcptest-title\"} -->\n<h2 class=\"pg-ysmcptest-title\">YS MCP 測試標題（已改）</h2>\n<!-- /wp:greenshift-blocks/element -->'
call "$KEY_A" 42 ys-mcp__greenshift-block-update "{\"post_id\":$PAGE_ID,\"block_id\":\"gsbp-ysm0002\",\"markup\":\"$NEW_TITLE\",\"expected_hash\":\"$H1\"}"
H2=$(jstr content_hash)
check "block-update 只換一個區塊" "$(both "$(ok)" "$([ -n "$H2" ] && [ "$H2" != "$H1" ] && echo 1 || echo 0)")"
CONTENT=$(wpcli post get "$PAGE_ID" --field=post_content | tr -d '\r')
check "block-update 後新文字在、外層區段沒動" "$(case "$CONTENT" in *'"id":"gsbp-ysm0001"'*'（已改）'*) echo 1 ;; *) echo 0 ;; esac)"
call "$KEY_A" 43 ys-mcp__greenshift-block-update "{\"post_id\":$PAGE_ID,\"block_id\":\"gsbp-ysm0002\",\"markup\":\"$NEW_TITLE\",\"expected_hash\":\"$H1\"}"
check "block-update 用舊 hash → content_changed" "$(both "$(err)" "$(has 'content_changed')")"
STYLE_TITLE='<!-- wp:greenshift-blocks/element {\"id\":\"gsbp-ysm0002\",\"localId\":\"gsbp-ysm0002\",\"tag\":\"h2\",\"type\":\"text\",\"textContent\":\"x\"} -->\n<h2 style=\"color:red\">x</h2>\n<!-- /wp:greenshift-blocks/element -->'
call "$KEY_A" 44 ys-mcp__greenshift-block-update "{\"post_id\":$PAGE_ID,\"block_id\":\"gsbp-ysm0002\",\"markup\":\"$STYLE_TITLE\",\"expected_hash\":\"$H2\"}"
check "block-update 帶 style= → inline_style_rejected" "$(both "$(err)" "$(has 'inline_style_rejected')")"

TITLE_CSS2='.pg-ysmcptest-title{font-size:36px;line-height:1.3;margin-top:0;margin-bottom:20px;color:var(--wp--preset--color--palette-color-1, var(--theme-palette-color-1, #2872fa))}'
call "$KEY_A" 45 ys-mcp__greenshift-local-css-set "{\"post_id\":$PAGE_ID,\"classes\":[{\"name\":\"pg-ysmcptest-title\",\"css\":\"$TITLE_CSS2\",\"tag\":\"h2\"}],\"expected_hash\":\"$H2\",\"expected_css_hash\":\"$C1\"}"
H3=$(jstr content_hash)
C3=$(jstr css_hash)
check "local-css-set 修改 local 類別並掛到區塊" "$(both "$(ok)" "$(has '"attached_blocks":{"pg-ysmcptest-title":["gsbp-ysm0002"]}')")"
META_CSS=$(wpcli post meta get "$PAGE_ID" _gspb_post_css | tr -d '\r')
check "_gspb_post_css 局部修補（36px 在、32px 不在、hero 規則還在）" "$(case "$META_CSS" in *font-size:32px*) echo 0 ;; *pg-ysmcptest-hero*font-size:36px*) echo 1 ;; *) echo 0 ;; esac)"
call "$KEY_A" 46 ys-mcp__greenshift-local-css-audit "{\"post_id\":$PAGE_ID}"
check "local-css-audit：meta 與區塊一致" "$(both "$(ok)" "$(both "$(has '"missing_in_blocks":[]')" "$(has '"missing_in_meta":[]')")")"

echo "== 6. 全域類別：核准流程 =="
NOTE_CSS='.ys-mcp-test-note{display:block;padding:12px 16px;border-radius:8px;background-color:var(--wp--preset--color--palette-color-1, var(--theme-palette-color-1, #2872fa));color:var(--wp--preset--color--palette-color-8, var(--theme-palette-color-8, #ffffff))}'
UPSERT_ARGS="{\"value\":\"ys-mcp-test-note\",\"css\":\"$NOTE_CSS\",\"tag\":\"p\",\"expected_class_hash\":\"new\",\"expected_option_hash\":\"$OPT_HASH\"}"
call "$KEY_A" 50 ys-mcp__greenshift-class-upsert "$UPSERT_ARGS"
APPROVAL=$(printf '%s' "$LAST_BODY" | grep -o '核准單 #[0-9]*' | grep -o '[0-9]*' | head -1)
check "class-upsert 第一次 → 建核准單（#$APPROVAL）、沒有寫入" "$(both "$(err)" "$([ -n "$APPROVAL" ] && echo 1 || echo 0)")"
call "$KEY_A" 51 ys-mcp__greenshift-classes-list '{"prefix":"ys-mcp-test-"}'
check "核准前類別不存在" "$(has '"total":0')"
wpcli ys-mcp approval approve "$APPROVAL" >/dev/null
call "$KEY_A" 52 ys-mcp__greenshift-class-upsert "$(printf '%s' "$UPSERT_ARGS" | sed "s/}\$/,\"_ys_approval_id\":$APPROVAL}/")"
check "核准後相同參數重送 → 新增成功" "$(both "$(ok)" "$(has '"created":true')")"
call "$KEY_A" 53 ys-mcp__greenshift-class-upsert "$(printf '%s' "$UPSERT_ARGS" | sed "s/}\$/,\"_ys_approval_id\":$APPROVAL}/")"
check "同一張核准單再送 → 拒絕（一次性）" "$(err)"
call "$KEY_A" 54 ys-mcp__greenshift-class-get '{"value":"ys-mcp-test-note"}'
check "class-get 讀到新類別與 styleAttributes" "$(both "$(ok)" "$(has '"styleAttributes":{')")"

echo "== 7. 整頁替換（用上全域類別） =="
MARKUP2='<!-- wp:greenshift-blocks/element {\"id\":\"gsbp-ysm0001\",\"localId\":\"gsbp-ysm0001\",\"tag\":\"section\",\"type\":\"inner\",\"className\":\"pg-ysmcptest-hero\",\"metadata\":{\"name\":\"測試區段\"}} -->\n<section class=\"pg-ysmcptest-hero\"><!-- wp:greenshift-blocks/element {\"id\":\"gsbp-ysm0002\",\"localId\":\"gsbp-ysm0002\",\"tag\":\"h2\",\"type\":\"text\",\"textContent\":\"YS MCP 測試標題（已改）\",\"className\":\"pg-ysmcptest-title\"} -->\n<h2 class=\"pg-ysmcptest-title\">YS MCP 測試標題（已改）</h2>\n<!-- /wp:greenshift-blocks/element -->\n\n<!-- wp:greenshift-blocks/element {\"id\":\"gsbp-ysm0003\",\"localId\":\"gsbp-ysm0003\",\"tag\":\"p\",\"type\":\"text\",\"textContent\":\"這段用全域類別 ys-mcp-test-note。\",\"className\":\"ys-mcp-test-note\"} -->\n<p class=\"ys-mcp-test-note\">這段用全域類別 ys-mcp-test-note。</p>\n<!-- /wp:greenshift-blocks/element --></section>\n<!-- /wp:greenshift-blocks/element -->'
SCRIPT_MARKUP='<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph --><script>alert(1)</script>'
call "$KEY_A" 60 ys-mcp__greenshift-page-write "{\"post_id\":$PAGE_ID,\"markup\":\"$SCRIPT_MARKUP\",\"expected_hash\":\"$H3\"}"
check "page-write 帶 <script> → 拒收" "$(both "$(err)" "$(has 'script_rejected')")"
call "$KEY_A" 61 ys-mcp__greenshift-page-write "{\"post_id\":$PAGE_ID,\"markup\":\"$MARKUP2\",\"expected_hash\":\"$H3\"}"
H4=$(jstr content_hash)
REV=$(jnum revision_id)
check "page-write 成功、有 diff_summary（修訂版 #$REV）" "$(both "$(ok)" "$(has '"diff_summary"')")"
CONTENT=$(wpcli post get "$PAGE_ID" --field=post_content | tr -d '\r')
check "全域類別的 dynamicGClasses 由伺服器從 option 複製" "$(case "$CONTENT" in *'"value":"ys-mcp-test-note","type":"global"'*) echo 1 ;; *) echo 0 ;; esac)"
check "local 類別定義沿用舊內容（AI 沒重送）" "$(case "$CONTENT" in *'"value":"pg-ysmcptest-title","type":"local"'*) echo 1 ;; *) echo 0 ;; esac)"
REV_CSS=$(wpcli post meta get "$REV" _gspb_post_css | tr -d '\r')
check "修訂版帶 _gspb_post_css" "$(case "$REV_CSS" in *pg-ysmcptest-title*) echo 1 ;; *) echo 0 ;; esac)"
GLOBAL_KEYS=$(printf '%s' '<?php $k = apply_filters( "wp_post_revision_meta_keys", array(), "page" ); echo in_array( "_gspb_post_css", (array) $k, true ) ? "LEAK" : "CLEAN";' | wpphp | tr -d '\r')
check "一般請求的修訂版 meta 清單沒有 _gspb_post_css（$GLOBAL_KEYS）" "$([ "$GLOBAL_KEYS" = "CLEAN" ] && echo 1 || echo 0)"

echo "== 8. Rank Math =="
call "$KEY_A" 70 ys-mcp__rankmath-post-seo-get "{\"post_id\":$PAGE_ID}"
RH=$(jstr hash)
check "post-seo-get（來源 template）" "$(both "$(ok)" "$(has '"source":"template"')")"
call "$KEY_A" 71 ys-mcp__rankmath-post-seo-update "{\"post_id\":$PAGE_ID,\"title\":\"%title% 測試 %sep% %sitename%\",\"description\":\"YS MCP 測試描述\",\"focus_keywords\":[\"驗屋\",\"測試\"],\"expected_hash\":\"$RH\"}"
RH2=$(jstr hash)
check "post-seo-update 成功" "$(both "$(ok)" "$([ -n "$RH2" ] && echo 1 || echo 0)")"
TITLE_META=$(wpcli post meta get "$PAGE_ID" rank_math_title | tr -d '\r')
check "rank_math_title 保留變數（$TITLE_META）" "$([ "$TITLE_META" = "%title% 測試 %sep% %sitename%" ] && echo 1 || echo 0)"
call "$KEY_A" 72 ys-mcp__rankmath-post-indexing-update "{\"post_id\":$PAGE_ID,\"canonical_url\":\"https://evil.example/x\",\"expected_hash\":\"$RH2\"}"
check "canonical 指向別站 → 拒絕" "$(err)"
call "$KEY_A" 73 ys-mcp__rankmath-post-indexing-update "{\"post_id\":$PAGE_ID,\"robots\":[\"noindex\",\"nofollow\"],\"expected_hash\":\"$RH2\"}"
check "測試草稿設 noindex 成功" "$(both "$(ok)" "$(has '"robots":["noindex","nofollow"]')")"
if [ -n "$FRONT_PAGE_ID" ]; then
	FP_BEFORE=$(wpcli post meta list "$FRONT_PAGE_ID" --keys=rank_math_robots --format=count | tr -d '\r')
	call "$KEY_A" 74 ys-mcp__rankmath-post-seo-get "{\"post_id\":$FRONT_PAGE_ID}"
	FH=$(jstr hash)
	call "$KEY_A" 75 ys-mcp__rankmath-post-indexing-update "{\"post_id\":$FRONT_PAGE_ID,\"robots\":[\"noindex\"],\"expected_hash\":\"$FH\"}"
	FP_AFTER=$(wpcli post meta list "$FRONT_PAGE_ID" --keys=rank_math_robots --format=count | tr -d '\r')
	check "首頁 noindex → 拒絕、首頁 meta 沒變（$FP_BEFORE → $FP_AFTER）" "$(both "$(err)" "$([ "$FP_BEFORE" = "$FP_AFTER" ] && echo 1 || echo 0)")"
fi
call "$KEY_A" 76 ys-mcp__rankmath-post-schema-get "{\"post_id\":$PAGE_ID}"
SH=$(jstr hash)
check "post-schema-get（0 筆）" "$(both "$(ok)" "$(has '"count":0')")"
call "$KEY_A" 77 ys-mcp__rankmath-post-schema-update "{\"post_id\":$PAGE_ID,\"type\":\"FAQPage\",\"data\":{\"mainEntity\":[{\"@type\":\"Question\",\"name\":\"測試問題\",\"acceptedAnswer\":{\"@type\":\"Answer\",\"text\":\"測試回答\"}}]},\"expected_hash\":\"$SH\"}"
check "post-schema-update 新增 FAQPage" "$(both "$(ok)" "$(has 'FAQPage')")"
call "$KEY_A" 78 ys-mcp__rankmath-post-schema-get "{\"post_id\":$PAGE_ID}"
check "post-schema-get 讀回 1 筆、是主要" "$(both "$(has '"count":1')" "$(has '"is_primary":true')")"

echo "== 9. 編輯帳號（E）被權限擋 =="
wpcli ys-mcp grant set "$AGENT_E" --pack=greenshift >/dev/null
wpcli ys-mcp grant set "$AGENT_E" --pack=rankmath >/dev/null
wpcli ys-mcp grant set "$AGENT_E" ys-mcp/greenshift-class-upsert ys-mcp/rankmath-post-indexing-update --mode=auto >/dev/null
rpc "$KEY_E" '{"jsonrpc":"2.0","id":80,"method":"tools/list"}'
check "E 的 tools/list 不列 class-upsert（編輯沒有 edit_theme_options）" "$(both "$(has 'ys-mcp__greenshift-page-read')" "$(hasnt 'ys-mcp__greenshift-class-upsert')")"
call "$KEY_E" 81 ys-mcp__greenshift-class-upsert "{\"value\":\"ys-mcp-test-editor\",\"css\":\".ys-mcp-test-editor{display:block}\",\"expected_class_hash\":\"new\",\"expected_option_hash\":\"x\"}"
check "E 呼叫 class-upsert → 拒絕" "$(err)"
call "$KEY_E" 82 ys-mcp__rankmath-post-seo-get "{\"post_id\":$PAGE_ID}"
EH=$(jstr hash)
call "$KEY_E" 83 ys-mcp__rankmath-post-indexing-update "{\"post_id\":$PAGE_ID,\"robots\":[\"index\"],\"expected_hash\":\"$EH\"}"
check "E 改索引設定 → 缺 rank_math_onpage_advanced" "$(both "$(err)" "$(has 'rank_math_onpage_advanced')")"
call "$KEY_E" 84 ys-mcp__greenshift-page-read "{\"post_id\":$PAGE_ID}"
check "E 可以讀測試草稿（edit_post 通過）" "$(ok)"
call "$KEY_E" 85 ys-mcp__ys-components-plugin-files "{\"plugin\":\"$COMP_PLUGIN\"}"
check "E 沒授權 ys-components → 拒絕" "$(err)"

echo "== 10. 稽核 =="
AUD=$(wpcli ys-mcp audit list --agent="$AGENT_A" --limit=300 --format=csv)
check "稽核有 greenshift-page-create success" "$(echo "$AUD" | grep 'greenshift-page-create' | grep -q ',success,' && echo 1 || echo 0)"
check "稽核有 class-upsert pending" "$(echo "$AUD" | grep 'greenshift-class-upsert' | grep -q ',pending,' && echo 1 || echo 0)"
AUDE=$(wpcli ys-mcp audit list --agent="$AGENT_E" --limit=100 --format=csv)
check "稽核有 E 的 forbidden" "$(echo "$AUDE" | grep -q 'forbidden' && echo 1 || echo 0)"

echo
echo "測試草稿 ID：$PAGE_ID　核准單：$APPROVAL"

if [ "$CLEANUP" = "1" ]; then
	echo "== 11. 清理 =="
	[ -n "$PAGE_ID" ] && wpcli post delete "$PAGE_ID" --force >/dev/null
	LEFT=$(wpcli post list --post_type=any --post_status=any --s=ysmcptest --format=count | tr -d '\r')
	check "測試草稿（含修訂版）已刪（剩 $LEFT）" "$([ "$LEFT" = "0" ] && echo 1 || echo 0)"
	if grep -q '^ABSENT' "$BACKUP_DIR/gspb_global_settings.before.txt"; then
		wpcli option delete gspb_global_settings >/dev/null
	else
		# 只拿掉 ys-mcp-test-* 條目，其他照舊；值與開始前不同時再用本機備份整份寫回。
		B64=$(cut -d' ' -f3 "$BACKUP_DIR/gspb_global_settings.before.txt")
		printf '%s' "<?php
global \$wpdb;
\$orig = base64_decode( '$B64' );
\$wpdb->update( \$wpdb->options, array( 'option_value' => \$orig ), array( 'option_name' => 'gspb_global_settings' ) );
wp_cache_delete( 'gspb_global_settings', 'options' );
wp_cache_delete( 'alloptions', 'options' );
echo 'RESTORED';" | wpphp >/dev/null
	fi
	printf '%s' '<?php
global $wpdb;
$v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", "gspb_global_settings" ) );
echo null === $v ? "ABSENT" : "PRESENT " . md5( $v );
' | wpphp > "$TMP_DIR/gs_after.txt"
	GS_AFTER=$(cat "$TMP_DIR/gs_after.txt" | tr -d '\r')
	check "GreenShift 全域設定回到開始前（$GS_BEFORE → $GS_AFTER）" "$([ "$GS_BEFORE" = "$GS_AFTER" ] && echo 1 || echo 0)"
fi

echo "結果：PASS $PASS　FAIL $FAIL"
[ "$FAIL" -eq 0 ]
