#!/usr/bin/env python3
"""打包 ys-mcp.zip（給客戶站上傳安裝）

用法（在外掛根目錄或任何地方）：
    python bin/build-zip.py                 # 打包 HEAD，輸出 build/ys-mcp.zip
    python bin/build-zip.py --ref v0.1.0    # 打包指定的 commit／tag
    python bin/build-zip.py --out /path/to/ys-mcp.zip

做法：
- 內容一律取自 git（git archive），只收已提交的檔案；工作目錄裡沒提交的改動、沒追蹤的檔案都不會進 zip。
- 依 .distignore 排除（每行一個路徑；/ 開頭＝從外掛根目錄算；# 開頭是註解）。
- zip 裡的根目錄是 ys-mcp/（WordPress「上傳外掛」會解到 wp-content/plugins/ys-mcp/）。
- 打包後再檢查一次：tests、bin、composer.json、.distignore 這類開發檔不在 zip 裡、外掛主檔在。
"""

import argparse
import fnmatch
import io
import os
import subprocess
import sys
import tarfile
import zipfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SLUG = 'ys-mcp'
# 打包後一定不能出現的路徑（就算 .distignore 被改壞也擋）。
MUST_NOT = ('languages/src/', 'tests/', 'bin/', 'build/', 'composer.json', 'composer.lock', '.distignore', '.gitignore', '.gitattributes', '.git/')
# docs/module-contract.md 要跟著外掛走：module 工具包的指引與回應會叫 AI／模組作者去看這份規範。
MUST_HAVE = ('ys-mcp.php', 'uninstall.php', 'src/', 'guides/', 'guides-en/', 'languages/ys-mcp-en_US.l10n.php', 'languages/ys-mcp-ja.l10n.php', 'languages/tools-en.php', 'languages/tools-ja.php', 'languages/js-en.php', 'languages/js-ja.php', 'docs/module-contract.md', 'docs/content-model.md', 'docs/skills-spec.md', 'vendor/yangsheep/ys-plugin-hub-client/ys-plugin-hub-client.php')


def read_distignore():
    path = os.path.join(ROOT, '.distignore')
    rules = []
    if not os.path.exists(path):
        return rules
    with open(path, encoding='utf-8') as fh:
        for line in fh:
            line = line.strip()
            if not line or line.startswith('#'):
                continue
            rules.append(line)
    return rules


def ignored(rel, rules):
    """rel：相對外掛根目錄、用 / 分隔的路徑。"""
    for rule in rules:
        anchored = rule.startswith('/')
        pat = rule.strip('/')
        if not pat:
            continue
        if '*' in pat:
            target = rel if anchored else os.path.basename(rel)
            if fnmatch.fnmatch(target, pat) or (anchored and fnmatch.fnmatch(rel.split('/')[0], pat)):
                return True
            continue
        if anchored:
            if rel == pat or rel.startswith(pat + '/'):
                return True
        else:
            parts = rel.split('/')
            if pat in parts or rel == pat or rel.startswith(pat + '/'):
                return True
    return False


def main():
    parser = argparse.ArgumentParser(description='打包 ys-mcp.zip')
    parser.add_argument('--ref', default='HEAD', help='要打包的 commit 或 tag（預設 HEAD）')
    parser.add_argument('--out', default=os.path.join(ROOT, 'build', SLUG + '.zip'), help='輸出的 zip 路徑')
    args = parser.parse_args()

    tar_bytes = subprocess.run(
        ['git', '-C', ROOT, 'archive', '--format=tar', args.ref],
        check=True, stdout=subprocess.PIPE
    ).stdout
    rules = read_distignore()

    out = os.path.abspath(args.out)
    os.makedirs(os.path.dirname(out), exist_ok=True)
    if os.path.exists(out):
        os.remove(out)

    names = []
    with tarfile.open(fileobj=io.BytesIO(tar_bytes)) as tar, zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED) as zf:
        for member in tar.getmembers():
            if not member.isfile():
                continue
            rel = member.name[2:] if member.name.startswith('./') else member.name
            if ignored(rel, rules):
                continue
            data = tar.extractfile(member).read()
            info = zipfile.ZipInfo(SLUG + '/' + rel, date_time=(2026, 1, 1, 0, 0, 0))
            info.external_attr = (0o644 & 0xFFFF) << 16
            info.compress_type = zipfile.ZIP_DEFLATED
            zf.writestr(info, data)
            names.append(rel)

    bad = [n for n in names if any(n == m.rstrip('/') or n.startswith(m) for m in MUST_NOT)]
    missing = [m for m in MUST_HAVE if not any(n == m or n.startswith(m) for n in names)]
    print('輸出：' + out)
    print('檔數：%d' % len(names))
    if bad:
        print('錯誤：zip 裡有開發檔：' + ', '.join(bad[:20]))
    if missing:
        print('錯誤：zip 裡缺少：' + ', '.join(missing))
    if bad or missing:
        os.remove(out)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
