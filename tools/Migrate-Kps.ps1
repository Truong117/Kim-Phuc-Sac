#requires -Version 5.1
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][ValidateSet('staging', 'production')][string]$Environment,
    [switch]$Setup,
    [switch]$StatusOnly,
    [string]$RepositoryRoot = (Get-Location).Path,
    [string]$Php = 'php',
    [ValidateSet('WebsiteLeadPermissionSeeder')][string]$Seeder,
    [switch]$MigrateFirst
)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
if ($Setup -and ($Seeder -or $MigrateFirst)) { throw 'Run -Setup separately from seeding.' }
if ($MigrateFirst -and !$Seeder) { throw '-MigrateFirst requires -Seeder WebsiteLeadPermissionSeeder.' }
if ($Seeder) { $Seeder = 'WebsiteLeadPermissionSeeder' }
$releaseBranch = if ($Environment -eq 'production') { 'main' } else { 'staging' }
$store = Join-Path $env:LOCALAPPDATA 'KPS\MigrationTool'
$profilePath = Join-Path $store ($Environment + '.json')
$utf8 = New-Object System.Text.UTF8Encoding($false)
New-Item -ItemType Directory -Path $store -Force | Out-Null

function Read-Default([string]$Label, [string]$Default) {
    $value = Read-Host "$Label [$Default]"
    if ([string]::IsNullOrWhiteSpace($value)) { return $Default }
    return $value.Trim()
}
if ($Setup) {
    $caDefault = ''
    $existingStaging = Join-Path $store 'staging.json'
    if ($Environment -eq 'production' -and (Test-Path -LiteralPath $existingStaging)) {
        $caDefault = (Get-Content -LiteralPath $existingStaging -Raw | ConvertFrom-Json).ca
    }
    $profile = [ordered]@{
        version = 1; environment = $Environment
        host = Read-Default 'TiDB host' ''
        port = 4000; database = 'kps_internal'
        username = Read-Default 'Migrator username (copy from TiDB)' ''
        ca = (Read-Default 'CA file path' $caDefault).Trim('"')
    }
    if ($profile.host -notmatch '^[a-zA-Z0-9.-]+$' -or $profile.username -notmatch '^[a-zA-Z0-9]+\.kps_(ci_)?migrator$') {
        throw 'Invalid host or migrator username; do not include quotes, @%, or a URL.'
    }
    $profile.ca = (Resolve-Path -LiteralPath $profile.ca).Path
    $profile['ca_sha256'] = (Get-FileHash -LiteralPath $profile.ca -Algorithm SHA256).Hash.ToLowerInvariant()
    $other = Join-Path $store ($(if ($Environment -eq 'staging') { 'production' } else { 'staging' }) + '.json')
    if (Test-Path -LiteralPath $other) {
        $otherProfile = Get-Content -LiteralPath $other -Raw | ConvertFrom-Json
        if ($otherProfile.username.Split('.')[0] -ceq $profile.username.Split('.')[0]) { throw 'Staging and production must use different TiDB prefixes.' }
    }
    [IO.File]::WriteAllText($profilePath, ($profile | ConvertTo-Json), $utf8)
    Write-Host "Profile saved: $profilePath (no password)."
    return
}
if (!(Test-Path -LiteralPath $profilePath)) { throw "Run with -Environment $Environment -Setup once first." }
$profile = Get-Content -LiteralPath $profilePath -Raw | ConvertFrom-Json
if ($profile.version -ne 1 -or $profile.environment -cne $Environment) { throw 'Profile environment/version mismatch.' }
if ((Get-FileHash -LiteralPath $profile.ca -Algorithm SHA256).Hash.ToLowerInvariant() -cne $profile.ca_sha256) { throw 'CA changed. Check it and run -Setup again.' }
$RepositoryRoot = (Resolve-Path -LiteralPath $RepositoryRoot).Path
if (!(Test-Path -LiteralPath (Join-Path $RepositoryRoot 'backend\vendor\autoload.php'))) { throw 'RepositoryRoot must contain backend/vendor/autoload.php (install backend dependencies first).' }
$runner = Join-Path $PSScriptRoot 'kps-migrate.php'
if (!(Test-Path -LiteralPath $runner)) { throw 'Missing sibling kps-migrate.php.' }
$lock = $null; $password = $null; $pointer = [IntPtr]::Zero; $inputData = $null; $payload = $null
$temp = Join-Path ([IO.Path]::GetTempPath()) ('kps-migrate-' + [guid]::NewGuid())
$receipt = [ordered]@{ environment = $Environment; started_at = [DateTime]::UtcNow.ToString('o'); outcome = 'stopped'; commit = $null }
try {
    $lock = [IO.File]::Open((Join-Path $store ($Environment + '.lock')), 'OpenOrCreate', 'ReadWrite', 'None')
    $origin = & git -C $RepositoryRoot remote get-url origin
    if ($LASTEXITCODE -ne 0 -or $origin -notmatch '^(https://github\.com/|git@github\.com:)Truong117/Kim-Phuc-Sac(?:\.git)?/?$') { throw 'Origin must be Truong117/Kim-Phuc-Sac.' }
    & git -C $RepositoryRoot fetch origin "+refs/heads/${releaseBranch}:refs/remotes/origin/${releaseBranch}"
    if ($LASTEXITCODE -ne 0) { throw 'Git fetch failed; no DB connection attempted.' }
    $source = (& git -C $RepositoryRoot rev-parse "refs/remotes/origin/$releaseBranch").Trim()
    if ($LASTEXITCODE -ne 0 -or $source -notmatch '^[a-f0-9]{40}$') { throw 'Cannot resolve release SHA.' }
    & git -C $RepositoryRoot diff --quiet $source -- backend
    if ($LASTEXITCODE -ne 0) { throw 'Local tracked backend differs from target release. Update/stash local work before running; no DB connection attempted.' }
    $receipt.commit = $source
    if ($Seeder) {
        $receipt['seeder'] = $Seeder
        $seederPath = "backend/database/seeders/$Seeder.php"
        $releaseBlob = & git -C $RepositoryRoot rev-parse --verify "${source}:$seederPath"
        if ($LASTEXITCODE -ne 0) { throw 'This release does not contain the requested seeder.' }
        $localBlob = & git -C $RepositoryRoot hash-object "--path=$seederPath" $seederPath
        if ($LASTEXITCODE -ne 0 -or $localBlob -cne $releaseBlob) { throw 'Seeder differs from the release.' }
        $seedHash = (Get-FileHash -LiteralPath (Join-Path $RepositoryRoot $seederPath) -Algorithm SHA256).Hash.ToLowerInvariant()
    }
    New-Item -ItemType Directory -Path $temp | Out-Null
    $paths = @(& git -C $RepositoryRoot ls-tree -r --name-only $source -- backend/database/migrations)
    if ($LASTEXITCODE -ne 0) { throw 'Cannot list release migrations.' }
    $files = @()
    foreach ($path in $paths) {
        if ($path -notmatch '^backend/database/migrations/[0-9_]+_[a-z0-9_]+\.php$') { throw "Unexpected migration path: $path" }
        $content = & git -C $RepositoryRoot show "${source}:$path"
        if ($LASTEXITCODE -ne 0) { throw "Cannot read $path" }
        $file = Join-Path $temp ([IO.Path]::GetFileName($path))
        [IO.File]::WriteAllText($file, (($content -join "`n") + "`n"), $utf8)
        $files += [ordered]@{ path = $file; sha256 = (Get-FileHash $file -Algorithm SHA256).Hash.ToLowerInvariant() }
    }
    if ($files.Count -eq 0) { throw 'No migration files found.' }
    Write-Host "TARGET: $Environment | $($profile.host) | $($profile.database) | $($profile.username)"
    Write-Host "SOURCE: origin/$releaseBranch @ $source"
    $password = Read-Host 'Migrator password' -AsSecureString
    $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($password)
    $inputData = @{ profile = $profile; password = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer); files = $files; mode = 'plan'; expected_ledger = $null }
    if ($Seeder) {
        # Separate modes fail closed if the installed PHP runner is still the old version.
        $inputData.mode = 'seed-plan'
        $inputData.seeder = $Seeder
        $inputData.seeder_sha256 = $seedHash
    }
    function Invoke-Runner {
        $json = $inputData | ConvertTo-Json -Depth 8 -Compress
        $payload = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($json))
        try {
            $reply = $payload | & $Php -d display_errors=stderr $runner (Join-Path $RepositoryRoot 'backend')
            if ($LASTEXITCODE -ne 0) { throw 'Migration runner stopped; inspect the error above. Do not blindly rerun partial DDL.' }
            return (($reply -join "`n") | ConvertFrom-Json)
        } finally { $json = $null; $payload = $null }
    }
    $plan = Invoke-Runner
    $receipt['pending'] = @($plan.pending)
    Write-Host "Identity verified: $($plan.account); TLS enabled."
    Write-Host "Applied: $($plan.applied_count); pending: $(@($plan.pending).Count)"
    foreach ($name in $plan.pending) { Write-Host "  + $name" }
    $pending = @($plan.pending).Count
    $missing = 0
    if ($Seeder) {
        $missing = @($plan.seed.missing_grants).Count
        $receipt['missing_grants'] = $missing
        Write-Host "SEEDER: $Seeder | Missing grants: $missing"
        foreach ($code in $plan.seed.missing_permissions) { Write-Host "  + Permission: $code" }
        foreach ($grant in $plan.seed.missing_grants) { Write-Host "  + Grant: $grant" }
        if ($pending -gt 0 -and !$MigrateFirst) {
            Write-Host 'Seeding needs all migrations applied. Use -MigrateFirst to include all pending migrations.'
            if (!$StatusOnly) { throw 'Pending migrations. Nothing was changed.' }
        }
    }
    if ($StatusOnly) { $receipt.outcome = 'status_ok'; return }
    if ($pending -eq 0 -and (!$Seeder -or $missing -eq 0)) {
        if ($Seeder) { Write-Host 'SEEDER_OK: grants already complete; no changes.' }
        $receipt.outcome = 'status_ok'
        return
    }
    if ($Seeder) {
        $action = if ($pending -gt 0) { 'MIGRATE+SEED' } else { 'SEED' }
        $confirm = "$action $Environment"
        if ((Read-Host "Type '$confirm' to apply the displayed changes") -cne $confirm) {
            $receipt.outcome = 'cancelled'
            throw 'Confirmation did not match. Nothing was changed.'
        }
        $inputData.expected_seed = $plan.seed.sha256
    }
    $inputData.expected_ledger = $plan.ledger_sha256
    if ($pending -gt 0) {
        $inputData.mode = if ($Seeder) { 'seed-migrate' } else { 'execute' }
        $result = Invoke-Runner
        $receipt['applied'] = @($result.executed)
        Write-Host "MIGRATION_OK: $Environment; $($result.applied_count) applied; no pending migrations."
        if ($Seeder) {
            # DDL is durable. Only allow the separately committed seed if the preview still matches.
            $receipt.outcome = 'migrated_seed_incomplete'
            $inputData.mode = 'seed-plan'
            $after = Invoke-Runner
            if (@($after.pending).Count -gt 0 -or $after.seed.sha256 -cne $plan.seed.sha256) {
                throw 'Database changed during migrations. Preview again without -MigrateFirst.'
            }
            $inputData.expected_ledger = $after.ledger_sha256
        }
    }
    if ($Seeder) {
        if ($missing -gt 0) {
            $inputData.mode = 'seed-execute'
            $verified = Invoke-Runner
            if (@($verified.seed.missing_grants).Count -ne 0) { throw 'Incomplete seeder result.' }
        }
        $receipt['verified'] = $true
        Write-Host "SEEDER_OK: $Environment | $Seeder | 13/13 expected grants verified."
    }
    $receipt.outcome = 'success'
} finally {
    if ($pointer -ne [IntPtr]::Zero) { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer) }
    if ($password) { $password.Dispose() }
    if ($inputData) { $inputData.Clear() }
    $payload = $null
    Remove-Item -LiteralPath $temp -Recurse -Force -ErrorAction SilentlyContinue
    if ($lock) {
        $receipt['finished_at'] = [DateTime]::UtcNow.ToString('o')
        $logDir = Join-Path $store 'logs'
        New-Item -ItemType Directory -Path $logDir -Force | Out-Null
        $logPath = Join-Path $logDir ($Environment + '-' + [guid]::NewGuid() + '.json')
        try { [IO.File]::WriteAllText($logPath, ($receipt | ConvertTo-Json -Depth 5), $utf8); Write-Host "Receipt: $logPath" }
        finally { $lock.Dispose() }
    }
}
