#!/bin/bash
# YS MCP：multilingual 工具包 DEV 實測（本機 curl 打 DEV 的 MCP 端點；授權、核准、資料庫讀回經 ssh 跑 wp-cli）
#
# 前置（呼叫端建立，測完由呼叫端清理）：
# - 兩個代理：A 綁管理員、E 綁編輯，都還沒授權 multilingual 工具。
# - 一篇已發佈的測試頁（PAGE_ID／PAGE_SLUG），內文至少四段，分別以「ysmcptest 甲段」「ysmcptest 乙段」「ysmcptest 丙段」
#   「ysmcptest 丁段」開頭；一篇草稿測試頁（DRAFT_ID）。
# - TYPE_PT：沒有已發佈內容的公開內容類型（測類型規則用，預設 gspbstylebook）。
#
#   URL=https://<DEV 站>/wp-json/ys-mcp/v1/mcp FRONT=https://<DEV 站>/ \
#   WP_SSH='ssh -o BatchMode=yes <ssh 主機別名>' WP_SU_USER=<站台帳號（選填）> WP_PATH=<站台根目錄> \
#   KEY_A=… AGENT_A=… KEY_E=… AGENT_E=… PAGE_ID=… PAGE_SLUG=… DRAFT_ID=… bash tests/dev-smoke-p3c.sh
#
# 會暫時改 ys-translatepress-addons 的設定（seo_slug_enabled、module_status、ai_provider、類型規則兩個鍵），
# 開始前先備份這些鍵，結束（含中途失敗）一律還原並比對整張設定表。AI 段落用 ys-tp 內建的 mock 供應商，不呼叫外部 API。
# 每項印 PASS／FAIL，最後印總數；有 FAIL 就以 1 結束。

set -u
: "${URL:?請先設定這個環境變數（用法見檔頭）}" "${FRONT:?請先設定這個環境變數（用法見檔頭）}" "${WP_SSH:?請先設定這個環境變數（用法見檔頭）}" "${WP_PATH:?請先設定這個環境變數（用法見檔頭）}" "${KEY_A:?請先設定這個環境變數（用法見檔頭）}" "${AGENT_A:?請先設定這個環境變數（用法見檔頭）}" "${KEY_E:?請先設定這個環境變數（用法見檔頭）}" "${AGENT_E:?請先設定這個環境變數（用法見檔頭）}" "${PAGE_ID:?請先設定這個環境變數（用法見檔頭）}" "${PAGE_SLUG:?請先設定這個環境變數（用法見檔頭）}" "${DRAFT_ID:?請先設定這個環境變數（用法見檔頭）}"
TYPE_PT="${TYPE_PT:-gspbstylebook}"

PASS=0
FAIL=0
LAST_CODE=''
LAST_BODY=''
TMP_DIR="${TMP_DIR:-$(mktemp -d)}"

remote() { # 從 stdin 讀 bash 腳本，在站台根目錄執行
	if [ -n "${WP_SU_USER:-}" ]; then
		$WP_SSH "su -s /bin/bash $WP_SU_USER -c 'cd $WP_PATH && bash -s'" 2>&1 | grep -v 'Colors.php'
	else
		$WP_SSH "cd '$WP_PATH' && bash -s" 2>&1 | grep -v 'Colors.php'
	fi
}
wpcli() { printf 'wp %s\n' "$*" | remote; }
sql() { printf 'wp db query %q --skip-column-names\n' "$1" | remote | tr -d '\r'; }

rpc() { # rpc <key> <json>
	printf '%s' "$2" > "$TMP_DIR/request.json"
	LAST_CODE=$(curl -sS --max-time 90 -o "$TMP_DIR/body" -w '%{http_code}' -X POST "$URL" \
		-H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' -H 'MCP-Protocol-Version: 2025-11-25' \
		-H "Authorization: Bearer $1" --data-binary @"$TMP_DIR/request.json")
	LAST_BODY=$(cat "$TMP_DIR/body")
}
call() { rpc "$1" "{\"jsonrpc\":\"2.0\",\"id\":$2,\"method\":\"tools/call\",\"params\":{\"name\":\"$3\",\"arguments\":$4}}"; }
front() { # front <路徑> → LAST_CODE、LAST_BODY（加亂數參數避開頁面快取，不跟隨重導）
	LAST_CODE=$(curl -sS --max-time 30 -o "$TMP_DIR/front" -w '%{http_code}' "${FRONT}$1?ysmcptest=$RANDOM$RANDOM")
	LAST_BODY=$(cat "$TMP_DIR/front")
}

check() {
	if [ "$2" = "1" ]; then
		PASS=$((PASS + 1)); echo "PASS  $1"
	else
		FAIL=$((FAIL + 1)); echo "FAIL  $1"; echo "      HTTP $LAST_CODE  ${LAST_BODY:0:700}"
	fi
}
has() { case "$LAST_BODY" in *"$1"*) echo 1 ;; *) echo 0 ;; esac; }
hasnt() { case "$LAST_BODY" in *"$1"*) echo 0 ;; *) echo 1 ;; esac; }
both() { [ "$1" = "1" ] && [ "$2" = "1" ] && echo 1 || echo 0; }
ok() { both "$(has '"isError":false')" "$(has "$1")"; }
err() { both "$(has '"isError":true')" "$(has "$1")"; }
approval_no() { printf '%s' "$LAST_BODY" | grep -o '核准單 #[0-9]*' | grep -o '[0-9]*' | head -1; }
oid_of() { printf '%s' "$LAST_BODY" | grep -o "\"original_id\":[0-9]*,\"original\":\"$1" | grep -o '[0-9]*' | head -1; }

ML="ys-mcp__multilingual"
PREFIX=$(wpcli db prefix | tr -d '\r')
STP="${PREFIX}ys_tp_settings"
DICT_JA="${PREFIX}trp_dictionary_zh_tw_ja"
DICT_EN="${PREFIX}trp_dictionary_zh_tw_en_us"

# ── 暫改設定的備份與還原 ──────────────────────────────
TOUCH_KEYS="seo_slug_enabled module_status ai_provider content_pt_${TYPE_PT} content_pt_hide_${TYPE_PT}_ja"
declare -A ORIG
for k in $TOUCH_KEYS; do
	v=$(sql "SELECT HEX(setting_val) FROM $STP WHERE setting_key='$k'")
	ORIG[$k]="${v:-ABSENT}"
done
settings_digest() { sql "SELECT MD5(GROUP_CONCAT(CONCAT(setting_key,'=',HEX(setting_val)) ORDER BY setting_key SEPARATOR ';')) FROM $STP"; }
SETTINGS_BEFORE=$(settings_digest)
set_stp() { # set_stp <鍵> <字串值>
	local hex
	hex=$(printf '%s' "$2" | od -An -tx1 | tr -d ' \n')
	sql "INSERT INTO $STP (setting_key, setting_val) VALUES ('$1', UNHEX('$hex')) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)" >/dev/null
}
restore_key() { # restore_key <鍵>：還原成開始前的原值（原本沒有就刪掉）
	if [ "${ORIG[$1]}" = "ABSENT" ]; then
		sql "DELETE FROM $STP WHERE setting_key='$1'" >/dev/null
	else
		sql "INSERT INTO $STP (setting_key, setting_val) VALUES ('$1', UNHEX('${ORIG[$1]}')) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)" >/dev/null
	fi
}
RESTORED=0
restore_settings() {
	[ "$RESTORED" = "1" ] && return
	RESTORED=1
	for k in $TOUCH_KEYS; do
		restore_key "$k"
	done
	printf '%s\n' "wp eval 'do_action( \"ys_tp_settings_saved\", [ \"content_pt_${TYPE_PT}\", \"content_pt_hide_${TYPE_PT}_ja\", \"seo_slug_enabled\" ] );'" | remote >/dev/null
	wpcli post meta delete "$PAGE_ID" "_ys_tp_slug_ja" >/dev/null 2>&1
	sql "DELETE FROM ${PREFIX}options WHERE option_name LIKE '\\_transient%ys\\_tp\\_slugmap\\_%'" >/dev/null
}
trap restore_settings EXIT

# 既有資料指紋：開始前就存在、且不屬於測試頁的字典列；其他文章的 ys-tp meta。
MINE="SELECT original_id FROM ${PREFIX}trp_original_meta WHERE meta_key='post_parent_id' AND meta_value='$PAGE_ID'"
fingerprint() {
	sql "SELECT CONCAT_WS(' ',
		(SELECT SUM(CRC32(CONCAT_WS('|',id,original,IFNULL(translated,'~'),status,block_type,IFNULL(original_id,0)))) FROM $DICT_JA WHERE id <= $MAX_JA AND IFNULL(original_id,0) NOT IN ($MINE)),
		(SELECT SUM(CRC32(CONCAT_WS('|',id,original,IFNULL(translated,'~'),status,block_type,IFNULL(original_id,0)))) FROM $DICT_EN WHERE id <= $MAX_EN AND IFNULL(original_id,0) NOT IN ($MINE)),
		(SELECT SUM(CRC32(CONCAT_WS('|',meta_id,post_id,meta_key,meta_value))) FROM ${PREFIX}postmeta WHERE meta_key LIKE '\\_ys\\_tp\\_%' AND post_id <> $PAGE_ID))"
}
MAX_JA=$(sql "SELECT COALESCE(MAX(id),0) FROM $DICT_JA")
MAX_EN=$(sql "SELECT COALESCE(MAX(id),0) FROM $DICT_EN")
FP_BEFORE=$(fingerprint)
AUDIT_START=$(sql "SELECT COALESCE(MAX(id),0) FROM ${PREFIX}ys_mcp_audit")

echo "== 1. 依賴、註冊與授權 =="
TOOLS=$(wpcli ys-mcp tools --format=csv)
for t in languages-list post-strings-get strings-search translations-update post-discover post-visibility-get post-visibility-set type-rules-set; do
	check "已註冊 multilingual-$t" "$(echo "$TOOLS" | grep -q "^ys-mcp/multilingual-$t," && echo 1 || echo 0)"
done
check "slug 翻譯關著 → slug-get 不註冊" "$(echo "$TOOLS" | grep -q 'multilingual-slug-get' && echo 0 || echo 1)"
check "AI 模組關著 → ai-translate-* 不註冊" "$(echo "$TOOLS" | grep -q 'multilingual-ai-translate' && echo 0 || echo 1)"
check "type-rules-set 為 destructive、預設要核准" "$(echo "$TOOLS" | grep -q '^ys-mcp/multilingual-type-rules-set,.*,destructive,approval,' && echo 1 || echo 0)"
rpc "$KEY_A" '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
check "授權前 A 的 tools/list 沒有 multilingual 工具" "$(hasnt 'multilingual')"
call "$KEY_A" 2 "$ML-languages-list" '{}'
check "授權前呼叫 → 沒有被授權" "$(err '沒有被授權')"
wpcli ys-mcp grant set "$AGENT_A" --pack=multilingual >/dev/null
rpc "$KEY_A" '{"jsonrpc":"2.0","id":3,"method":"tools/list"}'
N=$(printf '%s' "$LAST_BODY" | grep -o '"name":"ys-mcp__multilingual-' | wc -l | tr -d ' ')
check "授權後 A 的 tools/list 有 8 個 multilingual 工具（實際 $N）" "$([ "$N" = "8" ] && echo 1 || echo 0)"
check "type-rules-set 帶核准參數 _ys_approval_id" "$(has '_ys_approval_id')"
rpc "$KEY_A" '{"jsonrpc":"2.0","id":4,"method":"prompts/list"}'
check "prompts/list 有 multilingual 指引" "$(has 'guide-multilingual')"
rpc "$KEY_A" '{"jsonrpc":"2.0","id":5,"method":"resources/read","params":{"uri":"ys-mcp://guides/multilingual"}}'
check "resources/read multilingual 指引" "$(both "$(has 'text/markdown')" "$(has 'post-discover')")"
call "$KEY_E" 6 "$ML-languages-list" '{}'
check "E 未授權 → 沒有被授權" "$(err '沒有被授權')"
wpcli ys-mcp grant set "$AGENT_E" --pack=multilingual >/dev/null
rpc "$KEY_E" '{"jsonrpc":"2.0","id":7,"method":"tools/list"}'
check "E 授權後 tools/list 仍看不到（編輯沒有 TP 翻譯權限 manage_options）" "$(hasnt 'multilingual')"
call "$KEY_E" 8 "$ML-languages-list" '{}'
check "E 呼叫 languages-list → 權限不足（manage_options）" "$(err 'manage_options')"
call "$KEY_E" 9 "$ML-translations-update" '{"language":"ja","items":[{"original_id":1,"translated":"x","expected_translated":""}]}'
check "E 呼叫 translations-update → 權限不足" "$(err 'manage_options')"
call "$KEY_E" 10 "$ML-post-visibility-set" "{\"post_id\":$PAGE_ID,\"mode\":\"all\",\"expected_mode\":\"inherit\",\"expected_list\":[]}"
check "E 呼叫 post-visibility-set → 權限不足" "$(err 'manage_options')"

echo "== 2. languages-list =="
call "$KEY_A" 20 "$ML-languages-list" '{}'
check "預設語言 zh_TW、有 ja 與 en_US" "$(both "$(ok '"default":"zh_TW"')" "$(both "$(has '"code":"ja"')" "$(has '"code":"en_US"')")")"
check "字典表存在、有翻譯比例" "$(both "$(has '"dictionary_exists":true')" "$(has 'translated_ratio')")"
check "回 ys-tp 模組開關與內容類型規則" "$(both "$(has '"content_rules":true')" "$(has '"content_types"')")"
check "沒有 AI 供應商 → source none（不回金鑰）" "$(both "$(has '"ai_provider":{"source":"none"}')" "$(hasnt 'ai_key')")"

echo "== 3. 偵測與讀字串 =="
call "$KEY_A" 30 "$ML-post-strings-get" "{\"post_id\":$DRAFT_ID,\"language\":\"ja\"}"
check "草稿頁沒偵測過 → discovered:false" "$(ok '"discovered":false')"
call "$KEY_A" 31 "$ML-post-discover" "{\"post_id\":$DRAFT_ID}"
check "post-discover 草稿 → not_published" "$(err '還沒發佈')"
call "$KEY_A" 32 "$ML-post-discover" "{\"post_id\":$PAGE_ID}"
check "post-discover 已發佈頁 → ja、en_US 都 HTTP 200" "$(both "$(ok '"language":"ja"')" "$([ "$(printf '%s' "$LAST_BODY" | grep -o '"http_status":200' | wc -l | tr -d ' ')" -ge 2 ] && echo 1 || echo 0)")"
check "post-discover 後字串數 ≥ 4" "$(printf '%s' "$LAST_BODY" | grep -o '"strings_after":[0-9]*' | grep -o '[0-9]*$' | awk '{print ($1>=4)?1:0}' | head -1)"
call "$KEY_A" 33 "$ML-post-strings-get" "{\"post_id\":$PAGE_ID,\"language\":\"ja\"}"
OID_A=$(oid_of 'ysmcptest 甲段'); OID_B=$(oid_of 'ysmcptest 乙段'); OID_C=$(oid_of 'ysmcptest 丙段'); OID_D=$(oid_of 'ysmcptest 丁段')
check "post-strings-get 讀到四段（甲 $OID_A 乙 $OID_B 丙 $OID_C 丁 $OID_D）" "$(both "$(ok '"discovered":true')" "$([ -n "$OID_A" ] && [ -n "$OID_B" ] && [ -n "$OID_C" ] && [ -n "$OID_D" ] && echo 1 || echo 0)")"
call "$KEY_A" 34 "$ML-post-strings-get" "{\"post_id\":$PAGE_ID,\"language\":\"en_us\"}"
check "語言代碼大小寫不對 → 拒絕（schema 或 language_not_published）" "$(has '"isError":true')"
call "$KEY_A" 35 "$ML-post-strings-get" "{\"post_id\":999999999,\"language\":\"ja\"}"
check "不存在的文章 → 找不到" "$(err '找不到')"
call "$KEY_A" 36 "$ML-strings-search" '{"language":"ja","query":"ysmcptest 乙段"}'
check "strings-search 找到乙段且帶 post_ids [$PAGE_ID]" "$(both "$(ok "\"original_id\":$OID_B")" "$(has "\"post_ids\":[$PAGE_ID]")")"

echo "== 4. 寫譯文 =="
JA1='ysmcptest 乙段（日本語訳）P3C'
JA2='ysmcptest 乙段・日本語レビュー済み P3C'
EN1='ysmcptest Paragraph B English P3C'
call "$KEY_A" 40 "$ML-translations-update" "{\"language\":\"ja\",\"items\":[{\"original_id\":$OID_B,\"translated\":\"$JA1\",\"expected_translated\":\"\"}]}"
check "translations-update ja 寫入 1 筆、status 1（機器翻譯）" "$(both "$(ok '"written":1')" "$(has '"status":1')")"
call "$KEY_A" 41 "$ML-translations-update" "{\"language\":\"ja\",\"items\":[{\"original_id\":$OID_B,\"translated\":\"x\",\"expected_translated\":\"\"}]}"
check "expected_translated 不符 → skipped_conflicts、沒寫" "$(both "$(ok '"written":0')" "$(has "\"skipped_conflicts\":[{\"original_id\":$OID_B")")"
call "$KEY_A" 42 "$ML-translations-update" "{\"language\":\"ja\",\"items\":[{\"original_id\":$OID_B,\"translated\":\"$JA2\",\"expected_translated\":\"$JA1\",\"reviewed\":true}]}"
check "reviewed=true → status 2（人工審過）" "$(both "$(ok '"written":1')" "$(has '"status":2')")"
call "$KEY_A" 43 "$ML-translations-update" "{\"language\":\"en_US\",\"items\":[{\"original_id\":$OID_B,\"translated\":\"$EN1\",\"expected_translated\":\"\"}]}"
check "translations-update en_US 寫入 1 筆" "$(ok '"written":1')"
call "$KEY_A" 44 "$ML-translations-update" '{"language":"ja","items":[{"original_id":999999999,"translated":"x","expected_translated":""}]}'
check "不存在的 original_id → 該筆 original_not_found" "$(ok 'original_not_found')"
call "$KEY_A" 45 "$ML-translations-update" "{\"language\":\"ja\",\"items\":[{\"original_id\":$OID_A,\"translated\":\"<script>alert(1)</script>\",\"expected_translated\":\"\"}]}"
check "譯文只有 script → translation_rejected" "$(ok 'translation_rejected')"
ROW=$(sql "SELECT CONCAT(status,'|',translated) FROM $DICT_JA WHERE original_id=$OID_B ORDER BY id DESC LIMIT 1")
check "資料庫讀回 ja：$ROW" "$([ "$ROW" = "2|$JA2" ] && echo 1 || echo 0)"
call "$KEY_A" 46 "$ML-post-strings-get" "{\"post_id\":$PAGE_ID,\"language\":\"ja\",\"status\":[2]}"
check "post-strings-get status [2] 只回人工審過的乙段" "$(both "$(ok "$JA2")" "$(hasnt 'ysmcptest 甲段')")"
front "ja/$PAGE_SLUG/"
check "前台 /ja/ 看得到日文譯文（HTTP $LAST_CODE）" "$(both "$([ "$LAST_CODE" = "200" ] && echo 1 || echo 0)" "$(has "$JA2")")"
front "en/$PAGE_SLUG/"
check "前台 /en/ 看得到英文譯文" "$(has "$EN1")"
front "$PAGE_SLUG/"
check "前台預設語言仍是原文" "$(both "$(has 'ysmcptest 乙段：第二段落')" "$(hasnt "$JA2")")"

echo "== 5. 逐篇語言可見度 =="
call "$KEY_A" 50 "$ML-post-visibility-get" "{\"post_id\":$PAGE_ID}"
check "visibility-get：inherit、各語言都沒隱藏" "$(both "$(ok '"mode":"inherit"')" "$(hasnt '"hidden":true')")"
call "$KEY_A" 51 "$ML-post-visibility-set" "{\"post_id\":$PAGE_ID,\"mode\":\"exclude\",\"list\":[\"en_US\"],\"expected_mode\":\"inherit\",\"expected_list\":[]}"
check "visibility-set exclude [en_US] 成功" "$(both "$(ok '"mode":"exclude"')" "$(printf '%s' "$LAST_BODY" | grep -o '"code":"en_US"[^}]*}' | head -1 | grep -q '"hidden":true' && echo 1 || echo 0)")"
check "meta 寫入 exclude" "$([ "$(wpcli post meta get "$PAGE_ID" _ys_tp_content_lang_mode | tr -d '\r')" = "exclude" ] && echo 1 || echo 0)"
call "$KEY_A" 52 "$ML-post-visibility-set" "{\"post_id\":$PAGE_ID,\"mode\":\"all\",\"expected_mode\":\"inherit\",\"expected_list\":[]}"
check "expected 不符 → visibility_conflict" "$(err 'expected 不同')"
call "$KEY_A" 53 "$ML-post-visibility-set" "{\"post_id\":$PAGE_ID,\"mode\":\"exclude\",\"list\":[\"en_us\"],\"expected_mode\":\"exclude\",\"expected_list\":[\"en_US\"]}"
check "list 大小寫不符 → 拒絕" "$(has '"isError":true')"
front "en/$PAGE_SLUG/"
check "前台 /en/ 被隱藏 → 302（實際 $LAST_CODE）" "$([ "$LAST_CODE" = "302" ] && echo 1 || echo 0)"
front "ja/$PAGE_SLUG/"
check "前台 /ja/ 仍 200" "$([ "$LAST_CODE" = "200" ] && echo 1 || echo 0)"
call "$KEY_A" 54 "$ML-post-visibility-set" "{\"post_id\":$PAGE_ID,\"mode\":\"include\",\"list\":[\"ja\"],\"expected_mode\":\"exclude\",\"expected_list\":[\"en_US\"]}"
check "include [ja]（預設語言也隱藏）成功並警告" "$(both "$(ok '"mode":"include"')" "$(has '預設語言')")"
front "$PAGE_SLUG/"
check "前台預設語言被隱藏 → 302（實際 $LAST_CODE）" "$([ "$LAST_CODE" = "302" ] && echo 1 || echo 0)"
call "$KEY_A" 55 "$ML-post-visibility-set" "{\"post_id\":$PAGE_ID,\"mode\":\"inherit\",\"expected_mode\":\"include\",\"expected_list\":[\"ja\"]}"
check "還原 inherit 成功" "$(ok '"mode":"inherit"')"
check "還原後兩個 meta 都刪掉" "$([ "$(sql "SELECT COUNT(*) FROM ${PREFIX}postmeta WHERE post_id=$PAGE_ID AND meta_key IN ('_ys_tp_content_lang_mode','_ys_tp_content_lang_list')")" = "0" ] && echo 1 || echo 0)"
front "en/$PAGE_SLUG/"
check "還原後前台 /en/ 回 200" "$([ "$LAST_CODE" = "200" ] && echo 1 || echo 0)"
front "$PAGE_SLUG/"
check "還原後前台預設語言回 200" "$([ "$LAST_CODE" = "200" ] && echo 1 || echo 0)"

echo "== 6. 類型規則（破壞性、核准） =="
SET_TYPE="{\"post_type\":\"$TYPE_PT\",\"apply_rules\":true,\"hide\":{\"ja\":true},\"expected\":{\"apply_rules\":false,\"hide\":{\"ja\":false}}}"
call "$KEY_A" 60 "$ML-type-rules-set" "$SET_TYPE"
T1=$(approval_no)
check "type-rules-set 建核准單（#$T1）" "$(both "$(has '"isError":true')" "$([ -n "$T1" ] && echo 1 || echo 0)")"
check "核准前設定沒變" "$([ -z "$(sql "SELECT setting_val FROM $STP WHERE setting_key='content_pt_hide_${TYPE_PT}_ja'")" ] && echo 1 || echo 0)"
wpcli ys-mcp approval approve "$T1" >/dev/null
call "$KEY_A" 61 "$ML-type-rules-set" "${SET_TYPE%\}},\"_ys_approval_id\":$T1}"
check "核准後重送 → 執行成功" "$(both "$(ok '"apply_rules":true')" "$(has '"changed_keys"')")"
call "$KEY_A" 62 "$ML-languages-list" '{}'
SEG=$(printf '%s' "$LAST_BODY" | grep -o "\"post_type\":\"$TYPE_PT\",[^}]*}" | head -1)
check "languages-list 讀回 $TYPE_PT 套用規則且 ja 隱藏（$SEG）" "$(case "$SEG" in *'"apply_rules":true'*'"ja":true'*) echo 1 ;; *) echo 0 ;; esac)"
check "設定表讀回 content_pt_hide_${TYPE_PT}_ja=1" "$([ "$(sql "SELECT setting_val FROM $STP WHERE setting_key='content_pt_hide_${TYPE_PT}_ja'")" = "1" ] && echo 1 || echo 0)"
wpcli ys-mcp grant set "$AGENT_A" ys-mcp/multilingual-type-rules-set --mode=auto >/dev/null
call "$KEY_A" 63 "$ML-type-rules-set" "$SET_TYPE"
check "改成自動後 expected 不符 → type_rules_conflict" "$(err 'expected 不同')"
call "$KEY_A" 64 "$ML-type-rules-set" "{\"post_type\":\"$TYPE_PT\",\"apply_rules\":false,\"hide\":{\"ja\":false},\"expected\":{\"apply_rules\":true,\"hide\":{\"ja\":true}}}"
check "改回原值成功" "$(ok '"apply_rules":false')"
call "$KEY_A" 65 "$ML-type-rules-set" "{\"post_type\":\"attachment\",\"apply_rules\":true,\"expected\":{\"apply_rules\":false}}"
check "不能設的類型（attachment）→ 拒絕" "$(has '"isError":true')"
wpcli ys-mcp grant set "$AGENT_A" ys-mcp/multilingual-type-rules-set --mode=approval >/dev/null

echo "== 7. slug-get（暫時打開 slug 翻譯） =="
call "$KEY_A" 70 "$ML-slug-get" "{\"post_id\":$PAGE_ID}"
check "slug 翻譯關著 → 工具不存在（-32602）" "$(has '-32602')"
set_stp seo_slug_enabled 1
wpcli post meta update "$PAGE_ID" _ys_tp_slug_ja ysmcptest-p3c-ja-slug >/dev/null
check "打開後 slug-get 註冊" "$(wpcli ys-mcp tools --format=csv | grep -q '^ys-mcp/multilingual-slug-get,' && echo 1 || echo 0)"
wpcli ys-mcp grant set "$AGENT_A" ys-mcp/multilingual-slug-get >/dev/null
call "$KEY_A" 71 "$ML-slug-get" "{\"post_id\":$PAGE_ID}"
check "slug-get 讀到 ja slug 與網址" "$(both "$(ok '"slug":"ysmcptest-p3c-ja-slug"')" "$(has '/ja/ysmcptest-p3c-ja-slug')")"
call "$KEY_A" 72 "$ML-slug-get" "{\"post_id\":$PAGE_ID,\"term_id\":1}"
check "post_id 與 term_id 同時帶 → 拒絕" "$(err '二選一')"
restore_key seo_slug_enabled
wpcli post meta delete "$PAGE_ID" _ys_tp_slug_ja >/dev/null
check "關回後 slug-get 不註冊" "$(wpcli ys-mcp tools --format=csv | grep -q 'multilingual-slug-get' && echo 0 || echo 1)"

echo "== 8. AI 翻譯（暫時打開 ys-tp AI 模組＋mock 供應商） =="
set_stp module_status '{"seo":true,"ai_translate":true}'
set_stp ai_provider mock
TOOLS=$(wpcli ys-mcp tools --format=csv)
check "AI 工具註冊（estimate＋post）" "$(both "$(echo "$TOOLS" | grep -q '^ys-mcp/multilingual-ai-translate-estimate,.*,read,' && echo 1 || echo 0)" "$(echo "$TOOLS" | grep -q '^ys-mcp/multilingual-ai-translate-post,.*,destructive,approval（永遠）,' && echo 1 || echo 0)")"
wpcli ys-mcp grant set "$AGENT_A" ys-mcp/multilingual-ai-translate-estimate ys-mcp/multilingual-ai-translate-post --mode=auto >/dev/null
check "ai-translate-post 不能改成自動（grant list 仍是 approval）" "$(wpcli ys-mcp grant list "$AGENT_A" --format=csv | grep -q '^ys-mcp/multilingual-ai-translate-post,.*,approval,' && echo 1 || echo 0)"
call "$KEY_A" 80 "$ML-ai-translate-estimate" "{\"post_id\":$PAGE_ID,\"language\":\"ja\",\"include_shared\":false}"
EST=$(printf '%s' "$LAST_BODY" | grep -o '"strings":[0-9]*' | grep -o '[0-9]*$' | head -1)
check "估價：mock 供應商、要翻 $EST 筆（甲丙丁；乙已人工審過不翻）" "$(both "$(ok '"id":"mock"')" "$([ "$EST" = "3" ] && echo 1 || echo 0)")"
check "估價不回金鑰" "$(hasnt 'ai_key')"
# 開單前驗證（ys_validate）：expected_strings 太小（現在要翻的超過它的 110%）直接被拒，不開核准單。
APS_BEFORE=$(sql "SELECT COUNT(*) FROM ${PREFIX}ys_mcp_approvals WHERE agent_id=$AGENT_A AND ability='ys-mcp/multilingual-ai-translate-post'")
call "$KEY_A" 81 "$ML-ai-translate-post" "{\"post_id\":$PAGE_ID,\"language\":\"ja\",\"include_shared\":false,\"expected_strings\":1}"
T2=$(approval_no)
check "expected_strings 太小 → 直接拒絕（110%），回覆沒有核准單號" "$(both "$(err '110%')" "$([ -z "$T2" ] && echo 1 || echo 0)")"
check "被拒時資料表沒有新的核准單" "$([ "$(sql "SELECT COUNT(*) FROM ${PREFIX}ys_mcp_approvals WHERE agent_id=$AGENT_A AND ability='ys-mcp/multilingual-ai-translate-post'")" = "$APS_BEFORE" ] && echo 1 || echo 0)"
check "被拒後沒有任何 [JA] 譯文" "$([ "$(sql "SELECT COUNT(*) FROM $DICT_JA WHERE translated LIKE '[JA] %'")" = "0" ] && echo 1 || echo 0)"
# 成功路徑：用估價回傳的正確筆數。
call "$KEY_A" 83 "$ML-ai-translate-post" "{\"post_id\":$PAGE_ID,\"language\":\"ja\",\"include_shared\":false,\"expected_strings\":$EST}"
T3=$(approval_no)
check "正確筆數 → ai-translate-post 一律先建核准單（#$T3）" "$(both "$(has '"isError":true')" "$([ -n "$T3" ] && echo 1 || echo 0)")"
check "核准單預覽看得到 expected_strings" "$([ "$(sql "SELECT input_preview LIKE '%expected_strings%' FROM ${PREFIX}ys_mcp_approvals WHERE id=$T3")" = "1" ] && echo 1 || echo 0)"
wpcli ys-mcp approval approve "$T3" >/dev/null
call "$KEY_A" 84 "$ML-ai-translate-post" "{\"post_id\":$PAGE_ID,\"language\":\"ja\",\"include_shared\":false,\"expected_strings\":$EST,\"_ys_approval_id\":$T3}"
check "核准後執行：翻 $EST 筆、寫 status 1" "$(both "$(ok "\"translated\":$EST")" "$(has '"status_written":1')")"
MOCKED=$(sql "SELECT GROUP_CONCAT(original_id ORDER BY original_id) FROM $DICT_JA WHERE translated LIKE '[JA] %'")
check "只翻這一頁的甲丙丁（$MOCKED）" "$([ "$MOCKED" = "$OID_A,$OID_C,$OID_D" ] && echo 1 || echo 0)"
check "AI 譯文 status 皆為 1" "$([ "$(sql "SELECT COUNT(*) FROM $DICT_JA WHERE translated LIKE '[JA] %' AND status <> 1")" = "0" ] && echo 1 || echo 0)"
ROW=$(sql "SELECT CONCAT(status,'|',translated) FROM $DICT_JA WHERE original_id=$OID_B ORDER BY id DESC LIMIT 1")
check "人工審過的乙段沒被覆寫（$ROW）" "$([ "$ROW" = "2|$JA2" ] && echo 1 || echo 0)"
call "$KEY_A" 85 "$ML-ai-translate-post" "{\"post_id\":$PAGE_ID,\"language\":\"ja\",\"include_shared\":false,\"expected_strings\":$EST,\"_ys_approval_id\":$T3}"
check "同一張核准單不能再用" "$(has '"isError":true')"
call "$KEY_A" 86 "$ML-ai-translate-estimate" "{\"post_id\":$PAGE_ID,\"language\":\"ja\",\"include_shared\":false}"
check "翻完再估價 → 0 筆" "$(ok '"strings":0')"
front "ja/$PAGE_SLUG/"
check "前台 /ja/ 看得到 AI 譯文" "$(has '[JA] ysmcptest 甲段')"
restore_settings
check "還原後 AI 工具不註冊" "$(wpcli ys-mcp tools --format=csv | grep -q 'multilingual-ai-translate' && echo 0 || echo 1)"

echo "== 9. 既有資料與設定沒被動到 =="
check "ys-tp 設定表與開始前一致" "$([ "$(settings_digest)" = "$SETTINGS_BEFORE" ] && echo 1 || echo 0)"
check "既有字典列（ja、en_US）與其他文章的 ys-tp meta 指紋不變" "$([ "$(fingerprint)" = "$FP_BEFORE" ] && echo 1 || echo 0)"

echo "== 10. 稽核 =="
AUD=$(sql "SELECT CONCAT(agent_id,'|',ability,'|',result,'|',error_code) FROM ${PREFIX}ys_mcp_audit WHERE id > $AUDIT_START AND ability LIKE 'ys-mcp/multilingual-%'")
check "有 A 的 success（translations-update）" "$(echo "$AUD" | grep -q "^$AGENT_A|ys-mcp/multilingual-translations-update|success|" && echo 1 || echo 0)"
check "有 A 的 pending（type-rules-set、ai-translate-post 核准單）" "$(both "$(echo "$AUD" | grep -q "^$AGENT_A|ys-mcp/multilingual-type-rules-set|pending|" && echo 1 || echo 0)" "$(echo "$AUD" | grep -q "^$AGENT_A|ys-mcp/multilingual-ai-translate-post|pending|" && echo 1 || echo 0)")"
check "有 E 的 denied（not_granted 與 forbidden）" "$(both "$(echo "$AUD" | grep -q "^$AGENT_E|.*|denied|not_granted" && echo 1 || echo 0)" "$(echo "$AUD" | grep -q "^$AGENT_E|.*|denied|forbidden" && echo 1 || echo 0)")"

echo
echo "核准單：$T1 $T2 $T3　字串：甲 $OID_A 乙 $OID_B 丙 $OID_C 丁 $OID_D"
echo "結果：PASS $PASS　FAIL $FAIL"
[ "$FAIL" -eq 0 ]
