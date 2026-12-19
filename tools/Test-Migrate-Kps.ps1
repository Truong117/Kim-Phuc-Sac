# Offline launcher tests. No real Git remotes, DB connections or profile credentials.
[CmdletBinding()]
param()
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$launcher = Join-Path $PSScriptRoot 'Migrate-Kps.ps1'
$originalLocal = $env:LOCALAPPDATA
$base = [IO.Path]::GetFullPath([IO.Path]::GetTempPath())
$fixture = Join-Path $base ('kps-tool-test-' + [guid]::NewGuid())
$seeder = 'WebsiteLeadPermissionSeeder'

function Invoke-FixtureGit {
    $global:LASTEXITCODE = 0
    switch ($args[2]) {
        'remote' { 'https://github.com/Truong117/Kim-Phuc-Sac.git' }
        'fetch' {}
        'diff' {}
        'rev-parse' { 'a' * 40 }
        'hash-object' { 'a' * 40 }
        'ls-tree' { 'backend/database/migrations/2026_12_18_000000_add_website_lead_workflow.php' }
        'show' { '<?php // fixture' }
        default { throw 'Unexpected Git command.' }
    }
}

function Read-FixtureAnswer([string]$Prompt, [switch]$AsSecureString) {
    if ($AsSecureString) {
        $scenario.passwords++
        return ConvertTo-SecureString -AsPlainText 'fake-migrator-password' -Force
    }
    $scenario.confirmations++
    return $scenario.answer
}

function Invoke-FixtureRunner {
    $global:LASTEXITCODE = 0
    $request = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String(($input -join ''))) | ConvertFrom-Json
    $scenario.modes.Add($request.mode)
    if ($request.password -cne 'fake-migrator-password') { throw 'Wrong test input.' }
    $reply = @{
        account = 'test.kps_migrator'; applied_count = 52; pending = @()
        ledger_sha256 = 'new-ledger'
    }
    if ($request.mode -like 'seed-*') {
        if ($request.seeder -cne 'WebsiteLeadPermissionSeeder' -or $request.seeder_sha256.Length -ne 64) { throw 'Unpinned seeder.' }
        $reply.seed = @{ missing_grants = @(); missing_permissions = @(); sha256 = 'seed-plan' }
        if ($scenario.missing) { $reply.seed.missing_grants = @('EXECUTIVE_ASSISTANT leads.website.view ORGANIZATION') }
    }
    if ($scenario.pending) {
        $reply.pending = @('2026_12_18_000000_add_website_lead_workflow')
        $reply.ledger_sha256 = 'old-ledger'
    }
    if ($request.mode -in 'execute','seed-migrate') {
        if ($request.expected_ledger -ne 'old-ledger') { throw 'Migration preview lost.' }
        $reply.executed = $reply.pending
        $scenario.pending = $false
    }
    if ($request.mode -eq 'seed-execute') {
        if ($scenario.pending -or $request.expected_ledger -ne 'new-ledger' -or $request.expected_seed -ne 'seed-plan') {
            throw 'Seeder was not bound to the post-migration preview.'
        }
        $reply.seed.missing_grants = @()
    }
    $reply | ConvertTo-Json -Depth 5 -Compress
}

function Test-LauncherCase([hashtable]$Options, [string]$Expected, [bool]$Pending, [string]$Answer = '', [string]$Failure = '', [bool]$Missing = $true) {
    $scenario = @{
        pending = $Pending; missing = $Missing; answer = $Answer
        modes = [Collections.Generic.List[string]]::new(); confirmations = 0; passwords = 0
    }
    $reason = ''
    try {
        & $launcher -Environment staging -RepositoryRoot $fixture -Php 'Invoke-FixtureRunner' @Options 6>$null
    } catch { $reason = $_.Exception.Message }
    if (($Failure -and $reason -notlike "*$Failure*") -or (!$Failure -and $reason)) { throw "Unexpected outcome: $reason" }
    if (($scenario.modes -join ',') -cne $Expected) { throw "Expected $Expected. Observed $($scenario.modes)." }
    if ($scenario.passwords -ne [int][bool]$Expected -or $scenario.confirmations -ne [int][bool]$Answer) {
        throw 'Unexpected password or confirmation prompt count.'
    }
}

try {
    $env:LOCALAPPDATA = $fixture
    $store = Join-Path $fixture 'KPS/MigrationTool'
    foreach ($folder in @($store, (Join-Path $fixture 'backend/vendor'), (Join-Path $fixture 'backend/database/seeders'))) {
        New-Item -ItemType Directory -Path $folder -Force | Out-Null
    }
    $ca = Join-Path $fixture 'test-ca'
    Set-Content -LiteralPath $ca -Value 'fixture'
    Set-Content -LiteralPath (Join-Path $fixture 'backend/vendor/autoload.php') -Value 'fixture'
    Set-Content -LiteralPath (Join-Path $fixture 'backend/database/seeders/WebsiteLeadPermissionSeeder.php') -Value 'fixture'
    @{
        version = 1; environment = 'staging'; ca = $ca; host = 'example.invalid'
        ca_sha256 = (Get-FileHash $ca).Hash.ToLowerInvariant(); username = 'test.kps_migrator'; database = 'kps_internal'; port = 4000
    } | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $store 'staging.json')
    Set-Alias -Scope Local -Name git -Value Invoke-FixtureGit
    Set-Alias -Scope Local -Name Read-Host -Value Read-FixtureAnswer

    Test-LauncherCase @{} 'plan,execute' $true
    Test-LauncherCase @{} 'plan' $false
    Test-LauncherCase @{StatusOnly=$true} 'plan' $true
    Test-LauncherCase @{Seeder=$seeder; StatusOnly=$true} 'seed-plan' $true
    Test-LauncherCase @{Seeder=$seeder} 'seed-plan' $true '' 'Pending migrations'
    Test-LauncherCase @{Seeder=$seeder} 'seed-plan' $false 'SEED production' 'Confirmation did not match'
    Test-LauncherCase @{Seeder=$seeder} 'seed-plan,seed-execute' $false 'SEED staging'
    Test-LauncherCase @{Seeder=$seeder} 'seed-plan' $false '' '' $false
    Test-LauncherCase @{Seeder=$seeder; MigrateFirst=$true} 'seed-plan,seed-migrate,seed-plan,seed-execute' $true 'MIGRATE+SEED staging'
    Test-LauncherCase @{MigrateFirst=$true} '' $true '' 'requires -Seeder'
    Test-LauncherCase @{Seeder='DatabaseSeeder'} '' $false '' 'DatabaseSeeder'

    $logs = Get-ChildItem -LiteralPath (Join-Path $store 'logs') -File
    if ($logs | Select-String -SimpleMatch 'fake-migrator-password') { throw 'Credential leaked into receipt.' }
    Write-Host 'PASS: migration launcher preview, no-op, compatibility, consent, one password and safe receipts.'
} finally {
    $env:LOCALAPPDATA = $originalLocal
    if ([IO.Path]::GetDirectoryName([IO.Path]::GetFullPath($fixture)) -eq $base.TrimEnd('\','/') -and (Split-Path $fixture -Leaf) -match '^kps-tool-test-[a-f0-9-]{36}$') {
        Remove-Item -LiteralPath $fixture -Recurse -Force
    }
}
