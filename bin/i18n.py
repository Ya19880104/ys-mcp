#!/usr/bin/env python3
"""翻譯檔：從程式抽出原文、檢查有沒有漏翻、產生外掛要載入的檔案

    python bin/i18n.py todo  <set> <lang>     列出還沒翻的原文（JSON 陣列）
    python bin/i18n.py build                  產生 languages/*.php
    python bin/i18n.py check                  漏翻、佔位符對不上、譯文殘留中文、產生的檔案過期 → 結束碼 1

set：hub（內附 Hub Client 的介面）、ui（PHP 的 __() 系列，domain ys-mcp）、js（ys-mcp-admin.js 的 __()）、tools（YSI18n::ai/label/describe 的文字與 languages/src/tools.json）。
lang：en、ja。譯文放 languages/src/<set>*.<lang>.json（原文: 譯文；檔名可以分段，例 ui-console.ja.json）。
tools.json 是工具註冊時的文字（tests/dump-tool-strings.php 在裝齊外掛的網站倒出來），kind 只有參數說明的不用日文。
"""
import json, pathlib, re, sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
SRC = ROOT / 'languages' / 'src'
HAN = re.compile(r'[\u3400-\u9fff]')
# 只有全形標點的格式字串（例 %1$s（%2$s））也要翻
WIDE = re.compile(r'[\u3000-\u303f\u3400-\u9fff\uff00-\uffef]')
KANA = re.compile(r'[\u3040-\u30ff]')
STR = r"""('(?:[^'\\]|\\.)*'|"(?:[^"\\]|\\.)*")"""
UI = re.compile(r"\b(?:esc_html__|esc_attr__|esc_html_e|esc_attr_e|__|_e)\(\s*" + STR + r"\s*,\s*'ys-mcp'", re.S)
HUB = re.compile(UI.pattern.replace("'ys-mcp'", "'ys-plugin-hub-client'"), re.S)
UX = re.compile(r"\b(?:_x|esc_html_x|esc_attr_x|_n|_nx)\(\s*" + STR, re.S)
AI = re.compile(r"\bYSI18n::(?:ai|label|describe)\(\s*" + STR + r"\s*[,)]", re.S)
JS = re.compile(r"(?<![\w.])__\(\s*" + STR, re.S)
PH = re.compile(r'%(?:\d+\$)?[sd]|%%|\{\w+\}|<[^>]+>|`[^`]*`|https?://[\w./-]+')


def unquote(s, js=False):
    q, b = s[0], s[1:-1]
    if q == "'" and not js:
        return b.replace("\\'", "'").replace('\\\\', '\\')
    return re.sub(r'\\(.)', lambda m: {'n': '\n', 't': '\t'}.get(m[1], m[1]), b)


def php_files():
    for d in ('src', 'templates'):
        yield from sorted((ROOT / d).rglob('*.php'))
    yield ROOT / 'ys-mcp.php'


def sources():
    out = {'ui': {}, 'js': {}, 'tools': {}, 'hub': {}}
    bad = []
    for p in php_files():
        t = p.read_text('utf-8')
        rel = p.relative_to(ROOT).as_posix()
        for m in UI.finditer(t):
            out['ui'][unquote(m[1])] = rel
        for m in UX.finditer(t):
            if HAN.search(m[1]):
                bad.append(f'{rel}：不要用 _x／_n，改用 __()：{m[1][:40]}')
        if p.name != 'YSI18n.php':
            for m in AI.finditer(t):
                out['tools'][unquote(m[1])] = rel
    head = re.search(r'^ \* Description:\s*(.+)$', (ROOT / 'ys-mcp.php').read_text('utf-8'), re.M)
    out['ui'][head[1].strip()] = 'ys-mcp.php'
    p = ROOT / 'assets/js/ys-mcp-admin.js'
    for m in JS.finditer(p.read_text('utf-8')):
        out['js'][unquote(m[1], True)] = 'assets/js/ys-mcp-admin.js'
    # 內附的 Hub Client 自己沒有翻譯檔，由 YS MCP 帶著（不改它的程式）
    for p in sorted((ROOT / 'vendor').rglob('*.php')):
        for m in HUB.finditer(p.read_text('utf-8')):
            out['hub'][unquote(m[1])] = p.relative_to(ROOT).as_posix()
    f = SRC / 'tools.json'
    kinds = json.loads(f.read_text('utf-8')) if f.exists() else {}
    for s in kinds:
        out['tools'].setdefault(s, 'tools.json')
    out = {k: {s: r for s, r in v.items() if WIDE.search(s)} for k, v in out.items()}
    only_en = {s for s, k in kinds.items() if set(k) <= {'schema'}} | {
        s for s, r in out['tools'].items() if r != 'tools.json' and s not in kinds}
    return out, only_en, bad


def translations(set_, lang):
    out = {}
    for f in sorted(SRC.glob(f'{set_}*.{lang}.json')):
        for k, v in json.loads(f.read_text('utf-8')).items():
            if v:
                out[k] = v
    return out


def php_array(d):
    q = lambda s: "'" + s.replace('\\', '\\\\').replace("'", "\\'") + "'"
    return '[\n' + ''.join(f'\t{q(k)} => {q(v)},\n' for k, v in sorted(d.items())) + ']'


def outputs(src):
    res = {}
    note = "// 由 bin/i18n.py 產生，不要直接改；譯文在 languages/src/。\n"
    for lang, loc in (('en', 'en_US'), ('ja', 'ja')):
        for s, domain in (('ui', 'ys-mcp'), ('hub', 'ys-plugin-hub-client')):
            ui = {k: v for k, v in translations(s, lang).items() if k in src[s]}
            body = "<?php\n" + note + "return [\n'domain' => '" + domain + "',\n'language' => '" + loc + "',\n'plural-forms' => '" + \
                ('nplurals=2; plural=(n != 1);' if lang == 'en' else 'nplurals=1; plural=0;') + "',\n'messages' => " + php_array(ui) + ",\n];\n"
            res[f'{domain}-{loc}.l10n.php'] = body
        for s in ('js', 'tools'):
            t = {k: v for k, v in translations(s, lang).items() if k in src[s]}
            res[f'{s}-{lang}.php'] = "<?php\n" + note + "defined( 'ABSPATH' ) || exit;\nreturn " + php_array(t) + ";\n"
    return res


def missing(src, only_en, set_, lang):
    have = translations(set_, lang)
    return [s for s in src[set_] if s not in have and not (lang == 'ja' and set_ == 'tools' and s in only_en)]


def main():
    sys.stdout.reconfigure(encoding='utf-8')
    src, only_en, bad = sources()
    cmd = sys.argv[1] if len(sys.argv) > 1 else 'check'
    if cmd == 'todo':
        print(json.dumps(missing(src, only_en, sys.argv[2], sys.argv[3]), ensure_ascii=False, indent=0))
        return
    if cmd == 'build':
        for n, b in outputs(src).items():
            (ROOT / 'languages' / n).write_text(b, 'utf-8', newline='\n')
        print('已產生', {k: len(v) for k, v in src.items()})
        return
    # 英文指引會被當成技能載入：說明最多 300 字；Basic／Token／Bearer 後面接 8 個以上的英數字會被當成登入憑證遮掉。
    for f in sorted((ROOT / 'guides-en').glob('*.md')):
        body = f.read_text('utf-8')
        head = re.search(r'^description: *(.*)$', body, re.M)
        if head and len(head[1]) > 300:
            bad.append(f'{f.name} 的 description 有 {len(head[1])} 字，最多 300')
        hit = re.search(r'\b(?:Bearer|Basic|Token)\s+[A-Za-z0-9._~+/=-]{8,}', body, re.I)
        if hit:
            bad.append(f'{f.name}「{hit[0]}」會被當成登入憑證遮掉，請換個說法')
    for set_ in src:
        for lang in ('en', 'ja'):
            m = missing(src, only_en, set_, lang)
            if m:
                bad.append(f'{set_} {lang} 漏翻 {len(m)} 條，例：{m[0][:60]}（{src[set_][m[0]]}）')
            for k, v in translations(set_, lang).items():
                if k not in src[set_]:
                    bad.append(f'{set_} {lang} 用不到的譯文：{k[:60]}')
                    continue
                norm = lambda s: sorted(re.sub(r'%\d+\$', '%', x) for x in PH.findall(s) if x[0] == '%' or x[0] == '{')
                if norm(k) != norm(v):
                    bad.append(f'{set_} {lang} 佔位符不同：{k[:50]} → {v[:50]}')
                if set_ != 'tools' and len(re.findall(r'%s|%d', k)) > 1 and '$' not in k:
                    bad.append(f'{set_} 有兩個以上佔位符要編號（%1$s）：{k[:60]}')
                if sorted(re.findall(r'</?\w+', k)) != sorted(re.findall(r'</?\w+', v)):
                    bad.append(f'{set_} {lang} HTML 標籤不同：{k[:50]}')
                if lang == 'en' and HAN.search(v):
                    bad.append(f'{set_} en 殘留中文：{v[:60]}')
                if lang == 'ja' and len(HAN.findall(v)) > 14 and not KANA.search(v):
                    bad.append(f'{set_} ja 像是沒翻：{v[:60]}')
    for n, b in outputs(src).items():
        f = ROOT / 'languages' / n
        if not f.exists() or f.read_text('utf-8') != b:
            bad.append(f'languages/{n} 過期，請執行 python bin/i18n.py build')
    # 指引：每份中文都要有英文，標題數與程式碼區塊數相同
    for g in sorted((ROOT / 'guides').glob('*.md')):
        e = ROOT / 'guides-en' / g.name
        if not e.exists():
            bad.append(f'guides-en/{g.name} 沒有'); continue
        a, b = g.read_text('utf-8'), e.read_text('utf-8')
        cnt = lambda t: (len(re.findall(r'^#+ ', t, re.M)), t.count('```'), len(re.findall(r'^\|', t, re.M)))
        if cnt(a) != cnt(b):
            bad.append(f'guides-en/{g.name} 標題、程式碼區塊、表格列數跟中文版不同：{cnt(a)} {cnt(b)}')
    print('\n'.join(bad) or '翻譯檢查通過')
    sys.exit(1 if bad else 0)


main()
