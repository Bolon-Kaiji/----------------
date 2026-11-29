<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/site_ui.php';

$books = loadBooks();
$tables = loadTables();
$isAdminUser = isAdmin();
$message = '';
$editTable = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isAdminUser) {
    $act = $_POST['action'] ?? '';
    if ($act === 'save_table') {
        $id = trim((string)($_POST['table_id'] ?? ''));
        $title = trim((string)($_POST['title'] ?? ''));
        $category = trim((string)($_POST['category'] ?? 'সারণী'));
        $description = trim((string)($_POST['description'] ?? ''));
        $reference = trim((string)($_POST['reference'] ?? ''));
        $payload = json_decode((string)($_POST['table_json'] ?? ''), true);

        $headers = is_array($payload['headers'] ?? null) ? array_values($payload['headers']) : [];
        $rows = is_array($payload['rows'] ?? null) ? array_values($payload['rows']) : [];

        if ($title !== '' && !empty($headers)) {
            $item = [
                'id' => $id !== '' ? $id : uniqid('tbl_'),
                'title' => $title,
                'category' => $category,
                'description' => $description,
                'reference' => $reference,
                'headers' => $headers,
                'rows' => $rows,
                'updated_at' => date('Y-m-d H:i'),
            ];
            $found = false;
            foreach ($tables as $idx => $t) {
                if (($t['id'] ?? '') === $item['id']) {
                    $tables[$idx] = $item;
                    $found = true;
                    break;
                }
            }
            if (!$found) array_unshift($tables, $item);
            saveTables($tables);
            $message = $found ? "সারণী '{$title}' আপডেট হয়েছে!" : "নতুন সারণী '{$title}' সংরক্ষণ হয়েছে!";
        } else {
            $message = "অনুগ্রহ করে সারণীর শিরোনাম এবং অন্তত একটি কলাম দিন।";
        }
    } elseif ($act === 'delete_table') {
        $id = trim((string)($_POST['table_id'] ?? ''));
        $tables = array_values(array_filter($tables, function ($t) use ($id) {
            return ($t['id'] ?? '') !== $id;
        }));
        saveTables($tables);
        $message = "সারণীটি মুছে ফেলা হয়েছে।";
    }
}

if ($isAdminUser && isset($_GET['edit'])) {
    $eid = trim((string)$_GET['edit']);
    foreach ($tables as $t) {
        if (($t['id'] ?? '') === $eid) {
            $editTable = $t;
            break;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>সারণী ফরমেট — Mythoscopedia</title>
    <?php renderSiteBaseStyles(); ?>
    <style>
        .page-hero {
            background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%);
            color: #fff; border-radius: 16px; padding: 24px 28px; margin-bottom: 24px;
            display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px;
            border-left: 5px solid #f59e0b;
        }
        .page-hero h2 { margin: 0 0 6px; font-size: 24px; color: #fbbf24; }
        .page-hero p { margin: 0; color: #cbd5e1; font-size: 14px; }
        .builder-table-wrap { overflow-x: auto; margin-top: 14px; border: 1px solid #cbd5e1; border-radius: 10px; }
        .builder-table { width: 100%; border-collapse: collapse; font-size: 13.5px; background: #fff; }
        .builder-table th, .builder-table td { border: 1px solid #e2e8f0; padding: 6px; vertical-align: middle; }
        .builder-table th { background: #f8fafc; }
        .builder-table input { width: 100%; padding: 6px 8px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 13px; }
        .data-table-card {
            background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 20px;
            margin-bottom: 20px; box-shadow: 0 4px 14px rgba(15,23,42,0.04);
        }
        .data-table-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; margin-bottom: 12px; }
        .data-table-head h3 { margin: 0 0 4px; font-size: 20px; color: #0f172a; }
        .data-table-scroll { overflow-x: auto; }
        .data-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .data-table th { background: #0f172a; color: #fbbf24; padding: 10px 12px; text-align: left; border: 1px solid #1e293b; }
        .data-table td { padding: 9px 12px; border: 1px solid #e2e8f0; color: #1e293b; vertical-align: top; }
        .data-table tbody tr:nth-child(even) { background: #f8fafc; }
        .badge-cat { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; padding: 2px 10px; border-radius: 999px; font-size: 12px; font-weight: bold; }
        @media print { .site-header, .site-footer, #tableFormPanel, .table-filter-bar, .table-card-actions { display: none !important; } }
    </style>
</head>
<body>
<?php
$extraBtn = $isAdminUser ? '<button type="button" class="btn btn-primary" onclick="toggleTableForm()">+ নতুন সারণী</button>' : '';
renderSiteHeader('tables', $books, $extraBtn);
?>

<div class="container">
    <?php if ($message): ?>
        <div class="alert"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <section class="page-hero">
        <div>
            <h2>📊 সারণী ফরমেট ও তুলনামূলক চার্ট</h2>
            <p>পৌরাণিক চরিত্রায়ন, সংখ্যা সূত্র, ভাষা-তুলনা ও গবেষণামূলক সারণী তৈরি ও সংরক্ষণ — মোট সারণী: <b><?= count($tables) ?>টি</b></p>
        </div>
        <button type="button" class="btn btn-soft" onclick="window.print()">🖨️ প্রিন্ট</button>
    </section>

    <?php if ($isAdminUser): ?>
    <section id="tableFormPanel" class="panel-card" style="<?= ($editTable || empty($tables)) ? '' : 'display:none;' ?>">
        <h3 style="margin-top:0;"><?= $editTable ? '✏️ সারণী সম্পাদনা করুন' : '➕ নতুন সারণী তৈরি করুন' ?></h3>
        <form method="POST" onsubmit="return submitTableForm()">
            <input type="hidden" name="action" value="save_table">
            <input type="hidden" name="table_id" value="<?= htmlspecialchars($editTable['id'] ?? '') ?>">
            <input type="hidden" name="table_json" id="tableJsonInput">
            <div class="form-grid">
                <div class="form-group">
                    <label>সারণীর শিরোনাম *</label>
                    <input type="text" name="title" required value="<?= htmlspecialchars($editTable['title'] ?? '') ?>" placeholder="যেমন: পৌরাণিক মূলক সংখ্যা সারণী">
                </div>
                <div class="form-group">
                    <label>ক্যাটাগরি</label>
                    <input type="text" name="category" value="<?= htmlspecialchars($editTable['category'] ?? 'পৌরাণিক সারণী') ?>" placeholder="যেমন: সংখ্যাতত্ত্ব / পৌরাণিক">
                </div>
                <div class="form-group">
                    <label>সূত্র (Reference)</label>
                    <input type="text" name="reference" value="<?= htmlspecialchars($editTable['reference'] ?? '') ?>" placeholder="যেমন: উৎসের সন্ধান, অধ্যায় ৮">
                </div>
            </div>
            <div class="form-group" style="margin-top:12px;">
                <label>সংক্ষিপ্ত বর্ণনা</label>
                <input type="text" name="description" value="<?= htmlspecialchars($editTable['description'] ?? '') ?>" placeholder="এই সারণীর বিষয়বস্তু সংক্ষেপে লিখুন...">
            </div>

            <div style="margin-top:16px; display:flex; gap:8px; flex-wrap:wrap;">
                <button type="button" class="btn btn-soft" onclick="addCol()">+ কলাম যোগ করুন</button>
                <button type="button" class="btn btn-soft" onclick="addRow()">+ সারি যোগ করুন</button>
            </div>

            <div class="builder-table-wrap">
                <table class="builder-table" id="builderTable">
                    <thead id="builderHead"></thead>
                    <tbody id="builderBody"></tbody>
                </table>
            </div>

            <div style="margin-top:16px; display:flex; gap:10px; flex-wrap:wrap;">
                <button type="submit" class="btn btn-primary">✓ সারণী সংরক্ষণ করুন</button>
                <?php if ($editTable): ?>
                    <a href="tables.php" class="btn btn-soft">বাতিল</a>
                <?php endif; ?>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <section class="panel-card">
        <div class="table-filter-bar" style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:18px;">
            <input type="search" id="tableSearch" placeholder="🔍 সারণীর শিরোনাম বা তথ্য খুঁজুন..." oninput="filterTables()" style="flex:1 1 240px; padding:9px 14px; border:1px solid #cbd5e1; border-radius:999px;">
        </div>

        <div id="editableContent">
            <?php if (empty($tables)): ?>
                <div style="text-align:center; padding:40px 20px; color:#64748b; border:1px dashed #cbd5e1; border-radius:12px;">
                    এখনো কোনো সারণী তৈরি করা হয়নি। উপরের নির্মাতা ফর্ম থেকে প্রথম সারণী তৈরি করুন।
                </div>
            <?php else: ?>
                <?php foreach ($tables as $ti => $t): ?>
                    <article class="data-table-card" data-search="<?= htmlspecialchars(mb_strtolower(($t['title'] ?? '') . ' ' . ($t['description'] ?? '') . ' ' . ($t['category'] ?? ''), 'UTF-8')) ?>">
                        <div class="data-table-head">
                            <div>
                                <h3><?= htmlspecialchars($t['title'] ?? '') ?></h3>
                                <?php if (!empty($t['description'])): ?>
                                    <p style="margin:0 0 6px; color:#475569; font-size:13.5px;"><?= htmlspecialchars($t['description']) ?></p>
                                <?php endif; ?>
                                <span class="badge-cat"><?= htmlspecialchars($t['category'] ?? 'সারণী') ?></span>
                                <?php if (!empty($t['reference'])): ?>
                                    <span style="font-size:12.5px; color:#64748b; margin-left:8px;">সূত্র: <?= htmlspecialchars($t['reference']) ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="table-card-actions" style="display:flex; gap:8px; flex-wrap:wrap;">
                                <button type="button" class="btn btn-soft" style="padding:6px 11px; font-size:12.5px;" onclick="exportSingleTableCsv(<?= $ti ?>)">⬇️ CSV</button>
                                <?php if ($isAdminUser): ?>
                                    <a href="tables.php?edit=<?= urlencode($t['id'] ?? '') ?>" class="btn btn-soft" style="padding:6px 11px; font-size:12.5px;">✏️ সম্পাদনা</a>
                                    <form method="POST" onsubmit="return confirm('এই সারণীটি মুছে ফেলবেন?');" style="display:inline;">
                                        <input type="hidden" name="action" value="delete_table">
                                        <input type="hidden" name="table_id" value="<?= htmlspecialchars($t['id'] ?? '') ?>">
                                        <button type="submit" class="btn btn-danger" style="padding:6px 11px; font-size:12.5px;">🗑️ মুছুন</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="data-table-scroll">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <?php foreach (($t['headers'] ?? []) as $h): ?>
                                            <th><?= htmlspecialchars($h) ?></th>
                                        <?php endforeach; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach (($t['rows'] ?? []) as $row): ?>
                                        <tr>
                                            <?php foreach (($t['headers'] ?? []) as $ci => $_): ?>
                                                <td><?= htmlspecialchars($row[$ci] ?? '') ?></td>
                                            <?php endforeach; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>
</div>

<?php renderSiteFooter(); ?>

<script>
const TABLES_DATA = <?= json_encode($tables, JSON_UNESCAPED_UNICODE) ?>;
let builderHeaders = <?= json_encode($editTable['headers'] ?? ['ক্রমিক', 'পরিভাষা / বিষয়', 'ব্যাখ্যা / মান'], JSON_UNESCAPED_UNICODE) ?>;
let builderRows = <?= json_encode($editTable['rows'] ?? [['১', '', '']], JSON_UNESCAPED_UNICODE) ?>;

function renderBuilder() {
    const thead = document.getElementById('builderHead');
    const tbody = document.getElementById('builderBody');
    if (!thead || !tbody) return;

    let hHtml = '<tr>';
    builderHeaders.forEach((h, ci) => {
        hHtml += `<th><div style="display:flex;gap:4px;align-items:center;"><input type="text" value="${escapeAttr(h)}" onchange="builderHeaders[${ci}]=this.value" placeholder="কলাম ${ci+1}">`
            + (builderHeaders.length > 1 ? `<button type="button" onclick="removeCol(${ci})" style="border:none;background:#fee2e2;color:#b91c1c;border-radius:4px;cursor:pointer;padding:4px 7px;" title="কলাম মুছুন">×</button>` : '')
            + `</div></th>`;
    });
    hHtml += '<th style="width:60px;text-align:center;">মুছুন</th></tr>';
    thead.innerHTML = hHtml;

    let bHtml = '';
    builderRows.forEach((row, ri) => {
        bHtml += '<tr>';
        builderHeaders.forEach((_, ci) => {
            const val = row[ci] !== undefined ? row[ci] : '';
            bHtml += `<td><input type="text" value="${escapeAttr(val)}" onchange="builderRows[${ri}][${ci}]=this.value"></td>`;
        });
        bHtml += `<td style="text-align:center;"><button type="button" onclick="removeRow(${ri})" style="border:none;background:#fee2e2;color:#b91c1c;border-radius:4px;cursor:pointer;padding:4px 8px;">🗑️</button></td></tr>`;
    });
    tbody.innerHTML = bHtml;
}

function escapeAttr(s) {
    return String(s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

function addCol() {
    builderHeaders.push('নতুন কলাম');
    builderRows.forEach(r => r.push(''));
    renderBuilder();
}
function removeCol(ci) {
    if (builderHeaders.length <= 1) return;
    builderHeaders.splice(ci, 1);
    builderRows.forEach(r => r.splice(ci, 1));
    renderBuilder();
}
function addRow() {
    builderRows.push(builderHeaders.map(() => ''));
    renderBuilder();
}
function removeRow(ri) {
    if (builderRows.length <= 1) {
        builderRows[0] = builderHeaders.map(() => '');
    } else {
        builderRows.splice(ri, 1);
    }
    renderBuilder();
}
function submitTableForm() {
    document.getElementById('tableJsonInput').value = JSON.stringify({ headers: builderHeaders, rows: builderRows });
    return true;
}
function toggleTableForm() {
    const p = document.getElementById('tableFormPanel');
    if (!p) return;
    p.style.display = (p.style.display === 'none') ? 'block' : 'none';
    if (p.style.display === 'block') p.scrollIntoView({ behavior: 'smooth' });
}
function filterTables() {
    const q = (document.getElementById('tableSearch')?.value || '').trim().toLowerCase();
    document.querySelectorAll('.data-table-card').forEach(card => {
        const s = card.getAttribute('data-search') || '';
        card.style.display = (!q || s.includes(q)) ? '' : 'none';
    });
}
function exportSingleTableCsv(idx) {
    const t = TABLES_DATA[idx];
    if (!t) return;
    const csv = [(t.headers || []).map(v => `"${String(v).replace(/"/g, '""')}"`).join(','), ...(t.rows || []).map(r => (t.headers || []).map((_, ci) => `"${String(r[ci] ?? '').replace(/"/g, '""')}"`).join(','))].join('\n');
    const blob = new Blob(["\uFEFF" + csv], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = (t.title || 'table') + '.csv';
    a.click();
}
function startReadingBook() {
    window.speechSynthesis.cancel();
    const el = document.getElementById('editableContent');
    const txt = el ? el.innerText.trim() : '';
    if (!txt) return;
    const u = new SpeechSynthesisUtterance(txt.slice(0, 3000));
    u.lang = /[\u0980-\u09FF]/.test(txt) ? 'bn-BD' : 'en-US';
    window.speechSynthesis.speak(u);
}
function stopReadingBook() { window.speechSynthesis.cancel(); }

renderBuilder();
</script>
</body>
</html>
