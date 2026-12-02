# Task 2: Verify Special Dates Migrations

This guide helps you verify that migrations 011 and 012 work correctly on your local PickleCam database.

## Prerequisites
- XAMPP running with MySQL service started
- PickleCam database exists and is accessible
- run_migrations.php is available in the PickleCam project root

## Method 1: Use PHP CLI (Recommended)

### Step 1: Open terminal/command prompt in the PickleCam project directory

```bash
cd C:\xampp\htdocs\picklecam
```

### Step 2: Run migrations
```bash
php run_migrations.php
```

You should see output like:
```
========================================
PickleCam - Database Migration Runner
========================================

[✓] Database connection established

Running migrations...
[Migration] Created special_dates table
[Migration] Added year column to special_dates
[Migration] Added override_peak_rate column to special_dates
[Migration] Added override_offpeak_rate column to special_dates
[Migration] Added override_peak_start_time column to special_dates
[Migration] Added override_peak_end_time column to special_dates
[Migration] Added is_closed column to special_dates
[Migration] Added idx_court_date_year index to special_dates
[✓] Executed 2 migration(s)

========================================
Migration process completed successfully!
========================================
```

### Step 3: Run the test file
```bash
php tests/test_special_dates_migrations.php
```

You should see:
```
================================================
Test: Special Dates Migrations (011 & 012)
================================================

Step 1: Running migrations...
[✓] Executed 0 migration(s)  [Already run, 0 more]

Step 2: Verifying special_dates table exists...
[✓] special_dates table exists

Step 3: Verifying migration 011 base columns...
[✓] Column 'id': int(11), Null=NO
[✓] Column 'court_id': int(11), Null=NO
[✓] Column 'date': date, Null=NO
[✓] Column 'peak_rate': decimal(10,2), Null=NO
[✓] Column 'offpeak_rate': decimal(10,2), Null=NO
[✓] Column 'peak_start_time': time, Null=NO
[✓] Column 'peak_end_time': time, Null=NO
[✓] Column 'created_at': datetime, Null=NO
[✓] Column 'updated_at': datetime, Null=NO

Step 4: Verifying migration 012 override columns...
[✓] Column 'year': int(11), Null=YES
[✓] Column 'override_peak_rate': decimal(8,2), Null=YES
[✓] Column 'override_offpeak_rate': decimal(8,2), Null=YES
[✓] Column 'override_peak_start_time': time, Null=YES
[✓] Column 'override_peak_end_time': time, Null=YES
[✓] Column 'is_closed': tinyint(1), Null=NO, Default=0

Step 5: Verifying indexes...
[✓] Index 'uk_court_date' exists
[✓] Index 'idx_court_id' exists
[✓] Index 'idx_date' exists
[✓] Index 'idx_court_date_year' exists

Step 6: Testing backward compatibility...
[✓] Successfully inserted base special_dates record
[✓] Record verified in database
    - year: NULL
    - override_peak_rate: NULL
    - is_closed: 0

================================================
✓ All tests passed!
================================================
```

## Method 2: Using PhpMyAdmin

### Step 1: Open PhpMyAdmin
```
http://localhost/phpmyadmin
```

### Step 2: Verify Migration 011 Created the Table

Navigate to your PickleCam database and look for the `special_dates` table.

**Expected columns:**
- `id` (INT, AUTO_INCREMENT, PRIMARY KEY)
- `court_id` (INT, NOT NULL, Foreign Key → courts.id)
- `date` (DATE, NOT NULL)
- `peak_rate` (DECIMAL 10,2, NOT NULL)
- `offpeak_rate` (DECIMAL 10,2, NOT NULL)
- `peak_start_time` (TIME, NOT NULL)
- `peak_end_time` (TIME, NOT NULL)
- `created_at` (DATETIME, NOT NULL, DEFAULT: CURRENT_TIMESTAMP)
- `updated_at` (DATETIME, NOT NULL, DEFAULT: CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)

**Expected indexes:**
- PRIMARY (id)
- uk_court_date (court_id, date) - UNIQUE
- idx_court_id (court_id)
- idx_date (date)

### Step 3: Verify Migration 012 Extended the Table

The same `special_dates` table should have these additional columns:

**Expected override columns:**
- `year` (INT, NULL) - nullable, for year-specific overrides
- `override_peak_rate` (DECIMAL 8,2, NULL) - nullable
- `override_offpeak_rate` (DECIMAL 8,2, NULL) - nullable
- `override_peak_start_time` (TIME, NULL) - nullable
- `override_peak_end_time` (TIME, NULL) - nullable
- `is_closed` (TINYINT 1, NOT NULL, DEFAULT: 0) - for closure flagging

**Expected index from migration 012:**
- idx_court_date_year (court_id, date, year) - for efficient lookups

### Step 4: Test a Sample Insert

In the SQL tab, run:

```sql
-- Insert a base record (backward compatibility test)
INSERT INTO special_dates (court_id, date, peak_rate, offpeak_rate, peak_start_time, peak_end_time)
SELECT 1, '2026-12-25', 900.00, 800.00, '16:00:00', '04:00:00'
WHERE NOT EXISTS (
    SELECT 1 FROM special_dates 
    WHERE court_id = 1 AND date = '2026-12-25'
);

-- Verify the insert worked
SELECT * FROM special_dates WHERE court_id = 1 AND date = '2026-12-25';
```

You should see the record with all override columns as NULL (except is_closed = 0).

## Method 3: Use Direct MySQL Client

```bash
mysql -u root -p picklecam < run_migrations.php
```

(Note: This won't work directly with run_migrations.php, but you can run migrations via PHP CLI instead)

## Expected Migration History

After running migrations, verify in `migration_history` table:

```sql
SELECT * FROM migration_history 
WHERE migration_name LIKE '011_%' OR migration_name LIKE '012_%';
```

Should show:
```
| migration_name                                    | executed_at         |
| 011_create_special_dates_table.php               | 2026-12-02 14:30:45 |
| 012_extend_special_dates_with_overrides.php      | 2026-12-02 14:30:45 |
```

## Troubleshooting

### Problem: "special_dates table does not exist" error when running migration 012

**Solution:** Migration 011 may not have run successfully. Check:
1. Run migration 011 manually: `php includes/db/migrations/011_create_special_dates_table.php`
2. Verify special_dates table exists in PhpMyAdmin
3. Check database error logs

### Problem: Columns already exist error

**Solution:** Migrations are designed to be idempotent (safe to run multiple times). If you see "already exists" messages, it means the migration has already been applied. This is normal.

### Problem: Foreign key constraint error

**Solution:** Ensure the `courts` table exists and has records. If not:
1. Check that you've run earlier migrations that create the courts table
2. Seed sample court data if needed

## Migration Specification Summary

### Migration 011: Create Special Dates Table
- **Purpose:** Create base table for special date pricing overrides
- **Columns:** id, court_id, date, peak_rate, offpeak_rate, peak_start_time, peak_end_time, created_at, updated_at
- **Constraints:** Foreign key on courts.id, unique key on (court_id, date)
- **Idempotent:** Yes - uses `CREATE TABLE IF NOT EXISTS`

### Migration 012: Extend with Override Columns
- **Purpose:** Add columns for year-specific and pricing overrides, closure flagging
- **Columns Added:** year, override_peak_rate, override_offpeak_rate, override_peak_start_time, override_peak_end_time, is_closed
- **Index Added:** idx_court_date_year for efficient lookups
- **Backward Compatible:** Yes - all new columns are nullable or have sensible defaults
- **Idempotent:** Yes - checks if each column exists before adding

## Key Design Decisions

1. **Year-Specific Overrides:** `year` column is nullable. NULL means the special date applies every year. Set a specific year for one-time overrides.

2. **Nullable Override Columns:** All override_* columns are nullable, allowing partial overrides (e.g., override peak rate but keep default peak hours).

3. **is_closed Default:** Set to 0 (open) by default for safety. Explicitly set to 1 to close a facility on a special date.

4. **Composite Index:** `idx_court_date_year` enables efficient queries like:
   ```sql
   SELECT * FROM special_dates 
   WHERE court_id = ? AND date = ? AND (year IS NULL OR year = YEAR(NOW()))
   ```

5. **Decimal Precision:** 
   - Base rates: DECIMAL(10, 2) - up to 99,999,999.99 PHP
   - Override rates: DECIMAL(8, 2) - up to 999,999.99 PHP (smaller to encourage base rate usage)

## Next Steps

After verifying migrations:
1. Create pricing calculation logic that uses `is_closed`, `override_peak_rate`, `override_offpeak_rate`, `override_peak_start_time`, `override_peak_end_time`
2. Update booking creation flow to check special_dates before calculating rates
3. Implement admin interface to manage special dates
4. Add tests for edge cases (leap years, daylight saving time, etc.)
