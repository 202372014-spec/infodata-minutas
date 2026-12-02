#requires -Version 7.2
<#
.SYNOPSIS
Lee las facturas elegibles de la empresa 01 de Aspel SAE.
.DESCRIPTION
Requiere un usuario de Firebird con permisos de solo lectura. Sin -Publicar,
solo muestra conteos. Con -Publicar, envía el catálogo normalizado al servicio
privado de minutas, mediante su endpoint autenticado de integración.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)]
    [string] $IsqlPath,

    [Parameter(Mandatory)]
    [ValidatePattern('^[A-Za-z0-9][A-Za-z0-9.-]{0,252}$')]
    [string] $Servidor,

    [ValidateRange(1, 65535)]
    [int] $Puerto = 3050,

    [Parameter(Mandatory)]
    [ValidatePattern('^[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}$')]
    [string] $AliasBase,

    [Parameter(Mandatory)]
    [PSCredential] $CredencialFirebird,

    [switch] $Publicar,

    [SecureString] $TokenIntegracion
)

$ErrorActionPreference = 'Stop'
$isql = Get-Item -LiteralPath $IsqlPath
if ($isql.PSIsContainer -or $isql.Name -ine 'isql.exe') {
    throw 'Selecciona el ejecutable isql.exe que corresponde al servidor Firebird.'
}
if ($Publicar -and (-not $TokenIntegracion -or $TokenIntegracion.Length -lt 32)) {
    throw 'Para publicar se requiere el token de integración de Render.'
}

function Leer-FacturasSae {
    $processSettings = [Diagnostics.ProcessStartInfo]::new($isql.FullName)
    $processSettings.UseShellExecute = $false
    $processSettings.CreateNoWindow = $true
    $processSettings.RedirectStandardOutput = $true
    $processSettings.RedirectStandardError = $true
    $processSettings.StandardOutputEncoding = [Text.UTF8Encoding]::new($false, $true)
    $processSettings.Environment['ISC_USER'] = $CredencialFirebird.UserName
    $processSettings.Environment['ISC_PASSWORD'] = $CredencialFirebird.GetNetworkCredential().Password
    $query = Join-Path $PSScriptRoot 'consulta-infodata.sql'
    $database = "${Servidor}/${Puerto}:${AliasBase}"
    foreach ($argument in @('-q', '-b', '-ch', 'UTF8', '-i', $query, $database)) {
        $processSettings.ArgumentList.Add($argument)
    }

    $process = [Diagnostics.Process]::new()
    try {
        $process.StartInfo = $processSettings
        [void] $process.Start()
        $processSettings.Environment.Remove('ISC_PASSWORD') | Out-Null
        $stdout = $process.StandardOutput.ReadToEndAsync()
        $stderr = $process.StandardError.ReadToEndAsync()
        if (-not $process.WaitForExit(45000)) {
            $process.Kill()
            throw 'Firebird no respondió a tiempo.'
        }
        if ($process.ExitCode -ne 0) {
            $detail = $stderr.GetAwaiter().GetResult()
            if ($detail -match 'unsupported on-disk structure|wrong ODS version') {
                throw 'El formato de la base de SAE es incompatible con el motor Firebird configurado.'
            }
            if ($detail -match 'user name and password are not defined|authentication error') {
                throw 'Firebird rechazó la cuenta de solo lectura.'
            }
            throw 'Falló la lectura de SAE. Revisa el servidor, el alias y los permisos de la cuenta.'
        }
        $stdout.GetAwaiter().GetResult()
    } finally {
        $process.Dispose()
    }
}

function Resolver-CorreoSae([string[]] $Direcciones) {
    foreach ($value in $Direcciones) {
        if ($value.Length -gt 180 -or $value -notmatch '^[^\s@,;<>]+@[^\s@,;<>]+\.[^\s@,;<>]+$') {
            continue
        }
        $address = $null
        if ([Net.Mail.MailAddress]::TryCreate($value, [ref] $address) -and $address.Address -ceq $value) {
            return $value
        }
    }
    return $null
}

$lines = (Leer-FacturasSae) -split '\r?\n'
$schema = @($lines | Where-Object { $_.TrimEnd() -eq 'MINUTAS_SCHEMA_OK:1' })
if ($schema.Count -ne 1) {
    throw 'La conexión no coincide con los campos configurados para SERVICIOS_INFODATA.'
}

$marker = 'MINUTA_EXPORT:'
$headers = @('source_folio', 'source_date', 'client_code', 'client_name', 'policy_number',
    'policy_date', 'contracted_hours', 'available_hours', 'adviser', 'reporter',
    'recipient', 'invoice_email', 'client_email', 'issue', 'work', 'pending', 'sae_status')
$rows = $lines |
    Where-Object { $_.StartsWith($marker, [StringComparison]::Ordinal) } |
    ForEach-Object { $_.Substring($marker.Length).TrimEnd() } |
    ConvertFrom-Csv -Header $headers

$records = [Collections.Generic.List[object]]::new()
$ids = [Collections.Generic.HashSet[string]]::new([StringComparer]::OrdinalIgnoreCase)
$policies = [Collections.Generic.HashSet[string]]::new([StringComparer]::OrdinalIgnoreCase)
$missingEmail = 0
foreach ($row in $rows) {
    if ($row.sae_status -ne 'O' -or -not $row.source_folio) {
        throw 'La consulta devolvió un registro incompleto.'
    }
    if (-not $row.client_name -or $row.client_name.Length -gt 180 -or
        -not $row.adviser -or $row.adviser.Length -gt 150 -or
        $row.reporter.Length -gt 150 -or $row.recipient.Length -gt 150) {
        continue
    }
    $email = Resolver-CorreoSae @($row.invoice_email, $row.client_email)
    if (-not $email) { $missingEmail++ }
    $sourceKey = [Text.Encoding]::UTF8.GetBytes("SAE01|F|$($row.source_folio)")
    $hash = [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData($sourceKey)).ToLowerInvariant()
    $id = "SAE01-F-$($hash.Substring(0, 48))"
    if (-not $ids.Add($id)) { throw 'La consulta devolvió un folio repetido.' }
    [void] $policies.Add("$($row.client_code)|$($row.policy_number)|$($row.policy_date)")

    $records.Add([ordered]@{
        source_service = $id
        source_folio = $row.source_folio
        source_date = if ($row.source_date) { $row.source_date } else { $null }
        client_code = $row.client_code
        client_name = $row.client_name
        policy_number = $row.policy_number
        policy_date = if ($row.policy_date) { $row.policy_date } else { $null }
        contracted_hours = [decimal]::Parse($row.contracted_hours, [Globalization.CultureInfo]::InvariantCulture)
        available_hours = [decimal]::Parse($row.available_hours, [Globalization.CultureInfo]::InvariantCulture)
        adviser = $row.adviser
        reporter = $row.reporter
        recipient = $row.recipient
        recipient_email = $email
        issue = $row.issue
        work = $row.work
        pending = if ($row.pending) { $row.pending } else { $null }
        service_status = 'Original en SAE'
    })
}

if ($Publicar -and $records.Count -gt 0) {
    $json = ConvertTo-Json -InputObject $records.ToArray() -Depth 3 -Compress
    if ([Text.Encoding]::UTF8.GetByteCount($json) -gt 2097152) {
        throw 'El catálogo excede los 2 MiB admitidos por el servidor.'
    }

    $handler = [Net.Http.HttpClientHandler]::new()
    $handler.AllowAutoRedirect = $false
    $client = [Net.Http.HttpClient]::new($handler)
    $form = [Net.Http.MultipartFormDataContent]::new()
    try {
        $client.Timeout = [TimeSpan]::FromSeconds(35)
        $secret = [Net.NetworkCredential]::new('', $TokenIntegracion).Password
        $client.DefaultRequestHeaders.Authorization = [Net.Http.Headers.AuthenticationHeaderValue]::new('Bearer', $secret)
        $client.DefaultRequestHeaders.Accept.ParseAdd('application/json')
        $form.Add([Net.Http.StringContent]::new($json, [Text.Encoding]::UTF8, 'application/json'), 'file', 'sae.json')
        $endpoint = 'https://infodata-minutas-final.onrender.com/api/integracion/sae'
        $response = $client.PostAsync($endpoint, $form).GetAwaiter().GetResult()
        try {
            if (-not $response.IsSuccessStatusCode) {
                throw "Render rechazó la sincronización (HTTP $([int] $response.StatusCode))."
            }
            $result = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult() | ConvertFrom-Json
            if ($result.data.services -ne $records.Count -or $result.data.policies -ne $policies.Count) {
                throw 'El servidor no confirmó todos los registros del catálogo.'
            }
        } finally {
            $response.Dispose()
        }
    } finally {
        $form.Dispose()
        $client.Dispose()
    }
}

[pscustomobject]@{
    Facturas = $records.Count
    Polizas = $policies.Count
    CorreosPorConfirmar = $missingEmail
    Publicado = [bool] ($Publicar -and $records.Count -gt 0)
}
