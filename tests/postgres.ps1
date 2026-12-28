#Requires -Version 7.4
# Real PostgreSQL smoke test. No network other than the disposable loopback server.
# Optional additional PostgreSQL-only checks for the sibling Box, Wake and Corelink APIs.
[CmdletBinding()]
param(
    [ValidateScript({ Test-Path -LiteralPath $_ -PathType Leaf })]
    [string]$PostgresDDL
)
$ErrorActionPreference = 'Stop'
if (Test-Path -LiteralPath '/run/secrets/shinede') { throw 'Use an isolated development copy.' }
if ($PostgresDDL) {
    $PostgresDDL = (Resolve-Path -LiteralPath $PostgresDDL).Path
    $root = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../..')).Path
    foreach ($relative in 'App-ShinedeBox-API/.env','App-ShinedeWake-API/.env','App-Corelink-API/.env',
        'auth/.env','../../API/auth/.env') {
        if (Test-Path -LiteralPath (Join-Path $root $relative)) {
            throw 'Run the extended suite from a copy without local environment files.'
        }
    }
}
$oldFixturePassword = $env:WB_TEST_PASSWORD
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
    initdb -D $data --encoding=UTF8 --locale=C -U auth_fixture -A scram-sha-256 "--pwfile=$secret" | Out-Null
    Remove-Item -LiteralPath $secret
    # Avoid already bound or reserved ports, including Windows dynamic reservations.
    for ($attempt = 1; $attempt -le 20; $attempt++) {
        $port = Get-Random -Minimum 50000 -Maximum 60000
        $probe = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, $port)
        try {
            $probe.Start()
            break
        } catch [Net.Sockets.SocketException] {
            if ($attempt -eq 20) { throw }
        } finally {
            $probe.Stop()
        }
    }
    $env:SHINEDE_AUTH_TEST_PORT = $port
    $log = Join-Path $folder 'postgres.log'
    $options = "-p $port -h 127.0.0.1 -c timezone=UTC"
    if ($IsWindows) {
        # A server inheriting the PowerShell output pipe keeps it open after
        # pg_ctl exits. Wait for the launcher alone, never for its descendants.
        $arguments = '-D "{0}" -o "{1}" -l "{2}" -w start' -f $data, $options, $log
        $launcher = Start-Process -FilePath (Get-Command pg_ctl.exe).Source -ArgumentList $arguments -WindowStyle Hidden -PassThru
        try {
            $launcher.WaitForExit()
            if ($launcher.ExitCode -ne 0) { throw 'The disposable PostgreSQL instance failed to start.' }
        } finally {
            $launcher.Dispose()
        }
    } else {
        pg_ctl -D $data -o $options -l $log -w start
    }
    $started = $true
    createdb -h 127.0.0.1 -p $port -U auth_fixture -w auth_fixture
    php -d extension=pdo_pgsql (Join-Path $PSScriptRoot 'postgres.php')
    if ($PostgresDDL) {
        $env:WB_TEST_PASSWORD = $env:PGPASSWORD
        $db = 'wb_test_' + [Guid]::NewGuid().ToString('N').Substring(0,12)
        $pgArgs = @('-X','-w','-h','127.0.0.1','-p',$port,'-U','auth_fixture','-v','ON_ERROR_STOP=1','-q')
        psql @pgArgs postgres -c "CREATE DATABASE $db"
        psql @pgArgs $db -f $PostgresDDL
        $seed = "SET search_path = machines,socle;" +
            "INSERT INTO users(username,email,password_hash) VALUES ('test','test@example.invalid','dummy');" +
            "INSERT INTO wake_devices(name,mac_address,corelink_machine_key) VALUES ('demo','00-00-00-00-00-01','fixture');"
        psql @pgArgs $db -c $seed
        foreach ($step in 'ShinedeBox:test','Corelink:seed','ShinedeWake:test','Corelink:test') {
            $project, $mode = $step.Split(':')
            $test = Join-Path $root "App-$project-API/tests/database.php"
            php -d extension=pdo_pgsql -d "sys_temp_dir=$folder" $test pgsql $db $port auth_fixture $mode
        }
    }
} finally {
    $env:WB_TEST_PASSWORD = $oldFixturePassword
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
