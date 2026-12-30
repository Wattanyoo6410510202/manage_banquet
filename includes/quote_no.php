<?php
/**
 * เลขที่ใบเสนอราคา: QT-วันที่-เวลา/ครั้งที่ เช่น QT-20260707-1110/1, /2, /3
 * ใบในโครงการเดียวกันใช้เลขหลักเดียวกัน ต่างกันที่ /ครั้งที่ (เลขเก่าที่ไม่มี /ครั้งที่ นับเป็นครั้งที่ 1)
 */

/** แยกเป็น [เลขหลัก, ครั้งที่] ; null = ไม่ใช่รูปแบบนี้ ส่วนเกินท้ายเลขเก่า เช่น /8-5026 ถูกตัดทิ้ง */
function quoteNoParse(string $no): ?array
{
    return preg_match('/^(QT-\d{8}-\d{4})(?:\/(\d+))?/', trim($no), $m) ? [$m[1], max(1, (int) ($m[2] ?? 1))] : null;
}

/** ครั้งที่ของทุกใบที่ใช้เลขหลักนี้ */
function quoteNoUsed(mysqli $conn, string $base): array
{
    $stmt = $conn->prepare("SELECT quote_no FROM quotations WHERE quote_no LIKE CONCAT(?, '%')");
    $stmt->bind_param("s", $base);
    $stmt->execute();
    return array_map(fn($r) => quoteNoParse($r['quote_no'])[1] ?? 1, $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
}

/** เลขหลักใหม่จากเวลาปัจจุบัน ถ้านาทีนี้มีคนใช้แล้วเลื่อนไปนาทีถัดไป */
function quoteNoNewBase(mysqli $conn): string
{
    $t = new DateTime('now', new DateTimeZone('Asia/Bangkok'));
    while (quoteNoUsed($conn, $base = 'QT-' . $t->format('Ymd-Hi'))) $t->modify('+1 minute');
    return $base;
}

/**
 * เลขที่ของใบใหม่
 *
 * @param string $shown เลขที่แสดงในฟอร์ม ใช้ตามนั้นถ้ายังว่าง (อาจถูกผูกกับลิงก์ภายนอกไปแล้ว)
 */
function quoteNoNext(mysqli $conn, ?int $project_id, string $shown = ''): string
{
    // เลขในฟอร์มใช้ได้เฉพาะที่ตรงรูปแบบทั้งตัว
    $want = preg_match('/^QT-\d{8}-\d{4}(\/[1-9]\d*)?$/D', trim($shown)) ? quoteNoParse($shown) : null;

    $mine = [];
    if ($project_id) {
        $stmt = $conn->prepare("SELECT quote_no FROM quotations WHERE project_id = ? ORDER BY id DESC");
        $stmt->bind_param("i", $project_id);
        $stmt->execute();
        $mine = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'quote_no');
    }
    if (!$mine) {
        return ($want && !quoteNoUsed($conn, $want[0]) ? $want[0] : quoteNoNewBase($conn)) . '/1';
    }

    $base = quoteNoParse((string) $mine[0])[0] ?? null;
    $used = $base ? quoteNoUsed($conn, $base) : [];
    if (!$base) return quoteNoNewBase($conn) . '/' . (count($mine) + 1);

    // นับทุกใบที่ใช้เลขหลักนี้ รวมใบที่ถูกย้ายไปโครงการใหม่ตอนสร้าง EO แล้ว
    $max = max($used);
    $next = $want && $want[0] === $base && $want[1] > $max ? $want[1] : $max + 1;
    return "$base/$next";
}
