"""把 YS CART 匯出的商品 CSV 轉成 .xlsx（selftest-160-yscart-file.php 用的 yscart-export.xlsx）。

    php tests/selftest-160-yscart-file.php --dump > export.csv
    python tests/fixtures/yscart-export-xlsx.py export.csv tests/fixtures/yscart-export.xlsx

要裝 openpyxl。格子照店家在 Excel 裡會有的樣子存：數量與金額是數字、日期是日期格式、是否是 TRUE／FALSE、貨號是文字、條碼是數字。
"""
import csv
import datetime
import sys

import openpyxl
import openpyxl.styles

INTS = {'ID', '庫存數量', '規格ID', '規格庫存', '匯出時的庫存', '匯出時的規格庫存'}
MONEY = {'售價', '特價', '規格售價', '規格特價', '重量', '長度', '寬度', '高度'}
DATES = {'建立時間', '更新時間', '規格特價開始', '規格特價結束'}


def cell(name, text):
    if text == '':
        return None
    if text.startswith("'"):
        return text  # 匯出時加了單引號的（-1、=好用），Excel 打開是文字。
    if name in INTS or text == '4712345678901':
        return int(text)
    if name in MONEY:
        return float(text)
    if name in DATES:
        return datetime.datetime.strptime(text, '%Y-%m-%d %H:%M:%S')
    if name == '規格啟用':
        return text == '1'
    return text


def fill(sheet, header, rows, top=1):
    for i, name in enumerate(header, 1):
        sheet.cell(top, i, name).font = openpyxl.styles.Font(bold=True)
    for r, row in enumerate(rows, top + 1):
        for i, name in enumerate(header, 1):
            value = cell(name, row[name])
            if value is None:
                continue
            c = sheet.cell(r, i, value)
            if name in DATES:
                c.number_format = 'yyyy/m/d hh:mm'
            elif name in MONEY:
                c.number_format = '#,##0.00'


def column(header, name):
    return header.index(name) + 1


def main(source, target):
    with open(source, encoding='utf-8-sig', newline='') as f:
        rows = list(csv.DictReader(f))
    header = list(rows[0])
    book = openpyxl.Workbook()
    base = book.active
    base.title = '商品'
    fill(base, header, rows)

    # 改過：帆布袋改價、上衣第一個規格改庫存、折扣卡上架、長貨號的貨號變成日期。
    edited = [dict(r) for r in rows]
    for r in edited:
        if r['ID'] == '11':
            r['售價'] = '1380'
        if r['規格ID'] == '121':
            r['規格庫存'] = '8'
            r['規格特價'] = '480'
            r['規格特價開始'] = '2026-12-01 00:00:00'
        if r['ID'] == '13':
            r['狀態'] = 'publish'
    sheet = book.create_sheet('改過')
    fill(sheet, header, edited)
    for i, r in enumerate(edited, 2):
        if r['ID'] == '17':
            c = sheet.cell(i, column(header, 'SKU'), datetime.datetime(2026, 10, 13))
            c.number_format = 'm"月"d"日"'

    # 上面有標題：欄名在第 3 列。
    sheet = book.create_sheet('有標題')
    sheet.cell(1, 1, '12 月的商品')
    fill(sheet, header, edited, 3)

    # 壞格子：錯誤值與沒有存結果的公式。
    sheet = book.create_sheet('壞格子')
    fill(sheet, header, rows[:1])
    sheet.cell(2, column(header, '特價'), '#N/A').data_type = 'e'
    sheet.cell(2, column(header, '簡短描述'), '=A2&"號"')

    # 固定時間，內容一樣就是同一個檔。
    book.properties.created = book.properties.modified = datetime.datetime(2026, 12, 24)
    book.save(target)


main(sys.argv[1], sys.argv[2])
