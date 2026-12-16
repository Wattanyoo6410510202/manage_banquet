<?php
// เกณฑ์ ROI & เครื่องคำนวณราคา/อนุมัติ ตามไฟล์ Hotel_S_Banquet_ROI.xlsx (ชีท 01 Policy, 02, 03, 07 Calculator, 08 Approval)
include "config.php";
include_once __DIR__ . '/includes/roi_policy.php';

$role = strtolower($_SESSION['role'] ?? '');
if (!in_array($role, ['admin', 'staff', 'gm', 'sale', 'manager', 'account', 'accounting'])) {
    echo "<script>window.location.href='login.php?error=access_denied';</script>";
    exit;
}

$categories = roiEventCategories();
$min_sales  = roiMinimumSales();
$day_caps   = roiDayCaps();
$grades     = roiGradeTable();

include "header.php";
?>
<div class="container-fluid p-0">
    <div class="mb-4">
        <h4 class="mb-1 fw-bold text-dark"><i class="bi bi-percent text-primary"></i> เกณฑ์ ROI & คำนวณราคา</h4>
        <small class="text-muted">
            ROI = กำไร ÷ ต้นทุนรวม × 100 · Profit Margin = กำไร ÷ รายได้สุทธิ × 100 (หลังต้นทุนครบ ไม่รวม VAT) —
            เช่น ขาย 100,000 ต้นทุน 60,000 กำไร 40,000 → ROI 66.67% / Margin 40%
        </small>
    </div>

    <div class="row g-4">
        <!-- ===== เครื่องคำนวณ (07 Calculator) ===== -->
        <div class="col-lg-5">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h5 class="card-title mb-3 text-primary"><i class="bi bi-calculator"></i> เครื่องคำนวณก่อนเสนอราคา</h5>
                    <form id="roiCalc" class="small" oninput="calcRoi()" onchange="calcRoi()">
                        <div class="row g-2">
                            <div class="col-12">
                                <label class="form-label fw-bold mb-0">ประเภทงาน</label>
                                <select id="cat" class="form-select form-select-sm">
                                    <option value="0.35" data-target="0.40">เกณฑ์ทั่วไป (เป้า 40% / ขั้นต่ำ 35%)</option>
                                    <?php foreach ($categories as $key => [$name, $target, $min]): ?>
                                        <option value="<?= $min ?>" data-target="<?= $target ?>"><?= htmlspecialchars($name) ?> (เป้า <?= $target * 100 ?>% / ขั้นต่ำ <?= $min * 100 ?>%)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label fw-bold mb-0">ช่วงเวลา</label>
                                <select id="slot" class="form-select form-select-sm">
                                    <option value="">— ไม่ใช้ —</option>
                                    <?php foreach ($min_sales as $slot => $vals): ?>
                                        <option value="<?= htmlspecialchars(json_encode($vals)) ?>"><?= htmlspecialchars($slot) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label fw-bold mb-0">ช่วงวัน</label>
                                <select id="day" class="form-select form-select-sm">
                                    <?php $i = 0; foreach ($day_caps as $k => [$label, $cap]): ?>
                                        <option value="<?= $i++ ?>" data-cap="<?= $cap ?>"><?= htmlspecialchars($label) ?> (เพดาน <?= $cap * 100 ?>%)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-12"><hr class="my-2"><b>ยอดขาย (ไม่รวม VAT)</b></div>
                            <?php
                            $fields = [
                                'gross'    => ['ยอดก่อนลด', 150000],
                                'discount' => ['ส่วนลดเงินสด', 5000],
                            ];
                            $costs = [
                                'food'   => ['อาหาร', 45000],
                                'labor'  => ['แรงงาน / OT', 12000],
                                'util'   => ['น้ำไฟ', 5000],
                                'other'  => ['อื่น ๆ / คอมมิชชั่น', 8000],
                                'fixed'  => ['คงที่จัดสรร / เผื่อ', 10000],
                            ];
                            $gifts = [
                                'rooms'    => ['ห้องแถม (คืน)', 0],
                                'roomCost' => ['ต้นทุนต่อคืน', 244],
                                'roomOpp'  => ['ค่าเสียโอกาสต่อคืน', 0],
                                'giftOther'=> ['ของแถมอื่น (ต้นทุน)', 0],
                            ];
                            $mins = [
                                'minPkg'   => ['ขั้นต่ำตามแพ็กเกจ', 0],
                                'minOld'   => ['ขั้นต่ำราคาเดิมที่อนุมัติ', 0],
                            ];
                            $render = function ($arr) {
                                foreach ($arr as $k => [$label, $val]) {
                                    echo '<div class="col-6"><label class="form-label mb-0">' . htmlspecialchars($label) . '</label>'
                                       . '<input type="number" step="0.01" min="0" id="' . $k . '" value="' . $val . '" class="form-control form-control-sm text-end bg-info bg-opacity-10"></div>';
                                }
                            };
                            $render($fields);
                            ?>
                            <div class="col-12"><hr class="my-2"><b>ต้นทุน</b></div>
                            <?php $render($costs); ?>
                            <div class="col-12"><hr class="my-2"><b>สิทธิประโยชน์ / ห้องแถม</b></div>
                            <?php $render($gifts); ?>
                            <div class="col-6">
                                <label class="form-label mb-0">Occupancy (%)</label>
                                <input type="number" step="1" min="0" max="100" id="occ" value="45" class="form-control form-control-sm text-end bg-info bg-opacity-10">
                            </div>
                            <div class="col-12"><hr class="my-2"><b>ยอดขั้นต่ำอื่น</b></div>
                            <?php $render($mins); ?>
                            <div class="col-12 mt-2">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="confirmed">
                                    <label class="form-check-label" for="confirmed">ยืนยันต้นทุน / ห้องว่าง / สัญญาแล้ว</label>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- ===== ผลคำนวณ ===== -->
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-body">
                    <h5 class="card-title mb-3 text-success"><i class="bi bi-clipboard-data"></i> ผลคำนวณ</h5>
                    <div class="row g-3 text-center mb-3">
                        <div class="col"><small class="text-muted d-block">Profit Margin หลังลด</small><h4 id="rMargin" class="mb-0">-</h4></div>
                        <div class="col"><small class="text-muted d-block">ROI หลังลด</small><h4 id="rRoi" class="mb-0">-</h4></div>
                        <div class="col"><small class="text-muted d-block">เกรด</small><h4 id="rGrade" class="mb-0">-</h4></div>
                        <div class="col"><small class="text-muted d-block">ผลอนุมัติ</small><h5 class="mb-0"><span id="rStatus" class="badge bg-secondary">-</span></h5></div>
                    </div>
                    <table class="table table-sm small mb-0">
                        <tbody id="rTable"></tbody>
                    </table>
                    <ul id="rReasons" class="small text-danger mt-2 mb-0"></ul>
                </div>
            </div>

            <!-- ===== ตารางเกณฑ์ ===== -->
            <div class="row g-4">
                <div class="col-md-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body">
                            <h6 class="fw-bold">เกณฑ์อนุมัติการขาย (หลังส่วนลด)</h6>
                            <table class="table table-sm small mb-0">
                                <thead><tr><th>ระดับ</th><th>Margin</th><th>ROI</th><th>อนุมัติ</th></tr></thead>
                                <tbody>
                                <?php foreach ($grades as $i => [$gr, $min, $auth, $cls, $hex]): $max = $i > 0 ? $grades[$i - 1][1] : null; ?>
                                    <tr>
                                        <td class="fw-bold" style="color:<?= $hex ?>"><?= $gr ?></td>
                                        <?php if ($min === -INF): ?>
                                            <td>&lt; <?= roiPct($grades[$i - 1][1], 0) ?></td><td>&lt; <?= roiPct(roiFromMargin($grades[$i - 1][1])) ?></td>
                                        <?php else: ?>
                                            <td><?= roiPct($min, 0) ?><?= $max ? '–' . roiPct($max, 0) : '+' ?></td>
                                            <td><?= roiPct(roiFromMargin($min)) ?><?= $max ? '–' . roiPct(roiFromMargin($max)) : '+' ?></td>
                                        <?php endif; ?>
                                        <td><?= $auth ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body">
                            <h6 class="fw-bold">อำนาจให้ส่วนลด + ของแถม (ฝ่ายขาย)</h6>
                            <table class="table table-sm small mb-0">
                                <thead><tr><th>Margin ก่อนลด</th><th>ROI ก่อนลด</th><th>เพดาน</th></tr></thead>
                                <tbody>
                                <?php $caps = roiDiscountCapTable(); foreach ($caps as $i => [$min, $cap]): ?>
                                    <tr>
                                        <?php if ($min === -INF): ?>
                                            <td>&lt; <?= roiPct($caps[$i - 1][0], 0) ?></td><td>&lt; <?= roiPct(roiFromMargin($caps[$i - 1][0])) ?></td><td>ไม่มีอำนาจให้ส่วนลด</td>
                                        <?php else: ?>
                                            <td><?= roiPct($min, 0) ?>+</td><td><?= roiPct(roiFromMargin($min)) ?>+</td><td><?= roiPct($cap, 0) ?></td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            <div class="text-muted small mt-2">ใช้เพดานที่ต่ำกว่าระหว่าง "ตามกำไร" กับ "ตามวัน" · วันที่มีงานรอจอง → GM อนุมัติ</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-7">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body">
                            <h6 class="fw-bold">ROI แยกตามประเภทงาน</h6>
                            <table class="table table-sm small mb-0">
                                <thead><tr><th>ประเภทงาน</th><th>Margin เป้า</th><th>ROI เป้า</th><th>Margin ขั้นต่ำ</th><th>ROI ขั้นต่ำ</th></tr></thead>
                                <tbody>
                                <?php foreach ($categories as [$name, $target, $min]): ?>
                                    <tr><td><?= htmlspecialchars($name) ?></td><td><?= roiPct($target, 0) ?></td><td><?= roiPct(roiFromMargin($target)) ?></td><td><?= roiPct($min, 0) ?></td><td><?= roiPct(roiFromMargin($min)) ?></td></tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-md-5">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body">
                            <h6 class="fw-bold">ยอดขายขั้นต่ำตามช่วงเวลา</h6>
                            <table class="table table-sm small mb-2">
                                <thead><tr><th>ช่วงเวลา</th><th class="text-end">จ–พฤ</th><th class="text-end">ศ–อา</th><th class="text-end">พิเศษ</th></tr></thead>
                                <tbody>
                                <?php foreach ($min_sales as $slot => $v): ?>
                                    <tr><td><?= htmlspecialchars($slot) ?></td><?php foreach ($v as $x): ?><td class="text-end"><?= number_format($x) ?></td><?php endforeach; ?></tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            <div class="text-muted small">
                                มัดจำ 30% / ก่อนงาน 7 วัน 40% / วันงาน 30% · ห้องแถม: occupancy ต่ำกว่า 70% จึงพิจารณาได้, 85% ขึ้นไปห้ามฝ่ายขายแถมเอง
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    // สูตรเดียวกับชีท "07 Calculator" ใน Hotel_S_Banquet_ROI.xlsx
    const DISCOUNT_CAPS = <?= json_encode(array_map(fn($r) => [is_infinite($r[0]) ? -1 : $r[0], $r[1]], roiDiscountCapTable())) ?>;
    const GRADES = <?= json_encode(array_map(fn($r) => [$r[0], is_infinite($r[1]) ? -1 : $r[1], $r[2], $r[4]], roiGradeTable())) ?>;

    const v = id => parseFloat(document.getElementById(id).value) || 0;
    const fmt = n => n.toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const pct = n => (n * 100).toFixed(2) + '%';

    function calcRoi() {
        const catSel = document.getElementById('cat');
        const minMargin = parseFloat(catSel.value);
        const targetMargin = parseFloat(catSel.selectedOptions[0].dataset.target);
        const daySel = document.getElementById('day');
        const dayIdx = parseInt(daySel.value, 10);
        const dayCap = parseFloat(daySel.selectedOptions[0].dataset.cap);
        const slot = document.getElementById('slot').value;
        const minSlot = slot ? JSON.parse(slot)[dayIdx] : 0;

        const gross = v('gross'), discount = v('discount');
        const rooms = v('rooms'), occ = v('occ') / 100;
        const confirmed = document.getElementById('confirmed').checked;

        const costBefore = v('food') + v('labor') + v('util') + v('other') + v('fixed');   // B20
        const giftCost = rooms * (v('roomCost') + v('roomOpp')) + v('giftOther');           // B21
        const net = gross - discount;                                                       // B22
        const totalCost = costBefore + giftCost;                                            // B23
        const profit = net - totalCost;                                                     // B24
        const preMargin = gross > 0 ? (gross - costBefore) / gross : 0;                     // B25
        const margin = net > 0 ? profit / net : 0;                                          // B26
        const roi = totalCost > 0 ? profit / totalCost : 0;                                 // B27
        let capByProfit = 0;                                                                // B28
        for (const [min, cap] of DISCOUNT_CAPS) { if (preMargin >= min) { capByProfit = cap; break; } }
        const benefitLimit = gross * Math.min(dayCap, capByProfit);                         // B29
        const benefitUsed = discount + giftCost;                                            // B30
        const minTotal = Math.max(minSlot, v('minPkg'), v('minOld'),
            minMargin < 1 ? totalCost / (1 - minMargin) : gross + 1);                       // B31
        const maxCashDiscount = Math.max(0, Math.min(benefitLimit - giftCost, gross - minTotal)); // B32

        // B33 ผลอนุมัติ
        const reasons = [];
        let status, cls;
        if (net <= 0 || totalCost <= 0 || rooms !== Math.floor(rooms) || occ > 1) {
            status = 'ตรวจข้อมูล'; cls = 'secondary';
        } else if (margin < 0.25) {
            status = 'ห้ามขาย'; cls = 'danger';
        } else if (margin < 0.30 || net < v('minOld')) {
            status = 'ขอกรรมการ'; cls = 'danger';
            if (net < v('minOld')) reasons.push('ยอดสุทธิต่ำกว่าราคาเดิมที่อนุมัติ');
        } else {
            if (margin < minMargin) reasons.push('Margin ต่ำกว่าขั้นต่ำของประเภทงาน (' + pct(minMargin) + ')');
            if (net < minTotal) reasons.push('ยอดสุทธิต่ำกว่ายอดขั้นต่ำรวม (' + fmt(minTotal) + ')');
            if (benefitUsed > benefitLimit) reasons.push('ส่วนลด + ของแถมเกินวงเงิน (' + fmt(benefitLimit) + ')');
            if (rooms > 0 && occ >= 0.70) reasons.push('แถมห้องขณะ occupancy ' + (occ * 100).toFixed(0) + '% (ต้องต่ำกว่า 70%)');
            if (!confirmed) reasons.push('ยังไม่ยืนยันต้นทุน / ห้องว่าง / สัญญา');
            if (reasons.length) { status = 'ขอ GM / ตรวจเงื่อนไข'; cls = 'warning'; }
            else { status = 'ฝ่ายขายขายได้'; cls = 'success'; }
        }
        if (rooms > 0 && occ >= 0.85) reasons.push('occupancy 85% ขึ้นไป ห้ามฝ่ายขายแถมห้องเอง');

        let grade = GRADES[GRADES.length - 1];
        for (const g of GRADES) { if (margin >= g[1]) { grade = g; break; } }

        document.getElementById('rMargin').textContent = pct(margin);
        document.getElementById('rMargin').style.color = grade[3];
        document.getElementById('rRoi').textContent = pct(roi);
        document.getElementById('rRoi').style.color = grade[3];
        document.getElementById('rGrade').innerHTML = grade[0] + ' <small class="fs-6 text-muted">' + grade[2] + '</small>';
        document.getElementById('rGrade').style.color = grade[3];
        const st = document.getElementById('rStatus');
        st.textContent = status; st.className = 'badge bg-' + cls;

        const rows = [
            ['ต้นทุนก่อนแถม', fmt(costBefore)],
            ['ต้นทุนแถมรวม', fmt(giftCost)],
            ['ยอดสุทธิ (หลังลด)', fmt(net)],
            ['ต้นทุนรวม', fmt(totalCost)],
            ['กำไร', fmt(profit)],
            ['Margin ก่อนลด', pct(preMargin)],
            ['Margin เป้า / ROI เป้า', pct(targetMargin) + ' / ' + pct(targetMargin / (1 - targetMargin))],
            ['เพดานตามกำไร / ตามวัน', pct(capByProfit) + ' / ' + pct(dayCap)],
            ['วงเงินสิทธิประโยชน์', fmt(benefitLimit)],
            ['ใช้สิทธิประโยชน์ (ส่วนลด + ของแถม)', fmt(benefitUsed)],
            ['ยอดขั้นต่ำรวม', fmt(minTotal)],
            ['ส่วนลดเงินสดสูงสุดที่ให้ได้', fmt(maxCashDiscount)],
        ];
        document.getElementById('rTable').innerHTML = rows
            .map(([k, val]) => `<tr><td class="text-muted">${k}</td><td class="text-end fw-bold">${val}</td></tr>`).join('');
        document.getElementById('rReasons').innerHTML = reasons.map(r => `<li>${r}</li>`).join('');
    }
    calcRoi();
</script>

<?php include "footer.php"; ?>
