<#
  RFID Attendance - PC logger for Arduino Uno + RC522 (default COM3, 9600 baud)

  WHAT IT DOES
  - Opens the Arduino's serial port and shows everything the board prints
  - Sets the board's software clock to this PC's date/time (and re-syncs every 60 s)
  - Saves every attendance record (lines starting with ATTENDANCE,) to:
        .\logs\attendance_YYYY-MM-DD.csv      (Date,Time,UID,Name,Status)

  IMPORTANT
  - Close the Arduino IDE Serial Monitor before running this (only one program
    can use the COM port at a time). Uploading a sketch also needs the port.
  - Stop the logger with Ctrl+C.
  - The board resets when the port opens - that is normal.

  EXAMPLES
    powershell -ExecutionPolicy Bypass -File .\attendance_logger.ps1
    powershell -ExecutionPolicy Bypass -File .\attendance_logger.ps1 -Port COM4
#>
param(
  [string]$Port = "COM3",
  [int]$Baud = 9600,
  [string]$LogDir = ""
)

$ErrorActionPreference = "Stop"

if (-not $LogDir) { $LogDir = Join-Path $PSScriptRoot "logs" }
New-Item -ItemType Directory -Force -Path $LogDir | Out-Null

$sp = New-Object System.IO.Ports.SerialPort
$sp.PortName = $Port
$sp.BaudRate = $Baud
$sp.DataBits = 8
$sp.Parity = [System.IO.Ports.Parity]::None
$sp.StopBits = [System.IO.Ports.StopBits]::One
$sp.NewLine = "`n"
$sp.Encoding = [System.Text.Encoding]::ASCII
$sp.DtrEnable = $true
$sp.RtsEnable = $true

Write-Host "Opening $Port at $Baud baud (the board resets when the port opens)..."
try {
  $sp.Open()
} catch {
  Write-Host "Could not open $Port. Is the Arduino IDE Serial Monitor still open?" -ForegroundColor Red
  Write-Host $_.Exception.Message -ForegroundColor Red
  exit 1
}

Write-Host "Connected. Press Ctrl+C to stop. CSV files are saved in: $LogDir"
Write-Host "----------------------------------------------------------------------"

function Send-SetTime {
  $line = "SETTIME " + (Get-Date -Format "yyyy-MM-dd HH:mm:ss")
  $sp.WriteLine($line)
}

$openedAt = Get-Date
$lastSync = [datetime]::MinValue
$buf = ""

try {
  while ($true) {
    $now = Get-Date

    # First sync 2.6 s after opening (board has finished booting), then every 60 s
    $due = $false
    if ($lastSync -eq [datetime]::MinValue) {
      if (($now - $openedAt).TotalMilliseconds -ge 2600) { $due = $true }
    } elseif (($now - $lastSync).TotalSeconds -ge 60) {
      $due = $true
    }
    if ($due) {
      Send-SetTime
      $lastSync = $now
    }

    $chunk = $sp.ReadExisting()
    if (-not $chunk) {
      Start-Sleep -Milliseconds 40
      continue
    }

    $buf += $chunk
    while (($idx = $buf.IndexOf("`n")) -ge 0) {
      $line = $buf.Substring(0, $idx).TrimEnd("`r")
      $buf = $buf.Substring($idx + 1)
      $clean = ($line -replace "[^\x20-\x7E]", "").TrimEnd()
      if (-not $clean) { continue }

      Write-Host $clean

      if ($clean.StartsWith("ATTENDANCE,")) {
        $parts = $clean -split ",", 5
        if ($parts.Count -ge 5) {
          $uid    = $parts[1].Trim()
          $name   = $parts[2].Trim()
          $status = $parts[3].Trim()
          $stamp  = $parts[4].Trim()

          if ($stamp.Length -ge 19) {
            $datePart = $stamp.Substring(0, 10)
            $timePart = $stamp.Substring(11, 8)
          } else {
            $datePart = Get-Date -Format "yyyy-MM-dd"
            $timePart = ""
          }
          if ($datePart -notmatch '^\d{4}-\d{2}-\d{2}$' -or $datePart.StartsWith("0000")) {
            $datePart = Get-Date -Format "yyyy-MM-dd"
          }

          $file = Join-Path $LogDir ("attendance_" + $datePart + ".csv")
          if (-not (Test-Path -LiteralPath $file)) {
            Set-Content -LiteralPath $file -Value "Date,Time,UID,Name,Status" -Encoding UTF8
          }
          Add-Content -LiteralPath $file -Value ("{0},{1},{2},{3},{4}" -f $datePart, $timePart, $uid, $name, $status) -Encoding UTF8
          Write-Host ("  -> saved to " + $file) -ForegroundColor Green
        }
      }
    }
  }
} finally {
  if ($sp.IsOpen) { $sp.Close() }
  Write-Host ""
  Write-Host "Serial port closed."
}
