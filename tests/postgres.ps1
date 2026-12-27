# Real PostgreSQL smoke test. No network other than the disposable loopback server.
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true
$folder = Join-Path ([IO.Path]::GetTempPath()) ('shinede-auth-test-' + [Guid]::NewGuid().ToString('N'))
$data = Join-Path $folder 'db'
$oldPassword = $env:PGPASSWORD
$oldPort = $env:SHINEDE_AUTH_TEST_PORT
$started = $false
try {
    New-Item -ItemType Directory -Path $folder | Out-Null
    $env:PGPASSWORD = [Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
    $secret = Join-Path $folder 'init.txt'
    Set-Content -LiteralPath $secret -Value $env:PGPASSWORD -Encoding ascii
    $port = Get-Random -Minimum 50000 -Maximum 60000
    $env:SHINEDE_AUTH_TEST_PORT = $port
    initdb -D $data --encoding=UTF8 --locale=C -U auth_fixture -A scram-sha-256 "--pwfile=$secret" | Out-Null
    Remove-Item -LiteralPath $secret
    pg_ctl -D $data -o "-p $port -h 127.0.0.1 -c timezone=UTC" -l (Join-Path $folder 'postgres.log') -w start
    $started = $true
    createdb -h 127.0.0.1 -p $port -U auth_fixture -w auth_fixture
    php -d extension=pdo_pgsql (Join-Path $PSScriptRoot 'postgres.php')
} finally {
    $env:PGPASSWORD = $oldPassword
    $env:SHINEDE_AUTH_TEST_PORT = $oldPort
    if ($started) { pg_ctl -D $data -m fast -w stop | Out-Null }
    if (Test-Path -LiteralPath $folder) {
        $resolved = (Resolve-Path -LiteralPath $folder).Path
        if ($resolved -eq $folder -and (Split-Path -Leaf $resolved) -match '^shinede-auth-test-[0-9a-f]{32}$') {
            Remove-Item -LiteralPath $resolved -Recurse -Force
        }
    }
}
