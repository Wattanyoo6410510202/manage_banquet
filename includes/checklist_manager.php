<?php
/**
 * จัดการรายการตรวจสอบของแต่ละแผนก — ใช้ร่วมกันโดย setting.php (Admin: ครบทุกแผนกในแท็บเดียว)
 * และ checklist_mt/hk/bk.php (พนักงานแต่ละแผนก เห็นเฉพาะของตัวเอง)
 */

const CHECKLIST_DEPTS = [
    'mt' => ['ช่าง', 'bi-tools'],
    'hk' => ['แม่บ้าน', 'bi-house-door'],
    'bk' => ['จัดเลี้ยง', 'bi-calendar-event'],
];

/** บันทึกการเพิ่ม/ลบจากฟอร์ม เฉพาะแผนกใน $allowed ; คืนข้อความผลลัพธ์ ('' = ไม่มีอะไรให้ทำ) */
function checklistHandlePost(mysqli $conn, array $allowed): string
{
    $dept = $_POST['checklist_dept'] ?? '';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($dept) || !in_array($dept, $allowed, true) || !isset(CHECKLIST_DEPTS[$dept])) return '';

    if (($_POST['checklist_action'] ?? '') === 'delete') {
        $id = intval($_POST['id'] ?? 0);
        $stmt = $conn->prepare("DELETE FROM master_checklist_$dept WHERE id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        return 'ลบรายการเรียบร้อย';
    }
    $name = trim((string) ($_POST['name'] ?? ''));
    if ($name === '') return '';
    $stmt = $conn->prepare("INSERT INTO master_checklist_$dept (task_detail) VALUES (?)");
    $stmt->bind_param("s", $name);
    $stmt->execute();
    return 'เพิ่มรายการเรียบร้อย';
}

/** การ์ดของแผนกที่ระบุ วางเรียงข้างกัน */
function checklistRender(mysqli $conn, array $depts, string $action, string $msg = ''): void
{
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
    if ($msg !== ''): ?>
        <div class="alert alert-success py-2"><i class="bi bi-check-circle me-1"></i><?= $h($msg) ?></div>
        <script>history.replaceState(null, '', location.href); // รีเฟรชแล้วไม่ส่งฟอร์มซ้ำ</script>
    <?php endif; ?>
    <div class="row g-3">
        <?php foreach ($depts as $dept):
            [$label, $icon] = CHECKLIST_DEPTS[$dept];
            $items = $conn->query("SELECT id, task_detail FROM master_checklist_$dept ORDER BY id ASC")->fetch_all(MYSQLI_ASSOC); ?>
        <div class="<?= count($depts) > 1 ? 'col-lg-4' : 'col-12' ?>">
            <div class="border rounded-3 h-100 p-3 bg-white">
                <div class="fw-bold mb-3"><i class="bi <?= $icon ?> me-2"></i><?= $h($label) ?>
                    <span class="badge bg-light text-dark border ms-1"><?= count($items) ?></span></div>
                <form method="POST" action="<?= $h($action) ?>" class="input-group input-group-sm mb-3">
                    <input type="hidden" name="checklist_dept" value="<?= $dept ?>">
                    <input type="hidden" name="checklist_action" value="add">
                    <input type="text" name="name" class="form-control" placeholder="ชื่อรายการ..." aria-label="ชื่อรายการ (<?= $h($label) ?>)" required>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>เพิ่ม</button>
                </form>
                <ul class="list-group list-group-flush">
                    <?php foreach ($items as $row): ?>
                    <li class="list-group-item d-flex align-items-center gap-2 px-0 py-2">
                        <span class="flex-grow-1 text-break"><?= $h($row['task_detail']) ?></span>
                        <form method="POST" action="<?= $h($action) ?>" data-confirm="ยืนยันการลบ?" class="m-0">
                            <input type="hidden" name="checklist_dept" value="<?= $dept ?>">
                            <input type="hidden" name="checklist_action" value="delete">
                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                            <button type="submit" class="btn btn-outline-danger btn-sm" title="ลบ" aria-label="ลบ"><i class="bi bi-trash"></i></button>
                        </form>
                    </li>
                    <?php endforeach; ?>
                    <?php if (!$items): ?><li class="list-group-item text-muted small px-0">ยังไม่มีรายการ</li><?php endif; ?>
                </ul>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
<?php }
