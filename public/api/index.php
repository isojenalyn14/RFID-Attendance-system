<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/app.php';

function respond(array $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function body(): array {
    $raw = file_get_contents('php://input');
    $json = json_decode($raw ?: '', true);
    return is_array($json) ? $json : $_POST;
}
function require_login(): array {
    if (empty($_SESSION['user'])) respond(['success'=>false,'message'=>'Please log in first.'], 401);
    return $_SESSION['user'];
}
function require_role(array $roles): array {
    $user = require_login();
    if (!in_array($user['role'], $roles, true)) respond(['success'=>false,'message'=>'You are not allowed to perform this action.'], 403);
    return $user;
}
function clean_string($value, int $max = 190): string {
    $value = trim((string)$value);
    return function_exists('mb_substr') ? mb_substr($value, 0, $max, 'UTF-8') : substr($value, 0, $max);
}
// Card UIDs are stored/compared as uppercase hex with no spaces or separators (e.g. A1B2C3D4),
// which is exactly what the Arduino RC522 reader prints.
function normalize_rfid_uid($value): string {
    $value = strtoupper(trim((string)$value));
    return (string)preg_replace('/[^0-9A-F]/', '', $value);
}
function user_payload(array $row): array {
    return [
        'id'=>(int)$row['id'], 'role'=>$row['role'], 'username'=>$row['username'],
        'full_name'=>$row['full_name'], 'email'=>$row['email'],
        'student_id'=>$row['student_id'] ?? null, 'employee_id'=>$row['employee_id'] ?? null,
        'department'=>$row['department'] ?? null, 'program'=>$row['program'] ?? null,
        'year_level'=>$row['year_level'] ?? null, 'section'=>$row['section'] ?? null,
    ];
}

$action = $_GET['action'] ?? '';
$input = body();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    switch ($action) {
        case 'register':
            if ($method !== 'POST') respond(['success'=>false,'message'=>'POST required.'],405);
            $role = clean_string($input['role'] ?? '');
            if (!in_array($role, ['student','instructor','dean'], true)) respond(['success'=>false,'message'=>'Invalid account role.'],422);
            if ($role === 'dean' && !hash_equals(DEAN_REGISTRATION_CODE, (string)($input['registration_code'] ?? ''))) {
                respond(['success'=>false,'message'=>'Invalid dean authorization code. Contact the system administrator.'],403);
            }
            $name = clean_string($input['full_name'] ?? $input['fullname'] ?? '');
            $username = clean_string($input['username'] ?? '');
            $email = clean_string($input['email'] ?? '');
            $password = (string)($input['password'] ?? '');
            $confirm = (string)($input['confirm'] ?? $input['confirm_password'] ?? '');
            if ($name === '' || $username === '' || !filter_var($email,FILTER_VALIDATE_EMAIL)) respond(['success'=>false,'message'=>'Please complete all required fields with a valid email.'],422);
            if (strlen($password) < 8) respond(['success'=>false,'message'=>'Password must contain at least 8 characters.'],422);
            if ($password !== $confirm) respond(['success'=>false,'message'=>'Passwords do not match.'],422);
            $studentId = $role === 'student' ? clean_string($input['student_id'] ?? $input['studentid'] ?? '') : null;
            $employeeId = $role === 'instructor' || $role === 'dean' ? clean_string($input['employee_id'] ?? $input['employeeid'] ?? '') : null;
            if ($role === 'student' && $studentId === '') respond(['success'=>false,'message'=>'Student ID is required.'],422);
            if ($role !== 'student' && $employeeId === '') respond(['success'=>false,'message'=>'Employee ID is required.'],422);
            $stmt = $pdo->prepare('INSERT INTO users (role,username,password_hash,full_name,email,student_id,employee_id,department,program,year_level,section) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
            try {
                $stmt->execute([$role,$username,password_hash($password,PASSWORD_DEFAULT),$name,$email,$studentId,$employeeId,
                    clean_string($input['department'] ?? ''), clean_string($input['program'] ?? $input['course'] ?? ''),
                    clean_string($input['year_level'] ?? $input['year'] ?? ''), clean_string($input['section'] ?? '')]);
            } catch (PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) === 1062) respond(['success'=>false,'message'=>'Username, email, student ID, or employee ID is already registered.'],409);
                throw $e;
            }
            respond(['success'=>true,'message'=>'Registration successful. You can now log in.']);
        case 'login':
            if ($method !== 'POST') respond(['success'=>false,'message'=>'POST required.'],405);
            $role = clean_string($input['role'] ?? '');
            $username = clean_string($input['username'] ?? '');
            $stmt = $pdo->prepare('SELECT * FROM users WHERE username = ? AND status = "active" LIMIT 1');
            $stmt->execute([$username]); $row = $stmt->fetch();
            if (!$row || !password_verify((string)($input['password'] ?? ''),$row['password_hash']) || ($role && $row['role'] !== $role)) {
                respond(['success'=>false,'message'=>'Invalid username, password, or account type.'],401);
            }
            session_regenerate_id(true);
            $_SESSION['user'] = user_payload($row);
            respond(['success'=>true,'message'=>'Login successful.','user'=>$_SESSION['user'],'redirect'=>[
                'student'=>'/student/dashboard.html','instructor'=>'/instructor/dashboard.html','dean'=>'/dean/dashboard.html'
            ][$row['role']]]);
        case 'logout':
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $p = session_get_cookie_params();
                setcookie(session_name(),'',time()-42000,$p['path'],$p['domain'],$p['secure'],$p['httponly']);
            }
            session_destroy();
            respond(['success'=>true,'message'=>'Logged out.']);
        case 'me':
            $u = require_login();
            respond(['success'=>true,'user'=>$u]);

        case 'dashboard':
            $u = require_login();
            if ($u['role']==='student') {
                $q=$pdo->prepare('SELECT COUNT(*) total, SUM(status="present") present, SUM(status="late") late, SUM(status="absent") absent FROM attendance WHERE student_id=?');
                $q->execute([$u['id']]); $stats=$q->fetch();
                $q=$pdo->prepare('SELECT a.attendance_date,a.time_in,a.status,s.subject_code,s.subject_name FROM attendance a JOIN subjects s ON s.id=a.subject_id WHERE a.student_id=? ORDER BY a.attendance_date DESC,a.id DESC LIMIT 8');
                $q->execute([$u['id']]); $recent=$q->fetchAll();
                $sq=$pdo->prepare('SELECT COUNT(*) FROM enrollments WHERE student_id=?'); $sq->execute([$u['id']]);
                $stats['subjects']=(int)$sq->fetchColumn();
                respond(['success'=>true,'stats'=>$stats,'recent'=>$recent]);
            }
            if ($u['role']==='instructor') {
                $q=$pdo->prepare('SELECT COUNT(*) FROM subjects WHERE instructor_id=?');$q->execute([$u['id']]);$subjects=(int)$q->fetchColumn();
                $q=$pdo->prepare('SELECT COUNT(*) FROM attendance a JOIN subjects s ON s.id=a.subject_id WHERE s.instructor_id=? AND a.attendance_date=CURDATE() AND a.status IN ("present","late")');$q->execute([$u['id']]);$present=(int)$q->fetchColumn();
                $q=$pdo->prepare('SELECT COUNT(*) FROM attendance a JOIN subjects s ON s.id=a.subject_id WHERE s.instructor_id=? AND a.attendance_date=CURDATE() AND a.status="absent"');$q->execute([$u['id']]);$absent=(int)$q->fetchColumn();
                $q=$pdo->prepare('SELECT a.attendance_date,s.id subject_id,s.subject_code,s.subject_name,SUM(a.status IN ("present","late")) present,SUM(a.status="absent") absent FROM attendance a JOIN subjects s ON s.id=a.subject_id WHERE s.instructor_id=? GROUP BY a.attendance_date,s.id ORDER BY a.attendance_date DESC LIMIT 8');
                $q->execute([$u['id']]); $recent=$q->fetchAll();
                $q=$pdo->prepare('SELECT COUNT(DISTINCT subject_id) FROM attendance WHERE attendance_date=CURDATE() AND subject_id IN (SELECT id FROM subjects WHERE instructor_id=?)');$q->execute([$u['id']]);$sessionsToday=(int)$q->fetchColumn();
                respond(['success'=>true,'stats'=>['subjects'=>$subjects,'present_today'=>$present,'absent_today'=>$absent,'sessions_today'=>$sessionsToday],'recent'=>$recent]);
            }
            require_role(['dean']);
            $stats=[];
            $stats['students']=(int)$pdo->query('SELECT COUNT(*) FROM users WHERE role="student"')->fetchColumn();
            $stats['instructors']=(int)$pdo->query('SELECT COUNT(*) FROM users WHERE role="instructor"')->fetchColumn();
            $stats['subjects']=(int)$pdo->query('SELECT COUNT(*) FROM subjects')->fetchColumn();
            $stats['attendance_today']=(int)$pdo->query('SELECT COUNT(*) FROM attendance WHERE attendance_date=CURDATE() AND status IN ("present","late")')->fetchColumn();
            $stats['students']=(int)$pdo->query('SELECT COUNT(*) FROM users WHERE role="student"')->fetchColumn();
            $stats['absence_alerts']=(int)$pdo->query('SELECT COUNT(*) FROM (SELECT student_id,subject_id,COUNT(*) c FROM attendance WHERE status="absent" AND attendance_date>=DATE_SUB(CURDATE(),INTERVAL 30 DAY) GROUP BY student_id,subject_id HAVING c>=2) x')->fetchColumn();
            $recent=$pdo->query('SELECT a.attendance_date,s.subject_code,u.full_name instructor_name,SUM(a.status IN ("present","late")) present FROM attendance a JOIN subjects s ON s.id=a.subject_id LEFT JOIN users u ON u.id=s.instructor_id GROUP BY a.attendance_date,s.id,u.full_name ORDER BY a.attendance_date DESC LIMIT 8')->fetchAll();
            respond(['success'=>true,'stats'=>$stats,'recent'=>$recent]);

        case 'subjects':
            $u=require_login();
            if ($method==='GET') {
                if ($u['role']==='student') {
                    $q=$pdo->prepare('SELECT s.*,u.full_name instructor_name FROM enrollments e JOIN subjects s ON s.id=e.subject_id LEFT JOIN users u ON u.id=s.instructor_id WHERE e.student_id=? AND s.status="active" ORDER BY s.subject_code');
                    $q->execute([$u['id']]); $rows=$q->fetchAll();
                } elseif ($u['role']==='instructor') {
                    $q=$pdo->prepare('SELECT s.*,u.full_name instructor_name FROM subjects s LEFT JOIN users u ON u.id=s.instructor_id WHERE s.instructor_id=? ORDER BY s.subject_code');
                    $q->execute([$u['id']]); $rows=$q->fetchAll();
                } else {
                    $rows=$pdo->query('SELECT s.*,u.full_name instructor_name FROM subjects s LEFT JOIN users u ON u.id=s.instructor_id ORDER BY s.subject_code')->fetchAll();
                }
                respond(['success'=>true,'subjects'=>$rows]);
            }
            if ($method==='POST') {
                $u=require_role(['dean','instructor']);
                $code=clean_string($input['subject_code']??'');$name=clean_string($input['subject_name']??'');
                if(!$code||!$name) respond(['success'=>false,'message'=>'Subject code and name are required.'],422);
                $owner = $u['role'] === 'instructor' ? $u['id'] : ((int)($input['instructor_id'] ?? 0) ?: null);
                $q=$pdo->prepare('INSERT INTO subjects(subject_code,subject_name,department,schedule,start_time,end_time,grace_minutes,instructor_id,room) VALUES(?,?,?,?,?,?,?,?,?)');
                $q->execute([$code,$name,clean_string($input['department']??''),clean_string($input['schedule']??''),$input['start_time']?:null,$input['end_time']?:null,(int)($input['grace_minutes']??15),$owner,clean_string($input['room']??'')]);
                respond(['success'=>true,'message'=>'Subject saved.','id'=>(int)$pdo->lastInsertId()],201);
            }
            if ($method==='DELETE') {
                require_role(['dean']);$id=(int)($_GET['id']??0);$q=$pdo->prepare('DELETE FROM subjects WHERE id=?');$q->execute([$id]);respond(['success'=>true,'message'=>'Subject deleted.']);
            }
            respond(['success'=>false,'message'=>'Method not allowed.'],405);

        case 'attendance':
            $deviceRequest = $method === 'POST' && !empty($input['card_uid']) &&
                hash_equals(RFID_DEVICE_API_KEY, (string)($_SERVER['HTTP_X_RFID_KEY'] ?? ''));
            $u = $deviceRequest ? ['role'=>'rfid_device','id'=>0] : require_login();
            if ($method==='GET') {
                $studentId=$u['role']==='student'?$u['id']:(int)($_GET['student_id']??0);
                $sql='SELECT a.*,s.subject_code,s.subject_name,st.full_name student_name FROM attendance a JOIN subjects s ON s.id=a.subject_id JOIN users st ON st.id=a.student_id WHERE 1=1';
                $params=[];
                if($u['role']==='student'){$sql.=' AND a.student_id=?';$params[]=$studentId;}
                elseif($u['role']==='instructor'){$sql.=' AND s.instructor_id=?';$params[]=$u['id'];}
                if(!empty($_GET['subject_id'])){$sql.=' AND a.subject_id=?';$params[]=(int)$_GET['subject_id'];}
                $sql.=' ORDER BY a.attendance_date DESC,a.id DESC LIMIT 500';
                $q=$pdo->prepare($sql);$q->execute($params);respond(['success'=>true,'attendance'=>$q->fetchAll()]);
            }
            if ($method==='POST') {
                $card=normalize_rfid_uid($input['card_uid']??'');$studentId=(int)($input['student_id']??0);
                if(!empty($input['student_number'])){$q=$pdo->prepare('SELECT id FROM users WHERE student_id=? AND role="student" AND status="active"');$q->execute([clean_string($input['student_number'],60)]);$studentId=(int)$q->fetchColumn();}
                if($card!==''){$q=$pdo->prepare('SELECT id FROM users WHERE rfid_uid IS NOT NULL AND rfid_uid<>"" AND UPPER(REPLACE(REPLACE(REPLACE(REPLACE(rfid_uid," ",""),":",""),"-",""),"_",""))=? AND role="student" AND status="active" LIMIT 1');$q->execute([$card]);$studentId=(int)$q->fetchColumn();}
                if(!$studentId) respond(['success'=>false,'message'=>'Unknown RFID card or student.'],404);
                $subjectId=(int)($input['subject_id']??0);
                $q=$pdo->prepare('SELECT * FROM subjects WHERE id=? AND status="active"');$q->execute([$subjectId]);$subject=$q->fetch();
                if(!$subject) respond(['success'=>false,'message'=>'Subject not found.'],404);
                if($u['role']==='instructor' && (int)$subject['instructor_id']!==$u['id']) respond(['success'=>false,'message'=>'This subject is not assigned to your account.'],403);
                $enrolled=$pdo->prepare('SELECT id FROM enrollments WHERE student_id=? AND subject_id=?');$enrolled->execute([$studentId,$subjectId]);
                if(!$enrolled->fetchColumn()) respond(['success'=>false,'message'=>'This student is not enrolled in the selected subject.'],422);
                if($u['role']==='rfid_device' && !$deviceRequest) respond(['success'=>false,'message'=>'Invalid RFID device key.'],403);
                if(!in_array($u['role'],['instructor','dean','rfid_device'],true) && $card==='') respond(['success'=>false,'message'=>'Not authorized.'],403);
                $now=new DateTimeImmutable('now');$status='present';
                if($subject['start_time']) {
                    $start=new DateTimeImmutable($now->format('Y-m-d').' '.$subject['start_time']);
                    if($now > $start->modify('+'.(int)$subject['grace_minutes'].' minutes')) $status='late';
                }
                $source = $card !== '' ? 'rfid' : 'manual';
                $q=$pdo->prepare('INSERT INTO attendance(student_id,subject_id,attendance_date,time_in,status,source) VALUES(?,?,CURDATE(),CURTIME(),?,?) ON DUPLICATE KEY UPDATE status=IF(time_in IS NULL,VALUES(status),status),time_in=COALESCE(time_in,CURTIME()),source=VALUES(source)');
                $q->execute([$studentId,$subjectId,$status,$source]);
                $already=((int)$q->rowCount()===0);
                $q=$pdo->prepare('SELECT attendance_date,time_in,status FROM attendance WHERE student_id=? AND subject_id=? AND attendance_date=CURDATE()');
                $q->execute([$studentId,$subjectId]);$saved=$q->fetch()?:null;
                $q=$pdo->prepare('SELECT full_name,student_id FROM users WHERE id=?');$q->execute([$studentId]);$student=$q->fetch()?:null;
                respond(['success'=>true,'message'=>'Attendance recorded.','status'=>$saved['status']??$status,'already_recorded'=>$already,
                    'student_id'=>$studentId,'student_name'=>$student['full_name']??'','student_number'=>$student['student_id']??'',
                    'subject_id'=>$subjectId,'subject_code'=>$subject['subject_code'],'subject_name'=>$subject['subject_name'],
                    'attendance_date'=>$saved['attendance_date']??$now->format('Y-m-d'),'time_in'=>$saved['time_in']??null]);
            }
            respond(['success'=>false,'message'=>'Method not allowed.'],405);

        case 'enroll':
            require_role(['dean','instructor']);
            $studentId=(int)($input['student_id']??0);
            if(!empty($input['student_number'])){$q=$pdo->prepare('SELECT id FROM users WHERE student_id=? AND role="student"');$q->execute([clean_string($input['student_number'],60)]);$studentId=(int)$q->fetchColumn();}
            $subjectId=(int)($input['subject_id']??0);
            if(!$studentId || !$subjectId) respond(['success'=>false,'message'=>'A valid student and subject are required.'],422);
            $check=$pdo->prepare('SELECT id,instructor_id FROM subjects WHERE id=?');$check->execute([$subjectId]);$sub=$check->fetch();
            if(!$sub) respond(['success'=>false,'message'=>'Subject not found.'],404);
            $actor=require_login();
            if($actor['role']==='instructor' && (int)$sub['instructor_id']!==$actor['id']) respond(['success'=>false,'message'=>'This subject is not assigned to your account.'],403);
            $q=$pdo->prepare('INSERT IGNORE INTO enrollments(student_id,subject_id) VALUES(?,?)');$q->execute([$studentId,$subjectId]);
            respond(['success'=>true,'message'=>'Student enrolled.']);

        case 'mark-absent':
            $u=require_role(['dean','instructor']);
            if ($method!=='POST') respond(['success'=>false,'message'=>'POST required.'],405);
            $subjectId=(int)($input['subject_id']??0);
            $date=clean_string($input['attendance_date']??date('Y-m-d'),10);
            $q=$pdo->prepare('SELECT id,instructor_id FROM subjects WHERE id=? AND status="active"'); $q->execute([$subjectId]); $subject=$q->fetch();
            if(!$subject) respond(['success'=>false,'message'=>'Subject not found.'],404);
            if($u['role']==='instructor' && (int)$subject['instructor_id']!==$u['id']) respond(['success'=>false,'message'=>'This subject is not assigned to your account.'],403);
            $q=$pdo->prepare('INSERT IGNORE INTO attendance(student_id,subject_id,attendance_date,status,source,remarks) SELECT e.student_id,e.subject_id,?,"absent","manual","Marked absent by instructor" FROM enrollments e WHERE e.subject_id=?');
            $q->execute([$date,$subjectId]);
            respond(['success'=>true,'message'=>'Absent status saved for enrolled students.','affected'=>$q->rowCount()]);

        case 'students':
            $u=require_role(['dean','instructor']);
            $subjectId=(int)($_GET['subject_id']??0);
            if ($u['role']==='instructor') {
                if ($subjectId) {
                    $check=$pdo->prepare('SELECT id FROM subjects WHERE id=? AND instructor_id=?'); $check->execute([$subjectId,$u['id']]);
                    if (!$check->fetchColumn()) respond(['success'=>false,'message'=>'Subject is not assigned to your account.'],403);
                    $q=$pdo->prepare('SELECT u.id,u.full_name,u.email,u.student_id,u.program,u.year_level,u.section,u.status FROM enrollments e JOIN users u ON u.id=e.student_id WHERE e.subject_id=? ORDER BY u.full_name');
                    $q->execute([$subjectId]); $rows=$q->fetchAll();
                } else {
                    $q=$pdo->prepare('SELECT DISTINCT u.id,u.full_name,u.email,u.student_id,u.program,u.year_level,u.section,u.status FROM enrollments e JOIN users u ON u.id=e.student_id JOIN subjects s ON s.id=e.subject_id WHERE s.instructor_id=? ORDER BY u.full_name');
                    $q->execute([$u['id']]); $rows=$q->fetchAll();
                }
            } else {
                $rows=$pdo->query('SELECT id,full_name,email,student_id,program,year_level,section,status FROM users WHERE role="student" ORDER BY full_name')->fetchAll();
            }
            respond(['success'=>true,'students'=>$rows]);

        case 'instructors':
            require_role(['dean']);
            $rows=$pdo->query('SELECT id,full_name,email,employee_id,department,status FROM users WHERE role="instructor" ORDER BY full_name')->fetchAll();
            respond(['success'=>true,'instructors'=>$rows]);

        case 'alerts':
            require_role(['dean']);
            $sql='SELECT u.id student_db_id,u.student_id,u.full_name,s.subject_code,s.subject_name,ins.full_name instructor_name,COUNT(*) absence_count,MAX(a.attendance_date) last_absence FROM attendance a JOIN users u ON u.id=a.student_id JOIN subjects s ON s.id=a.subject_id LEFT JOIN users ins ON ins.id=s.instructor_id WHERE a.status="absent" AND a.attendance_date >= DATE_SUB(CURDATE(),INTERVAL 30 DAY) GROUP BY u.id,s.id,ins.full_name HAVING absence_count>=2 ORDER BY absence_count DESC';
            respond(['success'=>true,'alerts'=>$pdo->query($sql)->fetchAll()]);

        case 'notifications':
            $u=require_login();
            if($method==='GET'){
                $q=$pdo->prepare('SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 100');$q->execute([$u['id']]);
                respond(['success'=>true,'notifications'=>$q->fetchAll()]);
            }
            if($method==='POST' && ($input['operation']??'')==='read'){
                $q=$pdo->prepare('UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?');$q->execute([(int)($input['id']??0),$u['id']]);
                respond(['success'=>true,'message'=>'Notification marked as read.']);
            }
            if($method==='POST' && ($input['operation']??'')==='send'){
                require_role(['dean','instructor']);
                $studentId=(int)($input['student_id']??0);
                $title=clean_string($input['title']??'Attendance reminder');
                $message=clean_string($input['message']??'Please check your attendance records.',1000);
                if(!$studentId || !$message) respond(['success'=>false,'message'=>'Student and message are required.'],422);
                $check=$pdo->prepare('SELECT id FROM users WHERE id=? AND role="student"');$check->execute([$studentId]);
                if(!$check->fetchColumn()) respond(['success'=>false,'message'=>'Student account not found.'],404);
                $q=$pdo->prepare('INSERT INTO notifications(user_id,title,message,type) VALUES(?,?,?,"warning")');$q->execute([$studentId,$title,$message]);
                respond(['success'=>true,'message'=>'Notification saved for the student.']);
            }
            respond(['success'=>false,'message'=>'Method not allowed.'],405);

        case 'profile':
            $u=require_login();
            if($method==='GET') respond(['success'=>true,'user'=>$u]);
            if($method==='POST'){
                $name=clean_string($input['full_name']??$u['full_name']);$email=clean_string($input['email']??$u['email']);
                if(!filter_var($email,FILTER_VALIDATE_EMAIL))respond(['success'=>false,'message'=>'Enter a valid email.'],422);
                $q=$pdo->prepare('UPDATE users SET full_name=?,email=?,department=?,program=?,year_level=?,section=? WHERE id=?');
                $q->execute([$name,$email,clean_string($input['department']??$u['department']??''),clean_string($input['program']??$u['program']??''),clean_string($input['year_level']??$u['year_level']??''),clean_string($input['section']??$u['section']??''),$u['id']]);
                $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$u['id']]);$_SESSION['user']=user_payload($q->fetch());
                respond(['success'=>true,'message'=>'Profile updated.','user'=>$_SESSION['user']]);
            }
            respond(['success'=>false,'message'=>'Method not allowed.'],405);

        case 'change-password':
            $u=require_login();
            $q=$pdo->prepare('SELECT password_hash FROM users WHERE id=?');$q->execute([$u['id']]);$hash=$q->fetchColumn();
            if(!password_verify((string)($input['current_password']??''),$hash))respond(['success'=>false,'message'=>'Current password is incorrect.'],422);
            $new=(string)($input['new_password']??'');
            if(strlen($new)<8 || $new!==($input['confirm_password']??''))respond(['success'=>false,'message'=>'New passwords must match and contain at least 8 characters.'],422);
            $q=$pdo->prepare('UPDATE users SET password_hash=? WHERE id=?');$q->execute([password_hash($new,PASSWORD_DEFAULT),$u['id']]);
            respond(['success'=>true,'message'=>'Password updated.']);

        case 'preferences':
            $u=require_role(['dean']);
            if($method==='GET'){
                $q=$pdo->prepare('SELECT date_format,notification_preference FROM user_preferences WHERE user_id=?');
                $q->execute([$u['id']]);$prefs=$q->fetch();
                respond(['success'=>true,'preferences'=>$prefs ?: ['date_format'=>'MMM DD, YYYY','notification_preference'=>'Show attendance alerts']]);
            }
            if($method==='POST'){
                $dateFormat=clean_string($input['date_format']??'MMM DD, YYYY',30);
                $notification=clean_string($input['notification_preference']??'Show attendance alerts',40);
                if(!in_array($dateFormat,['MMM DD, YYYY','DD/MM/YYYY','MM/DD/YYYY'],true))respond(['success'=>false,'message'=>'Invalid date format.'],422);
                if(!in_array($notification,['Show attendance alerts','Show all notifications'],true))respond(['success'=>false,'message'=>'Invalid notification preference.'],422);
                $q=$pdo->prepare('INSERT INTO user_preferences(user_id,date_format,notification_preference) VALUES(?,?,?) ON DUPLICATE KEY UPDATE date_format=VALUES(date_format),notification_preference=VALUES(notification_preference)');
                $q->execute([$u['id'],$dateFormat,$notification]);
                respond(['success'=>true,'message'=>'System preferences saved.']);
            }
            respond(['success'=>false,'message'=>'Method not allowed.'],405);

        case 'rfid-assign':
            require_role(['dean']);
            $studentId=(int)($input['student_id']??0);
            if(!empty($input['student_number'])){$q=$pdo->prepare('SELECT id FROM users WHERE student_id=? AND role="student"');$q->execute([clean_string($input['student_number'],60)]);$studentId=(int)$q->fetchColumn();}
            $uid=normalize_rfid_uid($input['rfid_uid']??'');
            if(!$studentId || strlen($uid)<4) respond(['success'=>false,'message'=>'A valid student and RFID UID (hex characters 0-9, A-F) are required.'],422);
            try {
                $q=$pdo->prepare('UPDATE users SET rfid_uid=? WHERE id=? AND role="student"');
                $q->execute([$uid,$studentId]);
            } catch (PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) === 1062) respond(['success'=>false,'message'=>'This RFID card is already assigned to another student.'],409);
                throw $e;
            }
            if ($q->rowCount() === 0) {
                $chk=$pdo->prepare('SELECT rfid_uid FROM users WHERE id=? AND role="student"');$chk->execute([$studentId]);
                if ($chk->fetchColumn() === false) respond(['success'=>false,'message'=>'Student account not found.'],404);
            }
            respond(['success'=>true,'message'=>'RFID card assigned.','rfid_uid'=>$uid]);

        case 'flashdrive-import':
            require_role(['dean']);
            if ($method !== 'POST') respond(['success'=>false,'message'=>'POST required.'],405);
            require_once __DIR__ . '/../../src/library_import.php';
            try {
                $status = flashdrive_import($pdo, !empty($input['force']));
            } catch (RuntimeException $e) {
                respond(['success'=>false,'message'=>$e->getMessage()],422);
            }
            if (!$status['detected']) {
                respond(['success'=>true,'detected'=>false,'message'=>$status['message']]);
            }
            respond([
                'success'=>true,
                'detected'=>true,
                'skipped'=>(bool)$status['skipped'],
                'drive'=>$status['drive'],
                'file'=>$status['file'],
                'imported_at'=>$status['imported_at'],
                'result'=>$status['result'],
                'message'=>$status['skipped'] ? 'Flashdrive library already loaded.' : 'Flashdrive library imported.',
            ]);

        case 'import-upload':
            require_role(['dean']);
            if ($method !== 'POST') respond(['success'=>false,'message'=>'POST required.'],405);
            require_once __DIR__ . '/../../src/library_import.php';
            $file = $_FILES['file'] ?? null;
            if (!is_array($file) || !isset($file['tmp_name'])) {
                respond(['success'=>false,'message'=>'Choose an Excel file (.xlsx) to import.'],422);
            }
            $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($error !== UPLOAD_ERR_OK) {
                $tooBig = in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
                respond(['success'=>false,'message'=>$tooBig ? 'The Excel file is larger than the upload limit.' : 'The Excel file upload failed. Please choose the file again.'],422);
            }
            if (!is_uploaded_file((string)$file['tmp_name'])) {
                respond(['success'=>false,'message'=>'The Excel file upload failed. Please choose the file again.'],422);
            }
            try {
                $result = library_import_workbook($pdo, (string)$file['tmp_name'], (string)($file['name'] ?? ''));
            } catch (RuntimeException $e) {
                respond(['success'=>false,'message'=>$e->getMessage()],422);
            }
            respond([
                'success'=>true,
                'skipped'=>false,
                'file'=>basename((string)($file['name'] ?? 'Excel file')),
                'imported_at'=>date('c'),
                'result'=>$result,
                'message'=>'Excel file imported.',
            ]);

        default:
            respond(['success'=>false,'message'=>'Unknown API action.'],404);
    }
} catch (PDOException $e) {
    respond(['success'=>false,'message'=>'A database operation failed. Check required fields and database setup.'],500);
} catch (Throwable $e) {
    respond(['success'=>false,'message'=>'Unexpected server error.'],500);
}
