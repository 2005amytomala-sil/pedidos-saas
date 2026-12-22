<#
.SYNOPSIS
  Comprueba desde el host Windows que PostgreSQL y Redis NO son accesibles y
  que la API (unico puerto publicado) si responde.

.DESCRIPTION
  1. Prueba TCP a 5432, 5433, 5434 y 6379 en 127.0.0.1 y en localhost
     (localhost se resuelve y se prueba cada direccion: ::1 y 127.0.0.1,
     porque en Windows puede ir por IPv6). Muestra "cerrado" o "ABIERTO".
  2. Si un puerto esta ABIERTO, dice que contenedor lo publica
     (docker ps --filter publish=PUERTO), para distinguir el perfil
     endurecido de otros stacks (por ejemplo los contenedores antiguos del
     stack heredado "pedidos-saas", que publicarian 5433 si se arrancan a
     mano con docker start; su docker-compose.yml ya se retiro).
  3. Confirma que GET /up en el puerto de la API (8080) responde 200 en
     127.0.0.1 y en localhost.
  4. Informativo: prueba la API en las IPv4 de la red local del equipo; debe
     estar cerrada, porque se publica solo en 127.0.0.1.

  Compatible con Windows PowerShell 5.1 y PowerShell 7. No lee .env ni
  imprime secretos. Codigo de salida: 0 si todos los puertos de BD/Redis
  estan cerrados y la API responde; 1 en otro caso.

.PARAMETER ApiPort
  Puerto publicado de la API (APP_PORT de .env). Por defecto 8080.

.PARAMETER TimeoutMs
  Tiempo maximo de cada intento de conexion TCP. Por defecto 1500 ms.

.EXAMPLE
  powershell -NoProfile -ExecutionPolicy Bypass -File scripts\verificar-puertos.ps1
#>
[CmdletBinding()]
param(
    [int]$ApiPort = 8080,
    [int[]]$ClosedPorts = @(5432, 5433, 5434, 6379),
    [int]$TimeoutMs = 1500
)

$ErrorActionPreference = 'Stop'
$script:failures = 0

# Devuelve $true si se puede abrir una conexion TCP a Address:Port.
function Test-TcpPort([System.Net.IPAddress]$Address, [int]$Port) {
    $client = New-Object System.Net.Sockets.TcpClient($Address.AddressFamily)
    try {
        $async = $client.BeginConnect($Address, $Port, $null, $null)
        if (-not $async.AsyncWaitHandle.WaitOne($TimeoutMs, $false)) { return $false }
        try { $client.EndConnect($async); return $true } catch { return $false }
    } catch {
        return $false
    } finally {
        $client.Close()
    }
}

# Nombre de los contenedores que publican ese puerto en el host (o '').
function Get-PortOwner([int]$Port) {
    try {
        $names = & docker ps --filter "publish=$Port" --format '{{.Names}}' 2>$null
        if ($LASTEXITCODE -ne 0) { return '(docker no disponible)' }
        return (@($names) | Where-Object { $_ }) -join ', '
    } catch {
        return '(docker no disponible)'
    }
}

# Destinos: 127.0.0.1 y cada direccion a la que resuelve "localhost".
$targets = New-Object System.Collections.ArrayList
[void]$targets.Add(@{ Label = '127.0.0.1'; Address = [System.Net.IPAddress]::Parse('127.0.0.1') })
foreach ($a in [System.Net.Dns]::GetHostAddresses('localhost')) {
    [void]$targets.Add(@{ Label = "localhost ($a)"; Address = $a })
}

Write-Host ''
Write-Host '== Puertos que deben estar CERRADOS en el host (PostgreSQL / Redis) =='
foreach ($port in $ClosedPorts) {
    foreach ($t in $targets) {
        $open = Test-TcpPort $t.Address $port
        if ($open) {
            $script:failures++
            $owner = Get-PortOwner $port
            if (-not $owner) { $owner = 'ningun contenedor (otro proceso del host)' }
            Write-Host ('  {0,-24} puerto {1,-5} ABIERTO   <- publicado por: {2}' -f $t.Label, $port, $owner) -ForegroundColor Red
        } else {
            Write-Host ('  {0,-24} puerto {1,-5} cerrado' -f $t.Label, $port) -ForegroundColor Green
        }
    }
}

Write-Host ''
Write-Host "== API: puerto $ApiPort debe RESPONDER =="
foreach ($h in @('127.0.0.1', 'localhost')) {
    $url = "http://${h}:$ApiPort/up"
    try {
        $r = Invoke-WebRequest -Uri $url -UseBasicParsing -TimeoutSec 10
        $code = [int]$r.StatusCode
    } catch {
        $code = 0
        if ($_.Exception.Response) { $code = [int]$_.Exception.Response.StatusCode }
    }
    if ($code -eq 200) {
        Write-Host ('  {0,-34} responde 200' -f $url) -ForegroundColor Green
    } else {
        $script:failures++
        $txt = if ($code -eq 0) { 'sin respuesta' } else { "HTTP $code" }
        Write-Host ('  {0,-34} NO responde ({1})' -f $url, $txt) -ForegroundColor Red
    }
}

Write-Host ''
Write-Host "== Informativo: API en las IPv4 de la red local (debe estar cerrada) =="
$lan = @()
try {
    $lan = [System.Net.Dns]::GetHostAddresses([System.Net.Dns]::GetHostName()) |
        Where-Object { $_.AddressFamily -eq 'InterNetwork' -and -not [System.Net.IPAddress]::IsLoopback($_) }
} catch { }
if (-not $lan) {
    Write-Host '  (no se encontraron IPv4 de red local)'
}
foreach ($a in $lan) {
    if (Test-TcpPort $a $ApiPort) {
        Write-Host ('  {0,-24} puerto {1,-5} ABIERTO (la API se ve desde la red local)' -f $a, $ApiPort) -ForegroundColor Yellow
    } else {
        Write-Host ('  {0,-24} puerto {1,-5} cerrado' -f $a, $ApiPort) -ForegroundColor Green
    }
}

Write-Host ''
if ($script:failures -eq 0) {
    Write-Host 'RESULTADO: OK. BD y Redis no son accesibles desde el host; la API responde.' -ForegroundColor Green
    exit 0
} else {
    Write-Host "RESULTADO: $($script:failures) comprobacion(es) fallida(s). Revisa las lineas en rojo." -ForegroundColor Red
    exit 1
}
