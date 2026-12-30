-- ค่าพลังงาน (น้ำ ไฟ แอร์) ครึ่งวัน = ครึ่งหนึ่งของเต็มวัน
-- ปรับเฉพาะช่วงที่ยังเป็นค่าตั้งต้น (เท่ากับเต็มวัน) ค่าที่บัญชีแก้ไว้เองแล้วไม่ถูกทับ
UPDATE `sroi_settings` h
  JOIN `sroi_settings` f ON f.`skey` = 'slot_energy_3'
   SET h.`value` = ROUND(f.`value` / 2, 2), h.`note` = 'ตั้งต้นครึ่งหนึ่งของเต็มวัน'
 WHERE h.`skey` IN ('slot_energy_1', 'slot_energy_2') AND h.`value` = f.`value`;
