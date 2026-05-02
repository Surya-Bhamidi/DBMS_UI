# EduSchedule — Faculty Office Hours System
## Endsem Project: UI + DBMS

---

## File Structure

```
officehours/
├── index.html          ← Frontend (open this in browser)
├── database.sql        ← MySQL schema + seed data (run first)
├── api/
│   └── index.php       ← PHP REST API backend
└── README.md
```

---

## Setup Guide

### Step 1: Create the MySQL Database

```bash
mysql -u root -p < database.sql
```

This creates the `eduschedule` database with:
- All 4 tables: FACULTY, STUDENT, SLOT, BOOKING
- Stored procedure `book_slot` (transactional, with capacity locks)
- Trigger `trg_prevent_over_capacity`
- Views: v_slot_detail, v_booking_detail, v_slot_demand, v_weekly_multi_bookers
- Seed data: 6 faculty, 8 students, 13 slots, 16 bookings

### Step 2: Configure the PHP API

Edit `api/index.php` lines 8–10:
```php
define('DB_HOST', 'localhost');
define('DB_USER', 'root');    // ← your MySQL username
define('DB_PASS', '');        // ← your MySQL password
```

### Step 3: Serve with PHP

```bash
cd officehours
php -S localhost:8000
```

Then open: http://localhost:8000

### Step 4: Switch from Mock to Real API

In `index.html`, change line:
```js
const USE_MOCK = false;   // was: true
```

---

## API Endpoints

| Method | Endpoint              | Description                          |
|--------|-----------------------|--------------------------------------|
| GET    | /api/faculty          | List all faculty                     |
| POST   | /api/faculty          | Add new faculty                      |
| GET    | /api/students         | List all students                    |
| POST   | /api/students         | Register new student                 |
| GET    | /api/slots            | List slots (filter: faculty_id, day, dept) |
| POST   | /api/slots            | Create new slot (overlap validation) |
| DELETE | /api/slots/{id}       | Deactivate slot                      |
| GET    | /api/bookings         | List bookings (filter: student, status) |
| POST   | /api/bookings         | Book a slot (calls stored procedure) |
| PUT    | /api/bookings/{id}    | Update booking status                |
| GET    | /api/stats            | Dashboard stats                      |
| GET    | /api/calendar         | Weekly calendar data                 |
| GET    | /api/demand           | Slots ranked by demand               |
| GET    | /api/weekly           | Students with 2+ bookings this week  |

---

## Key DBMS Features

### Transaction (Stored Procedure)
The `book_slot` stored procedure uses:
1. `START TRANSACTION` + `SELECT ... FOR UPDATE` (row-level lock)
2. Capacity check (prevents over-booking)
3. Duplicate booking check
4. Weekly limit check (max 3 per student)
5. `COMMIT` or `ROLLBACK` accordingly

### Trigger
`trg_prevent_over_capacity` fires BEFORE INSERT on BOOKING as a second layer of safety.

### Analytical Views
- `v_slot_demand` — slots ranked by booking count
- `v_weekly_multi_bookers` — students with 2+ bookings this week
- `v_slot_detail` — slots with faculty info + live booking counts
- `v_booking_detail` — full booking join view

---

## JS Validations (Frontend)
- No overlapping slots for same faculty on same day
- No duplicate booking (same student + same slot)
- Weekly limit enforced (3 bookings per student per week)
- Capacity check before displaying Book button
- Reason field required before booking
