#!/bin/bash
# YS MCP v0.2 W1：核心全支援＋受控 REST 通道的 DEV 端點實測（本機 curl 打 DEV；授權、核准、讀回、清理經 ssh 跑 wp-cli）
#
# 前置（呼叫端建立）：代理 A 綁管理員、代理 E 綁編輯帳號，兩把金鑰；DEV 裝有 wp-cli-login-server（wp login）。
#   URL=https://<DEV 站>/wp-json/ys-mcp/v1/mcp SSH_HOST=<ssh 主機別名> WP_PATH=<站台根目錄> \
#   KEY_A=ysmcp_… AGENT_A=<代理 A 的 ID> KEY_E=ysmcp_… AGENT_E=<代理 E 的 ID> ADMIN_LOGIN=<A 綁定的管理員帳號> TMP_DIR=<本機暫存夾> bash tests/dev-smoke-w1.sh
# 本機要有 curl、python（解析 JSON）、cygpath（Git Bash 內建）。
#
# 涵蓋：1 工具清單、2 媒體（base64、網址、偽裝 PHP、內部網址、HTML、SVG）、3 文章與區塊（樹、改 heading、插 core/image、
# 讀回、樂觀鎖、schema、位置限制、移動、複製、刪除走核准）、4 複製、預覽連結、修訂版本、meta、5 分類（建、指派、改、刪走核准）、
# 6 選單與 Navigation、7 留言、8 使用者（核准建立、防提權）、9 網站設定、外掛主題、維護的拒絕路徑、
# 10 受控 REST（未授權、授權 GET、封鎖的不能授權、DELETE 走核准、POST 寫入、後台 AJAX 授權）。
# 只動自己建的東西（名稱前綴 ysmcpw1-）：文章、媒體（含 uploads 實體檔）、分類標籤、選單、Navigation、留言、使用者、
# 兩個代理的路由授權。結束時（trap）全部刪掉並讀回確認。每項印 PASS／FAIL，有 FAIL 就以 1 結束。

set -u
: "${URL:?請先設定這個環境變數（用法見檔頭）}" "${SSH_HOST:?請先設定這個環境變數（用法見檔頭）}" "${WP_PATH:?請先設定這個環境變數（用法見檔頭）}" "${KEY_A:?請先設定這個環境變數（用法見檔頭）}" "${AGENT_A:?請先設定這個環境變數（用法見檔頭）}" "${KEY_E:?請先設定這個環境變數（用法見檔頭）}" "${AGENT_E:?請先設定這個環境變數（用法見檔頭）}" "${ADMIN_LOGIN:?請先設定這個環境變數（用法見檔頭）}"

PASS=0
FAIL=0
LAST_CODE=''
LAST_BODY=''
LAST_HEADERS=''
TMP_DIR="${TMP_DIR:-$(mktemp -d)}"
mkdir -p "$TMP_DIR"
# Git Bash 上 curl、python 是 Windows 程式：檔案路徑轉成 Windows 路徑；python 的參數不做路徑轉換（/wp/v2/… 是 REST 路徑不是檔案）。
winpath() { if command -v cygpath >/dev/null 2>&1; then cygpath -w "$1"; else printf '%s' "$1"; fi; }
WTMP=$(winpath "$TMP_DIR")
SITE="${URL%%/wp-json/*}"
AJAX="$SITE/wp-admin/admin-ajax.php"
TAG="ysmcpw1-"
PNG_B64='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
EXT_IMAGE="${EXT_IMAGE:-https://s.w.org/style/images/about/WordPress-logotype-wmark.png}"

wpcli() {
	ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && wp $*" 2>&1 | grep -v 'Colors.php' | tr -d '\r'
}

rpc() {
	local key="$1" body="$2"
	printf '%s' "$body" > "$TMP_DIR/request.json"
	rm -f "$TMP_DIR/body" "$TMP_DIR/headers"
	LAST_CODE=$(curl -sS --max-time 120 -o "$WTMP/body" -D "$WTMP/headers" -w '%{http_code}' \
		-X POST "$URL" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
		-H 'MCP-Protocol-Version: 2025-11-25' -H "Authorization: Bearer $key" --data-binary @"$WTMP/request.json")
	touch "$TMP_DIR/body" "$TMP_DIR/headers"
	LAST_BODY=$(cat "$TMP_DIR/body")
	LAST_HEADERS=$(tr -d '\r' < "$TMP_DIR/headers")
}

call() { # call <key> <id> <tool> <arguments-json>
	rpc "$1" "{\"jsonrpc\":\"2.0\",\"id\":$2,\"method\":\"tools/call\",\"params\":{\"name\":\"ys-mcp__$3\",\"arguments\":$4}}"
}

fetch() { # fetch <網址> [curl 參數…]
	local url="$1"
	shift
	rm -f "$TMP_DIR/body" "$TMP_DIR/headers"
	LAST_CODE=$(curl -sS --max-time 60 -o "$WTMP/body" -D "$WTMP/headers" -w '%{http_code}' "$@" "$url")
	touch "$TMP_DIR/body" "$TMP_DIR/headers"
	LAST_BODY=$(cat "$TMP_DIR/body")
	LAST_HEADERS=$(tr -d '\r' < "$TMP_DIR/headers")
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
okhas() { both "$(ok)" "$(has "$1")"; }
errhas() { both "$(err)" "$(has "$1")"; }
nonempty() { [ -n "$1" ] && echo 1 || echo 0; }

# sc <python 運算式>：s＝這次回應的 structuredContent（解析失敗回空字串）。
sc() {
	MSYS_NO_PATHCONV=1 python -I -c '
import json, sys
sys.stdout.reconfigure(encoding="utf-8")  # -I 不讀 PYTHONIOENCODING
raw = open(sys.argv[1], encoding="utf-8").read()
if raw.lstrip().startswith("event:"):
    raw = "".join(l[5:] for l in raw.splitlines() if l.startswith("data:"))
try:
    d = json.loads(raw)
    s = (d.get("result") or {}).get("structuredContent") or {}
    v = eval(sys.argv[2])
except Exception:
    v = ""
print("" if v is None else (json.dumps(v) if isinstance(v, (dict, list)) else v))
' "$WTMP/body" "$1" | tr -d '\r'
}

# jargs k v k v …：組 JSON 物件。鍵前綴 i: 整數、b: 布林（1／0）、j: 原樣 JSON。
jargs() {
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

# approve_resend <key> <id> <tool> <args>：第一次要開核准單 → CLI 核准 → 帶 _ys_approval_id 重送。APPROVAL 是單號。
approve_resend() {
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

# 代理 A 的 REST 路由授權全部拿掉（開始前與結束時；CSV 的授權欄有空白會被加引號）。
clear_route_grants() {
	local category prefix
	wpcli ys-mcp route-grant list "$AGENT_A" --format=csv | tail -n +2 | tr -d '"' | cut -d, -f1 | while read -r category prefix; do
		[ -n "$prefix" ] && wpcli ys-mcp route-grant remove "$AGENT_A" "$category" "$prefix" </dev/null >/dev/null
	done
}

cleanup() {
	echo "== 清理（只刪 ${TAG} 開頭的測試資料） =="
	clear_route_grants
	local ids
	ids=$(wpcli db query "\"SELECT ID FROM ${PREFIX}posts WHERE post_title LIKE '${TAG}%' AND post_type IN ('post','page','attachment','wp_navigation')\"" --skip-column-names | tr '\n' ' ')
	[ -n "${ids// /}" ] && wpcli post delete $ids --force >/dev/null
	local menus
	menus=$(wpcli db query "\"SELECT t.term_id FROM ${PREFIX}terms t JOIN ${PREFIX}term_taxonomy x ON x.term_id=t.term_id WHERE x.taxonomy='nav_menu' AND t.name LIKE '${TAG}%'\"" --skip-column-names | tr '\n' ' ')
	[ -n "${menus// /}" ] && wpcli menu delete $menus >/dev/null
	wpcli db query "\"SELECT x.taxonomy, t.term_id FROM ${PREFIX}terms t JOIN ${PREFIX}term_taxonomy x ON x.term_id=t.term_id WHERE t.name LIKE '${TAG}%'\"" --skip-column-names | while read -r tax tid; do
		[ -n "$tid" ] && wpcli term delete "$tax" "$tid" </dev/null >/dev/null
	done
	local users
	users=$(wpcli db query "\"SELECT ID FROM ${PREFIX}users WHERE user_login LIKE '${TAG}u-%'\"" --skip-column-names | tr '\n' ' ')
	[ -n "${users// /}" ] && wpcli user delete $users --yes >/dev/null
	local left
	left=$(wpcli db query "\"SELECT (SELECT COUNT(*) FROM ${PREFIX}posts WHERE post_title LIKE '${TAG}%' OR (post_type='nav_menu_item' AND post_title LIKE '${TAG}%')) + (SELECT COUNT(*) FROM ${PREFIX}terms WHERE name LIKE '${TAG}%') + (SELECT COUNT(*) FROM ${PREFIX}users WHERE user_login LIKE '${TAG}u-%') + (SELECT COUNT(*) FROM ${PREFIX}comments WHERE comment_author LIKE '${TAG}%')\"" --skip-column-names)
	local files
	files=$(ssh -o BatchMode=yes "$SSH_HOST" "cd '$WP_PATH' && find wp-content/uploads -name '${TAG}*' | wc -l" | tr -d '\r ')
	LAST_BODY="資料列 $left、uploads 檔案 $files"
	check "清理完：測試文章、分類、選單、使用者、留言、上傳檔都沒有了（$LAST_BODY）" "$([ "$left" = "0" ] && [ "$files" = "0" ] && echo 1 || echo 0)"
	echo
	echo "合計：$PASS 通過，$FAIL 失敗"
	if [ "$FAIL" -gt 0 ]; then
		exit 1
	fi
}
trap cleanup EXIT
clear_route_grants

echo "== 1. 工具清單 =="
wpcli ys-mcp grant set "$AGENT_A" --pack=core >/dev/null
CORE_NAMES=$(wpcli ys-mcp tools --format=csv | awk -F, '$3 ~ /^ys-mcp-core/ { print $2 }')
N=$(printf '%s\n' "$CORE_NAMES" | grep -c .)
rpc "$KEY_A" '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
MISSING=''
for t in $CORE_NAMES; do
	case "$LAST_BODY" in *"\"name\":\"$t\""*) ;; *) MISSING="$MISSING $t" ;; esac
done
check "core 包 90 個工具（$N），A 授權後 tools/list 全部列出（缺：${MISSING:-無}）" "$([ "$N" = "90" ] && [ -z "$MISSING" ] && echo 1 || echo 0)"
check "rest-request 帶 _ys_approval_id、說明是依路由授權" "$(both "$(has 'ys-mcp__rest-request')" "$(has '_ys_approval_id')")"
wpcli ys-mcp grant set "$AGENT_E" --pack=core >/dev/null
rpc "$KEY_E" '{"jsonrpc":"2.0","id":2,"method":"tools/list"}'
check "E（編輯）tools/list 不列 user-create、plugin-activate、site-identity-update" "$(both "$(has 'ys-mcp__block-update')" "$(both "$(hasnt 'ys-mcp__user-create')" "$(both "$(hasnt 'ys-mcp__plugin-activate')" "$(hasnt 'ys-mcp__site-identity-update')")")")"

echo "== 2. 媒體 =="
call "$KEY_A" 10 media-upload "$(jargs filename "${TAG}pixel.png" data "$PNG_B64" alt "${TAG}alt")"
MEDIA_ID=$(sc 's.get("id")')
MEDIA_URL=$(sc 's.get("url")')
check "media-upload base64 PNG（#$MEDIA_ID）" "$(both "$(ok)" "$(nonempty "$MEDIA_ID")")"
check "上傳的檔案在 uploads 裡、網址讀得到" "$(fetch "$MEDIA_URL"; [ "$LAST_CODE" = "200" ] && echo 1 || echo 0)"
EVIL=$(printf '<?php echo 1; ?>' | base64 | tr -d '\n')
call "$KEY_A" 11 media-upload "$(jargs filename "${TAG}evil.png" data "$EVIL")"
check "偽裝成 PNG 的 PHP → 拒收" "$(err)"
POLY=$( (printf '%s' "$PNG_B64" | base64 -d; printf '<?php system($_GET[1]); ?>') | base64 | tr -d '\n')
call "$KEY_A" 12 media-upload "$(jargs filename "${TAG}poly.png" data "$POLY")"
check "PNG 後面夾 PHP → 拒收" "$(err)"
call "$KEY_A" 13 media-upload "$(jargs filename "${TAG}page.html" data "$(printf '<h1>x</h1>' | base64 | tr -d '\n')")"
check "HTML 檔 → 拒收" "$(err)"
call "$KEY_A" 14 media-upload "$(jargs filename "${TAG}icon.svg" data "$(printf '<svg xmlns="http://www.w3.org/2000/svg"><circle r="1"/></svg>' | base64 | tr -d '\n')")"
check "SVG（設定沒開）→ 拒收並說明" "$(errhas 'SVG')"
for bad in 'http://127.0.0.1/wp-login.php' 'http://169.254.169.254/latest/meta-data/' 'http://10.0.0.83/' 'http://localhost/x.png' 'https://example.com:8443/x.png' 'file:///etc/passwd'; do
	call "$KEY_A" 15 media-sideload "$(jargs url "$bad")"
	check "media-sideload 內部或不合規網址 → 拒絕（$bad）" "$(err)"
done
call "$KEY_A" 16 media-sideload "$(jargs url "$EXT_IMAGE" filename "${TAG}wmark.png")"
SIDE_ID=$(sc 's.get("id")')
check "media-sideload 公開網址（#$SIDE_ID）" "$(both "$(ok)" "$(nonempty "$SIDE_ID")")"
call "$KEY_A" 17 media-update "$(jargs i:media_id "${MEDIA_ID:-0}" alt "${TAG}新替代文字" caption "${TAG}說明")"
call "$KEY_A" 18 media-get "$(jargs i:media_id "${MEDIA_ID:-0}")"
check "media-update 後 media-get 讀回 alt 與 caption" "$(both "$(ok)" "$(both "$(has "${TAG}新替代文字")" "$(has "${TAG}說明")")")"

echo "== 3. 文章與區塊 =="
CONTENT='<!-- wp:heading -->
<h2 class="wp-block-heading">ysmcpw1 標題</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>第一段</p>
<!-- /wp:paragraph -->

<!-- wp:group {"style":{}} -->
<div class="wp-block-group"><!-- wp:paragraph -->
<p>群組裡的段落</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->'
call "$KEY_A" 20 post-create "$(jargs title "${TAG}post" content "$CONTENT")"
POST_ID=$(sc 's["post"]["id"]')
check "post-create 測試草稿（#$POST_ID）" "$(both "$(ok)" "$(nonempty "$POST_ID")")"
call "$KEY_A" 21 blocks-get "$(jargs i:post_id "${POST_ID:-0}")"
HASH=$(sc 's.get("content_hash")')
check "blocks-get：路徑、名稱、{} 保留、content_hash" "$(both "$(ok)" "$(both "$(nonempty "$HASH")" "$(both "$(has '"path":"2.0"')" "$(has '"style":{}')")")")"
call "$KEY_A" 22 block-update "$(jargs i:post_id "$POST_ID" expected_hash "$HASH" path 0 j:attributes '{"level":3}')"
NEW_HASH=$(sc 's.get("content_hash")')
check "block-update 改 core/heading level=3" "$(both "$(ok)" "$(nonempty "$NEW_HASH")")"
call "$KEY_A" 23 block-update "$(jargs i:post_id "$POST_ID" expected_hash "$HASH" path 0 j:attributes '{"level":4}')"
check "舊的 expected_hash → 拒絕（樂觀鎖）" "$(err)"
HASH="$NEW_HASH"
call "$KEY_A" 24 block-update "$(jargs i:post_id "$POST_ID" expected_hash "$HASH" path 0 j:attributes '{"level":"abc"}')"
check "屬性型別不對（level=abc）→ 拒絕" "$(err)"
IMG="<!-- wp:image {\"id\":${MEDIA_ID:-0},\"sizeSlug\":\"full\",\"linkDestination\":\"none\"} -->
<figure class=\"wp-block-image size-full\"><img src=\"${MEDIA_URL}\" alt=\"${TAG}圖\" class=\"wp-image-${MEDIA_ID:-0}\"/></figure>
<!-- /wp:image -->"
call "$KEY_A" 25 block-insert "$(jargs i:post_id "$POST_ID" expected_hash "$HASH" after_path 0 markup "$IMG")"
HASH=$(sc 's.get("content_hash")')
check "block-insert core/image（用剛上傳的圖）" "$(both "$(ok)" "$(nonempty "$HASH")")"
call "$KEY_A" 26 blocks-get "$(jargs i:post_id "$POST_ID")"
check "讀回：heading level 3、image 在第 2 個、圖片 class 對" "$(both "$(has '"level":3')" "$(both "$(has "wp-image-${MEDIA_ID:-0}")" "$( [ "$(sc '[b["name"] for b in s["blocks"]][1]')" = "core/image" ] && echo 1 || echo 0)")")"
STORED=$(wpcli post get "$POST_ID" --field=content)
check "資料庫裡的內容：group 的 {} 沒被改成 []" "$(case "$STORED" in *'"style":{}'*) echo 1 ;; *) echo 0 ;; esac)"
call "$KEY_A" 27 block-insert "$(jargs i:post_id "$POST_ID" expected_hash "$HASH" markup '<!-- wp:column --><div class="wp-block-column"></div><!-- /wp:column -->')"
check "core/column 放最外層（parent 限制）→ 拒絕" "$(err)"
call "$KEY_A" 28 block-move "$(jargs i:post_id "$POST_ID" expected_hash "$HASH" path 2 parent_path 3 i:index 0)"
HASH=$(sc 's.get("content_hash")')
check "block-move 把段落移進 group" "$(both "$(ok)" "$(nonempty "$HASH")")"
call "$KEY_A" 29 blocks-get "$(jargs i:post_id "$POST_ID" i:html_chars 0)"
check "讀回：group 裡有 2 個段落、最外層剩 3 個" "$( [ "$(sc 'len(s["blocks"][2].get("children", []))')" = "2" ] && [ "$(sc 'len(s["blocks"])')" = "3" ] && echo 1 || echo 0)"
call "$KEY_A" 30 block-duplicate "$(jargs i:post_id "$POST_ID" expected_hash "$HASH" path 0)"
HASH=$(sc 's.get("content_hash")')
check "block-duplicate heading" "$(both "$(ok)" "$(nonempty "$HASH")")"
approve_resend "$KEY_A" 31 block-delete "$(jargs i:post_id "$POST_ID" expected_hash "$HASH" path 1)"
check "block-delete 走核准（#$APPROVAL）後刪掉複製的 heading" "$(ok)"
call "$KEY_A" 33 blocks-get "$(jargs i:post_id "$POST_ID" i:html_chars 0)"
HASH=$(sc 's.get("content_hash")')
check "讀回：最外層回到 3 個（heading、image、group）" "$( [ "$(sc '",".join(b["name"] for b in s["blocks"])')" = "core/heading,core/image,core/group" ] && echo 1 || echo 0)"

echo "== 4. 複製、預覽連結、修訂版本、精選圖片、meta =="
call "$KEY_A" 40 post-featured-image-set "$(jargs i:post_id "$POST_ID" i:media_id "${MEDIA_ID:-0}")"
check "post-featured-image-set" "$(ok)"
call "$KEY_A" 41 post-duplicate "$(jargs i:post_id "$POST_ID" title "${TAG}dup")"
DUP_ID=$(sc 's["post"]["id"]')
check "post-duplicate 成草稿（#$DUP_ID）" "$(both "$(ok)" "$(nonempty "$DUP_ID")")"
call "$KEY_A" 42 preview-link-create "$(jargs i:post_id "$POST_ID" i:hours 1)"
PREVIEW=$(sc 's.get("url")')
check "preview-link-create" "$(both "$(ok)" "$(nonempty "$PREVIEW")")"
fetch "$PREVIEW"
check "預覽網址免登入看得到草稿、帶 noindex" "$(both "$( [ "$LAST_CODE" = "200" ] && echo 1 || echo 0)" "$(both "$(has 'ysmcpw1 標題')" "$(printf '%s' "$LAST_HEADERS" | grep -qi '^x-robots-tag: .*noindex' && echo 1 || echo 0)")")"
fetch "${PREVIEW%=*}=0000000000000000000000000000000000000000000000000000000000000000"
check "錯的權杖看不到草稿" "$(hasnt 'ysmcpw1 標題')"
call "$KEY_A" 43 preview-link-revoke "$(jargs i:post_id "$POST_ID")"
fetch "$PREVIEW"
check "撤銷後原網址看不到" "$(hasnt 'ysmcpw1 標題')"
call "$KEY_A" 44 revisions-list "$(jargs i:post_id "$POST_ID")"
REV_ID=$(sc 's["items"][-1]["id"]')
check "revisions-list（區塊寫入前都有存修訂版）" "$(both "$(ok)" "$( [ "$(sc 's.get("total")')" -ge 3 ] 2>/dev/null && echo 1 || echo 0)")"
call "$KEY_A" 45 revision-compare "$(jargs i:post_id "$POST_ID" from "$REV_ID" to current)"
check "revision-compare 最早一版 vs 目前" "$(okhas 'wp:image')"
call "$KEY_A" 46 post-meta-get "$(jargs i:post_id "$POST_ID")"
check "post-meta-get" "$(ok)"
call "$KEY_A" 47 post-schedule "$(jargs i:post_id "$DUP_ID" date '2001-01-01 00:00:00')"
check "post-schedule 過去時間 → 拒絕" "$(err)"

echo "== 5. 分類與標籤 =="
call "$KEY_A" 50 term-create "$(jargs taxonomy category name "${TAG}cat")"
TERM_ID=$(sc 's["term"]["id"]')
check "term-create 分類（#$TERM_ID）" "$(both "$(ok)" "$(nonempty "$TERM_ID")")"
call "$KEY_A" 51 terms-assign "$(jargs i:post_id "$POST_ID" taxonomy category j:terms "[${TERM_ID:-0}]" mode replace)"
check "terms-assign 分類（replace）" "$(ok)"
call "$KEY_A" 52 terms-assign "$(jargs i:post_id "$POST_ID" taxonomy post_tag j:terms "[\"${TAG}tag\"]" mode append)"
check "terms-assign 標籤用名稱（沒有就建立）" "$(ok)"
TERMS=$(wpcli post term list "$POST_ID" category post_tag --fields=name --format=csv)
check "讀回文章的分類標籤（$(echo $TERMS | tr '\n' ' ')）" "$(case "$TERMS" in *"${TAG}cat"*"${TAG}tag"*|*"${TAG}tag"*"${TAG}cat"*) echo 1 ;; *) echo 0 ;; esac)"
call "$KEY_A" 53 term-update "$(jargs taxonomy category i:term_id "${TERM_ID:-0}" name "${TAG}cat2")"
check "term-update 改名" "$(ok)"
DEFAULT_CAT=$(wpcli option get default_category)
call "$KEY_A" 54 term-delete "$(jargs taxonomy category i:term_id "$DEFAULT_CAT")"
check "term-delete 預設分類 → 拒絕（不開單）" "$(both "$(err)" "$([ -z "$(approval_id)" ] && echo 1 || echo 0)")"
approve_resend "$KEY_A" 55 term-delete "$(jargs taxonomy category i:term_id "${TERM_ID:-0}")"
check "term-delete 走核准（#$APPROVAL）後刪除" "$(ok)"
check "讀回分類已刪除" "$([ -z "$(wpcli term get category "${TERM_ID:-0}" --field=term_id | grep -E '^[0-9]+$')" ] && echo 1 || echo 0)"

echo "== 6. 選單與 Navigation =="
call "$KEY_A" 60 menu-create "$(jargs name "${TAG}menu")"
MENU_ID=$(sc 's.get("menu_id")')
check "menu-create（#$MENU_ID）" "$(both "$(ok)" "$(nonempty "$MENU_ID")")"
call "$KEY_A" 61 menu-item-add "$(jargs i:menu_id "${MENU_ID:-0}" title "${TAG}item" url 'https://example.com/a')"
ITEM_ID=$(sc 's["item"]["id"]')
check "menu-item-add 自訂網址（#$ITEM_ID）" "$(both "$(ok)" "$(nonempty "$ITEM_ID")")"
call "$KEY_A" 62 menu-item-add "$(jargs i:menu_id "${MENU_ID:-0}" title x url 'javascript:alert(1)')"
check "javascript: 網址 → 拒絕" "$(err)"
call "$KEY_A" 63 menu-item-add "$(jargs i:menu_id "${MENU_ID:-0}" type post_type object post i:object_id "$POST_ID")"
check "menu-item-add 指向文章" "$(ok)"
call "$KEY_A" 64 menu-item-update "$(jargs i:item_id "${ITEM_ID:-0}" title "${TAG}item2")"
call "$KEY_A" 65 menu-get "$(jargs i:menu_id "${MENU_ID:-0}")"
check "menu-item-update 只改標題、網址還在；選單有 2 個項目" "$(both "$(has "${TAG}item2")" "$(both "$(has 'https://example.com/a')" "$( [ "$(sc 'len(s.get("items", []))')" = "2" ] && echo 1 || echo 0)")")"
approve_resend "$KEY_A" 66 menu-delete "$(jargs i:menu_id "${MENU_ID:-0}")"
check "menu-delete 走核准（#$APPROVAL）" "$(ok)"
call "$KEY_A" 68 navigation-create "$(jargs title "${TAG}nav" markup '<!-- wp:navigation-link {"label":"A","url":"https://example.com/a","kind":"custom"} /-->')"
NAV_ID=$(sc 's.get("navigation_id")')
NAV_HASH=$(sc 's.get("content_hash")')
check "navigation-create（#$NAV_ID）" "$(both "$(ok)" "$(nonempty "$NAV_ID")")"
call "$KEY_A" 69 navigation-link-add "$(jargs i:navigation_id "${NAV_ID:-0}" expected_hash "$NAV_HASH" label "${TAG}link" i:post_id "$POST_ID")"
check "navigation-link-add 指向文章" "$(ok)"
call "$KEY_A" 70 navigation-get "$(jargs i:navigation_id "${NAV_ID:-0}")"
check "navigation-get 有兩個連結" "$(both "$(has "${TAG}link")" "$(has 'https://example.com/a')")"

echo "== 7. 留言 =="
CID=$(wpcli comment create --comment_post_ID="$POST_ID" --comment_author="${TAG}visitor" --comment_author_email="${TAG}visitor@example.invalid" --comment_content="${TAG}留言" --comment_approved=0 --porcelain | grep -E '^[0-9]+$' | head -1)
call "$KEY_A" 80 comments-list "$(jargs i:post_id "$POST_ID" status all)"
check "comments-list 有測試留言、email 遮蔽" "$(both "$(has "${TAG}留言")" "$(hasnt "${TAG}visitor@example.invalid")")"
call "$KEY_A" 81 comment-moderate "$(jargs i:comment_id "${CID:-0}" action approve)"
check "comment-moderate approve" "$(ok)"
call "$KEY_A" 82 comment-reply "$(jargs i:comment_id "${CID:-0}" content "${TAG}回覆")"
REPLY_ID=$(sc 's.get("comment_id")')
check "comment-reply（#$REPLY_ID）" "$(both "$(ok)" "$(nonempty "$REPLY_ID")")"
call "$KEY_A" 83 comment-delete "$(jargs i:comment_id "${REPLY_ID:-0}")"
check "comment-delete 已核准的留言 → 拒絕（只收垃圾或垃圾桶）" "$(both "$(err)" "$([ -z "$(approval_id)" ] && echo 1 || echo 0)")"
call "$KEY_A" 84 comment-moderate "$(jargs i:comment_id "${CID:-0}" action spam)"
approve_resend "$KEY_A" 85 comment-delete "$(jargs i:comment_id "${CID:-0}")"
check "comment-delete 垃圾留言走核准（#$APPROVAL）" "$(ok)"

echo "== 8. 使用者 =="
call "$KEY_A" 90 users-list "$(jargs search ysmcpw1)"
check "users-list email 遮蔽" "$(both "$(ok)" "$(hasnt '@example.invalid')")"
call "$KEY_A" 91 user-create "$(jargs username "${TAG}u-admin" email "${TAG}u-admin@example.invalid" role administrator b:send_email 0)"
check "user-create 指派 administrator → 拒絕（不開單）" "$(both "$(errhas '網站管理能力')" "$([ -z "$(approval_id)" ] && echo 1 || echo 0)")"
approve_resend "$KEY_A" 92 user-create "$(jargs username "${TAG}u-sub" email "${TAG}u-sub@example.invalid" role subscriber b:send_email 0)"
NEW_UID=$(sc 's["user"]["id"]')
check "user-create subscriber 走核准（#$APPROVAL）後建立（#$NEW_UID）、不回密碼" "$(both "$(ok)" "$(both "$(nonempty "$NEW_UID")" "$(hasnt 'user_pass')")")"
check "讀回：帳號存在、角色 subscriber" "$( [ "$(wpcli user get "${NEW_UID:-0}" --field=roles)" = "subscriber" ] && echo 1 || echo 0)"
call "$KEY_A" 94 user-role-update "$(jargs i:user_id "${NEW_UID:-0}" role administrator)"
check "user-role-update 升成 administrator → 拒絕" "$(both "$(err)" "$([ -z "$(approval_id)" ] && echo 1 || echo 0)")"
A_UID=$(wpcli user get "$ADMIN_LOGIN" --field=ID)
call "$KEY_A" 95 user-role-update "$(jargs i:user_id "${A_UID:-0}" role editor)"
check "user-role-update 改自己 → 拒絕" "$(err)"
approve_resend "$KEY_A" 96 user-role-update "$(jargs i:user_id "${NEW_UID:-0}" role contributor)"
check "user-role-update subscriber→contributor 走核准（#$APPROVAL）" "$(both "$(ok)" "$( [ "$(wpcli user get "${NEW_UID:-0}" --field=roles)" = "contributor" ] && echo 1 || echo 0)")"
call "$KEY_E" 98 user-create "$(jargs username "${TAG}u-e" email "${TAG}u-e@example.invalid" role subscriber b:send_email 0)"
check "E（編輯）呼叫 user-create → 拒絕" "$(err)"

echo "== 9. 網站設定、外掛主題、維護（只測讀取與拒絕路徑，不改網站設定） =="
call "$KEY_A" 100 site-settings-get '{}'
check "site-settings-get" "$(both "$(ok)" "$(has 'timezone')")"
call "$KEY_A" 101 site-timezone-update '{"timezone":"Mars/Base"}'
check "site-timezone-update 亂寫的時區 → 拒絕" "$(err)"
call "$KEY_A" 102 site-front-page-update "$(jargs show_on_front page i:front_page_id "$DUP_ID")"
check "site-front-page-update 指到草稿 → 拒絕" "$(err)"
call "$KEY_A" 103 plugins-list '{}'
check "plugins-list 列出 ys-mcp（is_ys_mcp）" "$(both "$(ok)" "$(has '"is_ys_mcp":true')")"
call "$KEY_A" 104 plugin-deactivate '{"plugin":"ys-mcp/ys-mcp.php"}'
check "plugin-deactivate YS MCP 本身 → 拒絕（不開單）" "$(both "$(err)" "$([ -z "$(approval_id)" ] && echo 1 || echo 0)")"
call "$KEY_A" 105 plugin-update '{"plugin":"ys-mcp/ys-mcp.php"}'
check "plugin-update YS MCP 本身 → 拒絕" "$(err)"
call "$KEY_A" 106 themes-list '{}'
CUR_THEME=$(sc 's.get("active")')
call "$KEY_A" 107 theme-activate "$(jargs stylesheet "$CUR_THEME")"
check "theme-activate 目前的主題 → 拒絕（$CUR_THEME）" "$(err)"
call "$KEY_A" 108 cron-events-list '{}'
check "cron-events-list" "$(ok)"
call "$KEY_A" 109 cron-event-run '{"hook":"ys_mcp_daily_cleanup","timestamp":1,"key":"00000000000000000000000000000000"}'
check "cron-event-run 本外掛／金流類事件 → 拒絕" "$(errhas '不能用 YS MCP 手動執行')"
call "$KEY_A" 110 debug-log-tail '{"lines":5}'
check "debug-log-tail" "$(ok)"
call "$KEY_A" 111 transients-clear '{}'
check "transients-clear expired" "$(ok)"

echo "== 10. 受控 REST 通道 =="
call "$KEY_A" 120 rest-request '{"method":"GET","path":"/wp/v2/posts"}'
check "沒有路由授權 → 拒絕" "$(errhas '沒有被授權')"
OUT=$(wpcli ys-mcp route-grant set "$AGENT_A" GET /ys-mcp/v1)
LAST_BODY="$OUT"
check "封鎖的路由不能授權（GET /ys-mcp/v1）" "$(has '不能授權')"
OUT=$(wpcli ys-mcp route-grant set "$AGENT_A" POST /wp/v2/users)
LAST_BODY="$OUT"
check "POST /wp/v2/users 不能授權" "$(has '不能授權')"
OUT=$(wpcli ys-mcp route-grant set "$AGENT_A" GET /wp/v2/posts)
LAST_BODY="$OUT"
check "授權 GET /wp/v2/posts" "$(has 'Success')"
call "$KEY_A" 121 rest-request "$(jargs method GET path /wp/v2/posts j:params '{"status":"draft","search":"ysmcpw1"}' fields 'id,title,status')"
check "授權後 GET 成功、讀到測試草稿" "$(both "$(ok)" "$(has "${TAG}post")")"
call "$KEY_A" 122 rest-request "$(jargs method GET path "/wp/v2/posts/$POST_ID" fields 'id,title')"
check "前綴涵蓋 /wp/v2/posts/{id}" "$(ok)"
call "$KEY_A" 123 rest-request '{"method":"GET","path":"/wp/v2/pages"}'
check "沒授權的 /wp/v2/pages → 拒絕" "$(err)"
call "$KEY_A" 124 rest-request '{"method":"GET","path":"/ys-mcp/v1/mcp"}'
check "封鎖的路由呼叫 → 拒絕" "$(err)"
call "$KEY_A" 125 rest-routes-list '{}'
check "rest-routes-list 列出已授權的 GET /wp/v2/posts" "$(both "$(ok)" "$(has 'GET /wp/v2/posts')")"
wpcli ys-mcp route-grant set "$AGENT_A" POST /wp/v2/posts >/dev/null
call "$KEY_A" 126 rest-request "$(jargs method POST path "/wp/v2/posts/$DUP_ID" j:params '{"excerpt":"ysmcpw1 REST 摘要"}')"
check "POST（自動）改摘要" "$(both "$(ok)" "$(case "$(wpcli post get "${DUP_ID:-0}" --field=excerpt)" in *'REST 摘要'*) echo 1 ;; *) echo 0 ;; esac)")"
wpcli ys-mcp route-grant set "$AGENT_A" DELETE /wp/v2/posts >/dev/null
approve_resend "$KEY_A" 127 rest-request "$(jargs method DELETE path "/wp/v2/posts/$DUP_ID")"
check "DELETE 走核准（#$APPROVAL）後移到垃圾桶" "$(both "$(ok)" "$( [ "$(wpcli post get "${DUP_ID:-0}" --field=post_status)" = "trash" ] && echo 1 || echo 0)")"
APPROVAL_RISK=$(wpcli ys-mcp approval list --status=all --format=csv | grep "^${APPROVAL:-x}," | cut -d, -f4)
LAST_BODY="$APPROVAL_RISK"
check "DELETE 的核准單記的是 destructive（$APPROVAL_RISK）" "$(has 'destructive')"

echo "== 11. 後台 REST 路由授權（AJAX） =="
JAR="$TMP_DIR/jar-admin"
LINK=$(wpcli login create "$ADMIN_LOGIN" --url-only | grep -o 'https\?://[^[:space:]]*' | head -1)
rm -f "$JAR"
[ -n "$LINK" ] && curl -sS --max-time 60 -o /dev/null -c "$JAR" -b "$JAR" -L "$LINK"
fetch "$SITE/wp-admin/admin.php?page=ys-mcp&tab=agents&agent=$AGENT_A" -b "$JAR"
check "代理頁有「REST 路由授權」卡片與搜尋框、沒有 PHP 錯誤" "$(both "$(has 'REST 路由授權')" "$(both "$(has 'data-ys-mcp-route-search')" "$(hasnt 'Fatal error')")")"
NONCE=$(printf '%s' "$LAST_BODY" | grep -o 'ysMcpAdmin = {[^}]*' | grep -o '"nonce":"[a-z0-9]*"' | head -1 | sed 's/.*:"//; s/"$//')
fetch "$AJAX" -b "$JAR" --data-urlencode "action=ys_mcp_route_grants_save" --data-urlencode "nonce=$NONCE" --data-urlencode "agent_id=$AGENT_A" --data-urlencode "routes[GET /ys-mcp/v1]=auto"
AJAX_MSG=$(sc 'd["data"]["message"]')
check "AJAX：封鎖的路由 → 400、不存（$AJAX_MSG）" "$(both "$(has '"success":false')" "$( [ "$LAST_CODE" = "400" ] && case "$AJAX_MSG" in *不能授權*) echo 1 ;; *) echo 0 ;; esac || echo 0)")"
fetch "$AJAX" -b "$JAR" --data-urlencode "action=ys_mcp_route_grants_save" --data-urlencode "nonce=$NONCE" --data-urlencode "agent_id=$AGENT_A" --data-urlencode "routes[GET /wp/v2/pages]=auto" --data-urlencode "routes[GET /wp/v2/posts]=approval"
check "AJAX：存兩條（GET /wp/v2/pages 自動、GET /wp/v2/posts 要核准）" "$(has '"success":true')"
LIST=$(wpcli ys-mcp route-grant list "$AGENT_A" --format=csv | tr -d '"')
LAST_BODY="$LIST"
check "讀回：只剩這兩條（整批取代）" "$(both "$(has 'GET /wp/v2/pages,auto')" "$(both "$(has 'GET /wp/v2/posts,approval')" "$(hasnt 'DELETE /wp/v2/posts')")")"
call "$KEY_A" 130 rest-request "$(jargs method GET path "/wp/v2/posts/$POST_ID" fields id)"
check "GET /wp/v2/posts 改成要核准後 → 開核准單" "$(both "$(err)" "$(nonempty "$(approval_id)")")"
fetch "$AJAX" -b "$JAR" --data-urlencode "action=ys_mcp_route_grants_save" --data-urlencode "nonce=bad" --data-urlencode "agent_id=$AGENT_A"
check "AJAX：nonce 錯 → 403" "$( [ "$LAST_CODE" = "403" ] && echo 1 || echo 0)"
rm -f "$JAR"
