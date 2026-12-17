<?php
declare(strict_types=1);

require_once __DIR__ . '/xlsx_reader.php';

const LIBRARY_IMPORT_DEFAULT_PASSWORD = 'norsu12345';
const LIBRARY_IMPORT_MAX_BYTES = 10 * 1024 * 1024;

/* ---------------------------------------------------------------- */
/* Workbook -> library database                                      */
/* ---------------------------------------------------------------- */

/**
 * Imports a .xlsx library workbook into the MySQL database.
 * Sheets are recognised by their headers (Students, Subjects, Enrollments, Instructors/Deans).
 * Re-importing the same workbook updates existing rows instead of duplicating them.
 *
 * @throws RuntimeException when the workbook cannot be read at all.
 */
function library_import_workbook(PDO $pdo, string $path, ?string $originalName = null): array
{
    if (!is_file($path)) {
        throw new RuntimeException('The Excel file was not found.');
    }
    $name = $originalName ?? basename($path);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, ['xlsx', 'xlsm'], true)) {
        throw new RuntimeException('Unsupported file type ".' . $ext . '". Use an Excel Workbook (.xlsx). For old .xls files, open in Excel and Save As .xlsx.');
    }
    if ((int)filesize($path) > LIBRARY_IMPORT_MAX_BYTES) {
        throw new RuntimeException('The Excel file is larger than 10 MB.');
    }

    $sheets = xlsx_read_workbook($path);
    $result = [
        'entities' => [
            'staff' => ['added' => 0, 'updated' => 0],
            'subjects' => ['added' => 0, 'updated' => 0],
            'students' => ['added' => 0, 'updated' => 0],
            'enrollments' => ['added' => 0, 'updated' => 0],
        ],
        'errors' => [],
        'warnings' => [],
        'sheets' => [],
    ];

    $classified = [];
    foreach ($sheets as $sheet) {
        $rows = $sheet['rows'];
        $headerIndex = null;
        $cls = null;
        $scan = min(count($rows), 10);
        for ($i = 0; $i < $scan; $i++) {
            $candidate = import_classify_sheet($sheet['name'], $rows[$i]['cells']);
            if ($candidate['kind'] !== 'ignored') {
                $headerIndex = $i;
                $cls = $candidate;
                break;
            }
        }
        if ($headerIndex === null) {
            $preview = [];
            if ($rows) {
                foreach ($rows[0]['cells'] as $value) {
                    $trimmed = trim((string)$value);
                    if ($trimmed !== '') {
                        $preview[] = $trimmed;
                    }
                }
            }
            $result['sheets'][] = ['name' => $sheet['name'], 'type' => 'ignored', 'rows' => count($rows)];
            $result['warnings'][] = 'Sheet "' . $sheet['name'] . '" was skipped: columns not recognised'
                . ($preview ? ' (' . implode(', ', array_slice($preview, 0, 8)) . ')' : '') . '.';
            continue;
        }
        $dataRows = array_slice($rows, $headerIndex + 1);
        $result['sheets'][] = ['name' => $sheet['name'], 'type' => $cls['kind'], 'rows' => count($dataRows)];
        $classified[] = [
            'sheet' => $sheet['name'],
            'kind' => $cls['kind'],
            'columns' => $cls['columns'],
            'rows' => $dataRows,
        ];
    }

    $pdo->beginTransaction();
    try {
        // Staff first (subjects may reference them), then subjects, students, enrollments.
        foreach (['staff', 'subjects', 'students', 'enrollments'] as $kind) {
            foreach ($classified as $sheet) {
                if ($sheet['kind'] !== $kind) {
                    continue;
                }
                foreach ($sheet['rows'] as $row) {
                    $fields = [];
                    foreach ($sheet['columns'] as $canonical => $colIndex) {
                        $fields[$canonical] = trim((string)($row['cells'][$colIndex] ?? ''));
                    }
                    $ref = 'Sheet "' . $sheet['sheet'] . '" row ' . $row['row'];
                    try {
                        if ($kind === 'staff') {
                            import_staff_row($pdo, $fields, $ref, $result);
                        } elseif ($kind === 'subjects') {
                            import_subject_row($pdo, $fields, $ref, $result);
                        } elseif ($kind === 'students') {
                            import_student_row($pdo, $fields, $ref, $result);
                        } else {
                            import_enrollment_row($pdo, $fields, $ref, $result);
                        }
                    } catch (PDOException $e) {
                        $code = (int)($e->errorInfo[1] ?? 0);
                        $reason = $code === 1062 ? 'a value conflicts with an existing record' : 'the database rejected the row';
                        $result['errors'][] = $ref . ': could not be saved (' . $reason . ').';
                    }
                }
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return $result;
}

/* ---------------------------------------------------------------- */
/* Header detection                                                   */
/* ---------------------------------------------------------------- */

function import_norm_header(string $header): string
{
    $header = preg_replace('/^\xEF\xBB\xBF/', '', $header);
    $header = strtolower(trim($header));
    return trim((string)preg_replace('/[^a-z0-9]+/', '_', $header), '_');
}

function import_kind_aliases(): array
{
    static $aliases = null;
    if ($aliases !== null) {
        return $aliases;
    }
    $subjectCode = ['subject_code', 'subjectcode', 'subj_code', 'subjcode', 'course_code', 'coursecode', 'code', 'subject_no'];
    $studentId = ['student_id', 'studentid', 'student_number', 'student_no', 'student_id_number', 'student_number_id', 'id_number', 'id_no', 'university_id', 'university_id_number', 'stud_id', 'stud_no', 'student', 'school_id'];
    $staffId = ['employee_id', 'employeeid', 'employee_no', 'employee_number', 'emp_id', 'emp_no', 'faculty_id', 'faculty_no', 'staff_id'];
    $names = ['full_name', 'fullname', 'complete_name'];
    $firstLast = ['first_name' => ['first_name', 'firstname', 'given_name'], 'last_name' => ['last_name', 'lastname', 'surname', 'family_name']];
    $contact = [
        'email' => ['email', 'e_mail', 'email_address', 'emailaddress'],
        'username' => ['username', 'user_name', 'login', 'login_name'],
        'password' => ['password', 'pass', 'default_password'],
        'status' => ['status', 'account_status'],
    ];
    $department = ['department', 'dept', 'college', 'department_name'];

    $aliases = [
        'staff' => [
            'employee_id' => $staffId,
            'full_name' => array_merge($names, ['name', 'employee_name', 'instructor_name', 'staff_name']),
        ] + $firstLast + $contact + [
            'department' => $department,
            'role' => ['role', 'account_type', 'account_role', 'user_role', 'position'],
        ],
        'subjects' => [
            'subject_code' => $subjectCode,
            'subject_name' => array_merge($names, ['subject_name', 'subjectname', 'subject_description', 'subject_title', 'subj_name', 'course_name', 'course_title', 'course_description', 'description', 'subject_title_name', 'name', 'subject']),
            'department' => $department,
            'schedule' => ['schedule', 'class_schedule', 'days', 'day'],
            'room' => ['room', 'classroom', 'room_number', 'venue'],
            'start_time' => ['start_time', 'start', 'class_start', 'time_start', 'starttime', 'from_time'],
            'end_time' => ['end_time', 'end', 'class_end', 'time_end', 'endtime', 'to_time'],
            'grace_minutes' => ['grace_minutes', 'grace_period', 'grace_period_minutes', 'grace', 'late_grace', 'grace_min'],
            'instructor' => ['instructor', 'instructor_name', 'teacher', 'professor', 'adviser', 'assigned_instructor', 'faculty'],
            'status' => ['status', 'subject_status'],
        ],
        'students' => [
            'student_id' => $studentId,
            'full_name' => array_merge($names, ['name', 'student_name', 'learner_name']),
        ] + $firstLast + $contact + [
            'program' => ['program', 'course', 'degree', 'program_course', 'course_program'],
            'year_level' => ['year_level', 'yearlevel', 'year', 'year_standing'],
            'section' => ['section', 'block', 'class_section'],
            'department' => $department,
            'rfid_uid' => ['rfid_uid', 'rfid', 'rfid_card', 'rfid_card_uid', 'rfid_number', 'rfid_no', 'rfid_tag', 'card_uid', 'card_id', 'card_no', 'card_number', 'tag_uid', 'uid', 'rfid_uid_number'],
            'subject_code' => ['subject_code', 'subj_code', 'subject'],
        ],
        'enrollments' => [
            'student_id' => $studentId,
            'subject_ref' => array_merge($subjectCode, ['subject', 'subject_name', 'course', 'course_name']),
        ],
    ];
    return $aliases;
}

function import_map_columns(array $headers, array $aliases): array
{
    $cols = [];
    foreach ($headers as $colIndex => $raw) {
        $h = import_norm_header((string)$raw);
        if ($h === '') {
            continue;
        }
        foreach ($aliases as $canonical => $list) {
            if (in_array($h, $list, true)) {
                if (!isset($cols[$canonical])) {
                    $cols[$canonical] = $colIndex;
                }
                break;
            }
        }
    }
    return $cols;
}

function import_classify_sheet(string $sheetName, array $headers): array
{
    $all = import_kind_aliases();
    $maps = [];
    foreach ($all as $kind => $aliases) {
        $maps[$kind] = import_map_columns($headers, $aliases);
    }

    $kind = null;
    if (isset($maps['staff']['employee_id']) && !isset($maps['students']['student_id'])) {
        $kind = 'staff';
    } elseif (isset($maps['subjects']['subject_code']) && isset($maps['subjects']['subject_name']) && !isset($maps['students']['student_id'])) {
        $kind = 'subjects';
    } elseif (
        isset($maps['enrollments']['student_id']) && isset($maps['enrollments']['subject_ref'])
        && !isset($maps['students']['full_name']) && !isset($maps['students']['first_name']) && !isset($maps['students']['rfid_uid'])
    ) {
        $kind = 'enrollments';
    } elseif (isset($maps['students']['student_id']) || isset($maps['students']['rfid_uid']) || isset($maps['students']['full_name'])) {
        $kind = 'students';
    } else {
        $lower = strtolower($sheetName);
        if (str_contains($lower, 'enroll') && isset($maps['enrollments']['student_id']) && isset($maps['enrollments']['subject_ref'])) {
            $kind = 'enrollments';
        } elseif (str_contains($lower, 'subject') && isset($maps['subjects']['subject_code'])) {
            $kind = 'subjects';
        } elseif (preg_match('/instructor|faculty|teacher|dean|staff/', $lower) && (isset($maps['staff']['full_name']) || isset($maps['staff']['employee_id']))) {
            $kind = 'staff';
        } elseif (str_contains($lower, 'student') && (isset($maps['students']['student_id']) || isset($maps['students']['full_name']) || isset($maps['students']['rfid_uid']))) {
            $kind = 'students';
        }
    }
    if ($kind === null) {
        return ['kind' => 'ignored', 'columns' => []];
    }
    return ['kind' => $kind, 'columns' => $maps[$kind]];
}

/* ---------------------------------------------------------------- */
/* Small helpers                                                      */
/* ---------------------------------------------------------------- */

function import_fetch_one(PDO $pdo, string $sql, array $params = []): ?array
{
    $q = $pdo->prepare($sql);
    $q->execute($params);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function import_value_taken(PDO $pdo, string $column, string $value, ?int $excludeId = null): bool
{
    if (!in_array($column, ['username', 'email', 'rfid_uid'], true)) {
        return false;
    }
    $sql = "SELECT id FROM users WHERE {$column} = ?";
    $params = [$value];
    if ($excludeId !== null && $excludeId > 0) {
        $sql .= ' AND id <> ?';
        $params[] = $excludeId;
    }
    $sql .= ' LIMIT 1';
    return import_fetch_one($pdo, $sql, $params) !== null;
}

function import_local_part(string $value): string
{
    $local = strtolower(trim($value));
    $local = preg_replace('/[^a-z0-9._-]+/', '', $local) ?? '';
    $local = trim($local, '._-');
    return $local !== '' ? $local : 'user' . substr(md5($value), 0, 8);
}

function import_unique_value(PDO $pdo, string $column, string $base, bool $isEmail = false): string
{
    if (!in_array($column, ['username', 'email'], true)) {
        return $base;
    }
    $candidate = $base;
    $n = 1;
    $q = $pdo->prepare("SELECT id FROM users WHERE {$column} = ? LIMIT 1");
    while (true) {
        $q->execute([$candidate]);
        if (!$q->fetchColumn()) {
            return $candidate;
        }
        $n++;
        if ($isEmail) {
            [$local, $domain] = explode('@', $base, 2);
            $candidate = $local . $n . '@' . $domain;
        } else {
            $candidate = $base . $n;
        }
    }
}

function import_normalize_status(string $value): ?string
{
    $value = strtolower(trim($value));
    return in_array($value, ['active', 'inactive'], true) ? $value : null;
}

function import_display_name(array $f, string $label, string $ref, array &$res): ?string
{
    $name = trim($f['full_name'] ?? '');
    if ($name === '') {
        $first = trim($f['first_name'] ?? '');
        $last = trim($f['last_name'] ?? '');
        $name = trim($first . ' ' . $last);
    }
    if ($name === '') {
        $res['errors'][] = $ref . ': ' . $label . ' is missing.';
        return null;
    }
    return $name;
}

function import_parse_time(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (is_numeric($raw)) {
        $n = (float)$raw;
        if ($n >= 0 && $n < 1) {
            $mins = ((int)round($n * 1440)) % 1440;
            return sprintf('%02d:%02d:00', intdiv($mins, 60), $mins % 60);
        }
        if ($n >= 1 && $n < 24 && floor($n) == $n) {
            return sprintf('%02d:00:00', (int)$n);
        }
        if ($n >= 1) {
            // Excel datetime serial: use the fractional (time) part.
            $frac = $n - floor($n);
            if ($frac > 0) {
                $mins = ((int)round($frac * 1440)) % 1440;
                return sprintf('%02d:%02d:00', intdiv($mins, 60), $mins % 60);
            }
        }
        return null;
    }
    $s = strtoupper(preg_replace('/\s+/', ' ', $raw) ?? $raw);
    $s = str_replace(['A.M.', 'P.M.'], ['AM', 'PM'], $s);
    $formats = ['H:i', 'H:i:s', 'G:i', 'G:i:s', 'g:i A', 'g:iA', 'h:i A', 'h:iA', 'g:i:s A', 'h:i:s A', 'g A', 'h A'];
    foreach ($formats as $format) {
        $d = DateTime::createFromFormat('!' . $format, $s);
        $errors = DateTime::getLastErrors();
        $clean = $errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);
        if ($d !== false && $clean) {
            return $d->format('H:i:s');
        }
    }
    return null;
}

/* ---------------------------------------------------------------- */
/* Row importers                                                      */
/* ---------------------------------------------------------------- */

function import_staff_row(PDO $pdo, array $f, string $ref, array &$res): void
{
    $employeeId = trim($f['employee_id'] ?? '');
    if ($employeeId === '') {
        $res['errors'][] = $ref . ': Employee ID is missing.';
        return;
    }
    $name = import_display_name($f, 'Full Name', $ref, $res);
    if ($name === null) {
        return;
    }
    $has = static fn(string $key): bool => array_key_exists($key, $f);
    $existing = import_fetch_one($pdo, "SELECT * FROM users WHERE role IN ('instructor','dean') AND employee_id = ? LIMIT 1", [$employeeId]);
    $id = $existing ? (int)$existing['id'] : null;

    $username = trim($f['username'] ?? '');
    if ($username !== '' && import_value_taken($pdo, 'username', $username, $id)) {
        $res['errors'][] = $ref . ': username "' . $username . '" is already used by another account.';
        return;
    }
    $email = trim($f['email'] ?? '');
    if ($email !== '') {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $res['errors'][] = $ref . ': email "' . $email . '" is not a valid email address.';
            return;
        }
        if (import_value_taken($pdo, 'email', $email, $id)) {
            $res['errors'][] = $ref . ': email "' . $email . '" is already used by another account.';
            return;
        }
    }
    $password = trim($f['password'] ?? '');
    $roleRaw = trim($f['role'] ?? '');
    $role = null;
    if ($roleRaw !== '') {
        $lower = strtolower($roleRaw);
        if (str_contains($lower, 'dean')) {
            $role = 'dean';
        } elseif (str_contains($lower, 'instructor') || str_contains($lower, 'faculty') || str_contains($lower, 'teacher') || str_contains($lower, 'prof')) {
            $role = 'instructor';
        } else {
            $res['warnings'][] = $ref . ': role "' . $roleRaw . '" is not recognised; saved as instructor.';
            $role = 'instructor';
        }
    }
    $status = import_normalize_status($f['status'] ?? '');

    if ($existing) {
        $sets = ['full_name = ?'];
        $params = [$name];
        if ($username !== '') {
            $sets[] = 'username = ?';
            $params[] = $username;
        }
        if ($email !== '') {
            $sets[] = 'email = ?';
            $params[] = $email;
        }
        if ($password !== '') {
            $sets[] = 'password_hash = ?';
            $params[] = password_hash($password, PASSWORD_DEFAULT);
        }
        if ($has('department')) {
            $sets[] = 'department = ?';
            $params[] = trim($f['department']);
        }
        if ($role !== null) {
            $sets[] = 'role = ?';
            $params[] = $role;
        }
        if ($status !== null) {
            $sets[] = 'status = ?';
            $params[] = $status;
        }
        $params[] = $id;
        $pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
        $res['entities']['staff']['updated']++;
        return;
    }

    $local = import_local_part($employeeId);
    $usernameFinal = $username !== '' ? $username : import_unique_value($pdo, 'username', $local);
    $emailFinal = $email !== '' ? $email : import_unique_value($pdo, 'email', $local . '@norsu.local', true);
    $hash = password_hash($password !== '' ? $password : LIBRARY_IMPORT_DEFAULT_PASSWORD, PASSWORD_DEFAULT);
    $pdo->prepare('INSERT INTO users (role, username, password_hash, full_name, email, employee_id, department, status) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$role ?? 'instructor', $usernameFinal, $hash, $name, $emailFinal, $employeeId, trim($f['department'] ?? ''), $status ?? 'active']);
    $res['entities']['staff']['added']++;
}

function import_student_row(PDO $pdo, array $f, string $ref, array &$res): void
{
    $studentId = trim($f['student_id'] ?? '');
    if ($studentId === '') {
        $res['errors'][] = $ref . ': Student ID is missing.';
        return;
    }
    $name = import_display_name($f, 'Full Name', $ref, $res);
    if ($name === null) {
        return;
    }
    $has = static fn(string $key): bool => array_key_exists($key, $f);
    $existing = import_fetch_one($pdo, "SELECT * FROM users WHERE role = 'student' AND student_id = ? LIMIT 1", [$studentId]);
    $id = $existing ? (int)$existing['id'] : null;

    $username = trim($f['username'] ?? '');
    if ($username !== '' && import_value_taken($pdo, 'username', $username, $id)) {
        $res['errors'][] = $ref . ': username "' . $username . '" is already used by another account.';
        return;
    }
    $email = trim($f['email'] ?? '');
    if ($email !== '') {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $res['errors'][] = $ref . ': email "' . $email . '" is not a valid email address.';
            return;
        }
        if (import_value_taken($pdo, 'email', $email, $id)) {
            $res['errors'][] = $ref . ': email "' . $email . '" is already used by another account.';
            return;
        }
    }
    $password = trim($f['password'] ?? '');
    $status = import_normalize_status($f['status'] ?? '');

    $rfidRaw = trim($f['rfid_uid'] ?? '');
    // Normalise to uppercase hex with no separators so it matches what the RC522 reader sends.
    $rfid = strtoupper((string)preg_replace('/[^0-9A-Fa-f]/', '', $rfidRaw));
    if ($rfidRaw !== '' && $rfid === '') {
        $res['warnings'][] = $ref . ': RFID UID "' . $rfidRaw . '" is not valid hex; card not updated.';
    }
    if ($rfid !== '' && import_value_taken($pdo, 'rfid_uid', $rfid, $id)) {
        $res['warnings'][] = $ref . ': RFID UID "' . $rfid . '" is already assigned to another student; card not updated.';
        $rfid = '';
    }

    $extraSubject = $has('subject_code') ? trim($f['subject_code']) : '';

    if ($existing) {
        $sets = ['full_name = ?'];
        $params = [$name];
        if ($username !== '') {
            $sets[] = 'username = ?';
            $params[] = $username;
        }
        if ($email !== '') {
            $sets[] = 'email = ?';
            $params[] = $email;
        }
        if ($password !== '') {
            $sets[] = 'password_hash = ?';
            $params[] = password_hash($password, PASSWORD_DEFAULT);
        }
        foreach (['department', 'program', 'year_level', 'section'] as $column) {
            if ($has($column)) {
                $sets[] = $column . ' = ?';
                $params[] = trim($f[$column]);
            }
        }
        if ($rfid !== '') {
            $sets[] = 'rfid_uid = ?';
            $params[] = $rfid;
        }
        if ($status !== null) {
            $sets[] = 'status = ?';
            $params[] = $status;
        }
        $params[] = $id;
        $pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
        $res['entities']['students']['updated']++;
    } else {
        $local = import_local_part($studentId);
        $usernameFinal = $username !== '' ? $username : import_unique_value($pdo, 'username', $local);
        $emailFinal = $email !== '' ? $email : import_unique_value($pdo, 'email', $local . '@norsu.local', true);
        $hash = password_hash($password !== '' ? $password : LIBRARY_IMPORT_DEFAULT_PASSWORD, PASSWORD_DEFAULT);
        $pdo->prepare('INSERT INTO users (role, username, password_hash, full_name, email, student_id, department, program, year_level, section, rfid_uid, status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([
                'student', $usernameFinal, $hash, $name, $emailFinal, $studentId,
                trim($f['department'] ?? ''), trim($f['program'] ?? ''), trim($f['year_level'] ?? ''), trim($f['section'] ?? ''),
                $rfid !== '' ? $rfid : null, $status ?? 'active',
            ]);
        $res['entities']['students']['added']++;
    }

    if ($extraSubject !== '') {
        import_enroll_pair($pdo, $studentId, $extraSubject, $ref, $res, true);
    }
}

function import_resolve_instructor(PDO $pdo, string $value): ?int
{
    $q = $pdo->prepare("SELECT id FROM users WHERE role IN ('instructor','dean') AND (employee_id = ? OR username = ? OR email = ? OR full_name = ?) LIMIT 1");
    $q->execute([$value, $value, $value, $value]);
    $id = $q->fetchColumn();
    return $id ? (int)$id : null;
}

function import_subject_row(PDO $pdo, array $f, string $ref, array &$res): void
{
    $code = trim($f['subject_code'] ?? '');
    $name = trim($f['subject_name'] ?? '');
    if ($code === '') {
        $res['errors'][] = $ref . ': Subject Code is missing.';
        return;
    }
    if ($name === '') {
        $res['errors'][] = $ref . ': Subject Name is missing.';
        return;
    }
    $has = static fn(string $key): bool => array_key_exists($key, $f);
    $existing = import_fetch_one($pdo, 'SELECT * FROM subjects WHERE subject_code = ? LIMIT 1', [$code]);
    $id = $existing ? (int)$existing['id'] : null;

    $sets = [];
    $params = [];
    $warn = static function (string $message) use (&$res, $ref): void {
        $res['warnings'][] = $ref . ': ' . $message;
    };

    // Times: blank clears, invalid keeps the existing value (or empty on insert) with a warning.
    $setStart = false;
    $start = null;
    if ($has('start_time')) {
        $raw = trim($f['start_time']);
        if ($raw === '') {
            $setStart = true;
            $start = null;
        } else {
            $parsed = import_parse_time($raw);
            if ($parsed === null) {
                $warn('start time "' . $raw . '" is not valid; left ' . ($existing ? 'unchanged' : 'empty') . '.');
            } else {
                $setStart = true;
                $start = $parsed;
            }
        }
    }
    $setEnd = false;
    $end = null;
    if ($has('end_time')) {
        $raw = trim($f['end_time']);
        if ($raw === '') {
            $setEnd = true;
            $end = null;
        } else {
            $parsed = import_parse_time($raw);
            if ($parsed === null) {
                $warn('end time "' . $raw . '" is not valid; left ' . ($existing ? 'unchanged' : 'empty') . '.');
            } else {
                $setEnd = true;
                $end = $parsed;
            }
        }
    }

    $setGrace = false;
    $grace = 15;
    if ($has('grace_minutes')) {
        $raw = trim($f['grace_minutes']);
        if ($raw === '') {
            if (!$existing) {
                $setGrace = true;
                $grace = 15;
            }
        } elseif (is_numeric($raw)) {
            $setGrace = true;
            $grace = max(0, min(255, (int)$raw));
        } else {
            $warn('grace period "' . $raw . '" is not a number; left ' . ($existing ? 'unchanged' : 'at 15 minutes') . '.');
            if (!$existing) {
                $setGrace = true;
                $grace = 15;
            }
        }
    }

    $setInstructor = false;
    $instructorId = null;
    if ($has('instructor')) {
        $raw = trim($f['instructor']);
        if ($raw === '') {
            $setInstructor = true;
            $instructorId = null;
        } else {
            $resolved = import_resolve_instructor($pdo, $raw);
            if ($resolved === null) {
                $warn('instructor "' . $raw . '" was not found in staff accounts; left ' . ($existing ? 'unchanged' : 'unassigned') . '.');
            } else {
                $setInstructor = true;
                $instructorId = $resolved;
            }
        }
    }
    $status = import_normalize_status($f['status'] ?? '');

    if ($existing) {
        $sets[] = 'subject_name = ?';
        $params[] = $name;
        foreach (['department', 'schedule', 'room'] as $column) {
            if ($has($column)) {
                $sets[] = $column . ' = ?';
                $params[] = trim($f[$column]);
            }
        }
        if ($setStart) {
            $sets[] = 'start_time = ?';
            $params[] = $start;
        }
        if ($setEnd) {
            $sets[] = 'end_time = ?';
            $params[] = $end;
        }
        if ($setGrace) {
            $sets[] = 'grace_minutes = ?';
            $params[] = $grace;
        }
        if ($setInstructor) {
            $sets[] = 'instructor_id = ?';
            $params[] = $instructorId;
        }
        if ($status !== null) {
            $sets[] = 'status = ?';
            $params[] = $status;
        }
        $params[] = $id;
        $pdo->prepare('UPDATE subjects SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
        $res['entities']['subjects']['updated']++;
        return;
    }

    $pdo->prepare('INSERT INTO subjects (subject_code, subject_name, department, schedule, start_time, end_time, grace_minutes, room, instructor_id, status) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([
            $code, $name, trim($f['department'] ?? ''), trim($f['schedule'] ?? ''),
            $setStart ? $start : null, $setEnd ? $end : null, $setGrace ? $grace : 15,
            trim($f['room'] ?? ''), $setInstructor ? $instructorId : null, $status ?? 'active',
        ]);
    $res['entities']['subjects']['added']++;
}

function import_enroll_pair(PDO $pdo, string $studentNo, string $subjectRef, string $ref, array &$res, bool $warnOnly = false): void
{
    $problem = null;
    $student = import_fetch_one($pdo, "SELECT id FROM users WHERE role = 'student' AND student_id = ? LIMIT 1", [$studentNo]);
    $subject = null;
    if (!$student) {
        $problem = ': student "' . $studentNo . '" was not found; not enrolled.';
    } else {
        $subject = import_fetch_one($pdo, 'SELECT id FROM subjects WHERE subject_code = ? LIMIT 1', [$subjectRef]);
        if (!$subject) {
            $subject = import_fetch_one($pdo, 'SELECT id FROM subjects WHERE subject_name = ? LIMIT 1', [$subjectRef]);
        }
        if (!$subject) {
            $problem = ': subject "' . $subjectRef . '" was not found; not enrolled.';
        }
    }
    if ($problem !== null) {
        if ($warnOnly) {
            $res['warnings'][] = $ref . $problem;
        } else {
            $res['errors'][] = $ref . $problem;
        }
        return;
    }
    $exists = import_fetch_one($pdo, 'SELECT id FROM enrollments WHERE student_id = ? AND subject_id = ? LIMIT 1', [(int)$student['id'], (int)$subject['id']]);
    if ($exists) {
        return;
    }
    $pdo->prepare('INSERT INTO enrollments (student_id, subject_id) VALUES (?, ?)')->execute([(int)$student['id'], (int)$subject['id']]);
    $res['entities']['enrollments']['added']++;
}

function import_enrollment_row(PDO $pdo, array $f, string $ref, array &$res): void
{
    $studentNo = trim($f['student_id'] ?? '');
    $subjectRef = trim($f['subject_ref'] ?? '');
    if ($studentNo === '') {
        $res['errors'][] = $ref . ': Student ID is missing.';
        return;
    }
    if ($subjectRef === '') {
        $res['errors'][] = $ref . ': Subject is missing.';
        return;
    }
    import_enroll_pair($pdo, $studentNo, $subjectRef, $ref, $res, false);
}

/* ---------------------------------------------------------------- */
/* Flashdrive detection + import                                      */
/* ---------------------------------------------------------------- */

/**
 * Removable drives currently mounted. On Windows the removable-drive probe is
 * cached in the session until the set of present drive letters changes, so
 * frequent polling stays cheap.
 *
 * @return string[] drive roots such as "E:" (Windows) or "/Volumes/USB" (macOS/Linux)
 */
function flashdrive_removable_drives(bool $useCache = true): array
{
    if (PHP_OS_FAMILY !== 'Windows') {
        $drives = [];
        foreach (['/Volumes', '/media', '/run/media'] as $base) {
            if (!is_dir($base)) {
                continue;
            }
            foreach (scandir($base) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $base . '/' . $entry;
                if (is_dir($path)) {
                    $drives[] = $path;
                }
            }
        }
        return $drives;
    }

    $present = [];
    foreach (range('D', 'Z') as $letter) {
        if (is_dir($letter . ':\\')) {
            $present[] = $letter;
        }
    }
    $key = implode(',', $present);
    $sessionActive = session_status() === PHP_SESSION_ACTIVE;
    if ($useCache && $sessionActive && isset($_SESSION['flashdrive_probe']) && ($_SESSION['flashdrive_probe']['key'] ?? null) === $key) {
        $letters = $_SESSION['flashdrive_probe']['removable'] ?? [];
        return array_map(static fn(string $letter): string => $letter . ':', $letters);
    }

    $removable = [];
    if ($present && function_exists('shell_exec')) {
        $cmd = 'powershell -NoProfile -Command "[System.IO.DriveInfo]::GetDrives() | Where-Object { $_.DriveType -eq ([System.IO.DriveType]::Removable) -and $_.IsReady } | ForEach-Object { $_.Name }"';
        $out = @shell_exec($cmd);
        if (is_string($out) && preg_match_all('/([A-Z]):/i', $out, $m)) {
            $removable = array_values(array_unique(array_map('strtoupper', $m[1])));
            $removable = array_values(array_intersect($removable, $present));
        }
    }
    if ($sessionActive) {
        $_SESSION['flashdrive_probe'] = ['key' => $key, 'removable' => $removable];
    }
    return array_map(static fn(string $letter): string => $letter . ':', $removable);
}

/**
 * Excel workbooks found in the root of removable drives (newest first).
 *
 * @param string[]|null $drives override for tests
 * @return array<int, array{drive:string,file:string,name:string,mtime:int,size:int}>
 */
function flashdrive_workbook_files(?array $drives = null): array
{
    $drives = $drives ?? flashdrive_removable_drives();
    $files = [];
    foreach ($drives as $drive) {
        $root = rtrim($drive, '/\\') . (PHP_OS_FAMILY === 'Windows' ? '\\' : '/');
        if (!is_dir($root)) {
            continue;
        }
        foreach (scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '~$')) {
                continue;
            }
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (!in_array($ext, ['xlsx', 'xlsm'], true)) {
                continue;
            }
            $full = $root . $entry;
            if (!is_file($full)) {
                continue;
            }
            $files[] = [
                'drive' => rtrim($drive, '/\\'),
                'file' => $full,
                'name' => $entry,
                'mtime' => (int)@filemtime($full),
                'size' => (int)@filesize($full),
            ];
        }
    }
    usort($files, static function (array $a, array $b): int {
        return $b['mtime'] <=> $a['mtime'] ?: strcmp($a['name'], $b['name']);
    });
    return $files;
}

/**
 * Detects a flashdrive workbook and imports it. Skips re-importing the same
 * workbook content in the same session unless $force is true.
 */
function flashdrive_import(PDO $pdo, bool $force = false): array
{
    $files = flashdrive_workbook_files();
    if (!$files) {
        return ['detected' => false, 'message' => 'No flashdrive with an Excel workbook (.xlsx) was found.'];
    }
    $file = $files[0];
    $fingerprint = @md5_file($file['file']) ?: ($file['file'] . '|' . $file['mtime'] . '|' . $file['size']);
    $sessionActive = session_status() === PHP_SESSION_ACTIVE;
    $last = $sessionActive ? ($_SESSION['flashdrive_imported'] ?? null) : null;

    if (!$force && is_array($last) && ($last['fingerprint'] ?? null) === $fingerprint) {
        return [
            'detected' => true,
            'skipped' => true,
            'drive' => $file['drive'],
            'file' => $file['name'],
            'imported_at' => $last['imported_at'] ?? null,
            'result' => $last['result'] ?? null,
        ];
    }

    $result = library_import_workbook($pdo, $file['file'], $file['name']);
    $payload = [
        'fingerprint' => $fingerprint,
        'imported_at' => date('c'),
        'drive' => $file['drive'],
        'file' => $file['name'],
        'result' => $result,
    ];
    if ($sessionActive) {
        $_SESSION['flashdrive_imported'] = $payload;
    }
    return [
        'detected' => true,
        'skipped' => false,
        'drive' => $file['drive'],
        'file' => $file['name'],
        'imported_at' => $payload['imported_at'],
        'result' => $result,
    ];
}
