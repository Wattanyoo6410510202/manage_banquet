-- Sales ROI: กรอกจำนวนแขกเป็นโต๊ะได้ (1 โต๊ะ = กี่คน ตั้งที่ ข้อมูลหลัก Sales ROI → ต้นทุนกลาง)
ALTER TABLE `sroi_event_inputs`
  ADD COLUMN IF NOT EXISTS `guest_tables` decimal(10,2) DEFAULT NULL COMMENT 'จำนวนโต๊ะที่กรอก; NULL = กรอกเป็นจำนวนคน';

INSERT IGNORE INTO `sroi_settings` (`skey`, `value`, `label`, `unit`, `note`, `sort_order`) VALUES
  ('pax_per_table', '10', '1 โต๊ะ = กี่คน', 'คน/โต๊ะ', 'ใช้แปลงเมื่อเลือกกรอกจำนวนแขกเป็นโต๊ะ', 2);
