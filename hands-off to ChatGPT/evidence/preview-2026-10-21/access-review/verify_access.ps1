# Safe access-helper regression: no password value is printed or changed.
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../../../..')).Path
$results = [Collections.Generic.List[object]]::new()
function Record([string] $Name, [bool] $Pass) {
    $results.Add([pscustomobject]@{ name = $Name; pass = $Pass })
    if (-not $Pass) { throw "Failed: $Name" }
}
Push-Location $root
try {
    $accessPath = Join-Path $root 'storage/framework/testing/preview-demo-access.json'
    $before = (Get-FileHash -LiteralPath $accessPath -Algorithm SHA256).Hash
    $first = (& php scripts/preview_access.php ensure | Out-String | ConvertFrom-Json)
    Record 'Ensure returns only synthetic owner metadata' ($LASTEXITCODE -eq 0 -and $first.ready -and $first.username -eq 'synthetic-preview-owner' -and -not $first.PSObject.Properties['password'])
    $second = (& php scripts/preview_access.php ensure | Out-String | ConvertFrom-Json)
    Record 'Repeated ensure preserves fixture identity and private credential bytes' ($LASTEXITCODE -eq 0 -and $first.user_id -eq $second.user_id -and $first.company_id -eq $second.company_id -and (Get-FileHash -LiteralPath $accessPath -Algorithm SHA256).Hash -eq $before)
    $safeError = & php scripts/preview_access.php ensure forbidden-secret-argument 2>&1 | Out-String
    Record 'Extra command arguments are rejected without reflecting their value' ($LASTEXITCODE -eq 1 -and -not $safeError.Contains('forbidden-secret-argument'))
    $safeError = 'short' | & php scripts/preview_access.php set-password 2>&1 | Out-String
    Record 'Short stdin password is rejected and existing credential bytes remain intact' ($LASTEXITCODE -eq 1 -and (Get-FileHash -LiteralPath $accessPath -Algorithm SHA256).Hash -eq $before)
    $oldEnvironment = [Environment]::GetEnvironmentVariable('APP_ENV', 'Process')
    try {
        $env:APP_ENV = 'production'
        $safeError = & php scripts/preview_access.php ensure 2>&1 | Out-String
        Record 'Production environment refuses provisioning before database access' ($LASTEXITCODE -eq 1 -and $safeError.Contains('Only the existing isolated localhost candidate'))
    } finally { [Environment]::SetEnvironmentVariable('APP_ENV', $oldEnvironment, 'Process') }
    $oldAI = [Environment]::GetEnvironmentVariable('AI_MODE', 'Process')
    try {
        $env:AI_MODE = 'provider'
        $safeError = & php scripts/preview_access.php ensure 2>&1 | Out-String
        Record 'AI-enabled environment refuses preview provisioning' ($LASTEXITCODE -eq 1 -and $safeError.Contains('Only the existing isolated localhost candidate'))
    } finally { [Environment]::SetEnvironmentVariable('AI_MODE', $oldAI, 'Process') }
    $acl = Get-Acl -LiteralPath $accessPath
    $currentSid = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    $allowed = @($currentSid, 'S-1-5-18')
    $unexpected = @($acl.Access | Where-Object { $_.AccessControlType -eq 'Allow' -and $_.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value -notin $allowed })
    Record 'Credential ACL is protected and grants only current owner and SYSTEM' ($acl.AreAccessRulesProtected -and $unexpected.Count -eq 0)
    Record 'Credential file is ignored by Git' ((& git check-ignore storage/framework/testing/preview-demo-access.json) -eq 'storage/framework/testing/preview-demo-access.json')
    $parseErrors = $null
    $tokens = $null
    $ast = [Management.Automation.Language.Parser]::ParseFile((Join-Path $root 'scripts/preview.ps1'), [ref] $tokens, [ref] $parseErrors)
    Record 'PowerShell helper parses cleanly' ($parseErrors.Count -eq 0)
    $definition = $ast.Find({ param($node) $node -is [Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -eq 'Get-PreviewProcess' }, $true)
    . ([scriptblock]::Create($definition.Extent.Text))
    function Get-NetTCPConnection { param($State, $LocalPort, $ErrorAction) return $script:mockListeners }
    function Get-CimInstance { param($ClassName, $Filter) return $script:mockProcess }
    $expectedBinary = Join-Path $root 'synthetic-runtime/php.exe'
    $expectedRoot = Join-Path $root 'public'
    $script:mockProcess = [pscustomobject]@{ ProcessId = 1234; ExecutablePath = $expectedBinary; CommandLine = '"' + $expectedBinary + '" -S 127.0.0.1:8017 -t "' + $expectedRoot + '"' }
    $script:mockListeners = @()
    Record 'Missing listener returns no process' ($null -eq (Get-PreviewProcess 8017 $expectedBinary @('-s 127.0.0.1:8017', $expectedRoot)))
    $script:mockListeners = @([pscustomobject]@{ OwningProcess = 1234; LocalAddress = '127.0.0.1' })
    Record 'Correct localhost process and quoted workspace path are recognized' ((Get-PreviewProcess 8017 $expectedBinary @('-s 127.0.0.1:8017', $expectedRoot)).ProcessId -eq 1234)
    foreach ($case in @('wildcard binding', 'foreign executable', 'foreign workspace', 'multiple process owners')) {
        $script:mockListeners = @([pscustomobject]@{ OwningProcess = 1234; LocalAddress = '127.0.0.1' })
        $script:mockProcess.ExecutablePath = $expectedBinary
        $requiredParts = @('-s 127.0.0.1:8017', $expectedRoot)
        switch ($case) {
            'wildcard binding' { $script:mockListeners[0].LocalAddress = '0.0.0.0' }
            'foreign executable' { $script:mockProcess.ExecutablePath = Join-Path $root 'foreign/php.exe' }
            'foreign workspace' { $requiredParts = @('C:/unrelated-owner-project/public') }
            'multiple process owners' { $script:mockListeners += [pscustomobject]@{ OwningProcess = 9999; LocalAddress = '127.0.0.1' } }
        }
        $refused = $false
        try { Get-PreviewProcess 8017 $expectedBinary $requiredParts | Out-Null } catch { $refused = $_.Exception.Message.Contains('No process was changed.') }
        Record ('Process identity guard rejects ' + $case) $refused
    }
    $report = [pscustomobject]@{ timestamp_utc = [DateTime]::UtcNow.ToString('o'); passed = $true; checks = $results; secret_values_recorded = $false; real_runtime_stopped = $false; password_changed = $false }
    $report | ConvertTo-Json -Depth 6 | Set-Content -LiteralPath (Join-Path $PSScriptRoot 'access-regression.json') -Encoding utf8
    Write-Output ('PASS: ' + $results.Count + ' preview access/runtime boundary checks; no password disclosed or changed and no runtime stopped.')
} finally { Pop-Location }
