-- Sales ROI Calculator (ตามไฟล์ Hotel_S_Sales_ROI_Calculator.xlsx)
-- ข้อมูลหลัก 3 ชีท: แพ็กเกจ / ต้นทุนกลาง / ห้องแถม + ค่าที่ฝ่ายขายกรอกต่องาน
-- แก้ค่าได้ที่หน้า sales_roi_setting.php (ฝ่ายบัญชีรับรองข้อมูล)

-- ชีท "แพ็กเกจ"
CREATE TABLE IF NOT EXISTS `sroi_packages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `event_type` varchar(50) NOT NULL DEFAULT '',
  `pax_per_unit` int(11) NOT NULL DEFAULT 1,
  `food_price_vat` decimal(12,2) NOT NULL DEFAULT 0,
  `food_cost_unit` decimal(12,2) NOT NULL DEFAULT 0,
  `room_fee_vat` decimal(12,2) NOT NULL DEFAULT 0,
  `min_pax` int(11) NOT NULL DEFAULT 1,
  `max_pax` int(11) NOT NULL DEFAULT 500,
  `target_margin` decimal(6,4) NOT NULL DEFAULT 0.4,
  `min_margin` decimal(6,4) NOT NULL DEFAULT 0.35,
  `status` varchar(20) NOT NULL DEFAULT 'ตรวจสอบ',
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sroi_pkg_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `sroi_packages`
  (`name`, `event_type`, `pax_per_unit`, `food_price_vat`, `food_cost_unit`, `room_fee_vat`, `min_pax`, `max_pax`, `target_margin`, `min_margin`, `status`, `sort_order`) VALUES
  ('ประชุมครึ่งวัน Room only',       'ประชุม',   1, 0,    0,       25000, 1,   500, 0.60, 0.50, 'ตรวจสอบ', 1),
  ('ประชุมครึ่งวัน 1 Break',         'ประชุม',   1, 50,   25,      25000, 50,  500, 0.50, 0.40, 'ตรวจสอบ', 2),
  ('สัมมนาเต็มวัน 2 Break + Lunch',  'สัมมนา',   1, 450,  200,     50000, 50,  330, 0.45, 0.40, 'ตรวจสอบ', 3),
  ('งานเลี้ยง Buffet 350',           'งานเลี้ยง', 1, 350,  131.57,  0,     50,  330, 0.40, 0.35, 'ตรวจสอบ', 4),
  ('งานเลี้ยง Buffet 400',           'งานเลี้ยง', 1, 400,  149.83,  0,     50,  330, 0.40, 0.35, 'ตรวจสอบ', 5),
  ('งานเลี้ยง Buffet 450',           'งานเลี้ยง', 1, 450,  168.40,  0,     50,  330, 0.40, 0.35, 'ตรวจสอบ', 6),
  ('งานเลี้ยง Buffet 500',           'งานเลี้ยง', 1, 500,  188.04,  0,     50,  330, 0.40, 0.35, 'ตรวจสอบ', 7),
  ('งานเลี้ยง ไทยเซ็ต 3000',         'งานเลี้ยง', 10, 3000, 1039.85, 0,     50,  450, 0.40, 0.35, 'ตรวจสอบ', 8),
  ('งานเลี้ยง ไทยเซ็ต 3500',         'งานเลี้ยง', 10, 3500, 1090.20, 0,     50,  450, 0.40, 0.35, 'ตรวจสอบ', 9),
  ('งานเลี้ยง ไทยเซ็ต 4000',         'งานเลี้ยง', 10, 4000, 1251.03, 0,     50,  450, 0.40, 0.35, 'ตรวจสอบ', 10),
  ('งานเลี้ยง โต๊ะจีน 3500',          'งานเลี้ยง', 10, 3500, 1586.68, 0,     50,  450, 0.40, 0.35, 'ตรวจสอบ', 11),
  ('งานแต่ง โต๊ะจีน 4200',           'งานแต่ง',  10, 4200, 1594.06, 0,     100, 450, 0.45, 0.40, 'ตรวจสอบ', 12),
  ('งานแต่ง โต๊ะจีน 4500',           'งานแต่ง',  10, 4500, 1871.13, 0,     100, 450, 0.45, 0.40, 'ตรวจสอบ', 13),
  ('งานแต่ง Buffet 500',             'งานแต่ง',  1, 500,  188.04,  0,     100, 330, 0.45, 0.40, 'ตรวจสอบ', 14),
  ('ข้าวกล่อง 150',                  'งานเลี้ยง', 1, 150,  57.57,   25000, 50,  500, 0.40, 0.35, 'ตรวจสอบ', 15),
  ('ข้าวกล่อง 270',                  'งานเลี้ยง', 1, 270,  82.03,   25000, 50,  500, 0.40, 0.35, 'ตรวจสอบ', 16);

-- ชีท "ต้นทุนกลาง" (key/value)
CREATE TABLE IF NOT EXISTS `sroi_settings` (
  `skey` varchar(40) NOT NULL,
  `value` varchar(50) NOT NULL DEFAULT '',
  `label` varchar(100) NOT NULL DEFAULT '',
  `unit` varchar(30) NOT NULL DEFAULT '',
  `note` varchar(255) NOT NULL DEFAULT '',
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`skey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `sroi_settings` (`skey`, `value`, `label`, `unit`, `note`, `sort_order`) VALUES
  ('vat',               '0.07',    'VAT',                        '%',             'ถอด VAT จากราคาขายรวมภาษี', 1),
  ('guests_per_staff',  '25',      'แขกต่อพนักงานบริการ',          'คน',            'สมมติฐาน', 2),
  ('service_wage',      '600',     'ค่าแรงบริการ/คน/งาน',          'บาท',           'รวม OT ตามสมมติฐาน', 3),
  ('kitchen_wage',      '20',      'ค่าแรงครัว/แขก',               'บาท',           'ไม่รวมในอาหาร หากซ้ำให้ปรับ', 4),
  ('utilities',         '3500',    'ค่าไฟน้ำ/งาน',                 'บาท',           'สมมติฐาน', 5),
  ('cleaning',          '1200',    'ทำความสะอาด/งาน',             'บาท',           'สมมติฐาน', 6),
  ('consumables',       '15',      'วัสดุสิ้นเปลือง/แขก',            'บาท',           'สมมติฐาน', 7),
  ('av_setup',          '2500',    'AV/จัดสถานที่',                'บาท',           'สมมติฐาน', 8),
  ('wedding_decor',     '8000',    'ตกแต่งงานแต่งเพิ่ม',             'บาท',           'สมมติฐาน', 9),
  ('fixed_alloc',       '5000',    'ค่าใช้จ่ายคงที่จัดสรร/งาน',       'บาท',           'รวมค่าเช่า ค่าเสื่อม บริหาร ตามสมมติฐาน', 10),
  ('commission_pct',    '0.03',    'ค่าขาย/คอมมิชชั่น',             '% รายได้สุทธิ',   'สมมติฐาน', 11),
  ('payment_fee_pct',   '0.01',    'ค่ารับชำระ',                   '% รายได้สุทธิ',   'สมมติฐาน', 12),
  ('risk_pct',          '0.02',    'สำรองความเสี่ยง',               '% รายได้สุทธิ',   'สมมติฐาน', 13),
  ('min_weekday',       '25000',   'ขั้นต่ำวันธรรมดา',               'บาทก่อน VAT',   'เสนอใหม่', 14),
  ('min_holiday',       '45000',   'ขั้นต่ำวันหยุด',                 'บาทก่อน VAT',   'เสนอใหม่', 15),
  ('min_peak',          '60000',   'ขั้นต่ำ Peak',                  'บาทก่อน VAT',   'เสนอใหม่', 16),
  ('cap_weekday',       '0.10',    'เพดานวันธรรมดา',               '%',             'เสนอใหม่', 17),
  ('cap_holiday',       '0.05',    'เพดานวันหยุด',                 '%',             'เสนอใหม่', 18),
  ('cap_peak',          '0.03',    'เพดาน Peak',                  '%',             'เสนอใหม่', 19),
  ('board_min_margin',  '0.25',    'Margin กรรมการขั้นต่ำ',          '%',             'เสนอใหม่', 20),
  ('cost_status',       'ตรวจสอบ', 'สถานะรับรองต้นทุนกลาง',        'สถานะ',          'บัญชีเปลี่ยนเป็น รับรองแล้ว หลังตรวจครบ', 21),
  ('breakfast_cost',    '80',      'ต้นทุนอาหารเช้า/คน',            'บาท',           'สมมติฐาน', 22),
  ('min_staff',         '2',       'ค่าแรงขั้นต่ำ/งาน',              'คน',            'สมมติฐาน', 23);

-- ชีท "ห้องแถม" (ต้นทุนเพิ่มจริง ไม่ใช่ราคาขาย; ต้นทุนเพิ่ม/คืน = Amenities + ซักรีด + น้ำไฟ)
CREATE TABLE IF NOT EXISTS `sroi_rooms` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(60) NOT NULL,
  `amenities` decimal(10,2) NOT NULL DEFAULT 0,
  `laundry` decimal(10,2) NOT NULL DEFAULT 0,
  `utilities` decimal(10,2) NOT NULL DEFAULT 0,
  `full_cost` decimal(10,2) NOT NULL DEFAULT 0,
  `group_rate_vat` decimal(10,2) NOT NULL DEFAULT 0,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sroi_room_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `sroi_rooms` (`name`, `amenities`, `laundry`, `utilities`, `full_cost`, `group_rate_vat`, `sort_order`) VALUES
  ('Standard Double', 53,  78,  113, 1040, 1100, 1),
  ('Standard Twin',   53,  110, 113, 1100, 1100, 2),
  ('Junior',          89,  106, 171, 1370, 1500, 3),
  ('Exclusive',       89,  106, 225, 1850, 2400, 4),
  ('Family',          170, 250, 225, 2070, 2300, 5);

-- ช่องสีฟ้าที่ฝ่ายขายกรอก ต่องาน (EO หรือใบเสนอราคา)
CREATE TABLE IF NOT EXISTS `sroi_event_inputs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `function_id` int(11) DEFAULT NULL,
  `quotation_id` int(11) DEFAULT NULL,
  `price_basis` varchar(10) NOT NULL DEFAULT 'package',
  `package_id` int(11) DEFAULT NULL,
  `guests` int(11) NOT NULL DEFAULT 0,
  `day_type` varchar(20) NOT NULL DEFAULT 'ธรรมดา',
  `cash_discount_vat` decimal(12,2) NOT NULL DEFAULT 0,
  `room_id` int(11) DEFAULT NULL,
  `room_nights` int(11) NOT NULL DEFAULT 0,
  `breakfasts` int(11) NOT NULL DEFAULT 0,
  `occupancy` decimal(5,4) NOT NULL DEFAULT 0.45,
  `extra_cost` decimal(12,2) NOT NULL DEFAULT 0,
  `extra_income_vat` decimal(12,2) NOT NULL DEFAULT 0,
  `venue_confirmed` tinyint(1) NOT NULL DEFAULT 0,
  `rate_confirmed` tinyint(1) NOT NULL DEFAULT 0,
  `prior_min_price` decimal(12,2) NOT NULL DEFAULT 0,
  `updated_by` varchar(100) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sroi_function` (`function_id`),
  UNIQUE KEY `uq_sroi_quotation` (`quotation_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
