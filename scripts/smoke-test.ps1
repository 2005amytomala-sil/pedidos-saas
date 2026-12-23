<#
.SYNOPSIS
  Prueba de extremo a extremo de pedidos-saas (perfil endurecido).

.DESCRIPTION
  1. GET  /up                          (salud)
  2. POST /api/auth/login              (JWT con un usuario demo)
  3. GET  /api/auth/me                 (el token funciona)
  4. POST /api/pedidos                 (con Idempotency-Key)
  5. PUT  /api/pedidos/{id}/estado     (recibido -> confirmado)
  6. GET  /api/pedidos/{id}/comprobante (HTML que genera el worker por Redis)

  Compatible con Windows PowerShell 5.1 y PowerShell 7. No imprime el token.
  Devuelve codigo de salida 0 si todo pasa y 1 si algo falla.

  Requisitos: perfil levantado (docker compose up -d) con datos demo
  (SEED_DEMO=true en .env la primera vez).

.PARAMETER BaseUrl
  URL de la API. Por defecto http://127.0.0.1:8080 (APP_PORT de .env).

.PARAMETER Email
  Usuario demo. Por defecto admin@la-perla.test (ver README).

.PARAMETER Password
  Contrasena del usuario. Si no se indica, se usa la variable de entorno
  SMOKE_PASSWORD y, si tampoco existe, la contrasena de los usuarios DEMO
  documentada en el README (dato de prueba publico, no un secreto real).

.EXAMPLE
  powershell -ExecutionPolicy Bypass -File scripts\smoke-test.ps1
.EXAMPLE
  .\scripts\smoke-test.ps1 -BaseUrl http://127.0.0.1:8081 -Email empleado@don-mario.test
#>
[CmdletBinding()]
param(
    [string]$BaseUrl = 'http://127.0.0.1:8080',
    [string]$Email = 'admin@la-perla.test',
    [string]$Password,
    [int]$ReceiptTimeoutSeconds = 30
)

$ErrorActionPreference = 'Stop'
$BaseUrl = $BaseUrl.TrimEnd('/')

if (-not $Password) {
    if ($env:SMOKE_PASSWORD) { $Password = $env:SMOKE_PASSWORD }
    else { $Password = 'password' }   # usuarios DEMO del seeder (README)
}

$script:failures = 0

function Write-Result([string]$Name, [bool]$Ok, [string]$Detail) {
    if ($Ok) { $tag = '[OK]   '; $color = 'Green' } else { $tag = '[FALLA]'; $color = 'Red'; $script:failures++ }
    Write-Host ('{0} {1,-42} {2}' -f $tag, $Name, $Detail) -ForegroundColor $color
}

# Ejecuta una peticion y devuelve @{ Status; Body; Headers } sin lanzar
# excepcion por codigos 4xx/5xx (en PowerShell 5.1 Invoke-WebRequest lanza).
function Invoke-Api {
    param(
        [string]$Method = 'GET',
        [string]$Path,
        [hashtable]$Headers = @{},
        $Body = $null
    )
    $params = @{
        Uri             = "$BaseUrl$Path"
        Method          = $Method
        Headers         = $Headers
        UseBasicParsing = $true
        TimeoutSec      = 30
    }
    if ($null -ne $Body) {
        $params['ContentType'] = 'application/json; charset=utf-8'
        $params['Body'] = [System.Text.Encoding]::UTF8.GetBytes(($Body | ConvertTo-Json -Depth 6))
    }
    try {
        $r = Invoke-WebRequest @params
        return @{ Status = [int]$r.StatusCode; Body = $r.Content; Headers = $r.Headers }
    } catch [System.Net.WebException] {
        $resp = $_.Exception.Response
        if ($null -eq $resp) { return @{ Status = 0; Body = $_.Exception.Message; Headers = @{} } }
        $reader = New-Object System.IO.StreamReader($resp.GetResponseStream())
        return @{ Status = [int]$resp.StatusCode; Body = $reader.ReadToEnd(); Headers = $resp.Headers }
    } catch {
        # PowerShell 7 usa HttpResponseException
        $resp = $_.Exception.Response
        if ($null -eq $resp) { return @{ Status = 0; Body = $_.Exception.Message; Headers = @{} } }
        return @{ Status = [int]$resp.StatusCode; Body = $_.ErrorDetails.Message; Headers = @{} }
    }
}

function ConvertFrom-JsonSafe([string]$Text) {
    try { return $Text | ConvertFrom-Json } catch { return $null }
}

Write-Host "pedidos-saas smoke test -> $BaseUrl" -ForegroundColor Cyan

# 1. Salud ------------------------------------------------------------------
$r = Invoke-Api -Path '/up'
Write-Result 'GET /up' ($r.Status -eq 200) "HTTP $($r.Status)"
if ($r.Status -ne 200) { Write-Host 'La API no responde; se detiene la prueba.' -ForegroundColor Red; exit 1 }

# 2. Login JWT --------------------------------------------------------------
$r = Invoke-Api -Method POST -Path '/api/auth/login' -Headers @{ Accept = 'application/json' } `
                -Body @{ email = $Email; password = $Password }
$login = ConvertFrom-JsonSafe $r.Body
$token = $null
if ($login) { $token = $login.access_token }
Write-Result 'POST /api/auth/login' (($r.Status -eq 200) -and $token) `
    ("HTTP $($r.Status) usuario=$Email token_length=" + $(if ($token) { $token.Length } else { 0 }))
if (-not $token) { Write-Host 'Sin token no se puede seguir (hay datos demo? SEED_DEMO=true).' -ForegroundColor Red; exit 1 }

$auth = @{ Authorization = "Bearer $token"; Accept = 'application/json' }

# 3. /me --------------------------------------------------------------------
$r = Invoke-Api -Path '/api/auth/me' -Headers $auth
$me = ConvertFrom-JsonSafe $r.Body
$meDetail = "HTTP $($r.Status)"
if ($me) { $meDetail += " rol=$($me.role) tenant=$($me.restaurant.slug)" }
Write-Result 'GET /api/auth/me' ($r.Status -eq 200) $meDetail

# 4. Crear pedido -----------------------------------------------------------
$r = Invoke-Api -Path '/api/products?per_page=100' -Headers $auth
$products = ConvertFrom-JsonSafe $r.Body
$product = $null
if ($products) { $product = $products.data | Where-Object { ($null -eq $_.stock) -or ($_.stock -ge 1) } | Select-Object -First 1 }
if (-not $product) { Write-Result 'Producto disponible' $false "HTTP $($r.Status), sin productos con stock"; exit 1 }

$orderHeaders = $auth.Clone()
$orderHeaders['Idempotency-Key'] = 'smoke-' + [guid]::NewGuid().ToString()
$r = Invoke-Api -Method POST -Path '/api/pedidos' -Headers $orderHeaders -Body @{
    customer_name  = 'Smoke Test'
    customer_phone = '+593990000099'
    payment_method = 'efectivo'
    items          = @(@{ product_id = $product.id; quantity = 1 })
}
$order = $null
$created = ConvertFrom-JsonSafe $r.Body
if ($created) { $order = $created.data }
Write-Result 'POST /api/pedidos' (($r.Status -eq 201) -and $order) `
    ("HTTP $($r.Status) " + $(if ($order) { "id=$($order.id) numero=$($order.order_number) estado=$($order.status)" } else { '' }))
if (-not $order) { exit 1 }

# 5. Cambiar estado ---------------------------------------------------------
# La ruta en espanol recibe el campo "estado" (la inglesa PATCH /api/orders/{id}/status
# recibe "status"); la respuesta devuelve siempre data.status.
$r = Invoke-Api -Method PUT -Path "/api/pedidos/$($order.id)/estado" -Headers $auth -Body @{ estado = 'confirmado' }
$updated = ConvertFrom-JsonSafe $r.Body
$newStatus = $null
if ($updated) { $newStatus = $updated.data.status }
Write-Result "PUT /api/pedidos/$($order.id)/estado" (($r.Status -eq 200) -and ($newStatus -eq 'confirmado')) "HTTP $($r.Status) estado=$newStatus"

# 6. Comprobante (lo escribe el worker; se espera hasta ReceiptTimeoutSeconds) ---
$deadline = (Get-Date).AddSeconds($ReceiptTimeoutSeconds)
do {
    $r = Invoke-Api -Path "/api/pedidos/$($order.id)/comprobante" -Headers @{ Authorization = "Bearer $token" }
    if ($r.Status -eq 200) { break }
    Start-Sleep -Seconds 2
} while ((Get-Date) -lt $deadline)
$hasNumber = ($r.Status -eq 200) -and $order.order_number -and $r.Body.Contains([string]$order.order_number)
Write-Result "GET /api/pedidos/$($order.id)/comprobante" $hasNumber `
    ("HTTP $($r.Status)" + $(if ($r.Status -eq 200) { " bytes=$($r.Body.Length) contiene numero=$hasNumber" } else { " (worker/Redis no lo genero en $ReceiptTimeoutSeconds s)" }))

# Resumen -------------------------------------------------------------------
$token = $null; $Password = $null
Write-Host ''
if ($script:failures -eq 0) {
    Write-Host "Resultado: TODO OK (pedido $($order.id))" -ForegroundColor Green
    exit 0
} else {
    Write-Host "Resultado: $script:failures prueba(s) fallaron" -ForegroundColor Red
    exit 1
}
