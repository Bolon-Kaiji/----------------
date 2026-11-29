<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/site_ui.php';

$books = loadBooks();
$items = loadTafsir();
$isAdminUser = isAdmin();
$message = '';
$editItem = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isAdminUser) {
    $act = $_POST['action'] ?? '';
    if ($act === 'save_tafsir') {
        $id = trim((string)($_POST['tafsir_id'] ?? ''));
        $title = trim((string)($_POST['title'] ?? ''));
        $verseNo = trim((string)($_POST['verse_no'] ?? ''));
        $category = trim((string)($_POST['category'] ?? 'তাপসীর'));
        $originalText = trim((string)($_POST['original_text'] ?? ''));
        $translation = trim((string)($_POST['translation'] ?? ''));
        $wordNotes = trim((string)($_POST['word_notes'] ?? ''));
        $commentary = trim((string)($_POST['commentary'] ?? ''));
        $reference = trim((string)($_POST['reference'] ?? ''));

        if ($title !== '' && ($originalText !== '' || $commentary !== '')) {
            $item = [
                'id' => $id !== '' ? $id : uniqid('taf_'),
                'title' => $title,
                'verse_no' => $verseNo,
                'category' => $category,
                'original_text' => $originalText,
                'translation' => $translation,
                'word_notes' => $wordNotes,
                'commentary' => $commentary,
                'reference' => $reference,
                'updated_at' => date('Y-m-d H:i'),
            ];
            $found = false;
            foreach ($items as $idx => $t) {
                if (($t['id'] ?? '') === $item['id']) {
                    $items[$idx] = $item;
                    $found = true;
                    break;
                }
            }
            if (!$found) array_unshift($items, $item);
            saveTafsir($items);
            $message = $found ? "তাপসীর '{$title}' আপডেট হয়েছে!" : "নতুন তাপসীর '{$title}' সংরক্ষণ হয়েছে!";
        } else {
            $message = "অনুগ্রহ করে শিরোনাম এবং মূল পাঠ অথবা বিস্তারিত তাপসীর লিখুন।";
        }
    } elseif ($act === 'delete_tafsir') {
        $id = trim((string)($_POST['tafsir_id'] ?? ''));
        $items = array_values(array_filter($items, function ($t) use ($id) {
            return ($t['id'] ?? '') !== $id;
        }));
        saveTafsir($items);
        $message = "তাপসীর ভুক্তিটি মুছে ফেলা হয়েছে।";
    }
}

if ($isAdminUser && isset($_GET['edit'])) {
    $eid = trim((string)$_GET['edit']);
    foreach ($items as $t) {
        if (($t['id'] ?? '') === $eid) {
            $editItem = $t;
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
    <title>তাপসীর ফরমেট — Mythoscopedia</title>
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
        .tafsir-card {
            background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 22px;
            margin-bottom: 20px; box-shadow: 0 4px 16px rgba(15, 23, 42, 0.04);
        }
        .tafsir-header {
            display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap;
            padding-bottom: 12px; border-bottom: 2px solid #f1f5f9; margin-bottom: 14px;
        }
        .tafsir-header h3 { margin: 0; font-size: 20px; color: #0f172a; }
        .badge-cat { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: bold; }
        .badge-verse { background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: bold; }
        .tafsir-original {
            background: #fffbeb; border-right: 4px solid #f59e0b; border-left: 4px solid #f59e0b;
            padding: 14px 18px; border-radius: 10px; font-size: 18px; line-height: 1.8;
            color: #0f172a; margin-bottom: 14px; white-space: pre-line;
        }
        .tafsir-block { margin-bottom: 12px; }
        .tafsir-label { font-size: 12.5px; font-weight: bold; color: #92400e; text-transform: uppercase; margin-bottom: 4px; }
        .tafsir-text { font-size: 15px; line-height: 1.75; color: #1e293b; white-space: pre-line; }
        .tafsir-words { background: #f8fafc; border: 1px solid #e2e8f0; padding: 12px 14px; border-radius: 10px; font-size: 14px; line-height: 1.65; white-space: pre-line; }
        .tafsir-ref { font-size: 12.5px; color: #64748b; padding-top: 10px; border-top: 1px solid #f1f5f9; margin-top: 10px; }
        @media print { .site-header, .site-footer, #tafsirFormPanel, .tafsir-filter-bar, .tafsir-actions { display: none !important; } }
    </style>
</head>
<body>
<?php
$extraBtn = $isAdminUser ? '<button type="button" class="btn btn-primary" onclick="toggleTafsirForm()">+ নতুন তাপসীর</button>' : '';
renderSiteHeader('tafsir', $books, $extraBtn);
?>

<div class="container">
    <?php if ($message): ?>
        <div class="alert"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <section class="page-hero">
        <div>
            <h2>📜 তাপসীর ফরমেট ও ব্যাখ্যা স্টুডিও</h2>
            <p>মূল পাঠ, অনুবাদ, শব্দার্থ ও বিস্তারিত তাপসীর সংকলন — মোট তাপসীর: <b><?= count($items) ?>টি</b></p>
        </div>
        <button type="button" class="btn btn-soft" onclick="window.print()">🖨️ প্রিন্ট</button>
    </section>

    <?php if ($isAdminUser): ?>
    <section id="tafsirFormPanel" class="panel-card" style="<?= ($editItem || empty($items)) ? '' : 'display:none;' ?>">
        <h3 style="margin-top:0;"><?= $editItem ? '✏️ তাপসীর সম্পাদনা করুন' : '➕ নতুন তাপসীর যুক্ত করুন' ?></h3>
        <form method="POST">
            <input type="hidden" name="action" value="save_tafsir">
            <input type="hidden" name="tafsir_id" value="<?= htmlspecialchars($editItem['id'] ?? '') ?>">
            <div class="form-grid">
                <div class="form-group">
                    <label>শিরোনাম / সূরা বা অধ্যায় *</label>
                    <input type="text" name="title" required value="<?= htmlspecialchars($editItem['title'] ?? '') ?>" placeholder="যেমন: সূরা ফাতিহা / প্রথম বাণী">
                </div>
                <div class="form-group">
                    <label>আয়াত / শ্লোক / সূত্র নম্বর</label>
                    <input type="text" name="verse_no" value="<?= htmlspecialchars($editItem['verse_no'] ?? '') ?>" placeholder="যেমন: আয়াত ১-৭ / সূত্র ১২">
                </div>
                <div class="form-group">
                    <label>ক্যাটাগরি</label>
                    <input type="text" name="category" value="<?= htmlspecialchars($editItem['category'] ?? 'তাপসীর') ?>" placeholder="যেমন: তাফসীর / শ্বরবিজ্ঞান ব্যাখ্যা">
                </div>
                <div class="form-group">
                    <label>গ্রন্থ / সূত্র (Reference)</label>
                    <input type="text" name="reference" value="<?= htmlspecialchars($editItem['reference'] ?? '') ?>" placeholder="যেমন: আত্মতত্ত্ব ভেদ">
                </div>
            </div>
            <div class="form-group" style="margin-top:12px;">
                <label>মূল পাঠ (আরবি / বাংলা / মূল উদ্ধৃতি)</label>
                <textarea name="original_text" rows="3" placeholder="মূল আয়াত, শ্লোক বা উদ্ধৃতি লিখুন..."><?= htmlspecialchars($editItem['original_text'] ?? '') ?></textarea>
            </div>
            <div class="form-group" style="margin-top:12px;">
                <label>সরল অনুবাদ</label>
                <textarea name="translation" rows="3" placeholder="সরল বাংলা বা ইংরেজি অনুবাদ..."><?= htmlspecialchars($editItem['translation'] ?? '') ?></textarea>
            </div>
            <div class="form-group" style="margin-top:12px;">
                <label>শব্দার্থ ও পরিভাষা বিশ্লেষণ</label>
                <textarea name="word_notes" rows="3" placeholder="গুরুত্বপূর্ণ শব্দের অর্থ ও ব্যুৎপত্তি..."><?= htmlspecialchars($editItem['word_notes'] ?? '') ?></textarea>
            </div>
            <div class="form-group" style="margin-top:12px;">
                <label>বিস্তারিত তাপসীর ও ব্যাখ্যা</label>
                <textarea name="commentary" rows="6" placeholder="বিস্তারিত তাপসীর, ঐতিহাসিক ও আধ্যাত্মিক বিশ্লেষণ লিখুন..."><?= htmlspecialchars($editItem['commentary'] ?? '') ?></textarea>
            </div>
            <div style="margin-top:16px; display:flex; gap:10px; flex-wrap:wrap;">
                <button type="submit" class="btn btn-primary">✓ সংরক্ষণ করুন</button>
                <?php if ($editItem): ?>
                    <a href="tafsir.php" class="btn btn-soft">বাতিল</a>
                <?php endif; ?>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <section class="panel-card">
        <div class="tafsir-filter-bar" style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:18px;">
            <input type="search" id="tafsirSearch" placeholder="🔍 শিরোনাম, মূল পাঠ, অনুবাদ বা ব্যাখ্যা খুঁজুন..." oninput="filterTafsir()" style="flex:1 1 240px; padding:9px 14px; border:1px solid #cbd5e1; border-radius:999px;">
            <select id="tafsirCatFilter" onchange="filterTafsir()" style="padding:9px 12px; border:1px solid #cbd5e1; border-radius:999px; background:#fff;">
                <option value="">সব ক্যাটাগরি</option>
                <?php
                $cats = [];
                foreach ($items as $t) {
                    $c = trim((string)($t['category'] ?? ''));
                    if ($c !== '') $cats[$c] = true;
                }
                foreach (array_keys($cats) as $c): ?>
                    <option value="<?= htmlspecialchars($c) ?>"><?= htmlspecialchars($c) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div id="editableContent">
            <?php if (empty($items)): ?>
                <div style="text-align:center; padding:40px 20px; color:#64748b; border:1px dashed #cbd5e1; border-radius:12px;">
                    এখনো কোনো তাপসীর যুক্ত করা হয়নি। উপরের ফর্ম থেকে প্রথম তাপসীর তৈরি করুন।
                </div>
            <?php else: ?>
                <?php foreach ($items as $t): ?>
                    <article class="tafsir-card"
                             data-search="<?= htmlspecialchars(mb_strtolower(($t['title'] ?? '') . ' ' . ($t['original_text'] ?? '') . ' ' . ($t['translation'] ?? '') . ' ' . ($t['commentary'] ?? ''), 'UTF-8')) ?>"
                             data-category="<?= htmlspecialchars($t['category'] ?? '') ?>">
                        <div class="tafsir-header">
                            <div>
                                <h3><?= htmlspecialchars($t['title'] ?? '') ?></h3>
                                <div style="display:flex; gap:6px; flex-wrap:wrap; margin-top:6px;">
                                    <?php if (!empty($t['verse_no'])): ?><span class="badge-verse"><?= htmlspecialchars($t['verse_no']) ?></span><?php endif; ?>
                                    <?php if (!empty($t['category'])): ?><span class="badge-cat"><?= htmlspecialchars($t['category']) ?></span><?php endif; ?>
                                </div>
                            </div>
                            <?php if ($isAdminUser): ?>
                                <div class="tafsir-actions" style="display:flex; gap:8px;">
                                    <a href="tafsir.php?edit=<?= urlencode($t['id'] ?? '') ?>" class="btn btn-soft" style="padding:6px 11px; font-size:12.5px;">✏️ সম্পাদনা</a>
                                    <form method="POST" onsubmit="return confirm('এই তাপসীরটি মুছে ফেলবেন?');" style="display:inline;">
                                        <input type="hidden" name="action" value="delete_tafsir">
                                        <input type="hidden" name="tafsir_id" value="<?= htmlspecialchars($t['id'] ?? '') ?>">
                                        <button type="submit" class="btn btn-danger" style="padding:6px 11px; font-size:12.5px;">🗑️ মুছুন</button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php if (!empty($t['original_text'])): ?>
                            <div class="tafsir-original"><?= htmlspecialchars($t['original_text']) ?></div>
                        <?php endif; ?>

                        <?php if (!empty($t['translation'])): ?>
                            <div class="tafsir-block">
                                <div class="tafsir-label">অনুবাদ</div>
                                <div class="tafsir-text"><?= htmlspecialchars($t['translation']) ?></div>
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($t['word_notes'])): ?>
                            <div class="tafsir-block">
                                <div class="tafsir-label">শব্দার্থ ও পরিভাষা</div>
                                <div class="tafsir-words"><?= htmlspecialchars($t['word_notes']) ?></div>
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($t['commentary'])): ?>
                            <div class="tafsir-block">
                                <div class="tafsir-label">বিস্তারিত তাপসীর</div>
                                <div class="tafsir-text"><?= htmlspecialchars($t['commentary']) ?></div>
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($t['reference'])): ?>
                            <div class="tafsir-ref">সূত্র: <?= htmlspecialchars($t['reference']) ?></div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>
</div>

<?php renderSiteFooter(); ?>

<script>
function toggleTafsirForm() {
    const p = document.getElementById('tafsirFormPanel');
    if (!p) return;
    p.style.display = (p.style.display === 'none') ? 'block' : 'none';
    if (p.style.display === 'block') p.scrollIntoView({ behavior: 'smooth' });
}
function filterTafsir() {
    const q = (document.getElementById('tafsirSearch')?.value || '').trim().toLowerCase();
    const cat = document.getElementById('tafsirCatFilter')?.value || '';
    document.querySelectorAll('.tafsir-card').forEach(card => {
        const s = card.getAttribute('data-search') || '';
        const c = card.getAttribute('data-category') || '';
        const show = (!q || s.includes(q)) && (!cat || c === cat);
        card.style.display = show ? '' : 'none';
    });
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
