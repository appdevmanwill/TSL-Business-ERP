#!/usr/bin/env python3
"""Fail-closed fixture presence and SHA verification.

Actual 48-sheet workbook numerical acceptance requires an authenticated copy
of MANAGEMENT ACCT 2023.xlsx; it was ABSENT from the original received ZIP.
"""
from pathlib import Path
import hashlib,sys
p=Path(__file__).resolve().parents[1] / 'tests' / 'Fixtures' / 'MANAGEMENT ACCT 2023.xlsx'
if not p.is_file():
    print('BLOCKED: FY2023 workbook fixture missing:', p, file=sys.stderr)
    sys.exit(2)
if p.stat().st_size == 0:
    print('FAIL: fixture empty', file=sys.stderr)
    sys.exit(1)
print('SOURCE FOUND; requires workbook contents/provenance check, current SHA256:', hashlib.sha256(p.read_bytes()).hexdigest())
print('NOT VERIFIED: 48 sheets / broken references / FY2023 values. Perform real acceptance using verified fixture.')
sys.exit(3)
