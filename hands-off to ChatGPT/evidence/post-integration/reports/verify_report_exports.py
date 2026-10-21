"""Check the actual browser-downloaded PDF/XLSX/CSV with independent readers."""
from decimal import Decimal
from pathlib import Path
import csv
import hashlib
import json
import re

import openpyxl
import pdfplumber

folder = Path(__file__).resolve().parent
downloads = folder.parent / 'browser'
money = re.compile(r'^-?\d+\.\d{2}$')
pdf_path = downloads / 'synthetic-management.pdf'
with pdfplumber.open(pdf_path) as pdf:
    page_text = [page.extract_text() or '' for page in pdf.pages]
assert len(page_text) == 4
for title in ['Income Statement', 'Balance Sheet', 'Cash Flow', 'Trial Balance']:
    assert title in '\n'.join(page_text), title
with (downloads / 'synthetic-management.csv').open(encoding='utf-8-sig', newline='') as stream:
    rows = list(csv.DictReader(stream))
assert rows
debit = sum((Decimal(row['Debit']) for row in rows), Decimal(0))
credit = sum((Decimal(row['Credit']) for row in rows), Decimal(0))
assert debit == credit
book = openpyxl.load_workbook(downloads / 'synthetic-management.xlsx', data_only=False)
assert book.sheetnames == ['Executive Summary', 'Trial Balance', 'Income Statement', 'Balance Sheet', 'Cash Flow']
assert not [cell.coordinate for sheet in book for row in sheet for cell in row if cell.data_type == 'f']
trial = book['Trial Balance']
assert trial.max_row == len(rows) + 1
for row_index, row in enumerate(rows, start=2):
    for column, key in enumerate(['Code', 'Account', 'Type', 'Debit', 'Credit', 'Balance'], start=1):
        cell = trial.cell(row_index, column)
        assert cell.data_type == 's' and cell.value == row[key], (row_index, key)
        if column >= 4:
            assert money.fullmatch(cell.value)
summary = book['Executive Summary']
for address in ['B5', 'B6', 'B7', 'B8']:
    assert summary[address].data_type == 's' and money.fullmatch(summary[address].value)
statement_values = {}
for name in ['Income Statement', 'Balance Sheet', 'Cash Flow']:
    values = {}
    for row in book[name].iter_rows(min_row=2):
        label, amount = row[:2]
        if amount.value is not None:
            assert amount.data_type == 's' and money.fullmatch(amount.value), (name, amount.coordinate)
            values[label.value] = Decimal(amount.value)
    statement_values[name] = values
income = statement_values['Income Statement']
balance = statement_values['Balance Sheet']
cash = statement_values['Cash Flow']
assert income['Total revenue'] - income['Total expenses'] == income['Net profit']
for address, expected in [('B5', income['Total revenue']), ('B6', income['Total expenses']),
                          ('B7', income['Net profit']), ('B8', balance['Total assets'])]:
    assert Decimal(summary[address].value) == expected
assert balance['Total assets'] == balance['Total liabilities'] + balance['Total equity including unclosed earnings']
assert cash['Opening cash'] + cash['Net cash movement'] == cash['Closing cash']
book.close()
identity = json.loads((downloads / 'browser-results.json').read_text(encoding='utf-8-sig'))
result = {'status': 'PASS', 'source_revision': identity['source_revision'], 'pdf_pages': len(page_text),
          'statement_sections_present': True, 'xlsx_sheets': 5, 'formula_cells': 0,
          'all_monetary_cells_exact_decimal_text': True, 'csv_xlsx_trial_rows_equal': len(rows),
          'trial_debit': str(debit), 'trial_credit': str(credit), 'pnl_balance_cash_arithmetic': 'PASS',
          'download_sha256': {p.name: hashlib.sha256(p.read_bytes()).hexdigest()
                              for p in [pdf_path, downloads / 'synthetic-management.xlsx', downloads / 'synthetic-management.csv']},
          'scope': 'Actual synthetic browser downloads; independent parsers and Decimal checks. Not authentic FY2023 acceptance. Visual rendering is reviewed separately.'}
(folder / 'report-checks.json').write_text(json.dumps(result, indent=2), encoding='utf-8')
print(json.dumps(result, indent=2))
