-- เลิกใช้ "สถานะใบเสนอราคา" (workflow_status) แล้วใช้ช่อง "ผลการดำเนินงาน" (result) แทน
-- ย้ายค่าเดิมไปที่ result ก่อนลบคอลัมน์ รายงานขายจะได้ไม่เสียข้อมูลเก่า (ไม่ทับใบที่ระบุผลปิดงานไว้แล้ว)
SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',STRICT_ALL_TABLES');

ALTER TABLE `quotations` ADD COLUMN IF NOT EXISTS `workflow_status` varchar(100) DEFAULT NULL;

UPDATE `quotations` SET `updated_at` = `updated_at`, `result` = 'ยกเลิก'
 WHERE `workflow_status` = 'Cancelled';

UPDATE `quotations` SET `updated_at` = `updated_at`, `result` = 'ปิดงานไม่สำเร็จ'
 WHERE `workflow_status` = 'Lost Sale' AND COALESCE(`result`, '') NOT IN ('ปิดงานสำเร็จ', 'ปิดงานไม่สำเร็จ', 'ยกเลิก');

UPDATE `quotations` SET `updated_at` = `updated_at`, `result` = 'ปิดงานสำเร็จ'
 WHERE `workflow_status` IN ('ลูกค้าเซ็นยืนยัน', 'รับเงินมัดจำแล้ว', 'เปิด Function (BEO)')
   AND COALESCE(`result`, '') NOT IN ('ปิดงานสำเร็จ', 'ปิดงานไม่สำเร็จ', 'ยกเลิก');

UPDATE `quotations` SET `updated_at` = `updated_at`, `result` = 'รอการตัดสินใจ'
 WHERE (`workflow_status` LIKE 'Follow Up%'
        OR `workflow_status` IN ('ส่งใบเสนอราคาแล้ว', 'ลูกค้าต่อรองราคา', 'รออนุมัติส่วนลด', 'ส่งใบเสนอราคาใหม่ (Revision)'))
   AND COALESCE(`result`, '') = '';

ALTER TABLE `quotations` DROP COLUMN `workflow_status`;
