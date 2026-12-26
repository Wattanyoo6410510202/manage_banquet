-- Sales ROI ฉบับปรับปรุง (Hotel_S_Sales_ROI_Calculator_v2.xlsx)
-- ช่วงวัน → ช่วงเวลา, ส่วนลด %, ค่าใช้จ่ายเพิ่มเติม, แรงงานกรอกเอง, เอา Occupancy/คอมมิชชั่นออก,
-- ค่าทำความสะอาด 400, ค่ารับชำระ 3%, ค่าคงที่จัดสรร 0, ROI ตามจริง (บัญชีกรอก), ค่าพลัง

-- ช่วงเวลา: ยอดขั้นต่ำ / เพดานส่วนลด / ค่าพลังงาน (ค่าพลังงานตั้งต้นจากค่าน้ำไฟเดิม)
INSERT IGNORE INTO `sroi_settings` (`skey`, `value`, `label`, `unit`, `note`, `sort_order`)
SELECT CONCAT('slot_min_', n), m, CONCAT('ยอดขั้นต่ำ ', t), 'บาทก่อน VAT', '', 30 + n FROM
  (SELECT 1 n, 'ครึ่งวันเช้า' t, '15000' m UNION SELECT 2, 'ครึ่งวันบ่าย', '15000' UNION SELECT 3, 'เต็มวัน', '30000'
   UNION SELECT 4, 'เย็น', '40000' UNION SELECT 5, 'เหมาทั้งวัน', '60000') s;
INSERT IGNORE INTO `sroi_settings` (`skey`, `value`, `label`, `unit`, `note`, `sort_order`)
SELECT CONCAT('slot_cap_', n), '0.10', CONCAT('เพดานส่วนลด+ของแถม ', t), '%', '', 40 + n FROM
  (SELECT 1 n, 'ครึ่งวันเช้า' t UNION SELECT 2, 'ครึ่งวันบ่าย' UNION SELECT 3, 'เต็มวัน' UNION SELECT 4, 'เย็น' UNION SELECT 5, 'เหมาทั้งวัน') s;
INSERT IGNORE INTO `sroi_settings` (`skey`, `value`, `label`, `unit`, `note`, `sort_order`)
SELECT CONCAT('slot_energy_', n), COALESCE((SELECT `value` FROM `sroi_settings` WHERE `skey` = 'utilities'), '3500'),
       CONCAT('ค่าพลังงาน (น้ำ ไฟ แอร์) ', t), 'บาท', '', 50 + n FROM
  (SELECT 1 n, 'ครึ่งวันเช้า' t UNION SELECT 2, 'ครึ่งวันบ่าย' UNION SELECT 3, 'เต็มวัน' UNION SELECT 4, 'เย็น' UNION SELECT 5, 'เหมาทั้งวัน') s;

INSERT IGNORE INTO `sroi_settings` (`skey`, `value`, `label`, `unit`, `note`, `sort_order`) VALUES
  ('tier_margin_1', '0.35', 'งบส่วนลด ขั้น 1: Margin ก่อนลดตั้งแต่', '%', '', 60), ('tier_cap_1', '0.01', 'งบส่วนลด ขั้น 1: ให้ได้ไม่เกิน', '%', '', 61),
  ('tier_margin_2', '0.40', 'งบส่วนลด ขั้น 2: Margin ก่อนลดตั้งแต่', '%', '', 62), ('tier_cap_2', '0.03', 'งบส่วนลด ขั้น 2: ให้ได้ไม่เกิน', '%', '', 63),
  ('tier_margin_3', '0.45', 'งบส่วนลด ขั้น 3: Margin ก่อนลดตั้งแต่', '%', '', 64), ('tier_cap_3', '0.05', 'งบส่วนลด ขั้น 3: ให้ได้ไม่เกิน', '%', '', 65),
  ('tier_margin_4', '0.50', 'งบส่วนลด ขั้น 4: Margin ก่อนลดตั้งแต่', '%', '', 66), ('tier_cap_4', '0.08', 'งบส่วนลด ขั้น 4: ให้ได้ไม่เกิน', '%', '', 67),
  ('tier_margin_5', '0.55', 'งบส่วนลด ขั้น 5: Margin ก่อนลดตั้งแต่', '%', '', 68), ('tier_cap_5', '0.10', 'งบส่วนลด ขั้น 5: ให้ได้ไม่เกิน', '%', '', 69),
  ('grade_c', '0.30', 'ระดับ C: Margin ตั้งแต่', '%', '', 70), ('grade_b', '0.35', 'ระดับ B: Margin ตั้งแต่', '%', '', 71),
  ('grade_a', '0.40', 'ระดับ A: Margin ตั้งแต่', '%', '', 72), ('grade_aplus', '0.45', 'ระดับ A+: Margin ตั้งแต่ (ค่าพลังเต็ม 100)', '%', '', 73);

UPDATE `sroi_settings` SET `value` = '400', `note` = 'ปรับจาก 1,200' WHERE `skey` = 'cleaning';
UPDATE `sroi_settings` SET `value` = '0',   `note` = 'เอาออก (ตั้งเป็น 0)' WHERE `skey` = 'fixed_alloc';
UPDATE `sroi_settings` SET `value` = '0.03', `note` = 'ปรับจาก 1%' WHERE `skey` = 'payment_fee_pct';

DELETE FROM `sroi_settings` WHERE `skey` IN ('commission_pct','guests_per_staff','service_wage','kitchen_wage','min_staff','utilities',
  'min_weekday','min_holiday','min_peak','cap_weekday','cap_holiday','cap_peak');

ALTER TABLE `sroi_event_inputs`
  ADD COLUMN IF NOT EXISTS `time_slot` varchar(30) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS `discount_pct` decimal(6,4) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `price_unit` decimal(12,2) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `food_cost_unit` decimal(12,2) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `room_fee` decimal(12,2) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `addons` text DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `labor` text DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `overrides` text DEFAULT NULL;

-- ROI ตามจริง (ฝ่ายบัญชีกรอกหลังจบงาน)
CREATE TABLE IF NOT EXISTS `sroi_actuals` (
  `function_id` int(11) NOT NULL,
  `net_revenue` decimal(12,2) DEFAULT NULL,
  `food` decimal(12,2) DEFAULT NULL,
  `beverage` decimal(12,2) DEFAULT NULL,
  `energy` decimal(12,2) DEFAULT NULL,
  `cleaning` decimal(12,2) DEFAULT NULL,
  `labor` decimal(12,2) DEFAULT NULL,
  `payment_fee` decimal(12,2) DEFAULT NULL,
  `decor_av` decimal(12,2) DEFAULT NULL,
  `other` decimal(12,2) DEFAULT NULL,
  `updated_by` varchar(100) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`function_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
