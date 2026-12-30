<?php
include "header.php";
access_control(['admin', 'technician']);
include "config.php";
include_once "includes/checklist_manager.php";
$msg = checklistHandlePost($conn, ['mt']);
?>
<div class="container-fluid">
    <h4 class="mb-4"><i class="bi bi-ui-checks"></i> จัดการรายการตรวจสอบ (แผนกช่าง)</h4>
    <div class="card shadow-sm"><div class="card-body">
        <?php checklistRender($conn, ['mt'], 'checklist_mt.php', $msg); ?>
    </div></div>
</div>
<?php include "footer.php"; ?>
