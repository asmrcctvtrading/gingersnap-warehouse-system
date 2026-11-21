-- migration_gp_direction.sql
-- Adds gp_direction ENUM and parent_gp_id (self-referencing FK) to gatepasses.
-- Safe to re-run: columns and FK are only added if they do not already exist.

DROP PROCEDURE IF EXISTS _AddCol;
DELIMITER $$
CREATE PROCEDURE _AddCol(tbl VARCHAR(64), col VARCHAR(64), def TEXT)
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME   = tbl
      AND COLUMN_NAME  = col
  ) THEN
    SET @sql = CONCAT('ALTER TABLE `', tbl, '` ADD COLUMN `', col, '` ', def);
    PREPARE stmt FROM @sql;
    EXECUTE stmt;
    DEALLOCATE PREPARE stmt;
  END IF;
END$$
DELIMITER ;

CALL _AddCol('gatepasses', 'gp_direction', "ENUM('OUTBOUND','INBOUND') NULL AFTER `gp_type`");
CALL _AddCol('gatepasses', 'parent_gp_id', "INT NULL AFTER `grn_id`");

DROP PROCEDURE IF EXISTS _AddCol;

-- Self-referencing FK: only added if the constraint does not already exist
DROP PROCEDURE IF EXISTS _AddParentFK;
DELIMITER $$
CREATE PROCEDURE _AddParentFK()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA     = DATABASE()
      AND TABLE_NAME       = 'gatepasses'
      AND CONSTRAINT_NAME  = 'gp_ibfk_parent'
  ) THEN
    ALTER TABLE `gatepasses`
      ADD CONSTRAINT `gp_ibfk_parent`
      FOREIGN KEY (`parent_gp_id`) REFERENCES `gatepasses` (`gp_id`)
      ON DELETE SET NULL;
  END IF;
END$$
DELIMITER ;

CALL _AddParentFK();
DROP PROCEDURE IF EXISTS _AddParentFK;

-- Verify (run these manually in phpMyAdmin after import):
-- SHOW COLUMNS FROM gatepasses LIKE 'gp_direction';
-- SHOW COLUMNS FROM gatepasses LIKE 'parent_gp_id';
