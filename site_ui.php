<?php
// শেয়ার্ড ওয়েবসাইট লেআউট (হেডার, নেভিগেশন বার, ফুটার ও সাধারণ স্টাইল)

function renderSiteBaseStyles() {
    ?>
    <style>
        <?= renderBookFontCss() ?>
        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; }
        body {
            font-family: var(--font-book);
            background: linear-gradient(180deg, #f8f5ee 0%, #f1ede2 100%);
            margin: 0; padding: 0; color: #1e293b; min-height: 100vh;
            display: flex; flex-direction: column;
        }
        button, input, select, textarea { font-family: inherit; }
        .site-header {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 65%, #273449 100%);
            color: #fff;
            border-bottom: 3px solid #f59e0b;
            box-shadow: 0 4px 18px rgba(15, 23, 42, 0.16);
            position: sticky; top: 0; z-index: 100;
        }
        .header-inner {
            max-width: 1200px; margin: 0 auto; padding: 12px 20px;
            display: flex; justify-content: space-between; align-items: center;
            flex-wrap: wrap; gap: 12px;
        }
        .brand-link { text-decoration: none; color: inherit; display: block; }
        .site-header h1 { margin: 0; font-size: 24px; color: #fbbf24; letter-spacing: 0.04em; line-height: 1.15; }
        .site-header small { color: #cbd5e1; font-size: 12.5px; display: block; }
        .site-nav {
            display: flex; align-items: center; gap: 6px; flex-wrap: wrap;
        }
        .nav-link {
            color: #e2e8f0; text-decoration: none; font-size: 14px; font-weight: 600;
            padding: 8px 13px; border-radius: 8px; transition: background 0.15s, color 0.15s;
            border: 1px solid transparent;
        }
        .nav-link:hover { background: rgba(255,255,255,0.1); color: #fff; }
        .nav-link.active {
            background: rgba(245, 158, 11, 0.18);
            color: #fbbf24;
            border-color: rgba(245, 158, 11, 0.45);
        }
        .header-actions {
            display: flex; gap: 8px; align-items: center; flex-wrap: wrap;
        }
        .btn { padding: 9px 16px; border: none; border-radius: 8px; cursor: pointer; font-weight: bold; font-size: 13.5px; transition: transform 0.15s ease, box-shadow 0.15s ease, filter 0.15s ease; text-decoration: none; display: inline-flex; align-items: center; justify-content: center; gap: 5px; }
        .btn:hover { transform: translateY(-1px); filter: brightness(1.03); }
        .btn:active { transform: translateY(0); }
        .btn-primary { background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%); color: #fff; text-shadow: 0 1px 1px rgba(0,0,0,0.18); box-shadow: 0 2px 8px rgba(217, 119, 6, 0.25); }
        .btn-blue { background: #2563eb; color: #fff; }
        .btn-dark { background: #334155; color: #fff; }
        .btn-danger { background: #dc2626; color: #fff; }
        .btn-soft { background: #f1f5f9; color: #1e293b; border: 1px solid #cbd5e1; }
        .audio-btn-listen, .audio-btn-stop { padding: 8px 13px; border: 1px solid rgba(255,255,255,0.25); border-radius: 8px; color: #fff; font-size: 13px; font-weight: bold; cursor: pointer; }
        .audio-btn-listen { background: #16a34a; }
        .audio-btn-stop { background: #dc2626; }
        .audio-btn-listen:hover { background: #15803d; }
        .audio-btn-stop:hover { background: #b91c1c; }

        .container { max-width: 1200px; width: 100%; margin: 24px auto 48px; padding: 0 20px; flex: 1 0 auto; }
        .alert { background: #dcfce7; color: #166534; padding: 12px 16px; border-radius: 10px; margin-bottom: 20px; border: 1px solid #86efac; box-shadow: 0 2px 8px rgba(22, 101, 52, 0.08); }
        .alert-error { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }

        .panel-card {
            background: rgba(255, 255, 255, 0.92);
            border: 1px solid rgba(15, 23, 42, 0.08);
            border-radius: 16px;
            padding: 22px 24px;
            box-shadow: 0 8px 28px rgba(15, 23, 42, 0.05);
            margin-bottom: 24px;
        }
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 15px; }
        .form-group { display: flex; flex-direction: column; }
        .form-group label { font-weight: bold; margin-bottom: 5px; font-size: 13px; color: #334155; }
        .form-group input, .form-group select, .form-group textarea { padding: 9px 11px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; background: #fff; transition: border-color 0.15s, box-shadow 0.15s; }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { outline: none; border-color: #d97706; box-shadow: 0 0 0 3px rgba(245, 158, 11, 0.18); }

        .site-footer {
            background: #0f172a;
            color: #cbd5e1;
            border-top: 3px solid #f59e0b;
            margin-top: auto;
            padding: 28px 20px 22px;
        }
        .footer-inner {
            max-width: 1200px; margin: 0 auto;
            display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 20px; align-items: start;
        }
        .footer-inner h3 { margin: 0 0 8px; color: #fbbf24; font-size: 17px; }
        .footer-inner p { margin: 0; font-size: 13.5px; line-height: 1.6; color: #94a3b8; }
        .footer-links { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 6px; }
        .footer-links a { color: #cbd5e1; text-decoration: none; font-size: 13.5px; }
        .footer-links a:hover { color: #fbbf24; }
        .footer-bottom {
            max-width: 1200px; margin: 18px auto 0; padding-top: 14px;
            border-top: 1px solid rgba(148, 163, 184, 0.2);
            display: flex; justify-content: space-between; flex-wrap: wrap; gap: 10px;
            font-size: 12.5px; color: #94a3b8;
        }

        @media (max-width: 768px) {
            .header-inner { padding: 12px 14px; }
            .site-nav { width: 100%; }
            .container { padding: 0 14px; }
            .panel-card { padding: 16px; }
        }
    </style>
    <?php
}

function renderSiteHeader($activePage = 'home', $books = [], $extraHtml = '') {
    $firstBookId = !empty($books) ? (array_key_first($books) ?: 'book_6b0656ef422e3') : 'book_6b0656ef422e3';
    ?>
    <header class="site-header">
        <div class="header-inner">
            <a href="index.php" class="brand-link">
                <h1>MYTHOSCOPIA</h1>
                <small>মিথোলজি, থিওলজি ও গবেষণা আর্কাইভ</small>
            </a>

            <nav class="site-nav" aria-label="প্রধান নেভিগেশন">
                <a href="index.php" class="nav-link <?= $activePage === 'home' ? 'active' : '' ?>">🏠 হোম ও বই</a>
                <a href="dictionary.php" class="nav-link <?= $activePage === 'dictionary' ? 'active' : '' ?>">📖 ডিকশনারি</a>
                <a href="tables.php" class="nav-link <?= $activePage === 'tables' ? 'active' : '' ?>">📊 সারণী</a>
                <a href="tafsir.php" class="nav-link <?= $activePage === 'tafsir' ? 'active' : '' ?>">📜 তাপসীর</a>
            </nav>

            <div class="header-actions">
                <a href="read.php?id=<?= urlencode($firstBookId) ?>&paper=default&view=public" class="btn btn-blue">🌐 পাবলিক ভিউয়ার</a>
                <?= $extraHtml ?>
                <button type="button" class="audio-btn-listen" onclick="startReadingBook()">🔊 শুনুন</button>
                <button type="button" class="audio-btn-stop" onclick="stopReadingBook()">⏹ বন্ধ</button>
            </div>
        </div>
    </header>
    <?php
}

function renderSiteFooter() {
    ?>
    <footer class="site-footer">
        <div class="footer-inner">
            <div>
                <h3>MYTHOSCOPIA</h3>
                <p>মিথোলজি, স্বরবিজ্ঞান, ডিকশনারি, সারণী ও তাপসীর গবেষণার সমন্বিত ডিজিটাল গ্রন্থাগার ও প্রকাশনা পোর্টাল।</p>
            </div>
            <div>
                <h3>বিভাগসমূহ</h3>
                <ul class="footer-links">
                    <li><a href="index.php#bookList">📚 বইয়ের তালিকা</a></li>
                    <li><a href="dictionary.php">📖 ডিকশনারি ফরমেট</a></li>
                    <li><a href="tables.php">📊 সারণী ফরমেট</a></li>
                    <li><a href="tafsir.php">📜 তাপসীর ফরমেট</a></li>
                </ul>
            </div>
            <div>
                <h3>প্রকাশনা ও তথ্য</h3>
                <p>বলন কাঁইজি আর্কাইভ • সমাচার প্রকাশনী<br>বাংলা, আরবি, সংস্কৃত ও ইংরেজি বহুমাত্রিক পাঠক অভিজ্ঞতা।</p>
            </div>
        </div>
        <div class="footer-bottom">
            <span>© <?= date('Y') ?> Mythoscopedia — সর্বস্বত্ব সংরক্ষিত</span>
            <span>ডিজিটাল আর্কাইভ ও ফরমেট স্টুডিও</span>
        </div>
    </footer>
    <?php
}
