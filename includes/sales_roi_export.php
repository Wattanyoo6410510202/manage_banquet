<?php
/**
 * ส่งออกเฉพาะ Sales ROI ของงานหนึ่งงาน เป็น Excel / PDF (เรียกจาก export_roi.php)
 * ตัวเลขมาจาก sroiEvaluateEvent() ชุดเดียวกับหน้าบัญชีงาน
 */
include_once __DIR__ . '/sales_roi.php';
include_once __DIR__ . '/xlsx_writer.php';

/** ข้อมูลหัวรายงาน [หัวข้อ, ค่า] */
function sroiExportInfo(array $data, bool $is_quote): array
{
    $code = trim(($data['type_prefix'] ?? '') . ($data['function_code'] ?? ''));
    return [
        [$is_quote ? 'เลขที่ใบเสนอราคา' : 'รหัสงาน', $code !== '' ? $code : '-'],
        ['ชื่องาน', ($data['function_name'] ?? '') ?: '-'],
        ['ลูกค้า', ($data['cust_name'] ?? '') ?: (($data['booking_name'] ?? '') ?: '-')],
        ['วันจัดงาน', !empty($data['start_time']) ? date('d/m/Y', strtotime($data['start_time'])) : '-'],
        ['ห้องจัดงาน', ($data['room_name'] ?? '') ?: '-'],
    ];
}

/** เวลาไทย ไม่ขึ้นกับ timezone ที่ตั้งไว้ในเซิร์ฟเวอร์ */
function sroiExportNow(): string
{
    return (new DateTime('now', new DateTimeZone('Asia/Bangkok')))->format('d/m/Y H:i');
}

function sroiExportFilename(array $data, string $ext): string
{
    $name = trim(($data['type_prefix'] ?? '') . ($data['function_code'] ?? '') . ' ' . ($data['function_name'] ?? ''));
    $name = trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', '-', $name));
    return 'ROI ' . mb_substr($name !== '' ? $name : 'report', 0, 80) . '.' . $ext;
}

/**
 * ทุกส่วนที่เห็นในหน้า ROI ตามลำดับบนจอ ใช้ร่วมกันทั้ง Excel และ PDF
 * แต่ละส่วนเป็น ['title', 'pairs' => [[หัวข้อ, ค่า]]] หรือ ['title', 'head' => [], 'rows' => [[ข้อความ|ตัวเลข|null]]]
 */
function sroiExportSections(array $r, bool $is_quote): array
{
    $in = $r['inputs'];
    $m  = $r['master'];
    $money = fn($n) => number_format((float) $n, 2);
    $yes = fn($v) => $v ? 'ยืนยันแล้ว' : 'ยังไม่ยืนยัน';
    // ช่อง "แก้เอง": ว่าง = ค่าจากแพ็กเกจ
    $own = fn(string $label, string $k, string $pkg_col) => [$label . ($in[$k] !== null ? ' (แก้เอง)' : ' (ตามแพ็กเกจ)'),
        $in[$k] !== null ? $money($in[$k]) : ($r['package'] ? $money($r['package'][$pkg_col]) : '-')];

    $out = [['title' => '01 ข้อมูลที่กรอก', 'pairs' => [
        ['ฐานราคาขาย', $in['price_basis'] === 'actual' ? 'ราคาจริงในระบบ' : 'ราคาตามแพ็กเกจ'],
        ['ช่วงเวลา', $in['time_slot']],
        ['แพ็กเกจหลัก', $r['package']['name'] ?? '-'],
        ['จำนวนแขก', sroiGuestText($in)],
        $own('ราคา/หน่วย รวม VAT', 'price_unit', 'food_price_vat'),
        $own('ต้นทุนอาหาร/หน่วย', 'food_cost_unit', 'food_cost_unit'),
        $own('ค่าห้อง รวม VAT', 'room_fee', 'room_fee_vat'),
        ['ส่วนลด %', sroiPct($in['discount_pct'])],
        ['ส่วนลดเป็นเงิน รวม VAT', $money($in['cash_discount_vat'])],
        ['ประเภทห้องแถม', $r['room']['name'] ?? 'ไม่แถม'],
        ['จำนวนห้อง-คืนแถม', number_format($in['room_nights'])],
        ['อาหารเช้าแถม (คน-มื้อ)', number_format($in['breakfasts'])],
        ['ต้นทุนเพิ่มพิเศษ (บาท)', $money($in['extra_cost'])],
        ['รายได้เพิ่มอื่น รวม VAT', $money($in['extra_income_vat'])],
        ['ยืนยันห้องว่าง/ไม่มีงานชน', $yes($in['venue_confirmed'])],
        ['ราคาขั้นต่ำเดิม (ก่อน VAT)', $money($in['prior_min_price'])],
        ['ยืนยันเรตเดิมและรูปแบบห้อง', $yes($in['rate_confirmed'])],
        ['บันทึกล่าสุด', $in['updated_at'] ? $in['updated_by'] . ' ' . date('d/m/Y H:i', strtotime($in['updated_at'])) : '-'],
    ]]];

    $subs = $extras = [];
    foreach (sroiAddonKeys($in['addons']) as $key) {
        $a = $in['addons'][$key] ?? ['qty' => null, 'price' => null, 'cost' => null, 'name' => ''];
        $a = sroiAddonDefaults($m, $key, $a);
        $row = [$a['name'] !== '' ? $a['name'] : sroiAddonLabel($key), $a['qty'], $a['price'], $a['cost'], $a['qty'] !== null ? $a['qty'] * (float) $a['price'] : null];
        if (str_starts_with($key, 'sub_')) $subs[] = $row; else $extras[] = $row;
    }
    $cols = ['จำนวน', 'ราคาขาย/หน่วย', 'ต้นทุน/หน่วย', 'รวมราคาขาย'];
    $out[] = ['title' => 'แพ็กเกจย่อย', 'head' => ['รายการ', ...$cols], 'rows' => $subs];
    $out[] = ['title' => 'ค่าใช้จ่ายเพิ่มเติม (คาราโอเกะ / เครื่องดื่ม / ดนตรี)', 'head' => ['รายการ', ...$cols], 'rows' => $extras];
    $labor = [];
    foreach (SROI_LABOR_ROWS as $i => $label) {
        $l = $in['labor'][$i] ?? ['qty' => null, 'rate' => null];
        $labor[] = [$label, $l['qty'], $l['rate'], $l['qty'] !== null ? $l['qty'] * (float) $l['rate'] : null];
    }
    $out[] = ['title' => 'แรงงาน', 'head' => ['รายการ', 'จำนวนคน', 'ค่าแรง/คน', 'รวม'], 'rows' => $labor];

    if ($r['ok']) {
        $sum = [['จำนวนหน่วยอาหาร', number_format($r['E4'])], ['ราคาขายรวม VAT', $money($r['E5'])]];
        if ($in['price_basis'] === 'actual') $sum[] = ['ราคาตามแพ็กเกจ (อ้างอิง)', $money($r['package_price_vat'])];
        $out[] = ['title' => '02 สรุปผล', 'pairs' => [...$sum,
            ['รายได้ก่อน VAT ก่อนลด', $money($r['E6'])],
            ['รวมแพ็กเกจย่อย/ค่าใช้จ่ายเพิ่มเติม', $money($r['addon_rev'])],
            ['รายรับเพิ่มในบัญชีงาน', $money($r['ledger_income'])],
            ['ส่วนลดก่อน VAT', $money($r['E7'])],
            ['รายได้สุทธิ', $money($r['E8'])],
            ['ต้นทุนรวม', $money($r['E9'])],
            ['กำไรหลังต้นทุน', $money($r['E10'])],
            ['Margin', sroiPct($r['E11'])],
            ['ROI (ประมาณการ)', sroiPct($r['E12'])],
            ['Margin เป้าหมาย', sroiPct($r['E13'])],
            ['Margin ขั้นต่ำ', sroiPct($r['E14'])],
            ['ยอดขั้นต่ำก่อน VAT', $money($r['E15'])],
            ['ส่วนลดสูงสุดเพิ่มได้ (รวม VAT)', $money($r['E16'])],
            ['งบส่วนลด+ของแถม', $money($r['E18'])],
            ['เพดานส่วนลด+ของแถม', sroiPct(min($r['day_cap'], $r['tier_cap']))],
            ['กำไรก่อนส่วนลด/ของแถม', $money($r['E19'])],
            ['Margin ก่อนส่วนลด/ของแถม', sroiPct($r['E20'])],
        ]];
        $costs = [];
        foreach (SROI_COSTS as $k => $label) $costs[] = [$label . (isset($in['overrides'][$k]) ? ' (แก้เอง)' : ''), $money($r['H'][$k])];
        $costs[] = ['ต้นทุนพิเศษ (รวมรายจ่ายในบัญชี)', $money($r['H']['extra'])];
        $costs[] = ['รายจ่ายที่บันทึกในบัญชีงาน', $money($r['ledger_cost'])];
        $costs[] = ['ต้นทุนฐานไม่รวม % รายได้/ของแถม', $money($r['H21'])];
        $costs[] = ['รวมต้นทุน', $money($r['H20'])];
        $out[] = ['title' => '03 รายละเอียดต้นทุน (บาท)', 'pairs' => $costs];
    }

    // ใบเสนอราคายังไม่มีตัวเลขจริง (หน้าบัญชีก็ไม่แสดง)
    if (!$is_quote) {
        $a = $r['actual'];
        $act = [];
        foreach (SROI_ACTUAL_FIELDS as $k => $label) $act[] = [$label, $a['values'][$k] === null ? '-' : $money($a['values'][$k])];
        array_push($act, ['ต้นทุนจริงรวม', $a['done'] ? $money($a['cost']) : '-'], ['กำไรจริง', $a['done'] ? $money($a['profit']) : '-'],
            ['Margin จริง', sroiPct($a['margin'])], ['ROI ตามจริง', $a['done'] ? sroiPct($a['roi']) : 'รอบัญชีกรอก']);
        $out[] = ['title' => 'ROI ตามจริง (บัญชีกรอกหลังจบงาน)', 'pairs' => $act];
    }

    $grades = [];
    $prev = null;
    foreach ([...array_keys(SROI_GRADE_KEYS), 'F'] as $i => $g) {
        $from = isset(SROI_GRADE_KEYS[$g]) ? (float) $m['s'][SROI_GRADE_KEYS[$g]] : null;
        $grades[] = [$g . ($r['ok'] && $r['grade'] === $g ? ' ← งานนี้' : ''), $from === null ? 'ต่ำกว่า ' . sroiPct($prev) : sroiPct($from) . ' ขึ้นไป', $m['criteria']['approvers'][$i] ?? '-'];
        $prev = $from;
    }
    $out[] = ['title' => 'เกณฑ์อนุมัติการขาย', 'head' => ['ระดับ', 'Margin หลังส่วนลด', 'อำนาจอนุมัติ'], 'rows' => $grades];
    return $out;
}

function sroiExportXlsx(array $r, array $data, bool $is_quote): XlsxWriter
{
    // ข้อความตัวเลข/เปอร์เซ็นต์ → ตัวเลขจริง เพื่อให้คำนวณต่อใน Excel ได้
    $cell = function ($v) {
        if ($v === null) return ['v' => '-', 's' => 'text'];
        if (is_int($v) || is_float($v)) return ['v' => (float) $v, 's' => 'num'];
        if (preg_match('/^-?[\d,]+\.\d{2}$/', $v)) return ['v' => (float) str_replace(',', '', $v), 's' => 'num'];
        if (preg_match('/^-?[\d,]+(\.\d+)?%$/', $v)) return ['v' => round((float) str_replace([',', '%'], '', $v) / 100, 6), 's' => 'pct2'];
        return ['v' => $v, 's' => 'text'];
    };
    $rows = $merges = $heights = [];
    $wide = function (string $label, array $value) use (&$rows, &$merges) {
        $rows[] = [['v' => $label, 's' => 'label'], $value, ...array_fill(0, 3, ['v' => null, 's' => 'text'])];
        $merges[] = 'B' . count($rows) . ':E' . count($rows);
    };
    $head = function (string $title) use (&$rows, &$merges) {
        $rows[] = [];
        $rows[] = array_map(fn($i) => ['v' => $i ? null : $title, 's' => 'header'], range(0, 4));
        $merges[] = 'A' . count($rows) . ':E' . count($rows);
    };

    $rows[] = [['v' => 'รายงาน Sales ROI', 's' => 'title']];
    $rows[] = [['v' => 'พิมพ์เมื่อ ' . sroiExportNow(), 's' => 'sub']];
    foreach (sroiExportInfo($data, $is_quote) as [$label, $v]) $wide($label, ['v' => $v, 's' => 'text']);
    $wide('สถานะอนุมัติ', ['v' => $r['status'], 's' => 'total_label']);
    if (!empty($r['reasons'])) {
        $wide('เหตุผล', ['v' => implode("\n", $r['reasons']), 's' => 'text']);
        $heights[count($rows)] = max(18, 15 * count($r['reasons']));   // เซลล์ที่รวมกัน Excel ไม่ขยายความสูงให้เอง
    }

    if ($r['ok']) {
        $g = $r['guide'];
        $wide("ผู้อนุมัติระดับ {$r['grade']}", ['v' => $g['approver'] . ($g['extra'] !== '' ? "\n{$g['extra']}" : ''), 's' => 'total_label']);
        if ($g['extra'] !== '') $heights[count($rows)] = 32;
        $steps = $g['steps'] ?: ['ผ่านแล้ว ไม่ต้องปรับอะไรเพิ่ม'];
        $wide('ทำอย่างไรให้ผ่าน', ['v' => implode("\n", array_map(fn($t) => "• $t", $steps)), 's' => 'text']);
        $heights[count($rows)] = 15 * array_sum(array_map(fn($t) => (int) ceil(mb_strlen($t) / 60), $steps)) + 3;
    } else {
        $rows[] = [['v' => 'ยังไม่ได้เลือกแพ็กเกจในหน้าบัญชีงาน — ยังคำนวณ ROI ไม่ได้']];
    }
    foreach (sroiExportSections($r, $is_quote) as $sec) {
        $head($sec['title']);
        foreach ($sec['pairs'] ?? [] as [$label, $v]) $wide($label, $cell($v));
        if (isset($sec['head'])) {
            $rows[] = array_map(fn($v) => ['v' => $v, 's' => 'label'], $sec['head']);
            foreach ($sec['rows'] as $row) $rows[] = array_map($cell, $row);
        }
    }

    $x = new XlsxWriter();
    $x->addSheet('Sales ROI', $rows, ['fit' => true, 'cols' => [42, 16, 16, 16, 24], 'merges' => $merges, 'heights' => $heights, 'landscape' => false]);
    return $x;
}

/** หน้า A4 ที่ดาวน์โหลดเป็น PDF ให้อัตโนมัติ (html2pdf ตัวเดียวกับหน้าใบเสนอราคา) */
function sroiExportPdfPage(array $r, array $data, bool $is_quote): void
{
    $h = fn($v) => htmlspecialchars((string) $v);
    $money = fn($n) => number_format((float) $n, 2);
    $table = function (array $pairs, array $strong = []) use ($h) {
        foreach (array_chunk($pairs, 2) as $row) {
            echo '<tr>';
            foreach ($row as [$label, $v]) {
                echo '<td class="label">' . $h($label) . '</td><td class="val' . (in_array($label, $strong, true) ? ' strong' : '') . '">' . $h($v) . '</td>';
            }
            echo count($row) < 2 ? '<td class="label"></td><td></td>' : '', '</tr>';
        }
    };
    ?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title><?= $h(sroiExportFilename($data, 'pdf')) ?></title>
<link href="https://fonts.googleapis.com/css2?family=Sarabun:wght@400;700&display=swap" rel="stylesheet">
<style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { background: #e9ecef; font-family: 'Sarabun', Tahoma, sans-serif; color: #000; }
    .bar { padding: 10px; text-align: center; font-size: 14px; }
    .bar button { padding: 6px 16px; margin-left: 6px; font: inherit; cursor: pointer; }
    .page { width: 186mm; margin: 0 auto 20px; background: #fff; }
    #sheet { width: 186mm; background: #fff; font-size: 11.5px; line-height: 1.45; }
    h1 { font-size: 18px; background: #17354A; color: #fff; padding: 6px 12px; }
    h2 { font-size: 13px; background: #FFC000; padding: 3px 8px; margin-top: 10px; break-after: avoid; }
    table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    td, th { border: 1px solid #9aa5b1; padding: 3px 7px; vertical-align: top; overflow-wrap: anywhere; }
    tr, .sec { break-inside: avoid; }
    th { background: #f0f0f0; }
    td.label { background: #f5f7f9; width: 27%; }
    td.val { text-align: right; width: 23%; }
    .strong { font-weight: 700; font-size: 13px; }
    td.cell { text-align: right; }
    .status { border: 2px solid <?= sroiStatusColor($r['status_class']) ?>; color: <?= sroiStatusColor($r['status_class']) ?>; padding: 6px 12px; margin-top: 10px; }
    .status b { font-size: 16px; }
    .sec { padding-top: 12px; }
    .sec h2 { margin-top: 0; }
    .guide { border: 1px solid #9aa5b1; padding: 5px 8px; }
    .foot { font-size: 10px; color: #666; padding-top: 6px; text-align: right; }
    @media print { .bar { display: none; } body { background: #fff; } @page { size: A4; margin: 10mm; } * { print-color-adjust: exact; -webkit-print-color-adjust: exact; } }
</style>
</head>
<body>
<div class="bar"><span id="state">กำลังสร้าง PDF…</span>
    <button type="button" onclick="makePdf()">ดาวน์โหลด PDF</button><button type="button" onclick="window.print()">พิมพ์</button></div>
<div class="page"><div id="sheet">
    <h1>รายงาน Sales ROI</h1>
    <table><?php $table(sroiExportInfo($data, $is_quote)); ?></table>
    <div class="status">สถานะอนุมัติ: <b><?= $h($r['status']) ?></b>
        <?php foreach (($r['reasons'] ?? []) as $why): ?><div>• <?= $h($why) ?></div><?php endforeach; ?></div>
    <?php if (!$r['ok']): ?>
        <p style="padding:12px">ยังไม่ได้เลือกแพ็กเกจในหน้าบัญชีงาน — ยังคำนวณ ROI ไม่ได้</p>
    <?php else: ?>
        <?php $g = $r['guide']; ?>
        <h2>ระดับ <?= $h($r['grade']) ?> — ผู้อนุมัติ: <?= $h($g['approver']) ?></h2>
        <div class="guide">
            <?php if ($g['extra'] !== ''): ?><div><b>ติดเงื่อนไขเพิ่ม:</b> <?= $h($g['extra']) ?></div><?php endif; ?>
            <?php if ($g['passed']): ?><b>ผ่านแล้ว</b> ไม่ต้องปรับอะไรเพิ่ม
            <?php else: ?><b>ทำอย่างไรให้ผ่าน</b><?php foreach ($g['steps'] as $t): ?><div>• <?= $h($t) ?></div><?php endforeach; endif; ?>
        </div>
    <?php endif; ?>
    <?php foreach (sroiExportSections($r, $is_quote) as $sec): ?>
        <div class="sec">
        <h2><?= $h($sec['title']) ?></h2>
        <table>
        <?php if (isset($sec['pairs'])): $table($sec['pairs'], ['รายได้สุทธิ', 'ต้นทุนรวม', 'กำไรหลังต้นทุน', 'Margin', 'ROI (ประมาณการ)', 'ROI ตามจริง', 'รวมต้นทุน']);
        else: ?>
            <tr><?php foreach ($sec['head'] as $i => $c): ?><th<?= $i ? '' : ' style="width:36%"' ?>><?= $h($c) ?></th><?php endforeach; ?></tr>
            <?php foreach ($sec['rows'] as $row): ?>
                <tr><?php foreach ($row as $i => $v): ?><td<?= $i ? ' class="cell"' : '' ?>><?= $v === null ? '-' : (is_string($v) ? $h($v) : ($i === 1 && $v == floor($v) ? number_format($v) : $money($v))) ?></td><?php endforeach; ?></tr>
            <?php endforeach; endif; ?>
        </table>
        </div>
    <?php endforeach; ?>
    <div class="foot">พิมพ์เมื่อ <?= sroiExportNow() ?></div>
</div></div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<script>
function makePdf() {
    const state = document.getElementById('state');
    const fail = () => { state.textContent = 'สร้าง PDF อัตโนมัติไม่ได้ — กด "พิมพ์" แล้วเลือก "บันทึกเป็น PDF"'; };
    if (typeof html2pdf === 'undefined') return fail();
    state.textContent = 'กำลังสร้าง PDF…';
    return document.fonts.ready.then(() => html2pdf().set({
        margin: 10, filename: <?= json_encode(sroiExportFilename($data, 'pdf'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
        image: { type: 'jpeg', quality: 0.98 }, html2canvas: { scale: 2, scrollY: 0 },
        jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' }, pagebreak: { mode: ['css', 'legacy'], avoid: ['tr', '.sec'] }
    }).from(document.getElementById('sheet')).save()).then(() => { state.textContent = 'ดาวน์โหลด PDF แล้ว'; }, fail);
}
window.addEventListener('load', makePdf);
</script>
</body>
</html>
    <?php
}
