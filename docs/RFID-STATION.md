# RFID hardware and the Scan Station

The system records RFID attendance with an **Arduino Uno + RC522** reader.
Because the Uno has no WiFi, the browser page `public/station.html`
(**RFID Scan Station**) reads the card UID from the Arduino over USB serial
(Web Serial API) and posts it to the website's attendance API.

## Hardware

- Arduino Uno (ATmega328P) on USB (COM3 in this setup)
- RC522 RFID reader module (3.3 V ONLY)
- 13.56 MHz MIFARE Classic card or fob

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

The firmware source lives in `hardware/RFIDatendance/` (a copy of the active
Arduino IDE sketch in `Documents\Arduino\RFIDatendance`). Library needed:
**MFRC522** by GithubCommunity (tested with 1.4.12). Upload the sketch to the
Uno at 9600 baud serial; the board prints `CARD,<UID>` for every detected card.

## Using the Scan Station

1. Plug the Arduino into the computer running XAMPP with USB.
2. Close the Arduino IDE Serial Monitor (only one program can hold COM3).
3. Open <http://localhost:8081/station.html> in **Google Chrome** or
   **Microsoft Edge** (Web Serial is not available in Firefox). Web Serial
   requires `localhost` or HTTPS.
4. Log in as an **Instructor** or **Dean**.
5. Select the subject to record (instructors see their own subjects, the dean
   sees all subjects). The schedule, room and grace period are shown below the
   dropdown.
6. Click **Connect reader (USB serial)** and choose the Arduino's COM port.
7. Tap a card on the RC522. The page shows the result and adds a row to the
   session log:
   - **PRESENT** – saved on time
   - **LATE** – saved after `start_time + grace_minutes`
   - **UNKNOWN CARD** – UID not assigned to any student
   - **NOT ENROLLED** – student is not enrolled in the selected subject
   - **ALREADY RECORDED** – first scan of the day is kept; the time is unchanged

Scanning is recorded for **today** only, with `source = 'rfid'`. Students see it
immediately under Attendance, instructors and the dean in their dashboards.

## Preparing data

1. **Assign cards**: Dean → Subjects → *Assign RFID Card* (student ID number +
   card UID), or include an `RFID UID` column in the Students sheet of the
   Excel library import. UIDs are stored as uppercase hex without separators,
   e.g. `A1B2C3D4`; input like `a1:b2-c3 d4` is normalised automatically.
2. **Create subjects** with schedule, start time, end time, grace period,
   room and assigned instructor.
3. **Enroll students** in their subjects (Dean/Instructor pages or the
   Enrollments sheet).

## API contract

### Browser / station session (used by `station.html`)

```http
POST /api/index.php?action=attendance
Content-Type: application/json

{"card_uid": "A1B2C3D4", "subject_id": 1}
```

Requires a logged-in instructor (own subjects) or dean session cookie.
Successful response:

```json
{
  "success": true,
  "message": "Attendance recorded.",
  "status": "present",
  "already_recorded": false,
  "student_id": 3,
  "student_name": "Demo Student",
  "student_number": "2026-00001",
  "subject_id": 1,
  "subject_code": "IT101",
  "subject_name": "Introduction to Computing",
  "attendance_date": "2026-12-17",
  "time_in": "07:58:41"
}
```

Errors: `404` Unknown RFID card or student; `422` This student is not enrolled
in the selected subject; `403` subject not assigned to the instructor.

### Standalone WiFi devices (ESP32, optional)

A device that can make HTTP requests itself can skip the browser and post with
the device key from `config/app.php` (`RFID_DEVICE_API_KEY`):

```http
POST http://<PC-LAN-IP>:8081/api/index.php?action=attendance
X-RFID-Key: <RFID_DEVICE_API_KEY>
Content-Type: application/json

{"card_uid": "A1B2C3D4", "subject_id": 1}
```

No cookies are needed. The PC must be reachable on the same network (allow port
8081 through Windows Firewall) or the site must be hosted online.

## Troubleshooting card detection

The current module reports version register `0x18` (clone/unknown batch). Some of
these work, some do not read any card.

- Hold the card flat, centred on the coil, touching the module (within 1 cm);
  try both sides of the card and the blue fob if supplied.
- Confirm it is a 13.56 MHz MIFARE Classic card (125 kHz EM4100 tags cannot be
  read by the RC522).
- Power: the Uno 3V3 pin supplies only ~50 mA. Add a 100 µF electrolytic
  capacitor directly between 3V3 and GND at the RC522 (mind polarity), keep
  wires short and firmly connected, and make sure header pins are soldered.
  A separate regulated 3.3 V supply sharing GND with the Uno is better.
- Open the Arduino IDE Serial Monitor at 9600 baud and type `DIAG`; hold the
  card on the reader for 8 seconds. `CARD DETECTED! UID=...` means it works;
  all `timeout` with `NO card response` points to power/card/faulty module.
- Genuine MFRC522 chips answer `0x91`/`0x92`; if the module never responds,
  replace it.
