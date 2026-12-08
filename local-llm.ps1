param(
    [Parameter(Mandatory = $true)][ValidateSet('start', 'stop', 'status')][string]$Action,
    [Parameter(Mandatory = $true)][int]$Port,
    [string]$ModelPath = '',
    [string]$ArgsBase64 = '',
    [string]$Server = 'E:\llama.cpp\llama-server.exe'
)

$ErrorActionPreference = 'Stop'

function Test-Port([int]$PortNumber) {
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $task = $client.ConnectAsync('127.0.0.1', $PortNumber)
        if (-not $task.Wait(700)) { return $false }
        return $client.Connected
    } catch {
        return $false
    } finally {
        $client.Dispose()
    }
}

switch ($Action) {
    'status' {
        if (Test-Port $Port) { 'running' } else { 'stopped' }
        break
    }
    'stop' {
        $connections = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue
        if (-not $connections) {
            "not running on port $Port"
            break
        }
        foreach ($connection in $connections) {
            Stop-Process -Id $connection.OwningProcess -Force -ErrorAction SilentlyContinue
        }
        "stopped port $Port"
        break
    }
    'start' {
        if (Test-Port $Port) {
            "already running on port $Port"
            break
        }
        if (-not (Test-Path $Server)) { throw "llama-server not found: $Server" }
        if ($ModelPath -eq '' -or -not (Test-Path $ModelPath)) { throw "model not found: $ModelPath" }

        $modelArgs = @()
        if ($ArgsBase64 -ne '') {
            $json = [System.Text.Encoding]::UTF8.GetString([System.Convert]::FromBase64String($ArgsBase64))
            $parsed = $json | ConvertFrom-Json
            if ($null -ne $parsed) { $modelArgs = @($parsed) }
        }

        $argList = @('-m', $ModelPath, '--host', '127.0.0.1', '--port', "$Port") + $modelArgs
        $logDir = 'E:\llama.cpp\logs'
        New-Item -ItemType Directory -Force -Path $logDir | Out-Null
        $out = Join-Path $logDir "llama-$Port.out.log"
        $err = Join-Path $logDir "llama-$Port.err.log"

        Start-Process -FilePath $Server -ArgumentList $argList `
            -RedirectStandardOutput $out -RedirectStandardError $err -WindowStyle Hidden | Out-Null

        for ($i = 0; $i -lt 360; $i++) {
            Start-Sleep -Milliseconds 500
            if (Test-Port $Port) {
                "started on port $Port"
                break
            }
        }
        if (-not (Test-Port $Port)) {
            throw "llama-server did not start on port $Port. See $err"
        }
        break
    }
}
