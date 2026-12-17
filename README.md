# NORSU RFID Attendance System

Web-based RFID attendance system for Negros Oriental State University – Bais City Campus.
Students, instructors and the dean each get a portal; RFID cards can be assigned to
students, an Excel library can be imported from a flashdrive, and attendance is
recorded either manually or with the Arduino Uno + RC522 RFID reader through the
built-in **RFID Scan Station**.

Stack: PHP 8.2 + MySQL/MariaDB (XAMPP), plain HTML/CSS/JS front end, Web Serial API
for the RFID reader.

## Quick start (XAMPP on Windows)

1. Start **Apache** and **MySQL** from XAMPP.
2. Make sure the Apache virtual host points its `DocumentRoot` at this project's
   `public/` folder (see [docs/SETUP.md](docs/SETUP.md)). With the bundled
   `httpd-rfid-attendance.conf` the site is at <http://localhost:8081/>.
3. Import `database/schema.sql` into MySQL (creates the `RFID_attendance_system`
   database). See [docs/SETUP.md](docs/SETUP.md) for details.
4. Open <http://localhost:8081/login.html>.

Demo accounts (local database only, password for all: `norsu12345`):

| Role       | Username           |
|------------|--------------------|
| Dean       | `dean_demo`        |
| Instructor | `instructor_demo`  |
| Student    | `student_demo`     |

## Project structure

```text
RFID-Attendance-system/
├─ public/                      Apache DocumentRoot
│  ├─ index.php                 Redirects logged-in users to their role dashboard
│  ├─ login.html
│  ├─ station.html              RFID Scan Station (Web Serial reader page)
│  ├─ register/                 dean.html, instructor.html, student.html
│  ├─ student/                  dashboard, subjects, attendance, notifications, settings
│  ├─ instructor/               dashboard, subjects, settings
│  ├─ dean/                     dashboard, instructors, subjects, alerts, settings
│  ├─ api/index.php             Single JSON API entry point (?action=...)
│  └─ assets/{css,js,img}/      Stylesheets, scripts and images
├─ src/                         PHP logic (library_import.php, xlsx_reader.php)
├─ config/                      app.php (app constants, device key), database.php
├─ database/                    schema.sql, library-template.xlsx, migrations/
├─ docs/                        SETUP.md, RFID-STATION.md
├─ hardware/RFIDatendance/      Arduino Uno + RC522 firmware copy, logger script, README
├─ storage/logs/                Local runtime logs (gitignored)
└─ README.md
```

## URLs

| Page | URL |
|------|-----|
| Login | `/login.html` |
| Register (student / instructor / dean) | `/register/student.html`, `/register/instructor.html`, `/register/dean.html` |
| Student portal | `/student/dashboard.html` |
| Instructor portal | `/instructor/dashboard.html` |
| Dean portal | `/dean/dashboard.html` |
| RFID Scan Station | `/station.html` (open in Chrome or Edge on the PC running XAMPP) |
| API | `/api/index.php?action=...` |

## Documentation

- [docs/SETUP.md](docs/SETUP.md) – XAMPP vhost, database import, accounts, troubleshooting
- [docs/RFID-STATION.md](docs/RFID-STATION.md) – RFID hardware, wiring, station page and API contract

## Notes

- `config/app.php` holds the dean registration code and `RFID_DEVICE_API_KEY`
  (used by standalone WiFi devices such as an ESP32). Change the key before
  sharing or deploying the project.
- Excel imports accept `.xlsx` / `.xlsm`; the blank template is
  `database/library-template.xlsx`.
