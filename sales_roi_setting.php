<?php
// ข้อมูลหลัก Sales ROI Calculator — ชีท "แพ็กเกจ" / "ต้นทุนกลาง" / "ห้องแถม" ของ Hotel_S_Sales_ROI_Calculator.xlsx
include "config.php";
include_once __DIR__ . '/includes/sales_roi.php';
include_once __DIR__ . '/includes/audit.php';

$role = strtolower($_SESSION['role'] ?? '');
$can_view = in_array($role, ['admin', 'gm', 'manager', 'account', 'accounting']);
$can_edit = in_array($role, ['admin', 'account', 'accounting']);
if (!$can_view) {
    echo "<script>window.location.href='login.php?error=access_denied';</script>";
    exit;
}

$flash = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_edit && sroiReady($conn)) {
    $section = $_POST['section'] ?? '';
    $pctIn = fn($v) => round(((float) $v) / 100, 4);              // ฟอร์มกรอกเป็น % เก็บเป็นสัดส่วน
    $status = fn($v) => in_array($v, SROI_STATUSES, true) ? $v : 'ตรวจสอบ';

    if ($section === 'packages') {
        $stmt = $conn->prepare("UPDATE sroi_packages SET name=?, event_type=?, pax_per_unit=?, food_price_vat=?, food_cost_unit=?,
                                room_fee_vat=?, min_pax=?, max_pax=?, target_margin=?, min_margin=?, status=?, sort_order=?, is_active=? WHERE id=?");
        foreach (($_POST['pkg'] ?? []) as $id => $p) {
            $name = trim($p['name'] ?? '');
            if ($name === '') continue;
            $type = trim($p['event_type'] ?? '');
            $ppu = max(1, (int) $p['pax_per_unit']);
            $fp = (float) $p['food_price_vat']; $fc = (float) $p['food_cost_unit']; $rf = (float) $p['room_fee_vat'];
            $mn = (int) $p['min_pax']; $mx = (int) $p['max_pax'];
            $tm = $pctIn($p['target_margin']); $mm = $pctIn($p['min_margin']);
            $st = $status($p['status'] ?? ''); $so = (int) $p['sort_order']; $ac = !empty($p['is_active']) ? 1 : 0;
            $id = (int) $id;
            $stmt->bind_param("ssidddiiddsiii", $name, $type, $ppu, $fp, $fc, $rf, $mn, $mx, $tm, $mm, $st, $so, $ac, $id);
            $stmt->execute();
        }
        $n = $_POST['new'] ?? [];
        if (trim($n['name'] ?? '') !== '') {
            $stmt = $conn->prepare("INSERT INTO sroi_packages (name, event_type, pax_per_unit, food_price_vat, food_cost_unit, room_fee_vat,
                                    min_pax, max_pax, target_margin, min_margin, status, sort_order) VALUES (?,?,?,?,?,?,?,?,?,?,'ตรวจสอบ',?)");
            $name = trim($n['name']); $type = trim($n['event_type'] ?? '');
            $ppu = max(1, (int) $n['pax_per_unit']); $fp = (float) $n['food_price_vat']; $fc = (float) $n['food_cost_unit'];
            $rf = (float) $n['room_fee_vat']; $mn = (int) $n['min_pax']; $mx = (int) $n['max_pax'];
            $tm = $pctIn($n['target_margin']); $mm = $pctIn($n['min_margin']); $so = (int) $n['sort_order'];
            $stmt->bind_param("ssidddiiddi", $name, $type, $ppu, $fp, $fc, $rf, $mn, $mx, $tm, $mm, $so);
            if (!$stmt->execute()) $flash = ['danger', 'เพิ่มแพ็กเกจไม่สำเร็จ: ' . $conn->error];
        }
        audit_log($conn, 'update', 'sales_roi', null, 'แก้ไขข้อมูลหลัก Sales ROI: แพ็กเกจ');
    } elseif ($section === 'settings') {
        $m = sroiMaster($conn);
        $stmt = $conn->prepare("UPDATE sroi_settings SET value=? WHERE skey=?");
        foreach (($_POST['set'] ?? []) as $k => $v) {
            if (!isset($m['settings'][$k])) continue;
            if ($k === 'cost_status') {
                $val = $status($v);
            } else {
                $val = (string) (str_contains($m['settings'][$k]['unit'], '%') ? $pctIn($v) : (float) $v);
            }
            $stmt->bind_param("ss", $val, $k);
            $stmt->execute();
        }
        audit_log($conn, 'update', 'sales_roi', null, 'แก้ไขข้อมูลหลัก Sales ROI: ต้นทุนกลาง');
    } elseif ($section === 'rooms') {
        $stmt = $conn->prepare("UPDATE sroi_rooms SET name=?, amenities=?, laundry=?, utilities=?, full_cost=?, group_rate_vat=?, sort_order=? WHERE id=?");
        foreach (($_POST['room'] ?? []) as $id => $r) {
            $name = trim($r['name'] ?? '');
            if ($name === '') continue;
            $a = (float) $r['amenities']; $l = (float) $r['laundry']; $u = (float) $r['utilities'];
            $f = (float) $r['full_cost']; $g = (float) $r['group_rate_vat']; $so = (int) $r['sort_order']; $id = (int) $id;
            $stmt->bind_param("sdddddii", $name, $a, $l, $u, $f, $g, $so, $id);
            $stmt->execute();
        }
        $n = $_POST['new'] ?? [];
        if (trim($n['name'] ?? '') !== '') {
            $stmt = $conn->prepare("INSERT INTO sroi_rooms (name, amenities, laundry, utilities, full_cost, group_rate_vat, sort_order) VALUES (?,?,?,?,?,?,?)");
            $name = trim($n['name']); $a = (float) $n['amenities']; $l = (float) $n['laundry']; $u = (float) $n['utilities'];
            $f = (float) $n['full_cost']; $g = (float) $n['group_rate_vat']; $so = (int) $n['sort_order'];
            $stmt->bind_param("sdddddi", $name, $a, $l, $u, $f, $g, $so);
            if (!$stmt->execute()) $flash = ['danger', 'เพิ่มห้องไม่สำเร็จ: ' . $conn->error];
        }
        audit_log($conn, 'update', 'sales_roi', null, 'แก้ไขข้อมูลหลัก Sales ROI: ห้องแถม');
    } elseif ($section === 'criteria') {
        if (!$conn->query("SHOW TABLES LIKE 'sroi_criteria'")->num_rows) {
            $flash = ['danger', 'ยังบันทึกไม่ได้ — ให้ Admin กด อัพเดทฐานข้อมูล ในหน้าตั้งค่าก่อน'];
        } else {
            $events = [];
            foreach (($_POST['ev'] ?? []) as $e) {
                $name = trim($e['name'] ?? '');
                if ($name !== '') $events[] = [$name, $pctIn($e['target'] ?? 0), $pctIn($e['min'] ?? 0)];
            }
            $data = json_encode([
                'approvers'     => array_values(array_map('trim', $_POST['approver'] ?? [])),
                'approval_note' => trim($_POST['approval_note'] ?? ''),
                'events'        => $events,
                'events_note'   => trim($_POST['events_note'] ?? ''),
                'target_margin' => $pctIn($_POST['target_margin'] ?? 0),
                'min_margin'    => $pctIn($_POST['min_margin'] ?? 0),
                'target_note'   => trim($_POST['target_note'] ?? ''),
                'formula'       => trim($_POST['formula'] ?? ''),
            ], JSON_UNESCAPED_UNICODE);
            db_execute($conn, "INSERT INTO sroi_criteria (skey, data, updated_by) VALUES ('criteria', ?, ?)
                               ON DUPLICATE KEY UPDATE data=VALUES(data), updated_by=VALUES(updated_by)", "ss", $data, (string) ($_SESSION['username'] ?? $role));
            // เกณฑ์ Margin ของแต่ละระดับ ใช้ค่าเดียวกับที่ระบบคำนวณ
            foreach (($_POST['grade'] ?? []) as $k => $v) {
                if (in_array($k, SROI_GRADE_KEYS, true) && $v !== '') db_execute($conn, "UPDATE sroi_settings SET value=? WHERE skey=?", "ss", (string) $pctIn($v), $k);
            }
            audit_log($conn, 'update', 'sales_roi', null, 'แก้ไขข้อมูลหลัก Sales ROI: เกณฑ์การวัด');
        }
    }
    if (!$flash) {
        header('Location: sales_roi_setting.php?saved=1&tab=' . urlencode($section));
        exit;
    }
}

$ready = sroiReady($conn);
$m = $ready ? sroiMaster($conn) : null;
$tab = $_GET['tab'] ?? 'packages';
$dis = $can_edit ? '' : 'disabled';
$pct = fn($v) => rtrim(rtrim(number_format((float) $v * 100, 2, '.', ''), '0'), '.');
$num = fn($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');

include "header.php";
sroiStyles();
?>
<style>
    .sroi-edit td { padding: 0 !important; }
    .sroi-edit td.ro { padding: 3px 8px !important; }
    .sroi-edit input, .sroi-edit select { width: 100%; border: 0; background: transparent; padding: 3px 6px; font: inherit; }
    .sroi-edit input[type=number] { text-align: right; }
    .sroi-edit input:focus, .sroi-edit select:focus { outline: 2px solid #0d6efd; background: #fff; }
    .sroi-edit thead th { background: #17354A !important; color: #fff !important; font-weight: 600; white-space: nowrap; padding: 4px 6px !important; }
    .sroi-edit tr.inactive td { opacity: .5; }
    .sroi-edit tr.new-row td { background: #fffbe6; }
</style>
<div class="container-fluid p-0 sroi-sheet">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h4 class="mb-1 fw-bold text-dark"><i class="bi bi-database-gear text-primary"></i> ข้อมูลหลัก Sales ROI</h4>
            <small class="text-muted">แพ็กเกจ · ต้นทุนกลาง · ห้องแถม — ใช้คำนวณในหน้าบัญชีงาน (finance.php) และเครื่องคำนวณ ROI · ฝ่ายบัญชีต้องรับรองก่อนฝ่ายขายยืนยันงานได้</small>
        </div>
        <a href="roi_calculator.php" class="btn btn-outline-primary btn-sm"><i class="bi bi-calculator"></i> เครื่องคำนวณ</a>
    </div>

    <?php if (!$ready): ?>
        <div class="alert alert-warning">ยังไม่ได้สร้างตาราง Sales ROI — ให้ Admin กด <b>อัพเดทฐานข้อมูล</b> ในหน้าตั้งค่า</div>
    <?php include "footer.php"; exit; endif; ?>

    <?php if (isset($_GET['saved'])): ?><div class="alert alert-success py-2 small"><i class="bi bi-check2-circle"></i> บันทึกแล้ว</div><?php endif; ?>
    <?php if ($flash): ?><div class="alert alert-<?= $flash[0] ?> py-2 small"><?= htmlspecialchars($flash[1]) ?></div><?php endif; ?>
    <?php if (!$can_edit): ?><div class="alert alert-light border py-2 small"><i class="bi bi-eye"></i> ดูอย่างเดียว — แก้ไขได้เฉพาะ Admin / ฝ่ายบัญชี</div><?php endif; ?>

    <ul class="nav nav-tabs mb-0">
        <?php foreach (['packages' => 'แพ็กเกจ', 'settings' => 'ต้นทุนกลาง', 'rooms' => 'ห้องแถม', 'criteria' => 'เกณฑ์การวัด'] as $k => $label): ?>
            <li class="nav-item"><button class="nav-link <?= $tab === $k ? 'active' : '' ?>" data-bs-toggle="tab" data-bs-target="#tab-<?= $k ?>" type="button"><?= $label ?></button></li>
        <?php endforeach; ?>
    </ul>
    <div class="tab-content bg-white border border-top-0 p-3">
        <!-- ===== แพ็กเกจ ===== -->
        <div class="tab-pane fade <?= $tab === 'packages' ? 'show active' : '' ?>" id="tab-packages">
            <div class="small text-muted mb-2">MASTER | แพ็กเกจ — ราคาและต้นทุนต่อหน่วย (คน/หน่วย: โต๊ะจีน/ไทยเซ็ต = 10) · ปิด "ใช้งาน" แทนการลบ เพื่อไม่ให้งานเก่าที่เลือกไว้เสีย</div>
            <form method="post">
                <input type="hidden" name="section" value="packages">
                <div class="table-responsive">
                <table class="sroi-table sroi-edit">
                    <thead><tr>
                        <th style="min-width:220px">แพ็กเกจหลัก</th><th>ประเภทงาน</th><th>คน/หน่วย</th><th>ราคาอาหารรวม VAT</th><th>ต้นทุนอาหาร/หน่วย</th>
                        <th>ค่าห้องรวม VAT</th><th>ขั้นต่ำคน</th><th>สูงสุดคน</th><th>Margin เป้า %</th><th>Margin ขั้นต่ำ %</th><th>สถานะข้อมูล</th><th>ลำดับ</th><th>ใช้งาน</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($m['packages'] as $id => $p): $f = "pkg[$id]"; ?>
                        <tr class="<?= $p['is_active'] ? '' : 'inactive' ?>">
                            <td class="sroi-in"><input name="<?= $f ?>[name]" value="<?= htmlspecialchars($p['name']) ?>" <?= $dis ?>></td>
                            <td class="sroi-in"><input name="<?= $f ?>[event_type]" value="<?= htmlspecialchars($p['event_type']) ?>" list="evtypes" <?= $dis ?>></td>
                            <td class="sroi-in"><input type="number" name="<?= $f ?>[pax_per_unit]" value="<?= (int) $p['pax_per_unit'] ?>" min="1" <?= $dis ?>></td>
                            <td class="sroi-in"><input type="number" step="0.01" name="<?= $f ?>[food_price_vat]" value="<?= $num($p['food_price_vat']) ?>" <?= $dis ?>></td>
                            <td class="sroi-in"><input type="number" step="0.01" name="<?= $f ?>[food_cost_unit]" value="<?= $num($p['food_cost_unit']) ?>" <?= $dis ?>></td>
                            <td class="sroi-in"><input type="number" step="0.01" name="<?= $f ?>[room_fee_vat]" value="<?= $num($p['room_fee_vat']) ?>" <?= $dis ?>></td>
                            <td class="sroi-in"><input type="number" name="<?= $f ?>[min_pax]" value="<?= (int) $p['min_pax'] ?>" <?= $dis ?>></td>
                            <td class="sroi-in"><input type="number" name="<?= $f ?>[max_pax]" value="<?= (int) $p['max_pax'] ?>" <?= $dis ?>></td>
                            <td class="sroi-in"><input type="number" step="0.01" name="<?= $f ?>[target_margin]" value="<?= $pct($p['target_margin']) ?>" <?= $dis ?>></td>
                            <td class="sroi-in"><input type="number" step="0.01" name="<?= $f ?>[min_margin]" value="<?= $pct($p['min_margin']) ?>" <?= $dis ?>></td>
                            <td class="sroi-in"><select name="<?= $f ?>[status]" <?= $dis ?>>
                                <?php foreach (SROI_STATUSES as $st): ?><option <?= $st === $p['status'] ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?>
                            </select></td>
                            <td class="sroi-in"><input type="number" name="<?= $f ?>[sort_order]" value="<?= (int) $p['sort_order'] ?>" style="width:60px" <?= $dis ?>></td>
                            <td class="text-center ro"><input type="checkbox" name="<?= $f ?>[is_active]" value="1" <?= $p['is_active'] ? 'checked' : '' ?> <?= $dis ?> style="width:auto"></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($can_edit): ?>
                        <tr class="new-row">
                            <td><input name="new[name]" placeholder="+ เพิ่มแพ็กเกจใหม่"></td>
                            <td><input name="new[event_type]" list="evtypes" placeholder="งานเลี้ยง"></td>
                            <td><input type="number" name="new[pax_per_unit]" value="1" min="1"></td>
                            <td><input type="number" step="0.01" name="new[food_price_vat]" value="0"></td>
                            <td><input type="number" step="0.01" name="new[food_cost_unit]" value="0"></td>
                            <td><input type="number" step="0.01" name="new[room_fee_vat]" value="0"></td>
                            <td><input type="number" name="new[min_pax]" value="50"></td>
                            <td><input type="number" name="new[max_pax]" value="330"></td>
                            <td><input type="number" step="0.01" name="new[target_margin]" value="40"></td>
                            <td><input type="number" step="0.01" name="new[min_margin]" value="35"></td>
                            <td class="ro small text-muted">ตรวจสอบ</td>
                            <td><input type="number" name="new[sort_order]" value="<?= count($m['packages']) + 1 ?>"></td>
                            <td></td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
                </div>
                <datalist id="evtypes"><option>ประชุม</option><option>สัมมนา</option><option>งานเลี้ยง</option><option>งานแต่ง</option></datalist>
                <div class="small text-muted mt-2">ประเภทงาน "งานแต่ง" จะบวกค่าตกแต่งงานแต่งจากต้นทุนกลางให้อัตโนมัติ</div>
                <?php if ($can_edit): ?><button class="btn btn-primary btn-sm mt-2"><i class="bi bi-save"></i> บันทึกแพ็กเกจ</button><?php endif; ?>
            </form>
        </div>

        <!-- ===== ต้นทุนกลาง ===== -->
        <div class="tab-pane fade <?= $tab === 'settings' ? 'show active' : '' ?>" id="tab-settings">
            <div class="small text-muted mb-2">MASTER | ต้นทุนงานและนโยบาย (บัญชีต้องรับรอง) — ช่องหน่วย % กรอกเป็นเปอร์เซ็นต์ เช่น 7 = 7%</div>
            <form method="post" style="max-width:900px">
                <input type="hidden" name="section" value="settings">
                <table class="sroi-table sroi-edit">
                    <thead><tr><th>รายการ</th><th style="width:160px">ค่า</th><th>หน่วย</th><th>หมายเหตุ</th></tr></thead>
                    <tbody>
                    <?php foreach ($m['settings'] as $k => $st): $is_pct = str_contains($st['unit'], '%'); ?>
                        <tr>
                            <td class="ro"><?= htmlspecialchars($st['label']) ?></td>
                            <td class="sroi-in">
                                <?php if ($k === 'cost_status'): ?>
                                    <select name="set[<?= $k ?>]" <?= $dis ?>><?php foreach (SROI_STATUSES as $o): ?><option <?= $o === $st['value'] ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?></select>
                                <?php else: ?>
                                    <input type="number" step="any" name="set[<?= $k ?>]" value="<?= $is_pct ? $pct($st['value']) : $num($st['value']) ?>" <?= $dis ?>>
                                <?php endif; ?>
                            </td>
                            <td class="ro"><?= htmlspecialchars($st['unit']) ?></td>
                            <td class="ro small text-muted"><?= htmlspecialchars($st['note']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if ($can_edit): ?><button class="btn btn-primary btn-sm mt-2"><i class="bi bi-save"></i> บันทึกต้นทุนกลาง</button><?php endif; ?>
            </form>
        </div>

        <!-- ===== ห้องแถม ===== -->
        <div class="tab-pane fade <?= $tab === 'rooms' ? 'show active' : '' ?>" id="tab-rooms">
            <div class="small text-muted mb-2">MASTER | ห้องพักแถม — ต้นทุนเพิ่มจริง ไม่ใช่ราคาขาย (ต้นทุนเพิ่ม/คืน = Amenities + ซักรีด + น้ำไฟ)</div>
            <form method="post" style="max-width:1000px">
                <input type="hidden" name="section" value="rooms">
                <table class="sroi-table sroi-edit">
                    <thead><tr><th>ประเภท</th><th>Amenities</th><th>ซักรีด/บริการ</th><th>น้ำไฟ</th><th>ต้นทุนเพิ่ม/คืน</th><th>ต้นทุนเต็มเดิม</th><th>ราคา Group รวม VAT</th><th>ลำดับ</th></tr></thead>
                    <tbody>
                    <?php foreach ($m['rooms'] as $id => $r): $f = "room[$id]"; ?>
                        <tr>
                            <td class="sroi-in"><input name="<?= $f ?>[name]" value="<?= htmlspecialchars($r['name']) ?>" <?= $dis ?>></td>
                            <td class="sroi-in"><input type="number" step="0.01" name="<?= $f ?>[amenities]" value="<?= $num($r['amenities']) ?>" <?= $dis ?>></td>
                            <td class="sroi-in"><input type="number" step="0.01" name="<?= $f ?>[laundry]" value="<?= $num($r['laundry']) ?>" <?= $dis ?>></td>
                            <td class="sroi-in"><input type="number" step="0.01" name="<?= $f ?>[utilities]" value="<?= $num($r['utilities']) ?>" <?= $dis ?>></td>
                            <td class="sroi-calc num ro"><?= number_format($r['incremental'], 2) ?></td>
                            <td class="sroi-in"><input type="number" step="0.01" name="<?= $f ?>[full_cost]" value="<?= $num($r['full_cost']) ?>" <?= $dis ?>></td>
                            <td class="sroi-in"><input type="number" step="0.01" name="<?= $f ?>[group_rate_vat]" value="<?= $num($r['group_rate_vat']) ?>" <?= $dis ?>></td>
                            <td class="sroi-in"><input type="number" name="<?= $f ?>[sort_order]" value="<?= (int) $r['sort_order'] ?>" <?= $dis ?>></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($can_edit): ?>
                        <tr class="new-row">
                            <td><input name="new[name]" placeholder="+ เพิ่มประเภทห้อง"></td>
                            <td><input type="number" step="0.01" name="new[amenities]" value="0"></td>
                            <td><input type="number" step="0.01" name="new[laundry]" value="0"></td>
                            <td><input type="number" step="0.01" name="new[utilities]" value="0"></td>
                            <td class="ro"></td>
                            <td><input type="number" step="0.01" name="new[full_cost]" value="0"></td>
                            <td><input type="number" step="0.01" name="new[group_rate_vat]" value="0"></td>
                            <td><input type="number" name="new[sort_order]" value="<?= count($m['rooms']) + 1 ?>"></td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
                <?php if ($can_edit): ?><button class="btn btn-primary btn-sm mt-2"><i class="bi bi-save"></i> บันทึกห้องแถม</button><?php endif; ?>
            </form>
        </div>
        <!-- ===== เกณฑ์การวัด ===== -->
        <div class="tab-pane fade <?= $tab === 'criteria' ? 'show active' : '' ?>" id="tab-criteria">
            <?php $cr = $m['criteria']; $h = fn($v) => htmlspecialchars((string) $v); ?>
            <div class="small text-muted mb-2">ตารางที่แสดงใต้ฟอร์ม ROI — ROI คำนวณจาก Margin ให้อัตโนมัติ</div>
            <form method="post" style="max-width:900px">
                <input type="hidden" name="section" value="criteria">
                <table class="sroi-table sroi-edit">
                    <thead><tr><th style="width:80px">ระดับ</th><th style="width:200px">Margin ตั้งแต่ %</th><th>อำนาจอนุมัติ</th></tr></thead>
                    <tbody>
                    <?php foreach ([...array_keys(SROI_GRADE_KEYS), 'F'] as $i => $g): $k = SROI_GRADE_KEYS[$g] ?? null; ?>
                        <tr>
                            <td class="ro"><?= $g ?></td>
                            <?php if ($k): ?><td class="sroi-in"><input type="number" step="any" name="grade[<?= $k ?>]" value="<?= $pct($m['s'][$k]) ?>" <?= $dis ?>></td>
                            <?php else: ?><td class="ro small text-muted">ต่ำกว่าระดับ D</td><?php endif; ?>
                            <td class="sroi-in"><input name="approver[<?= $i ?>]" value="<?= $h($cr['approvers'][$i] ?? '') ?>" <?= $dis ?>></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="small text-danger">Margin ของแต่ละระดับมีผลกับการคำนวณจริง (ระดับ ค่าพลัง และการห้ามขาย) ส่วนชื่อผู้อนุมัติเป็นข้อความแสดงผล</div>
                <input class="form-control form-control-sm mt-1" name="approval_note" value="<?= $h($cr['approval_note']) ?>" <?= $dis ?>>

                <table class="sroi-table sroi-edit mt-3">
                    <thead><tr><th>ประเภทงาน (ลบชื่อ = ลบแถว)</th><th style="width:150px">Margin เป้าหมาย %</th><th style="width:150px">Margin ขั้นต่ำ %</th></tr></thead>
                    <tbody>
                    <?php $rows = $cr['events']; if ($can_edit) $rows[] = ['', null, null];
                    foreach ($rows as $i => [$name, $target, $min]): ?>
                        <tr>
                            <td class="sroi-in"><input name="ev[<?= $i ?>][name]" value="<?= $h($name) ?>" placeholder="+ เพิ่มประเภทงาน" <?= $dis ?>></td>
                            <td class="sroi-in"><input type="number" step="any" name="ev[<?= $i ?>][target]" value="<?= $target === null ? '' : $pct($target) ?>" <?= $dis ?>></td>
                            <td class="sroi-in"><input type="number" step="any" name="ev[<?= $i ?>][min]" value="<?= $min === null ? '' : $pct($min) ?>" <?= $dis ?>></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <input class="form-control form-control-sm mt-1" name="events_note" value="<?= $h($cr['events_note']) ?>" <?= $dis ?>>

                <table class="sroi-table sroi-edit mt-3" style="max-width:500px">
                    <thead><tr><th colspan="2">เป้าหมายมาตรฐานของโรงแรม</th></tr></thead>
                    <tbody>
                        <tr><td class="ro">Margin เป้าหมาย %</td><td class="sroi-in"><input type="number" step="any" name="target_margin" value="<?= $pct($cr['target_margin']) ?>" <?= $dis ?>></td></tr>
                        <tr><td class="ro">Margin ขั้นต่ำที่ฝ่ายขายปิดเองได้ %</td><td class="sroi-in"><input type="number" step="any" name="min_margin" value="<?= $pct($cr['min_margin']) ?>" <?= $dis ?>></td></tr>
                    </tbody>
                </table>
                <input class="form-control form-control-sm mt-1" name="target_note" value="<?= $h($cr['target_note']) ?>" <?= $dis ?>>

                <label class="small fw-bold mt-3">คำอธิบายวิธีคิด</label>
                <textarea class="form-control form-control-sm" name="formula" rows="4" <?= $dis ?>><?= $h($cr['formula']) ?></textarea>
                <?php if ($can_edit): ?><button class="btn btn-primary btn-sm mt-2"><i class="bi bi-save"></i> บันทึกเกณฑ์การวัด</button><?php endif; ?>
            </form>
        </div>
    </div>
</div>
<?php include "footer.php"; ?>
