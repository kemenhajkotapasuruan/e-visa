@echo off
title SILAHUT E-VISA - Agen Scanner Komputer Lokal (Port 18575)
color 0E
setlocal
set "PS_TMP=%TEMP%\silahut_scanner_agent_v1.ps1"

echo ============================================================================
echo   SILAHUT E-VISA - AGEN SCANNER KOMPUTER LOKAL (PORT 18575)
echo   Kementerian Haji dan Umrah Republik Indonesia
echo ============================================================================
echo   Menyiapkan layanan jembatan driver scanner WIA/TWAIN khusus komputer ini...
echo.

powershell -NoProfile -ExecutionPolicy Bypass -Command "$lines = Get-Content -LiteralPath '%~f0' -Encoding UTF8; $idx = [Array]::IndexOf($lines, '###__PS_SCRIPT_START__###'); if ($idx -ge 0) { $lines[($idx+1)..($lines.Length-1)] | Set-Content -LiteralPath '%PS_TMP%' -Encoding UTF8 }"

if not exist "%PS_TMP%" (
    echo [ERROR] Gagal mengekstrak skrip Agen Scanner.
    pause
    exit /b 1
)

powershell -NoProfile -ExecutionPolicy Bypass -Sta -File "%PS_TMP%"
echo.
echo Agen Scanner dihentikan. Tekan tombol apa saja untuk menutup jendela ini.
pause
exit /b 0

###__PS_SCRIPT_START__###
$ErrorActionPreference = 'Continue'
$Port = 18575
$HostIp = [System.Net.IPAddress]::Loopback
$ComputerName = $env:COMPUTERNAME

Add-Type -TypeDefinition @"
using System;
using System.Runtime.InteropServices;
public class WinFocusHelper {
    [DllImport("user32.dll")]
    public static extern IntPtr GetForegroundWindow();
    [DllImport("user32.dll")]
    public static extern bool SetForegroundWindow(IntPtr hWnd);
    [DllImport("kernel32.dll")]
    public static extern IntPtr GetConsoleWindow();
}
"@ -ErrorAction SilentlyContinue

function Get-LocalScannerDevices {
    $devices = @()
    function Add-Dev($id, $name, $mfg, $dtype, $status, $src) {
        if ([string]::IsNullOrWhiteSpace($name)) { return }
        foreach ($ex in $script:devList) {
            if ($ex.name -eq $name) { return }
        }
        $script:devList += @{
            id           = [string]$id
            name         = [string]$name
            manufacturer = [string]$mfg
            driver_type  = [string]$dtype
            status       = [string]$status
            source       = [string]$src
        }
    }
    $script:devList = @()

    # 1. WIA.DeviceManager (Driver Scanner WIA Aktif di komputer ini)
    try {
        $dm = New-Object -ComObject WIA.DeviceManager
        foreach ($d in $dm.DeviceInfos) {
            $name = ''
            $mfg  = ''
            try { $name = [string]$d.Properties('Name').Value } catch {}
            try { $mfg  = [string]$d.Properties('Manufacturer').Value } catch {}
            if ($name -ne '') {
                Add-Dev ([string]$d.DeviceID) $name $mfg 'WIA Hardware Scanner' 'Aktif (Siap Scan)' 'wia'
            }
        }
    } catch {}

    # 2. Windows Registry StillImage / Imaging Class ({6bdd1fc6-810f-11d0-bec7-08002be2092f})
    try {
        $regPath = 'HKLM:\SYSTEM\CurrentControlSet\Control\Class\{6bdd1fc6-810f-11d0-bec7-08002be2092f}'
        if (Test-Path $regPath) {
            Get-ChildItem $regPath -ErrorAction SilentlyContinue | ForEach-Object {
                $p = Get-ItemProperty $_.PSPath -ErrorAction SilentlyContinue
                if ($p -and ($p.FriendlyName -or $p.DriverDesc)) {
                    $fName = if ($p.FriendlyName) { [string]$p.FriendlyName } else { [string]$p.DriverDesc }
                    $dDesc = [string]$p.DriverDesc
                    $mfg   = if ($p.ProviderName) { [string]$p.ProviderName } elseif ($p.Manufacturer) { [string]$p.Manufacturer } else { 'Windows Imaging' }
                    $display = if ($fName -and $dDesc -and ($fName -ne $dDesc) -and ($dDesc -notlike '*WSD*')) { "$fName ($dDesc)" } else { $fName }
                    $devId = if ($p.MatchingDeviceId) { [string]$p.MatchingDeviceId } else { "REG_IMG_" + $_.PSChildName }
                    Add-Dev $devId $display $mfg 'WIA / TWAIN Hardware Scanner Driver' 'Terdaftar & Siap' 'registry_imaging'
                }
            }
        }
    } catch {}

    # 3. C:\Windows\twain_32 (*.ds)
    try {
        if (Test-Path 'C:\Windows\twain_32') {
            Get-ChildItem 'C:\Windows\twain_32' -Recurse -Filter '*.ds' -ErrorAction SilentlyContinue | ForEach-Object {
                if ($_.Name -eq 'wiatwain.ds' -or $_.Name -like '*DiskImport*' -or $_.Name -like '*Reprocess*') { return }
                $vi = $_.VersionInfo
                $pName = if ($vi.ProductName) { [string]$vi.ProductName.Trim() } else { '' }
                $fDesc = if ($vi.FileDescription) { [string]$vi.FileDescription.Trim() } else { '' }
                $cName = if ($vi.CompanyName) { [string]$vi.CompanyName.Trim() } else { 'TWAIN Driver' }
                $label = if ($fDesc -and $pName -and ($fDesc -ne $pName)) { "$pName - $fDesc" } elseif ($pName) { "$pName TWAIN Scanner" } elseif ($fDesc) { $fDesc } else { $_.BaseName }
                if ($label -ne '' -and $label -notlike '*Operating System*') {
                    Add-Dev ("TWAIN_" + $_.BaseName) $label $cName 'TWAIN Data Source Driver' 'Aktif' 'twain_ds'
                }
            }
        }
    } catch {}

    # 4. PnP Windows Imaging / Scanner
    try {
        $pnpList = Get-CimInstance -ClassName Win32_PnPEntity -Filter "Status='OK' AND (PNPClass='Image' OR Service='StillCam' OR Name LIKE '%Scan%' OR Name LIKE '%WIA%' OR Name LIKE '%TWAIN%' OR Name LIKE '%EPSON%' OR Name LIKE '%FUJITSU%')" -ErrorAction SilentlyContinue
        foreach ($p in $pnpList) {
            $pName = [string]$p.Name
            if ($pName -ne '') {
                Add-Dev ([string]$p.DeviceID) $pName ([string]$p.Manufacturer) 'Windows Imaging / TWAIN Driver' 'Aktif (Terhubung)' 'pnp'
            }
        }
    } catch {}

    return @{
        ok                   = $true
        service              = 'SILAHUT_LOCAL_SCANNER_AGENT'
        hostname             = $ComputerName
        count                = $script:devList.Count
        devices              = $script:devList
        has_hardware_scanner = ($script:devList.Count -gt 0)
    }
}

function Invoke-LocalWiaScan {
    param($opts)

    $targetId    = if ($opts -and $opts.device_id) { [string]$opts.device_id } else { '' }
    $useDialog   = if ($opts -and $opts.use_dialog) { [bool]$opts.use_dialog } else { $false }
    $dpi         = if ($opts -and $opts.dpi) { [int]$opts.dpi } else { 150 }
    if ($dpi -lt 75 -or $dpi -gt 600) { $dpi = 150 }
    $colorMode   = if ($opts -and $opts.color_mode) { ([string]$opts.color_mode).ToLower() } else { 'color' }
    $colorType   = if ($colorMode -eq 'grayscale') { 2 } else { 1 }
    $scanProfile = if ($opts -and $opts.scan_profile) { ([string]$opts.scan_profile).ToLower() } else { 'photo' }
    $photoMode   = ($scanProfile -ne 'document' -and $scanProfile -ne 'fullpage')

    $wiaMinimizeSize    = 65536
    $wiaMaximizeQuality = 131072
    $wiaBias            = if ($photoMode) { $wiaMaximizeQuality } else { $wiaMinimizeSize }
    $wiaItemIntent      = $colorType + $wiaBias
    $wiaFormatJPEG      = '{B96B3CAE-0728-11D3-9D7B-0000F81EF32E}'

    $outPath = Join-Path $env:TEMP ("silahut_local_scan_" + [Guid]::NewGuid().ToString('N') + ".jpg")

    function Set-WiaProps($item) {
        if ($null -eq $item) { return }
        try { $item.Properties('6146').Value = $wiaItemIntent } catch {}
        try { $item.Properties('6147').Value = $dpi } catch {}
        try { $item.Properties('6148').Value = $dpi } catch {}
        if (-not $photoMode) { return }
        try { $item.Properties('3097').Value = 0 } catch {}
        try { $item.Properties('3088').Value = 1 } catch {}
        foreach ($propId in @('4103','4104','6144','6145','3096','3264')) {
            try {
                $p = $item.Properties($propId)
                if ($null -ne $p -and $p.IsReadOnly -eq $false) {
                    $pName = [string]$p.Name
                    if ($pName -match 'Auto|Crop|Detect|Picture|Photo|Area') {
                        if ($p.SubType -eq 2) { $p.Value = 1 } else { $p.Value = $true }
                    }
                }
            } catch {}
        }
    }

    function Try-DirectTransfer($dmObj, $preferId) {
        $candidates = @()
        foreach ($d in $dmObj.DeviceInfos) {
            $dId = [string]$d.DeviceID
            $dName = ''
            try { $dName = [string]$d.Properties('Name').Value } catch {}
            if ($preferId -ne '' -and ($dId -eq $preferId -or $dName -eq $preferId -or ($dName -ne '' -and $preferId -like "*$dName*"))) {
                $candidates = ,$d + $candidates
            } else {
                $candidates += $d
            }
        }
        foreach ($cand in $candidates) {
            try {
                $dev = $cand.Connect()
                if ($null -ne $dev -and $dev.Items.Count -ge 1) {
                    $it = $dev.Items.Item(1)
                    Set-WiaProps $it
                    $img = $it.Transfer($wiaFormatJPEG)
                    if ($null -ne $img) {
                        $sName = 'Scanner Aktif'
                        try { $sName = [string]$cand.Properties('Name').Value } catch {}
                        return @{ img = $img; name = $sName }
                    }
                }
            } catch {}
        }
        return $null
    }

    try {
        $imgFile = $null
        $usedScannerName = ''

        if ($useDialog) {
            try {
                $cw = [WinFocusHelper]::GetConsoleWindow()
                if ($cw -ne [IntPtr]::Zero) { [WinFocusHelper]::SetForegroundWindow($cw) | Out-Null }
            } catch {}
            try {
                $dlg = New-Object -ComObject WIA.CommonDialog
                $imgFile = $dlg.ShowAcquireImage(1, $colorType, $wiaBias, $wiaFormatJPEG, $false, $true, $false)
                $usedScannerName = "Dialog Scanner Windows ($ComputerName)"
            } catch {
                $dm = New-Object -ComObject WIA.DeviceManager
                $resWia = Try-DirectTransfer $dm $targetId
                if ($null -ne $resWia) {
                    $imgFile = $resWia.img
                    $usedScannerName = $resWia.name
                } else {
                    throw
                }
            }
        } else {
            $dm = New-Object -ComObject WIA.DeviceManager
            $resWia = Try-DirectTransfer $dm $targetId
            if ($null -ne $resWia) {
                $imgFile = $resWia.img
                $usedScannerName = $resWia.name
            } else {
                $dlg = New-Object -ComObject WIA.CommonDialog
                $imgFile = $dlg.ShowAcquireImage(1, $colorType, $wiaBias, $wiaFormatJPEG, $false, $true, $false)
                $usedScannerName = "Driver Scanner Windows ($ComputerName)"
            }
        }

        if ($null -eq $imgFile) {
            return @{ ok = $false; hostname = $ComputerName; error = 'Pemindaian dibatalkan atau tidak ada gambar dari scanner.' }
        }

        if (Test-Path $outPath) { Remove-Item $outPath -Force }
        $imgFile.SaveFile($outPath)
        $bytes = [System.IO.File]::ReadAllBytes($outPath)
        Remove-Item $outPath -Force -ErrorAction SilentlyContinue

        if ($null -eq $bytes -or $bytes.Length -eq 0) {
            return @{ ok = $false; hostname = $ComputerName; error = 'File gambar hasil scan kosong.' }
        }

        # Pastikan output 100% JPEG berkualitas tinggi (beberapa driver WIA lama menyimpan BMP/TIFF meski diminta JPEG)
        $isJpeg = ($bytes.Length -ge 3 -and $bytes[0] -eq 0xFF -and $bytes[1] -eq 0xD8 -and $bytes[2] -eq 0xFF)
        if (-not $isJpeg -or $bytes.Length -gt 2600000) {
            try {
                Add-Type -AssemblyName System.Drawing -ErrorAction SilentlyContinue
                $inMs = New-Object System.IO.MemoryStream(,$bytes)
                $bmp = [System.Drawing.Image]::FromStream($inMs)
                $outMs = New-Object System.IO.MemoryStream
                $jpegCodec = [System.Drawing.Imaging.ImageCodecInfo]::GetImageEncoders() | Where-Object { $_.MimeType -eq 'image/jpeg' } | Select-Object -First 1
                $encParams = New-Object System.Drawing.Imaging.EncoderParameters(1)
                $encParams.Param[0] = New-Object System.Drawing.Imaging.EncoderParameter([System.Drawing.Imaging.Encoder]::Quality, [long]92)
                $bmp.Save($outMs, $jpegCodec, $encParams)
                $bytes = $outMs.ToArray()
                $bmp.Dispose()
                $inMs.Dispose()
                $outMs.Dispose()
            } catch {}
        }

        return @{
            ok           = $true
            hostname     = $ComputerName
            scanner_name = $usedScannerName
            mime         = 'image/jpeg'
            size_bytes   = $bytes.Length
            base64       = [Convert]::ToBase64String($bytes)
        }
    } catch {
        if (Test-Path $outPath) { Remove-Item $outPath -Force -ErrorAction SilentlyContinue }
        $errMsg = $_.Exception.Message
        if ($errMsg -match '80210015' -or $errMsg -match 'No scanner') {
            $errMsg = "Tidak ada perangkat scanner fisik yang sedang menyala / terhubung ke komputer ini ($ComputerName). Pastikan kabel USB scanner terpasang dan scanner ON."
        } elseif ($errMsg -match '80210006' -or $errMsg -match 'busy') {
            $errMsg = 'Driver scanner sedang sibuk digunakan aplikasi lain. Tunggu beberapa detik lalu coba lagi.'
        } elseif ($errMsg -match '80210064' -or $errMsg -match 'cancel') {
            $errMsg = 'Proses scan dibatalkan oleh pengguna.'
        }
        return @{ ok = $false; hostname = $ComputerName; error = $errMsg }
    }
}

function Send-HttpResponse {
    param(
        $stream,
        [int]$statusCode,
        [string]$statusText,
        [string]$bodyText,
        [string]$originHeader = '*'
    )
    $allowOrigin = if ([string]::IsNullOrWhiteSpace($originHeader)) { '*' } else { $originHeader }
    $bodyBytes = [System.Text.Encoding]::UTF8.GetBytes($bodyText)
    $headers = @(
        "HTTP/1.1 $statusCode $statusText",
        "Content-Type: application/json; charset=utf-8",
        "Content-Length: $($bodyBytes.Length)",
        "Access-Control-Allow-Origin: $allowOrigin",
        "Access-Control-Allow-Methods: GET, POST, OPTIONS",
        "Access-Control-Allow-Headers: Content-Type, Accept, Authorization, X-Evisa-Token",
        "Access-Control-Allow-Private-Network: true",
        "Vary: Origin",
        "Cache-Control: no-store, no-cache, must-revalidate",
        "Connection: close",
        "",
        ""
    ) -join "`r`n"
    $headerBytes = [System.Text.Encoding]::ASCII.GetBytes($headers)
    $stream.Write($headerBytes, 0, $headerBytes.Length)
    if ($bodyBytes.Length -gt 0) {
        $stream.Write($bodyBytes, 0, $bodyBytes.Length)
    }
    $stream.Flush()
}

$listener = New-Object System.Net.Sockets.TcpListener($HostIp, $Port)
try {
    $listener.Start()
} catch {
    Write-Host "[PERHATIAN] Port $Port sudah digunakan (kemungkinan Agen Scanner sudah berjalan di jendela lain)." -ForegroundColor Yellow
    Write-Host "Detail: $($_.Exception.Message)" -ForegroundColor Red
    exit 1
}

Write-Host "[AKTIF] Agen Scanner Komputer Lokal berjalan di http://127.0.0.1:$Port" -ForegroundColor Green
Write-Host "        Nama Komputer : $ComputerName" -ForegroundColor Cyan
Write-Host "        Status        : Siap menerima perintah Scan dari browser komputer ini." -ForegroundColor White
Write-Host "        Catatan       : Biarkan jendela ini tetap terbuka (boleh di-minimize) selama melakukan scanning." -ForegroundColor Yellow
Write-Host "----------------------------------------------------------------------------"

try {
    while ($true) {
        $client = $listener.AcceptTcpClient()
        try {
            $client.ReceiveTimeout = 10000
            $client.SendTimeout    = 30000
            $stream = $client.GetStream()

            # Baca raw HTTP headers sampai \r\n\r\n
            $ms = New-Object System.IO.MemoryStream
            $buf = New-Object byte[] 4096
            $headerEndIdx = -1
            while ($headerEndIdx -lt 0) {
                $read = $stream.Read($buf, 0, $buf.Length)
                if ($read -le 0) { break }
                $ms.Write($buf, 0, $read)
                $arr = $ms.ToArray()
                for ($i = 0; $i -le ($arr.Length - 4); $i++) {
                    if ($arr[$i] -eq 13 -and $arr[$i+1] -eq 10 -and $arr[$i+2] -eq 13 -and $arr[$i+3] -eq 10) {
                        $headerEndIdx = $i
                        break
                    }
                }
                if ($arr.Length -gt 65536) { break }
            }

            if ($headerEndIdx -lt 0) {
                $client.Close()
                continue
            }

            $allBytes = $ms.ToArray()
            $headerStr = [System.Text.Encoding]::ASCII.GetString($allBytes, 0, $headerEndIdx)
            $headerLines = $headerStr -split "`r`n"
            $reqParts = $headerLines[0] -split ' '
            $method = if ($reqParts.Length -ge 1) { $reqParts[0].ToUpper() } else { 'GET' }
            $rawPath = if ($reqParts.Length -ge 2) { $reqParts[1] } else { '/' }
            $pathOnly = ($rawPath -split '\?')[0].ToLower()

            $contentLength = 0
            $originHeader = '*'
            for ($h = 1; $h -lt $headerLines.Length; $h++) {
                $line = $headerLines[$h]
                $colon = $line.IndexOf(':')
                if ($colon -gt 0) {
                    $k = $line.Substring(0, $colon).Trim().ToLower()
                    $v = $line.Substring($colon + 1).Trim()
                    if ($k -eq 'content-length') { [void][int]::TryParse($v, [ref]$contentLength) }
                    elseif ($k -eq 'origin') { $originHeader = $v }
                }
            }

            $bodyStart = $headerEndIdx + 4
            $bodyMs = New-Object System.IO.MemoryStream
            if ($allBytes.Length -gt $bodyStart) {
                $bodyMs.Write($allBytes, $bodyStart, $allBytes.Length - $bodyStart)
            }
            while ($bodyMs.Length -lt $contentLength) {
                $need = [Math]::Min(4096, $contentLength - $bodyMs.Length)
                $r2 = $stream.Read($buf, 0, $need)
                if ($r2 -le 0) { break }
                $bodyMs.Write($buf, 0, $r2)
            }
            $bodyStr = [System.Text.Encoding]::UTF8.GetString($bodyMs.ToArray())

            if ($method -eq 'OPTIONS') {
                Send-HttpResponse -stream $stream -statusCode 204 -statusText 'No Content' -bodyText '' -originHeader $originHeader
                $client.Close()
                continue
            }

            $ts = Get-Date -Format 'HH:mm:ss'
            if ($pathOnly -eq '/ping' -or $pathOnly -eq '/') {
                $respObj = @{
                    ok       = $true
                    service  = 'SILAHUT_LOCAL_SCANNER_AGENT'
                    hostname = $ComputerName
                    version  = '1.0'
                    time     = (Get-Date -Format 'yyyy-MM-dd HH:mm:ss')
                }
                $json = ConvertTo-Json -InputObject $respObj -Depth 4 -Compress
                Send-HttpResponse -stream $stream -statusCode 200 -statusText 'OK' -bodyText $json -originHeader $originHeader
            } elseif ($pathOnly -eq '/list_scanners') {
                Write-Host "[$ts] Mendeteksi driver scanner aktif pada $ComputerName..." -ForegroundColor Cyan
                $respObj = Get-LocalScannerDevices
                Write-Host "[$ts] -> Ditemukan $($respObj.count) driver scanner." -ForegroundColor Green
                $json = ConvertTo-Json -InputObject $respObj -Depth 5 -Compress
                Send-HttpResponse -stream $stream -statusCode 200 -statusText 'OK' -bodyText $json -originHeader $originHeader
            } elseif ($pathOnly -eq '/scan' -and $method -eq 'POST') {
                Write-Host "[$ts] Menerima permintaan SCAN pada $ComputerName..." -ForegroundColor Yellow
                $payload = $null
                if (-not [string]::IsNullOrWhiteSpace($bodyStr)) {
                    try { $payload = ConvertFrom-Json -InputObject $bodyStr } catch {}
                }
                $respObj = Invoke-LocalWiaScan -opts $payload
                if ($respObj.ok) {
                    $kb = [Math]::Round($respObj.size_bytes / 1024, 1)
                    Write-Host "[$ts] -> BERHASIL scan dari [$($respObj.scanner_name)] ($kb KB) -> dikirim ke browser!" -ForegroundColor Green
                    # Serialisasi JSON manual untuk payload base64 besar agar bebas batas MaxJsonLength 2MB milik PowerShell 5.1
                    $escHost = ([string]$respObj.hostname).Replace('\','\\').Replace('"','\"')
                    $escScan = ([string]$respObj.scanner_name).Replace('\','\\').Replace('"','\"')
                    $json = '{"ok":true,"hostname":"' + $escHost + '","scanner_name":"' + $escScan + '","mime":"image/jpeg","size_bytes":' + $respObj.size_bytes + ',"base64":"' + $respObj.base64 + '"}'
                } else {
                    Write-Host "[$ts] -> GAGAL/BATAL: $($respObj.error)" -ForegroundColor Red
                    $json = ConvertTo-Json -InputObject $respObj -Depth 4 -Compress
                }
                Send-HttpResponse -stream $stream -statusCode 200 -statusText 'OK' -bodyText $json -originHeader $originHeader
            } else {
                $json = ConvertTo-Json -InputObject @{ ok = $false; error = "Endpoint tidak dikenal: $pathOnly" } -Compress
                Send-HttpResponse -stream $stream -statusCode 404 -statusText 'Not Found' -bodyText $json -originHeader $originHeader
            }
        } catch {
            Write-Host "[ERR] $($_.Exception.Message)" -ForegroundColor Red
        } finally {
            try { $client.Close() } catch {}
        }
    }
} finally {
    $listener.Stop()
}
