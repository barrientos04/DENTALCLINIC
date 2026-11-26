<?php
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
mysqli_report(MYSQLI_REPORT_OFF);

function connect_db(): mysqli {
    $host = getenv('SMILEWARE_DB_HOST') ?: 'localhost';
    $user = getenv('SMILEWARE_DB_USER') ?: 'root';
    $password = getenv('SMILEWARE_DB_PASSWORD') ?: '';
    $database = getenv('SMILEWARE_DB_NAME') ?: 'dental_clinic';
    $port = (int)(getenv('SMILEWARE_DB_PORT') ?: 3306);
    if (!preg_match('/^[A-Za-z0-9_]+$/', $database)) die('SMILEWARE_DB_NAME may contain only letters, numbers, and underscores.');
    $conn = @new mysqli($host, $user, $password, $database, $port);
    if (!$conn->connect_error) {
        $conn->set_charset('utf8mb4');
        return $conn;
    }

    $setup = @new mysqli($host, $user, $password, '', $port);
    if ($setup->connect_error) {
        die('Dr. Eugel Solleza Dental Clinic could not connect to MySQL. Start Apache and MySQL in XAMPP, then reload the page.');
    }
    $setup->query("CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $setup->close();

    $conn = @new mysqli($host, $user, $password, $database, $port);
    if ($conn->connect_error) die('Dr. Eugel Solleza Dental Clinic could not open the configured database. Check SMILEWARE_DB_* settings and create the database user first.');
    $conn->set_charset('utf8mb4');
    return $conn;
}

$conn = connect_db();
// Additive clinical workflow tables used by the dentist and receptionist portals.
@$conn->query("CREATE TABLE IF NOT EXISTS consultations (id INT AUTO_INCREMENT PRIMARY KEY, appointment_id INT NOT NULL, patient_id INT NOT NULL, dentist_user_id INT NOT NULL, branch VARCHAR(120) NOT NULL, service VARCHAR(160) NOT NULL, details TEXT NOT NULL, diagnosis TEXT NULL, treatment_plan TEXT NULL, prescription TEXT NULL, follow_up_date DATE NULL, dentist_price DECIMAL(10,2) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_consult_patient (patient_id), INDEX idx_consult_branch (branch)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
@$conn->query("CREATE TABLE IF NOT EXISTS patient_profile_audit (id INT AUTO_INCREMENT PRIMARY KEY, patient_id INT NOT NULL, changed_by INT NOT NULL, previous_values JSON NOT NULL, updated_values JSON NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_profile_audit_patient (patient_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

function e($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function redirect($url): never { header('Location: '.$url); exit; }
function current_user(): ?array { return $_SESSION['user'] ?? null; }
function require_login($role = null): void {
    if (!isset($_SESSION['user'])) {
        redirect($role === 'patient' ? '../patient/booking.php?auth=1' : '../admin/login.php');
    }
    $current = (string)($_SESSION['user']['role'] ?? '');
    $allowed = true;
    if ($role === 'patient') {
        $allowed = ($current === 'patient');
    } elseif ($role === 'staff') {
        $allowed = in_array($current, ['admin','receptionist','dentist'], true);
    } elseif ($role !== null) {
        $allowed = ($current === (string)$role);
    }
    if (!$allowed) {
        // Never allow a patient session to enter staff/admin pages.
        if ($current === 'patient') {
            redirect('../patient/booking.php');
        }
        redirect('../admin/login.php');
    }
}
function flash($key, $value = null) {
    if ($value !== null) { $_SESSION['_flash'][$key] = $value; return null; }
    $v = $_SESSION['_flash'][$key] ?? null;
    unset($_SESSION['_flash'][$key]);
    return $v;
}
function db_select(mysqli $conn, string $sql) {
    $result = @$conn->query($sql);
    return ($result instanceof mysqli_result) ? $result : null;
}
function db_count(mysqli $conn, string $sql): int {
    $result = db_select($conn, $sql);
    if (!$result) return 0;
    $row = $result->fetch_assoc();
    return (int)($row['c'] ?? 0);
}
function db_one(mysqli $conn, string $sql): ?array {
    $result = db_select($conn, $sql);
    return $result ? ($result->fetch_assoc() ?: null) : null;
}
function table_exists(mysqli $conn, string $table): bool {
    $safe = $conn->real_escape_string($table);
    $r = @$conn->query("SHOW TABLES LIKE '{$safe}'");
    return $r instanceof mysqli_result && $r->num_rows > 0;
}
function column_exists(mysqli $conn, string $table, string $column): bool {
    if (!table_exists($conn, $table)) return false;
    $t = $conn->real_escape_string($table);
    $c = $conn->real_escape_string($column);
    $r = @$conn->query("SHOW COLUMNS FROM `{$t}` LIKE '{$c}'");
    return $r instanceof mysqli_result && $r->num_rows > 0;
}
function add_column_if_missing(mysqli $conn, string $table, string $column, string $definition): void {
    if (!column_exists($conn, $table, $column)) {
        @$conn->query("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
    }
}

function dentist_is_available(mysqli $conn, int $dentistId, string $date): bool {
    if ($dentistId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return false;
    $safeDate = $conn->real_escape_string($date);
    $custom = db_one($conn, "SELECT is_available FROM dentist_availability WHERE dentist_id={$dentistId} AND availability_date='{$safeDate}' LIMIT 1");
    if ($custom !== null) return (int)$custom['is_available'] === 1;
    $dentist = db_one($conn, "SELECT available_days FROM dentists WHERE id={$dentistId} LIMIT 1");
    if (!$dentist) return false;
    $day = date('D', strtotime($date));
    $days = array_filter(array_map('trim', explode(',', (string)($dentist['available_days'] ?? ''))));
    return in_array($day, $days, true);
}

function dentist_availability_label(mysqli $conn, int $dentistId, string $date): string {
    return dentist_is_available($conn, $dentistId, $date) ? 'Available' : 'Unavailable';
}

function dentists_for_branch(mysqli $conn, string $branch): array {
    $safeBranch = $conn->real_escape_string($branch);
    // Support both explicit branch links and legacy dentist logins whose users.branch is set.
    $rows = db_select($conn, "SELECT DISTINCT d.id,d.name,d.specialization FROM dentists d LEFT JOIN dentist_branches db ON db.dentist_id=d.id LEFT JOIN users du ON du.id=d.user_id WHERE db.branch_name='{$safeBranch}' OR du.branch='{$safeBranch}' ORDER BY d.name");
    $dentists = [];
    if ($rows) while ($row = $rows->fetch_assoc()) $dentists[] = $row;
    return $dentists;
}

function dentist_belongs_to_branch(mysqli $conn, int $dentistId, string $branch): bool {
    if ($dentistId <= 0 || $branch === '') return false;
    $safeBranch = $conn->real_escape_string($branch);
    return (bool)db_one($conn, "SELECT d.id FROM dentists d LEFT JOIN dentist_branches db ON db.dentist_id=d.id LEFT JOIN users du ON du.id=d.user_id WHERE d.id={$dentistId} AND (db.branch_name='{$safeBranch}' OR du.branch='{$safeBranch}') LIMIT 1");
}

function booking_hold_token(): string {
    if (empty($_SESSION['booking_hold_token'])) $_SESSION['booking_hold_token'] = bin2hex(random_bytes(24));
    return (string)$_SESSION['booking_hold_token'];
}

function booking_acquire_slot(mysqli $conn, int $dentistId, string $date, string $time, int $duration, string $token, int $ttlSeconds = 600): bool {
    if ($dentistId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}:00$/', $time) || $date < date('Y-m-d')) return false;
    $start = ((int)substr($time, 0, 2)) * 60 + (int)substr($time, 3, 2);
    $duration = max(15, $duration);
    if ($start < 600 || $start + $duration > 1260 || ((int)substr($time, 3, 2) % 15) !== 0 || !dentist_is_available($conn, $dentistId, $date)) return false;
    $safeDate = $conn->real_escape_string($date);
    $conn->begin_transaction();
    try {
        $conn->query('DELETE FROM booking_slot_holds WHERE expires_at <= NOW()');
        $appointments = db_select($conn, "SELECT TIME_FORMAT(a.`time`,'%H:%i:%s') slot, COALESCE(p.duration,45) duration FROM appointments a LEFT JOIN procedures p ON p.id=a.procedure_id WHERE a.dentist_id={$dentistId} AND a.`date`='{$safeDate}' AND a.archived_at IS NULL AND a.status NOT IN ('Cancelled','Complete','No-show')");
        if ($appointments) while ($appointment = $appointments->fetch_assoc()) {
            $otherStart = ((int)substr($appointment['slot'], 0, 2)) * 60 + (int)substr($appointment['slot'], 3, 2);
            if ($start < $otherStart + max(15, (int)$appointment['duration']) && $start + $duration > $otherStart) { $conn->rollback(); return false; }
        }
        $delete = $conn->prepare('DELETE FROM booking_slot_holds WHERE hold_token=?');
        if (!$delete) throw new RuntimeException('Unable to update the booking hold.');
        $delete->bind_param('s', $token); $delete->execute(); $delete->close();
        $insert = $conn->prepare('INSERT INTO booking_slot_holds (dentist_id, booking_date, slot_time, hold_token, expires_at) VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))');
        if (!$insert) throw new RuntimeException('Unable to reserve the booking time.');
        $blocks = (int)ceil($duration / 15);
        for ($i=0; $i<$blocks; $i++) {
            $blockMinute = $start + ($i * 15);
            $blockTime = sprintf('%02d:%02d:00', intdiv($blockMinute, 60), $blockMinute % 60);
            $insert->bind_param('isssi', $dentistId, $date, $blockTime, $token, $ttlSeconds);
            if (!$insert->execute()) { $insert->close(); $conn->rollback(); return false; }
        }
        $insert->close();
        $conn->commit();
        return true;
    } catch (Throwable $e) {
        $conn->rollback();
        return false;
    }
}

function booking_available_slots(mysqli $conn, int $dentistId, string $date, int $duration, string $token = ''): array {
    if ($dentistId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < date('Y-m-d') || !dentist_is_available($conn, $dentistId, $date)) return [];
    $duration = max(15, $duration); $safeDate = $conn->real_escape_string($date);
    $busy = [];
    $appointments = db_select($conn, "SELECT TIME_FORMAT(a.`time`,'%H:%i:%s') slot, COALESCE(p.duration,45) duration FROM appointments a LEFT JOIN procedures p ON p.id=a.procedure_id WHERE a.dentist_id={$dentistId} AND a.`date`='{$safeDate}' AND a.archived_at IS NULL AND a.status NOT IN ('Cancelled','Complete','No-show')");
    if ($appointments) while ($row = $appointments->fetch_assoc()) $busy[] = ['minute'=>(int)substr($row['slot'],0,2)*60+(int)substr($row['slot'],3,2),'duration'=>max(15,(int)$row['duration'])];
    $holds = db_select($conn, "SELECT TIME_FORMAT(slot_time,'%H:%i:%s') slot FROM booking_slot_holds WHERE booking_date='{$safeDate}' AND dentist_id={$dentistId} AND expires_at>NOW() AND hold_token<>'".$conn->real_escape_string($token)."'");
    if ($holds) while ($row = $holds->fetch_assoc()) $busy[] = ['minute'=>(int)substr($row['slot'],0,2)*60+(int)substr($row['slot'],3,2),'duration'=>15];
    $nowMinute = (int)date('G')*60 + (int)date('i'); $slots = [];
    for ($minute=600; $minute+$duration<=1260; $minute+=15) {
        if ($date===date('Y-m-d') && $minute<=$nowMinute) continue;
        $overlap=false; foreach($busy as $other) if($minute<$other['minute']+$other['duration'] && $minute+$duration>$other['minute']){$overlap=true;break;}
        if (!$overlap) { $time=sprintf('%02d:%02d:00',intdiv($minute,60),$minute%60); $slots[]=['minute'=>$minute,'time'=>$time,'label'=>date('g:i A',strtotime($time))]; }
    }
    return $slots;
}

function ensure_schema(mysqli $conn): void {
    @$conn->query("CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        fullname VARCHAR(120) NOT NULL,
        email VARCHAR(150) NOT NULL UNIQUE,
        password VARCHAR(255) NOT NULL,
        role VARCHAR(30) NOT NULL DEFAULT 'patient',
        phone VARCHAR(40) DEFAULT '',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    add_column_if_missing($conn,'consultations','diagnosis','TEXT NULL');
    add_column_if_missing($conn,'consultations','treatment_plan','TEXT NULL');
    add_column_if_missing($conn,'consultations','prescription','TEXT NULL');
    add_column_if_missing($conn,'consultations','follow_up_date','DATE NULL');
    if (table_exists($conn,'users')) {
        @$conn->query("ALTER TABLE users MODIFY role VARCHAR(30) NOT NULL DEFAULT 'patient'");
        add_column_if_missing($conn,'users','phone',"VARCHAR(40) DEFAULT ''");
        add_column_if_missing($conn,'users','created_at',"TIMESTAMP DEFAULT CURRENT_TIMESTAMP");
        add_column_if_missing($conn,'users','first_name',"VARCHAR(60) DEFAULT ''");
        add_column_if_missing($conn,'users','last_name',"VARCHAR(60) DEFAULT ''");
        add_column_if_missing($conn,'users','middle_initial',"VARCHAR(5) DEFAULT ''");
        add_column_if_missing($conn,'users','branch',"VARCHAR(120) DEFAULT NULL");
    }

    @$conn->query("CREATE TABLE IF NOT EXISTS dentists (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NULL,
        name VARCHAR(120) NOT NULL,
        specialization VARCHAR(120) NOT NULL,
        photo VARCHAR(255) DEFAULT '',
        available_days VARCHAR(100) DEFAULT 'Mon,Tue,Wed,Thu,Fri'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    add_column_if_missing($conn,'dentists','user_id','INT NULL');
    add_column_if_missing($conn,'dentists','photo',"VARCHAR(255) DEFAULT ''");
    add_column_if_missing($conn,'dentists','available_days',"VARCHAR(100) DEFAULT 'Mon,Tue,Wed,Thu,Fri'");
    @$conn->query("CREATE TABLE IF NOT EXISTS dentist_branches (
        dentist_id INT NOT NULL,
        branch_name VARCHAR(120) NOT NULL,
        PRIMARY KEY (dentist_id, branch_name),
        INDEX idx_dentist_branch_name (branch_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    @$conn->query("CREATE TABLE IF NOT EXISTS dentist_availability (
        id INT AUTO_INCREMENT PRIMARY KEY,
        dentist_id INT NOT NULL,
        availability_date DATE NOT NULL,
        is_available TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_dentist_date (dentist_id, availability_date),
        INDEX idx_availability_date (availability_date),
        CONSTRAINT fk_availability_dentist FOREIGN KEY (dentist_id) REFERENCES dentists(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");


    @$conn->query("CREATE TABLE IF NOT EXISTS procedures (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(120) NOT NULL,
        category VARCHAR(50) NOT NULL,
        description VARCHAR(255) NOT NULL,
        duration INT NOT NULL DEFAULT 45,
        price DECIMAL(10,2) DEFAULT NULL,
        active TINYINT(1) DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    add_column_if_missing($conn,'procedures','category',"VARCHAR(50) NOT NULL DEFAULT 'Preventive'");
    add_column_if_missing($conn,'procedures','description',"VARCHAR(255) NOT NULL DEFAULT ''");
    add_column_if_missing($conn,'procedures','duration','INT NOT NULL DEFAULT 45');
    add_column_if_missing($conn,'procedures','price','DECIMAL(10,2) DEFAULT NULL');
    add_column_if_missing($conn,'procedures','active','TINYINT(1) DEFAULT 1');
    $procedureCount=db_count($conn,'SELECT COUNT(*) c FROM procedures WHERE active=1');
    if($procedureCount===0){
        $defaultProcedures=[
            ['Dental Consultation','Preventive','Initial oral health assessment and treatment discussion.',30],
            ['Oral Prophylaxis','Preventive','Professional cleaning to remove plaque and tartar.',45],
            ['Dental X-ray','Diagnostic','Dental imaging requested by the dental team.',15],
            ['Tooth Filling','Restorative','Restoration of a tooth affected by decay or damage.',45],
            ['Tooth Extraction','Emergency','Removal of a tooth when clinically indicated.',45],
            ['Root Canal Treatment','Restorative','Endodontic treatment for an infected or damaged tooth.',90],
            ['Teeth Whitening','Cosmetic','Professional tooth whitening consultation and treatment.',60],
            ['Braces Consultation','Orthodontic','Assessment and discussion of orthodontic treatment options.',30]
        ];
        $seedProcedure=$conn->prepare('INSERT INTO procedures(name,category,description,duration,active) VALUES(?,?,?,?,1)');
        if($seedProcedure){foreach($defaultProcedures as $defaultProcedure){$seedProcedure->bind_param('sssi',$defaultProcedure[0],$defaultProcedure[1],$defaultProcedure[2],$defaultProcedure[3]);$seedProcedure->execute();}$seedProcedure->close();}
    }

    @$conn->query("CREATE TABLE IF NOT EXISTS appointments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        dentist_id INT NULL,
        procedure_id INT NULL,
        service VARCHAR(120) NOT NULL,
        location VARCHAR(120) DEFAULT '',
        date DATE NOT NULL,
        time TIME NOT NULL,
        status VARCHAR(30) DEFAULT 'Pending',
        notes TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        booking_source VARCHAR(20) DEFAULT 'Online'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    add_column_if_missing($conn,'appointments','dentist_id','INT NULL');
    add_column_if_missing($conn,'appointments','procedure_id','INT NULL');
    add_column_if_missing($conn,'appointments','service',"VARCHAR(120) NOT NULL DEFAULT 'Dental Appointment'");
    add_column_if_missing($conn,'appointments','location',"VARCHAR(120) DEFAULT ''");
    add_column_if_missing($conn,'appointments','date','DATE NULL');
    add_column_if_missing($conn,'appointments','time','TIME NULL');
    add_column_if_missing($conn,'appointments','status',"VARCHAR(30) DEFAULT 'Pending'");
    add_column_if_missing($conn,'appointments','notes','TEXT');
    add_column_if_missing($conn,'appointments','created_at','TIMESTAMP DEFAULT CURRENT_TIMESTAMP');
    add_column_if_missing($conn,'appointments','booking_source',"VARCHAR(20) DEFAULT 'Online'");
    @$conn->query("UPDATE appointments a JOIN users u ON u.id=a.user_id SET a.booking_source='Walk-in' WHERE a.booking_source='Online' AND u.email LIKE 'walkin+%@walkin.local'");
    @$conn->query("ALTER TABLE appointments MODIFY status VARCHAR(30) DEFAULT 'Pending'");

    @$conn->query("CREATE TABLE IF NOT EXISTS booking_slot_holds (
        dentist_id INT NOT NULL,
        booking_date DATE NOT NULL,
        slot_time TIME NOT NULL,
        hold_token VARCHAR(64) NOT NULL,
        expires_at DATETIME NOT NULL,
        PRIMARY KEY (dentist_id, booking_date, slot_time),
        INDEX idx_booking_hold_expiry (expires_at),
        INDEX idx_booking_hold_token (hold_token)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @$conn->query("CREATE TABLE IF NOT EXISTS patient_profiles (
        user_id INT PRIMARY KEY,
        dob DATE NULL,
        allergies TEXT,
        medications TEXT,
        conditions TEXT,
        insurance VARCHAR(150),
        notes TEXT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    add_column_if_missing($conn,'patient_profiles','dob','DATE NULL');
    add_column_if_missing($conn,'patient_profiles','gender','VARCHAR(40) DEFAULT NULL');
    add_column_if_missing($conn,'patient_profiles','address','VARCHAR(500) DEFAULT NULL');
    add_column_if_missing($conn,'patient_profiles','allergies','TEXT');
    add_column_if_missing($conn,'patient_profiles','medications','TEXT');
    add_column_if_missing($conn,'patient_profiles','conditions','TEXT');
    add_column_if_missing($conn,'patient_profiles','insurance','VARCHAR(150)');
    add_column_if_missing($conn,'patient_profiles','notes','TEXT');
    add_column_if_missing($conn,'patient_profiles','home_branch','VARCHAR(120) DEFAULT NULL');
    add_column_if_missing($conn,'patient_profiles','registration_fee_paid_at','DATETIME NULL');
    @$conn->query("UPDATE patient_profiles pp SET home_branch=(SELECT a.location FROM appointments a WHERE a.user_id=pp.user_id AND a.location<>'' ORDER BY a.created_at,a.id LIMIT 1) WHERE pp.home_branch IS NULL AND EXISTS (SELECT 1 FROM appointments a WHERE a.user_id=pp.user_id AND a.location<>'')");

    @$conn->query("CREATE TABLE IF NOT EXISTS billing (
        id INT AUTO_INCREMENT PRIMARY KEY,
        appointment_id INT NOT NULL,
        patient_id INT NOT NULL,
        amount DECIMAL(10,2) NOT NULL DEFAULT 0,
        payment_method VARCHAR(30) DEFAULT 'Cash',
        status VARCHAR(30) DEFAULT 'Outstanding',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    add_column_if_missing($conn,'billing','appointment_id','INT NOT NULL DEFAULT 0');
    add_column_if_missing($conn,'billing','patient_id','INT NOT NULL DEFAULT 0');
    add_column_if_missing($conn,'billing','amount','DECIMAL(10,2) NOT NULL DEFAULT 0');
    add_column_if_missing($conn,'billing','payment_method',"VARCHAR(30) DEFAULT 'Cash'");
    add_column_if_missing($conn,'billing','status',"VARCHAR(30) DEFAULT 'Outstanding'");
    add_column_if_missing($conn,'billing','created_at','TIMESTAMP DEFAULT CURRENT_TIMESTAMP');
    add_column_if_missing($conn,'billing','payment_type',"VARCHAR(20) DEFAULT 'Full'");
    add_column_if_missing($conn,'billing','amount_paid','DECIMAL(10,2) NOT NULL DEFAULT 0');
    add_column_if_missing($conn,'billing','balance','DECIMAL(10,2) NOT NULL DEFAULT 0');
    add_column_if_missing($conn,'billing','reference_no','VARCHAR(100) DEFAULT NULL');
    @$conn->query("UPDATE billing SET balance=amount WHERE balance=0 AND amount_paid=0 AND status='Outstanding'");

    @$conn->query("CREATE TABLE IF NOT EXISTS payment_proofs (
        id INT AUTO_INCREMENT PRIMARY KEY, billing_id INT NOT NULL, file_path VARCHAR(255) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'Pending', amount_claimed DECIMAL(10,2) NOT NULL DEFAULT 0,
        uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        reviewed_by INT NULL, reviewed_at DATETIME NULL, ocr_text TEXT NULL,
        INDEX idx_payment_proof_billing (billing_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    add_column_if_missing($conn,'payment_proofs','amount_claimed','DECIMAL(10,2) NOT NULL DEFAULT 0');
    @$conn->query("CREATE TABLE IF NOT EXISTS dental_chart (
        id INT AUTO_INCREMENT PRIMARY KEY, patient_id INT NOT NULL, appointment_id INT NULL,
        tooth_number VARCHAR(3) NOT NULL, condition_name VARCHAR(120) NOT NULL, notes TEXT NULL,
        recorded_by INT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_chart_patient (patient_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    add_column_if_missing($conn,'appointments','archived_at','DATETIME NULL');
    add_column_if_missing($conn,'appointments','patient_archived_at','DATETIME NULL');

    $hash = '$2y$12$J7D3HVV1pIN0qlUzZW5peeWutZL.2iP51NV2LOp502WxOKwNG4uGi';
    $adminName = 'Dr. Eugel Solleza';
    $adminEmail = 'admin@gmail.com';
    $adminRole = 'admin';
    $adminPhone = '09170000000';
    $stmt = $conn->prepare("INSERT IGNORE INTO users(fullname,email,password,role,phone) VALUES(?,?,?,?,?)");
    if ($stmt) { $stmt->bind_param('sssss', $adminName, $adminEmail, $hash, $adminRole, $adminPhone); $stmt->execute(); $stmt->close(); }


}

ensure_schema($conn);

/* Keep frequently used appointment lookups fast. */
@$conn->query("CREATE INDEX idx_appointments_date_time ON appointments (`date`, `time`)");
@$conn->query("CREATE INDEX idx_appointments_user ON appointments (user_id)");
@$conn->query("CREATE INDEX idx_billing_appointment ON billing (appointment_id)");
@$conn->query("CREATE INDEX idx_billing_patient ON billing (patient_id)");
?>

