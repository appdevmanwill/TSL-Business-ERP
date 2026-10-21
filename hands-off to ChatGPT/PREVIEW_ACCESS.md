# Local owner preview access

Open **http://127.0.0.1:8017/login**. Sign in as **synthetic-preview-owner**. Its company is **Synthetic Owner Preview Business**; all names and opening transactions in that company are synthetic. The account is a tenant owner with normal server-enforced company permissions, not a platform administrator or an authentication bypass.

The initial password was randomly generated and was not printed, added to command arguments or committed. Before writing it, the helper removed inherited Windows permissions and granted only the current Windows owner and SYSTEM. The private recovery file is `C:\Users\NTK\Projects\TSL-Nsikan\TSL_Business_Laravel\storage\framework\testing\preview-demo-access.json`; Git ignores it and release packaging must exclude it.

The recommended owner action is to choose a password privately in PowerShell:

```powershell
Set-Location 'C:\Users\NTK\Projects\TSL-Nsikan\TSL_Business_Laravel'
.\scripts\preview.ps1 -Action SetPassword
```

The prompt hides the password. Use 16–128 bytes. The helper sends it to PHP through an anonymous stdin pipe, updates only this reserved synthetic account, clears this account's existing sessions and remember token, and updates the private recovery file. It does not change real users or acceptance-test passwords.

Alternatively, the owner can inspect the generated password locally, outside any shared transcript or recording:

```powershell
$previewAccess = Get-Content -LiteralPath '.\storage\framework\testing\preview-demo-access.json' -Raw | ConvertFrom-Json
$previewAccess.password
Remove-Variable previewAccess
```

Do not paste that password, the private file, `.env` or browser cookies into a report, chat, ZIP or screenshot.

Runtime commands from the project directory:

```powershell
.\scripts\preview.ps1 -Action Status
.\scripts\preview.ps1 -Action Start
.\scripts\preview.ps1 -Action Stop
```

Status reports metadata only. Start reuses healthy listeners, otherwise starts the installed PHP/Laravel router and the **existing initialized** isolated MySQL data directory. Both bind `127.0.0.1`, at ports 8017 and 33316 respectively. It refuses unexpected process identities, nonlocal/incorrect database configuration, AI-enabled configuration or a missing initialized candidate. It never initializes, migrates, resets, seeds or replaces an existing database. Start's ensure step provisions the reserved synthetic fixture once and preserves it on repeat runs.

Stop verifies the PHP listener's executable and canonical project router immediately before stopping that listener. It leaves the isolated MySQL process running and retains all database files. It never kills an unknown port owner or the system MySQL service. The current preview was left running.

To provision or verify the fixture independently:

```powershell
.\scripts\preview.ps1 -Action EnsureDemo
php .\scripts\preview_access.php status
```

`AI_MODE=off` and paid fallback disabled are mandatory guards. The fixture uses the existing accounting services for a balanced opening capital journal, one VAT income and expense, and one invoice and bill draft. It does not imply legal approval of tax rules or verification of live AI, SMTP, Hostinger or an authentic historical workbook.

Verification evidence is under `evidence/preview-2026-10-21/access-review/`: `access-regression.json`, `credential-acl.json`, `runtime-status.log`, and the reproducible `verify_access.ps1`. Fifteen checks cover idempotency, hidden credentials, invalid arguments/password rejection, production/AI configuration refusal, protected owner-only ACL, Git ignore coverage and process identity refusal. Healthy Status/Start were executed without changing process identity. Actual Stop, a cold restart and interactive password replacement were not exercised during the active owner preview; their code was reviewed and process identity branches were tested with synthetic process metadata.

Navigation: the brand/company name at the top of the sidebar opens the dashboard and refreshes its data when already there. At 768px/390px use the navigation button to open the readable drawer. The single avatar opens Profile & Preferences, applicable Settings, mode switching and Sign Out. Under Settings → Company Profile & Branding, the owner can upload/remove a private company logo. Choose Synthetic Owner Preview Business for sample books; Synthetic Preview Second Company is a separate empty synthetic company for switching checks.

The canonical integrated application is running at the URL above. Windows PowerShell5 startup passed after its parser compatibility correction. SOURCE_REVISION.txt and TEST_RESULTS.md identify the current source and fresh evidence. Localhost is available only on this Windows computer.

Owner review: inspect Dashboard/Reports, edit filters before applying, open all Settings tabs, Profile sessions, themes and company switching. Use synthetic books. Give feedback with page URL, viewport and expected/actual behavior; never include passwords or private books. Installed labels should be non-sensitive and may remain on the device after logout. Physical-device installation remains owner acceptance.
