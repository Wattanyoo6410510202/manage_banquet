<?php
// เครื่องคำนวณ Sales ROI ก่อนเสนอราคา ตามไฟล์ Hotel_S_Sales_ROI_Calculator.xlsx (ชีท "ฝ่ายขาย")
// คำนวณอย่างเดียว ไม่บันทึก — ค่าที่ผูกกับงานจริงให้กรอกในหน้าบัญชีงาน (finance.php)
include "config.php";
include_once __DIR__ . '/includes/sales_roi.php';

$role = strtolower($_SESSION['role'] ?? '');
if (!in_array($role, ['admin', 'staff', 'gm', 'sale', 'manager', 'account', 'accounting'])) {
    echo "<script>window.location.href='login.php?error=access_denied';</script>";
    exit;
}

$ready = sroiReady($conn);
if ($ready) {
    $m  = sroiMaster($conn);
    $in = sroiBlankInputs();
    $in['guests'] = 200;
    $r  = sroiCalculate($m, $in);
}

include "header.php";
sroiStyles();
?>
<div class="container-fluid p-0">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h4 class="mb-1 fw-bold text-dark"><i class="bi bi-calculator text-primary"></i> Sales ROI Calculator</h4>
            <small class="text-muted">
                Margin = กำไร ÷ รายได้สุทธิ · ROI = กำไร ÷ ต้นทุนรวม (ก่อนภาษีเงินได้นิติบุคคล; ส่วนลดรวม VAT แปลงเป็นก่อน VAT) —
                คำนวณอย่างเดียว ไม่บันทึก ค่าของงานจริงให้กรอกในหน้าบัญชีงาน
            </small>
        </div>
        <?php if (in_array($role, ['admin', 'gm', 'manager', 'account', 'accounting'])): ?>
            <a href="sales_roi_setting.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-database-gear"></i> ข้อมูลหลัก</a>
        <?php endif; ?>
    </div>

    <?php if (!$ready): ?>
        <div class="alert alert-warning">ยังไม่ได้สร้างตาราง Sales ROI — ให้ Admin กด <b>อัพเดทฐานข้อมูล</b> ในหน้าตั้งค่า</div>
    <?php else: ?>
        <div class="sroi-sheet">
            <div class="sroi-title"><span>S HATYAI HOTEL | SALES ROI CALCULATOR</span></div>
            <div class="sroi-body">
                <div class="row g-3">
                    <div class="col-xl-4"><?php sroiRenderForm($m, $in, ['autosave' => false]); ?></div>
                    <div class="col-xl-8"><?php sroiRenderResult($r); ?></div>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm mt-4">
            <div class="card-body small">
                <h6 class="fw-bold">คู่มือก่อนใช้งาน</h6>
                <ol class="mb-0">
                    <li>เลือกแพ็กเกจและกรอกจำนวนคน ช่องฟ้าอื่นมีค่าเริ่มต้น; ต้องตรวจวันจริงและยืนยันห้องว่าง</li>
                    <li>งานโต๊ะจีน/ไทยเซ็ตคิด 10 คน/โต๊ะ ปัดขึ้น; Buffet สมมติใช้ layout 330 คน ต้องยืนยันผังจริง</li>
                    <li>ห้องแถมใช้ต้นทุนเพิ่ม Amenities + ซักรีด + น้ำไฟ; อาหารเช้าแยก; เมื่อ Occupancy ≥ 70% คิดค่าเสียโอกาสเต็มส่วนต่างและต้องขอ GM</li>
                    <li>กรอกค่าใช้จ่ายพิเศษ เช่น วงดนตรี ดอกไม้ จอ LED รปภ. ค่าขนส่ง ค่าเช่าอุปกรณ์; รายได้เพิ่มและต้นทุนพิเศษต้องกรอกคู่กัน</li>
                    <li>กรอกราคาขั้นต่ำเดิมที่อนุมัติ (ก่อน VAT) และยืนยันเรต/ผังห้องทุกงาน; ถ้าไม่มีเรตเดิมให้ GM รับรองก่อน</li>
                    <li>สถานะ "รอตรวจสอบ" เป็นตัวล็อกเชิงนโยบาย — บัญชีต้องรับรองแพ็กเกจและต้นทุนกลางก่อนใช้งานจริง</li>
                    <li>ยอดขั้นต่ำและเพดานส่วนลดเป็นข้อเสนอ; ส่วนลดสูงสุดเพิ่มได้คำนวณหลังส่วนลดปัจจุบันและของแถม</li>
                    <li>มัดจำ 30%; ยืนยันยอดแขกและเงื่อนไขยกเลิก 7 วันก่อนงานตามเรตเดิม; บันทึกต้นทุนจริงหลังจบงาน</li>
                </ol>
            </div>
        </div>
        <?php sroiScript(false); ?>
    <?php endif; ?>
</div>
<?php include "footer.php"; ?>
