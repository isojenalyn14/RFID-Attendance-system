# Hardware

- `RFIDatendance/` — Arduino Uno + RC522 firmware (copy of the active sketch in
  `C:\Users\NORSU-BAIS\Documents\Arduino\RFIDatendance`), its README and the
  optional PC logger script `attendance_logger.ps1`.
- Wiring, the RFID Scan Station page and API contract: see
  [../docs/RFID-STATION.md](../docs/RFID-STATION.md).

The board prints `CARD,<UID>` on every detected card for the website's station
page, plus the local serial attendance features and a `DIAG` command for
troubleshooting. Required library: **MFRC522** by GithubCommunity (1.4.12).
