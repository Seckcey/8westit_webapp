<#
  Bounded HTTPS-only downloader used by Milepost build scripts.

  HttpWebRequest automatic redirects stay disabled. Each Location header is resolved and validated
  before the next request, so no hop can downgrade to HTTP or introduce URL userinfo. The final
  RustDesk hash and Authenticode checks remain the build scripts' mandatory execution/bundling gate.
  Windows PowerShell 5.1 compatible.
#>
Set-StrictMode -Version Latest

function Assert-MilepostHttpsDownloadUri {
    param([Parameter(Mandatory)][string]$Url)

    if ([string]::IsNullOrWhiteSpace($Url)) { throw 'Download URL is empty.' }
    $uri = $null
    if (-not [Uri]::TryCreate($Url, [UriKind]::Absolute, [ref]$uri)) {
        throw 'Download URL is not absolute.'
    }
    if ($uri.Scheme -cne 'https') { throw 'Download URL must use HTTPS.' }
    if (-not [string]::IsNullOrEmpty($uri.UserInfo)) { throw 'Download URL must not contain userinfo.' }
    if (-not [string]::IsNullOrEmpty($uri.Fragment)) { throw 'Download URL must not contain a fragment.' }
    if ([string]::IsNullOrWhiteSpace($uri.Host)) { throw 'Download URL must contain a host.' }
    return $uri
}

function Resolve-MilepostHttpsRedirectUri {
    param(
        [Parameter(Mandatory)][Uri]$CurrentUri,
        [Parameter(Mandatory)][string]$Location
    )

    if ([string]::IsNullOrWhiteSpace($Location)) { throw 'HTTPS redirect did not include a Location header.' }
    $next = $null
    try {
        $next = New-Object Uri($CurrentUri, $Location)
    } catch {
        throw 'HTTPS redirect Location is invalid.'
    }
    return Assert-MilepostHttpsDownloadUri -Url $next.AbsoluteUri
}

function New-MilepostHttpsWebRequest {
    param(
        [Parameter(Mandatory)][Uri]$Uri,
        [Parameter(Mandatory)][int]$TimeoutMilliseconds
    )

    $request = [System.Net.HttpWebRequest][System.Net.WebRequest]::Create($Uri)
    $request.Method = 'GET'
    $request.AllowAutoRedirect = $false
    $request.Timeout = $TimeoutMilliseconds
    $request.ReadWriteTimeout = $TimeoutMilliseconds
    $request.UserAgent = 'Milepost-Build-Downloader/1.0'
    $request.Accept = 'application/octet-stream, */*'
    $request.AutomaticDecompression = [System.Net.DecompressionMethods]::GZip -bor
        [System.Net.DecompressionMethods]::Deflate
    return $request
}

function Close-MilepostHttpResponse {
    param([AllowNull()]$Response)

    if ($null -eq $Response) { return }
    if ($Response -is [IDisposable]) {
        $Response.Dispose()
    } elseif ($Response.PSObject.Methods.Name -contains 'Close') {
        $Response.Close()
    }
}

function Invoke-MilepostHttpsDownload {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory)][string]$Url,
        [Parameter(Mandatory)][string]$OutFile,
        [ValidateRange(0, 10)][int]$MaximumRedirects = 5,
        [ValidateRange(1, 1800)][int]$TimeoutSec = 600,
        [ValidateRange(1, 1073741824)][long]$MaximumBytes = 134217728
    )

    $currentUri = Assert-MilepostHttpsDownloadUri -Url $Url
    $destination = [IO.Path]::GetFullPath($OutFile)
    $destinationDirectory = [IO.Path]::GetDirectoryName($destination)
    if ([string]::IsNullOrWhiteSpace($destinationDirectory) -or
        -not [IO.Directory]::Exists($destinationDirectory)) {
        throw 'Download destination directory does not exist.'
    }
    if (Test-Path -LiteralPath $destination) {
        throw 'Download destination already exists.'
    }

    $redirectCount = 0
    $createdOutput = $false
    $timeoutMilliseconds = [int]($TimeoutSec * 1000)
    $stopwatch = [Diagnostics.Stopwatch]::StartNew()
    try {
        while ($true) {
            $response = $null
            try {
                $remainingMilliseconds = $timeoutMilliseconds - [int]$stopwatch.ElapsedMilliseconds
                if ($remainingMilliseconds -le 0) { throw 'HTTPS download exceeded the total timeout.' }
                $request = New-MilepostHttpsWebRequest -Uri $currentUri `
                    -TimeoutMilliseconds $remainingMilliseconds
                try {
                    $response = $request.GetResponse()
                } catch {
                    if ($_.Exception -is [Net.WebException] -and $null -ne $_.Exception.Response) {
                        Close-MilepostHttpResponse -Response $_.Exception.Response
                    }
                    throw ('HTTPS download request failed (' + $_.Exception.GetType().Name + ').')
                }

                $statusCode = [int]$response.StatusCode
                if (@(301, 302, 303, 307, 308) -contains $statusCode) {
                    if ($redirectCount -ge $MaximumRedirects) {
                        throw 'HTTPS download exceeded the redirect limit.'
                    }
                    $currentUri = Resolve-MilepostHttpsRedirectUri -CurrentUri $currentUri `
                        -Location ([string]$response.Headers['Location'])
                    $redirectCount++
                    continue
                }
                if ($statusCode -ne 200) {
                    throw ('HTTPS download returned unexpected HTTP status ' + $statusCode + '.')
                }
                if ([int64]$response.ContentLength -gt $MaximumBytes) {
                    throw 'HTTPS download exceeds the maximum allowed size.'
                }

                $inputStream = $null
                $outputStream = $null
                try {
                    $inputStream = $response.GetResponseStream()
                    if ($null -eq $inputStream) { throw 'HTTPS download response did not contain a body.' }
                    $outputStream = New-Object IO.FileStream(
                        $destination,
                        [IO.FileMode]::CreateNew,
                        [IO.FileAccess]::Write,
                        [IO.FileShare]::None
                    )
                    $createdOutput = $true
                    $buffer = New-Object byte[] 81920
                    [int64]$bytesWritten = 0
                    while ($true) {
                        if ($stopwatch.ElapsedMilliseconds -ge $timeoutMilliseconds) {
                            throw 'HTTPS download exceeded the total timeout.'
                        }
                        $read = $inputStream.Read($buffer, 0, $buffer.Length)
                        if ($read -le 0) { break }
                        if ($stopwatch.ElapsedMilliseconds -ge $timeoutMilliseconds) {
                            throw 'HTTPS download exceeded the total timeout.'
                        }
                        $bytesWritten += $read
                        if ($bytesWritten -gt $MaximumBytes) {
                            throw 'HTTPS download exceeds the maximum allowed size.'
                        }
                        $outputStream.Write($buffer, 0, $read)
                    }
                    $outputStream.Flush($true)
                } finally {
                    if ($null -ne $outputStream) { $outputStream.Dispose() }
                    if ($null -ne $inputStream) { $inputStream.Dispose() }
                }

                return [pscustomobject]@{
                    Bytes = $bytesWritten
                    Redirects = $redirectCount
                }
            } finally {
                Close-MilepostHttpResponse -Response $response
            }
        }
    } catch {
        if ($createdOutput -and (Test-Path -LiteralPath $destination)) {
            Remove-Item -LiteralPath $destination -Force -ErrorAction SilentlyContinue
        }
        throw
    }
}
