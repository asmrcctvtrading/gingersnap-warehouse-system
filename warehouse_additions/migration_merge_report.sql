-- migration_merge_report.sql
-- Run in phpMyAdmin: yitrmcft_gingersnaps → Import → this file
-- Safe to re-run: CREATE TABLE IF NOT EXISTS + INSERT IGNORE

CREATE TABLE IF NOT EXISTS `coordinator_commitments` (
  `commitment_id`  INT          NOT NULL AUTO_INCREMENT,
  `po_id`          INT          NOT NULL,
  `coordinator_id` INT          NOT NULL,
  `market`         VARCHAR(20)  NOT NULL,  -- LOCAL / EXPORT_SG / EXPORT_MY / EXPORT_ID / EXPORT_SM
  `committed_qty`  INT          NOT NULL DEFAULT 0,
  `notes`          TEXT         DEFAULT NULL,
  `committed_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`commitment_id`),
  UNIQUE KEY `uq_po_market` (`po_id`, `market`),
  KEY `idx_cc_po`   (`po_id`),
  KEY `idx_cc_coord`(`coordinator_id`),
  CONSTRAINT `cc_ibfk_po`   FOREIGN KEY (`po_id`)          REFERENCES `purchase_orders` (`po_id`),
  CONSTRAINT `cc_ibfk_user` FOREIGN KEY (`coordinator_id`) REFERENCES `users` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `permissions` (`module_key`, `action_key`, `label`) VALUES
  ('merge_report', 'view',   'View Merge Report'),
  ('merge_report', 'commit', 'Commit Quantities (Merge Report)');

-- Role 1 (Admin), 2 (Warehouse Manager): all permissions
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
  SELECT r.role_id, p.permission_id
  FROM roles r CROSS JOIN permissions p
  WHERE r.role_id IN (1, 2) AND p.module_key = 'merge_report';

-- Role 3 (Coordinator): view + commit
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
  SELECT r.role_id, p.permission_id
  FROM roles r CROSS JOIN permissions p
  WHERE r.role_id = 3 AND p.module_key = 'merge_report'
    AND p.action_key IN ('view', 'commit');

-- Role 5 (Viewer): view only
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
  SELECT r.role_id, p.permission_id
  FROM roles r CROSS JOIN permissions p
  WHERE r.role_id = 5 AND p.module_key = 'merge_report'
    AND p.action_key = 'view';
