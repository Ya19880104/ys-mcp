"""產生自造的假模組夾具 tests/fixtures/acme-module/（給 selftest-040b3、selftest-040b4 用）。

內容全部自己寫：假模組 ys-acme 的區塊定義、SKILLS 的 .md 與 .json 範例。
skills-a：設計物件屬性 acmeDesign 沒有任何範例（040b3：宣告過的頂層物件屬性，子鍵不算自創）。
skills-b：acmeDesign 有範例（hero-slide 的 slideTitle、sub；hero-slider 的 allSlideTitles），範例聯集以外的子鍵要拒收（040b4）。
兩組都有一段標「反例」的 fence（buttons 自創 color；b 另有 acmeDesign.box），不算定義。
產生前逐一核對：範例用到的屬性都要在區塊定義裡、列舉值要在 enum 裡。

用法：python generate.py <輸出資料夾>（例：在 tests/fixtures/acme-module 底下執行 python generate.py .）
"""
import json
import os
import sys

NS = 'ys-acme/'
OUT = sys.argv[1]


def s(default=''):
    return {'type': 'string', 'default': default}


def n(default=0):
    return {'type': 'number', 'default': default}


def b(default=False):
    return {'type': 'boolean', 'default': default}


def e(values, default):
    return {'type': 'string', 'enum': values, 'default': default}


def obj():
    return {'type': 'object', 'default': {}}


def arr(items=None):
    d = {'type': 'array', 'default': []}
    if items is not None:
        d['items'] = items
    return d


DESIGN = {'acmeDesign': obj()}
SECTION = {
    'bgColor': s(), 'bgImageId': n(), 'padTop': s(), 'padBottom': s(), 'tone': s(),
    'hideOn': arr(), 'eyebrow': s(), 'title': s(), 'text': s(), 'align': s(),
}
SUP_SECTION = {'html': False, 'anchor': True, 'align': ['wide', 'full']}
SUP_ITEM = {'html': False}
SOURCE = e(['latest', 'category', 'manual'], 'latest')
PSOURCE = e(['current', 'manual'], 'current')

BLOCKS = {
    'hero-slider': {
        'supports': SUP_SECTION,
        'attributes': {
            'align': s('full'), 'autoplay': b(True), 'interval': n(5000), 'arrows': b(True), 'dots': b(True),
            'ratio': e(['21:9', '16:9', '3:1', 'auto'], '21:9'), 'kind': e(['text', 'image'], 'text'),
            'heightDesktop': s(), 'heightMobile': s(), 'mobileVersion': {'type': 'boolean'}, **DESIGN,
        },
        'example': {'attributes': {'kind': 'text'}, 'innerBlocks': [
            {'name': NS + 'hero-slide', 'attributes': {'layout': 'text', 'title': '範例主標', 'sub': '範例副標'}},
            {'name': NS + 'hero-slide', 'attributes': {'layout': 'image', 'imageAlt': '範例圖片'}},
        ]},
    },
    'hero-slide': {
        'parent': [NS + 'hero-slider'],
        'supports': SUP_ITEM,
        'attributes': {
            'layout': e(['text', 'image', 'split'], 'text'), 'mediaType': e(['image', 'video'], 'image'),
            'imageId': n(), 'imageUrl': s(), 'imageAlt': s(), 'mobileImageId': n(), 'videoUrl': s(),
            'url': s(), 'newTab': b(), 'title': s(), 'sub': s(), 'text': s(), 'buttons': arr(),
            'textAlign': e(['left', 'center', 'right'], 'left'), 'tone': e(['light', 'dark'], 'light'),
            'bgColor': s(), 'photoShade': b(), **DESIGN,
        },
        'example': {'attributes': {'layout': 'text', 'title': '範例主標'}},
    },
    'photo-carousel': {
        'supports': SUP_SECTION,
        'attributes': {**SECTION, 'autoplay': b(), 'interval': n(4000), 'ratio': e(['4:3', '1:1', '16:9'], '4:3'),
                       'lightbox': b(True), 'vis': obj(), **DESIGN},
        'example': {'attributes': {'title': '作品集'}, 'innerBlocks': [
            {'name': NS + 'photo', 'attributes': {'imageAlt': '範例照片', 'title': '範例'}},
        ]},
    },
    'photo': {
        'parent': [NS + 'photo-carousel'],
        'supports': SUP_ITEM,
        'attributes': {'imageId': n(), 'imageUrl': s(), 'imageAlt': s(), 'title': s(), 'description': s(),
                       'linkUrl': s(), 'linkNewTab': b(), **DESIGN},
        'example': {'attributes': {'imageAlt': '範例照片'}},
    },
    'buttons': {
        'supports': SUP_ITEM,
        'attributes': {'align': e(['left', 'center', 'right'], 'left'), **DESIGN},
        'example': {'attributes': {'align': 'center'}, 'innerBlocks': [
            {'name': NS + 'button', 'attributes': {'label': '了解更多', 'url': '/about/'}},
            {'name': NS + 'button', 'attributes': {'label': '聯絡我們', 'url': '/contact/', 'variant': 'line'}},
        ]},
    },
    'button': {
        'parent': [NS + 'buttons'],
        'supports': SUP_ITEM,
        'attributes': {'label': s(), 'url': s(), 'newTab': b(), 'variant': e(['solid', 'line', 'text'], 'solid'),
                       'size': e(['sm', 'md', 'lg'], 'md'), **DESIGN},
        'example': {'attributes': {'label': '了解更多', 'url': '/about/'}},
    },
    'cards': {
        'supports': SUP_SECTION,
        'attributes': {**SECTION, 'cols': obj(), 'gap': n(24), 'variant': e(['plain', 'shadow'], 'plain'), **DESIGN},
        'example': {'attributes': {'title': '服務項目'}, 'innerBlocks': [
            {'name': NS + 'card', 'attributes': {'title': '項目一', 'text': '說明'}},
            {'name': NS + 'card', 'attributes': {'title': '項目二', 'text': '說明'}},
        ]},
    },
    'card': {
        'parent': [NS + 'cards'],
        'supports': SUP_ITEM,
        'attributes': {'title': s(), 'text': s(), 'badge': s(), 'imageId': n(), 'imageUrl': s(), 'imageAlt': s(),
                       'url': s(), 'linkLabel': s(), 'newTab': b(), **DESIGN},
        'example': {'attributes': {'title': '項目一'}},
    },
    'columns': {
        'supports': SUP_ITEM,
        'attributes': {'gap': n(24), 'stackAt': e(['tablet', 'mobile'], 'mobile'),
                       'valign': e(['top', 'center', 'bottom'], 'top'), **DESIGN},
        'example': {'attributes': {'gap': 32}, 'innerBlocks': [
            {'name': NS + 'column', 'attributes': {'fr': 2}, 'innerBlocks': [
                {'name': NS + 'heading', 'attributes': {'title': '左欄標題'}}]},
            {'name': NS + 'column', 'attributes': {'fr': 1}, 'innerBlocks': [
                {'name': NS + 'notice', 'attributes': {'title': '提醒', 'text': '右欄說明'}}]},
        ]},
    },
    'column': {
        'parent': [NS + 'columns'],
        'supports': SUP_ITEM,
        'attributes': {'fr': n(1), **DESIGN},
        'example': {'attributes': {'fr': 1}},
    },
    'heading': {
        'supports': SUP_ITEM,
        'attributes': {'eyebrow': s(), 'title': s(), 'text': s(), 'titleLevel': n(2),
                       'align': e(['left', 'center'], 'left'), **DESIGN},
        'example': {'attributes': {'eyebrow': 'ABOUT', 'title': '關於我們'}},
    },
    'faq': {
        'supports': SUP_SECTION,
        'attributes': {**SECTION, 'schema': b(True), 'openFirst': b(), **DESIGN},
        'example': {'attributes': {'title': '常見問題'}, 'innerBlocks': [
            {'name': NS + 'faq-item', 'attributes': {'question': '怎麼訂購？', 'answer': '在商品頁加入購物車。'}},
        ]},
    },
    'faq-item': {
        'parent': [NS + 'faq'],
        'supports': SUP_ITEM,
        'attributes': {'question': s(), 'answer': s(), **DESIGN},
        'example': {'attributes': {'question': '怎麼訂購？'}},
    },
    'product-grid': {
        'supports': SUP_SECTION,
        'attributes': {'title': s(), 'source': SOURCE, 'catId': n(), 'ids': arr({'type': 'number'}), 'limit': n(8),
                       'cols': obj(), 'showActions': b(True), 'emptyText': s(), **DESIGN},
        'example': {'attributes': {'source': 'latest', 'limit': 4}},
    },
    'product-carousel': {
        'supports': SUP_SECTION,
        'attributes': {'title': s(), 'source': SOURCE, 'catId': n(), 'ids': arr({'type': 'number'}), 'limit': n(10),
                       'vis': obj(), 'autoplay': b(), **DESIGN},
        'example': {'attributes': {'source': 'latest'}},
    },
    'product-hero': {
        'supports': {'html': False, 'anchor': True},
        'attributes': {'source': PSOURCE, 'productId': n(), 'showBreadcrumb': b(True), **DESIGN},
        'example': {'attributes': {'source': 'current'}},
    },
    'product-tabs': {
        'supports': {'html': False, 'anchor': True},
        'attributes': {'source': PSOURCE, 'productId': n(), **DESIGN},
        'example': {'attributes': {'source': 'current'}},
    },
    'product-sticky-bar': {
        'supports': {'html': False, 'anchor': True},
        'attributes': {'source': PSOURCE, 'productId': n(), **DESIGN},
        'example': {'attributes': {'source': 'current'}},
    },
    'cart-button': {
        'supports': {'html': False, 'anchor': True},
        'attributes': {'action': e(['add', 'buy'], 'add'), 'productId': n(), 'label': s(), 'variant': s('solid'),
                       'size': s('md'), **DESIGN},
        'example': {'attributes': {'action': 'add', 'label': '加入購物車'}},
    },
    'image-text': {
        'supports': SUP_SECTION,
        'attributes': {**SECTION, 'imageSide': e(['left', 'right'], 'left'), 'imageId': n(), 'imageUrl': s(),
                       'imageAlt': s(), 'imageFocal': obj(),
                       'buttons': arr({'type': 'object', 'properties': {
                           'label': {'type': 'string'}, 'url': {'type': 'string'}, 'newTab': {'type': 'boolean'}}}),
                       **DESIGN},
        'example': {'attributes': {'title': '圖文介紹', 'imageSide': 'right'}},
    },
    'section': {
        'supports': SUP_SECTION,
        'attributes': {**SECTION, 'titleLevel': n(2), **DESIGN},
        'example': {'attributes': {'title': '區段標題'}},
    },
    'notice': {
        'supports': SUP_ITEM,
        'attributes': {'title': s(), 'text': s(), 'tone': e(['info', 'warning'], 'info'), **DESIGN},
        'example': {'attributes': {'title': '提醒', 'text': '說明文字'}},
    },
}


# ─── 標記組字 ───
def blk(name, attrs=None, inner=None):
    full = NS + name
    a = '' if not attrs else ' ' + json.dumps(attrs, ensure_ascii=False, separators=(',', ':'))
    if inner is None:
        return '<!-- wp:%s%s /-->' % (full, a)
    return '<!-- wp:%s%s -->\n%s\n<!-- /wp:%s -->' % (full, a, '\n'.join(inner), full)


BTN_MORE = {'label': '了解更多', 'url': '/about/', 'newTab': False, 'variant': 'solid'}
BTN_SHOP = {'label': '逛逛商品', 'url': '/shop/', 'newTab': False, 'variant': 'line'}
BTN_EXT = {'label': '官方說明', 'url': 'https://example.com/guide/', 'newTab': True, 'variant': 'text'}


def slider(attrs, slides):
    return blk('hero-slider', attrs, [blk('hero-slide', x) for x in slides])


EX_HERO = [
    ('文字主視覺：兩張', '純文字投影片，按鈕一到兩個。', 'hero-slider', 'text', slider({'kind': 'text'}, [
        {'layout': 'text', 'title': '把日常變簡單', 'sub': '範例品牌', 'text': '一句話介紹這個網站。', 'buttons': [BTN_MORE]},
        {'layout': 'text', 'tone': 'dark', 'bgColor': '#1f2933', 'title': '新品上市', 'buttons': [BTN_SHOP, BTN_MORE]},
    ])),
    ('圖片主視覺：兩張', '整張圖片，可點擊。', 'hero-slider', 'image', slider({'kind': 'image'}, [
        {'layout': 'image', 'imageId': 101, 'imageAlt': '春季活動', 'url': '/events/spring/'},
        {'layout': 'image', 'imageId': 102, 'mobileImageId': 103, 'imageAlt': '會員募集', 'url': '/member/', 'newTab': False},
    ])),
    ('左文右圖', '文字在左、商品圖在右。', 'hero-slider', 'text', slider({'kind': 'text', 'ratio': '16:9'}, [
        {'layout': 'split', 'imageId': 104, 'imageAlt': '商品照', 'title': '精選組合', 'sub': '限時', 'textAlign': 'left', 'buttons': [BTN_SHOP]},
        {'layout': 'text', 'title': '第二張', 'text': '補充說明。', 'textAlign': 'center', 'buttons': [BTN_MORE, BTN_EXT]},
    ])),
    ('單張投影片', '只有一張投影片的寫法（外層照常要有輪播）。', 'hero-slide', 'text',
     blk('hero-slide', {'layout': 'text', 'title': '單張標題', 'sub': '副標', 'buttons': [BTN_MORE]})),
    ('自訂高度', '桌機與手機各自的高度。', 'hero-slider', 'text', slider({'kind': 'text', 'heightDesktop': '560px', 'heightMobile': '420px'}, [
        {'layout': 'text', 'tone': 'dark', 'textAlign': 'center', 'title': '置中標題', 'buttons': [BTN_MORE]},
    ])),
    ('有遮罩的照片底', '照片底加暗色遮罩讓字看得清楚。', 'hero-slider', 'text', slider({'kind': 'text'}, [
        {'layout': 'text', 'imageId': 105, 'mobileImageId': 106, 'photoShade': True, 'tone': 'dark', 'title': '照片底標題', 'buttons': [BTN_SHOP]},
    ])),
    ('手機版另一組', '手機版用另外的比例。', 'hero-slider', 'image', slider({'kind': 'image', 'ratio': 'auto', 'mobileVersion': True, 'autoplay': False}, [
        {'layout': 'image', 'imageId': 107, 'imageAlt': '橫幅', 'url': '/sale/'},
    ])),
    ('影片投影片', '投影片放影片。', 'hero-slider', 'image', slider({'kind': 'image', 'arrows': False, 'dots': False}, [
        {'layout': 'image', 'mediaType': 'video', 'videoUrl': 'https://example.com/media/intro.mp4', 'imageAlt': '品牌影片'},
    ])),
    ('外部連結按鈕', '按鈕開新分頁。', 'hero-slider', 'text', slider({'kind': 'text', 'interval': 7000}, [
        {'layout': 'text', 'title': '使用指南', 'text': '看完整說明。', 'buttons': [BTN_EXT]},
    ])),
]
# skills-b 多三個：用到 acmeDesign。
EX_HERO_B_EXTRA = [
    ('標題顏色', '用 acmeDesign 改單張的標題與副標顏色。', 'hero-slider', 'text', slider({'kind': 'text'}, [
        {'layout': 'text', 'title': '彩色標題', 'sub': '彩色副標', 'buttons': [BTN_MORE],
         'acmeDesign': {'slideTitle': {'d': {'color': '#c2410c'}}, 'sub': {'d': {'color': '#ffffff'}}}},
    ])),
    ('全部標題同色', '在輪播上一次設定每一張的標題顏色。', 'hero-slider', 'text', blk('hero-slider', {'kind': 'text', 'acmeDesign': {'allSlideTitles': {'d': {'color': '#0f766e'}}}}, [
        blk('hero-slide', {'layout': 'text', 'title': '第一張', 'buttons': [BTN_MORE]}),
        blk('hero-slide', {'layout': 'text', 'title': '第二張'}),
    ])),
    ('只改副標', '只設定副標的樣式。', 'hero-slider', 'text', slider({'kind': 'text'}, [
        {'layout': 'text', 'title': '標題', 'sub': '副標', 'acmeDesign': {'sub': {'d': {'size': '18px'}}}},
    ])),
]
EX_PHOTO = [
    ('三張照片', '作品集輪播。', 'photo-carousel', None, blk('photo-carousel', {'eyebrow': 'WORKS', 'title': '作品集'}, [
        blk('photo', {'imageId': 201, 'imageAlt': '作品一', 'title': '作品一'}),
        blk('photo', {'imageId': 202, 'imageAlt': '作品二', 'title': '作品二', 'description': '說明文字'}),
        blk('photo', {'imageId': 203, 'imageAlt': '作品三'}),
    ])),
    ('每排張數與連結', '桌機四張、平板兩張、手機一張；照片連到文章。', 'photo-carousel', None,
     blk('photo-carousel', {'title': '活動紀錄', 'vis': {'d': 4, 't': 2, 'm': 1}, 'lightbox': False, 'ratio': '1:1'}, [
         blk('photo', {'imageId': 204, 'imageAlt': '活動一', 'linkUrl': '/news/event-1/', 'linkNewTab': False}),
         blk('photo', {'imageId': 205, 'imageAlt': '活動二', 'linkUrl': '/news/event-2/'}),
     ])),
]
EX_PRODUCT = [
    ('商品頁組合', '商品頁由上到下的區塊。', 'product-hero', None, '\n\n'.join([
        blk('product-hero', {'source': 'current'}),
        blk('product-tabs', {'source': 'current'}),
        blk('product-grid', {'title': '相關商品', 'source': 'category', 'catId': 12, 'limit': 4}),
        blk('product-sticky-bar', {'source': 'current'}),
    ])),
    ('指定商品', '手動挑商品，每排四個。', 'product-grid', None,
     blk('product-grid', {'title': '店長推薦', 'source': 'manual', 'ids': [31, 32, 33, 34], 'cols': {'d': 4, 't': 2, 'm': 2}})),
    ('最新商品', '不顯示按鈕。', 'product-grid', None,
     blk('product-grid', {'source': 'latest', 'limit': 8, 'showActions': False, 'emptyText': '目前沒有商品'})),
    ('商品輪播', '分類商品輪播。', 'product-carousel', None,
     blk('product-carousel', {'title': '熱銷', 'source': 'category', 'catId': 7, 'vis': {'d': 4, 't': 2, 'm': 1}, 'autoplay': True})),
    ('服務卡片', '三張卡片。', 'cards', None, blk('cards', {'title': '服務項目', 'cols': {'d': 3, 'm': 1}, 'variant': 'shadow'}, [
        blk('card', {'title': '諮詢', 'text': '線上諮詢。', 'url': '/contact/', 'linkLabel': '預約'}),
        blk('card', {'title': '維修', 'text': '到府服務。', 'badge': '熱門'}),
        blk('card', {'title': '教學', 'text': '課程介紹。', 'imageId': 301, 'imageAlt': '課程'}),
    ])),
    ('加入購物車按鈕', '單獨的購物車按鈕。', 'cart-button', None,
     blk('cart-button', {'action': 'add', 'productId': 31, 'label': '加入購物車', 'variant': 'solid', 'size': 'lg'})),
]

# ─── .md 的 fence（有區塊標記的）───
MD_HERO_A = [
    slider({'kind': 'text'}, [{'layout': 'text', 'title': '標題', 'sub': '副標', 'text': '內文', 'buttons': [BTN_MORE]}]),
    slider({'kind': 'text'}, [
        {'layout': 'text', 'title': '第一張', 'buttons': [BTN_MORE, BTN_SHOP]},
        {'layout': 'text', 'tone': 'dark', 'bgColor': '#111827', 'title': '第二張', 'textAlign': 'center'},
    ]),
    slider({'kind': 'image'}, [{'layout': 'image', 'imageId': 101, 'imageAlt': '圖片說明', 'url': '/events/'}]),
    slider({'kind': 'text'}, [{'layout': 'split', 'imageId': 104, 'imageAlt': '商品', 'title': '左文右圖', 'buttons': [BTN_SHOP]}]),
    slider({'kind': 'text', 'heightDesktop': '600px', 'heightMobile': '480px'}, [{'layout': 'text', 'photoShade': True, 'imageId': 105, 'title': '照片底', 'buttons': [BTN_EXT]}]),
    slider({'kind': 'image', 'ratio': '16:9', 'mobileVersion': True}, [{'layout': 'image', 'imageId': 107, 'mobileImageId': 108, 'imageAlt': '橫幅', 'url': '/sale/', 'newTab': False}]),
    slider({'kind': 'text'}, [{'layout': 'text', 'title': '只有文字', 'sub': '沒有按鈕', 'textAlign': 'right'}]),
]
MD_HERO_B_EXTRA = [
    slider({'kind': 'text'}, [{'layout': 'text', 'title': '改標題顏色', 'buttons': [BTN_MORE], 'acmeDesign': {'slideTitle': {'d': {'color': '#c2410c'}}}}]),
    blk('hero-slider', {'kind': 'text', 'acmeDesign': {'allSlideTitles': {'d': {'color': '#0f766e'}}}}, [
        blk('hero-slide', {'layout': 'text', 'title': '第一張', 'sub': '副標', 'acmeDesign': {'sub': {'d': {'color': '#ffffff'}}}}),
    ]),
]
NEG_A = slider({'kind': 'text'}, [{'layout': 'text', 'title': '標題', 'buttons': [{'label': '了解更多', 'url': '/about/', 'color': 'orange'}]}])
NEG_B = slider({'kind': 'text'}, [{'layout': 'text', 'title': '標題', 'buttons': [{'label': '了解更多', 'url': '/about/', 'color': 'orange'}],
                                    'acmeDesign': {'box': {'d': {'padding': '10px'}}}}])
MD_PHOTO = [
    blk('photo-carousel', {'eyebrow': 'WORKS', 'title': '作品集'}, [
        blk('photo', {'imageId': 201, 'imageAlt': '作品一', 'title': '作品一', 'description': '一句說明'}),
        blk('photo', {'imageId': 202, 'imageAlt': '作品二'}),
    ]),
]


# ─── 核對：屬性都有宣告、列舉值合法 ───
import re

MARK = re.compile(r'<!-- wp:([a-z0-9-]+/[a-z0-9-]+)(?: (\{.*?\}))? (/)?-->')


def check(markup, where):
    for m in MARK.finditer(markup):
        name = m.group(1)
        if not name.startswith(NS):
            raise SystemExit('%s：命名空間不對 %s' % (where, name))
        spec = BLOCKS.get(name[len(NS):])
        if spec is None:
            raise SystemExit('%s：沒有這個區塊 %s' % (where, name))
        attrs = json.loads(m.group(2)) if m.group(2) else {}
        for k, v in attrs.items():
            d = spec['attributes'].get(k)
            if d is None:
                raise SystemExit('%s：%s 沒有宣告屬性 %s' % (where, name, k))
            if 'enum' in d and v not in d['enum']:
                raise SystemExit('%s：%s 的 %s=%r 不在 enum' % (where, name, k, v))


def write(rel, body):
    path = os.path.join(OUT, rel)
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, 'w', encoding='utf-8', newline='\n') as f:
        f.write(body)


def ex_json(rows):
    out = []
    for title, desc, block, kind, markup in rows:
        check(markup, title)
        row = {'title': title, 'description': desc, 'block': NS + block}
        if kind:
            row['kind'] = kind
        row['markup'] = markup
        out.append(row)
    return json.dumps(out, ensure_ascii=False, indent=2) + '\n'


def fence(markup, info=''):
    return '```' + info + '\n' + markup + '\n```\n'


def md(name, desc, order, body, applies=None):
    head = '---\nname: %s\ndescription: %s\n' % (name, desc)
    if applies:
        head += 'applies_to:\n'
        for k, vals in applies.items():
            head += '  %s: [%s]\n' % (k, ', '.join(vals))
    head += 'order: %d\n---\n\n' % order
    return head + body


def hero_md(fences, neg, variant):
    parts = ['# 主視覺輪播（ys-acme/hero-slider）\n\n',
             '外層是 `ys-acme/hero-slider`，每張投影片是 `ys-acme/hero-slide`。投影片的 `layout` 決定版型：',
             '`text`（文字）、`image`（整張圖片）、`split`（左文右圖）。按鈕寫在投影片的 `buttons`，',
             '每個按鈕只有 `label`、`url`、`newTab`、`variant` 四個欄位。\n\n']
    if 'b' == variant:
        parts.append('單張的標題、副標顏色用投影片的 `acmeDesign`（`slideTitle`、`sub`）；整個輪播一次設定用輪播的 `acmeDesign.allSlideTitles`。\n\n')
    for i, f in enumerate(fences, 1):
        check(f, 'hero md %d' % i)
        parts.append('## 寫法 %d\n\n' % i)
        parts.append(fence(f))
        parts.append('\n')
    parts.append('## 不要這樣寫\n\n按鈕沒有顏色欄位，顏色由按鈕的 `variant` 決定。\n\n')
    parts.append(fence(neg, 'html 反例'))
    return ''.join(parts)


def build(variant):
    d = 'skills-' + variant
    hero_rows = EX_HERO + (EX_HERO_B_EXTRA if 'b' == variant else [])
    write(d + '/examples/hero-slider.json', ex_json(hero_rows))
    write(d + '/examples/photo-carousel.json', ex_json(EX_PHOTO))
    write(d + '/examples/product-blocks.json', ex_json(EX_PRODUCT))
    hero_fences = MD_HERO_A + (MD_HERO_B_EXTRA if 'b' == variant else [])
    write(d + '/acme-hero-slider.md', md('acme-hero-slider', '首頁主視覺輪播的寫法：版型、按鈕欄位與常見錯誤。', 20,
                                         hero_md(hero_fences, NEG_B if 'b' == variant else NEG_A, variant),
                                         {'blocks': [NS + 'hero-slider', NS + 'hero-slide']}))
    for f in MD_PHOTO:
        check(f, 'photo md')
    write(d + '/acme-photo-carousel.md', md('acme-photo-carousel', '照片輪播的寫法。', 30,
                                            '# 照片輪播\n\n外層 `ys-acme/photo-carousel` 裝多張 `ys-acme/photo`；每排張數寫在 `vis`（`d` 桌機、`t` 平板、`m` 手機）。\n\n' + fence(MD_PHOTO[0]),
                                            {'blocks': [NS + 'photo-carousel', NS + 'photo']}))
    write(d + '/acme-product-blocks.md', md('acme-product-blocks', '商品相關區塊：清單、輪播、商品頁組合與購物車按鈕。', 40,
                                            '# 商品區塊\n\n- `product-grid`：`source` 是 `latest`、`category`（配 `catId`）或 `manual`（配 `ids`）。\n'
                                            '- `product-carousel`：同上，每排張數寫在 `vis`。\n'
                                            '- 商品頁：`product-hero`、`product-tabs`、`product-sticky-bar` 都用 `source: current`。\n'
                                            '- `cart-button`：`action` 是 `add` 或 `buy`。\n\n範例見 `examples/product-blocks.json`。\n',
                                            {'blocks': [NS + 'product-grid', NS + 'product-carousel', NS + 'product-hero', NS + 'product-tabs', NS + 'product-sticky-bar', NS + 'cart-button']}))
    write(d + '/acme-site-rules.md', md('acme-site-rules', '這個範例站的寫作規則：語氣、標題長度、圖片替代文字。', 10,
                                        '# 網站規則\n\n- 標題 20 字以內，副標 30 字以內。\n- 每張圖片都要寫替代文字。\n- 外部連結開新分頁，站內連結不要。\n- 不要自己寫 CSS，用區塊提供的設定。\n'))
    write(d + '/acme-design-rules.md', md('acme-design-rules', '配色與間距：用主題調色盤，不要寫死色碼。', 11,
                                          '# 設計規則\n\n- 顏色優先用主題調色盤。\n- 區段上下間距用區塊的 `padTop`、`padBottom`。\n- 卡片一排最多四張。\n'))
    write(d + '/acme-catalog-data.md', md('acme-catalog-data', '商品分類與資料欄位的說明。', 12,
                                          '# 商品資料\n\n- 分類編號在後台商品分類頁查。\n- 商品清單指定商品時，`ids` 照想要的順序排。\n'))
    write(d + '/acme-theme-notes.md', md('acme-theme-notes', '佈景設定的注意事項。', 13,
                                         '# 佈景\n\n- 頁首頁尾在佈景設定改，不要用頁面區塊重做。\n',
                                         {'packs': ['blocksy']}))


blocks_out = {}
for short, spec in BLOCKS.items():
    row = {'title': 'Acme ' + short}
    for key in ('parent', 'supports', 'attributes', 'example'):
        if key in spec:
            row[key] = spec[key]
    if 'example' in spec:
        def walk(node, where):
            attrs = node.get('attributes', {})
            check(blk(node['name'][len(NS):], attrs if attrs else None), where)
            for c in node.get('innerBlocks', []):
                walk(c, where)
        walk({'name': NS + short, **spec['example']}, 'block.json example ' + short)
    blocks_out[NS + short] = row

write('blocks.json', json.dumps({'source': '自造的假模組 ys-acme（selftest-040b3、selftest-040b4 用；不是任何網站的資料）', 'blocks': blocks_out},
                                ensure_ascii=False, indent=2) + '\n')
write('index.php', '<?php\n// Silence is golden.\n')
build('a')
build('b')
print('blocks', len(BLOCKS), 'hero a', len(EX_HERO), 'hero b', len(EX_HERO) + len(EX_HERO_B_EXTRA), 'photo', len(EX_PHOTO), 'product', len(EX_PRODUCT),
      'md fences a', len(MD_HERO_A) + len(MD_PHOTO), 'b', len(MD_HERO_A) + len(MD_HERO_B_EXTRA) + len(MD_PHOTO))
