<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/site_ui.php';

$books = loadBooks();
$entries = loadDictionary();
$isAdminUser = isAdmin();
$message = '';
$editEntry = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isAdminUser) {
    $act = $_POST['action'] ?? '';
    if ($act === 'save_entry') {
        $id = trim((string)($_POST['entry_id'] ?? ''));
        $word = trim((string)($_POST['word'] ?? ''));
        $pronunciation = trim((string)($_POST['pronunciation'] ?? ''));
        $origin = trim((string)($_POST['origin'] ?? 'বাংলা'));
        $root = trim((string)($_POST['root_word'] ?? ''));
        $category = trim((string)($_POST['category'] ?? 'শ্বরবিজ্ঞান'));
        $meaning = trim((string)($_POST['meaning'] ?? ''));
        $details = trim((string)($_POST['details'] ?? ''));
        $reference = trim((string)($_POST['reference'] ?? ''));

        if ($word !== '' && $meaning !== '') {
            $item = [
                'id' => $id !== '' ? $id : uniqid('dict_'),
                'word' => $word,
                'pronunciation' => $pronunciation,
                'origin' => $origin,
                'root_word' => $root,
                'category' => $category,
                'meaning' => $meaning,
                'details' => $details,
                'reference' => $reference,
                'updated_at' => date('Y-m-d H:i'),
            ];
            $found = false;
            foreach ($entries as $idx => $e) {
                if (($e['id'] ?? '') === $item['id']) {
                    $entries[$idx] = $item;
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                array_unshift($entries, $item);
            }
            saveDictionary($entries);
            $message = $found ? "ডিকশনারির ভুক্তি '{$word}' আপডেট হয়েছে!" : "নতুন শব্দ '{$word}' ডিকশনারিতে যুক্ত হয়েছে!";
        } else {
            $message = "অনুগ্রহ করে শব্দ ও মূল অর্থ লিখুন।";
        }
    } elseif ($act === 'delete_entry') {
        $id = trim((string)($_POST['entry_id'] ?? ''));
        $entries = array_values(array_filter($entries, function ($e) use ($id) {
            return ($e['id'] ?? '') !== $id;
        }));
        saveDictionary($entries);
        $message = "ডিকশনারির ভুক্তিটি মুছে ফেলা হয়েছে।";
    }
}

if ($isAdminUser && isset($_GET['edit'])) {
    $eid = trim((string)$_GET['edit']);
    foreach ($entries as $e) {
        if (($e['id'] ?? '') === $eid) {
            $editEntry = $e;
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
    <title>ডিকশনারি ফরমেট — Mythoscopedia</title>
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
        .filter-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-bottom: 18px; }
        .filter-bar input, .filter-bar select { padding: 9px 13px; border: 1px solid #cbd5e1; border-radius: 999px; background: #fff; font-size: 14px; }
        .filter-bar input { flex: 1 1 240px; }
        .dict-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 16px; }
        .dict-card {
            background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 18px;
            box-shadow: 0 4px 14px rgba(15, 23, 42, 0.04); display: flex; flex-direction: column; gap: 8px;
        }
        .dict-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; }
        .dict-word { margin: 0; font-size: 20px; color: #0f172a; }
        .dict-pron { font-size: 13px; color: #64748b; }
        .dict-badges { display: flex; gap: 6px; flex-wrap: wrap; }
        .badge { padding: 2px 9px; border-radius: 999px; font-size: 11.5px; font-weight: 700; }
        .badge-cat { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }
        .badge-org { background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; }
        .dict-meaning { font-size: 15px; font-weight: 600; color: #1e293b; line-height: 1.5; }
        .dict-details { font-size: 13.5px; color: #475569; line-height: 1.6; white-space: pre-line; }
        .dict-ref { font-size: 12px; color: #64748b; border-top: 1px solid #f1f5f9; padding-top: 8px; margin-top: auto; }
        .dict-actions { display: flex; gap: 8px; margin-top: 8px; }
        .empty-state { text-align: center; padding: 40px 20px; color: #64748b; background: #fff; border-radius: 14px; border: 1px dashed #cbd5e1; }
        @media print { .site-header, .site-footer, #dictFormPanel, .filter-bar, .dict-actions { display: none !important; } }
    </style>
</head>
<body>
<?php
$extraBtn = $isAdminUser ? '<button type="button" class="btn btn-primary" onclick="toggleDictForm()">+ নতুন শব্দ</button>' : '';
renderSiteHeader('dictionary', $books, $extraBtn);
?>

<div class="container">
    <?php if ($message): ?>
        <div class="alert"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <section class="page-hero">
        <div>
            <h2>📖 ডিকশনারি ফরমেট ও পরিভাষা কোষ</h2>
            <p>শ্বরবিজ্ঞান, আরবি, সংস্কৃত ও পৌরাণিক পরিভাষার সংকলন — মোট ভুক্তি: <b><?= count($entries) ?>টি</b></p>
        </div>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <button type="button" class="btn btn-soft" onclick="exportDictCsv()">⬇️ CSV ডাউনলোড</button>
            <button type="button" class="btn btn-soft" onclick="window.print()">🖨️ প্রিন্ট</button>
        </div>
    </section>

    <?php if ($isAdminUser): ?>
    <section id="dictFormPanel" class="panel-card" style="<?= ($editEntry || empty($entries)) ? '' : 'display:none;' ?>">
        <h3 style="margin-top:0;"><?= $editEntry ? '✏️ শব্দ সম্পাদনা করুন' : '➕ ডিকশনারিতে নতুন শব্দ যুক্ত করুন' ?></h3>
        <form method="POST">
            <input type="hidden" name="action" value="save_entry">
            <input type="hidden" name="entry_id" value="<?= htmlspecialchars($editEntry['id'] ?? '') ?>">
            <div class="form-grid">
                <div class="form-group">
                    <label>শব্দ / পরিভাষা *</label>
                    <input type="text" name="word" required value="<?= htmlspecialchars($editEntry['word'] ?? '') ?>" placeholder="যেমন: শ্বরবিজ্ঞান / হাক্বীক্বত">
                </div>
                <div class="form-group">
                    <label>উচ্চারণ (ঐচ্ছিক)</label>
                    <input type="text" name="pronunciation" value="<?= htmlspecialchars($editEntry['pronunciation'] ?? '') ?>" placeholder="যেমন: Haqiqat">
                </div>
                <div class="form-group">
                    <label>মূল ভাষা / উৎস</label>
                    <select name="origin">
                        <?php foreach (['বাংলা', 'আরবি', 'সংস্কৃত', 'ফার্সি', 'উর্দু', 'ইংরেজি', 'গ্রিক', 'অন্যান্য'] as $org): ?>
                            <option value="<?= $org ?>" <?= ($editEntry['origin'] ?? '') === $org ? 'selected' : '' ?>><?= $org ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>মূল ধাতু / Root Word</label>
                    <input type="text" name="root_word" value="<?= htmlspecialchars($editEntry['root_word'] ?? '') ?>" placeholder="যেমন: ح ق ق">
                </div>
                <div class="form-group">
                    <label>ক্যাটাগরি</label>
                    <input type="text" name="category" value="<?= htmlspecialchars($editEntry['category'] ?? 'শ্বরবিজ্ঞান') ?>" placeholder="যেমন: শ্বরবিজ্ঞান / পৌরাণিক">
                </div>
                <div class="form-group">
                    <label>গ্রন্থ / সূত্র (Reference)</label>
                    <input type="text" name="reference" value="<?= htmlspecialchars($editEntry['reference'] ?? '') ?>" placeholder="যেমন: আত্মতত্ত্ব ভেদ ১ম খণ্ড">
                </div>
            </div>
            <div class="form-group" style="margin-top:14px;">
                <label>মূল অর্থ *</label>
                <input type="text" name="meaning" required value="<?= htmlspecialchars($editEntry['meaning'] ?? '') ?>" placeholder="সংক্ষিপ্ত ও স্পষ্ট অর্থ লিখুন...">
            </div>
            <div class="form-group" style="margin-top:14px;">
                <label>বিস্তারিত ব্যাখ্যা ও উদাহরণ</label>
                <textarea name="details" rows="4" placeholder="বিস্তারিত ব্যাখ্যা, পৌরাণিক বা আধ্যাত্মিক প্রয়োগ লিখুন..."><?= htmlspecialchars($editEntry['details'] ?? '') ?></textarea>
            </div>
            <div style="margin-top:16px; display:flex; gap:10px; flex-wrap:wrap;">
                <button type="submit" class="btn btn-primary">✓ সংরক্ষণ করুন</button>
                <?php if ($editEntry): ?>
                    <a href="dictionary.php" class="btn btn-soft">বাতিল</a>
                <?php endif; ?>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <section class="panel-card">
        <div class="filter-bar">
            <input type="search" id="dictSearch" placeholder="🔍 শব্দ, অর্থ বা মূল ধাতু খুঁজুন..." oninput="filterDict()">
            <select id="dictOriginFilter" onchange="filterDict()">
                <option value="">সব ভাষা</option>
                <?php
                $origins = [];
                foreach ($entries as $e) {
                    $o = trim((string)($e['origin'] ?? ''));
                    if ($o !== '') $origins[$o] = true;
                }
                foreach (array_keys($origins) as $o): ?>
                    <option value="<?= htmlspecialchars($o) ?>"><?= htmlspecialchars($o) ?></option>
                <?php endforeach; ?>
            </select>
            <select id="dictCatFilter" onchange="filterDict()">
                <option value="">সব ক্যাটাগরি</option>
                <?php
                $cats = [];
                foreach ($entries as $e) {
                    $c = trim((string)($e['category'] ?? ''));
                    if ($c !== '') $cats[$c] = true;
                }
                foreach (array_keys($cats) as $c): ?>
                    <option value="<?= htmlspecialchars($c) ?>"><?= htmlspecialchars($c) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div id="editableContent" class="dict-grid">
            <?php if (empty($entries)): ?>
                <div class="empty-state" style="grid-column:1/-1;">
                    এখনো কোনো ডিকশনারি ভুক্তি যোগ করা হয়নি। উপরের ফর্ম থেকে প্রথম শব্দটি যুক্ত করুন।
                </div>
            <?php else: ?>
                <?php foreach ($entries as $e): ?>
                    <article class="dict-card"
                             data-search="<?= htmlspecialchars(mb_strtolower(($e['word'] ?? '') . ' ' . ($e['meaning'] ?? '') . ' ' . ($e['root_word'] ?? '') . ' ' . ($e['details'] ?? ''), 'UTF-8')) ?>"
                             data-origin="<?= htmlspecialchars($e['origin'] ?? '') ?>"
                             data-category="<?= htmlspecialchars($e['category'] ?? '') ?>">
                        <div class="dict-head">
                            <div>
                                <h3 class="dict-word"><?= htmlspecialchars($e['word'] ?? '') ?></h3>
                                <?php if (!empty($e['pronunciation'])): ?>
                                    <div class="dict-pron">[<?= htmlspecialchars($e['pronunciation']) ?>]</div>
                                <?php endif; ?>
                            </div>
                            <div class="dict-badges">
                                <?php if (!empty($e['origin'])): ?><span class="badge badge-org"><?= htmlspecialchars($e['origin']) ?></span><?php endif; ?>
                                <?php if (!empty($e['category'])): ?><span class="badge badge-cat"><?= htmlspecialchars($e['category']) ?></span><?php endif; ?>
                            </div>
                        </div>
                        <?php if (!empty($e['root_word'])): ?>
                            <div style="font-size:12.5px; color:#64748b;">মূল: <b><?= htmlspecialchars($e['root_word']) ?></b></div>
                        <?php endif; ?>
                        <div class="dict-meaning"><?= htmlspecialchars($e['meaning'] ?? '') ?></div>
                        <?php if (!empty($e['details'])): ?>
                            <div class="dict-details"><?= htmlspecialchars($e['details']) ?></div>
                        <?php endif; ?>
                        <?php if (!empty($e['reference'])): ?>
                            <div class="dict-ref">সূত্র: <?= htmlspecialchars($e['reference']) ?></div>
                        <?php endif; ?>
                        <?php if ($isAdminUser): ?>
                            <div class="dict-actions">
                                <a href="dictionary.php?edit=<?= urlencode($e['id'] ?? '') ?>" class="btn btn-soft" style="padding:5px 10px; font-size:12px;">✏️ সম্পাদনা</a>
                                <form method="POST" onsubmit="return confirm('এই শব্দটি মুছে ফেলবেন?');" style="display:inline;">
                                    <input type="hidden" name="action" value="delete_entry">
                                    <input type="hidden" name="entry_id" value="<?= htmlspecialchars($e['id'] ?? '') ?>">
                                    <button type="submit" class="btn btn-danger" style="padding:5px 10px; font-size:12px;">🗑️ মুছুন</button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>
</div>

<?php renderSiteFooter(); ?>

<script>
const DICT_DATA = <?= json_encode($entries, JSON_UNESCAPED_UNICODE) ?>;

function toggleDictForm() {
    const p = document.getElementById('dictFormPanel');
    if (!p) return;
    p.style.display = (p.style.display === 'none') ? 'block' : 'none';
    if (p.style.display === 'block') p.scrollIntoView({ behavior: 'smooth' });
}

function filterDict() {
    const q = (document.getElementById('dictSearch')?.value || '').trim().toLowerCase();
    const org = document.getElementById('dictOriginFilter')?.value || '';
    const cat = document.getElementById('dictCatFilter')?.value || '';
    document.querySelectorAll('.dict-card').forEach((card) => {
        const s = card.getAttribute('data-search') || '';
        const o = card.getAttribute('data-origin') || '';
        const c = card.getAttribute('data-category') || '';
        const show = (!q || s.includes(q)) && (!org || o === org) && (!cat || c === cat);
        card.style.display = show ? '' : 'none';
    });
}

function exportDictCsv() {
    const headers = ['শব্দ', 'উচ্চারণ', 'ভাষা', 'মূল', 'ক্যাটাগরি', 'অর্থ', 'বিস্তারিত', 'সূত্র'];
    const rows = (DICT_DATA || []).map(d => [d.word||'', d.pronunciation||'', d.origin||'', d.root_word||'', d.category||'', d.meaning||'', d.details||'', d.reference||'']);
    const csv = [headers.join(','), ...rows.map(r => r.map(v => `"${String(v).replace(/"/g, '""')}"`).join(','))].join('\n');
    const blob = new Blob(["\uFEFF" + csv], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'mythoscopedia_dictionary.csv';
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
</script>
</body>
</html>
