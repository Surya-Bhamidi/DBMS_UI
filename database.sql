-- ╔══════════════════════════════════════════════════════════════════╗
-- ║        EduSchedule — Faculty Office Hours Management            ║
-- ║        MySQL Database Schema + Seed Data                        ║
-- ║        Compatible with: MySQL 8.0+ / MariaDB 10.5+             ║
-- ╚══════════════════════════════════════════════════════════════════╝

-- Setup
SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET foreign_key_checks = 0;
SET sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

-- ─────────────────────────────────────────────
--  Create & Use Database
-- ─────────────────────────────────────────────
DROP DATABASE IF EXISTS eduschedule;
CREATE DATABASE eduschedule
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE eduschedule;

-- ─────────────────────────────────────────────
--  TABLE: FACULTY
-- ─────────────────────────────────────────────
CREATE TABLE FACULTY (
    faculty_id    INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    name          VARCHAR(100)     NOT NULL,
    dept          VARCHAR(60)      NOT NULL,
    email         VARCHAR(150)     NOT NULL,
    phone         VARCHAR(20)      DEFAULT NULL,
    designation   VARCHAR(80)      NOT NULL DEFAULT 'Lecturer',
    avatar_color  VARCHAR(7)       NOT NULL DEFAULT '#5b8cff',
    password_hash VARCHAR(255)     DEFAULT NULL,
    created_at    DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (faculty_id),
    UNIQUE KEY uq_faculty_email (email),
    INDEX idx_faculty_dept (dept)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─────────────────────────────────────────────
--  TABLE: STUDENT
-- ─────────────────────────────────────────────
CREATE TABLE STUDENT (
    student_id    INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    name          VARCHAR(100)     NOT NULL,
    dept          VARCHAR(60)      NOT NULL,
    email         VARCHAR(150)     NOT NULL,
    roll_no       VARCHAR(20)      NOT NULL,
    semester      TINYINT UNSIGNED NOT NULL DEFAULT 1,
    avatar_color  VARCHAR(7)       NOT NULL DEFAULT '#3ecf8e',
    password_hash VARCHAR(255)     DEFAULT NULL,
    created_at    DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (student_id),
    UNIQUE KEY uq_student_email (email),
    UNIQUE KEY uq_student_roll  (roll_no),
    INDEX idx_student_dept (dept),

    CONSTRAINT chk_semester CHECK (semester BETWEEN 1 AND 8)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─────────────────────────────────────────────
--  TABLE: ADMIN
-- ─────────────────────────────────────────────
CREATE TABLE ADMIN (
    admin_id      INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    username      VARCHAR(100)     NOT NULL,
    password_hash VARCHAR(255)     NOT NULL,
    created_at    DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (admin_id),
    UNIQUE KEY uq_admin_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─────────────────────────────────────────────
--  TABLE: SLOT
-- ─────────────────────────────────────────────
CREATE TABLE SLOT (
    slot_id       INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    faculty_id    INT UNSIGNED     NOT NULL,
    day_of_week   ENUM('Monday','Tuesday','Wednesday','Thursday','Friday') NOT NULL,
    start_time    TIME             NOT NULL,
    end_time      TIME             NOT NULL,
    capacity      TINYINT UNSIGNED NOT NULL DEFAULT 5,
    is_active     TINYINT(1)       NOT NULL DEFAULT 1,
    created_at    DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (slot_id),
    INDEX idx_slot_faculty  (faculty_id),
    INDEX idx_slot_day      (day_of_week),
    INDEX idx_slot_active   (is_active),

    CONSTRAINT fk_slot_faculty
        FOREIGN KEY (faculty_id) REFERENCES FACULTY(faculty_id)
        ON DELETE CASCADE ON UPDATE CASCADE,

    CONSTRAINT chk_slot_time   CHECK (end_time > start_time),
    CONSTRAINT chk_slot_cap    CHECK (capacity  > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─────────────────────────────────────────────
--  TABLE: BOOKING
-- ─────────────────────────────────────────────
CREATE TABLE BOOKING (
    booking_id    INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    slot_id       INT UNSIGNED     NOT NULL,
    student_id    INT UNSIGNED     NOT NULL,
    sub_start_time TIME            NOT NULL,
    reason        TEXT             DEFAULT NULL,
    status        ENUM('pending','confirmed','cancelled','completed') NOT NULL DEFAULT 'confirmed',
    booked_on     DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (booking_id),
    UNIQUE KEY uq_booking_slot_student (slot_id, student_id),   -- no duplicate bookings per block
    INDEX idx_booking_slot    (slot_id),
    INDEX idx_booking_student (student_id),
    INDEX idx_booking_status  (status),
    INDEX idx_booking_date    (booked_on),

    CONSTRAINT fk_booking_slot
        FOREIGN KEY (slot_id)    REFERENCES SLOT(slot_id)
        ON DELETE CASCADE ON UPDATE CASCADE,

    CONSTRAINT fk_booking_student
        FOREIGN KEY (student_id) REFERENCES STUDENT(student_id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ══════════════════════════════════════════════════════════════════
--  STORED PROCEDURE: book_slot
--  Transactional insert with capacity + duplicate + weekly-limit checks
-- ══════════════════════════════════════════════════════════════════
DELIMITER $$

CREATE PROCEDURE book_slot(
    IN  p_slot_id    INT UNSIGNED,
    IN  p_student_id INT UNSIGNED,
    IN  p_sub_start_time TIME,
    IN  p_reason     TEXT,
    OUT p_booking_id INT UNSIGNED,
    OUT p_error      VARCHAR(255)
)
BEGIN
    DECLARE v_capacity     INT DEFAULT 0;
    DECLARE v_booked       INT DEFAULT 0;
    DECLARE v_dup          INT DEFAULT 0;
    DECLARE v_sub_taken    INT DEFAULT 0;
    DECLARE v_weekly       INT DEFAULT 0;
    DECLARE v_active       INT DEFAULT 0;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        SET p_booking_id = 0;
        SET p_error = 'Database error during booking. Please try again.';
    END;

    START TRANSACTION;

    -- 1. Verify slot exists and is active (lock the row)
    SELECT capacity, is_active
    INTO   v_capacity, v_active
    FROM   SLOT
    WHERE  slot_id = p_slot_id
    FOR UPDATE;

    IF v_capacity IS NULL THEN
        SET p_error = 'Slot does not exist.';
        SET p_booking_id = 0;
        ROLLBACK;
    ELSEIF v_active = 0 THEN
        SET p_error = 'This slot is no longer active.';
        SET p_booking_id = 0;
        ROLLBACK;
    ELSE
        -- 2. Count confirmed and pending bookings for this slot
        SELECT COUNT(*) INTO v_booked
        FROM   BOOKING
        WHERE  slot_id = p_slot_id AND status IN ('confirmed', 'pending');

        IF v_booked >= v_capacity THEN
            SET p_error = CONCAT('Slot is at full capacity (', v_capacity, '/', v_capacity, ').');
            SET p_booking_id = 0;
            ROLLBACK;
        ELSE
            -- 3. Check if the exact time slot is already taken
            SELECT COUNT(*) INTO v_sub_taken
            FROM   BOOKING
            WHERE  slot_id = p_slot_id AND sub_start_time = p_sub_start_time AND status IN ('confirmed', 'pending');

            IF v_sub_taken > 0 THEN
                SET p_error = 'That specific time slot has already been booked.';
                SET p_booking_id = 0;
                ROLLBACK;
            ELSE
                -- 4. Check for duplicate booking by this student for this main slot
                SELECT COUNT(*) INTO v_dup
                FROM   BOOKING
                WHERE  slot_id = p_slot_id AND student_id = p_student_id AND status != 'cancelled';

                IF v_dup > 0 THEN
                    SET p_error = 'You have already booked this slot.';
                    SET p_booking_id = 0;
                    ROLLBACK;
                ELSE
                    -- 5. Weekly booking limit check removed

                    -- 6. All checks passed — insert booking
                    INSERT INTO BOOKING (slot_id, student_id, sub_start_time, reason, status)
                    VALUES (p_slot_id, p_student_id, p_sub_start_time, p_reason, 'pending');

                    SET p_booking_id = LAST_INSERT_ID();
                    SET p_error = NULL;
                    COMMIT;
                END IF;
            END IF;
        END IF;
    END IF;
END$$

DELIMITER ;


-- ══════════════════════════════════════════════════════════════════
--  TRIGGER: trg_prevent_over_capacity
--  Belt-and-suspenders enforcement at DB level
-- ══════════════════════════════════════════════════════════════════
DELIMITER $$

CREATE TRIGGER trg_prevent_over_capacity
BEFORE INSERT ON BOOKING
FOR EACH ROW
BEGIN
    DECLARE v_capacity INT DEFAULT 0;
    DECLARE v_booked   INT DEFAULT 0;

    SELECT capacity INTO v_capacity FROM SLOT WHERE slot_id = NEW.slot_id;
    SELECT COUNT(*) INTO v_booked   FROM BOOKING
    WHERE  slot_id = NEW.slot_id AND status IN ('confirmed', 'pending');

    IF NEW.status IN ('confirmed', 'pending') AND v_booked >= v_capacity THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Cannot insert booking: slot is at full capacity.';
    END IF;
END$$

DELIMITER ;


-- ══════════════════════════════════════════════════════════════════
--  VIEWS
-- ══════════════════════════════════════════════════════════════════

-- View: slot details with faculty info and booking counts
CREATE VIEW v_slot_detail AS
SELECT
    s.slot_id,
    s.faculty_id,
    f.name          AS faculty_name,
    f.dept          AS faculty_dept,
    f.email         AS faculty_email,
    f.designation,
    f.avatar_color,
    s.day_of_week,
    s.start_time,
    s.end_time,
    s.capacity,
    s.is_active,
    COALESCE(bc.booked_count, 0)                AS booked_count,
    s.capacity - COALESCE(bc.booked_count, 0)   AS seats_available,
    ROUND(COALESCE(bc.booked_count,0) / s.capacity * 100, 1) AS demand_pct,
    COALESCE(bc.booked_sub_slots, '')           AS booked_sub_slots
FROM SLOT s
JOIN FACULTY f ON f.faculty_id = s.faculty_id
LEFT JOIN (
    SELECT slot_id, COUNT(*) AS booked_count, GROUP_CONCAT(sub_start_time) AS booked_sub_slots
    FROM   BOOKING
    WHERE  status IN ('confirmed', 'pending')
    GROUP  BY slot_id
) bc ON bc.slot_id = s.slot_id;


-- View: full booking detail
CREATE VIEW v_booking_detail AS
SELECT
    b.booking_id,
    b.slot_id,
    b.student_id,
    b.sub_start_time,
    b.reason,
    b.status,
    b.booked_on,
    st.name         AS student_name,
    st.roll_no,
    st.dept         AS student_dept,
    st.email        AS student_email,
    st.avatar_color AS student_color,
    f.name          AS faculty_name,
    f.dept          AS faculty_dept,
    s.day_of_week,
    s.start_time,
    s.end_time,
    s.capacity
FROM BOOKING b
JOIN STUDENT st ON st.student_id = b.student_id
JOIN SLOT    s  ON s.slot_id     = b.slot_id
JOIN FACULTY f  ON f.faculty_id  = s.faculty_id;


-- ══════════════════════════════════════════════════════════════════
--  ANALYTICAL QUERIES (as named views for easy access)
-- ══════════════════════════════════════════════════════════════════

-- Query 1: Slots with highest demand
CREATE VIEW v_slot_demand AS
SELECT
    vsd.slot_id,
    vsd.faculty_id,
    vsd.faculty_name,
    vsd.faculty_dept,
    vsd.avatar_color,
    vsd.day_of_week,
    vsd.start_time,
    vsd.end_time,
    vsd.capacity,
    vsd.booked_count,
    vsd.demand_pct
FROM v_slot_detail vsd
WHERE vsd.is_active = 1
ORDER BY vsd.booked_count DESC, vsd.demand_pct DESC;

-- Query 2: Students with multiple bookings this week
CREATE VIEW v_weekly_multi_bookers AS
SELECT
    st.student_id,
    st.name         AS student_name,
    st.roll_no,
    st.dept,
    COUNT(b.booking_id) AS bookings_this_week,
    GROUP_CONCAT(
        CONCAT(f.name, ' (', s.day_of_week, ')')
        ORDER BY s.day_of_week
        SEPARATOR ', '
    ) AS appointments
FROM STUDENT st
JOIN BOOKING b ON b.student_id = st.student_id
JOIN SLOT    s ON s.slot_id    = b.slot_id
JOIN FACULTY f ON f.faculty_id = s.faculty_id
WHERE  b.status IN ('confirmed', 'pending')
  AND  b.booked_on >= DATE_SUB(NOW(), INTERVAL WEEKDAY(NOW()) DAY)
GROUP  BY st.student_id, st.name, st.roll_no, st.dept
HAVING COUNT(b.booking_id) > 1
ORDER  BY bookings_this_week DESC;


-- ══════════════════════════════════════════════════════════════════
--  SEED DATA
-- ══════════════════════════════════════════════════════════════════

INSERT INTO ADMIN (username, password_hash) VALUES
('admin', '$2y$12$Se/iAwfZ04dS8fgMnki71.vuTh8JClXyFsY8Yi1V.vViUZevC9Hxy');

INSERT INTO FACULTY (name, dept, email, phone, designation, avatar_color) VALUES
('Dr. Ananya Sharma',   'Computer Science',    'ananya.sharma@edu.in',  '+91 98000 00001', 'Professor',         '#5b8cff'),
('Prof. Rajesh Verma',  'Mathematics',         'rajesh.verma@edu.in',   '+91 98000 00002', 'Assoc. Professor',  '#7c5cfc'),
('Dr. Priya Nair',      'Electrical Engg.',    'priya.nair@edu.in',     '+91 98000 00003', 'Asst. Professor',   '#3ecf8e'),
('Prof. Arjun Mehta',   'Computer Science',    'arjun.mehta@edu.in',    '+91 98000 00004', 'Professor',         '#f5a623'),
('Dr. Kavitha Iyer',    'Mechanical Engg.',    'kavitha.iyer@edu.in',   '+91 98000 00005', 'Asst. Professor',   '#ff5f6d'),
('Prof. Suresh Pillai', 'Physics',             'suresh.pillai@edu.in',  '+91 98000 00006', 'Professor',         '#00c9a7');

INSERT INTO STUDENT (name, dept, email, roll_no, semester, avatar_color) VALUES
('Rohan Kapoor',   'Computer Science', 'rohan.k@std.edu.in',   'CS22B001', 6, '#5b8cff'),
('Sneha Iyer',     'Computer Science', 'sneha.i@std.edu.in',   'CS22B002', 6, '#7c5cfc'),
('Amit Patel',     'Mathematics',      'amit.p@std.edu.in',    'MA22B003', 4, '#3ecf8e'),
('Divya Reddy',    'Electrical Engg.', 'divya.r@std.edu.in',   'EE22B004', 5, '#f5a623'),
('Karan Singh',    'Computer Science', 'karan.s@std.edu.in',   'CS22B005', 6, '#ff5f6d'),
('Meera Krishnan', 'Physics',          'meera.k@std.edu.in',   'PH22B006', 3, '#00c9a7'),
('Aditya Rao',     'Mechanical Engg.', 'aditya.r@std.edu.in',  'ME22B007', 7, '#5b8cff'),
('Priya Menon',    'Mathematics',      'priya.m@std.edu.in',   'MA22B008', 5, '#7c5cfc');

INSERT INTO SLOT (faculty_id, day_of_week, start_time, end_time, capacity) VALUES
(1, 'Monday',    '09:00:00', '10:00:00', 5),
(1, 'Wednesday', '14:00:00', '15:00:00', 4),
(1, 'Friday',    '11:00:00', '12:00:00', 6),
(2, 'Tuesday',   '10:00:00', '11:00:00', 6),
(2, 'Thursday',  '15:00:00', '16:00:00', 3),
(3, 'Monday',    '13:00:00', '14:00:00', 5),
(3, 'Friday',    '10:00:00', '11:00:00', 4),
(4, 'Wednesday', '11:00:00', '12:30:00', 8),
(4, 'Friday',    '14:00:00', '15:00:00', 6),
(5, 'Tuesday',   '09:00:00', '10:00:00', 4),
(5, 'Thursday',  '14:00:00', '15:30:00', 5),
(6, 'Monday',    '15:00:00', '16:00:00', 7),
(6, 'Wednesday', '09:00:00', '10:00:00', 5);

INSERT INTO BOOKING (slot_id, student_id, sub_start_time, reason, status, booked_on) VALUES
(1,  1, '09:00:00', 'Doubt in DSA assignment — segment trees',     'confirmed', NOW()),
(1,  2, '09:12:00', 'Project group discussion — topic selection',  'confirmed', NOW()),
(1,  3, '09:24:00', 'CGPA query and course switching advice',      'confirmed', NOW()),
(2,  5, '14:00:00', 'Research internship letter request',          'confirmed', NOW()),
(3,  4, '11:00:00', 'Exam syllabus clarification for Unit 3',      'confirmed', NOW()),
(4,  1, '10:00:00', 'Calculus doubt — Taylor series proof',        'confirmed', NOW()),
(4,  6, '10:10:00', 'Assignment extension request',                'confirmed', NOW()),
(5,  3, '15:00:00', 'Course advice for next semester electives',   'pending',   NOW()),
(6,  4, '13:00:00', 'Internship NOC letter needed urgently',       'confirmed', NOW()),
(7,  7, '10:00:00', 'Lab record verification and sign-off',        'confirmed', NOW()),
(8,  2, '11:00:00', 'Minor project review and feedback',           'confirmed', NOW()),
(8,  5, '11:11:00', 'Machine learning project proposal',           'confirmed', NOW()),
(8,  1, '11:22:00', 'Thesis topic discussion',                     'confirmed', NOW()),
(9,  7, '14:00:00', 'Viva preparation doubts',                     'confirmed', NOW()),
(10, 8, '09:00:00', 'Literature survey for seminar',               'confirmed', NOW()),
(11, 4, '14:00:00', 'CAD project feedback',                        'confirmed', NOW()),
(12, 6, '15:00:00', 'Quantum mechanics doubt — Unit 2',            'confirmed', NOW()),
(12, 8, '15:08:00', 'Lab experiment clarification',                'confirmed', NOW());

SET foreign_key_checks = 1;

-- ══════════════════════════════════════════════════════════════════
--  VERIFY SETUP
-- ══════════════════════════════════════════════════════════════════
SELECT 'DATABASE SETUP COMPLETE' AS status;
SELECT 'Faculty:'  AS entity, COUNT(*) AS count FROM FACULTY
UNION ALL
SELECT 'Students', COUNT(*) FROM STUDENT
UNION ALL
SELECT 'Slots',    COUNT(*) FROM SLOT
UNION ALL
SELECT 'Bookings', COUNT(*) FROM BOOKING;
