[CmdletBinding()]
param(
    [ValidateSet('Status', 'Start', 'Stop', 'EnsureDemo', 'SetPassword')]
    [string] $Action = 'Status'
)

$ErrorActionPreference = 'Stop'
$projectRoot = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..')).TrimEnd('\', '/')
$testingRoot = Join-Path $projectRoot 'storage/framework/testing'
$webRoot = Join-Path $projectRoot 'public'
$router = Join-Path $projectRoot 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'
$dataRoot = Join-Path $testingRoot 'mysql-runtime'
$phpPath = (Get-Command php.exe -ErrorAction Stop).Source
$mysqlPath = (Get-Command mysqld.exe -ErrorAction Stop).Source

function Get-PreviewProcess([int] $Port, [string] $Binary, [string[]] $RequiredCommandParts) {
    $listeners = @(Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue)
    if ($listeners.Count -eq 0) { return $null }
    $processIds = @($listeners.OwningProcess | Select-Object -Unique)
    if ($processIds.Count -ne 1 -or @($listeners | Where-Object LocalAddress -ne '127.0.0.1').Count -gt 0) {
        throw "Port $Port is not a single localhost-only preview listener. No process was changed."
    }
    $processInfo = Get-CimInstance Win32_Process -Filter ('ProcessId=' + $processIds[0])
    if (-not $processInfo -or -not $processInfo.ExecutablePath -or
        -not [string]::Equals([IO.Path]::GetFullPath($processInfo.ExecutablePath), [IO.Path]::GetFullPath($Binary), [StringComparison]::OrdinalIgnoreCase)) {
        throw "Port $Port belongs to an unverified process. No process was changed."
    }
    $normalizedCommand = $processInfo.CommandLine.Replace('\', '/').Replace('"', '').ToLowerInvariant()
    foreach ($part in $RequiredCommandParts) {
        if (-not $normalizedCommand.Contains($part.Replace('\', '/').ToLowerInvariant())) {
            throw "Port $Port has an unexpected command line. No process was changed."
        }
    }
    return $processInfo
}

function Get-WebProcess {
    return Get-PreviewProcess 8017 $phpPath @('-s 127.0.0.1:8017', $webRoot, $router)
}

function Get-DatabaseProcess {
    return Get-PreviewProcess 33316 $mysqlPath @('--no-defaults', ('--datadir=' + $dataRoot), '--port=33316', '--bind-address=127.0.0.1', '--mysqlx=off')
}

function Quote-ProcessArgument([string] $Value) {
    if ($Value.Contains('"')) { throw 'Unexpected double quote in runtime path.' }
    return '"' + $Value + '"'
}

function Wait-PreviewListener([string] $Service) {
    $deadline = [DateTime]::UtcNow.AddSeconds(30)
    do {
        $ready = if ($Service -eq 'Web') { Get-WebProcess } else { Get-DatabaseProcess }
        if ($ready) { return $ready }
        Start-Sleep -Milliseconds 250
    } while ([DateTime]::UtcNow -lt $deadline)
    throw "The local $Service listener did not become ready. Inspect its private runtime log."
}

Push-Location $projectRoot
try {
    if ($Action -ne 'Stop') {
        $configCheck = & $phpPath (Join-Path $PSScriptRoot 'preview_access.php') check-config
        if ($LASTEXITCODE -ne 0) { throw 'Local preview configuration guard failed. No runtime was started.' }
    }
    if ($Action -eq 'SetPassword') {
        # SecureString is converted only in memory and sent through an anonymous stdin pipe.
        # No secret is added to command arguments, shell history, environment or output.
        $securePassword = Read-Host 'Choose a synthetic preview password (16-128 bytes)' -AsSecureString
        $buffer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($securePassword)
        try {
            $plainPassword = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($buffer)
            $startInfo = [Diagnostics.ProcessStartInfo]::new()
            $startInfo.FileName = $phpPath
            $startInfo.WorkingDirectory = $projectRoot
            $startInfo.Arguments = (Quote-ProcessArgument (Join-Path $PSScriptRoot 'preview_access.php')) + ' set-password'
            $startInfo.UseShellExecute = $false
            $startInfo.CreateNoWindow = $true
            $startInfo.RedirectStandardInput = $true
            $process = [Diagnostics.Process]::Start($startInfo)
            $process.StandardInput.Write($plainPassword)
            $process.StandardInput.Close()
            $plainPassword = $null
            $process.WaitForExit()
            if ($process.ExitCode -ne 0) { throw 'Preview password change failed; inspect the preceding safe error.' }
        } finally {
            [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($buffer)
            $securePassword.Dispose()
            $plainPassword = $null
        }
        return
    }
    $databaseProcess = Get-DatabaseProcess
    $webProcess = Get-WebProcess
    if ($Action -eq 'Stop') {
        if ($webProcess) {
            # Validate the listener identity again immediately before stopping it.
            $verifiedProcess = Get-WebProcess
            if ($verifiedProcess.ProcessId -ne $webProcess.ProcessId) { throw 'The listener changed; nothing was stopped.' }
            Stop-Process -Id $verifiedProcess.ProcessId -ErrorAction Stop
        }
        Write-Output 'Local preview web server stopped. The existing isolated database was retained and left running safely.'
        return
    }
    if ($Action -eq 'Start') {
        if (-not $databaseProcess) {
            $resolvedData = (Resolve-Path -LiteralPath $dataRoot).Path
            if (-not $resolvedData.StartsWith($projectRoot + '\', [StringComparison]::OrdinalIgnoreCase) -or
                -not (Test-Path -LiteralPath (Join-Path $resolvedData 'mysql') -PathType Container) -or
                -not (Test-Path -LiteralPath (Join-Path $resolvedData 'tsl_business_candidate') -PathType Container)) {
                throw 'Existing initialized candidate data was not found inside this workspace. No database was created or initialized.'
            }
            $mysqlBase = Split-Path (Split-Path $mysqlPath -Parent) -Parent
            $mysqlArguments = @('--no-defaults', ('--basedir=' + (Quote-ProcessArgument $mysqlBase)),
                ('--datadir=' + (Quote-ProcessArgument $resolvedData)), '--port=33316', '--bind-address=127.0.0.1', '--mysqlx=OFF',
                ('--log-error=' + (Quote-ProcessArgument (Join-Path $dataRoot 'preview-runtime.err'))))
            Start-Process -FilePath $mysqlPath -ArgumentList $mysqlArguments -WorkingDirectory $projectRoot -WindowStyle Hidden | Out-Null
            $databaseProcess = Wait-PreviewListener 'Database'
        }
        if (-not (Test-Path -LiteralPath $router -PathType Leaf)) { throw 'Install the locked Composer dependencies before starting the local preview.' }
        if (-not $webProcess) {
            $webArguments = @('-S', '127.0.0.1:8017', '-t', (Quote-ProcessArgument $webRoot), (Quote-ProcessArgument $router))
            Start-Process -FilePath $phpPath -ArgumentList $webArguments -WorkingDirectory $webRoot -WindowStyle Hidden `
                -RedirectStandardOutput (Join-Path $testingRoot 'preview-web.out.log') `
                -RedirectStandardError (Join-Path $testingRoot 'preview-web.err.log') | Out-Null
            $webProcess = Wait-PreviewListener 'Web'
        }
        $health = Invoke-WebRequest -Uri 'http://127.0.0.1:8017/up' -TimeoutSec 15 -UseBasicParsing
        if ($health.StatusCode -ne 200) { throw 'The local Laravel health endpoint is not ready.' }
    }
    if ($Action -in @('Start', 'EnsureDemo')) {
        & $phpPath (Join-Path $PSScriptRoot 'preview_access.php') ensure
        if ($LASTEXITCODE -ne 0) { throw 'Synthetic owner preview provisioning failed.' }
    } elseif ($databaseProcess) {
        & $phpPath (Join-Path $PSScriptRoot 'preview_access.php') status
        if ($LASTEXITCODE -ne 0) { throw 'Synthetic preview access status failed.' }
    }
    [pscustomobject]@{
        Url = 'http://127.0.0.1:8017/login'
        WebListening = [bool] $webProcess
        WebProcessId = if ($webProcess) { $webProcess.ProcessId } else { $null }
        IsolatedMySQLListening = [bool] $databaseProcess
        MySQLProcessId = if ($databaseProcess) { $databaseProcess.ProcessId } else { $null }
        AI = 'off'
        Production = 'Not modified'
    } | ConvertTo-Json
} finally {
    Pop-Location
}
