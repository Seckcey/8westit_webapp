<#
  Pure/mocked tests for the build-time RustDesk HTTPS downloader. No network request is sent.

    Invoke-Pester -Path agent/Invoke-MilepostHttpsDownload.Tests.ps1
#>
BeforeAll {
    $script:Downloader = (Resolve-Path "$PSScriptRoot/Invoke-MilepostHttpsDownload.ps1").Path
    . $script:Downloader

    function New-TestHttpResponse {
        param(
            [int]$StatusCode,
            [string]$Location = '',
            [byte[]]$Body = @()
        )
        $response = [pscustomobject]@{
            StatusCode = $StatusCode
            Headers = @{ Location = $Location }
            ContentLength = [int64]$Body.Length
            Stream = New-Object IO.MemoryStream(, $Body)
            Closed = $false
        }
        $response | Add-Member -MemberType ScriptMethod -Name GetResponseStream -Value { return $this.Stream }
        $response | Add-Member -MemberType ScriptMethod -Name Close -Value { $this.Closed = $true }
        return $response
    }

    function New-TestHttpRequest {
        param($Response)
        $request = [pscustomobject]@{ Response = $Response }
        $request | Add-Member -MemberType ScriptMethod -Name GetResponse -Value { return $this.Response }
        return $request
    }
}

Describe 'Milepost bounded HTTPS downloader URL policy' {
    It 'accepts HTTPS without userinfo and rejects unsafe initial URLs' {
        (Assert-MilepostHttpsDownloadUri 'https://github.com/rustdesk/release').Scheme | Should -Be 'https'
        { Assert-MilepostHttpsDownloadUri 'http://github.com/rustdesk/release' } | Should -Throw '*HTTPS*'
        { Assert-MilepostHttpsDownloadUri 'https://user:pass@github.com/rustdesk/release' } | Should -Throw '*userinfo*'
        { Assert-MilepostHttpsDownloadUri 'https://github.com/rustdesk/release#fragment' } | Should -Throw '*fragment*'
    }

    It 'resolves a relative GitHub-style redirect and keeps HTTPS' {
        $next = Resolve-MilepostHttpsRedirectUri -CurrentUri ([Uri]'https://github.com/releases/1') `
            -Location '/release-assets/download.exe?token=synthetic'
        $next.AbsoluteUri | Should -Be 'https://github.com/release-assets/download.exe?token=synthetic'
    }

    It 'rejects an HTTP or userinfo redirect hop' {
        { Resolve-MilepostHttpsRedirectUri -CurrentUri ([Uri]'https://github.com/start') `
            -Location 'http://release-assets.githubusercontent.com/file.exe' } | Should -Throw '*HTTPS*'
        { Resolve-MilepostHttpsRedirectUri -CurrentUri ([Uri]'https://github.com/start') `
            -Location 'https://user:pass@release-assets.githubusercontent.com/file.exe' } | Should -Throw '*userinfo*'
    }

    It 'constructs a request with automatic redirects disabled' {
        $request = New-MilepostHttpsWebRequest -Uri ([Uri]'https://github.com/rustdesk') -TimeoutMilliseconds 1000
        try {
            $request.AllowAutoRedirect | Should -BeFalse
            $request.Method | Should -Be 'GET'
            $request.Timeout | Should -Be 1000
            $request.ReadWriteTimeout | Should -Be 1000
        } finally {
            $request.Abort()
        }
    }
}

Describe 'Milepost bounded HTTPS downloader redirect loop' {
    BeforeEach {
        $script:RequestedUris = @()
        $script:Responses = New-Object System.Collections.Queue
        Mock New-MilepostHttpsWebRequest {
            $script:RequestedUris += $Uri.AbsoluteUri
            return New-TestHttpRequest -Response $script:Responses.Dequeue()
        }
    }

    It 'manually follows a validated cross-host HTTPS redirect and writes the final body' {
        $body = [Text.Encoding]::ASCII.GetBytes('synthetic-rustdesk-payload')
        $script:Responses.Enqueue((New-TestHttpResponse -StatusCode 302 `
            -Location 'https://release-assets.githubusercontent.com/file.exe?token=synthetic'))
        $script:Responses.Enqueue((New-TestHttpResponse -StatusCode 200 -Body $body))
        $outFile = Join-Path $TestDrive 'rustdesk.exe'

        $result = Invoke-MilepostHttpsDownload -Url 'https://github.com/rustdesk/start' -OutFile $outFile

        $result.Redirects | Should -Be 1
        $result.Bytes | Should -Be $body.Length
        [IO.File]::ReadAllBytes($outFile) | Should -Be $body
        $script:RequestedUris | Should -Be @(
            'https://github.com/rustdesk/start',
            'https://release-assets.githubusercontent.com/file.exe?token=synthetic'
        )
    }

    It 'fails before requesting a redirect hop that downgrades to HTTP' {
        $script:Responses.Enqueue((New-TestHttpResponse -StatusCode 302 -Location 'http://example.test/file.exe'))
        $outFile = Join-Path $TestDrive 'downgrade.exe'
        { Invoke-MilepostHttpsDownload -Url 'https://github.com/start' -OutFile $outFile } | Should -Throw '*HTTPS*'
        $script:RequestedUris.Count | Should -Be 1
        Test-Path -LiteralPath $outFile | Should -BeFalse
    }

    It 'fails closed when the bounded redirect count is exhausted' {
        $script:Responses.Enqueue((New-TestHttpResponse -StatusCode 302 -Location 'https://github.com/next'))
        $outFile = Join-Path $TestDrive 'redirect-limit.exe'
        { Invoke-MilepostHttpsDownload -Url 'https://github.com/start' -OutFile $outFile `
            -MaximumRedirects 0 } | Should -Throw '*redirect limit*'
        $script:RequestedUris.Count | Should -Be 1
        Test-Path -LiteralPath $outFile | Should -BeFalse
    }

    It 'deletes a partial output when the response exceeds the byte bound' {
        $body = [Text.Encoding]::ASCII.GetBytes('too-large')
        $response = New-TestHttpResponse -StatusCode 200 -Body $body
        $response.ContentLength = -1 # exercise the streaming bound rather than the header bound
        $script:Responses.Enqueue($response)
        $outFile = Join-Path $TestDrive 'too-large.exe'
        { Invoke-MilepostHttpsDownload -Url 'https://github.com/start' -OutFile $outFile `
            -MaximumBytes 4 } | Should -Throw '*maximum allowed size*'
        Test-Path -LiteralPath $outFile | Should -BeFalse
    }
}
