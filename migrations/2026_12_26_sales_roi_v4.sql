-- เกณฑ์การวัดที่แก้ไขได้บนเว็บ (เดิมเป็นภาพจาก Excel)
CREATE TABLE IF NOT EXISTS `sroi_criteria` (
  `skey` varchar(30) NOT NULL,
  `data` text NOT NULL,
  `updated_by` varchar(100) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`skey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
