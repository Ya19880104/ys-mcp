#!/bin/bash
# YS MCP v0.2 W3：自建模組自動學習的 DEV 端點實測（本機 curl 打 DEV；授權、核准、讀回、清理經 ssh 跑 wp-cli）
#
# 前置（呼叫端建立）：代理 A 綁管理員、代理 E 綁編輯帳號，兩把金鑰。
#   URL=https://<DEV 站>/wp-json/ys-mcp/v1/mcp SSH_HOST=<ssh 主機別名> WP_PATH=<站台根目錄> \
#   KEY_A=ysmcp_… AGENT_A=<代理 A 的 ID> KEY_E=ysmcp_… AGENT_E=<代理 E 的 ID> TMP_DIR=<本機暫存夾> \
#   MODULE=<有區塊的模組代稱> BLOCKS="<組頁用的模組區塊，空白分隔>" FRONT_MARK=<前台 HTML 裡該出現的字> \
#   EDIT_BLOCK=<要改屬性的區塊> EDIT_ATTR=<屬性> EDIT_VALUE=<新字串值> \
#   [ADMIN_LOGIN=<A 綁定的管理員帳號；站上有 wp-cli-login-server 時用一次性登入連結進後台拍後台頁快照>] \
#   [DATA_MODULE=<有資料表的模組> TABLES="<表名去掉前綴，空白分隔>" PII_TABLE=<有個資的表>] \
#   [PATCH_OPTION=<模組 option> PATCH_PATH='["key"]' PATCH_VALUE=<新值 JSON> PATCH_BAD_VALUE=<型別不對的值 JSON>] \
#   [PROTECTED_OPTION=<產品型外掛（YS MENU、YS CART…）的 option，例如 ys_admin_menu_footer_text；以 DATA_MODULE 名義改 → 拒收、不開單>] \
#   [EXCLUDED=<應被排除的產品型外掛>] [KEEP_PAGE=1：測試頁留著（截圖用），之後再跑 CLEANUP_ONLY=1 清] \
#   [SHOT_HOOK=<截圖程式；組頁後以「before 預覽網址」、改屬性後以「after 預覽網址」呼叫>] \
#   bash tests/dev-smoke-w3.sh
# 本機要有 curl、python、cygpath（Git Bash 內建）。
#
# 涵蓋：1 工具清單與權限、沒有資料表寫入工具；2 偵測與側寫（區塊、資料表、option、後台頁、指引）；
# 3 區塊範例與組頁（草稿、預覽連結、前台、改屬性讀回、模組區塊沒宣告的屬性拒收）；
# 4 資料表（describe、query、個資遮蔽、show_pii、注入、權限、不屬於模組的表）；
# 5 設定（型別錯、新鍵、舊雜湊都拒收不開單；核准改值、讀回、改回、雜湊對回原值；v0.2 int2 起模組自己的 ys_ 設定也可以；
#   5b 產品型外掛的設定不能借模組名義改、核心 option-update 照擋）。
# 只動自己建的東西（標題前綴 ysmcpw3-）；option 改了一定改回（結束時再核對，不同就用開始前存的值還原）。
# 個資相關的檢查失敗時不印回應內容。每項印 PASS／FAIL，有 FAIL 就以 1 結束。

set -u
: "${URL:?請先設定這個環境變數（用法見檔頭）}" "${SSH_HOST:?請先設定這個環境變數（用法見檔頭）}" "${WP_PATH:?請先設定這個環境變數（用法見檔頭）}" "${KEY_A:?請先設定這個環境變數（用法見檔頭）}" "${AGENT_A:?請先設定這個環境變數（用法見檔頭）}" "${KEY_E:?請先設定這個環境變數（用法見檔頭）}" "${AGENT_E:?請先設定這個環境變數（用法見檔頭）}" "${MODULE:?請先設定這個環境變數（用法見檔頭）}" "${BLOCKS:?請先設定這個環境變數（用法見檔頭）}"

PASS=0
FAIL=0
LAST_CODE=''
LAST_BODY=''
TMP_DIR="${TMP_DIR:-$(mktemp -d)}"
mkdir -p "$TMP_DIR"
winpath() { if command -v cygpath >/dev/null 2>&1; then cygpath -w "$1"; else printf '%s' "$1"; fi; }
WTMP=$(winpath "$TMP_DIR")
SITE="${URL%%/wp-json/*}"
TAG="ysmcpw3-"

wpcli() {
	ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp $*" 2>&1 | grep -v 'Colors.php' | tr -d '\r'
}

send() { # send：送 $TMP_DIR/request.json（金鑰 $1）
	rm -f "$TMP_DIR/body"
	LAST_CODE=$(curl -sS --max-time 120 -o "$WTMP/body" -w '%{http_code}' \
		-X POST "$URL" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
		-H 'MCP-Protocol-Version: 2025-11-25' -H "Authorization: Bearer $1" --data-binary @"$WTMP/request.json")
	touch "$TMP_DIR/body"
	LAST_BODY=$(cat "$TMP_DIR/body")
}

rpc() { printf '%s' "$2" > "$TMP_DIR/request.json"; send "$1"; }

call() { # call <key> <id> <tool> <arguments-json>
	rpc "$1" "{\"jsonrpc\":\"2.0\",\"id\":$2,\"method\":\"tools/call\",\"params\":{\"name\":\"ys-mcp__$3\",\"arguments\":$4}}"
}

fetch() {
	local url="$1"
	shift
	rm -f "$TMP_DIR/body"
	LAST_CODE=$(curl -sS --max-time 60 -o "$WTMP/body" -w '%{http_code}' "$@" "$url")
	touch "$TMP_DIR/body"
	LAST_BODY=$(cat "$TMP_DIR/body")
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

# 個資相關：失敗時只印摘要，不印回應。
check_quiet() {
	local saved="$LAST_BODY"
	LAST_BODY='（含個資的回應不印）'
	check "$1" "$2"
	LAST_BODY="$saved"
}

has() { case "$LAST_BODY" in *"$1"*) echo 1 ;; *) echo 0 ;; esac; }
hasnt() { case "$LAST_BODY" in *"$1"*) echo 0 ;; *) echo 1 ;; esac; }
both() { [ "$1" = "1" ] && [ "$2" = "1" ] && echo 1 || echo 0; }
ok() { both "$(has '"isError":false')" "$(hasnt '"error":{')"; }
err() { has '"isError":true'; }
nonempty() { [ -n "$1" ] && echo 1 || echo 0; }

# sc <python 運算式>：s＝structuredContent；find(nodes, name) 找區塊樹裡第一個同名區塊；names(nodes) 全部區塊名。
sc() {
	MSYS_NO_PATHCONV=1 python -I -c '
import json, sys
sys.stdout.reconfigure(encoding="utf-8")
raw = open(sys.argv[1], encoding="utf-8").read()
if raw.lstrip().startswith("event:"):
    raw = "".join(l[5:] for l in raw.splitlines() if l.startswith("data:"))
def find(nodes, name):
    for n in nodes or []:
        if n.get("name") == name:
            return n
        r = find(n.get("children"), name)
        if r:
            return r
    return None
def names(nodes):
    out = []
    for n in nodes or []:
        out.append(n.get("name"))
        out.extend(names(n.get("children")))
    return out
def at(v, path):
    for p in path:
        v = v[p]
    return v
try:
    d = json.loads(raw)
    s = (d.get("result") or {}).get("structuredContent") or {}
    v = eval(sys.argv[2])
except Exception:
    v = ""
print("" if v is None else (json.dumps(v, ensure_ascii=False) if isinstance(v, (dict, list)) else v))
' "$WTMP/body" "$1" | tr -d '\r'
}

jargs() { # jargs k v …：鍵前綴 i: 整數、b: 布林（1／0）、j: 原樣 JSON。
	MSYS_NO_PATHCONV=1 python -I -c '
import json, sys
a = sys.argv[1:]
d = {}
for k, v in zip(a[0::2], a[1::2]):
    if k.startswith("i:"):
        d[k[2:]] = int(v or 0)
    elif k.startswith("b:"):
        d[k[2:]] = v == "1"
    elif k.startswith("j:"):
        d[k[2:]] = json.loads(v)
    else:
        d[k] = v
print(json.dumps(d))
' "$@" | tr -d '\r'
}

approval_id() { printf '%s' "$LAST_BODY" | grep -o '核准單 #[0-9]*' | grep -o '[0-9]*' | head -1; }

approve_resend() { # approve_resend <key> <id> <tool> <args>
	call "$1" "$2" "$3" "$4"
	APPROVAL=$(approval_id)
	if [ -z "$APPROVAL" ]; then
		return 1
	fi
	wpcli ys-mcp approval approve "$APPROVAL" >/dev/null
	local with
	with=$(printf '%s' "$4" | sed "s/}\$/,\"_ys_approval_id\":$APPROVAL}/")
	call "$1" "$(($2 + 1))" "$3" "$with"
	return 0
}

PREFIX=$(wpcli db prefix)
ORIG_OPTION="$TMP_DIR/orig-option.json"

cleanup() {
	echo "== 清理 =="
	if [ -n "${PATCH_OPTION:-}" ] && [ -s "$ORIG_OPTION" ]; then
		local now
		now=$(wpcli option get "$PATCH_OPTION" --format=json)
		if [ "$now" != "$(cat "$ORIG_OPTION")" ]; then
			ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp option update '$PATCH_OPTION' --format=json" < "$ORIG_OPTION" >/dev/null 2>&1
			now=$(wpcli option get "$PATCH_OPTION" --format=json)
		fi
		LAST_BODY="（option 內容不印）"
		check "$PATCH_OPTION 跟開始前完全一樣" "$([ "$now" = "$(cat "$ORIG_OPTION")" ] && echo 1 || echo 0)"
	fi
	if [ "${KEEP_PAGE:-0}" != "1" ]; then
		local ids
		ids=$(wpcli db query "\"SELECT ID FROM ${PREFIX}posts WHERE post_title LIKE '${TAG}%' AND post_type IN ('post','page')\"" --skip-column-names | tr '\n' ' ')
		[ -n "${ids// /}" ] && wpcli post delete $ids --force >/dev/null
		local left
		left=$(wpcli db query "\"SELECT COUNT(*) FROM ${PREFIX}posts WHERE post_title LIKE '${TAG}%'\"" --skip-column-names)
		LAST_BODY="剩 $left"
		check "測試頁刪乾淨（$LAST_BODY）" "$([ "$left" = "0" ] && echo 1 || echo 0)"
	else
		echo "（KEEP_PAGE=1：測試頁留著，之後跑 CLEANUP_ONLY=1 清）"
	fi
	echo
	echo "合計：$PASS 通過，$FAIL 失敗"
	if [ "$FAIL" -gt 0 ]; then
		exit 1
	fi
}

if [ "${CLEANUP_ONLY:-0}" = "1" ]; then
	KEEP_PAGE=0
	cleanup
	exit 0
fi

if [ -n "${PATCH_OPTION:-}" ]; then
	wpcli option get "$PATCH_OPTION" --format=json > "$ORIG_OPTION"
fi
trap cleanup EXIT

echo "== 0. 授權與後台頁快照 =="
wpcli ys-mcp grant set "$AGENT_A" --pack=module >/dev/null
wpcli ys-mcp grant set "$AGENT_A" ys-mcp/post-create ys-mcp/blocks-get ys-mcp/block-update ys-mcp/preview-link-create ys-mcp/guide-get ys-mcp/option-update >/dev/null
wpcli ys-mcp grant set "$AGENT_E" --pack=module >/dev/null
if [ -n "${ADMIN_LOGIN:-}" ] && wpcli login --help >/dev/null 2>&1; then
	MAGIC=$(wpcli login create "$ADMIN_LOGIN" --url-only | grep -o 'https\?://[^ ]*' | head -1)
	if [ -n "$MAGIC" ]; then
		fetch "$MAGIC" -L -c "$WTMP/cookies.txt" -b "$WTMP/cookies.txt"
		fetch "$SITE/wp-admin/index.php" -L -c "$WTMP/cookies.txt" -b "$WTMP/cookies.txt"
		rm -f "$TMP_DIR/cookies.txt"
	fi
	SNAP=$(wpcli eval 'echo wp_json_encode( \YangSheep\MCP\Database\YSCacheStore::get( \YangSheep\MCP\Tools\Modules\YSModuleRegistry::SNAPSHOT_KEY ) );' | head -c 20) # 0.3.0-beta.1 起快照在快取表
	LAST_BODY="（後台頁面內容不印）"
	check "管理員進後台後有後台頁快照" "$(case "$SNAP" in '{'*) echo 1 ;; *) echo 0 ;; esac)"
else
	echo "（沒有 ADMIN_LOGIN 或站上沒有 wp login：後台頁用原始碼掃描）"
fi

echo "== 1. 工具清單與權限 =="
rpc "$KEY_A" '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
MISSING=''
for t in list profile block-get block-example files options-get option-patch table-describe table-query; do
	case "$LAST_BODY" in *"\"name\":\"ys-mcp__module-$t\""*) ;; *) MISSING="$MISSING $t" ;; esac
done
check "A（管理員）tools/list 列出 9 個 module 工具（缺：${MISSING:-無}）" "$([ -z "$MISSING" ] && echo 1 || echo 0)"
check "沒有任何資料表寫入工具（table-insert／update／delete、sql、db-query 都沒有）" "$(both "$(hasnt 'module-table-insert')" "$(both "$(hasnt 'module-table-update')" "$(both "$(hasnt 'module-table-delete')" "$(hasnt 'ys-mcp__sql')")")")"
WRITE_TABLE=$(wpcli ys-mcp tools --format=csv | awk -F, '$1 ~ /table|sql|query|(^|[-\/])db([-]|$)/ && $4 != "read" { print $1 }' | grep -c .)
LAST_BODY="名稱含 table／sql／query／db 的非唯讀工具 $WRITE_TABLE 個"
check "整個 YS MCP 名稱含 table／sql／query／db 的工具都是唯讀（$LAST_BODY）" "$([ "$WRITE_TABLE" = "0" ] && echo 1 || echo 0)"
rpc "$KEY_E" '{"jsonrpc":"2.0","id":2,"method":"tools/list"}'
check "E（編輯）列 module-list、module-block-example，不列 options-get、option-patch、table-query、files" "$(both "$(both "$(has 'ys-mcp__module-list')" "$(has 'ys-mcp__module-block-example')")" "$(both "$(both "$(hasnt 'ys-mcp__module-options-get')" "$(hasnt 'ys-mcp__module-option-patch')")" "$(both "$(hasnt 'ys-mcp__module-table-query')" "$(hasnt 'ys-mcp__module-files')")")")"

echo "== 2. 偵測與側寫 =="
call "$KEY_A" 10 module-list '{"refresh":true}'
SLUGS=$(sc '",".join(m["slug"] for m in s["modules"])')
check "module-list 找到 $MODULE${DATA_MODULE:+ 與 $DATA_MODULE}（$SLUGS）" "$(both "$(ok)" "$(case ",$SLUGS," in *",$MODULE,"*) case ",$SLUGS,${DATA_MODULE:-$MODULE}," in *",${DATA_MODULE:-$MODULE},"*) echo 1 ;; *) echo 0 ;; esac ;; *) echo 0 ;; esac)")"
check "YS MCP 自己不在模組裡" "$(case ",$SLUGS," in *",ys-mcp,"*) echo 0 ;; *) echo 1 ;; esac)"
if [ -n "${EXCLUDED:-}" ]; then
	EXC=$(sc '",".join(m["slug"] for m in s["excluded"])')
	check "$EXCLUDED 被排除（產品型）（$EXC）" "$(case ",$EXC," in *",$EXCLUDED,"*) echo 1 ;; *) echo 0 ;; esac)"
fi
call "$KEY_E" 11 module-list '{}'
check "E 的 module-list 沒有 option／資料表數" "$(both "$(ok)" "$(hasnt '"tables":')")"
call "$KEY_A" 12 module-profile "$(jargs module "$MODULE" j:sections '["blocks","rest_routes","abilities"]')"
MISSING=''
for b in $BLOCKS; do
	[ "$(sc "\"$b\" in s[\"blocks\"]")" = "True" ] || MISSING="$MISSING $b"
done
NB=$(sc 'len(s["blocks"])')
check "module-profile $MODULE：$NB 個區塊，含組頁要用的（缺：${MISSING:-無}）" "$(both "$(ok)" "$([ -z "$MISSING" ] && echo 1 || echo 0)")"
if [ -n "${DATA_MODULE:-}" ]; then
	call "$KEY_A" 13 module-profile "$(jargs module "$DATA_MODULE" j:sections '["tables","options","admin_pages"]')"
	MISSING=''
	for t in ${TABLES:-}; do
		[ "$(sc "\"$PREFIX$t\" in s[\"tables\"]")" = "True" ] || MISSING="$MISSING $t"
	done
	NT=$(sc 'len(s["tables"])')
	NO=$(sc 'len(s["options"])')
	NP=$(sc 'len(s["admin_pages"]["pages"])')
	SRC=$(sc 's["admin_pages"]["source"]')
	check "module-profile $DATA_MODULE：資料表 $NT（缺：${MISSING:-無}）、option $NO、後台頁 $NP（$SRC）" "$(both "$(ok)" "$(both "$([ -z "$MISSING" ] && echo 1 || echo 0)" "$([ "${NP:-0}" -gt 0 ] && echo 1 || echo 0)")")"
	if [ -n "${PATCH_OPTION:-}" ]; then
		check "$PATCH_OPTION 歸 $DATA_MODULE" "$([ "$(sc "\"$PATCH_OPTION\" in s[\"options\"]")" = "True" ] && echo 1 || echo 0)"
	fi
	call "$KEY_E" 14 module-profile "$(jargs module "$DATA_MODULE" j:sections '["tables"]')"
	check "E 看 module-profile 不列資料表（要 manage_options）" "$(both "$(ok)" "$(both "$(hasnt '"tables":[')" "$(has 'manage_options')")")"
fi
rpc "$KEY_A" '{"jsonrpc":"2.0","id":15,"method":"resources/read","params":{"uri":"ys-mcp://guides/site-modules"}}'
check "resources/read site-modules：動態的模組手冊，有 $MODULE" "$(both "$(has '這個站的模組')" "$(has "$MODULE")")"
rpc "$KEY_A" '{"jsonrpc":"2.0","id":16,"method":"resources/read","params":{"uri":"ys-mcp://guides/modules"}}'
check "resources/read modules：教學順序（module-block-example、module-option-patch）" "$(both "$(has 'module-block-example')" "$(has 'module-option-patch')")"

echo "== 3. 區塊範例與組頁 =="
i=0
for b in $BLOCKS; do
	i=$((i + 1))
	call "$KEY_A" $((20 + i)) module-block-example "$(jargs name "$b" i:limit 2)"
	cp "$TMP_DIR/body" "$TMP_DIR/example-$i.json"
	SRC=$(sc '("站上 " + s["examples"][0]["post_type"] + " #" + str(s["examples"][0]["post_id"]) + (" 首頁" if s["examples"][0].get("is_front_page") else "") + "，放在 " + s["examples"][0]["parent"]) if s.get("examples") else (("模組範本 " + s["module_templates"][0]["file"] + "「" + s["module_templates"][0].get("context", "") + "」，放在 " + s["module_templates"][0]["parent"]) if s.get("module_templates") else ("block.json example" if s.get("block_json_example") else ("markup_skeleton" if s.get("markup_skeleton") else "")))')
	check "module-block-example $b：${SRC:-沒有任何範例}（站上用例 $(sc 's.get("total_uses")')）" "$(both "$(ok)" "$(nonempty "$SRC")")"
done
# 照範例組頁：有外層容器的用 wrapped_markup，否則 markup；站上沒用過的用 block.json example（再沒有用 markup_skeleton）。
MSYS_NO_PATHCONV=1 python -I -c '
import json, sys, glob, os
tmp = sys.argv[1]
parts = ["<!-- wp:paragraph -->\n<p>" + sys.argv[2] + "這是 YS MCP W3 自建模組測試頁（草稿），照站上的模組區塊範例組成。</p>\n<!-- /wp:paragraph -->"]
for i in range(1, int(sys.argv[3]) + 1):
    raw = open(os.path.join(tmp, "example-%d.json" % i), encoding="utf-8").read()
    if raw.lstrip().startswith("event:"):
        raw = "".join(l[5:] for l in raw.splitlines() if l.startswith("data:"))
    s = (json.loads(raw).get("result") or {}).get("structuredContent") or {}
    ex = (s.get("examples") or s.get("module_templates") or [{}])[0]
    markup = ex.get("wrapped_markup") or ex.get("markup") or s.get("block_json_example") or s.get("markup_skeleton") or ""
    if markup:
        parts.append(markup)
req = {"jsonrpc": "2.0", "id": 30, "method": "tools/call", "params": {"name": "ys-mcp__post-create", "arguments": {
    "post_type": "page", "status": "draft", "title": sys.argv[2] + "模組組頁測試", "content": "\n\n".join(parts)}}}
open(os.path.join(tmp, "request.json"), "w", encoding="utf-8").write(json.dumps(req, ensure_ascii=False))
' "$WTMP" "$TAG" "$i"
send "$KEY_A"
PAGE_ID=$(sc '(s.get("post") or {}).get("id")')
check "post-create 用模組區塊組成草稿頁（#$PAGE_ID）" "$(both "$(ok)" "$(nonempty "$PAGE_ID")")"
call "$KEY_A" 31 blocks-get "$(jargs i:post_id "${PAGE_ID:-0}" i:html_chars 0)"
HASH=$(sc 's.get("content_hash")')
MISSING=''
for b in $BLOCKS; do
	[ "$(sc "\"$b\" in names(s[\"blocks\"])")" = "True" ] || MISSING="$MISSING $b"
done
check "blocks-get 讀回：組頁的模組區塊都在（缺：${MISSING:-無}）" "$(both "$(ok)" "$([ -z "$MISSING" ] && echo 1 || echo 0)")"
call "$KEY_A" 32 preview-link-create "$(jargs i:post_id "${PAGE_ID:-0}" i:hours 24)"
PREVIEW=$(sc 's.get("url") or s.get("preview_url")')
check "preview-link-create" "$(both "$(ok)" "$(nonempty "$PREVIEW")")"
printf 'PAGE_ID=%s\nPREVIEW=%s\n' "$PAGE_ID" "$PREVIEW" > "$TMP_DIR/page.txt"
fetch "$PREVIEW"
check "前台預覽 200、HTML 裡有 ${FRONT_MARK:-$MODULE}" "$([ "$LAST_CODE" = "200" ] && [ "$(has "${FRONT_MARK:-$MODULE}")" = "1" ] && echo 1 || echo 0)"
shot() { # 可選：SHOT_HOOK=<可執行檔>，以「標籤 網址」呼叫，用來截前台預覽圖（掛勾失敗不算測試失敗）
	if [ -n "${SHOT_HOOK:-}" ] && [ -n "${PREVIEW:-}" ]; then "$SHOT_HOOK" "$1" "$PREVIEW" || echo "      （截圖掛勾 $1 失敗）"; fi
}
shot before
if [ -n "${EDIT_BLOCK:-}" ]; then
	call "$KEY_A" 33 blocks-get "$(jargs i:post_id "${PAGE_ID:-0}" i:html_chars 0)"
	EPATH=$(sc 'find(s["blocks"], "'"$EDIT_BLOCK"'")["path"]')
	HASH=$(sc 's.get("content_hash")')
	call "$KEY_A" 34 block-update "$(jargs i:post_id "${PAGE_ID:-0}" expected_hash "$HASH" path "$EPATH" j:attributes "{\"$EDIT_ATTR\":\"$EDIT_VALUE\"}")"
	HASH=$(sc 's.get("content_hash")')
	check "block-update $EDIT_BLOCK（$EPATH）的 $EDIT_ATTR" "$(both "$(ok)" "$(nonempty "$HASH")")"
	call "$KEY_A" 35 blocks-get "$(jargs i:post_id "${PAGE_ID:-0}" i:html_chars 0 path "$EPATH")"
	GOT=$(sc 'find(s["blocks"], "'"$EDIT_BLOCK"'")["attributes"].get("'"$EDIT_ATTR"'")')
	check "讀回 $EDIT_ATTR＝$EDIT_VALUE（$GOT）" "$([ "$GOT" = "$EDIT_VALUE" ] && echo 1 || echo 0)"
	call "$KEY_A" 36 block-update "$(jargs i:post_id "${PAGE_ID:-0}" expected_hash "$HASH" path "$EPATH" j:attributes '{"ysmcpw3BogusAttr":"x"}')"
	check "模組區塊寫沒宣告、站上沒用過的屬性 → 拒收" "$(both "$(err)" "$(has '自建模組區塊')")"
	fetch "$PREVIEW"
	check "前台預覽看得到改過的 $EDIT_ATTR" "$([ "$LAST_CODE" = "200" ] && [ "$(has "$EDIT_VALUE")" = "1" ] && echo 1 || echo 0)"
	shot after
fi

if [ -n "${DATA_MODULE:-}" ] && [ -n "${TABLES:-}" ]; then
	echo "== 4. 資料表（唯讀） =="
	FIRST=${TABLES%% *}
	call "$KEY_A" 50 module-table-describe "$(jargs module "$DATA_MODULE" table "$FIRST")"
	check "module-table-describe $FIRST：$(sc 's.get("rows")') 筆、$(sc 'len(s.get("columns", []))') 欄" "$(both "$(ok)" "$(has '"columns":[')")"
	n=50
	for t in $TABLES; do
		n=$((n + 1))
		call "$KEY_A" $n module-table-query "$(jargs module "$DATA_MODULE" table "$t" i:limit 3 j:order_by '[{"column":"id","direction":"desc"}]')"
		NR=$(sc 'len(s["rows"])')
		check_quiet "module-table-query $t：回 $NR 列（總 $(sc 's.get("total")')）、LIMIT 3、遮蔽欄位 $(sc '",".join(s.get("masked_columns", []))')" "$(both "$(ok)" "$([ "${NR:-9}" -le 3 ] && echo 1 || echo 0)")"
	done
	call "$KEY_A" 60 module-table-query "$(jargs module "$DATA_MODULE" table "$FIRST" i:limit 500)"
	check "LIMIT 500 → 輸入驗證拒絕（上限 100）" "$(err)"
	if [ -n "${PII_TABLE:-}" ]; then
		call "$KEY_A" 61 module-table-describe "$(jargs module "$DATA_MODULE" table "$PII_TABLE")"
		PIIC=$(sc '",".join(c["name"] for c in s["columns"] if c.get("kind") == "pii")')
		SECC=$(sc '",".join(c["name"] for c in s["columns"] if c.get("kind") == "secret")')
		check "describe $PII_TABLE：個資表，個資欄 $PIIC；秘密欄 ${SECC:-無}" "$(both "$(ok)" "$(both "$(has '"pii_table":true')" "$(nonempty "$PIIC")")")"
		call "$KEY_A" 62 module-table-query "$(jargs module "$DATA_MODULE" table "$PII_TABLE" i:limit 5)"
		MASKED=$(sc '",".join(s.get("masked_columns", []))')
		NR=$(sc 'len(s["rows"])')
		if [ "${NR:-0}" -gt 0 ]; then
			check_quiet "query $PII_TABLE 預設遮蔽個資（遮了 $MASKED；回應裡沒有 @）" "$(both "$(ok)" "$(both "$(nonempty "$MASKED")" "$(hasnt '@')")")"
		else
			check "query $PII_TABLE：表是空的（只驗不出錯）" "$(ok)"
		fi
		call "$KEY_A" 63 module-table-query "$(jargs module "$DATA_MODULE" table "$PII_TABLE" i:limit 1 b:show_pii 1)"
		check_quiet "show_pii=true（管理員）可以查（回應不印）" "$(both "$(ok)" "$(has '"show_pii":true')")"
		if [ -n "$SECC" ]; then
			call "$KEY_A" 64 module-table-query "$(jargs module "$DATA_MODULE" table "$PII_TABLE" j:where "[{\"column\":\"${SECC%%,*}\",\"op\":\"eq\",\"value\":\"a\"}]" b:show_pii 1)"
			check "秘密欄位 ${SECC%%,*} 不能當條件（show_pii 也不行）" "$(err)"
		fi
		if [ -n "$PIIC" ]; then
			call "$KEY_A" 65 module-table-query "$(jargs module "$DATA_MODULE" table "$PII_TABLE" j:where "[{\"column\":\"${PIIC%%,*}\",\"op\":\"contains\",\"value\":\"a\"}]")"
			check "沒帶 show_pii 不能用個資欄位 ${PIIC%%,*} 篩選" "$(err)"
		fi
	fi
	call "$KEY_A" 66 module-table-query "$(jargs module "$DATA_MODULE" table "$FIRST" j:order_by '[{"column":"id`; DROP TABLE x; --","direction":"asc"}]')"
	check "欄位名注入 → 拒絕" "$(err)"
	call "$KEY_A" 67 module-table-query "$(jargs module "$DATA_MODULE" table users)"
	check "核心表 users 不屬於模組 → 拒絕" "$(both "$(err)" "$(has '不是模組')")"
	call "$KEY_A" 68 module-table-query "$(jargs module "$DATA_MODULE" table ys_mcp_agents)"
	check "YS MCP 自己的表 → 拒絕" "$(err)"
	call "$KEY_E" 69 module-table-query "$(jargs module "$DATA_MODULE" table "$FIRST")"
	check "E（編輯）不能查資料表" "$(both "$(err)" "$(hasnt '"rows":[')")"
	if [ "$(wpcli db query "\"SHOW TABLES LIKE '${PREFIX}ys_ec_orders'\"" --skip-column-names | grep -c .)" = "1" ]; then
		call "$KEY_A" 70 module-table-query "$(jargs module "$DATA_MODULE" table ys_ec_orders)"
		check "YS CART 的 ys_ec_orders 不會被算成 $DATA_MODULE 的表" "$(err)"
	fi
fi

if [ -n "${PATCH_OPTION:-}" ]; then
	echo "== 5. 設定（module-option-patch） =="
	call "$KEY_A" 80 module-options-get "$(jargs module "$DATA_MODULE" option "$PATCH_OPTION")"
	H0=$(sc 's["option"]["value_hash"]')
	V0=$(sc 'json.dumps(at(s["option"]["value"], '"$PATCH_PATH"'))')
	check "module-options-get $PATCH_OPTION：可寫 $(sc 's["option"]["writable"]')、原值 $V0、value_hash" "$(both "$(ok)" "$(both "$(nonempty "$H0")" "$([ "$(sc 's["option"]["writable"]')" = "True" ] && echo 1 || echo 0)")")"
	call "$KEY_A" 81 module-option-patch "$(jargs module "$DATA_MODULE" option "$PATCH_OPTION" expected_hash "$H0" j:changes "[{\"path\":$PATCH_PATH,\"value\":$PATCH_BAD_VALUE}]")"
	check "型別不對（$PATCH_BAD_VALUE）→ 拒收、不開核准單" "$(both "$(err)" "$(hasnt '核准單 #')")"
	call "$KEY_A" 82 module-option-patch "$(jargs module "$DATA_MODULE" option "$PATCH_OPTION" expected_hash "$H0" j:changes '[{"path":["ysmcpw3_new_key"],"value":"x"}]')"
	check "新增鍵 → 拒收、不開核准單" "$(both "$(err)" "$(hasnt '核准單 #')")"
	call "$KEY_A" 83 module-option-patch "$(jargs module "$DATA_MODULE" option "$PATCH_OPTION" expected_hash "0000000000" j:changes "[{\"path\":$PATCH_PATH,\"value\":$PATCH_VALUE}]")"
	check "expected_hash 不對 → 拒收" "$(both "$(err)" "$(hasnt '核准單 #')")"
	call "$KEY_A" 84 module-option-patch "$(jargs module "$DATA_MODULE" option "$PATCH_OPTION" expected_hash "$H0" j:changes "[{\"path\":$PATCH_PATH,\"delete\":true}]")"
	check "刪除鍵（沒有 schema）→ 拒收" "$(both "$(err)" "$(hasnt '核准單 #')")"
	approve_resend "$KEY_A" 85 module-option-patch "$(jargs module "$DATA_MODULE" option "$PATCH_OPTION" expected_hash "$H0" j:changes "[{\"path\":$PATCH_PATH,\"value\":$PATCH_VALUE}]")"
	check "改成 $PATCH_VALUE：開核准單（#${APPROVAL:-無}）、核准後執行、讀回一致" "$(both "$(ok)" "$(both "$(nonempty "${APPROVAL:-}")" "$(has '"readback":"match"')")")"
	PREVIEW_ROW=$(wpcli db query "\"SELECT preview_summary FROM ${PREFIX}ys_mcp_approvals WHERE id=${APPROVAL:-0}\"" --skip-column-names 2>/dev/null)
	echo "      核准單摘要：$PREVIEW_ROW"
	call "$KEY_A" 87 module-options-get "$(jargs module "$DATA_MODULE" option "$PATCH_OPTION")"
	H1=$(sc 's["option"]["value_hash"]')
	V1=$(sc 'json.dumps(at(s["option"]["value"], '"$PATCH_PATH"'))')
	check "讀回：值 $V1、雜湊變了" "$(both "$([ "$V1" = "$PATCH_VALUE" ] && echo 1 || echo 0)" "$([ "$H1" != "$H0" ] && echo 1 || echo 0)")"
	approve_resend "$KEY_A" 88 module-option-patch "$(jargs module "$DATA_MODULE" option "$PATCH_OPTION" expected_hash "$H1" j:changes "[{\"path\":$PATCH_PATH,\"value\":$V0}]")"
	check "改回 $V0（核准 #${APPROVAL:-無}）" "$(both "$(ok)" "$(has '"readback":"match"')")"
	call "$KEY_A" 90 module-options-get "$(jargs module "$DATA_MODULE" option "$PATCH_OPTION")"
	check "雜湊回到原值" "$([ "$(sc 's["option"]["value_hash"]')" = "$H0" ] && echo 1 || echo 0)"
fi

if [ -n "${PROTECTED_OPTION:-}" ] && [ -n "${DATA_MODULE:-}" ]; then
	# v0.2 int2：自建模組自己的 ys_ 設定可以改（第 5 節）；產品型外掛的設定一律不行。
	echo "== 5b. 產品型外掛的設定（$PROTECTED_OPTION）不能借模組名義改 =="
	call "$KEY_A" 91 module-options-get "$(jargs module "$DATA_MODULE" option "$PROTECTED_OPTION")"
	check "module-options-get：$PROTECTED_OPTION 不是 $DATA_MODULE 的設定 → 拒絕" "$(both "$(err)" "$(has '不是模組')")"
	call "$KEY_A" 92 module-option-patch "$(jargs module "$DATA_MODULE" option "$PROTECTED_OPTION" expected_hash 0000000000 j:changes '[{"path":["ysmcpw3_probe"],"value":"x"}]')"
	check "module-option-patch $PROTECTED_OPTION → 拒收、不開核准單" "$(both "$(err)" "$(hasnt '核准單 #')")"
	call "$KEY_A" 93 option-update "$(jargs name "$PROTECTED_OPTION" value x)"
	check "核心 option-update $PROTECTED_OPTION → 保護清單拒收、不開核准單" "$(both "$(both "$(err)" "$(has '保護清單')")" "$(hasnt '核准單 #')")"
fi
