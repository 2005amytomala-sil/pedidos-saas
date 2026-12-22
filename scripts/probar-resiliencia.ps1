<#
.SYNOPSIS
  Prueba de resiliencia del perfil endurecido de pedidos-saas (Fase 4).

.DESCRIPTION
  1. Muestra el estado (y la salud) de todos los servicios y exige que esten healthy.
  2. Ejecuta las pruebas elegidas y deja una LINEA DE TIEMPO legible para capturas
     (hora, segundos desde el inicio y solo los CAMBIOS de estado). Antes de cada
     prueba espera a que todo vuelva a estar healthy.

     Caida del proceso (el proceso termina sin que Docker lo ordene):
       salida-worker   SIGTERM al PID 1 desde DENTRO del worker: sale con codigo 0,
                       exactamente como cuando --max-time lo cierra a la hora.
                       Esperado: Docker lo reinicia solo (restart: unless-stopped).
       salida-redis    Igual con redis (apagado ordenado, codigo 0). Ademas vigila
                       api, worker y scheduler y confirma que la api vuelve a
                       servir datos (menu publico: PostgreSQL + cache en Redis).

     Ordenes manuales de Docker:
       kill-worker     docker kill (SIGKILL). Observa si Docker lo reinicia solo;
                       despues "docker start" y mide la recuperacion.
       kill-redis      Igual con redis, vigilando la api.
       kill-db         Igual con PostgreSQL (no se ejecuta por defecto).
       stop-worker     docker stop sobre el worker sano: mide cuanto tarda en
                       pararse, observa si Docker lo reinicia y lo vuelve a arrancar.

     Caida abrupta SIN pasar por la API de Docker (NO se ejecuta por defecto):
       sigkill-host-worker
                       SIGKILL al proceso del worker desde la VM de Docker Desktop,
                       con un contenedor desechable "docker run --rm --pid=host"
                       (sin red, solo la capacidad KILL, imagen redis:7.4-alpine
                       ya descargada). Solo mata si la cola esta vacia y si la
                       linea de comandos de ese PID contiene "queue:work"; si no,
                       aborta. Simula un fallo real (OOM, segfault). No fuerza
                       ningun arranque: si Docker no lo reinicia, lo informa.
                       RIESGO: --pid=host ve todos los procesos de la VM (otros
                       proyectos, el motor de Docker); por eso la comprobacion.

  3. Resume tiempos y codigos de salida (eventos "die" de Docker).

  Resultado observado en Docker Engine 29.10.1 (docs/informe/05-fase4.md):
  unless-stopped reinicia tras la caida del proceso (tambien con SIGKILL desde la
  VM, codigo 137), pero NO tras docker kill ni docker stop (ambos cuentan como
  parada manual). Por eso las pruebas kill-* no
  fallan cuando Docker no reinicia: lo registran y miden la recuperacion tras
  "docker start".

  Compatible con Windows PowerShell 5.1 y PowerShell 7. No lee .env ni muestra
  secretos. Usa siempre "docker compose -f compose.yaml" (proyecto
  pedidos-saas-hardened); nunca toca el stack antiguo ni borra volumenes.
  Codigo de salida: 0 si todo se recupera como se espera, 1 si no.

.PARAMETER Pruebas
  Lista de pruebas. Por defecto: salida-worker, salida-redis, kill-worker,
  kill-redis, stop-worker.

.PARAMETER BaseUrl
  URL de la API. Por defecto http://127.0.0.1:8080.

.PARAMETER Slug
  Restaurante demo para la sonda funcional. Por defecto la-perla.

.PARAMETER TimeoutSeconds
  Maximo de espera por fase de una prueba. Por defecto 180.

.PARAMETER ObserveSeconds
  Segundos que se observa si Docker reinicia solo tras kill/stop. Por defecto 20.

.EXAMPLE
  powershell -NoProfile -ExecutionPolicy Bypass -File scripts\probar-resiliencia.ps1
.EXAMPLE
  .\scripts\probar-resiliencia.ps1 -Pruebas salida-worker,kill-worker
.EXAMPLE
  .\scripts\probar-resiliencia.ps1 -Pruebas sigkill-host-worker
#>
[CmdletBinding()]
param(
    [ValidateSet('salida-worker', 'salida-redis', 'kill-worker', 'kill-redis', 'kill-db', 'stop-worker', 'sigkill-host-worker')]
    [string[]]$Pruebas = @('salida-worker', 'salida-redis', 'kill-worker', 'kill-redis', 'stop-worker'),
    [string]$BaseUrl = 'http://127.0.0.1:8080',
    [string]$Slug = 'la-perla',
    [int]$TimeoutSeconds = 180,
    [int]$ObserveSeconds = 20
)

Set-StrictMode -Version 2
$ErrorActionPreference = 'Stop'
$inv = [Globalization.CultureInfo]::InvariantCulture
$root = Split-Path -Parent $PSScriptRoot
$composeArgs = @('compose', '-f', (Join-Path $root 'compose.yaml'))
$servicios = @('db', 'redis', 'api', 'worker', 'scheduler')
$menuUrl = '{0}/api/public/restaurants/{1}/menu' -f $BaseUrl.TrimEnd('/'), $Slug
$script:t0 = Get-Date
$script:resumen = New-Object System.Collections.ArrayList
$script:fallos = 0

# --- Utilidades ---------------------------------------------------------------
function Invoke-Compose { & docker @composeArgs @args }

function Write-Linea([string]$Msg, [string]$Color = 'Gray') {
    $now = Get-Date
    $el = ($now - $script:t0).TotalSeconds
    Write-Host ([string]::Format($inv, '{0}  +{1,7:0.0}s  {2}', $now.ToString('HH:mm:ss.fff'), $el, $Msg)) -ForegroundColor $Color
}

function Write-Titulo([string]$Msg) {
    Write-Host ''
    Write-Host ('== ' + $Msg) -ForegroundColor Cyan
}

function Get-Segundos([datetime]$Desde) {
    return [math]::Round(((Get-Date) - $Desde).TotalSeconds, 1)
}

function Format-Seg($s) {
    if ($null -eq $s) { return '-' }
    return [string]::Format($inv, '{0:0.0}s', $s)
}

function Get-UnixNow { return [DateTimeOffset]::UtcNow.ToUnixTimeSeconds() }

function Get-Cid([string]$Svc) {
    $id = Invoke-Compose ps -a -q $Svc | Select-Object -First 1
    if (-not $id) { throw "No existe el contenedor del servicio '$Svc'. Levanta el perfil primero." }
    return $id.Trim()
}

function Get-Estado([string]$Cid) {
    $f = '{{.State.Status}}|{{if .State.Health}}{{.State.Health.Status}}{{else}}sin-healthcheck{{end}}|{{.RestartCount}}|{{.HostConfig.RestartPolicy.Name}}|{{.State.StartedAt}}'
    $p = (docker inspect $Cid --format $f).Trim().Split('|')
    return [pscustomobject]@{ Status = $p[0]; Health = $p[1]; Restarts = [int]$p[2]; Policy = $p[3]; Started = $p[4] }
}

function Test-Sano($e) { return ($e.Status -eq 'running' -and $e.Health -eq 'healthy') }

function Get-CodigoHttp([string]$Url) {
    try {
        $r = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec 5
        return [int]$r.StatusCode
    } catch {
        $resp = $null
        try { $resp = $_.Exception.Response } catch { }
        if ($resp) { try { return [int]$resp.StatusCode } catch { } }
        return 0
    }
}

# Eventos die/start/restart/kill/stop de un contenedor entre dos instantes.
function Get-Eventos([string]$Cid, [long]$Desde, [long]$Hasta) {
    # Sin comillas dobles en el formato: PowerShell 5.1 las pierde al llamar a docker.
    $f = '{{.Action}}|{{.Actor.Attributes.exitCode}}|{{.TimeNano}}'
    $out = docker events --since ($Desde - 1) --until ($Hasta + 1) --filter "container=$Cid" --format $f
    $lista = @()
    foreach ($l in @($out)) {
        if (-not $l) { continue }
        $p = $l.Split('|')
        if ($p[0] -notmatch '^(die|start|restart|kill|stop)$') { continue }
        $t = [DateTimeOffset]::FromUnixTimeMilliseconds([long]([long]$p[2] / 1000000)).LocalDateTime
        $lista += [pscustomobject]@{ Accion = $p[0]; Exit = $p[1]; Hora = $t.ToString('HH:mm:ss.fff') }
    }
    return $lista
}

function Show-Eventos([string]$Svc, $Eventos) {
    foreach ($e in $Eventos) {
        $extra = ''
        if ($e.Accion -eq 'die') { $extra = " (codigo de salida $($e.Exit))" }
        Write-Host ('             evento Docker {0}  {1,-8} {2}{3}' -f $e.Hora, $e.Accion, $Svc, $extra) -ForegroundColor DarkGray
    }
}

function Get-ExitDie($Eventos) {
    $die = @($Eventos | Where-Object { $_.Accion -eq 'die' }) | Select-Object -First 1
    if ($die) { return $die.Exit }
    return '?'
}

function Add-Resumen([string]$Prueba, [bool]$Ok, [string]$Reinicio, [string]$Detalle) {
    if (-not $Ok) { $script:fallos++ }
    [void]$script:resumen.Add([pscustomobject]@{
        Prueba = $Prueba; Resultado = $(if ($Ok) { 'OK' } else { 'FALLA' }); 'Docker reinicio solo' = $Reinicio; Detalle = $Detalle })
    $color = $(if ($Ok) { 'Green' } else { 'Red' })
    Write-Linea ("RESULTADO {0}: {1} - reinicio automatico: {2} - {3}" -f $Prueba, $(if ($Ok) { 'OK' } else { 'FALLA' }), $Reinicio, $Detalle) $color
}

function Get-Cids([string[]]$Svcs) {
    $h = [ordered]@{}
    foreach ($s in $Svcs) { $h[$s] = Get-Cid $s }
    return $h
}

function Get-Fotos($Cids) {
    $h = @{}
    foreach ($s in $Cids.Keys) { $h[$s] = Get-Estado $Cids[$s] }
    return $h
}

function Show-Reinicios($Cids, $Antes) {
    foreach ($s in $Cids.Keys) {
        $d = Get-Estado $Cids[$s]
        Write-Host ('             {0,-9} RestartCount antes={1} despues={2}' -f $s, $Antes[$s].Restarts, $d.Restarts) -ForegroundColor DarkGray
    }
}

# Espera a que los 5 servicios esten running + healthy.
function Wait-TodoSano {
    $ini = Get-Date
    while ((Get-Segundos $ini) -lt $TimeoutSeconds) {
        $ok = $true
        foreach ($s in $servicios) { if (-not (Test-Sano (Get-Estado (Get-Cid $s)))) { $ok = $false; break } }
        if ($ok) { return $true }
        Start-Sleep -Seconds 2
    }
    return $false
}

# Observa los servicios hasta que la victima haya vuelto (StartedAt distinto del de
# antes) y este healthy, y todos los observados esten healthy. Con -Http, espera
# ademas a que el menu publico vuelva a responder 200. Con -SoloObservar, mira
# durante $ObserveSeconds si Docker la reinicia por su cuenta y no espera mas.
function Watch-Servicios {
    param([string]$Victima, $Cids, $Antes, [datetime]$Inicio, [switch]$Http, [switch]$SoloObservar)
    $ultimo = @{}
    $r = @{ Running = $null; Healthy = $null; ApiCaida = $null; ApiOk = $null; Completo = $false; Volvio = $false }
    $httpUlt = -1
    $vuelta = 0
    $limite = $(if ($SoloObservar) { $ObserveSeconds } else { $TimeoutSeconds })
    while ((Get-Segundos $Inicio) -lt $limite) {
        $vuelta++
        $todos = $true
        foreach ($svc in $Cids.Keys) {
            $e = Get-Estado $Cids[$svc]
            $txt = '{0,-9} estado={1,-10} salud={2,-10} RestartCount={3}' -f $svc, $e.Status, $e.Health, $e.Restarts
            if (-not $ultimo.ContainsKey($svc) -or $ultimo[$svc] -ne $txt) {
                $color = 'Gray'
                if ($e.Status -ne 'running') { $color = 'Yellow' } elseif ($e.Health -eq 'healthy') { $color = 'Green' }
                Write-Linea $txt $color
                $ultimo[$svc] = $txt
            }
            if (-not (Test-Sano $e)) { $todos = $false }
            if ($svc -eq $Victima -and $e.Started -ne $Antes[$svc].Started) {
                $r.Volvio = $true
                if ($e.Status -eq 'running' -and $null -eq $r.Running) { $r.Running = Get-Segundos $Inicio }
                if ($e.Health -eq 'healthy' -and $null -eq $r.Healthy) { $r.Healthy = Get-Segundos $Inicio }
            }
        }
        # Sonda funcional cada 2 vueltas (~2-3 s), por debajo del limite de 60/min.
        if ($Http -and ($vuelta % 2 -eq 1)) {
            $code = Get-CodigoHttp $menuUrl
            if ($code -ne $httpUlt) {
                $color = $(if ($code -eq 200) { 'Green' } else { 'Yellow' })
                Write-Linea ('api       GET /api/public/restaurants/{0}/menu -> {1}' -f $Slug, $(if ($code) { $code } else { 'sin respuesta' })) $color
                $httpUlt = $code
            }
            if ($code -ne 200 -and $null -eq $r.ApiCaida) { $r.ApiCaida = Get-Segundos $Inicio }
            if ($code -eq 200 -and $null -ne $r.Healthy -and $null -eq $r.ApiOk) { $r.ApiOk = Get-Segundos $Inicio }
        }
        if (-not $SoloObservar -and $null -ne $r.Healthy -and $todos -and (-not $Http -or $null -ne $r.ApiOk)) { $r.Completo = $true; break }
        Start-Sleep -Milliseconds 1000
    }
    return $r
}

function Test-Precondicion([string]$Nombre) {
    if (Wait-TodoSano) { return $true }
    Add-Resumen $Nombre $false '-' "no se ejecuto: algun servicio no estaba healthy tras ${TimeoutSeconds}s"
    return $false
}

# --- Pruebas -------------------------------------------------------------------
# Caida del proceso: SIGTERM al PID 1 desde dentro del contenedor.
function Test-Salida([string]$Victima, [string[]]$Observar, [switch]$Http) {
    $nombre = "salida-$Victima"
    Write-Titulo "Prueba ${nombre}: el proceso principal de $Victima termina solo (SIGTERM desde dentro, codigo 0)"
    if (-not (Test-Precondicion $nombre)) { return }
    $cids = Get-Cids (@($Victima) + $Observar)
    $antes = Get-Fotos $cids
    $u0 = Get-UnixNow
    $ini = Get-Date
    Write-Linea "docker compose exec $Victima kill -TERM 1   (la orden sale del propio contenedor, no de Docker)" 'Magenta'
    try { Invoke-Compose exec -T $Victima kill -TERM 1 } catch { Write-Linea "exec fallo: $($_.Exception.Message)" 'Red' }
    $r = Watch-Servicios -Victima $Victima -Cids $cids -Antes $antes -Inicio $ini -Http:$Http
    $ev = Get-Eventos $cids[$Victima] $u0 (Get-UnixNow)
    Show-Eventos $Victima $ev
    Show-Reinicios $cids $antes
    $exit = Get-ExitDie $ev
    $det = "salida $exit; running en $(Format-Seg $r.Running), healthy en $(Format-Seg $r.Healthy)"
    if ($Http) { $det += ", menu 200 en $(Format-Seg $r.ApiOk)" }
    $ok = $r.Completo -and $r.Volvio
    Add-Resumen $nombre $ok $(if ($r.Volvio) { 'SI' } else { 'NO' }) $(if ($ok) { $det } else { "no se recupero en ${TimeoutSeconds}s ($det)" })
}

# Orden manual de Docker: kill o stop. Observa si Docker reinicia solo; luego start.
function Test-Manual([string]$Victima, [string]$Orden, [string[]]$Observar, [switch]$Http) {
    $nombre = "$Orden-$Victima"
    $desc = $(if ($Orden -eq 'kill') { 'docker kill (SIGKILL inmediato)' } else { 'docker stop (SIGTERM; SIGKILL si no sale en stop_grace_period)' })
    Write-Titulo "Prueba ${nombre}: $desc"
    if (-not (Test-Precondicion $nombre)) { return }
    $cids = Get-Cids (@($Victima) + $Observar)
    $antes = Get-Fotos $cids
    $u0 = Get-UnixNow
    $ini = Get-Date
    Write-Linea "docker $Orden $Victima   (politica de reinicio: $($antes[$Victima].Policy))" 'Magenta'
    docker $Orden $cids[$Victima] | Out-Null
    $tOrden = Get-Segundos $ini
    Write-Linea "docker $Orden termino en $(Format-Seg $tOrden)" 'Gray'

    # Fase 1: ver si Docker lo reinicia por su cuenta.
    $obs = Watch-Servicios -Victima $Victima -Cids $cids -Antes $antes -Inicio (Get-Date) -Http:$Http -SoloObservar
    $ev = Get-Eventos $cids[$Victima] $u0 (Get-UnixNow)
    Show-Eventos $Victima $ev
    $exit = Get-ExitDie $ev
    $solo = $(if ($obs.Volvio) { 'SI' } else { 'NO' })
    Write-Linea ("tras {0}s: Docker {1} reinicio {2} por su cuenta" -f $ObserveSeconds, $(if ($obs.Volvio) { 'SI' } else { 'NO' }), $Victima) $(if ($obs.Volvio) { 'Green' } else { 'Yellow' })

    # Fase 2: si no volvio, arrancarlo a mano y medir la recuperacion.
    $r = $obs
    if (-not $obs.Volvio) {
        $antes2 = Get-Fotos $cids
        $ini2 = Get-Date
        Write-Linea "docker start $Victima   (recuperacion manual)" 'Magenta'
        docker start $cids[$Victima] | Out-Null
        $r = Watch-Servicios -Victima $Victima -Cids $cids -Antes $antes2 -Inicio $ini2 -Http:$Http
    }
    Show-Reinicios $cids $antes
    $det = "docker $Orden tardo $(Format-Seg $tOrden), salida $exit; tras docker start: healthy en $(Format-Seg $r.Healthy)"
    if ($Http) { $det += ", menu 200 en $(Format-Seg $r.ApiOk)" }
    Add-Resumen $nombre ($r.Completo) $solo $(if ($r.Completo) { $det } else { "no se recupero ($det)" })
}

# Caida abrupta sin la API de Docker: SIGKILL al PID del worker desde la VM.
function Test-SigkillHost {
    $nombre = 'sigkill-host-worker'
    Write-Titulo "Prueba ${nombre}: SIGKILL al proceso del worker desde la VM (docker run --pid=host), sin docker kill"
    if (-not (Test-Precondicion $nombre)) { return }

    # Cola vacia: en la BD de colas (0) no debe haber ninguna clave *queues:*
    # (Redis borra las listas y conjuntos vacios). En una asignacion VAR=$X el
    # shell no parte palabras, asi que no hacen falta comillas dobles (que
    # PowerShell 5.1 perderia). La clave nunca se imprime.
    $claves = @(Invoke-Compose exec -T redis sh -c 'REDISCLI_AUTH=$REDIS_PASSWORD redis-cli --no-auth-warning -n 0 --scan --pattern ''*queues:*''' | Where-Object { $_ })
    if ($claves.Count -gt 0) {
        Add-Resumen $nombre $false '-' "no se ejecuto: la cola no esta vacia ($($claves.Count) clave(s) de cola en Redis)"
        return
    }
    Write-Linea 'cola de Redis vacia: ninguna clave *queues:* en la base 0' 'Gray'

    $cids = Get-Cids @('worker')
    $antes = Get-Fotos $cids
    $wpid = (docker inspect $cids.worker --format '{{.State.Pid}}').Trim()
    if ($wpid -notmatch '^[1-9][0-9]*$') { Add-Resumen $nombre $false '-' "PID no valido: '$wpid'"; return }
    $u0 = Get-UnixNow
    $ini = Get-Date
    Write-Linea "worker PID en la VM = $wpid; RestartCount antes = $($antes.worker.Restarts)" 'Gray'
    Write-Linea "docker run --rm --pid=host --network none --cap-drop ALL --cap-add KILL ... kill -KILL $wpid" 'Magenta'
    $sh = 'c=$(tr ''\0'' '' '' < /proc/$P/cmdline); echo PID $P: $c; case $c in *queue:work*) kill -KILL $P && echo SIGKILL enviado;; *) echo ABORTADO: no es el worker; exit 1;; esac'
    $out = @(docker run --rm --pid=host --network none --cap-drop ALL --cap-add KILL --entrypoint sh -e "P=$wpid" redis:7.4-alpine -c $sh)
    $code = $LASTEXITCODE
    foreach ($l in $out) { Write-Linea "  contenedor efimero: $l" 'Gray' }
    if ($code -ne 0 -or -not ($out -contains 'SIGKILL enviado')) {
        Add-Resumen $nombre $false '-' "no se envio la senal (exit=$code); no se toco nada"
        return
    }

    # Sin forzar nada: solo se espera a ver si Docker lo reinicia.
    $r = Watch-Servicios -Victima 'worker' -Cids $cids -Antes $antes -Inicio $ini
    $ev = Get-Eventos $cids.worker $u0 (Get-UnixNow)
    Show-Eventos 'worker' $ev
    Show-Reinicios $cids $antes
    $exit = Get-ExitDie $ev
    $det = "salida $exit; running en $(Format-Seg $r.Running), healthy en $(Format-Seg $r.Healthy)"
    if (-not $r.Volvio) {
        Write-Linea 'Docker NO lo reinicio. No se fuerza nada: para recuperarlo, docker compose -f compose.yaml start worker' 'Yellow'
    }
    Add-Resumen $nombre ($r.Completo -and $r.Volvio) $(if ($r.Volvio) { 'SI' } else { 'NO' }) $det
}

function Show-Estado([string]$Titulo) {
    Write-Titulo $Titulo
    Invoke-Compose ps -a --format 'table {{.Service}}\t{{.Status}}' | ForEach-Object { Write-Host "  $_" }
    $todos = $true
    foreach ($s in $servicios) {
        $e = Get-Estado (Get-Cid $s)
        $color = $(if (Test-Sano $e) { 'Green' } else { 'Red' })
        if ($color -eq 'Red') { $todos = $false }
        Write-Linea ('{0,-9} estado={1,-10} salud={2,-10} RestartCount={3,-3} restart={4}' -f $s, $e.Status, $e.Health, $e.Restarts, $e.Policy) $color
    }
    return $todos
}

# --- Programa principal ----------------------------------------------------------
Write-Host "Prueba de resiliencia - pedidos-saas-hardened - $((Get-Date).ToString('yyyy-MM-dd HH:mm:ss'))" -ForegroundColor Cyan
Write-Host "Pruebas: $($Pruebas -join ', ')   Timeout: ${TimeoutSeconds}s   Observacion tras kill/stop: ${ObserveSeconds}s"

if (-not (Show-Estado 'Estado inicial (todos deben estar running + healthy)')) {
    Write-Host 'Hay servicios que no estan healthy. Espera a que arranquen o revisa "docker compose ps".' -ForegroundColor Red
    exit 1
}

$dep = @('api', 'worker', 'scheduler')
foreach ($p in $Pruebas) {
    switch ($p) {
        'salida-worker' { Test-Salida -Victima 'worker' -Observar @() }
        'salida-redis'  { Test-Salida -Victima 'redis' -Observar $dep -Http }
        'kill-worker'   { Test-Manual -Victima 'worker' -Orden 'kill' -Observar @() }
        'kill-redis'    { Test-Manual -Victima 'redis' -Orden 'kill' -Observar $dep -Http }
        'kill-db'       { Test-Manual -Victima 'db' -Orden 'kill' -Observar $dep -Http }
        'stop-worker'   { Test-Manual -Victima 'worker' -Orden 'stop' -Observar @() }
        'sigkill-host-worker' { Test-SigkillHost }
    }
}

if (-not (Wait-TodoSano)) { $script:fallos++ }
$null = Show-Estado 'Estado final'

Write-Titulo 'Resumen'
$script:resumen | Format-Table -AutoSize -Wrap | Out-String -Width 220 | Write-Host
if ($script:fallos -eq 0) {
    Write-Host 'RESULTADO: OK. Todos los servicios se recuperaron como se esperaba.' -ForegroundColor Green
    exit 0
}
Write-Host "RESULTADO: $($script:fallos) comprobacion(es) fallida(s)." -ForegroundColor Red
exit 1
