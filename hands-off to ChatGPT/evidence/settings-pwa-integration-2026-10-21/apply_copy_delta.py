"""Five literal copy corrections found during final screenshot inspection."""
from pathlib import Path
import hashlib, json, subprocess

e = Path(__file__).resolve().parent
root = e.parents[2]
git = lambda *args: subprocess.check_output(['git', *args], cwd=root, text=True).strip()
checks = json.loads((e / 'checks.json').read_text(encoding='utf8'))
assert len(checks) == 22 and all(x['exit_code'] == 0 for x in checks)
base = git('rev-parse', 'HEAD')
assert base == '7202096588b19a438ddc6368223c1bf21da3dc31'
assert not git('diff', 'HEAD', '--name-only', '--', '.', ':!hands-off to ChatGPT')
changes = {
    'resources/js/Pages/Dashboard.tsx': {
        'Cost and revenue tracking': 'Project budgets and contract values',
        'Track revenue and direct expenses against project contracts.': 'Register customer links, budgets and contract values. Project profitability reports are unavailable.',
    },
    'resources/js/Pages/Documents/Form.tsx': {
        'Notes visible to the contact on printed documents...': 'Notes saved with this document.',
    },
    'resources/js/Pages/Admin/Settings.tsx': {
        'Checking server for new build assets...': 'Checking the service worker for updates...',
        'All general ledger balances are calculated deterministically in two-decimal minor units (kobo). Multi-currency conversions are pegged at explicit transaction exchange rates without modifying historical balances.': 'Ledger balances use this base currency. Foreign transactions use their saved exchange rates; earlier postings remain unchanged.',
    },
}
proof = {'base_revision': base, 'scope': 'Literal presentation text only; no calculation, permission, route, data or control-flow change', 'files': []}
for name, replacements in changes.items():
    path = root / name
    before = path.read_text(encoding='utf8')
    expected = before
    for old, new in replacements.items():
        assert expected.count(old) == 1, name
        expected = expected.replace(old, new)
    path.write_text(expected, encoding='utf8', newline='\n')
    assert path.read_text(encoding='utf8') == expected
    proof['files'].append({'path': name, 'before_text_sha256': hashlib.sha256(before.encode()).hexdigest(),
                           'after_text_sha256': hashlib.sha256(expected.encode()).hexdigest(), 'literal_replacements': replacements})
(e / 'copy-delta-source-proof.json').write_text(json.dumps(proof, indent=2), encoding='utf8')
print('Applied five exact literal replacements in three UI files; full regression base preserved at ' + base)
