CREATE DATABASE IF NOT EXISTS dental_clinic CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE dental_clinic;


CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    fullname VARCHAR(120) NOT NULL,
    email VARCHAR(150) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    role ENUM('patient','receptionist','dentist','admin') NOT NULL DEFAULT 'patient',
    phone VARCHAR(40) DEFAULT '',
    first_name VARCHAR(60) DEFAULT '',
    last_name VARCHAR(60) DEFAULT '',
    middle_initial VARCHAR(5) DEFAULT '',
    branch VARCHAR(120) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE dentists (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    name VARCHAR(120) NOT NULL,
    specialization VARCHAR(120) NOT NULL,
    photo VARCHAR(255) DEFAULT '',
    available_days VARCHAR(100) DEFAULT 'Mon,Tue,Wed,Thu,Fri',
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE dentist_branches (
    dentist_id INT NOT NULL,
    branch_name VARCHAR(120) NOT NULL,
    PRIMARY KEY (dentist_id, branch_name),
    INDEX idx_dentist_branch_name (branch_name)
);

CREATE TABLE procedures (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    category VARCHAR(50) NOT NULL,
    description VARCHAR(255) NOT NULL,
    duration INT NOT NULL DEFAULT 45,
    price DECIMAL(10,2) DEFAULT NULL,
    active TINYINT(1) DEFAULT 1
);

INSERT INTO procedures (name,category,description,duration,active) VALUES
('Dental Consultation','Preventive','Initial oral health assessment and treatment discussion.',30,1),
('Oral Prophylaxis','Preventive','Professional cleaning to remove plaque and tartar.',45,1),
('Dental X-ray','Diagnostic','Dental imaging requested by the dental team.',15,1),
('Tooth Filling','Restorative','Restoration of a tooth affected by decay or damage.',45,1),
('Tooth Extraction','Emergency','Removal of a tooth when clinically indicated.',45,1),
('Root Canal Treatment','Restorative','Endodontic treatment for an infected or damaged tooth.',90,1),
('Teeth Whitening','Cosmetic','Professional tooth whitening consultation and treatment.',60,1),
('Braces Consultation','Orthodontic','Assessment and discussion of orthodontic treatment options.',30,1);

CREATE TABLE patient_profiles (
    user_id INT PRIMARY KEY,
    dob DATE NULL,
    gender VARCHAR(40) DEFAULT NULL,
    address VARCHAR(500) DEFAULT NULL,
    allergies TEXT,
    medications TEXT,
    conditions TEXT,
    insurance VARCHAR(150),
    notes TEXT,
    home_branch VARCHAR(120) DEFAULT NULL,
    registration_fee_paid_at DATETIME NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE appointments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    dentist_id INT NULL,
    procedure_id INT NULL,
    service VARCHAR(120) NOT NULL,
    location VARCHAR(120) DEFAULT '',
    date DATE NOT NULL,
    time TIME NOT NULL,
    status ENUM('Pending','Confirmed','Arrived','In Chair','Complete','No-show','Cancelled') DEFAULT 'Pending',
    notes TEXT,
    archived_at DATETIME NULL,
    patient_archived_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (dentist_id) REFERENCES dentists(id) ON DELETE SET NULL,
    FOREIGN KEY (procedure_id) REFERENCES procedures(id) ON DELETE SET NULL
);

CREATE TABLE booking_slot_holds (
    dentist_id INT NOT NULL,
    booking_date DATE NOT NULL,
    slot_time TIME NOT NULL,
    hold_token VARCHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (dentist_id, booking_date, slot_time),
    INDEX idx_booking_hold_expiry (expires_at),
    INDEX idx_booking_hold_token (hold_token)
);

CREATE TABLE billing (
    id INT AUTO_INCREMENT PRIMARY KEY,
    appointment_id INT NOT NULL,
    patient_id INT NOT NULL,
    amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    payment_method VARCHAR(30) DEFAULT 'Cash',
    status ENUM('Paid','Outstanding','Partial') DEFAULT 'Outstanding',
    payment_type VARCHAR(20) DEFAULT 'Full',
    amount_paid DECIMAL(10,2) NOT NULL DEFAULT 0,
    balance DECIMAL(10,2) NOT NULL DEFAULT 0,
    reference_no VARCHAR(100) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE,
    FOREIGN KEY (patient_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE payment_proofs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    billing_id INT NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Pending',
    amount_claimed DECIMAL(10,2) NOT NULL DEFAULT 0,
    uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    ocr_text TEXT NULL,
    INDEX idx_payment_proof_billing (billing_id)
);

CREATE TABLE dental_chart (
    id INT AUTO_INCREMENT PRIMARY KEY,
    patient_id INT NOT NULL,
    appointment_id INT NULL,
    tooth_number VARCHAR(3) NOT NULL,
    condition_name VARCHAR(120) NOT NULL,
    notes TEXT NULL,
    recorded_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_chart_patient (patient_id)
);

CREATE TABLE consultations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    appointment_id INT NOT NULL,
    patient_id INT NOT NULL,
    dentist_user_id INT NOT NULL,
    branch VARCHAR(120) NOT NULL,
    service VARCHAR(160) NOT NULL,
    details TEXT NOT NULL,
    diagnosis TEXT NULL,
    treatment_plan TEXT NULL,
    prescription TEXT NULL,
    follow_up_date DATE NULL,
    dentist_price DECIMAL(10,2) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_consult_patient (patient_id),
    INDEX idx_consult_branch (branch),
    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE,
    FOREIGN KEY (patient_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (dentist_user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE patient_profile_audit (
    id INT AUTO_INCREMENT PRIMARY KEY,
    patient_id INT NOT NULL,
    changed_by INT NOT NULL,
    previous_values JSON NOT NULL,
    updated_values JSON NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_profile_audit_patient (patient_id)
);

INSERT IGNORE INTO users (fullname,email,password,role,phone) VALUES
('Dr. Eugel Solleza','admin@gmail.com','$2y$12$J7D3HVV1pIN0qlUzZW5peeWutZL.2iP51NV2LOp502WxOKwNG4uGi','admin','09170000000');




-- Dentist date-specific availability
CREATE TABLE IF NOT EXISTS dentist_availability (
  id INT AUTO_INCREMENT PRIMARY KEY,
  dentist_id INT NOT NULL,
  availability_date DATE NOT NULL,
  is_available TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_dentist_date (dentist_id, availability_date),
  INDEX idx_availability_date (availability_date),
  CONSTRAINT fk_availability_dentist FOREIGN KEY (dentist_id) REFERENCES dentists(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

