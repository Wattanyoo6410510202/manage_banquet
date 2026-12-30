-- เอาช่อง ที่มา Lead / ผลการดำเนินงาน / Inspection / Follow Up ออกจากใบเสนอราคา (ตาราง functions ของ EO ไม่ถูกแตะ)
-- ต้องรันหลัง 2026_12_30_x_drop_quotation_workflow_status.sql
-- ผลแพ้/ยกเลิกเดิมเก็บต่อไว้ใน "สาเหตุที่ปิดงานไม่ได้" (lost_reason) ให้รายงานขายยังนับถูก
-- approved_at (Confirmed) ไม่ลบ เพราะเป็นวันที่อนุมัติของระบบอนุมัติ
SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',STRICT_ALL_TABLES');

ALTER TABLE `quotations` ADD COLUMN IF NOT EXISTS `result` varchar(255) DEFAULT NULL;

UPDATE `quotations`
   SET `updated_at` = `updated_at`,
       `lost_reason` = IF(TRIM(COALESCE(`lost_reason`, '')) = '', 'ยกเลิก', CONCAT('ยกเลิก: ', `lost_reason`))
 WHERE `result` = 'ยกเลิก' AND COALESCE(`lost_reason`, '') NOT LIKE 'ยกเลิก%';

UPDATE `quotations`
   SET `updated_at` = `updated_at`, `lost_reason` = 'ปิดงานไม่สำเร็จ'
 WHERE `result` = 'ปิดงานไม่สำเร็จ' AND TRIM(COALESCE(`lost_reason`, '')) = '';

ALTER TABLE `quotations`
  DROP COLUMN IF EXISTS `lead_source`,
  DROP COLUMN IF EXISTS `result`,
  DROP COLUMN IF EXISTS `inspection_date`,
  DROP COLUMN IF EXISTS `follow_up_date`;
