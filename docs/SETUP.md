# Local setup (XAMPP on Windows)

## 1. Start the services

Open **XAMPP Control Panel** and start **Apache** and **MySQL** (or run
`C:\xampp\apache\bin\httpd.exe` and `C:\xampp\mysql\bin\mysqld.exe
--defaults-file="C:\xampp\mysql\bin\my.ini"`).

The project needs these PHP extensions, which are enabled by default in XAMPP:
`pdo_mysql`, `zip`, `mbstring`, `fileinfo`, `curl`.

## 2. Point Apache at `public/`

The web root must be the `public/` folder, not the project root (configuration
and PHP source live outside the web root).

Create `C:\xampp\apache\conf\extra\httpd-rfid-attendance.conf`:

```apache
Listen 8081

<VirtualHost *:8081>
    DocumentRoot "C:/Users/NORSU-BAIS/Documents/GitHub/RFID-Attendance-system/public"
    ServerName localhost

    <Directory "C:/Users/NORSU-BAIS/Documents/GitHub/RFID-Attendance-system/public">
        Options Indexes FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog "logs/rfid-attendance-error.log"
    CustomLog "logs/rfid-attendance-access.log" common
</VirtualHost>
```

Then make sure `C:\xampp\apache\conf\httpd.conf` includes it (after the existing
vhosts include):

```apache
Include conf/extra/httpd-vhosts.conf
Include conf/extra/httpd-rfid-attendance.conf
```

Port 8081 is used because port 80 is already taken by the `pms-norsu.local`
virtual host. Check the configuration and restart Apache:

```powershell
C:\xampp\apache\bin\httpd.exe -t
```

Site URL: <http://localhost:8081/> (redirects to `/login.html` or your dashboard).

## 3. Database

Database settings are in `config/database.php`:

```php
$host = '127.0.0.1';
$db   = 'RFID_attendance_system';
$user = 'root';
$pass = '';
```

Import the schema (creates the database and tables):

```powershell
Get-Content .\database\schema.sql -Raw | C:\xampp\mysql\bin\mysql.exe -u root --default-character-set=utf8mb4
```

On Windows MySQL reports the database name in lowercase (`rfid_attendance_system`);
the connection works regardless of case.

Tables: `users`, `subjects`, `enrollments`, `attendance`, `notifications`,
`user_preferences` (also available as `database/migrations/001_user_preferences.sql`).

## 4. Accounts

Register through the site:

- Student: `/register/student.html`
- Instructor: `/register/instructor.html`
- Dean: `/register/dean.html` (needs the dean registration code from
  `config/app.php`, default `NORSU-DEAN`)

Local demo accounts created during development (all use password `norsu12345`):

| Role       | Username           | Notes |
|------------|--------------------|-------|
| Dean       | `dean_demo`        | Employee ID `EMP-DEAN-001` |
| Instructor | `instructor_demo`  | Employee ID `EMP-INST-001` |
| Student    | `student_demo`     | Student ID `2026-00001`, RFID UID `A1B2C3D4` |

Sample data in the local database: subject **IT101 – Introduction to Computing**
(MWF 08:00–09:00, 15 minute grace period, Room 101, assigned to `instructor_demo`),
with `student_demo` enrolled and one RFID attendance record.

## 5. Pages

| Page | URL |
|------|-----|
| Entry / redirect | `/` |
| Login | `/login.html` |
| Register | `/register/student.html`, `/register/instructor.html`, `/register/dean.html` |
| Student portal | `/student/dashboard.html`, `/student/subjects.html`, `/student/attendance.html`, `/student/notifications.html`, `/student/settings.html` |
| Instructor portal | `/instructor/dashboard.html`, `/instructor/subjects.html`, `/instructor/settings.html` |
| Dean portal | `/dean/dashboard.html`, `/dean/instructors.html`, `/dean/subjects.html`, `/dean/alerts.html`, `/dean/settings.html` |
| RFID Scan Station | `/station.html` |
| API | `/api/index.php?action=...` |

## 6. Troubleshooting

- **404 on every page**: the vhost `DocumentRoot` is not pointing at `public/`,
  or Apache was not restarted after editing `httpd.conf`.
- **"Database connection failed"** JSON: MySQL is stopped or `database/schema.sql`
  has not been imported.
- **Blank page / 500**: check `C:\xampp\apache\logs\rfid-attendance-error.log`.
- **Login redirects to the wrong place**: make sure you restarted Apache after
  moving to `public/`, and that you are opening `http://localhost:8081/login.html`
  (not an old path).
- **Excel import fails**: confirm the `zip` PHP extension is enabled (`php -m`).
