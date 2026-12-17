# RFID Attendance System (Arduino Uno + RC522, no LCD)

The sketch `RFIDatendance.ino` is already uploaded to the Uno on COM3.
Everything is shown in the **Serial Monitor at 9600 baud** (or saved to CSV
with `attendance_logger.ps1`).

## Hardware / wiring

- Arduino Uno
- RC522 RFID reader (3.3 V ONLY)

| RC522 pin | Arduino Uno |
|-----------|-------------|
| SDA / SS  | D10         |
| SCK       | D13         |
| MOSI      | D11         |
| MISO      | D12         |
| RST       | D9          |
| VCC       | 3.3V        |
| GND       | GND         |
| IRQ       | not connected |

Library needed: **MFRC522** by GithubCommunity (v1.4.12) - already installed
in `Documents\Arduino\libraries`. No other library is required (the LCD code
was removed; LiquidCrystal is no longer used by this sketch).

## Daily use

1. Open **Arduino IDE -> Tools -> Serial Monitor**, set baud to **9600**,
   line ending **New Line** (or "Both NL & CR").
2. The board prints its status at start-up, e.g.
   `RC522 detected - version register 0x18 ...`
3. To enroll a new card:
   - Type `ENROLL` + Enter, then tap the card on the reader.
   - It prints `New card UID: XXXXXXXXXX`; type the student's full name + Enter.
   - Tap the next card, etc. Type `CANCEL` when done.
   - Alternative: tap an unknown card, copy the printed
     `ADD <UID> <Full Name>` command, replace the name and send it.
4. Attendance: just tap the card.
   - First tap  -> `TIME IN  -> Juan Dela Cruz  |  IN  08:12:33`
                   `ATTENDANCE,A1B2C3D4,Juan Dela Cruz,IN,2026-12-17 08:12:33`
   - Next tap  -> `TIME OUT` and `OUT` (same format).
   - Tapping again toggles back to IN.
5. Each morning type `NEWDAY` to reset every student to OUT.

The roster (20 students max, names up to 16 characters) and each student's
IN/OUT state are stored in EEPROM, so they survive power-off and re-uploads.

## Commands (Serial Monitor, 9600 baud)

| Command | What it does |
|---------|--------------|
| `HELP` | Show all commands |
| `ENROLL` | Enroll cards by scanning, then type the name |
| `ADD <UID> <Full Name>` | Add or rename a card, e.g. `ADD A1B2C3D4 Juan Dela Cruz` |
| `REMOVE <UID>` | Remove a card |
| `LIST` | Show students and IN/OUT status |
| `NEWDAY` | Reset everyone to OUT for a new day |
| `CLEAR YES` | Remove all students |
| `SETTIME YYYY-MM-DD HH:MM:SS` | Set the board's software clock |
| `TIME` | Show the clock |
| `STATUS` | Reader / roster / clock status |
| `DIAG` | Test the reader for 8 seconds and print why a card is not detected |
| `CANCEL` | Leave enroll mode |

UID examples: 4-byte cards are 8 hex characters (`A1B2C3D4`), 7-byte cards are
14 hex characters (`11223344556677`). Lowercase and `0x`-free format.

## Time

There is no RTC module, so the clock is a software clock that starts unset
after every reset/power-off. Either:

- run `attendance_logger.ps1` (it sets the clock from the PC automatically), or
- type `SETTIME 2026-12-17 08:00:00` in the Serial Monitor.

When the clock is unset, LCD-less output shows `--:--:--` and records use
`0000-00-00 00:00:00` until you set it.

## Saving attendance to CSV (optional)

Close the Serial Monitor (only one program can use COM3), then in PowerShell:

```powershell
cd C:\Users\NORSU-BAIS\Documents\Arduino\RFIDatendance
powershell -ExecutionPolicy Bypass -File .\attendance_logger.ps1
```

It syncs the clock to the PC, prints everything the board prints, and appends
each `ATTENDANCE,...` record to `logs\attendance_YYYY-MM-DD.csv`
(columns: `Date,Time,UID,Name,Status`). Stop it with `Ctrl+C`.

## Card not detected? Run `DIAG`

Type `DIAG` in the Serial Monitor and hold the card flat on the center of the
RC522 antenna for the 8-second test. It prints the chip registers and counts
every REQA/WUPA poll (`ok=`, `timeout=`, `other=`).

- `CARD DETECTED! UID=...` - the reader sees the card. Normal scanning resumes;
  type `ENROLL` to register it.
- `card answered, but UID could not be read` - weak coupling: hold the card
  closer/flatter on the coil center, fix 3.3 V power.
- `NO card response at all` - the SPI link works (the version register is
  read) but no 13.56 MHz field/card reply arrives. Check, in this order:
  1. **Power.** The Uno 3V3 pin can only supply about 50 mA; the RC522 antenna
     current bursts can brown out the chip and switch the antenna off. Add a
     100 uF electrolytic capacitor directly between 3V3 and GND at the RC522
     (mind polarity), keep the wires short and firmly plugged in, and make sure
     the header pins are soldered. A separate regulated 3.3 V supply (with GND
     connected to the Uno GND) is even better.
  2. **Card.** Use a 13.56 MHz MIFARE Classic card/fob (the white card or blue
     fob normally supplied with the RC522 kit). 125 kHz EM4100 tags cannot be
     read by the RC522. Hold it flat and centered on the coil, within 1 cm.
     Try both sides of the card and the fob if you have one.
  3. **Module quality.** This module answers with version register `0x18`, which
     is a clone/unknown batch. Some `0x18` modules work, some are faulty; the
     library maintainers list `0x12`/`0x18` "unknown" chips as likely fake or
     defective when they never read any card. If steps 1-2 do not help, replace
     the RC522 module (genuine chips answer `0x91` or `0x92`).

The firmware already enables the antenna, sets maximum receiver gain, and
quietly re-initialises the RC522 every 5 seconds while idle to recover boards
that reset or stop radiating after the antenna turns on.

## Connecting to the website (RFID Scan Station)

Every detected card also prints one machine-readable line:

```
CARD,A1B2C3D4
```

The website (`RFID-Attendance-system`) has an **RFID Scan Station** page for this:

1. In the website, log in as an Instructor or Dean, open **RFID Station**
   (link in the sidebar / Subjects page), pick the subject, then click
   **Connect reader (USB serial)** and choose the Arduino's COM port.
2. Close the Arduino IDE Serial Monitor first - only one program can use COM3.
3. Use Google Chrome or Microsoft Edge on the computer running XAMPP, at
   `http://localhost:8081/station.html`.
4. Each card tap is sent to `api/index.php?action=attendance` and recorded as
   PRESENT or LATE for the selected subject (the card UID must be assigned to
   the student on the Dean -> Subjects page, and the student must be enrolled
   in that subject).

Optional: devices that can POST to the API themselves (for example an ESP32
with WiFi) can use the device key path instead:

```
POST http://<pc-ip>:8081/api/index.php?action=attendance
X-RFID-Key: <RFID_DEVICE_API_KEY from config/app.php>
Content-Type: application/json

{"card_uid":"A1B2C3D4","subject_id":1}
```

## Backup

`backup\original_firmware_flash.hex` is the read-back of whatever firmware was
on the Uno before this sketch was uploaded (an older RFID serial/LCD sketch
whose source was not on this PC).
