<?php
session_start();
if (!isset($_GET['download']) && extension_loaded('zlib') && !ini_get('zlib.output_compression')) {
    @ob_start('ob_gzhandler');
}
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/store.php';

$books = loadBooks();
$id = $_GET['id'] ?? '';
$paperIdx = $_GET['paper'] ?? 'default';
$chapIdx = isset($_GET['chap']) ? (int)$_GET['chap'] : 0;
$isAdminUser = isAdmin();
$isPublicView = !$isAdminUser || (($_GET['view'] ?? '') === 'public') || (($_GET['public'] ?? '') === '1');

// কোনো বই নির্বাচন করা না থাকলে হোমপেজে পাঠিয়ে দিন
if ($id === '') {
    header('Location: index.php');
    exit;
}

if (!isset($books[$id])) {
    die("বইটি খুঁজে পাওয়া যায়নি! <a href='index.php'>হোমপেজে ফিরে যান</a>");
}

$book = $books[$id];
$volInfo = seriesResolveVolumeInfo($book, $books);
$chapters = null;
$getChapters = function () use ($id, &$chapters) {
    if ($chapters === null) {
        $chapters = loadChapters($id);
    }
    return $chapters;
};

// ---- পেমেন্ট ও অ্যাকসেস (সব ধরণের সংগ্রহ) ----
require_once __DIR__ . '/pay.php';
function priceToNumber($str) {
    $map = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];
    $s = strtr((string)$str, $map);
    if (preg_match('/[0-9]+(?:\.[0-9]+)?/', $s, $m)) return (float)$m[0];
    return 0.0;
}
$priceNum = priceToNumber($book['price'] ?? '');
$accessType = $book['access'] ?? 'সাবস্ক্রিপশন';
$visitor = payVisitor();
$allDir = __DIR__;
$trustKey = 'paid_' . $id;
$trustAmount = isset($_SESSION[$trustKey]) ? (float)$_SESSION[$trustKey] : 0.0;
$approvedAmount = payApproved($allDir, $id, $visitor);
$pendingCount = payPendingCount($allDir, $id, $visitor);

// পেমেন্ট জমা
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'pay') {
    $method = $_POST['method'] ?? 'trust';
    $amt = (float)($_POST['amount'] ?? 0);
    if ($amt > 0) {
        if ($method === 'trust') {
            if ($amt > $trustAmount) { $_SESSION[$trustKey] = $amt; $trustAmount = $amt; }
        } else {
            $rows = payLoad($allDir);
            $rows[] = [
                'id' => uniqid('pay_'),
                'book_id' => $id,
                'book_title' => $book['title'] ?? '',
                'visitor' => $visitor,
                'name' => substr($_POST['name'] ?? '', 0, 60),
                'contact' => substr($_POST['contact'] ?? '', 0, 60),
                'method' => $method,
                'amount' => $amt,
                'trxid' => substr($_POST['trxid'] ?? '', 0, 80),
                'status' => 'pending',
                'created' => date('Y-m-d H:i'),
            ];
            paySave($allDir, $rows);
        }
    }
    header('Location: ?id=' . urlencode($id) . '&paper=' . urlencode($paperIdx) . '&chap=' . $chapIdx);
    exit;
}

$isFreeBook = ($accessType === 'ফ্রি' || $priceNum <= 0);
$paidAmount = $trustAmount + $approvedAmount;
$paidFraction = $isFreeBook ? 1.0 : min(1.0, $paidAmount / $priceNum);
$fullAccess = $paidFraction >= 1.0;

// লোকাল ডেভেলপমেন্টে (localhost / 127.0.0.1) পূর্ণ অ্যাক্সেস — বই পড়া ও সম্পাদনার জন্য।
// cPanel-এ (প্রোডাকশন) REMOTE_ADDR কখনো localhost হয় না, তাই পেমেন্ট-প্রাচীর সেখানে অক্ষত থাকবে।
$isLocalDev = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
if ($isLocalDev) $fullAccess = true;

// AJAX: বইয়ের ভেতরে সার্চের জন্য অধ্যায়ের লেখা (অন-ডিমান্ড লোড)
if (isset($_GET['ajax']) && $_GET['ajax'] === 'search_data') {
    header('Content-Type: application/json; charset=UTF-8');
    $safeId = preg_replace('/[^A-Za-z0-9_]/', '', $id);
    $srcFile = storeChaptersFile($id);
    $srcMtime = file_exists($srcFile) ? (int)filemtime($srcFile) : 0;
    $searchCacheFile = BOOKS_DATA_DIR . '/' . $safeId . '_search_f1.json';
    if ($fullAccess && file_exists($searchCacheFile) && (int)filemtime($searchCacheFile) >= $srcMtime) {
        readfile($searchCacheFile);
        exit;
    }
    $chapters = $getChapters();
    $searchChapters = [];
    if ($fullAccess) {
        foreach ($chapters as $ci => $ch) {
            $searchChapters[] = [
                'idx' => $ci,
                'title' => $ch['title'],
                'plain' => $ch['plain'] ?? strip_tags($ch['content'] ?? ''),
            ];
        }
        $json = json_encode($searchChapters, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json !== false) {
            storeInit();
            $tmp = $searchCacheFile . '.tmp';
            if (file_put_contents($tmp, $json, LOCK_EX) !== false) {
                @rename($tmp, $searchCacheFile);
            }
        }
        echo $json;
    } else {
        $curCh = $chapters[$chapIdx] ?? ($chapters[0] ?? ['title' => $book['title'] ?? 'প্রথম অধ্যায়', 'content' => '', 'plain' => '']);
        $pf = $curCh['plain'] ?? strip_tags($curCh['content'] ?? '');
        $showLen = (int)floor(mb_strlen($pf) * $paidFraction);
        $searchChapters[] = [
            'idx' => $chapIdx,
            'title' => $curCh['title'],
            'plain' => mb_substr($pf, 0, $showLen),
        ];
        echo json_encode($searchChapters, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

// ডাউনলোড (আনলক করা অংশ পর্যন্ত)
if (isset($_GET['download'])) {
    $chapters = $getChapters();
    $dl = $chapters[$chapIdx]['plain'] ?? strip_tags($chapters[$chapIdx]['content'] ?? '');
    if (!$fullAccess) $dl = mb_substr($dl, 0, (int)floor(mb_strlen($dl) * $paidFraction));
    $fname = preg_replace('/[^A-Za-z0-9 _-]/', '', $book['title']);
    if ($fname === '') $fname = 'book';
    header('Content-Type: text/plain; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $fname . '.txt"');
    echo $dl;
    exit;
}

// লাইভ এডিট ও নতুন অধ্যায় সংরক্ষণ (শুধু অ্যাডমিন)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isAdminUser) {
    if (isset($_POST['save_edit'])) {
        $chapters = $getChapters();
        $oldPlain = $chapters[$chapIdx]['plain'] ?? '';
        $editedContent = (string)($_POST['edited_content'] ?? '');
        // রেন্ডারের সময় স্বয়ংক্রিয়ভাবে যুক্ত হওয়া অধ্যায়-ব্যানার, উপশিরোনাম ক্লাস/আইডি, টেবিল র‍্যাপার, ছবির ফ্রেম ও মার্কার সরিয়ে মূল কনটেন্ট সংরক্ষণ
        $editedContent = preg_replace('/<mark\b[^>]*class="[^"]*\bmw-search-hit\b[^"]*"[^>]*>(.*?)<\/mark>/su', '$1', $editedContent);
        $editedContent = stripCiteRefSpans($editedContent);
        $editedContent = preg_replace('/<h2\b[^>]*class="[^"]*\bmw-chapter-title\b[^"]*"[^>]*>.*?<\/h2>/su', '', $editedContent);
        $editedContent = preg_replace('/\s+id="toc-(?:chap|sub|app)-[0-9-]+"/u', '', $editedContent);
        $editedContent = preg_replace('/(<p\b[^>]*?)\s+class="mw-sub-title"/u', '$1', $editedContent);
        $editedContent = preg_replace('/<a\b[^>]*id="toc-body-start"[^>]*><\/a>/u', '', $editedContent);
        $editedContent = preg_replace('/<div\b[^>]*class="[^"]*\bmw-table-wrap\b[^"]*"[^>]*>(<table\b.*?<\/table>)<\/div>/su', '$1', $editedContent);
        $editedContent = preg_replace_callback('/<figure\b[^>]*class="[^"]*\bmw-wiki-thumb\b[^"]*"[^>]*>(.*?)<\/figure>/su', function ($m) {
            $inner = $m[1];
            $media = '';
            $cap = '';
            if (preg_match('/<div\b[^>]*class="[^"]*\bmw-wiki-thumb-media\b[^"]*"[^>]*>(.*?)<\/div>/su', $inner, $mm)) {
                $media = '<p style="margin:0 0 .6em;text-align:center;">' . $mm[1] . '</p>';
            }
            if (preg_match('/<figcaption\b[^>]*class="[^"]*\bmw-wiki-thumbcaption\b[^"]*"[^>]*>(.*?)<\/figcaption>/su', $inner, $cm)) {
                $cap = '<p style="margin:0 0 .6em;text-align:center;">' . $cm[1] . '</p>';
            }
            return ($media !== '' || $cap !== '') ? ($media . $cap) : $m[0];
        }, $editedContent);

        $chapters[$chapIdx]['title'] = $_POST['edited_title'];
        $chapters[$chapIdx]['content'] = $editedContent;

        $newPlain = htmlToPlainText($editedContent);
        // মূল বই আপলোডের সময় plain-এ থাকা #-যুক্ত সূচিপত্র ব্লক (যা HTML-এ থাকে না) সংরক্ষণ
        if (extractTocBlock($newPlain) === '') {
            $tocBlock = extractTocBlock($oldPlain);
            if ($tocBlock !== '') {
                $newPlain = injectTocBlockIntoPlain($newPlain, $tocBlock);
            }
        }
        $chapters[$chapIdx]['plain'] = $newPlain;
        saveChapters($id, $chapters);
        if ($chapIdx === 0 && isset($books[$id])) {
            $books[$id]['colophon'] = extractColophonFromText($newPlain, $books[$id]['colophon'] ?? [], $books[$id]);
            saveBooks($books);
        }

        $toPublic = (($_POST['redirect_public'] ?? '') === '1') || $isPublicView;
        $redirectUrl = '?id=' . urlencode($id) . '&paper=' . urlencode($paperIdx) . '&chap=' . $chapIdx . ($toPublic ? '&view=public' : '') . '&saved=1';
        header('Location: ' . $redirectUrl);
        exit;
    } elseif (isset($_POST['add_chapter']) && !$isPublicView) {
        $chapters = $getChapters();
        $chapters[] = [
            'title' => htmlspecialchars($_POST['new_chap_title']),
            'content' => 'নতুন অধ্যায়ের লেখা এখানে এডিট করে যুক্ত করুন...',
            'plain' => ''
        ];
        saveChapters($id, $chapters);
        $chapIdx = count($chapters) - 1;
    }
}

// বাছাই করা কাগজের টেক্সচার সেট করা
$bgStyle = "background-color: #ffffff;";
$textColor = "#202122";
$currentPaperName = "সাধারণ কাগজ";

if ($paperIdx !== 'default' && isset($book['papers'][$paperIdx])) {
    $selectedPaper = $book['papers'][$paperIdx];
    $bgStyle = "background-image: url('" . $selectedPaper['image'] . "'); background-size: cover; background-attachment: fixed;";
    $textColor = $selectedPaper['textColor'];
    $currentPaperName = $selectedPaper['name'];
}

$safeId = preg_replace('/[^A-Za-z0-9_]/', '', $id);
$srcChapFile = storeChaptersFile($id);
$srcMtime = file_exists($srcChapFile) ? (int)filemtime($srcChapFile) : 0;
$srcSize = file_exists($srcChapFile) ? (int)filesize($srcChapFile) : 0;
$refsHash = md5(json_encode($book['references'] ?? [], JSON_UNESCAPED_UNICODE));
$renderCacheVer = 8;
$citeMap = [];
$cacheMetaFile = BOOKS_DATA_DIR . '/' . $safeId . '_render_c' . $chapIdx . '_f1.meta.json';
$cacheBodyFile = BOOKS_DATA_DIR . '/' . $safeId . '_render_c' . $chapIdx . '_f1.body.html';

$cacheHit = false;
if ($fullAccess && $_SERVER['REQUEST_METHOD'] !== 'POST' && file_exists($cacheMetaFile) && file_exists($cacheBodyFile)) {
    $cachedMeta = json_decode(@file_get_contents($cacheMetaFile), true);
    if (
        is_array($cachedMeta)
        && ($cachedMeta['ver'] ?? 0) === $renderCacheVer
        && ($cachedMeta['src_mtime'] ?? -1) === $srcMtime
        && ($cachedMeta['src_size'] ?? -1) === $srcSize
        && ($cachedMeta['refs_hash'] ?? '') === $refsHash
    ) {
        $cachedBody = @file_get_contents($cacheBodyFile);
        if ($cachedBody !== false) {
            $cacheHit = true;
            $chapters = [];
            foreach (($cachedMeta['chapter_titles'] ?? []) as $ct) {
                $chapters[] = ['title' => $ct];
            }
            $currentChapter = ['title' => $cachedMeta['current_title'] ?? ($book['title'] ?? 'প্রথম অধ্যায়')];
            $toc = $cachedMeta['toc'] ?? [];
            $appendixToc = $cachedMeta['appendixToc'] ?? [];
            $readMinutes = (int)($cachedMeta['readMinutes'] ?? 1);
            $isHtml = (bool)($cachedMeta['isHtml'] ?? true);
            $bookNotes = $cachedMeta['bookNotes'] ?? [];
            $citeMap = $cachedMeta['citeMap'] ?? [];
            $bodyHtml = $cachedBody;
        }
    }
}

if (!$cacheHit) {
    $chapters = $getChapters();
    $currentChapter = $chapters[$chapIdx] ?? ($chapters[0] ?? ['title' => $book['title'] ?? 'প্রথম অধ্যায়', 'content' => '', 'plain' => '']);

    // আনুমানিক পাঠকাল (মিনিট)
    $plainForCount = trim(strip_tags($currentChapter['plain'] ?? $currentChapter['content'] ?? ''));
    $wordCountEst = $plainForCount !== '' ? (int)preg_match_all('/\S+/u', $plainForCount) : 0;
    $readMinutes = max(1, (int)ceil($wordCountEst / 180));

    // সূচিপত্র (বইয়ের প্রথম অধ্যায়ের ভেতর থেকে)
    $plain0 = $chapters[0]['plain'] ?? strip_tags($chapters[0]['content'] ?? '');
    $toc = parseBookToc($plain0);
    // বইয়ের সূচিপত্রের "তথ্যসূত্র (References)" অংশে যা আছে সেটাই পরিশিষ্ট তালিকা; না থাকলে পরিচিত শিরোনাম খোঁজা
    $appendixToc = splitTocReferences($toc);
    $appendixCandidates = empty($appendixToc) ? [
        'ব্যবহৃত সঙ্কেতাদি',
        'পৌরাণিক ৪০ মূলক সংখ্যার সারণী',
        'শ্বরবিজ্ঞান বিষয়ক শব্দসংক্ষেপ',
        'ব্যাকরণ বিষয়ক শব্দসংক্ষেপ',
        'ভাষা বিষয়ক শব্দসংক্ষেপ',
        'বিষয় বিষয়ক শব্দসংক্ষেপ',
        'আরবি, ফার্সি, উর্দু ও হিন্দি ভাষার লিপ্যন্তর নিয়মাবলী',
        'লিপ্যন্তর- ১',
        'লিপ্যন্তর- ২',
        'প্রামাণ্য গ্রন্থপঞ্জি',
        'অন্যান্য গ্রন্থাদি',
        'কাঁই পরিবারের প্রামাণ্য গ্রন্থপঞ্জি (সন্নিবদ্ধ চলমান)',
        'কাঁই পরিবারের প্রকাশিত গ্রন্থসমূহ',
        'বলন বিষয়ক গ্রন্থ',
        'লালন বিষয়ক গ্রন্থ',
        'বৈদিক সঙ্কেত',
    ] : [];
    if (empty($appendixToc) && $plain0 !== '') {
        $plain0Norm = normBnToc($plain0);
        foreach ($appendixCandidates as $cand) {
            if (mb_strpos($plain0Norm, normBnToc(tocKey($cand))) !== false) {
                $appendixToc[] = $cand;
            }
        }
    }
    $plainFull = $currentChapter['plain'] ?? strip_tags($currentChapter['content'] ?? '');
    if ($fullAccess) {
        $bodyHtml = $currentChapter['content'];
        $isHtml = (strpos($bodyHtml, '<p') !== false || strpos($bodyHtml, '<table') !== false || strpos($bodyHtml, '<img') !== false);
        if ($isHtml) {
            // পুরো বইয়ের সব অধ্যায়ে ইনলাইন ফন্ট-ফ্যামিলি সরানো (কনফিগার করা ফন্ট স্ট্যাক স্থায়ী রাখতে)
            $tmp = preg_replace('/font-family\s*:\s*[^;"]+;?/iu', '', $bodyHtml);
            if ($tmp !== null) $bodyHtml = $tmp;
            $tmp = preg_replace('/\s+style="\s*"/u', '', $bodyHtml);
            if ($tmp !== null) $bodyHtml = $tmp;
        }
        if ($chapIdx === 0 && !empty($toc)) {
            if ($isHtml) {
                // অপ্রয়োজনীয় 14pt/খালি <span> ট্যাগ সরিয়ে DOM হালকা করা (সম্পাদনা ও পাবলিক ভিউ উভয় পেজে Out of Memory প্রতিরোধ)
                $tmp = preg_replace('/font-size:\s*14pt;?/u', '', $bodyHtml);
                if ($tmp !== null) $bodyHtml = $tmp;
                $tmp = preg_replace('/\s+style="\s*"/u', '', $bodyHtml);
                if ($tmp !== null) $bodyHtml = $tmp;
                for ($si = 0; $si < 3; $si++) {
                    $tmp = preg_replace('/<span>([^<]*)<\/span>/u', '$1', $bodyHtml);
                    if ($tmp === null || $tmp === $bodyHtml) break;
                    $bodyHtml = $tmp;
                }
                for ($si = 0; $si < 3; $si++) {
                    $tmp = preg_replace('/<span (style="[^"]+")>([^<]*)<\/span><span \1>([^<]*)<\/span>/u', '<span $1>$2$3</span>', $bodyHtml);
                    if ($tmp === null || $tmp === $bodyHtml) break;
                    $bodyHtml = $tmp;
                }
                // অধ্যায়ের শিরোনাম ও উপশিরোনামগুলোকে সূচিপত্র অনুসারে নান্দনিক হেডিংয়ে রূপান্তর
                $bodyHtml = decorateChapterHeadings($bodyHtml, $toc, $appendixToc ?? []);
            } else {
                $bodyHtml = injectBodyStartMarker($bodyHtml);
            }
        }
        // এডিটরে ম্যানুয়ালি/কপি-পেস্টের মাধ্যমে যুক্ত স্থায়ী উপশিরোনাম ডিজাইন (data-mw-sub) সব অধ্যায়ে প্রয়োগ
        if ($isHtml && strpos($bodyHtml, 'data-mw-sub=') !== false) {
            $bodyHtml = preg_replace_callback('/<p\b([^>]*\bdata-mw-sub="[^"]*"[^>]*)>/iu', function ($m) {
                $attrs = $m[1];
                if (preg_match('/\bmw-sub-title\b/u', $attrs)) return $m[0];
                if (preg_match('/\bclass="([^"]*)"/iu', $attrs)) {
                    $attrs = preg_replace('/\bclass="([^"]*)"/iu', 'class="$1 mw-sub-title"', $attrs, 1);
                } else {
                    $attrs .= ' class="mw-sub-title"';
                }
                return '<p' . $attrs . '>';
            }, $bodyHtml);
        }
    } else {
        // আংশিক আনলক — প্রথম অংশের পূর্বরূপ
        $isHtml = false;
        $showLen = (int)floor(mb_strlen($plainFull) * $paidFraction);
        $bodyHtml = mb_substr($plainFull, 0, $showLen);
    }
    $bodyHtml = numberBookNotesInContent($bodyHtml, $isHtml);
    if ($isHtml) {
        $bodyHtml = decorateBookTables($bodyHtml);
        $bodyHtml = decorateBookImages($bodyHtml);
    }
    $bookNotes = extractBookNotes($fullAccess ? $plainFull : $bodyHtml, $book);
    $citeMap = extractBibliographyMap($chapters, $book);
    list($bodyHtml, $srcNotes) = autoNumberSourceCitations($bodyHtml, $isHtml, $citeMap);
    $bookNotes = mergeSourceNotes($bookNotes, $srcNotes);
    $bodyHtml = wrapBodyCiteRefs($bodyHtml, $citeMap);

    if ($fullAccess && $chapIdx === 0 && $plain0 !== '' && isset($books[$id])) {
        $freshCol = extractColophonFromText($plain0, $books[$id]['colophon'] ?? [], $books[$id]);
        if ($freshCol !== ($books[$id]['colophon'] ?? [])) {
            $books[$id]['colophon'] = $freshCol;
            $book['colophon'] = $freshCol;
            saveBooks($books);
        }
    }

    if ($fullAccess) {
        storeInit();
        $chapterTitles = [];
        foreach ($chapters as $ch) {
            $chapterTitles[] = $ch['title'] ?? '';
        }
        $metaToSave = [
            'ver' => $renderCacheVer,
            'src_mtime' => $srcMtime,
            'src_size' => $srcSize,
            'refs_hash' => $refsHash,
            'chapter_titles' => $chapterTitles,
            'current_title' => $currentChapter['title'] ?? '',
            'toc' => $toc,
            'appendixToc' => $appendixToc,
            'readMinutes' => $readMinutes,
            'isHtml' => $isHtml,
            'bookNotes' => $bookNotes,
            'citeMap' => $citeMap,
        ];
        $tmpBody = $cacheBodyFile . '.tmp';
        if (file_put_contents($tmpBody, $bodyHtml, LOCK_EX) !== false) {
            @rename($tmpBody, $cacheBodyFile);
        }
        $tmpMeta = $cacheMetaFile . '.tmp';
        if (file_put_contents($tmpMeta, json_encode($metaToSave, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX) !== false) {
            @rename($tmpMeta, $cacheMetaFile);
        }
    }
}

// ক্যাটাগরি অনুযায়ী অটো-থিম (উইকিপিডিয়া টেমপ্লেটের সূক্ষ্ম রঙ)
$catAccents = [
    'স্বরবিজ্ঞান' => '#0369a1',
    'লালন' => '#15803d',
    'বলন' => '#be123c',
    'পৌরাণিক চরিত্র ও চার্ট' => '#b45309',
    'সংখ্যাতত্ত্ব' => '#6d28d9',
    'ধর্মীয় গ্রন্থ' => '#0f766e',
    'মহাকাব্য' => '#4338ca',
];
$accent = $catAccents[$book['category']] ?? '#3366cc';

// লেখার ভেতরের মার্কডাউন-ধাঁচের শিরোনাম থেকে উপ-অধ্যায়ের তালিকা
function extractHeadings($content) {
    $heads = [];
    foreach (preg_split('/\r\n|\r|\n/', (string)$content) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (preg_match('/^#{1,6}\s+(.+)$/', $line, $m)) { $heads[] = trim($m[1]); continue; }
        if (preg_match('/^\*\*(.+)\*\*$/u', $line, $m)) { $heads[] = trim($m[1]); continue; }
    }
    return $heads;
}

// HTML কনটেন্ট থেকে প্যারাগ্রাফ/লাইনব্রেক অক্ষুণ্ণ রেখে প্লেইন টেক্সট তৈরি
function htmlToPlainText($html) {
    $s = (string)$html;
    $s = preg_replace('/<br\s*\/?>/iu', "\n", $s);
    $s = preg_replace('/<\/(?:p|div|h[1-6]|li|tr|blockquote)\b[^>]*>/iu', "\n", $s);
    $s = strip_tags($s);
    $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $lines = explode("\n", $s);
    $out = [];
    foreach ($lines as $line) {
        $t = trim($line);
        if ($t !== '') $out[] = $t;
    }
    return implode("\n", $out);
}

// প্লেইন টেক্সট থেকে #-যুক্ত সূচিপত্র ব্লক আলাদা করা
function extractTocBlock($plain) {
    $lines = preg_split('/\r\n|\r|\n/', (string)$plain);
    list($start, $last) = findTocLineRange($lines);
    if ($start === -1 || $last < $start) return '';
    return implode("\n", array_slice($lines, $start, $last - $start + 1));
}

// প্লেইন টেক্সটে সূচিপত্র ব্লক পুনরায় সংযুক্ত করা
function injectTocBlockIntoPlain($plain, $tocBlock) {
    if ($tocBlock === '') return $plain;
    $lines = preg_split('/\r\n|\r|\n/', (string)$plain);
    $insertAt = -1;
    foreach ($lines as $i => $l) {
        if (preg_match('/সূচ[িী]পত্র/u', $l)) {
            $insertAt = $i;
            break;
        }
    }
    if ($insertAt >= 0) {
        array_splice($lines, $insertAt + 1, 0, explode("\n", $tocBlock));
        return implode("\n", $lines);
    }
    return $tocBlock . "\n" . $plain;
}

// বইয়ের ভেতরের "সূচিপত্র" অংশ থেকে অধ্যায় ও উপশিরোনাম বের করা
function parseBookToc($content) {
    $lines = preg_split('/\r\n|\r|\n/', (string)$content);
    $n = count($lines);
    list($start, $last) = findTocLineRange($lines);

    // #-যুক্ত সূচিপত্র থাকলে তা পার্স করা
    if ($start !== -1 && $last >= $start) {
        $chapters = [];
        $curIdx = -1;
        $justStartedChapter = false;
        for ($i = $start; $i <= $last; $i++) {
            $t = trim($lines[$i]);
            if ($t === '') continue;
            if (preg_match('/সূচ[িী]পত্র/u', $t) || mb_strpos($t, 'Contents') !== false) continue;
            $hasHash = strpos($t, '#') !== false;
            $isChapter = false;
            if (!$hasHash && mb_strlen($t) <= 45 && (
                preg_match('/^\S+\s*অধ্যা(?:\x{09DF}|\x{09AF}\x{09BC})(?:\s*[:ঃ\-–].*)?$/u', $t)
                || preg_match('/^অধ্যা(?:\x{09DF}|\x{09AF}\x{09BC})\s*[-–ঃ:\s]*[০-৯0-9]+/u', $t)
                || preg_match('/^Chapter\s+[0-9IVXLC]+/i', $t)
            )) {
                $isChapter = true;
            } elseif (!$hasHash && !$justStartedChapter && mb_strpos($t, '(') === false && mb_strlen($t) <= 30) {
                $j = $i + 1;
                while ($j <= $last && trim($lines[$j]) === '') $j++;
                if ($j <= $last && strpos($lines[$j], '#') !== false) $isChapter = true;
            }
            if ($isChapter) {
                $chapters[] = ['title' => $t, 'subs' => []];
                $curIdx = count($chapters) - 1;
                $justStartedChapter = true;
                continue;
            }
            if ($curIdx >= 0) {
                $sub = trim(preg_replace('/\s*#\s*\S+\s*$/u', '', $t));
                if ($sub !== '') {
                    $chapters[$curIdx]['subs'][] = $sub;
                    if ($hasHash) $justStartedChapter = false;
                }
            }
        }
        if (!empty($chapters)) return $chapters;
    }

    // ফলব্যাক: #-চিহ্ন না থাকলেও "সূচিপত্র" / "সূচীপত্র" ব্লকের অধ্যায় ও উপশিরোনাম ধরা
    $suchiIdx = -1;
    $scanLimit = min($n, 500);
    for ($i = 0; $i < $scanLimit; $i++) {
        if (preg_match('/সূচ[িী]পত্র/u', trim($lines[$i]))) {
            $suchiIdx = $i;
            break;
        }
    }
    if ($suchiIdx === -1) return [];

    $chapters = [];
    $curIdx = -1;
    $endScan = min($n, $suchiIdx + 160);
    for ($i = $suchiIdx + 1; $i < $endScan; $i++) {
        $t = trim($lines[$i]);
        if ($t === '') continue;
        if (preg_match('/^\(?\s*Contents\s*\)?$/i', $t)) continue;
        // বড় গদ্য অনুচ্ছেদ এলে সূচিপত্র শেষ বলে ধরা
        if (!empty($chapters) && mb_strlen($t) > 120 && mb_strpos($t, '।') !== false) break;

        $isChapter = preg_match('/^\S+\s*অধ্যা(?:\x{09DF}|\x{09AF}\x{09BC})(?:\s*[:ঃ\-–].*)?$/u', $t)
            || preg_match('/^অধ্যা(?:\x{09DF}|\x{09AF}\x{09BC})\s*[-–ঃ:\s]*[০-৯0-9]+/u', $t)
            || preg_match('/^Chapter\s+[0-9IVXLC]+/i', $t);
        if ($isChapter && mb_strlen($t) <= 50) {
            $chapters[] = ['title' => $t, 'subs' => []];
            $curIdx = count($chapters) - 1;
            continue;
        }
        if ($curIdx >= 0 && mb_strlen($t) <= 100) {
            $sub = trim(preg_replace('/[\s.\-–·…]+[০-৯0-9]+\s*$/u', '', $t));
            if ($sub !== '') $chapters[$curIdx]['subs'][] = $sub;
        }
    }
    return $chapters;
}

// বইয়ের নিজস্ব সূচিপত্রে থাকা "তথ্যসূত্র (References)" অংশ আলাদা করা — অংশটি অধ্যায়ের উপশিরোনাম থেকে সরিয়ে তার তালিকা ফেরত দেয়
function splitTocReferences(&$toc) {
    $headRe = '/^(?:তথ্যসূত্র|সূত্রতথ্য|References?|পরিশিষ্ট|Appendix)\s*(?:\((?:References?|Appendix|তথ্যসূত্র|পরিশিষ্ট)[^)]*\))?\s*[:ঃ]?$/iu';
    $enRe = '/^\(\s*(?:References?|Appendix)[^)]*\)$/iu';
    $ci = count($toc) - 1;
    if ($ci < 0) return [];
    $subs = $toc[$ci]['subs'] ?? [];
    foreach ($subs as $si => $sub) {
        $t = trim(preg_replace('/\s+/u', ' ', (string)$sub));
        if (!preg_match($headRe, $t)) continue;
        $items = [];
        foreach (array_slice($subs, $si + 1) as $it) {
            $it = trim(preg_replace('/\s+/u', ' ', (string)$it));
            if ($it === '' || preg_match($enRe, $it)) continue;
            $it = preg_replace('/^[০-৯0-9]+\s*[\.\)]\s*/u', '', $it);
            if ($it !== '') $items[] = $it;
        }
        if (empty($items)) return [];
        $toc[$ci]['subs'] = array_slice($subs, 0, $si);
        return $items;
    }
    return [];
}

// সূচিপত্রের শেষে একটি মার্কার বসানো (ক্লায়েন্ট-সাইড স্ক্রলের সূচনাবিন্দু)
function injectBodyStartMarker($content) {
    $nl = (strpos($content, "\r\n") !== false) ? "\r\n" : "\n";
    $lines = preg_split('/\r\n|\r|\n/', (string)$content);
    $last = -1;
    for ($i = 0; $i < count($lines); $i++) {
        if (strpos($lines[$i], '#') !== false) $last = $i;
    }
    if ($last === -1) return $content;
    $pos = mb_strlen(implode($nl, array_slice($lines, 0, $last + 1)));
    return mb_substr($content, 0, $pos) . '<a id="toc-body-start"></a>' . mb_substr($content, $pos);
}

// HTML লেখার ক্ষেত্রে সূচিপত্রের শেষে মার্কার বসানো
function injectBodyStartMarkerHtml($html, $plain) {
    $lines = preg_split('/\r\n|\r|\n/', (string)$plain);
    $last = -1;
    for ($i = 0; $i < count($lines); $i++) {
        if (strpos($lines[$i], '#') !== false) $last = $i;
    }
    if ($last === -1) return $html;
    $t = trim(preg_replace('/\s*#\s*\S+\s*$/u', '', trim($lines[$last])));
    if ($t === '') return $html;
    $needle = htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
    $pos = mb_strpos($html, $needle);
    if ($pos === false) return $html;
    $endP = mb_strpos($html, '</p>', $pos);
    if ($endP === false) return $html;
    $at = $endP + mb_strlen('</p>');
    return mb_substr($html, 0, $at) . '<a id="toc-body-start"></a>' . mb_substr($html, $at);
}

// বইয়ের ভেতরের সূচিপত্র ব্লক (সহ # পেজ নম্বর) সরিয়ে দেওয়া
function stripTocFromHtml($html, $plain) {
    $lines = preg_split('/\r\n|\r|\n/', (string)$plain);
    $last = -1;
    for ($i = 0; $i < count($lines); $i++) {
        if (strpos($lines[$i], '#') !== false) $last = $i;
    }
    if ($last === -1) return injectBodyStartMarkerHtml($html, $plain);
    $lastText = trim(preg_replace('/\s*#\s*\S+\s*$/u', '', trim($lines[$last])));
    $cpos = mb_strpos($html, 'Contents');
    $pStart = ($cpos !== false) ? mb_strrpos(mb_substr($html, 0, $cpos), '<p') : false;
    $removeEnd = false;
    if ($lastText !== '') {
        $needle = htmlspecialchars($lastText, ENT_QUOTES, 'UTF-8');
        $tpos = mb_strpos($html, $needle);
        if ($tpos !== false) {
            $e = mb_strpos($html, '</p>', $tpos);
            if ($e !== false) $removeEnd = $e + mb_strlen('</p>');
        }
    }
    if ($pStart === false || $removeEnd === false || $removeEnd <= $pStart) {
        return injectBodyStartMarkerHtml($html, $plain);
    }
    return mb_substr($html, 0, $pStart) . '<a id="toc-body-start"></a>' . mb_substr($html, $removeEnd);
}

// বাংলা ইউনিকোড স্বাভাবিকীকরণ (য়/য়, ড়/ড়, ঢ়/ঢ়)
function normBnToc($s) {
    $s = (string)$s;
    if (class_exists('Normalizer')) {
        $n = Normalizer::normalize($s, Normalizer::FORM_C);
        if ($n !== false) $s = $n;
    }
    return str_replace(
        ["\xE0\xA6\xAF\xE0\xA6\xBC", "\xE0\xA6\xA1\xE0\xA6\xBC", "\xE0\xA6\xA2\xE0\xA6\xBC"],
        ["\xE0\xA7\x9F", "\xE0\xA7\x9C", "\xE0\xA7\x9D"],
        $s
    );
}

// তুলনার জন্য শিরোনাম থেকে যতিচিহ্ন ও ফাঁকা স্থান বাদ দেওয়া
function tocNormCmp($s) {
    $s = tocKey($s);
    $s = preg_replace('/\s+[০-৯0-9]+$/u', '', $s);
    $s = preg_replace('/[\s\.\,\:\;\-\–\—\'\"‘’“”\(\)\[\]\/ঃ।?!]+/u', '', $s);
    return $s;
}

// সূচির একটি শিরোনামের জন্য মূল লেখার অনুচ্ছেদ খোঁজা (৪ ধাপে)
function findTocPara(&$paras, $key, $startIdx, $endIdx) {
    $kn = tocNormCmp($key);
    if (mb_strlen($kn) < 2) return -1;
    // ধাপ ১: পূর্ণ মিল
    for ($pi = $startIdx; $pi < $endIdx; $pi++) {
        if ($paras[$pi]['len'] <= 120 && $paras[$pi]['cmp'] === $kn) return $pi;
    }
    // ধাপ ২: অনুচ্ছেদটি কী দিয়ে শুরু হয়েছে
    if (mb_strlen($kn) >= 4) {
        for ($pi = $startIdx; $pi < $endIdx; $pi++) {
            if ($paras[$pi]['len'] <= 120 && mb_strpos($paras[$pi]['cmp'], $kn) === 0) return $pi;
        }
    }
    // ধাপ ৩: কী-টি অনুচ্ছেদ দিয়ে শুরু হয়েছে
    for ($pi = $startIdx; $pi < $endIdx; $pi++) {
        $pn = $paras[$pi]['cmp'];
        if ($paras[$pi]['len'] <= 100 && mb_strlen($pn) >= 5 && mb_strpos($kn, $pn) === 0) return $pi;
    }
    // ধাপ ৪: মূল শব্দগুলো (দার্শনিকদের vs দার্শনিকগণের ইত্যাদি)
    $words = preg_split('/\s+/u', tocKey($key), -1, PREG_SPLIT_NO_EMPTY);
    $sigWords = [];
    foreach ($words as $w) {
        if (mb_strlen($w) >= 3) $sigWords[] = mb_substr($w, 0, 4);
    }
    if (!empty($sigWords)) {
        for ($pi = $startIdx; $pi < $endIdx; $pi++) {
            if ($paras[$pi]['len'] > 100) continue;
            $rawNorm = $paras[$pi]['rawNorm'];
            $allOk = true;
            foreach ($sigWords as $sw) {
                if (mb_strpos($rawNorm, $sw) === false) { $allOk = false; break; }
            }
            if ($allOk) return $pi;
        }
    }
    return -1;
}

// প্রদত্ত অনুচ্ছেদ-সূচকগুলোর মধ্যে শেষ দিক থেকে সূচির শিরোনাম খোঁজা (পরিশিষ্ট বইয়ের শেষে থাকে বলে)
function findTocParaLast(&$paras, $key, $idxList, $loose = false) {
    $kn = tocNormCmp($key);
    if (mb_strlen($kn) < 2 || empty($idxList)) return -1;
    $rev = array_reverse($idxList);
    foreach ($rev as $pi) {
        if ($paras[$pi]['len'] <= 120 && $paras[$pi]['cmp'] === $kn) return $pi;
    }
    if (mb_strlen($kn) >= 4) {
        foreach ($rev as $pi) {
            if ($paras[$pi]['len'] <= 120 && mb_strpos($paras[$pi]['cmp'], $kn) === 0) return $pi;
        }
    }
    foreach ($rev as $pi) {
        $pn = $paras[$pi]['cmp'];
        if ($paras[$pi]['len'] <= 100 && mb_strlen($pn) >= 5 && mb_strpos($kn, $pn) === 0) return $pi;
    }
    $sigWords = [];
    foreach (preg_split('/\s+/u', tocKey($key), -1, PREG_SPLIT_NO_EMPTY) as $w) {
        if (mb_strlen($w) >= 3) $sigWords[] = mb_substr($w, 0, 4);
    }
    if (empty($sigWords)) return -1;
    foreach ($rev as $pi) {
        if ($paras[$pi]['len'] > 100) continue;
        $allOk = true;
        foreach ($sigWords as $sw) {
            if (mb_strpos($paras[$pi]['rawNorm'], $sw) === false) { $allOk = false; break; }
        }
        if ($allOk) return $pi;
    }
    // শিথিল মিল: সূচি ও মূল লেখায় শব্দ সামান্য ভিন্ন হলে (যেমন প্রতিবর্ণীকরণ বনাম লিপ্যন্তর)
    if ($loose && count($sigWords) >= 3) {
        foreach ($rev as $pi) {
            if ($paras[$pi]['len'] > 150) continue;
            $hit = 0;
            foreach ($sigWords as $sw) {
                if (mb_strpos($paras[$pi]['rawNorm'], $sw) !== false) $hit++;
            }
            if ($hit / count($sigWords) >= 0.75) return $pi;
        }
    }
    return -1;
}

// অধ্যায়ের শুরুতে নান্দনিক হেডিং ব্যানার ও উপশিরোনামে আইডি/ক্লাস বসানো
function decorateChapterHeadings($html, $toc, $appendixToc = []) {
    $html = (string)$html;
    if ($html === '' || empty($toc)) return $html;

    // বইয়ের শুরুর বাণী/প্রচ্ছদ বাদ দিয়ে 'সূচিপত্র' / 'সূচীপত্র'-এর পর থেকে খোঁজা
    $scanFrom = 0;
    if (preg_match('/সূচ[িী]পত্র/u', $html, $tm, PREG_OFFSET_CAPTURE)) {
        $tocPos = $tm[0][1];
        $endTocP = stripos($html, '</p>', $tocPos);
        if ($endTocP !== false) $scanFrom = $endTocP + 4;
    }

    if (!preg_match_all('/<p\b[^>]*>.*?<\/p>/su', $html, $m, PREG_OFFSET_CAPTURE, $scanFrom)) {
        return $html;
    }

    $paras = [];
    foreach ($m[0] as $item) {
        $pHtml = $item[0];
        $pOff = $item[1];
        $txt = html_entity_decode(strip_tags($pHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $txt = trim(preg_replace('/\s+/u', ' ', $txt));
        if ($txt === '') continue;
        $paras[] = [
            'off' => $pOff,
            'tagEnd' => strpos($pHtml, '>') + 1,
            'raw' => $txt,
            'rawNorm' => normBnToc($txt),
            'len' => mb_strlen($txt),
            'cmp' => tocNormCmp($txt),
            'center' => (bool)preg_match('/text-align\s*:\s*center/i', substr($pHtml, 0, strpos($pHtml, '>') + 1)),
        ];
    }
    $nParas = count($paras);
    if ($nParas === 0) return $html;

    // ধাপ ১: সব অধ্যায়ের সূচনা-অনুচ্ছেদ ক্রমানুসারে নির্ণয়
    $chapPos = [];
    $cur = 0;
    foreach ($toc as $ci => $ch) {
        $subs = $ch['subs'] ?? [];
        $p = -1;
        if (!empty($subs)) {
            $p = findTocPara($paras, $subs[0], $cur, $nParas);
        }
        if ($p < 0) {
            $p = findTocPara($paras, $ch['title'], $cur, $nParas);
        }
        if ($p < 0 && count($subs) > 1) {
            for ($si = 1; $si < min(count($subs), 6); $si++) {
                $p = findTocPara($paras, $subs[$si], $cur, $nParas);
                if ($p >= 0) break;
            }
        }
        $chapPos[$ci] = $p;
        if ($p >= 0) $cur = $p + 1;
    }

    // ইনসার্ট ও অ্যাট্রিবিউট পরিবর্তনের তালিকা (offset অনুযায়ী উল্টো ক্রমে প্রয়োগের জন্য)
    $edits = []; // ['off' => byteOffset, 'text' => string]
    $markedParas = [];

    foreach ($toc as $ci => $ch) {
        $cStart = $chapPos[$ci] ?? -1;
        if ($cStart < 0) continue;
        $cEnd = $nParas;
        for ($nx = $ci + 1; $nx < count($toc); $nx++) {
            if (($chapPos[$nx] ?? -1) >= 0) { $cEnd = $chapPos[$nx]; break; }
        }

        // অধ্যায়ের ব্যানার বসানো
        $banner = '<h2 class="mw-chapter-title" id="toc-chap-' . $ci . '">' . htmlspecialchars($ch['title'], ENT_QUOTES, 'UTF-8') . '</h2>';
        $edits[] = ['off' => $paras[$cStart]['off'], 'text' => $banner];

        // অধ্যায়ের উপশিরোনামগুলো চিহ্নিত করা
        $subCur = $cStart;
        foreach (($ch['subs'] ?? []) as $si => $subTitle) {
            $sp = findTocPara($paras, $subTitle, $subCur, $cEnd);
            if ($sp < 0 && $subCur > $cStart) {
                $sp = findTocPara($paras, $subTitle, $cStart, $cEnd);
            }
            if ($sp >= 0) {
                if ($sp >= $subCur) $subCur = $sp + 1;
                if (!isset($markedParas[$sp])) {
                    $markedParas[$sp] = true;
                    $insertAt = $paras[$sp]['off'] + $paras[$sp]['tagEnd'] - 1;
                    $edits[] = ['off' => $insertAt, 'text' => ' id="toc-sub-' . $ci . '-' . $si . '" class="mw-sub-title"'];
                }
            }
        }
    }

    // সূচিপত্রের বাইরে থাকা মাঝারি/কেন্দ্রিক মেইন উপশিরোনাম (যেমন বাংলা + (ইংরেজি)) চিহ্নিত করা
    for ($pi = 0; $pi < $nParas - 1; $pi++) {
        if (isset($markedParas[$pi])) continue;
        if ($paras[$pi]['len'] > 120) continue;
        $pStart = $paras[$pi]['off'];
        $pTag = substr($html, $pStart, $paras[$pi]['tagEnd']);
        if (stripos($pTag, 'text-align:center') === false && stripos($pTag, 'text-align: center') === false) continue;
        $nextRaw = $paras[$pi + 1]['raw'];
        if (preg_match('/^\([^)]*[A-Za-z]{2,}[^)]*\)$/u', $nextRaw)) {
            $markedParas[$pi] = true;
            $insertAt = $pStart + $paras[$pi]['tagEnd'] - 1;
            $edits[] = ['off' => $insertAt, 'text' => ' class="mw-sub-title"'];
        }
    }

    // পরিশিষ্ট শিরোনামসমূহ চিহ্নিত করা — বইয়ের শেষ থেকে উল্টো ক্রমে খোঁজা, যাতে অধ্যায়ের ভুল অবস্থান বা
    // লেখার মাঝের একই নামের অনুচ্ছেদ পরিশিষ্টের লিংক নষ্ট না করে; কেন্দ্রিক (শিরোনাম-সদৃশ) অনুচ্ছেদ অগ্রাধিকার পায়
    if (!empty($appendixToc)) {
        $appEnd = $nParas;
        $appTitles = array_values($appendixToc);
        for ($ai = count($appTitles) - 1; $ai >= 0; $ai--) {
            $centerIdx = [];
            $allIdx = [];
            for ($pi = 0; $pi < $appEnd; $pi++) {
                $allIdx[] = $pi;
                if ($paras[$pi]['center']) $centerIdx[] = $pi;
            }
            $ap = findTocParaLast($paras, $appTitles[$ai], $centerIdx, true);
            if ($ap < 0) $ap = findTocParaLast($paras, $appTitles[$ai], $allIdx);
            if ($ap < 0) continue;
            $appEnd = $ap;
            if (!isset($markedParas[$ap])) {
                $markedParas[$ap] = true;
                $insertAt = $paras[$ap]['off'] + $paras[$ap]['tagEnd'] - 1;
                $edits[] = ['off' => $insertAt, 'text' => ' id="toc-app-' . $ai . '" class="mw-sub-title"'];
            } else {
                $edits[] = ['off' => $paras[$ap]['off'] + $paras[$ap]['tagEnd'], 'text' => '<span id="toc-app-' . $ai . '"></span>'];
            }
        }
    }

    // শেষ থেকে শুরুতে পরিবর্তন প্রয়োগ
    usort($edits, function ($a, $b) { return $b['off'] <=> $a['off']; });
    foreach ($edits as $ed) {
        $html = substr($html, 0, $ed['off']) . $ed['text'] . substr($html, $ed['off']);
    }

    // উপশিরোনামের ভেতরের শুরুর অতিরিক্ত <br> সরানো
    $html = preg_replace_callback('/(<p\b[^>]*class="[^"]*\bmw-sub-title\b[^"]*"[^>]*>)(.*?)(<\/p>)/su', function ($mm) {
        $inner = preg_replace('/^(?:\s*<span\b[^>]*>\s*<br\s*\/?>\s*<\/span>|\s*<br\s*\/?>)+/iu', '', $mm[2]);
        return $mm[1] . $inner . $mm[3];
    }, $html);

    // উপশিরোনামের পরপর থাকা ইংরেজি প্যারাগ্রাফকে আলাদা প্যারা না রেখে <br> দিয়ে একই উপশিরোনামে একত্র করা
    $html = preg_replace_callback('/(<p\b[^>]*class="[^"]*\bmw-sub-title\b[^"]*"[^>]*>)(.*?)<\/p>\s*<p\b([^>]*)>(.*?)<\/p>/su', function ($mm) {
        $p1Open = $mm[1];
        $p1Inner = $mm[2];
        $p2Attrs = $mm[3];
        $p2Inner = $mm[4];
        $p2Text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($p2Inner), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $isEnParen = (bool)preg_match('/^\([^)]*[A-Za-z]{2,}[^)]*\)$/u', $p2Text);
        $isSecondSubEn = (strpos($p2Attrs, 'mw-sub-title') !== false) && (bool)preg_match('/^[A-Za-z(]/u', $p2Text) && !preg_match('/[\x{0980}-\x{09FF}]{2,}/u', preg_replace('/\([^)]*\)/u', '', $p2Text));
        if (!$isEnParen && !$isSecondSubEn) {
            return $mm[0];
        }
        $extraAnchor = '';
        if (preg_match('/\bid="([^"]+)"/u', $p2Attrs, $idm)) {
            $extraAnchor = '<span id="' . htmlspecialchars($idm[1], ENT_QUOTES, 'UTF-8') . '"></span>';
        }
        return $p1Open . $p1Inner . $extraAnchor . '<br><span class="mw-sub-en">' . $p2Inner . '</span></p>';
    }, $html);

    return $html;
}

// সূচিপত্রের শিরোনাম থেকে লেখার ভেতরে খোঁজার উপযোগী কী
function tocKey($t) {
    $t = normBnToc($t);
    // বহুস্তর ক্রমিক নম্বর, যেমন "(২.১.০) " বা "২.২.৩.০. "
    $t = preg_replace('/^\s*\(?[০-৯0-9]+(?:\.[০-৯0-9]+)+\.?\)?\s*/u', '', $t);
    $t = preg_replace('/^\s*[০-৯0-9]+(?:\/[০-৯0-9]+)?\s*[\.\)]\s*/u', '', $t);
    $t = preg_replace('/^\s*[০-৯0-9]+\s+(?=[^\s০-৯0-9])/u', '', $t);
    $t = str_replace("\t", ' ', $t);
    $t = preg_replace('/\s+/u', ' ', $t);
    $p = mb_strpos($t, ' (');
    if ($p !== false && $p >= 3) $t = mb_substr($t, 0, $p);
    $p2 = mb_strpos($t, '/');
    if ($p2 !== false && $p2 >= 3) $t = mb_substr($t, 0, $p2);
    return trim($t);
}

$references = $book['references'] ?? [];

// ইংরেজি সংখ্যাকে বাংলা সংখ্যায় রূপান্তর
function toBengaliNum($num) {
    return str_replace(['0','1','2','3','4','5','6','7','8','9'], ['০','১','২','৩','৪','৫','৬','৭','৮','৯'], (string)$num);
}

// টীকা, নোট, ব্যাখ্যা ও তথ্যসূত্র/সূত্রতথ্য শিরোনাম শনাক্তকরণ
function classifyBookNoteHeading($line) {
    $line = trim((string)$line);
    if ($line === '') return null;
    if (preg_match('/^টীকা(?:\s*[-\s]?(?:\([০-৯0-9]+\)|[০-৯0-9]+))?\s*(\(Annotation[^)]*\)|[:\-–].*)?$/u', $line, $m)) {
        if (!empty($m[1]) || preg_match('/^টীকা(?:\s*[-\s]?(?:\([০-৯0-9]+\)|[০-৯0-9]+))?$/u', $line)) {
            return ['type' => 'টীকা', 'en' => 'Annotation'];
        }
    }
    if (preg_match('/^নোট(?:\s*[-\s]?(?:\([০-৯0-9]+\)|[০-৯0-9]+))?\s*(\(Note[^)]*\)|[:\-–].*)?$/u', $line, $m)) {
        if (!empty($m[1]) || preg_match('/^নোট(?:\s*[-\s]?(?:\([০-৯0-9]+\)|[০-৯0-9]+))?$/u', $line)) {
            return ['type' => 'নোট', 'en' => 'Note'];
        }
    }
    if (preg_match('/^ব্যাখ্যা(?:\s*[-\s]?(?:\([০-৯0-9]+\)|[০-৯0-9]+))?\s*(\(Explanation[^)]*\)|[:\-–].*)?$/u', $line, $m)) {
        if (!empty($m[1]) || preg_match('/^ব্যাখ্যা(?:\s*[-\s]?(?:\([০-৯0-9]+\)|[০-৯0-9]+))?$/u', $line)) {
            return ['type' => 'ব্যাখ্যা', 'en' => 'Explanation'];
        }
    }
    if (preg_match('/^(?:তথ্যসূত্র|সূত্রতথ্য)(?:\s*[-\s]?(?:\([০-৯0-9]+\)|[০-৯0-9]+))?\s*(\(References?[^)]*\)|[:\-–].*)?$/u', $line)) {
        return ['type' => 'সূত্রতথ্য', 'en' => 'References'];
    }
    return null;
}

// লাইনের ভেতর থাকা বন্ধনীযুক্ত (তথ্যসূত্র ...) / (সূত্রতথ্য ...) উদ্ধৃতি বের করা
function extractInlineSutraCitations($text) {
    $results = [];
    $text = (string)$text;
    if (!preg_match_all('/\(\s*(?:তথ্যসূত্র|সূত্রতথ্য)(?:\s*[-\s]?(?:\([০-৯0-9]+\)|[০-৯0-9]+))?\s*[ঃ:\-–]?\s*/u', $text, $matches, PREG_OFFSET_CAPTURE)) {
        return $results;
    }
    $len = strlen($text);
    foreach ($matches[0] as $m) {
        $startByte = $m[1];
        $prefixLen = strlen($m[0]);
        $depth = 1;
        $pos = $startByte + $prefixLen;
        while ($pos < $len && $depth > 0) {
            $ch = $text[$pos];
            if ($ch === '(') $depth++;
            elseif ($ch === ')') $depth--;
            $pos++;
        }
        $endByte = $pos;
        $inner = substr($text, $startByte + $prefixLen, $endByte - ($startByte + $prefixLen));
        if ($depth === 0 && substr($inner, -1) === ')') {
            $inner = substr($inner, 0, -1);
        }
        $inner = trim(preg_replace('/\s+/u', ' ', $inner));
        // বন্ধনীর ঠিক পরে থাকা গ্রন্থপঞ্জি নম্বর ([৩৯]) টীকার সাথে রাখা, যাতে হোভারে বিস্তারিত দেখানো যায়
        if ($inner !== '' && preg_match('/^\s*[।\.,;]?\s*(\[\s*[০-৯0-9]{1,4}\s*\])/u', mb_strcut($text, $endByte, 64, 'UTF-8'), $tm)) {
            $inner .= ' ' . preg_replace('/\s+/u', '', $tm[1]);
        }
        if ($inner !== '') {
            $results[] = $inner;
        }
    }
    return $results;
}

// মূল লেখায় টীকা, নোট, ব্যাখ্যা ও সূত্রতথ্য শিরোনামে ক্রমিক নম্বর বসানো
function numberBookNotesInContent($content, $isHtml) {
    $counters = ['টীকা' => 0, 'নোট' => 0, 'ব্যাখ্যা' => 0, 'সূত্রতথ্য' => 0];
    $noteIdx = 0;
    if ($isHtml) {
        return preg_replace_callback('/<p\b[^>]*>.*?<\/p>/su', function ($match) use (&$counters, &$noteIdx) {
            $pHtml = $match[0];
            $plain = trim(html_entity_decode(strip_tags($pHtml), ENT_QUOTES, 'UTF-8'));
            $plain = preg_replace('/\s+/u', ' ', $plain);
            $info = classifyBookNoteHeading($plain);
            if ($info === null) {
                if (preg_match('/\(\s*(?:তথ্যসূত্র|সূত্রতথ্য)/u', $plain)) {
                    $cites = extractInlineSutraCitations($plain);
                    if (!empty($cites)) {
                        // আগে থেকে থাকা mw-inline-note-label স্প্যান খুলে নেওয়া যাতে বারবার সেভ করলে নেস্টিং না হয়
                        $pClean = preg_replace('/<span\b[^>]*class="[^"]*\bmw-inline-note-label\b[^"]*"[^>]*>(.*?)<\/span>/su', '$1', $pHtml);
                        $tokens = preg_split('/(<[^>]+>)/u', $pClean, -1, PREG_SPLIT_DELIM_CAPTURE);
                        $citeIdx = 0;
                        $seenOpenParen = false;
                        foreach ($tokens as $ti => $tok) {
                            if ($tok === '' || $tok[0] === '<') continue;
                            if ($citeIdx >= count($cites)) break;
                            // পরের টেক্সট টোকেনে ইতিমধ্যে ঃ / : / ; / - / – আছে কি না দেখা
                            $nextStartsWithSep = false;
                            for ($ni = $ti + 1; $ni < count($tokens); $ni++) {
                                if ($tokens[$ni] === '' || $tokens[$ni][0] === '<') continue;
                                if (preg_match('/^\s*[ঃ:\-–;]/u', $tokens[$ni])) {
                                    $nextStartsWithSep = true;
                                }
                                break;
                            }
                            $tokens[$ti] = preg_replace_callback('/(\(\s*)?(?:তথ্যসূত্র|সূত্রতথ্য)(?:\s*[-\s]?(?:\([০-৯0-9]+\)|[০-৯0-9]+))?(\s*[ঃ:\-–]+)?/u', function ($mm) use (&$counters, &$noteIdx, &$citeIdx, $cites, &$seenOpenParen, $nextStartsWithSep) {
                                $hasParen = !empty($mm[1]);
                                if (!$hasParen && !$seenOpenParen) {
                                    return $mm[0];
                                }
                                if ($citeIdx >= count($cites)) return $mm[0];
                                $counters['সূত্রতথ্য']++;
                                $numBn = toBengaliNum($counters['সূত্রতথ্য']);
                                $anchorId = 'mw-note-' . $noteIdx;
                                $noteIdx++;
                                $citeIdx++;
                                $seenOpenParen = false;
                                $label = 'সূত্রতথ্য (' . $numBn . ')';
                                if (!empty($mm[2])) {
                                    // একাধিক কোলন থাকলে একটিতে নামানো
                                    $sep = preg_replace('/:{2,}/', ':', $mm[2]);
                                } else {
                                    $sep = $nextStartsWithSep ? '' : ':';
                                }
                                return ($mm[1] ?? '') . '<span id="' . $anchorId . '" class="mw-inline-note-label" style="font-weight:700;color:#0000CC;">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>' . $sep;
                            }, $tok);
                            if (preg_match('/\(\s*$/u', strip_tags($tok))) {
                                $seenOpenParen = true;
                            } elseif (trim($tok) !== '') {
                                $seenOpenParen = false;
                            }
                        }
                        return implode('', $tokens);
                    }
                }
                return $pHtml;
            }

            $type = $info['type'];
            $counters[$type]++;
            $numEn = $counters[$type];
            $numBn = toBengaliNum($numEn);
            $label = $type . ' (' . $numBn . ')';
            $anchorId = 'mw-note-' . $noteIdx;
            $noteIdx++;

            $enTag = '';
            if (preg_match('/\((Annotation|Note|Explanation|References?)[^)]*\)/iu', $plain, $em)) {
                $enBase = $em[1];
                $enText = ($type === 'টীকা' && preg_match('/\d/', $em[0]))
                    ? '(' . $enBase . ' ' . $numEn . ')'
                    : '(' . $enBase . ')';
                $enTag = ' <span style="color:#FF00FF;font-size:14pt;">' . htmlspecialchars($enText, ENT_QUOTES, 'UTF-8') . '</span>';
            }

            $openTag = '<p style="margin:0 0 .6em;">';
            if (preg_match('/^<p\b[^>]*>/u', $pHtml, $pm)) {
                $openTag = $pm[0];
            }
            $leadingBr = (stripos($pHtml, '<br') !== false) ? '<br>' : '';
            return $openTag . $leadingBr
                . '<span id="' . $anchorId . '" class="mw-inline-note-label" style="font-weight:700;color:#0000CC;font-size:14pt;">'
                . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
                . '</span>' . $enTag . '</p>';
        }, $content);
    }

    $lines = preg_split('/\r\n|\r|\n/', (string)$content);
    foreach ($lines as $i => $line) {
        $t = trim($line);
        $info = classifyBookNoteHeading($t);
        if ($info !== null) {
            $type = $info['type'];
            $counters[$type]++;
            $numBn = toBengaliNum($counters[$type]);
            $lines[$i] = $type . ' (' . $numBn . ')';
            $noteIdx++;
            continue;
        }
        if (preg_match('/\(\s*(?:তথ্যসূত্র|সূত্রতথ্য)/u', $t)) {
            $lines[$i] = preg_replace_callback('/(\(\s*)(?:তথ্যসূত্র|সূত্রতথ্য)(?:\s*[-\s]?(?:\([০-৯0-9]+\)|[০-৯0-9]+))?(\s*[ঃ:\-–])?/u', function ($mm) use (&$counters, &$noteIdx) {
                $counters['সূত্রতথ্য']++;
                $numBn = toBengaliNum($counters['সূত্রতথ্য']);
                $noteIdx++;
                $sep = !empty($mm[2]) ? $mm[2] : ':';
                return $mm[1] . 'সূত্রতথ্য (' . $numBn . ')' . $sep;
            }, $line);
        }
    }
    return implode("\n", $lines);
}

// মূল লেখার টেবিলগুলোকে স্ক্রলযোগ্য আধুনিক কার্ড র‍্যাপারে মোড়ানো (ব্যাকট্র্যাক-মুক্ত O(N) লুপ)
function decorateBookTables($html) {
    $html = (string)$html;
    if (stripos($html, '<table') === false) return $html;
    if (strpos($html, 'mw-table-wrap') !== false) return $html;

    $out = '';
    $pos = 0;
    $len = strlen($html);
    while ($pos < $len) {
        $tStart = stripos($html, '<table', $pos);
        if ($tStart === false) {
            $out .= substr($html, $pos);
            break;
        }
        $out .= substr($html, $pos, $tStart - $pos);
        $depth = 0;
        $scan = $tStart;
        $tEnd = false;
        while ($scan < $len) {
            $nextOpen = stripos($html, '<table', $scan);
            $nextClose = stripos($html, '</table>', $scan);
            if ($nextClose === false) break;
            if ($nextOpen !== false && $nextOpen < $nextClose) {
                $depth++;
                $scan = $nextOpen + 6;
            } else {
                $depth--;
                $scan = $nextClose + 8;
                if ($depth <= 0) {
                    $tEnd = $scan;
                    break;
                }
            }
        }
        if ($tEnd === false) {
            $out .= substr($html, $tStart);
            break;
        }
        $out .= '<div class="mw-table-wrap">' . substr($html, $tStart, $tEnd - $tStart) . '</div>';
        $pos = $tEnd;
    }
    return $out;
}

// ছবিগুলোকে নান্দনিক বর্ডার ও ক্যাপশনসহ উইকিপিডিয়া ধাঁচে ডানে ভাসমান করা (ব্যাকট্র্যাক-মুক্ত)
function decorateBookImages($html) {
    $html = (string)$html;
    if (stripos($html, '<img') === false) return $html;

    $out = '';
    $pos = 0;
    $len = strlen($html);
    while ($pos < $len) {
        $imgPos = stripos($html, '<img', $pos);
        if ($imgPos === false) {
            $out .= substr($html, $pos);
            break;
        }
        // এই <img>-এর ঠিক আগের <p খুঁজে বের করা
        $prefix = substr($html, $pos, $imgPos - $pos);
        $relPStart = strripos($prefix, '<p');
        if ($relPStart === false) {
            $out .= substr($html, $pos, ($imgPos + 4) - $pos);
            $pos = $imgPos + 4;
            continue;
        }
        $pStart = $pos + $relPStart;
        // নিশ্চিত করা যে <p ও <img>-এর মাঝে কোনো </p> বা <figure নেই
        $between = substr($html, $pStart, $imgPos - $pStart);
        if (stripos($between, '</p>') !== false || strpos($between, 'mw-wiki-thumb') !== false) {
            $out .= substr($html, $pos, ($imgPos + 4) - $pos);
            $pos = $imgPos + 4;
            continue;
        }
        $pEndTag = stripos($html, '</p>', $imgPos);
        if ($pEndTag === false) {
            $out .= substr($html, $pos);
            break;
        }
        $pEnd = $pEndTag + 4;
        $pImg = substr($html, $pStart, $pEnd - $pStart);

        // এই অনুচ্ছেদের আগে যা আছে তা আউটপুটে যোগ
        $out .= substr($html, $pos, $pStart - $pos);

        // লোগো (যেমন সমাচার লোগো বা খুব ছোট আইকন) আলাদাভাবে রাখুন
        if (preg_match('/samachar_logo\.png|width:\s*(?:[1-9]\d?|100)px/iu', $pImg) || !preg_match_all('/<img\b[^>]*>/iu', $pImg, $imgMatches)) {
            $out .= $pImg;
            $pos = $pEnd;
            continue;
        }

        $imgTags = $imgMatches[0];
        $isSignature = false;
        foreach ($imgTags as $tag) {
            if (preg_match('/\bsrc="([^"]+)"/i', $tag, $sm)) {
                $srcPath = __DIR__ . '/' . ltrim($sm[1], '/');
                if (is_file($srcPath)) {
                    $info = @getimagesize($srcPath);
                    if ($info && ($info[1] <= 95 || $info[0] <= 110)) {
                        $isSignature = true;
                    }
                }
            }
        }
        if (!$isSignature && preg_match('/text-align:\s*right/i', $pImg) && count($imgTags) === 1) {
            $isSignature = true;
        }

        // পরের <p> ক্যাপশন বা স্বাক্ষর কি না তা যাচাই করা
        $pNext = '';
        $nextEnd = $pEnd;
        $wsPos = $pEnd;
        while ($wsPos < $len && strpos(" \t\r\n", $html[$wsPos]) !== false) $wsPos++;
        if ($wsPos < $len && strncasecmp(substr($html, $wsPos, 2), '<p', 2) === 0 && ($wsPos + 2 >= $len || strpos(" >\t\r\n", $html[$wsPos + 2]) !== false)) {
            $nEndTag = stripos($html, '</p>', $wsPos);
            if ($nEndTag !== false) {
                $pNext = substr($html, $wsPos, ($nEndTag + 4) - $wsPos);
                $nextEnd = $nEndTag + 4;
            }
        }

        if (!$isSignature && $pNext !== '') {
            $nextTxtCheck = trim(html_entity_decode(strip_tags($pNext), ENT_QUOTES, 'UTF-8'));
            if (preg_match('/^\(?\s*প্রফেসর\s+ড\.\s*আনিসুজ্জামান/u', $nextTxtCheck)) {
                $isSignature = true;
            }
        }

        if ($isSignature) {
            $out .= $pImg;
            $pos = $pEnd;
            continue;
        }

        $captionHtml = '';
        $consumedNext = false;
        if ($pNext !== '' && stripos($pNext, '<img') === false) {
            $nextPlain = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($pNext), ENT_QUOTES, 'UTF-8')));
            $isCentered = (bool)preg_match('/text-align:\s*center/i', $pNext);
            $looksLikeCaption = ($nextPlain !== '' && mb_strlen($nextPlain) <= 130 && (
                $isCentered ||
                preg_match('/^(?:চিত্র|Figure|Fig\.?|মানচিত্র|X\s*এর\s*চিত্র)/iu', $nextPlain)
            ));
            if ($looksLikeCaption) {
                $innerCap = preg_replace('/^<p\b[^>]*>|<\/p>$/iu', '', trim($pNext));
                $captionHtml = '<figcaption class="mw-wiki-thumbcaption">' . $innerCap . '</figcaption>';
                $consumedNext = true;
            }
        }

        $cleanImgs = array_map(function ($tag) {
            $tag = preg_replace('/margin:\s*[^;"]+;?/i', '', $tag);
            $tag = preg_replace('/display:\s*block;?/i', '', $tag);
            return $tag;
        }, $imgTags);

        $multiClass = count($cleanImgs) > 1 ? ' mw-wiki-thumb-multi' : '';
        $out .= '<figure class="mw-wiki-thumb' . $multiClass . '">'
            . '<div class="mw-wiki-thumb-media">' . implode('', $cleanImgs) . '</div>'
            . $captionHtml
            . '</figure>';

        $pos = $consumedNext ? $nextEnd : $pEnd;
    }
    return $out;
}

// বইয়ের লেখা থেকে গুরুত্বপূর্ণ টীকা, নোট, ব্যাখ্যা ও সূত্রতথ্য সংগ্রহ
function extractBookNotes($plain, $book = []) {
    $notes = [];
    $counters = ['টীকা' => 0, 'নোট' => 0, 'ব্যাখ্যা' => 0, 'সূত্রতথ্য' => 0];
    if (!empty($book['notes']) && is_array($book['notes'])) {
        foreach ($book['notes'] as $n) {
            if (!is_array($n)) continue;
            $t = trim((string)($n['title'] ?? 'টীকা'));
            $b = trim((string)($n['body'] ?? ($n['text'] ?? '')));
            $type = trim((string)($n['type'] ?? 'নোট'));
            if (!isset($counters[$type])) $counters[$type] = 0;
            $counters[$type]++;
            $label = $type . ' (' . toBengaliNum($counters[$type]) . ')';
            if ($b !== '') $notes[] = ['type' => $type, 'label' => $label, 'title' => $t, 'body' => $b, 'needle' => $t, 'anchor' => ''];
        }
    }
    $lines = preg_split('/\r\n|\r|\n/', (string)$plain);
    $n = count($lines);
    $noteIdx = 0;
    for ($i = 0; $i < $n; $i++) {
        $line = trim($lines[$i]);
        if ($line === '') continue;
        $info = classifyBookNoteHeading($line);
        if ($info === null) {
            if (preg_match('/\(\s*(?:তথ্যসূত্র|সূত্রতথ্য)/u', $line)) {
                foreach (extractInlineSutraCitations($line) as $citeBody) {
                    $counters['সূত্রতথ্য']++;
                    $numBn = toBengaliNum($counters['সূত্রতথ্য']);
                    $label = 'সূত্রতথ্য (' . $numBn . ')';
                    $anchorId = 'mw-note-' . $noteIdx;
                    $noteIdx++;
                    $body = $citeBody;
                    if (mb_strlen($body) > 260) {
                        $body = mb_substr($body, 0, 257) . '…';
                    }
                    $notes[] = [
                        'type' => 'সূত্রতথ্য',
                        'label' => $label,
                        'title' => $label,
                        'body' => $body,
                        'needle' => mb_substr($body, 0, 45),
                        'anchor' => $anchorId,
                    ];
                }
            }
            continue;
        }
        $type = $info['type'];
        $counters[$type]++;
        $numBn = toBengaliNum($counters[$type]);
        $label = $type . ' (' . $numBn . ')';
        $anchorId = 'mw-note-' . $noteIdx;
        $noteIdx++;

        $body = '';
        for ($j = $i + 1; $j < $n; $j++) {
            $nxt = trim($lines[$j]);
            if ($nxt !== '') { $body = $nxt; break; }
        }
        if ($body === '') continue;
        if (mb_strlen($body) > 260) {
            $body = mb_substr($body, 0, 257) . '…';
        }
        $notes[] = [
            'type' => $type,
            'label' => $label,
            'title' => $label,
            'body' => $body,
            'needle' => mb_substr($body, 0, 45),
            'anchor' => $anchorId,
        ];
    }
    return $notes;
}

// বন্ধনীযুক্ত উৎস-উদ্ধৃতি (যেমন (সামবেদ- ৮), (কুরয়ান, ৫১ নং সূরা যারিয়াত, শ্লোক নং ২০-২১)) শনাক্ত করে উৎসের নাম ফেরত দেওয়া
function detectSourceCitation($inner) {
    $t = trim(preg_replace('/\s+/u', ' ', html_entity_decode((string)$inner, ENT_QUOTES, 'UTF-8')));
    if ($t === '' || mb_strlen($t) > 200 || !preg_match('/[০-৯0-9]/u', $t)) return null;
    if (preg_match('/^(?:তথ্যসূত্র|সূত্রতথ্য)/u', $t)) return null;
    $y = '(?:\x{09DF}|\x{09AF}\x{09BC})';
    $sources = [
        'ঋগ্বেদ' => 'ঋগ্বেদ(?:\s*সংহিতা)?|ঋবে[^\s,\-–:;\/]*',
        'সামবেদ' => 'সামবেদ',
        'যজুর্বেদ' => 'যজুর্বেদ',
        'অথর্ববেদ' => 'অথর্ববেদ',
        'বেদ' => 'বেদ',
        'কুরয়ান' => '(?:আল\s*-?\s*)?(?:কুর' . $y . 'ান|কুরআন|কোরআন|কোরান|কুরান)(?:\s*শরীফ)?',
        'পবিত্র লালন' => 'পবিত্র\s*লালন|লালন\s*সঙ্গীত|লালনগীতি',
        'বলন তত্ত্বাবলী' => 'বলন\s*তত্ত্বাবলী|বলনতত্ত্ব',
        'ইঞ্জিল' => 'ইঞ্জিল|ইঞ্জীল',
        'তোরাহ' => 'তোরাহ|তৌরাত|তাওরাত',
        'জাবুর' => 'জাবুর|যাবুর',
        'ত্রিপিটক' => 'ত্রিপিটক',
        'ধম্মপদ' => 'ধম্মপদ',
        'গীতা' => '(?:শ্রীমদ্)?(?:ভগবদ্)?গীতা',
        'বাইবেল' => 'বাইবেল',
        'মহাভারত' => 'মহাভারত',
        'রামায়ণ' => 'রামা' . $y . 'ণ',
        'হাদিস' => 'হাদিস|হাদীস|বুখার[ীি]|মুসলিম\s*শরীফ|তিরমি[যজ][ীি]|আবু\s*দাউদ',
        '*' => '[^\s,\-–:;\/()]*(?:পুরাণ|উপনিষদ|সংহিতা)',
    ];
    foreach ($sources as $name => $re) {
        if (preg_match('/^(?:পবিত্র\s*)?(' . $re . ')(?=[\s,\-–:;\/(]|$)/u', $t, $m)) {
            return ['name' => $name === '*' ? $m[1] : $name, 'text' => $t];
        }
    }
    // পরিচিত উৎস না হলেও শ্লোক/সূরা/সূক্ত/পৃষ্ঠা ইত্যাদি নির্দেশক থাকলে সূত্র হিসেবে ধরা
    if (preg_match('/(?<![\x{0980}-\x{09FF}])(?:শ্লোক|সূরা|সুরা|সূক্ত|ঋক্|গাথা|পৃষ্ঠা|আ' . $y . 'াত|মন্ত্র)\s*(?:নং)?\s*[-:–]?\s*[০-৯0-9]/u', $t)) {
        return ['name' => 'উদ্ধৃত সূত্র', 'text' => $t];
    }
    return null;
}

// মূল লেখার উৎস-উদ্ধৃতির পরে [নম্বর] বসানো, গ্রন্থপঞ্জি ম্যাপে (হোভার পপআপ) যোগ করা ও সূত্রতথ্য তালিকা তৈরি
function autoNumberSourceCitations($content, $isHtml, &$citeMap) {
    $content = (string)$content;
    $notes = [];
    if (!is_array($citeMap)) $citeMap = [];
    // আগে থেকে বসানো অটো-চিহ্ন সরানো, যাতে এডিটরে সেভ হওয়া লেখায় দ্বিগুণ না হয়
    if ($isHtml && strpos($content, 'mw-auto-cite') !== false) {
        $tmp = preg_replace('/<sup\b[^>]*\bclass="mw-auto-cite"[^>]*>.*?<\/sup>/su', '', $content);
        if ($tmp !== null) $content = $tmp;
    }
    if ($content === '' || strpos($content, '(') === false) return [$content, $notes];

    $bibKeys = array_map('intval', array_keys($citeMap));
    $next = empty($bibKeys) ? 1 : max($bibKeys) + 1;
    $byKey = [];
    $bibByName = [];
    $srcIdx = 0;
    $findBib = function ($name) use (&$citeMap, &$bibByName) {
        if (array_key_exists($name, $bibByName)) return $bibByName[$name];
        $hit = null;
        $hits = 0;
        if (mb_strlen($name) >= 3) {
            foreach ($citeMap as $num => $info) {
                if (!empty($info['auto'])) continue;
                if (mb_stripos((string)($info['title'] ?? ''), $name) !== false) {
                    $hit = (int)$num;
                    $hits++;
                }
            }
        }
        return $bibByName[$name] = ($hits === 1 ? $hit : null);
    };

    $tokens = $isHtml ? preg_split('/(<[^>]+>)/u', $content, -1, PREG_SPLIT_DELIM_CAPTURE) : [$content];
    $cnt = count($tokens);
    for ($ti = 0; $ti < $cnt; $ti++) {
        $tok = $tokens[$ti];
        if ($tok === '' || ($isHtml && $tok[0] === '<') || strpos($tok, '(') === false) continue;
        if (!preg_match_all('/\(([^()]{2,200})\)/u', $tok, $mm, PREG_OFFSET_CAPTURE)) continue;
        $after = '';
        if ($isHtml) {
            for ($ni = $ti + 1; $ni < $cnt && strlen($after) < 80; $ni++) {
                if ($tokens[$ni] !== '' && $tokens[$ni][0] !== '<') $after .= $tokens[$ni];
            }
        }
        $out = '';
        $pos = 0;
        foreach ($mm[0] as $k => $full) {
            $start = $full[1];
            $end = $start + strlen($full[0]);
            $out .= substr($tok, $pos, $end - $pos);
            $pos = $end;
            $src = detectSourceCitation($mm[1][$k][0]);
            if ($src === null) continue;
            // ইতিমধ্যে [নম্বর] থাকলে নতুন করে বসানো হবে না
            $follow = substr($tok, $end, 80) . $after;
            if (preg_match('/^\s*[।\.,;]?\s*\[\s*[০-৯0-9]/u', $follow)) continue;

            $key = $src['text'];
            $isNew = !isset($byKey[$key]);
            if ($isNew) {
                $num = $findBib($src['name']);
                if ($num === null) {
                    $num = $next++;
                    $citeMap[$num] = [
                        'title' => $src['name'],
                        'full' => $src['text'],
                        'section' => 'বইয়ের ভেতরের উদ্ধৃতি (স্বয়ংক্রিয় সূত্রতথ্য)',
                        'auto' => true,
                        'count' => 0,
                    ];
                }
                $byKey[$key] = $num;
            }
            $num = $byKey[$key];
            $citeMap[$num]['count'] = (int)($citeMap[$num]['count'] ?? 0) + 1;
            $numBn = toBengaliNum($num);
            if ($isNew) {
                $anchorId = 'mw-src-' . $srcIdx++;
                $notes[] = [
                    'type' => 'সূত্রতথ্য',
                    'label' => '',
                    'title' => $src['name'],
                    'body' => $src['text'] . ' [' . $numBn . ']',
                    'needle' => mb_substr($src['text'], 0, 45),
                    'anchor' => $anchorId,
                ];
                $out .= $isHtml ? '<sup class="mw-auto-cite" id="' . $anchorId . '">[' . $numBn . ']</sup>' : ' [' . $numBn . ']';
            } else {
                $out .= $isHtml ? '<sup class="mw-auto-cite">[' . $numBn . ']</sup>' : ' [' . $numBn . ']';
            }
        }
        $tokens[$ti] = $out . substr($tok, $pos);
    }
    return [implode('', $tokens), $notes];
}

// অটো-শনাক্ত সূত্রতথ্যগুলোকে বিদ্যমান টীকা/নোট তালিকার সূত্রতথ্য ক্রমিকের ধারাবাহিকতায় যুক্ত করা
function mergeSourceNotes($bookNotes, $srcNotes) {
    $c = 0;
    foreach ((array)$bookNotes as $bn) {
        if (($bn['type'] ?? '') === 'সূত্রতথ্য') $c++;
    }
    foreach ((array)$srcNotes as $sn) {
        $c++;
        $sn['label'] = 'সূত্রতথ্য (' . toBengaliNum($c) . ')';
        $bookNotes[] = $sn;
    }
    return $bookNotes;
}

function bnDigitsToInt($s) {
    return (int)strtr((string)$s, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
}

function bibTrim($s) {
    $t = preg_replace('/^[\s,।.:;(\-–{\[]+|[\s,।.:;(\-–{\[]+$/u', '', (string)$s);
    return $t === null ? trim((string)$s) : $t;
}

// গ্রন্থপঞ্জির একটি এন্ট্রি থেকে নাম, লেখক, সংস্করণ, প্রকাশকাল, প্রকাশক, ঠিকানা, ISBN ও URL আলাদা করা
function parseBibEntry($text) {
    $text = trim((string)$text);
    $info = ['full' => $text];
    $cuts = [];
    $months = 'জানুয়ারী|জানুয়ারি|জানুয়ারী|ফেব্রুয়ারী|ফেব্রুয়ারি|ফেব্রুয়ারী|মার্চ|এপ্রিল|মে|জুন|জুলাই|আগস্ট|আগষ্ট|সেপ্টেম্বর|অক্টোবর|নভেম্বর|ডিসেম্বর|বৈশাখ|জ্যৈষ্ঠ|আষাঢ়|আষাঢ়|শ্রাবণ|ভাদ্র|আশ্বিন|কার্তিক|অগ্রহায়ণ|অগ্রহায়ণ|পৌষ|মাঘ|ফাল্গুন|চৈত্র|বইমেলা|January|February|March|April|May|June|July|August|September|October|November|December';
    if (preg_match('/ISBN[\s:\-]*([0-9Xx০-৯][0-9Xx০-৯\-\s]{8,20}[0-9Xx০-৯])/u', $text, $m, PREG_OFFSET_CAPTURE)) {
        $info['isbn'] = preg_replace('/\s+/u', '', $m[1][0]);
        $cuts[] = $m[0][1];
    }
    if (preg_match('/https?:\/\/[^\s<>"]+/u', $text, $m, PREG_OFFSET_CAPTURE)) {
        $info['url'] = preg_replace('/[.,;)।]+$/u', '', $m[0][0]);
        $cuts[] = $m[0][1];
    }
    if (preg_match('/(?<![^\s,(])(?:লেখক|সংকলন ও সম্পাদনা|সংকলন|সম্পাদনা|অনুবাদ|মূল)\s+(.+?)(?=\s+(?:প্রকাশকাল|প্রকাশনায়|প্রকাশ|বইমেলা|সংস্করণ|দ্বিতীয়|তৃতীয়|প্রথম|' . $months . ')(?:[\s,।]|$)|[,।]|$)/u', $text, $m, PREG_OFFSET_CAPTURE)) {
        $info['author'] = bibTrim($m[0][0]);
        $cuts[] = $m[0][1];
    }
    $ordinal = '(?:প্রথম|দ্বিতীয়|দ্বিতীয়|তৃতীয়|তৃতীয়|চতুর্থ|পঞ্চম|ষষ্ঠ|সপ্তম|অষ্টম|নবম|দশম|সংশোধিত|পরিমার্জিত|নতুন|নূতন|বর্ধিত|[০-৯0-9]+(?:ম|য়|য়|র্থ|ষ্ঠ|তম|st|nd|rd|th)?|[^\s,।()]+তম|First|Second|Third|Fourth|Revised|New|\d+(?:st|nd|rd|th))\s+';
    if (preg_match('/(?:' . $ordinal . ')?(?:পুনর্মুদ্রণ|পুনর্মূদ্রণ|সংস্করণ|মুদ্রণ|প্রকাশ(?=[\s,।]|$)|Edition|edition|Re-print)/u', $text, $m, PREG_OFFSET_CAPTURE)) {
        $info['edition'] = bibTrim($m[0][0]);
        $cuts[] = $m[0][1];
    }
    if (preg_match('/প্রকাশকাল/u', $text, $m, PREG_OFFSET_CAPTURE)) {
        $cuts[] = $m[0][1];
    }
    $dateRe = '/(?:[০-৯0-9]{1,2}(?![০-৯0-9])(?:ই|শে|লা)?\s*,?\s*)?(?<![^\s,(\-])(?:' . $months . ')[\s,\-]*(?:[০-৯0-9]{1,2}(?![০-৯0-9])\s*,?\s*)?(?:[০-৯0-9]{4}(?![০-৯0-9]))?(?:\s*(?:ইং|খ্রি\S*|হিজরী|বাংলা|বঙ্গাব্দ))?|[০-৯0-9]{4}\s*(?:ইং|খ্রি\S*|হিজরী|বঙ্গাব্দ)|(?<![০-৯0-9\-])(?:1[5-9]|20|১[৫-৯]|২০)[০-৯0-9]{2}(?![০-৯0-9\-])/u';
    if (preg_match_all($dateRe, $text, $dm, PREG_OFFSET_CAPTURE)) {
        $dates = [];
        foreach ($dm[0] as $d) {
            $v = bibTrim($d[0]);
            if ($v !== '' && preg_match('/[০-৯0-9]/u', $v) && !in_array($v, $dates, true)) $dates[] = $v;
        }
        if (!empty($dates)) {
            $info['date'] = implode(', ', array_slice($dates, 0, 3));
            $cuts[] = $dm[0][0][1];
        }
    }
    $pubRe = '/(?:[^\s,।()০-৯0-9]+\s+)?(?:প্রকাশনী|প্রকাশন(?!ী|া)|লাইব্রেরী|লাইব্রেরি|একাডেমি|একাডেমী|পাবলিশার্স|পাবলিকেশন্স|পাবলিকেশন|সোসাইটি|কুতুবখানা|বুক\s*ডিপো|প্রেস|কোম্পানী|কোম্পানি|ট্রাস্ট|মহল|সমাবেশ|বইপত্র|সমাচার|Publications?|Publishers?|Press|Academy|Society)(?:\s*\([^)]*\))?(?:\s+লিমিটেড)?/u';
    if (preg_match($pubRe, $text, $m, PREG_OFFSET_CAPTURE)) {
        $info['publisher'] = trim($m[0][0], " ()");
        $cuts[] = $m[0][1];
        $rest = substr($text, $m[0][1] + strlen($m[0][0]));
        $rest = preg_replace('/ISBN.*$/su', '', $rest);
        $rest = preg_replace('/https?:\/\/\S+/u', '', $rest);
        $rest = preg_replace($dateRe, '', $rest);
        $rest = preg_replace('/প্রকাশকাল\s*[:\-–]?/u', '', $rest);
        $rest = preg_replace('/\s+/u', ' ', preg_replace('/^[\s)]+/u', '', $rest));
        $rest = bibTrim(preg_replace('/[)\s]+$/u', '', $rest));
        if ($rest !== '' && mb_strlen($rest) <= 140 && preg_match('/[০-৯0-9]|ঢাকা|কলকাতা|রোড|লেন|বাজার|স্ট্রীট|ভবন|মার্কেট|টাওয়ার|Dhaka|Kolkata|Road/u', $rest)) {
            $info['address'] = $rest;
        }
    }
    $cuts = array_filter($cuts, function ($c) { return $c > 0; });
    $title = !empty($cuts) ? substr($text, 0, min($cuts)) : $text;
    $title = bibTrim($title);
    if ($title === '' || mb_strlen($title) > 160) $title = mb_substr($text, 0, 80) . (mb_strlen($text) > 80 ? '…' : '');
    $info['title'] = $title;
    return $info;
}

// পুরো বইয়ের (সব অধ্যায়) গ্রন্থপঞ্জি/তথ্যসূত্র তালিকা থেকে [নম্বর] => বিস্তারিত তথ্য ম্যাপ তৈরি
function extractBibliographyMap($chapters, $book = []) {
    $headingRe = '/গ্রন্থপঞ্জ[িী]|গ্রন্থতালিকা|গ্রন্থসূত্র|সহা(?:য়|য়)ক\s*গ্রন্থ|তথ্যসূত্র|সূত্রনির্দেশ|bibliography|references|works\s+cited/iu';
    $entryRe = '/^([০-৯0-9]{1,4})\s*[\.\)।]\s*(\S.*)$/u';
    $best = [];
    $citeCounts = [];
    foreach ((array)$chapters as $ch) {
        if (!is_array($ch)) continue;
        $plain = (string)($ch['plain'] ?? '');
        if ($plain === '') $plain = html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], "\n", (string)($ch['content'] ?? ''))), ENT_QUOTES, 'UTF-8');
        if ($plain === '') continue;
        if (preg_match_all('/\[\s*([০-৯0-9]{1,4})\s*\]/u', $plain, $cm)) {
            foreach ($cm[1] as $cn) {
                $k = bnDigitsToInt($cn);
                $citeCounts[$k] = ($citeCounts[$k] ?? 0) + 1;
            }
        }
        if (!preg_match($headingRe, $plain)) continue;
        $lines = preg_split('/\r\n|\r|\n/', $plain);
        $n = count($lines);
        for ($i = 0; $i < $n; $i++) {
            $h = trim($lines[$i]);
            if ($h === '' || mb_strlen($h) > 80 || preg_match('/^[০-৯0-9]/u', $h) || !preg_match($headingRe, $h)) continue;
            $map = [];
            $gap = 0;
            $section = $h;
            for ($j = $i + 1; $j < $n; $j++) {
                $l = trim(preg_replace('/\s+/u', ' ', $lines[$j]));
                if ($l === '') continue;
                if (strpos($l, '#') === false && preg_match($entryRe, $l, $m)) {
                    $num = bnDigitsToInt($m[1]);
                    if ($num > 0 && !isset($map[$num])) {
                        $text = trim($m[2]);
                        if (mb_strlen($text) > 600) $text = mb_substr($text, 0, 597) . '…';
                        $map[$num] = ['text' => $text, 'section' => $section];
                    }
                    $gap = 0;
                } else {
                    // উপশিরোনাম সহ্য করা, কিন্তু টানা অনেক অ-ক্রমিক লাইন এলে তালিকা শেষ ধরা
                    $gap++;
                    if ($gap > (empty($map) ? 6 : 12)) break;
                    if (mb_strlen($l) <= 80 && !preg_match('/^\*.*\*$/u', $l)) {
                        if (preg_match('/^\(/u', $l) && $section !== '') {
                            $section .= ' ' . $l;
                        } else {
                            $section = $l;
                        }
                    }
                }
            }
            if (count($map) > count($best)) $best = $map;
        }
    }
    if (!empty($book['references']) && is_array($book['references'])) {
        $k = 1;
        foreach ($book['references'] as $ref) {
            $ref = trim((string)$ref);
            if ($ref !== '' && !isset($best[$k])) $best[$k] = ['text' => $ref, 'section' => 'তথ্যসূত্র'];
            $k++;
        }
    }
    ksort($best);
    $out = [];
    foreach ($best as $num => $e) {
        $info = parseBibEntry($e['text']);
        if (!empty($e['section'])) $info['section'] = $e['section'];
        $info['count'] = $citeCounts[$num] ?? 0;
        $out[$num] = $info;
    }
    return $out;
}

function stripCiteRefSpans($html) {
    $tmp = preg_replace('/<span\b[^>]*\bclass="mw-cite-ref"[^>]*>([^<]*)<\/span>/u', '$1', (string)$html);
    return $tmp === null ? (string)$html : $tmp;
}

function citeRefSpan($numRaw, $label) {
    $num = bnDigitsToInt($numRaw);
    return '<span class="mw-cite-ref" tabindex="0" title="" data-cn="' . $num . '">' . $label . '</span>';
}

// মূল লেখার [নম্বর] চিহ্নের নম্বর অংশকে হোভার-যোগ্য করা (ট্যাগে ভাঙা চিহ্ন যেমন <sup>[</sup><sup>৩৯]</sup> সহ)
function wrapBodyCiteRefs($html, $citeMap) {
    $html = stripCiteRefSpans($html);
    if (empty($citeMap)) return $html;
    $tmp = preg_replace_callback('/\[((?:\s|<[^>]{1,300}>){0,12})([০-৯0-9]{1,4})((?:\s|<[^>]{1,300}>){0,12})\]/u', function ($m) use ($citeMap) {
        if (!isset($citeMap[bnDigitsToInt($m[2])])) return $m[0];
        return '[' . $m[1] . citeRefSpan($m[2], $m[2]) . $m[3] . ']';
    }, $html);
    return $tmp === null ? $html : $tmp;
}

// টীকা/নোটের লেখার [নম্বর] চিহ্নকে হোভার-যোগ্য গ্রন্থপঞ্জি রেফারেন্সে রূপান্তর
function renderNoteBodyWithCites($body, $citeMap) {
    $html = htmlspecialchars((string)$body, ENT_QUOTES, 'UTF-8');
    if (empty($citeMap)) return $html;
    return preg_replace_callback('/\[\s*([০-৯0-9]{1,4})\s*\]/u', function ($m) use ($citeMap) {
        if (!isset($citeMap[bnDigitsToInt($m[1])])) return $m[0];
        return citeRefSpan($m[1], '[' . $m[1] . ']');
    }, $html);
}
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($book['title']) ?> - Mythoscopedia</title>
    <style>
        <?= renderBookFontCss($book) ?>
        :root {
            --accent: <?= $accent ?>;
            --wp-border: #a2a9b1;
            --wp-border-soft: #eaecf0;
            --wp-link: #3366cc;
            --wp-link-visited: #795cb2;
            --wp-redlink: #d73333;
            --wp-bg: #ffffff;
            --wp-bg-soft: #f8f9fa;
            --wp-ink: #202122;
            --wp-muted: #54595d;
            --wp-sidebar-w: clamp(210px, 20vw, 250px);
        }
        * { box-sizing: border-box; }
        html { scroll-behavior: auto; scroll-padding-top: calc(var(--mw-topbar-h, 96px) + 16px); width: 100%; max-width: 100%; overflow-x: clip; }
        body {
            margin: 0;
            width: 100%;
            max-width: 100%;
            overflow-x: clip;
            background: #edf1f7;
            color: var(--wp-ink);
            font-family: var(--font-book);
            font-size: 15px;
            line-height: 1.65;
        }
        a { color: var(--wp-link); text-decoration: none; }
        a:visited { color: var(--wp-link-visited); }
        a:hover { text-decoration: underline; }

        /* ---------- বাম ফিক্সড সাইডবার (উইকিপিডিয়া Vector) ---------- */
        .mw-app {
            width: 100%;
            max-width: 1320px;
            margin: 0 auto;
            display: flex;
            align-items: flex-start;
            background: var(--wp-bg);
            min-height: 100vh;
            box-shadow: 0 10px 40px rgba(15, 23, 42, .07);
        }
        @media (min-width: 1281px) {
            .mw-app {
                border-left: 1px solid var(--wp-border-soft);
                border-right: 1px solid var(--wp-border-soft);
            }
        }
        .mw-sidebar {
            position: sticky; top: 0;
            width: var(--wp-sidebar-w); height: 100vh; flex: none;
            background: linear-gradient(180deg, #f8fafc 0%, #f1f5f9 100%);
            border-right: 1px solid #e2e8f0;
            overflow-y: auto; padding: 0 0 2rem;
            z-index: 20;
            scrollbar-width: thin;
            scrollbar-color: #cbd5e1 transparent;
        }
        .mw-logo {
            display: flex; align-items: center; gap: 10px;
            padding: 15px 16px;
            background: linear-gradient(135deg, rgba(255,255,255,.95), rgba(248,250,252,.85));
            border-bottom: 1px solid #e2e8f0;
        }
        .mw-logo img {
            width: 42px; height: 42px; object-fit: cover; border-radius: 50%;
            border: 2px solid color-mix(in srgb, var(--accent) 45%, #ffffff);
            box-shadow: 0 2px 8px rgba(15, 23, 42, .12);
        }
        .mw-logo .mw-logo-text { font-weight: 700; line-height: 1.2; color: #0f172a; }
        .mw-logo .mw-logo-text small { display: block; color: var(--wp-muted); font-weight: 400; font-size: 11px; margin-top: 2px; }
        .mw-nav { padding: 12px 10px; }
        .mw-nav .mw-nav-title {
            font-size: 11px; text-transform: uppercase; letter-spacing: .04em;
            color: var(--wp-muted); font-weight: 700; padding: 8px 10px 6px;
        }
        .mw-nav .mw-nav-title .mw-nav-title-main {
            font-size: 16px;
            font-weight: 700;
            color: #e91e63;
        }
        .mw-nav a.mw-back {
            display: block; padding: 9px 12px; border-radius: 8px;
            background: linear-gradient(135deg, var(--accent), color-mix(in srgb, var(--accent) 82%, #0f172a));
            color: #fff; font-weight: 700; text-align: center; margin-bottom: 12px;
            box-shadow: 0 3px 10px rgba(15, 23, 42, .14);
            transition: transform .15s ease, filter .15s ease;
        }
        .mw-nav a.mw-back:hover { text-decoration: none; filter: brightness(1.05); transform: translateY(-1px); }
        .mw-toc-list { list-style: none; margin: 0; padding: 0; }
        .mw-toc-list li { margin: 1px 0; }
        .mw-toc-row { display: flex; align-items: center; flex-wrap: nowrap; gap: 2px; }
        .mw-toc-row .mw-toc-link {
            flex: 1 1 auto; min-width: 0;
            display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        }
        .mw-toc-link,
        .mw-toc-link:visited {
            display: flex; align-items: center; gap: 6px;
            padding: 6px 9px; border-radius: 6px; color: #bf3c2c; font-size: 14px;
            transition: background-color .15s ease, color .15s ease;
        }
        .mw-toc-link:hover { background: #e2e8f0; text-decoration: none; }
        .mw-toc-link.active { background: #e2e8f0; font-weight: 700; box-shadow: inset 3px 0 0 var(--accent); }
        .mw-toc-link.mw-toc-appendix,
        .mw-toc-link.mw-toc-appendix:visited {
            color: var(--wp-link);
            padding-left: 22px;
        }
        .mw-toc-link.mw-toc-appendix:hover {
            color: var(--wp-link);
            text-decoration: underline;
        }
        .mw-toc-appendix-head {
            padding: 10px 9px 4px; font-size: 14px; font-weight: 700; color: var(--wp-muted);
            border-top: 1px solid var(--wp-border-soft); margin-top: 6px;
        }
        .mw-toc-appendix-sub .mw-toc-link.mw-toc-appendix { padding-left: 38px; font-size: 13px; }
        .mw-caret {
            flex: none; width: 1.2em; height: 1.2em; border: 0; background: none; cursor: pointer;
            color: var(--wp-muted); font-size: 15px; line-height: 1; padding: 0;
            display: inline-flex; align-items: center; justify-content: center;
        }
        .mw-toc-chapter.collapsed > .mw-toc-row .mw-caret {
            font-size: 17px;
            width: 18px;
        }
        .mw-caret:hover { color: var(--accent); }
        .mw-sublist { list-style: none; margin: 2px 0 4px 22px; padding: 0; border-left: 1px solid var(--wp-border-soft); }
        .mw-sublist li a { display: block; padding: 3px 8px; color: var(--wp-muted); font-size: 12.5px; }
        .mw-sublist li a:hover { color: var(--accent); text-decoration: underline; }
        .mw-toc-list li.collapsed > .mw-sublist { display: none; }
        .mw-addchap { margin: 14px 12px 0; padding-top: 12px; border-top: 1px solid var(--wp-border-soft); }
        .mw-addchap input {
            width: 100%; padding: 7px 8px; border: 1px solid var(--wp-border); border-radius: 4px;
            font-size: 13px; margin-bottom: 8px; font-family: inherit;
        }
        .mw-addchap button {
            width: 100%; padding: 7px; border: 1px solid var(--accent); background: var(--accent); color: #fff;
            border-radius: 4px; cursor: pointer; font-weight: 700; font-size: 13px; font-family: inherit;
        }
        .mw-addchap button:hover { filter: brightness(.95); }

        /* ---------- মূল অংশ ---------- */
        .mw-main { margin-left: 0; flex: 1 1 auto; min-width: 0; overflow-x: clip; background: #fbfcfe; }
        .mw-topbar {
            position: sticky; top: 0; z-index: 15;
            background: rgba(255, 255, 255, .93);
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
            border-bottom: 1px solid #e2e8f0;
            box-shadow: 0 2px 12px rgba(15, 23, 42, .04);
            padding: 9px clamp(12px, 2.5vw, 28px);
            display: flex; flex-wrap: wrap; gap: 7px; align-items: center;
        }
        .mw-topbar .mw-tabs { display: flex; gap: 4px; margin-right: auto; align-items: center; }
        .mw-tab {
            padding: 6px 13px; border: 1px solid #e2e8f0; border-bottom: none;
            border-radius: 8px 8px 0 0; background: #f1f5f9; color: var(--wp-ink);
            font-size: 13px; cursor: pointer; font-family: inherit;
            transition: background-color .15s, color .15s;
        }
        .mw-tab.active { background: var(--wp-bg); font-weight: 700; border-color: #cbd5e1; color: var(--accent); }
        .mw-tool {
            padding: 6px 11px; border: 1px solid #cbd5e1; border-radius: 7px;
            background: var(--wp-bg); color: var(--wp-ink); font-size: 13px; cursor: pointer; font-family: inherit;
            transition: background-color .15s, border-color .15s, transform .12s;
        }
        .mw-tool:hover { background: #f1f5f9; border-color: #94a3b8; text-decoration: none; }
        .mw-tool.primary { background: var(--accent); color: #fff; border-color: var(--accent); font-weight: 700; box-shadow: 0 2px 6px rgba(15, 23, 42, .12); }
        .mw-tool.primary:hover { filter: brightness(1.06); }
        .mw-tool.danger { background: #d73333; color: #fff; border-color: #d73333; font-weight: 700; }
        .mw-tool.plain { background: var(--wp-bg-soft); }
        .mw-select {
            padding: 6px 9px; border: 1px solid #cbd5e1; border-radius: 7px;
            background: var(--wp-bg); color: var(--wp-ink); font-size: 13px; font-family: inherit;
        }
        .mw-color { width: 34px; height: 30px; padding: 0; border: 1px solid #cbd5e1; border-radius: 7px; background: none; cursor: pointer; }

        /* ---------- ফুল এডিটর টুলবার ---------- */
        .mw-editor-toolbar {
            position: sticky;
            top: var(--mw-topbar-only-h, 52px);
            z-index: 14;
            background: rgba(248, 250, 252, .96);
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
            border-bottom: 1px solid #cbd5e1;
            box-shadow: 0 2px 8px rgba(15, 23, 42, .05);
            padding: 8px clamp(12px, 2.5vw, 28px);
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 6px;
        }
        .mw-editor-toolbar.is-editing {
            background: rgba(255, 255, 255, .98);
            border-bottom-color: var(--accent);
        }
        .mw-tb-group {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            flex-wrap: wrap;
        }
        .mw-tb-sep {
            width: 1px;
            height: 28px;
            background: #cbd5e1;
            margin: 0 4px;
        }
        .mw-tb-btn {
            min-width: 38px;
            height: 38px;
            padding: 0 9px;
            border: 1px solid transparent;
            border-radius: 8px;
            background: transparent;
            color: var(--wp-ink);
            font-size: 16px;
            line-height: 1;
            cursor: pointer;
            font-family: inherit;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 4px;
            transition: background-color .14s, border-color .14s, color .14s;
        }
        .mw-tb-btn:hover {
            background: #e2e8f0;
            border-color: #cbd5e1;
        }
        .mw-tb-btn.active {
            background: var(--accent);
            color: #fff;
            border-color: var(--accent);
        }
        .mw-tb-btn.is-copy-armed {
            background: color-mix(in srgb, #ec4899 16%, #fff);
            color: #be185d;
            border-color: #ec4899;
            box-shadow: 0 0 0 2px color-mix(in srgb, #ec4899 20%, transparent);
        }
        .mw-tb-btn:disabled {
            opacity: .42;
            cursor: not-allowed;
        }
        .mw-tb-btn-text {
            font-size: 13.5px;
            font-weight: 600;
            white-space: nowrap;
        }
        /* ---------- Word-এর মতো টেবিল ড্রপডাউন ---------- */
        .mw-tbl-dd { position: relative; display: inline-flex; }
        .mw-tbl-caret { font-size: 11px; opacity: .7; }
        .mw-tbl-menu {
            display: none;
            position: absolute;
            top: calc(100% + 4px);
            left: 0;
            z-index: 60;
            width: 262px;
            background: #fff;
            color: #0f172a;
            border: 1px solid #c8c8c8;
            border-radius: 6px;
            box-shadow: 0 10px 28px rgba(15, 23, 42, .22);
            padding: 0 0 6px;
            font-size: 14.5px;
        }
        .mw-tbl-dd.open .mw-tbl-menu { display: block; }
        .mw-tbl-menu-title {
            background: #f1f1f1;
            color: #444;
            font-weight: 700;
            font-size: 13px;
            padding: 6px 10px;
            border-bottom: 1px solid #e2e2e2;
        }
        .mw-tbl-grid {
            display: grid;
            grid-template-columns: repeat(10, 20px);
            gap: 3px;
            padding: 8px 10px;
        }
        .mw-tbl-grid span {
            width: 20px;
            height: 20px;
            border: 1px solid #8a8a8a;
            background: #fff;
            cursor: pointer;
            box-sizing: border-box;
        }
        .mw-tbl-grid span.on { background: #fde8c8; border-color: #e07b00; }
        .mw-tbl-sep { height: 1px; background: #e2e2e2; margin: 4px 0; }
        .mw-tbl-item {
            position: relative;
            display: flex;
            align-items: center;
            gap: 8px;
            width: 100%;
            border: 0;
            background: transparent;
            color: inherit;
            font: inherit;
            text-align: left;
            padding: 6px 12px;
            cursor: pointer;
        }
        .mw-tbl-item:hover, .mw-tbl-item:focus-within { background: #e5e5e5; }
        .mw-tbl-ic { width: 18px; text-align: center; font-weight: 700; color: #2563eb; }
        .mw-tbl-arrow { margin-left: auto; font-size: 12px; }
        .mw-tbl-danger { color: #b91c1c; }
        .mw-tbl-row2 { display: grid; grid-template-columns: 1fr 1fr; }
        .mw-tbl-row2 .mw-tbl-item { font-size: 13px; padding: 5px 10px; }
        .mw-tbl-sub {
            display: none;
            position: absolute;
            left: 100%;
            top: -1px;
            width: 230px;
            background: #fff;
            border: 1px solid #c8c8c8;
            border-radius: 6px;
            box-shadow: 0 10px 28px rgba(15, 23, 42, .22);
            padding-bottom: 4px;
        }
        .mw-tbl-has-sub:hover > .mw-tbl-sub, .mw-tbl-has-sub:focus-within > .mw-tbl-sub { display: block; }
        .mw-tbl-modal-bg {
            position: fixed;
            inset: 0;
            z-index: 10050;
            background: rgba(15, 23, 42, .45);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .mw-tbl-modal {
            background: #fff;
            color: #0f172a;
            border-radius: 10px;
            width: min(520px, 100%);
            max-height: 90vh;
            overflow: auto;
            box-shadow: 0 20px 50px rgba(0, 0, 0, .3);
            padding: 18px 20px;
            font-size: 15px;
        }
        .mw-tbl-modal h3 { margin: 0 0 12px; font-size: 18px; }
        .mw-tbl-modal label { display: flex; align-items: center; gap: 8px; margin: 8px 0; }
        .mw-tbl-modal input[type="number"], .mw-tbl-modal select { width: 110px; height: 34px; padding: 0 8px; border: 1px solid #cbd5e1; border-radius: 6px; font: inherit; }
        .mw-tbl-modal textarea { width: 100%; min-height: 160px; box-sizing: border-box; border: 1px solid #cbd5e1; border-radius: 6px; padding: 8px; font: 14px/1.5 monospace; }
        .mw-tbl-modal .mw-tbl-hint { color: #64748b; font-size: 13px; margin: 4px 0 8px; }
        .mw-tbl-modal-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 14px; }
        .mw-tbl-modal-actions button { height: 36px; padding: 0 16px; border-radius: 6px; border: 1px solid #cbd5e1; background: #f8fafc; font: inherit; cursor: pointer; }
        .mw-tbl-modal-actions button.primary { background: var(--accent, #2563eb); border-color: var(--accent, #2563eb); color: #fff; }
        .mw-tb-select {
            height: 38px;
            padding: 0 9px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            background: var(--wp-bg);
            color: var(--wp-ink);
            font-size: 15.5px;
            font-family: inherit;
            cursor: pointer;
        }
        .mw-tb-color-btn {
            position: relative;
            min-width: 43px;
            height: 38px;
            padding: 0 8px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            background: var(--wp-bg);
            color: var(--wp-ink);
            font-size: 16px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            line-height: 1.05;
            overflow: hidden;
        }
        .mw-tb-color-btn:hover {
            background: #f1f5f9;
            border-color: #94a3b8;
        }
        .mw-tb-color-bar {
            width: 23px;
            height: 4px;
            border-radius: 2px;
            margin-top: 2.5px;
        }
        .mw-tb-color-btn input[type="color"] {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            opacity: 0;
            cursor: pointer;
            border: 0;
            padding: 0;
        }

        .mw-content-wrap { padding: clamp(12px, 1.8vw, 22px) clamp(12px, 1.8vw, 20px) clamp(20px, 2.5vw, 32px); width: 100%; max-width: 100%; margin: 0 auto; }
        .mw-paypanel { width: calc(100% - clamp(24px, 4vw, 48px)); max-width: 100%; margin: 16px auto 0; padding: 16px 20px; border: 1px solid var(--wp-border); border-left: 5px solid var(--accent); background: var(--wp-bg-soft); border-radius: 6px; }
        .mw-paypanel h3 { margin: 0 0 8px; font-size: 1.1rem; color: var(--accent); }
        .mw-paypanel p { margin: .3rem 0; font-size: .9rem; }
        .mw-payform { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin: 10px 0; }
        .mw-payform input { padding: 8px 10px; border: 1px solid var(--wp-border); border-radius: 4px; font-size: 14px; min-width: 220px; }
        .mw-payform select { padding: 8px 10px; border: 1px solid var(--wp-border); border-radius: 4px; font-size: 14px; }
        .mw-paytarget { font-size: .85rem; background: var(--wp-bg); border: 1px solid var(--wp-border-soft); padding: 6px 10px; border-radius: 4px; margin: .4rem 0; }
        .mw-paynote { color: var(--wp-muted); font-size: .82rem !important; }
        .mw-article {
            background: var(--wp-bg);
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: clamp(18px, 2.8vw, 34px) clamp(14px, 2vw, 24px) clamp(22px, 3.2vw, 38px) clamp(18px, 3vw, 38px);
            box-shadow: 0 6px 24px rgba(15, 23, 42, .05);
            background-clip: padding-box;
            display: flow-root;
            max-width: 100%;
            overflow-x: clip;
        }
        .mw-article-main {
            min-width: 0;
        }
        /* নির্বাচিত কাগজের টেক্সচার মূল আর্টিকেল (বডি) অংশে */
        .mw-body.papered { <?= $bgStyle ?> color: <?= $textColor ?>; padding: 16px 20px; border-radius: 4px; }

        .mw-title {
            font-family: var(--font-book);
            font-size: 1.9rem; font-weight: 400; line-height: 1.25;
            margin: 0 0 .4rem; padding-bottom: .3rem; border-bottom: 1px solid var(--wp-border-soft);
        }
        .mw-subtitle { color: var(--wp-muted); font-size: .9rem; margin: 0 0 1.4rem; }

        /* ---------- ডান ইনফোবক্স (উইকিপিডিয়া-ধাঁচের ৩য় কলাম, কনটেন্ট অনুযায়ী উচ্চতা ও ডানে ভাসমান) ---------- */
        .mw-infobox {
            float: right;
            clear: right;
            position: relative;
            z-index: 1;
            width: clamp(260px, 25vw, 336px);
            max-width: 100%;
            min-width: 0;
            height: auto;
            margin: 0 0 16px clamp(14px, 2vw, 24px);
            display: flex; flex-direction: column; gap: 14px;
            font-size: .86rem; line-height: 1.5; overflow-wrap: anywhere;
        }
        .mw-ib-card {
            width: 100%;
            border: 1px solid #d5dbe3;
            border-radius: 14px;
            background: var(--wp-bg-soft);
            overflow: hidden;
            box-shadow: 0 4px 14px rgba(15, 23, 42, .06);
        }
        .mw-ib-title {
            background: linear-gradient(135deg, var(--accent), color-mix(in srgb, var(--accent) 82%, #0f172a));
            color: #fff; font-weight: 700; text-align: center;
            padding: 9px 12px; font-size: .96rem; letter-spacing: .01em;
        }
        .mw-ib-cover { padding: 10px; text-align: center; background: #fff; }
        .mw-ib-cover img {
            max-width: 100%; height: auto; display: block; margin: 0 auto;
            border-radius: 8px; border: 1px solid var(--wp-border-soft);
        }
        .mw-ib-author-card {
            background: linear-gradient(180deg, #ffffff 0%, #f8fafc 100%);
        }
        .mw-ib-author {
            display: flex; align-items: center; gap: 10px;
            padding: 11px 12px;
            background: linear-gradient(135deg, color-mix(in srgb, var(--accent) 8%, #ffffff), #f8fafc);
            border-bottom: 1px solid var(--wp-border-soft);
        }
        .mw-ib-author img {
            width: 46px; height: 46px; border-radius: 50%; object-fit: cover; flex: none;
            border: 2px solid color-mix(in srgb, var(--accent) 45%, #ffffff);
            box-shadow: 0 2px 6px rgba(15, 23, 42, .12);
        }
        .mw-ib-author .mw-ib-label { color: var(--wp-muted); font-size: .74rem; font-weight: 600; }
        .mw-ib-author .mw-ib-name { font-weight: 700; font-size: .96rem; color: var(--wp-ink); }
        .mw-ib-table { width: 100%; border-collapse: collapse; }
        .mw-ib-table th, .mw-ib-table td { border-top: 1px solid var(--wp-border-soft); padding: 6px 12px; text-align: left; vertical-align: top; }
        .mw-ib-table th { width: 38%; color: var(--wp-muted); font-weight: 700; }
        .mw-ib-table tr:first-child th, .mw-ib-table tr:first-child td { border-top: 0; }

        /* ---------- গ্রন্থপরিচিতি ও প্রকাশনা কার্ড (কলোফন) ---------- */
        .mw-ib-colophon {
            background: #ffffff;
            border: 1px solid color-mix(in srgb, var(--accent) 28%, #d5dbe3);
            position: relative;
        }
        .mw-col-head {
            padding: 10px 14px;
            text-align: center;
            background: linear-gradient(135deg, color-mix(in srgb, var(--accent) 13%, #ffffff), color-mix(in srgb, var(--accent) 5%, #fff8eb));
            border-bottom: 1px solid color-mix(in srgb, var(--accent) 22%, #e2e8f0);
        }
        .mw-col-ornament {
            font-size: .76rem; font-weight: 700; letter-spacing: .06em;
            color: var(--accent); margin: 0;
        }
        .mw-col-body { padding: 4px 10px 10px; }
        .mw-col-table {
            width: 100%; border-collapse: collapse; font-size: .82rem; line-height: 1.45;
        }
        .mw-col-table th, .mw-col-table td {
            padding: 4px 8px; vertical-align: top;
            border-top: 1px solid #334155;
        }
        .mw-col-table tr:first-child th, .mw-col-table tr:first-child td { border-top: 0; }
        .mw-col-table th {
            width: 26%; color: #111827; font-weight: 700; text-align: right;
            padding-right: 10px; white-space: nowrap;
            border-right: 1px solid #334155;
        }
        .mw-col-table td {
            color: #111827; text-align: left; padding-left: 10px; font-weight: 400;
        }
        .mw-col-logo-img {
            width: 34px; height: auto; display: block; margin: 2px 0;
        }
        .mw-col-cover-credit { color: #2563eb; font-weight: 500; }
        .mw-col-typeset-credit { color: #15803d; font-weight: 500; }
        .mw-col-isbn-label { color: #16a34a; font-weight: 700; }

        /* ---------- ৪. গুরুত্বপূর্ণ টীকা, নোট ও ব্যাখ্যা বক্স (কনটেন্ট অনুযায়ী অটো-উচ্চতা) ---------- */
        .mw-ib-notes-card {
            flex: 0 0 auto;
            display: flex;
            flex-direction: column;
            background: linear-gradient(180deg, #fffdf9 0%, #f8fafc 100%);
            border: 1px solid color-mix(in srgb, var(--accent) 26%, #d5dbe3);
        }
        .mw-notes-head {
            padding: 11px 13px;
            background: linear-gradient(135deg, color-mix(in srgb, var(--accent) 13%, #ffffff), color-mix(in srgb, var(--accent) 5%, #fff8eb));
            border-bottom: 1px solid color-mix(in srgb, var(--accent) 22%, #e2e8f0);
            display: flex; align-items: center; justify-content: space-between; gap: 8px;
        }
        .mw-notes-title {
            font-size: .88rem; font-weight: 700; color: var(--accent); letter-spacing: .01em;
        }
        .mw-notes-count {
            font-size: .74rem; font-weight: 700; padding: 1px 8px; border-radius: 999px;
            background: #fff; color: var(--accent);
            border: 1px solid color-mix(in srgb, var(--accent) 30%, #cbd5e1);
        }
        .mw-notes-body {
            padding: 10px 11px;
            display: flex; flex-direction: column; gap: 9px;
        }
        .mw-note-item {
            background: rgba(255, 255, 255, .92);
            border: 1px solid #e6ebf1;
            border-left: 3px solid var(--accent);
            border-radius: 9px;
            padding: 8px 10px;
            cursor: pointer;
            transition: transform .15s ease, box-shadow .15s ease, border-color .15s ease;
        }
        .mw-note-item:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 10px rgba(15, 23, 42, .07);
            border-color: color-mix(in srgb, var(--accent) 45%, #cbd5e1);
        }
        .mw-note-item.is-byakhya { border-left-color: #b45309; }
        .mw-note-item.is-note { border-left-color: #0f766e; }
        .mw-note-item.is-sutra { border-left-color: #4338ca; }
        .mw-note-meta {
            display: flex; align-items: center; gap: 6px; margin-bottom: 4px; flex-wrap: wrap;
        }
        .mw-note-badge {
            font-size: .69rem; font-weight: 700; padding: 1px 7px; border-radius: 999px;
            background: color-mix(in srgb, var(--accent) 12%, #ffffff);
            color: var(--accent);
            border: 1px solid color-mix(in srgb, var(--accent) 25%, #cbd5e1);
        }
        .mw-note-item.is-byakhya .mw-note-badge {
            background: #fef3c7; color: #92400e; border-color: #fcd34d;
        }
        .mw-note-item.is-note .mw-note-badge {
            background: #ccfbf1; color: #115e59; border-color: #5eead4;
        }
        .mw-note-item.is-sutra .mw-note-badge {
            background: #e0e7ff; color: #3730a3; border-color: #a5b4fc;
        }
        .mw-inline-note-label {
            scroll-margin-top: calc(var(--mw-topbar-h, 96px) + 16px);
        }
        .mw-note-heading {
            font-size: .8rem; font-weight: 700; color: #0f172a; line-height: 1.3;
        }
        .mw-note-text {
            font-size: .79rem; color: #334155; line-height: 1.5; text-align: justify;
        }
        .mw-auto-cite {
            font-size: .72em; line-height: 0; font-style: normal; font-weight: 400;
            color: var(--wp-link); white-space: nowrap; margin-left: 1px;
        }
        .mw-cite-ref {
            color: var(--wp-link); font-weight: 700; cursor: help;
            border-bottom: 1px dotted currentColor; border-radius: 2px;
            outline: none;
        }
        .mw-cite-ref:hover, .mw-cite-ref:focus, .mw-cite-ref.is-active {
            background: color-mix(in srgb, var(--accent) 14%, transparent);
        }
        .mw-cite-tip {
            position: fixed; z-index: 10000; display: none;
            max-width: min(440px, calc(100vw - 24px));
            max-height: min(70vh, 460px); overflow: hidden;
            padding: 10px 13px;
            background: #ffffff; color: #202122;
            border: 1px solid #a2a9b1; border-left: 4px solid var(--accent); border-radius: 6px;
            box-shadow: 0 8px 24px rgba(15, 23, 42, .18);
            font-size: .82rem; line-height: 1.55; text-align: left;
            pointer-events: none;
        }
        .mw-cite-tip.show { display: block; }
        .mw-cite-tip-num {
            display: block; margin-bottom: 5px; padding-bottom: 4px;
            border-bottom: 1px solid #eaecf0;
            font-size: .76rem; font-weight: 700; color: var(--accent);
        }
        .mw-cite-row { margin: 1px 0; word-break: break-word; }
        .mw-cite-k { font-weight: 700; color: #334155; }
        .mw-cite-full {
            margin-top: 6px; padding-top: 5px; border-top: 1px dashed #cbd5e1;
            font-size: .74rem; color: #54595d; word-break: break-word;
        }
        body.mw-theme-dark .mw-cite-k { color: #cbd5e1; }
        body.mw-theme-dark .mw-cite-full { color: #9ca3af; }
        body.mw-theme-dark .mw-cite-tip { background: #1f2937; color: #e5e7eb; border-color: #4b5563; }
        .mw-notes-empty {
            padding: 14px 10px; text-align: center; color: var(--wp-muted);
            font-size: .81rem; line-height: 1.5;
        }
        .mw-notes-footer {
            margin-top: auto;
            padding: 8px 12px;
            text-align: center;
            font-size: .74rem;
            color: var(--wp-muted);
            border-top: 1px dashed color-mix(in srgb, var(--accent) 22%, #cbd5e1);
            background: linear-gradient(135deg, color-mix(in srgb, var(--accent) 6%, #f8fafc), #f1f5f9);
        }
        .mw-note-flash {
            animation: mwNoteFlash 2s ease;
        }
        @keyframes mwNoteFlash {
            0%, 25% { background-color: #fef08a; }
            100% { background-color: transparent; }
        }

        /* ---------- মূল লেখা ---------- */
        .mw-body { min-height: 300px; font-size: 18px; line-height: 1.6; overflow: visible; overflow-wrap: anywhere; text-align: justify; text-justify: inter-word; }
        .mw-body sup, .mw-body sub {
            font-size: 0.72em;
            line-height: 0;
            position: relative;
            vertical-align: baseline;
            font-weight: 700;
        }
        .mw-body sup {
            top: -0.45em;
            color: var(--accent);
            padding: 0 1px;
        }
        .mw-body sub {
            bottom: -0.22em;
        }

        /* ---------- নান্দনিক ও অত্যাধুনিক টেবিল ডিজাইন ---------- */
        .mw-table-wrap {
            width: 100%;
            overflow-x: auto;
            margin: 1.5rem 0;
            border-radius: 14px;
            border: 1px solid color-mix(in srgb, var(--accent) 24%, #cbd5e1);
            background: var(--wp-bg);
            box-shadow: 0 8px 26px rgba(15, 23, 42, .06), 0 1px 3px rgba(15, 23, 42, .04);
            scrollbar-width: thin;
            scrollbar-color: color-mix(in srgb, var(--accent) 35%, #cbd5e1) transparent;
        }
        .mw-body .mw-table-wrap > table {
            margin: 0 !important;
            border-radius: 0;
        }
        .mw-body table {
            width: 100%;
            max-width: 100%;
            border-collapse: separate !important;
            border-spacing: 0 !important;
            margin: 1.2rem 0;
            font-size: .92em !important;
            text-align: initial;
            line-height: 1.55;
            background: transparent;
        }
        .mw-body table:not([data-mw-table-resized="1"]) {
            width: 100% !important;
        }
        .mw-body table[data-mw-table-resized="1"] {
            table-layout: fixed;
            max-width: none;
        }
        #mwColResizeGuide {
            position: fixed;
            top: 0;
            width: 2px;
            background: var(--accent, #2563eb);
            pointer-events: none;
            z-index: 9999;
            display: none;
            box-shadow: 0 0 0 1px rgba(255, 255, 255, 0.75);
        }
        #mwColResizeGuide.dragging {
            width: 3px;
            box-shadow: 0 0 8px color-mix(in srgb, var(--accent, #2563eb) 45%, transparent);
        }
        .mw-body td, .mw-body th {
            overflow-wrap: anywhere;
            word-break: break-word;
            line-height: 1.55;
            border: 0 !important;
            border-bottom: 1px solid color-mix(in srgb, var(--accent) 12%, #e2e8f0) !important;
            border-right: 1px solid color-mix(in srgb, var(--accent) 10%, #e2e8f0) !important;
            padding: 10px 14px !important;
            vertical-align: top !important;
            transition: background-color .15s ease;
        }
        .mw-body tr > td:last-child,
        .mw-body tr > th:last-child {
            border-right: 0 !important;
        }
        .mw-body tbody > tr:last-child > td,
        .mw-body tbody > tr:last-child > th {
            border-bottom: 0 !important;
        }
        .mw-body thead > tr > th,
        .mw-body thead > tr > td,
        .mw-body table > tbody > tr:first-child > td,
        .mw-body table > tbody > tr:first-child > th {
            background: linear-gradient(135deg, color-mix(in srgb, var(--accent) 13%, #f8fafc), color-mix(in srgb, var(--accent) 5%, #ffffff)) !important;
            border-bottom: 2px solid color-mix(in srgb, var(--accent) 42%, #cbd5e1) !important;
            font-weight: 700;
            color: #0f172a;
            padding-top: 11px !important;
            padding-bottom: 11px !important;
        }
        .mw-body table > tbody > tr:nth-child(even):not(:first-child) {
            background: color-mix(in srgb, var(--accent) 2.5%, #f8fafc);
        }
        .mw-body table > tbody > tr:not(:first-child):hover > td {
            background: color-mix(in srgb, var(--accent) 7%, #ffffff);
        }
        .mw-body table p { line-height: 1.55; margin: 0 0 .35em; }
        .mw-body table p:last-child { margin-bottom: 0; }

        /* ---------- উইকিপিডিয়া ধাঁচের নান্দনিক ছবির ফ্রেম ও পাশে লেখা ---------- */
        .mw-wiki-thumb {
            float: right;
            clear: right;
            width: fit-content;
            max-width: min(330px, 46%);
            margin: 6px 0 16px 22px;
            padding: 8px;
            border-radius: 12px;
            border: 1px solid color-mix(in srgb, var(--accent) 26%, #cbd5e1);
            background: linear-gradient(180deg, #ffffff 0%, color-mix(in srgb, var(--accent) 3%, #f8fafc) 100%);
            box-shadow: 0 6px 20px rgba(15, 23, 42, .08), 0 1px 3px rgba(15, 23, 42, .04);
            box-sizing: border-box;
        }
        .mw-wiki-thumb.mw-wiki-thumb-multi {
            max-width: min(410px, 50%);
        }
        .mw-wiki-thumb-media {
            display: flex;
            align-items: stretch;
            justify-content: center;
            gap: 6px;
            padding: 4px;
            background: #ffffff;
            border: 1px solid #d5dbe3;
            border-radius: 8px;
        }
        .mw-wiki-thumb-media img {
            display: block;
            width: auto;
            max-width: 100%;
            height: auto;
            max-height: 360px;
            object-fit: contain;
            border-radius: 5px;
            margin: 0 auto;
        }
        .mw-wiki-thumb-multi .mw-wiki-thumb-media img {
            flex: 1 1 0;
            min-width: 0;
            max-height: 240px;
            object-fit: cover;
            border: 1px solid #e2e8f0;
        }
        .mw-wiki-thumbcaption {
            padding: 7px 6px 2px;
            font-size: .82rem;
            line-height: 1.48;
            color: var(--wp-muted);
            text-align: center;
            font-weight: 500;
        }
        .mw-wiki-thumbcaption span {
            font-size: inherit !important;
        }
        @media (max-width: 640px) {
            .mw-wiki-thumb,
            .mw-wiki-thumb.mw-wiki-thumb-multi {
                float: none;
                max-width: 100%;
                width: 100%;
                margin: 1rem auto;
            }
        }
        .mw-body { font-size: 14pt; font-family: var(--font-book); }
        .mw-body h1, .mw-body h2, .mw-body h3, .mw-body h4 {
            font-family: var(--font-book);
            font-weight: 400; line-height: 1.3; margin: 1.6rem 0 .6rem; scroll-margin-top: calc(var(--mw-topbar-h, 96px) + 16px); text-align: left;
            overflow: hidden;
        }
        .mw-body h2 { font-size: 1.5rem; border-bottom: 1px solid var(--wp-border-soft); padding-bottom: .25rem; }
        .mw-body h2.mw-chapter-title {
            text-align: center; font-size: 2.1rem; font-weight: 700;
            color: var(--accent); margin: 3rem 0 1.6rem;
            padding: .8rem 1rem; border: 0;
            border-top: 3px double var(--accent); border-bottom: 3px double var(--accent);
            background: var(--wp-bg-soft); letter-spacing: .02em; line-height: 1.35;
            scroll-margin-top: calc(var(--mw-topbar-h, 96px) + 16px);
        }
        .mw-body h2.mw-chapter-title::before { content: "\2766"; display: block; font-size: 1.4rem; margin-bottom: .3rem; color: var(--accent); }
        .mw-body p.mw-sub-title {
            font-size: calc(2.1rem - 4px) !important;
            font-weight: 700;
            color: var(--accent);
            text-align: center !important;
            margin: 1.8rem 0 .9rem !important;
            padding: .65rem 1.2rem;
            line-height: 1.24 !important;
            border-radius: 10px;
            border: 1px solid color-mix(in srgb, var(--accent) 26%, var(--wp-border-soft));
            border-left: 5px solid var(--accent);
            border-right: 5px solid #ec4899;
            background: linear-gradient(135deg,
                color-mix(in srgb, var(--accent) 11%, var(--wp-bg)) 0%,
                color-mix(in srgb, #ec4899 7%, var(--wp-bg)) 52%,
                color-mix(in srgb, #f59e0b 9%, var(--wp-bg)) 100%);
            box-shadow: 0 3px 12px color-mix(in srgb, var(--accent) 10%, rgba(15, 23, 42, .06));
            scroll-margin-top: calc(var(--mw-topbar-h, 96px) + 16px);
        }
        .mw-body p.mw-sub-title span {
            font-size: inherit !important;
            color: inherit !important;
            line-height: inherit !important;
        }
        .mw-body p.mw-sub-title span.mw-sub-en,
        .mw-body p.mw-sub-title span.mw-sub-en * {
            font-size: .68em !important;
            font-weight: 600 !important;
            font-style: italic;
            color: #db2777 !important;
            letter-spacing: .01em;
        }
        body.mw-public.mw-theme-dark .mw-body p.mw-sub-title {
            background: linear-gradient(135deg,
                color-mix(in srgb, var(--accent) 20%, #1e293b) 0%,
                color-mix(in srgb, #ec4899 12%, #1e293b) 100%);
            border-color: color-mix(in srgb, var(--accent) 40%, #334155);
            border-left-color: var(--accent);
            border-right-color: #f472b6;
            color: color-mix(in srgb, var(--accent) 45%, #f8fafc);
            box-shadow: 0 3px 14px rgba(0, 0, 0, .35);
        }
        body.mw-public.mw-theme-dark .mw-body p.mw-sub-title span.mw-sub-en,
        body.mw-public.mw-theme-dark .mw-body p.mw-sub-title span.mw-sub-en * {
            color: #f472b6 !important;
        }
        /* পছন্দের উপশিরোনাম ডিজাইন ভ্যারিয়েন্ট */
        .mw-body p.mw-sub-title[data-mw-sub="teal"] {
            color: #0f766e;
            border-color: color-mix(in srgb, #0d9488 28%, var(--wp-border-soft));
            border-left-color: #0d9488;
            border-right-color: #0284c7;
            background: linear-gradient(135deg, rgba(13, 148, 136, .12) 0%, rgba(2, 132, 199, .09) 55%, rgba(16, 185, 129, .10) 100%);
        }
        .mw-body p.mw-sub-title[data-mw-sub="gold"] {
            color: #92400e;
            border-color: rgba(217, 119, 6, .30);
            border-left-color: #d97706;
            border-right-color: #b45309;
            background: linear-gradient(135deg, rgba(245, 158, 11, .16) 0%, rgba(251, 191, 36, .10) 55%, rgba(234, 88, 12, .10) 100%);
        }
        .mw-body p.mw-sub-title[data-mw-sub="purple"] {
            color: #6d28d9;
            border-color: rgba(124, 58, 237, .28);
            border-left-color: #7c3aed;
            border-right-color: #db2777;
            background: linear-gradient(135deg, rgba(124, 58, 237, .13) 0%, rgba(219, 39, 119, .09) 55%, rgba(168, 85, 247, .12) 100%);
        }
        .mw-body p.mw-sub-title[data-mw-sub="banner"] {
            color: #ffffff !important;
            border: none;
            border-left: 6px solid #f59e0b;
            border-right: 6px solid #ec4899;
            background: linear-gradient(135deg, var(--accent) 0%, #6366f1 52%, #db2777 100%);
            box-shadow: 0 6px 18px color-mix(in srgb, var(--accent) 28%, rgba(15, 23, 42, .16));
        }
        .mw-body p.mw-sub-title[data-mw-sub="banner"] span.mw-sub-en,
        .mw-body p.mw-sub-title[data-mw-sub="banner"] span.mw-sub-en * {
            color: #fde68a !important;
        }
        .mw-body p.mw-sub-title[data-mw-sub="classic"] {
            color: var(--wp-ink);
            border: none;
            border-top: 2px solid var(--accent);
            border-bottom: 2px solid var(--accent);
            border-radius: 2px;
            background: color-mix(in srgb, var(--accent) 5%, var(--wp-bg));
            box-shadow: none;
        }
        body.mw-public.mw-theme-dark .mw-body p.mw-sub-title[data-mw-sub="teal"] {
            color: #5eead4;
            background: linear-gradient(135deg, rgba(13, 148, 136, .22) 0%, rgba(2, 132, 199, .18) 100%);
        }
        body.mw-public.mw-theme-dark .mw-body p.mw-sub-title[data-mw-sub="gold"] {
            color: #fcd34d;
            background: linear-gradient(135deg, rgba(217, 119, 6, .24) 0%, rgba(180, 83, 9, .18) 100%);
        }
        body.mw-public.mw-theme-dark .mw-body p.mw-sub-title[data-mw-sub="purple"] {
            color: #c4b5fd;
            background: linear-gradient(135deg, rgba(124, 58, 237, .24) 0%, rgba(219, 39, 119, .18) 100%);
        }
        body.mw-public.mw-theme-dark .mw-body p.mw-sub-title[data-mw-sub="classic"] {
            color: #f1f5f9;
            background: rgba(148, 163, 184, .08);
        }
        .mw-body h3 { font-size: 1.22rem; }
        .mw-body p { margin: 0 0 .5rem; line-height: 1.6; scroll-margin-top: calc(var(--mw-topbar-h, 96px) + 16px); text-align: justify; }
        .mw-body ul, .mw-body ol { margin: 0 0 1rem; padding-left: 1.6rem; line-height: 1.6; }
        .mw-body a { color: var(--wp-link); }
        .mw-body a:visited { color: var(--wp-link-visited); }
        .mw-body a.mw-redlink { color: var(--wp-redlink); }
        .mw-body blockquote { margin: 1rem 0; padding: .5rem 1rem; border-left: 4px solid var(--accent); background: var(--wp-bg-soft); }
        .mw-body img { max-width: 100%; height: auto; }
        .mw-body[contenteditable="true"] { outline: 2px dashed var(--accent); outline-offset: 6px; }
        .mw-body:focus { outline: none; }

        /* ---------- রেফারেন্স ---------- */
        .mw-references { margin-top: 2.4rem; border-top: 1px solid var(--wp-border-soft); padding-top: .6rem; }
        .mw-references h2 { font-family: var(--font-book); font-weight: 400; font-size: 1.4rem; border-bottom: 1px solid var(--wp-border-soft); padding-bottom: .25rem; }
        .mw-references ol { padding-left: 1.6rem; font-size: .9rem; color: var(--wp-ink); }
        .mw-references .mw-ref-note { color: var(--wp-muted); font-size: .9rem; }

        /* ---------- মোবাইল ---------- */
        .mw-menu-btn { display: none; }
        @media (max-width: 900px) {
            .mw-app { display: block; }
            .mw-sidebar { position: fixed; top: 0; left: 0; transform: translateX(-100%); transition: transform .2s; box-shadow: 2px 0 12px rgba(0,0,0,.15); }
            .mw-sidebar.open { transform: translateX(0); }
            .mw-main { margin-left: 0; }
            .mw-menu-btn { display: inline-block; }
            .mw-article { display: block; padding: 16px; }
            .mw-infobox { float: none; width: 100%; height: auto; margin: 0 0 1.2rem 0; }
            .mw-ib-notes-card { display: none; }
        }
        @media print {
            .mw-app { display: block; }
            .mw-sidebar, .mw-topbar, .mw-editor-toolbar, .mw-menu-btn { display: none !important; }
            .mw-main { margin-left: 0; }
            .mw-article { display: block; border: 0; box-shadow: none; padding: 0; }
            .mw-infobox { float: none; width: 100%; height: auto; margin: 0 0 1.2rem 0; }
        }

        /* ---------- বইয়ের ভেতরে সার্চ মডাল (Word-style Find, Replace & Go To) ---------- */
        .bs-modal { display: none; position: fixed; inset: 0; background: transparent; pointer-events: none; z-index: 1000; align-items: flex-start; justify-content: flex-end; padding: 58px 20px 16px; }
        .bs-box { pointer-events: auto; background: var(--wp-bg); width: min(520px, 94vw); max-height: 78vh; display: flex; flex-direction: column; border-radius: 8px; box-shadow: 0 12px 40px rgba(0,0,0,.28); border: 1px solid var(--wp-border); overflow: hidden; position: relative; }
        .bs-box.is-resized { max-height: none; }
        .bs-box.is-resized .bs-form, .bs-box.is-resized .bs-goto-panel.show { overflow-y: auto; min-height: 0; }
        .bs-box.is-resized .bs-results { max-height: none; flex: 1 1 auto; min-height: 0; }
        .bs-resize-handle { position: absolute; width: 14px; height: 14px; z-index: 10; touch-action: none; }
        .bs-resize-handle.nw { top: 0; left: 0; cursor: nwse-resize; }
        .bs-resize-handle.ne { top: 0; right: 0; cursor: nesw-resize; }
        .bs-resize-handle.sw { bottom: 0; left: 0; cursor: nesw-resize; }
        .bs-resize-handle.se { bottom: 0; right: 0; cursor: nwse-resize; }
        .bs-resize-handle.se::after {
            content: ''; position: absolute; right: 3px; bottom: 3px; width: 8px; height: 8px;
            border-right: 2px solid var(--wp-muted, #94a3b8); border-bottom: 2px solid var(--wp-muted, #94a3b8);
            opacity: .75; pointer-events: none;
        }
        .bs-resize-handle.sw::after {
            content: ''; position: absolute; left: 3px; bottom: 3px; width: 8px; height: 8px;
            border-left: 2px solid var(--wp-muted, #94a3b8); border-bottom: 2px solid var(--wp-muted, #94a3b8);
            opacity: .55; pointer-events: none;
        }
        @media (max-width: 640px) {
            .bs-modal { justify-content: center; padding: 48px 10px 12px; }
        }
        .bs-head { display: flex; align-items: center; justify-content: space-between; padding: 10px 16px; border-bottom: 1px solid var(--wp-border-soft); cursor: move; user-select: none; background: var(--wp-bg-soft, #f8fafc); }

        /* ---------- মোবাইল ভিউ প্রিভিউ মডাল ---------- */
        .mv-modal { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.65); z-index: 1001; align-items: center; justify-content: center; padding: 16px; }
        .mv-box { background: var(--wp-bg); border-radius: 12px; box-shadow: 0 16px 48px rgba(0,0,0,.35); display: flex; flex-direction: column; align-items: center; padding: 12px 16px 16px; max-width: 96vw; max-height: 96vh; }
        .mv-head { width: 100%; display: flex; align-items: center; justify-content: space-between; gap: 10px; padding-bottom: 10px; margin-bottom: 10px; border-bottom: 1px solid var(--wp-border-soft); }
        .mv-head h3 { margin: 0; font-size: 1rem; font-weight: 600; color: var(--wp-ink); }
        .mv-actions { display: flex; align-items: center; gap: 6px; }
        .mv-phone { width: 375px; max-width: 100%; height: min(812px, calc(100vh - 110px)); border: 10px solid #1e293b; border-radius: 28px; overflow: hidden; background: #fff; box-shadow: 0 12px 32px rgba(0,0,0,.25); }
        .mv-phone iframe { width: 100%; height: 100%; border: 0; display: block; }
        .bs-head h3 { margin: 0; font-size: 1rem; color: var(--accent); font-weight: 700; }
        .bs-close { border: 0; background: none; font-size: 22px; cursor: pointer; color: var(--wp-muted); line-height: 1; padding: 0 4px; }
        .bs-close:hover { color: var(--wp-ink); }
        .bs-tabs { display: flex; gap: 2px; padding: 8px 16px 0; background: var(--wp-bg-soft, #f8fafc); border-bottom: 1px solid var(--wp-border-soft); }
        .bs-tab { border: 1px solid transparent; border-bottom: 0; background: transparent; color: var(--wp-muted); padding: 6px 14px; font-size: 13.5px; font-weight: 600; border-radius: 6px 6px 0 0; cursor: pointer; font-family: inherit; }
        .bs-tab:hover { color: var(--wp-ink); background: rgba(0,0,0,.04); }
        .bs-tab.active { background: var(--wp-bg); color: var(--accent); border-color: var(--wp-border-soft); position: relative; top: 1px; padding-bottom: 7px; }
        .bs-form { padding: 14px 16px 12px; border-bottom: 1px solid var(--wp-border-soft); display: flex; flex-direction: column; gap: 10px; }
        .bs-row { display: flex; align-items: center; gap: 10px; }
        .bs-row label { width: 108px; flex-shrink: 0; font-size: 13.5px; color: var(--wp-ink); font-weight: 600; }
        .bs-input-wrap { flex: 1; min-width: 0; position: relative; display: flex; align-items: center; }
        .bs-input-wrap input[type="text"] { width: 100%; padding-right: 30px; }
        .bs-suggest-toggle {
            position: absolute; right: 4px; top: 50%; transform: translateY(-50%);
            border: 0; background: transparent; color: var(--wp-muted); cursor: pointer;
            width: 24px; height: 24px; border-radius: 4px; display: inline-flex;
            align-items: center; justify-content: center; font-size: 12px; line-height: 1;
        }
        .bs-suggest-toggle:hover { background: var(--wp-bg-soft, #f1f5f9); color: var(--accent); }
        .bs-suggest-list {
            display: none; position: fixed; z-index: 1008;
            background: var(--wp-bg, #fff); border: 1px solid var(--wp-border);
            border-radius: 6px; box-shadow: 0 10px 28px rgba(15, 23, 42, .2);
            max-height: 220px; overflow-y: auto; padding: 4px 0;
        }
        .bs-suggest-list.show { display: block; }
        .bs-suggest-head {
            padding: 4px 10px; font-size: 11px; font-weight: 700; color: var(--wp-muted);
            border-bottom: 1px solid var(--wp-border-soft); background: var(--wp-bg-soft, #f8fafc);
        }
        .bs-suggest-item {
            display: flex; align-items: center; justify-content: space-between; gap: 8px;
            padding: 6px 10px; cursor: pointer; font-size: 13.5px; color: var(--wp-ink);
        }
        .bs-suggest-item:hover, .bs-suggest-item.active {
            background: color-mix(in srgb, var(--accent) 12%, transparent);
            color: var(--accent);
        }
        .bs-suggest-text { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; flex: 1; min-width: 0; }
        .bs-suggest-text mark { background: #fef08a; color: #713f12; padding: 0 1px; border-radius: 2px; }
        .bs-suggest-meta {
            font-size: 11px; color: var(--wp-muted); background: var(--wp-bg-soft, #f1f5f9);
            border: 1px solid var(--wp-border-soft); border-radius: 999px;
            padding: 1px 7px; flex-shrink: 0;
        }
        .bs-row input[type="text"], .bs-row input[type="number"], .bs-row select { flex: 1; min-width: 0; padding: 7px 10px; border: 1px solid var(--wp-border); border-radius: 4px; font-size: 14px; font-family: inherit; background: var(--wp-bg); color: var(--wp-ink); }
        .bs-row input:focus, .bs-row select:focus { outline: none; border-color: var(--accent); box-shadow: 0 0 0 2px color-mix(in srgb, var(--accent) 20%, transparent); }
        .bs-actions { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; margin-top: 2px; }
        .bs-actions-right { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; margin-left: auto; }
        .bs-btn { border: 1px solid var(--wp-border); background: var(--wp-bg); color: var(--wp-ink); padding: 6px 12px; border-radius: 4px; font-size: 13px; font-weight: 600; cursor: pointer; font-family: inherit; }
        .bs-btn:hover { background: var(--wp-bg-soft, #f1f5f9); border-color: var(--accent); }
        .bs-btn.primary { border-color: var(--accent); background: var(--accent); color: #fff; }
        .bs-btn.primary:hover { filter: brightness(0.95); }
        .bs-options { display: none; gap: 16px; flex-wrap: wrap; padding: 8px 10px; background: var(--wp-bg-soft, #f8fafc); border: 1px solid var(--wp-border-soft); border-radius: 4px; font-size: 13px; }
        .bs-options.show { display: flex; }
        .bs-options label { width: auto; display: inline-flex; align-items: center; gap: 6px; font-weight: 500; cursor: pointer; }
        .bs-status { font-size: 12.5px; color: var(--accent); font-weight: 600; min-height: 18px; }
        .bs-goto-panel { display: none; flex-direction: column; gap: 12px; padding: 14px 16px 16px; }
        .bs-goto-panel.show { display: flex; }
        .bs-results { overflow-y: auto; padding: 8px 16px 16px; max-height: 24vh; }
        .bs-empty, .bs-count { color: var(--wp-muted); font-size: .9rem; margin: 8px 0; }
        .bs-result { display: block; padding: 10px; border: 1px solid var(--wp-border-soft); border-radius: 6px; margin: 8px 0; color: var(--wp-ink); }
        .bs-result:hover { border-color: var(--accent); text-decoration: none; background: var(--wp-bg-soft); }
        .bs-rtitle { display: block; font-weight: 700; margin-bottom: 4px; }
        .bs-badge { background: var(--accent); color: #fff; border-radius: 10px; padding: 1px 8px; font-size: 12px; margin-left: 6px; }
        .bs-snippet { font-size: .88rem; color: var(--wp-muted); }
        .bs-snippet mark { background: #bbf7d0; color: #14532d; padding: 0 2px; border-radius: 2px; }
        mark.mw-search-hit {
            background: #bbf7d0;
            color: #14532d;
            padding: 0 2px;
            border-radius: 3px;
            box-shadow: 0 0 0 1px #4ade80;
        }
        mark.mw-search-hit.is-current {
            background: #4ade80;
            color: #052e16;
            box-shadow: 0 0 0 2px #16a34a;
        }
        .mw-search-nav {
            display: none;
            position: fixed;
            right: 20px;
            bottom: 72px;
            z-index: 950;
            align-items: center;
            gap: 6px;
            background: var(--wp-bg, #fff);
            color: var(--wp-ink, #0f172a);
            border: 1px solid #22c55e;
            border-radius: 999px;
            padding: 6px 10px 6px 14px;
            box-shadow: 0 8px 24px rgba(15, 23, 42, .16);
            font-size: 13px;
        }
        .mw-search-nav.show { display: flex; }
        .mw-search-nav-label { max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 600; color: #15803d; }
        .mw-search-nav-count { font-variant-numeric: tabular-nums; color: #475569; font-weight: 600; }
        .mw-search-nav button {
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            color: #0f172a;
            border-radius: 999px;
            width: 28px;
            height: 28px;
            cursor: pointer;
            font-size: 12px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0;
        }
        .mw-search-nav button:hover { background: #dcfce7; border-color: #22c55e; }
        .mw-search-nav button.mw-sn-close:hover { background: #fee2e2; border-color: #ef4444; color: #b91c1c; }

        /* ---------- পাবলিক / প্রকাশিত ভিউ (পাঠকবান্ধব ও নান্দনিক) ---------- */
        .mw-read-progress {
            position: fixed; top: 0; left: 0; right: 0; height: 3px; z-index: 2000;
            background: transparent; pointer-events: none;
        }
        .mw-read-progress-bar {
            height: 100%; width: 0%;
            background: linear-gradient(90deg, var(--accent), color-mix(in srgb, var(--accent) 60%, #f59e0b));
            transition: width .08s linear;
        }
        body.mw-public {
            background: #eef1f5;
        }
        body.mw-public .mw-app {
            box-shadow: 0 8px 36px rgba(15, 23, 42, .06);
        }
        body.mw-public .mw-topbar {
            background: rgba(255, 255, 255, .98);
            gap: 6px;
            padding: 8px clamp(12px, 2.5vw, 24px);
        }
        .mw-pub-brand {
            display: flex; align-items: center; gap: 8px;
            margin-right: auto; min-width: 0;
        }
        .mw-pub-badge {
            display: inline-flex; align-items: center; gap: 4px;
            padding: 3px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 700;
            background: color-mix(in srgb, var(--accent) 12%, #ffffff);
            color: var(--accent);
            border: 1px solid color-mix(in srgb, var(--accent) 28%, #cbd5e1);
            white-space: nowrap;
        }
        .mw-pub-chapter-pill {
            font-size: 12.5px; color: var(--wp-muted); font-weight: 600;
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 220px;
        }
        .mw-reader-controls {
            display: inline-flex; align-items: center; gap: 4px;
            padding: 2px 4px; border-radius: 6px;
            background: var(--wp-bg-soft); border: 1px solid var(--wp-border-soft);
        }
        .mw-reader-btn {
            padding: 4px 8px; border: 0; border-radius: 4px; background: transparent;
            color: var(--wp-ink); font-size: 12.5px; font-weight: 700; cursor: pointer; font-family: inherit;
            transition: background-color .15s, color .15s;
        }
        .mw-reader-btn:hover { background: #e2e8f0; }
        .mw-reader-btn.active { background: var(--accent); color: #fff; }
        .mw-font-label { font-size: 11.5px; color: var(--wp-muted); padding: 0 3px; min-width: 28px; text-align: center; }

        /* পাবলিক হিরো হেডার */
        .mw-pub-hero {
            position: relative;
            margin: 0 0 22px;
            padding: 18px 22px;
            border-radius: 12px;
            background: linear-gradient(135deg, color-mix(in srgb, var(--accent) 8%, #ffffff) 0%, #f8fafc 65%, #fffdf8 100%);
            border: 1px solid color-mix(in srgb, var(--accent) 22%, #e2e8f0);
            border-left: 5px solid var(--accent);
        }
        .mw-pub-hero-meta {
            display: flex; flex-wrap: wrap; align-items: center; gap: 8px;
            margin-bottom: 8px; font-size: 12px;
        }
        .mw-pub-cat {
            padding: 2px 10px; border-radius: 999px; font-weight: 700;
            background: var(--accent); color: #fff;
        }
        .mw-pub-stat {
            color: var(--wp-muted); font-weight: 600;
            padding: 2px 8px; border-radius: 999px;
            background: rgba(255, 255, 255, .85);
            border: 1px solid var(--wp-border-soft);
        }
        .mw-pub-hero-title {
            margin: 0 0 4px;
            font-size: clamp(1.5rem, 2.5vw, 2.05rem);
            font-weight: 700; line-height: 1.28; color: #0f172a;
        }
        .mw-pub-hero-sub {
            margin: 0; font-size: .95rem; color: var(--wp-muted);
        }

        /* ফোকাস মোড (বাম সাইডবার লুকিয়ে প্রশস্ত পাঠ) */
        body.mw-public.mw-focus .mw-sidebar { display: none; }
        body.mw-public.mw-focus .mw-app { max-width: 980px; }
        body.mw-public.mw-focus .mw-menu-btn { display: inline-block; }

        /* সেপিয়া ও ডার্ক রিডিং থিম (মূল কাগজ default থাকলে প্রযোজ্য) */
        body.mw-public.mw-theme-sepia {
            --wp-bg: #fbf5e6;
            --wp-bg-soft: #f3ead3;
            --wp-ink: #3b2f22;
            --wp-muted: #6e5c49;
            --wp-border-soft: #e4d6b8;
            background: #ebe0c6;
        }
        body.mw-public.mw-theme-sepia .mw-topbar { background: rgba(251, 245, 230, .94); }
        body.mw-public.mw-theme-sepia .mw-pub-hero {
            background: linear-gradient(135deg, #f4e8cd 0%, #fbf5e6 100%);
        }
        body.mw-public.mw-theme-sepia .mw-pub-hero-title { color: #2b2116; }

        body.mw-public.mw-theme-dark {
            --wp-bg: #111827;
            --wp-bg-soft: #1f2937;
            --wp-ink: #e5e7eb;
            --wp-muted: #9ca3af;
            --wp-border: #374151;
            --wp-border-soft: #2d3748;
            --wp-link: #60a5fa;
            --wp-link-visited: #a78bfa;
            background: #0b0f19;
        }
        body.mw-public.mw-theme-dark .mw-topbar { background: rgba(17, 24, 39, .94); }
        body.mw-public.mw-theme-dark .mw-pub-hero {
            background: linear-gradient(135deg, #1e293b 0%, #111827 100%);
            border-color: #334155;
        }
        body.mw-public.mw-theme-dark .mw-pub-hero-title { color: #f9fafb; }
        body.mw-public.mw-theme-dark .mw-pub-stat { background: #1f2937; border-color: #374151; }
        body.mw-public.mw-theme-dark .mw-ib-card,
        body.mw-public.mw-theme-dark .mw-ib-author-card,
        body.mw-public.mw-theme-dark .mw-ib-colophon,
        body.mw-public.mw-theme-dark .mw-ib-notes-card {
            background: #1f2937; border-color: #374151;
        }
        body.mw-public.mw-theme-dark .mw-ib-author { background: #1e293b; }
        body.mw-public.mw-theme-dark .mw-col-head,
        body.mw-public.mw-theme-dark .mw-notes-head,
        body.mw-public.mw-theme-dark .mw-notes-footer { background: #1e293b; border-color: #374151; }
        body.mw-public.mw-theme-dark .mw-col-table th,
        body.mw-public.mw-theme-dark .mw-col-table td,
        body.mw-public.mw-theme-dark .mw-note-heading { color: #f3f4f6; border-color: #475569; }
        body.mw-public.mw-theme-dark .mw-col-logo-img { filter: invert(1); }
        body.mw-public.mw-theme-dark .mw-col-cover-credit { color: #60a5fa; }
        body.mw-public.mw-theme-dark .mw-col-typeset-credit,
        body.mw-public.mw-theme-dark .mw-col-isbn-label { color: #4ade80; }
        body.mw-public.mw-theme-dark .mw-note-item { background: #111827; border-color: #374151; }
        body.mw-public.mw-theme-dark .mw-note-text { color: #d1d5db; }
        body.mw-public.mw-theme-dark .mw-reader-btn:hover { background: #374151; }
        body.mw-public.mw-theme-dark .mw-table-wrap {
            background: #1f2937; border-color: #374151;
        }
        body.mw-public.mw-theme-dark .mw-body td,
        body.mw-public.mw-theme-dark .mw-body th {
            border-color: #374151 !important;
        }
        body.mw-public.mw-theme-dark .mw-body thead > tr > th,
        body.mw-public.mw-theme-dark .mw-body thead > tr > td,
        body.mw-public.mw-theme-dark .mw-body table > tbody > tr:first-child > td,
        body.mw-public.mw-theme-dark .mw-body table > tbody > tr:first-child > th {
            background: #1e293b !important; color: #f3f4f6; border-bottom-color: #475569 !important;
        }
        body.mw-public.mw-theme-dark .mw-body table > tbody > tr:nth-child(even):not(:first-child) {
            background: rgba(255, 255, 255, .03);
        }
        body.mw-public.mw-theme-dark .mw-body table > tbody > tr:not(:first-child):hover > td {
            background: rgba(255, 255, 255, .06);
        }
        body.mw-public.mw-theme-dark .mw-wiki-thumb {
            background: #1f2937; border-color: #374151;
        }
        body.mw-public.mw-theme-dark .mw-wiki-thumb-media {
            background: #111827; border-color: #374151;
        }
        body.mw-public.mw-theme-sepia .mw-table-wrap {
            background: #fbf5e6; border-color: #decba4;
        }
        body.mw-public.mw-theme-sepia .mw-wiki-thumb {
            background: #f5ebd4; border-color: #d8c298;
        }
        body.mw-public.mw-theme-sepia .mw-wiki-thumb-media {
            background: #fffaf0; border-color: #e4d6b8;
        }

        /* উপরে যাওয়ার ফ্লোটিং বাটন ও টোস্ট */
        .mw-backtop {
            position: fixed; right: 20px; bottom: 22px; z-index: 900;
            width: 42px; height: 42px; border-radius: 50%;
            border: 1px solid color-mix(in srgb, var(--accent) 40%, #cbd5e1);
            background: var(--accent); color: #fff; font-size: 18px; font-weight: 700;
            cursor: pointer; box-shadow: 0 6px 18px rgba(15, 23, 42, .22);
            opacity: 0; pointer-events: none; transform: translateY(10px);
            transition: opacity .2s, transform .2s;
        }
        .mw-backtop.show { opacity: 1; pointer-events: auto; transform: translateY(0); }
        .mw-toast {
            position: fixed; bottom: 24px; left: 50%; transform: translateX(-50%) translateY(16px);
            background: #0f172a; color: #fff; padding: 9px 18px; border-radius: 999px;
            font-size: 13px; font-weight: 600; z-index: 2500; opacity: 0; pointer-events: none;
            box-shadow: 0 8px 24px rgba(0,0,0,.25); transition: opacity .2s, transform .2s;
        }
        .mw-toast.show { opacity: 1; transform: translateX(-50%) translateY(0); }
        @media (max-width: 700px) {
            .mw-pub-chapter-pill { display: none; }
        }
        @media print {
            .mw-read-progress, .mw-backtop, .mw-toast { display: none !important; }
        }
    </style>
</head>
<body class="<?= $isPublicView ? 'mw-public' : '' ?>">

<div class="mw-read-progress" aria-hidden="true"><div class="mw-read-progress-bar" id="mwReadProgressBar"></div></div>

<div class="mw-app">

<!-- বাম ফিক্সড সাইডবার -->
<aside class="mw-sidebar" id="mwSidebar">
    <div class="mw-logo">
        <?php if (!empty($book['cover'])): ?>
            <img src="<?= htmlspecialchars($book['cover']) ?>" alt="লোগো">
        <?php endif; ?>
        <div class="mw-logo-text">মিথোস্কোপিডিয়া<small>মিথোলজি → থিওলজি</small></div>
    </div>
    <nav class="mw-nav">
        <a href="index.php#bookList" class="mw-back">← সব বইয়ের তালিকায় ফিরুন</a>
        <div class="mw-nav-title"><span class="mw-nav-title-main">সূচিপত্র</span> (অধ্যায়সমূহ)</div>
        <ul class="mw-toc-list">
            <?php if (!empty($toc)): ?>
                <?php foreach ($toc as $ci => $ch): ?>
                    <li class="mw-toc-chapter <?= $ci === 0 ? '' : 'collapsed' ?>">
                        <div class="mw-toc-row">
                            <button type="button" class="mw-caret" onclick="toggleSub(this)" aria-label="টগল"><?= $ci === 0 ? '▼' : '▸' ?></button>
                            <a href="#toc-chap-<?= $ci ?>" class="mw-toc-link" data-target="toc-chap-<?= $ci ?>" data-key="<?= htmlspecialchars(tocKey($ch['title'])) ?>" data-firstsub="<?= htmlspecialchars(tocKey($ch['subs'][0] ?? $ch['title'])) ?>" onclick="return scrollToToc(this)"><?= htmlspecialchars($ch['title']) ?></a>
                        </div>
                        <?php if (!empty($ch['subs'])): ?>
                            <ul class="mw-sublist">
                                <?php foreach ($ch['subs'] as $si => $sh): ?>
                                    <li><a href="#toc-sub-<?= $ci ?>-<?= $si ?>" data-target="toc-sub-<?= $ci ?>-<?= $si ?>" data-key="<?= htmlspecialchars(tocKey($sh)) ?>" onclick="return scrollToToc(this)"><?= htmlspecialchars($sh) ?></a></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            <?php else: ?>
                <?php foreach ($chapters as $index => $chap): ?>
                    <li><a href="?id=<?= $id ?>&paper=<?= $paperIdx ?>&chap=<?= $index ?>" class="mw-toc-link"><?= htmlspecialchars($chap['title']) ?></a></li>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php if (!empty($appendixToc)): ?>
                <li class="mw-toc-appendix-head">তথ্যসূত্র (References)</li>
                <?php foreach ($appendixToc as $ai => $appTitle): ?>
                    <li class="mw-toc-appendix-item<?= preg_match('/^\(?[০-৯0-9]+(?:\.[০-৯0-9]+)+\)?\s/u', $appTitle) ? ' mw-toc-appendix-sub' : '' ?>">
                        <a href="#toc-app-<?= $ai ?>" class="mw-toc-link mw-toc-appendix" data-target="toc-app-<?= $ai ?>" data-appendix="1" data-key="<?= htmlspecialchars(tocKey($appTitle)) ?>" onclick="return scrollToToc(this)"><?= htmlspecialchars($appTitle) ?></a>
                    </li>
                <?php endforeach; ?>
            <?php endif; ?>
        </ul>

        <?php if (!$isPublicView): ?>
        <form method="POST" class="mw-addchap">
            <input type="text" name="new_chap_title" placeholder="নতুন অধ্যায়ের নাম..." required>
            <button type="submit" name="add_chapter">+ অধ্যায় যুক্ত করুন</button>
        </form>
        <?php endif; ?>
    </nav>
</aside>

<!-- মূল অংশ -->
<div class="mw-main">
    <div class="mw-topbar">
        <button type="button" class="mw-tool plain mw-menu-btn" onclick="toggleReaderSidebar()">☰</button>
        <?php if (!$isPublicView): ?>
        <div class="mw-tabs">
            <button type="button" class="mw-tab" onclick="setEditMode(true, this)">✏️ সম্পাদনা করুন</button>
            <button type="button" class="mw-tab active" onclick="setEditMode(false, this)">👁 দেখুন</button>
            <a class="mw-tool primary" href="?id=<?= urlencode($id) ?>&paper=<?= urlencode($paperIdx) ?>&chap=<?= $chapIdx ?>&view=public" onclick="return goToPublicView(event, this.href)">🌐 পাবলিক ভিউ</a>
        </div>
        <?php else: ?>
        <div class="mw-pub-brand">
            <span class="mw-pub-badge">✦ প্রকাশিত সংস্করণ</span>
            <span class="mw-pub-chapter-pill"><?= htmlspecialchars($book['title']) ?></span>
        </div>
        <?php endif; ?>

        <select class="mw-select" onchange="window.location.href='?id=<?= $id ?>&chap=<?= $chapIdx ?>&paper=' + this.value + '<?= $isPublicView ? '&view=public' : '' ?>'">
            <option value="">কাগজ পরিবর্তন করুন...</option>
            <?php foreach (($book['papers'] ?? []) as $pIdx => $p): ?>
                <option value="<?= $pIdx ?>" <?= $paperIdx == $pIdx ? 'selected' : '' ?>><?= htmlspecialchars($p['name']) ?></option>
            <?php endforeach; ?>
        </select>

        <?php if (!$isPublicView): ?>
        <a href="index.php#uploadPanel" class="mw-tool primary" style="margin-right: 8px;">⬆ আপলোডে যান</a>
        <?php else: ?>
        <div class="mw-reader-controls" title="পড়ার ফন্টের আকার">
            <button type="button" class="mw-reader-btn" onclick="adjustReaderFont(-1)" aria-label="ফন্ট ছোট করুন">অ-</button>
            <span class="mw-font-label" id="mwFontLabel">১৮</span>
            <button type="button" class="mw-reader-btn" onclick="adjustReaderFont(1)" aria-label="ফন্ট বড় করুন">অ+</button>
        </div>
        <div class="mw-reader-controls" title="পড়ার থিম">
            <button type="button" class="mw-reader-btn active" data-theme-btn="day" onclick="setReaderTheme('day')">☀️</button>
            <button type="button" class="mw-reader-btn" data-theme-btn="sepia" onclick="setReaderTheme('sepia')">📜</button>
            <button type="button" class="mw-reader-btn" data-theme-btn="dark" onclick="setReaderTheme('dark')">🌙</button>
        </div>
        <button type="button" class="mw-tool" id="mwFocusBtn" onclick="toggleFocusMode()" title="মনোযোগী পাঠ (সাইডবার লুকান)">📖 ফোকাস</button>
        <?php endif; ?>

        <div style="display:flex; gap:6px; align-items:center;">
            <select id="voiceSelector" class="mw-select" aria-label="কণ্ঠ নির্বাচন">
                <optgroup label="👩 নারী কণ্ঠসমূহ (Female Voices)">
                    <option value="f1">১. নারী কণ্ঠ - সুমধুর (স্বাভাবিক)</option>
                    <option value="f2">২. নারী কণ্ঠ - স্নিগ্ধ ও ধীরস্থির</option>
                    <option value="f3">৩. নারী কণ্ঠ - স্পষ্ট ও প্রাণবন্ত</option>
                    <option value="f4">৪. নারী কণ্ঠ - কোমল ও মায়াবী</option>
                    <option value="f5">৫. নারী কণ্ঠ - গম্ভীর ও আবৃত্তিমূলক</option>
                </optgroup>
                <optgroup label="👨 পুরুষ কণ্ঠসমূহ (Male Voices)">
                    <option value="m1">১. পুরুষ কণ্ঠ - ভরাট ও গম্ভীর</option>
                    <option value="m2">২. পুরুষ কণ্ঠ - স্বাভাবিক ও স্পষ্ট</option>
                    <option value="m3">৩. পুরুষ কণ্ঠ - ধীরস্থির ও শান্ত</option>
                    <option value="m4">৪. পুরুষ কণ্ঠ - দীপ্ত ও প্রাণবন্ত</option>
                    <option value="m5">৫. পুরুষ কণ্ঠ - প্রবীণ ও দার্শনিক</option>
                </optgroup>
            </select>
            <button type="button" class="mw-tool primary" onclick="startReadingBook()">🔊 শুনুন</button>
            <button type="button" class="mw-tool danger" onclick="stopReadingBook()">⏹ বন্ধ</button>
        </div>

        <?php if (!$isPublicView): ?>
        <button type="button" class="mw-tool primary" onclick="savePage()">💾 সেভ করুন</button>
        <?php endif; ?>
        <button type="button" class="mw-tool" onclick="window.print()">🖨️ প্রিন্ট / PDF</button>
        <?php if ($isPublicView): ?>
        <a class="mw-tool" href="?id=<?= $id ?>&paper=<?= $paperIdx ?>&chap=<?= $chapIdx ?>&download=1">⬇️ ডাউনলোড<?= $fullAccess ? '' : ' (আনলক অংশ)' ?></a>
        <?php endif; ?>
        <button type="button" class="mw-tool" onclick="openBookSearch()">🔍 বইয়ের ভিতরে খুঁজুন</button>
        <?php if (!$isPublicView): ?>
        <button type="button" class="mw-tool" onclick="openMobilePreview()">📱 মোবাইলে দেখুন</button>
        <?php else: ?>
        <button type="button" class="mw-tool" onclick="copyPublicLink()">🔗 লিংক কপি</button>
        <?php if ($isAdminUser): ?>
        <a class="mw-tool" href="?id=<?= urlencode($id) ?>&paper=<?= urlencode($paperIdx) ?>&chap=<?= $chapIdx ?>" style="display: none;">✏️ এডিটর</a>
        <?php endif; ?>
        <?php endif; ?>
    </div>

    <?php if (!$isPublicView): ?>
    <div class="mw-editor-toolbar" id="mwEditorToolbar" role="toolbar" aria-label="সম্পাদনা টুলবার">
        <div class="mw-tb-group">
            <button type="button" class="mw-tb-btn" onmousedown="event.preventDefault()" onclick="execEd('undo')" title="পূর্বাবস্থা (Ctrl+Z)">↶</button>
            <button type="button" class="mw-tb-btn" onmousedown="event.preventDefault()" onclick="execEd('redo')" title="পুনরায় (Ctrl+Y)">↷</button>
        </div>
        <span class="mw-tb-sep"></span>

        <div class="mw-tb-group">
            <select class="mw-tb-select" id="edFormatBlock" onchange="execEdBlock(this.value)" title="শিরোনাম ও অনুচ্ছেদ">
                <option value="p">সাধারণ লেখা</option>
                <option value="h1">শিরোনাম ১ (H1)</option>
                <option value="h2">শিরোনাম ২ (H2)</option>
                <option value="h3">শিরোনাম ৩ (H3)</option>
                <option value="h4">শিরোনাম ৪ (H4)</option>
                <option value="blockquote">উদ্ধৃতি</option>
                <option value="pre">কোড ব্লক</option>
            </select>

            <select class="mw-tb-select" id="edFontSize" onchange="applyFontSize(this.value)" title="অক্ষরের আকার">
                <option value="">আকার</option>
                <option value="12">12 px</option>
                <option value="14">14 px</option>
                <option value="16">16 px</option>
                <option value="18">18 px</option>
                <option value="20">20 px</option>
                <option value="22">22 px</option>
                <option value="24">24 px</option>
                <option value="28">28 px</option>
                <option value="32">32 px</option>
                <option value="36">36 px</option>
                <option value="42">42 px</option>
                <option value="48">48 px</option>
                <option value="60">60 px</option>
                <option value="72">72 px</option>
            </select>

            <button type="button" class="mw-tb-btn" onmousedown="event.preventDefault()" onclick="stepFontSize(2)" title="অক্ষর বড় করুন"><b>অ+</b></button>
            <button type="button" class="mw-tb-btn" onmousedown="event.preventDefault()" onclick="stepFontSize(-2)" title="অক্ষর ছোট করুন">অ-</button>
        </div>
        <span class="mw-tb-sep"></span>

        <div class="mw-tb-group">
            <button type="button" class="mw-tb-btn" data-cmd="bold" onmousedown="event.preventDefault()" onclick="execEd('bold')" title="মোটা (Ctrl+B)"><b>B</b></button>
            <button type="button" class="mw-tb-btn" data-cmd="italic" onmousedown="event.preventDefault()" onclick="execEd('italic')" title="বাঁকা (Ctrl+I)"><i>I</i></button>
            <button type="button" class="mw-tb-btn" data-cmd="underline" onmousedown="event.preventDefault()" onclick="execEd('underline')" title="নিচে দাগ (Ctrl+U)"><u>U</u></button>
            <button type="button" class="mw-tb-btn" data-cmd="strikeThrough" onmousedown="event.preventDefault()" onclick="execEd('strikeThrough')" title="কাটা দাগ"><s>S</s></button>
            <button type="button" class="mw-tb-btn" data-cmd="subscript" onmousedown="event.preventDefault()" onclick="execEd('subscript')" title="সাবস্ক্রিপ্ট">X<sub>2</sub></button>
            <button type="button" class="mw-tb-btn" data-cmd="superscript" onmousedown="event.preventDefault()" onclick="execEd('superscript')" title="সুপারস্ক্রিপ্ট">X<sup>2</sup></button>
        </div>
        <span class="mw-tb-sep"></span>

        <div class="mw-tb-group">
            <label class="mw-tb-color-btn" title="লেখার রঙ">
                <span>A</span>
                <span class="mw-tb-color-bar" id="edForeColorBar" style="background:#0f172a;"></span>
                <input type="color" id="edForeColor" value="#0f172a" oninput="applyTextColor(this.value)" onchange="applyTextColor(this.value)">
            </label>
            <label class="mw-tb-color-btn" title="হাইলাইট / ব্যাকগ্রাউন্ড রঙ">
                <span>🖍</span>
                <span class="mw-tb-color-bar" id="edBackColorBar" style="background:#fef08a;"></span>
                <input type="color" id="edBackColor" value="#fef08a" oninput="applyBackColor(this.value)" onchange="applyBackColor(this.value)">
            </label>
        </div>
        <span class="mw-tb-sep"></span>

        <div class="mw-tb-group">
            <button type="button" class="mw-tb-btn" data-cmd="justifyLeft" onmousedown="event.preventDefault()" onclick="execEd('justifyLeft')" title="বামে সাজান">⫷</button>
            <button type="button" class="mw-tb-btn" data-cmd="justifyCenter" onmousedown="event.preventDefault()" onclick="execEd('justifyCenter')" title="মাঝখানে সাজান">⫸</button>
            <button type="button" class="mw-tb-btn" data-cmd="justifyRight" onmousedown="event.preventDefault()" onclick="execEd('justifyRight')" title="ডানে সাজান">⫹</button>
            <button type="button" class="mw-tb-btn" data-cmd="justifyFull" onmousedown="event.preventDefault()" onclick="execEd('justifyFull')" title="উভয় দিকে সমান">☰</button>
        </div>
        <span class="mw-tb-sep"></span>

        <div class="mw-tb-group">
            <button type="button" class="mw-tb-btn" data-cmd="insertUnorderedList" onmousedown="event.preventDefault()" onclick="execEd('insertUnorderedList')" title="বুলেট তালিকা">•≡</button>
            <button type="button" class="mw-tb-btn" data-cmd="insertOrderedList" onmousedown="event.preventDefault()" onclick="execEd('insertOrderedList')" title="নম্বর তালিকা">1≡</button>
            <button type="button" class="mw-tb-btn" onmousedown="event.preventDefault()" onclick="execEd('outdent')" title="ইন্ডেন্ট কমান">⇤</button>
            <button type="button" class="mw-tb-btn" onmousedown="event.preventDefault()" onclick="execEd('indent')" title="ইন্ডেন্ট বাড়ান">⇥</button>
        </div>
        <span class="mw-tb-sep"></span>

        <div class="mw-tb-group">
            <button type="button" class="mw-tb-btn" onmousedown="event.preventDefault()" onclick="insertEdLink()" title="লিংক যুক্ত করুন">🔗</button>
            <button type="button" class="mw-tb-btn" onmousedown="event.preventDefault()" onclick="execEd('unlink')" title="লিংক সরান">⛓️‍💥</button>
            <button type="button" class="mw-tb-btn" onmousedown="event.preventDefault()" onclick="insertEdImage()" title="ছবি যুক্ত করুন">🖼️</button>
            <div class="mw-tbl-dd" id="mwTblDd">
                <button type="button" class="mw-tb-btn" id="mwTblBtn" onmousedown="event.preventDefault(); saveEditorSelection();" onclick="toggleTableMenu(event)" title="টেবিল (Word-এর মতো)" aria-haspopup="true" aria-expanded="false">⊞ <span class="mw-tbl-caret">▾</span></button>
                <div class="mw-tbl-menu" id="mwTblMenu" role="menu" onmousedown="if (!event.target.closest('input, textarea, select, label')) event.preventDefault()">
                    <div class="mw-tbl-menu-title" id="mwTblGridLabel">টেবিল যুক্ত করুন</div>
                    <div class="mw-tbl-grid" id="mwTblGrid"></div>
                    <div class="mw-tbl-sep"></div>
                    <button type="button" class="mw-tbl-item" onclick="openTableDialog('insert')"><span class="mw-tbl-ic">▦</span>টেবিল যুক্ত করুন...</button>
                    <button type="button" class="mw-tbl-item" onclick="openTableDialog('convert')"><span class="mw-tbl-ic">⇄</span>লেখাকে টেবিলে রূপান্তর...</button>
                    <button type="button" class="mw-tbl-item" onclick="openTableDialog('paste')"><span class="mw-tbl-ic" style="color:#16a34a;">X</span>Excel / স্প্রেডশিট থেকে পেস্ট...</button>
                    <div class="mw-tbl-item mw-tbl-has-sub" tabindex="0"><span class="mw-tbl-ic">▤</span>দ্রুত টেবিল (Quick Tables)<span class="mw-tbl-arrow">▸</span>
                        <div class="mw-tbl-sub">
                            <div class="mw-tbl-menu-title">বিল্ট-ইন</div>
                            <button type="button" class="mw-tbl-item" onclick="insertQuickTable('simple')">সাধারণ টেবিল (শিরোনামসহ)</button>
                            <button type="button" class="mw-tbl-item" onclick="insertQuickTable('striped')">ডোরাকাটা তালিকা</button>
                            <button type="button" class="mw-tbl-item" onclick="insertQuickTable('keyvalue')">দুই কলাম (বিষয় — বিবরণ)</button>
                            <button type="button" class="mw-tbl-item" onclick="insertQuickTable('matrix')">ম্যাট্রিক্স</button>
                            <button type="button" class="mw-tbl-item" onclick="insertQuickTable('numbered')">ক্রমিক নম্বরসহ তালিকা</button>
                            <button type="button" class="mw-tbl-item" onclick="insertQuickTable('calendar')">ক্যালেন্ডার</button>
                            <button type="button" class="mw-tbl-item" onclick="insertQuickTable('tabular')">সারণি (মোট সারিসহ)</button>
                        </div>
                    </div>
                    <div class="mw-tbl-sep"></div>
                    <div class="mw-tbl-menu-title">কার্সর যে টেবিলে আছে</div>
                    <button type="button" class="mw-tbl-item" onclick="tableAction('fix')"><span class="mw-tbl-ic">🛠</span>ভাঙা টেবিল ঠিক করুন</button>
                    <div class="mw-tbl-row2">
                        <button type="button" class="mw-tbl-item" onclick="tableAction('rowAbove')">↑ সারি উপরে</button>
                        <button type="button" class="mw-tbl-item" onclick="tableAction('rowBelow')">↓ সারি নিচে</button>
                        <button type="button" class="mw-tbl-item" onclick="tableAction('colLeft')">← কলাম বামে</button>
                        <button type="button" class="mw-tbl-item" onclick="tableAction('colRight')">→ কলাম ডানে</button>
                        <button type="button" class="mw-tbl-item" onclick="tableAction('delRow')">✕ সারি মুছুন</button>
                        <button type="button" class="mw-tbl-item" onclick="tableAction('delCol')">✕ কলাম মুছুন</button>
                    </div>
                    <button type="button" class="mw-tbl-item" onclick="tableAction('toText')"><span class="mw-tbl-ic">⇆</span>টেবিলকে লেখায় রূপান্তর</button>
                    <button type="button" class="mw-tbl-item mw-tbl-danger" onclick="tableAction('delTable')"><span class="mw-tbl-ic">🗑</span>পুরো টেবিল মুছুন</button>
                </div>
            </div>
            <button type="button" class="mw-tb-btn" onmousedown="event.preventDefault()" onclick="execEd('insertHorizontalRule')" title="অনুভূমিক রেখা">―</button>
            <button type="button" class="mw-tb-btn" onmousedown="event.preventDefault()" onclick="execEd('removeFormat')" title="ফরম্যাটিং মুছুন">🧹</button>
        </div>
        <span class="mw-tb-sep"></span>

        <div class="mw-tb-group">
            <button type="button" class="mw-tb-btn" id="edCopyDesignBtn" onmousedown="event.preventDefault()" onclick="copyEdDesign()" title="সিলেক্ট করা লেখার ডিজাইন কপি করুন (রঙ, সাইজ বা উপশিরোনাম ডিজাইন)">🖌️ <span class="mw-tb-btn-text">ডিজাইন কপি</span></button>
            <button type="button" class="mw-tb-btn" id="edPasteDesignBtn" onmousedown="event.preventDefault()" onclick="pasteEdDesign()" title="কপি করা ডিজাইন সিলেক্ট করা লেখায় বসান" disabled>🎨 <span class="mw-tb-btn-text">ডিজাইন পেস্ট</span></button>
            <button type="button" class="mw-tb-btn" id="edDeleteDesignBtn" onmousedown="event.preventDefault()" onclick="deleteEdDesign()" title="সিলেক্ট করা লেখার অপ্রয়োজনীয় ডিজাইন ডিলিট করে প্লেন (আপলোডের মতো সাধারণ) করুন">🗑️ <span class="mw-tb-btn-text">ডিজাইন ডিলিট</span></button>
            <button type="button" class="mw-tb-btn" id="edUndoDesignBtn" onmousedown="event.preventDefault()" onclick="undoEdDesign()" title="ডিজাইন পূর্বাবস্থায় ফেরান" disabled>↶ <span class="mw-tb-btn-text">ডিজাইন আনডো</span></button>
            <button type="button" class="mw-tb-btn" id="edRedoDesignBtn" onmousedown="event.preventDefault()" onclick="redoEdDesign()" title="ডিজাইন পুনরায় প্রয়োগ করুন" disabled>↷ <span class="mw-tb-btn-text">ডিজাইন রিডো</span></button>
            <select class="mw-tb-select" id="edDesignPreset" onchange="applyDesignPreset(this.value)" title="পছন্দের উপশিরোনাম ডিজাইন সরাসরি প্রয়োগ করুন">
                <option value="">✨ পছন্দের ডিজাইন...</option>
                <option value="1">মূল রঙিন উপশিরোনাম</option>
                <option value="teal">নীল-সবুজ নান্দনিক</option>
                <option value="gold">রাজকীয় সোনালি</option>
                <option value="purple">বেগুনি-গোলাপি</option>
                <option value="banner">গাঢ় ব্যানার</option>
                <option value="classic">ক্লাসিক বর্ডার</option>
                <option value="none">সাধারণ লেখা (ডিজাইন সরান)</option>
            </select>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!$fullAccess): ?>
    <div class="mw-paypanel">
        <h3>টাকা পরিশোধ ও আনলক</h3>
        <p>বইয়ের মূল্য: <b><?= htmlspecialchars($book['price']) ?></b> · জমা: <b><?= (int)$paidAmount ?> ৳</b> · আনলক: <b><?= round($paidFraction * 100) ?>%</b><?= $pendingCount ? ' · যাচাইাধীন: ' . $pendingCount . 'টি' : '' ?></p>
        <form method="POST" class="mw-payform">
            <input type="hidden" name="action" value="pay">
            <select name="method" id="payMethod" onchange="payMethodChange()">
                <?php foreach (payMethods() as $m): ?>
                    <option value="<?= htmlspecialchars($m['key']) ?>"><?= htmlspecialchars($m['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="number" name="amount" min="1" step="1" value="<?= (int)$paidAmount ?: '' ?>" placeholder="পরিমাণ (৳)" required>
            <input type="text" name="name" placeholder="আপনার নাম">
            <input type="text" name="contact" placeholder="মোবাইল/ইমেইল">
            <input type="text" name="trxid" id="payTrx" placeholder="ট্রানজেকশন আইডি (TrxID)">
            <button type="submit" class="mw-tool primary">জমা দিন</button>
        </form>
        <div id="payTargets">
            <?php foreach (payMethods() as $m): ?>
                <p class="mw-paytarget" data-key="<?= htmlspecialchars($m['key']) ?>"<?= $m['key'] === 'bkash' ? '' : ' style="display:none"' ?>>
                    <b><?= htmlspecialchars($m['name']) ?></b>: <?= htmlspecialchars($m['target'] !== '' ? $m['target'] : $m['note']) ?> — <span><?= htmlspecialchars($m['note']) ?></span>
                </p>
            <?php endforeach; ?>
        </div>
        <p class="mw-paynote">যে যতটুকু টাকা দিবেন, ততটুকুই পড়তে ও ডাউনলোড করতে পারবেন। ম্যানুয়াল পেমেন্টে অ্যাডমিন যাচাই করলে আনলক হবে; ট্রাস্টে তাৎক্ষণিক।</p>
    </div>
    <script>
    function payMethodChange() {
        var k = document.getElementById('payMethod').value;
        document.querySelectorAll('.mw-paytarget').forEach(function (p) {
            p.style.display = (p.getAttribute('data-key') === k) ? 'block' : 'none';
        });
        document.getElementById('payTrx').style.display = (k === 'trust') ? 'none' : 'inline-block';
    }
    </script>
    <?php endif; ?>

    <div class="mw-content-wrap">
        <article class="mw-article">
            <!-- ডান পাশের ইনফোবক্স (৩য় কলাম — float: right, তাই মূল লেখার আগে থাকবে) -->
            <aside class="mw-infobox">
                <!-- ১. প্রচ্ছদের বক্স -->
                <div class="mw-ib-card mw-ib-cover-card">
                    <div class="mw-ib-title"><?= htmlspecialchars($book['title']) ?></div>
                    <?php if (!empty($book['cover'])): ?>
                        <div class="mw-ib-cover"><img src="<?= htmlspecialchars($book['cover']) ?>" alt="প্রচ্ছদ"></div>
                    <?php endif; ?>
                </div>

                <!-- ২. লেখকের বক্স (প্রচ্ছদের বক্স থেকে আলাদা ও গোল কোনা) -->
                <div class="mw-ib-card mw-ib-author-card">
                    <div class="mw-ib-author">
                        <?php if (!empty($book['author_img'])): ?>
                            <img src="<?= htmlspecialchars($book['author_img']) ?>" alt="লেখক">
                        <?php endif; ?>
                        <div>
                            <div class="mw-ib-label">লেখক</div>
                            <div class="mw-ib-name"><?= htmlspecialchars($book['author']) ?></div>
                        </div>
                    </div>
                    <table class="mw-ib-table">
                        <tr><th>ক্যাটাগরি</th><td><?= htmlspecialchars($book['category']) ?></td></tr>
                        <tr><th>পৃষ্ঠা</th><td><?= htmlspecialchars($book['pages']) ?></td></tr>
                        <tr><th>মূল্য</th><td><?= htmlspecialchars($book['price']) ?></td></tr>
                        <tr><th>অ্যাক্সেস</th><td><?= htmlspecialchars($book['access']) ?></td></tr>
                    </table>
                </div>

                <!-- ৩. গ্রন্থপরিচিতি ও প্রকাশনা বক্স -->
                <?php if (!empty($book['colophon']) && is_array($book['colophon'])):
                    $col = $book['colophon'];
                    $colLogo = !empty($col['logo']) ? $col['logo'] : 'uploads/books/samachar_logo.png';
                    $colTitle = !empty($col['book_title']) ? $col['book_title'] : ($book['title'] ?? '');
                    if (!empty($volInfo['is_series']) && !empty($volInfo['volume']) && !preg_match('/\(\s*[১-৮1-8]\s*(?:ম|য়|র্থ|ষ্ঠ)?\s*খ[ণ্ডন্ড]\s*\)/u', $colTitle)) {
                        $colTitle = seriesFormatTitleWithVolume($colTitle, $volInfo['volume']);
                    }
                    $colAuthor = !empty($col['author']) ? $col['author'] : ($book['author'] ?? '');
                    $colPublisher = $col['publisher'] ?? '';
                    $colHouse = $col['publishing_house'] ?? '';
                    $colAddress = $col['address'] ?? '';
                    $colPhones = is_array($col['phones'] ?? null) ? array_filter($col['phones']) : [];
                    $colEditions = is_array($col['editions'] ?? null) ? $col['editions'] : [];
                    $colCredits = is_array($col['credits'] ?? null) ? $col['credits'] : [];
                    $colDistributors = is_array($col['distributors'] ?? null) ? $col['distributors'] : [];
                    $colPriceBdt = !empty($col['price_bdt']) ? $col['price_bdt'] : ($book['price'] ?? '');
                    $colPriceUsd = $col['price_usd'] ?? '';
                    $colIsbn = $col['isbn'] ?? '';

                    // ক্রেডিটগুলোকে লেবেল অনুযায়ী সাজিয়ে নেওয়া
                    $copyrightVal = '';
                    $coverCreditVal = '';
                    $typesetParts = [];
                    $printVal = '';
                    $extraCredits = [];
                    foreach ($colCredits as $cr) {
                        $lbl = trim((string)($cr['label'] ?? ''));
                        $val = trim((string)($cr['value'] ?? ''));
                        if ($val === '') continue;
                        if ($lbl === 'গ্রন্থস্বত্ব') $copyrightVal = $val;
                        elseif ($lbl === 'প্রচ্ছদ') $coverCreditVal = $val;
                        elseif ($lbl === 'বর্ণবিন্যাস' || $lbl === 'কম্পিউটার সেকশন') $typesetParts[] = ($lbl === 'কম্পিউটার সেকশন' ? 'কম্পিউটার সেকশন ' . $val : $val);
                        elseif ($lbl === 'মুদ্রণ') $printVal = $val;
                        else $extraCredits[] = ['label' => $lbl, 'value' => $val];
                    }
                ?>
                <div class="mw-ib-card mw-ib-colophon">
                    <div class="mw-col-head">
                        <div class="mw-col-ornament">✦ গ্রন্থপরিচিতি ও প্রকাশনা ✦</div>
                    </div>

                    <div class="mw-col-body">
                        <table class="mw-col-table">
                            <?php if ($colLogo !== ''): ?>
                            <tr>
                                <th></th>
                                <td><img src="<?= htmlspecialchars($colLogo) ?>" alt="<?= htmlspecialchars($colHouse !== '' ? $colHouse : 'প্রকাশনা') ?> লোগো" class="mw-col-logo-img"></td>
                            </tr>
                            <?php endif; ?>
                            <?php if ($colTitle !== ''): ?>
                            <tr>
                                <th></th>
                                <td><strong><?= htmlspecialchars($colTitle) ?></strong></td>
                            </tr>
                            <?php endif; ?>
                            <?php if ($colAuthor !== ''): ?>
                            <tr>
                                <th>লেখক</th>
                                <td><?= htmlspecialchars($colAuthor) ?></td>
                            </tr>
                            <?php endif; ?>
                            <?php if ($colPublisher !== '' || $colHouse !== '' || $colAddress !== ''): ?>
                            <tr>
                                <th>প্রকাশক</th>
                                <td><?= implode('<br>', array_map('htmlspecialchars', array_filter([$colPublisher, $colHouse, $colAddress]))) ?></td>
                            </tr>
                            <?php endif; ?>
                            <?php if (!empty($colPhones)): ?>
                            <tr>
                                <th>ফোন</th>
                                <td><?= htmlspecialchars(implode(' ', $colPhones)) ?></td>
                            </tr>
                            <?php endif; ?>
                            <?php if (!empty($colEditions)): ?>
                            <tr>
                                <th>প্রকাশকাল</th>
                                <td>
                                    <?php
                                    $edLines = [];
                                    foreach ($colEditions as $ed) {
                                        $lineParts = array_filter([trim((string)($ed['label'] ?? '')), trim((string)($ed['date'] ?? ''))]);
                                        $lineStr = htmlspecialchars(implode(', ', $lineParts));
                                        $noteStr = trim((string)($ed['note'] ?? ''));
                                        if ($lineStr !== '') $edLines[] = $lineStr;
                                        if ($noteStr !== '') $edLines[] = htmlspecialchars($noteStr);
                                    }
                                    echo implode('<br>', $edLines);
                                    ?>
                                </td>
                            </tr>
                            <?php endif; ?>
                            <?php if ($copyrightVal !== ''): ?>
                            <tr>
                                <th>গ্রন্থস্বত্ব</th>
                                <td><?= htmlspecialchars($copyrightVal) ?></td>
                            </tr>
                            <?php endif; ?>
                            <?php if ($coverCreditVal !== ''): ?>
                            <tr>
                                <th>প্রচ্ছদ</th>
                                <td><span class="mw-col-cover-credit"><?= htmlspecialchars($coverCreditVal) ?></span></td>
                            </tr>
                            <?php endif; ?>
                            <?php if (!empty($typesetParts)): ?>
                            <tr>
                                <th>বর্ণবিন্যাস</th>
                                <td><span class="mw-col-typeset-credit"><?= implode('<br>', array_map('htmlspecialchars', $typesetParts)) ?></span></td>
                            </tr>
                            <?php endif; ?>
                            <?php if (!empty($colDistributors)): ?>
                            <tr>
                                <th>পরিবেশক</th>
                                <td>
                                    <?php
                                    $distLines = [];
                                    foreach ($colDistributors as $dist) {
                                        $dLbl = trim((string)($dist['label'] ?? ''));
                                        $dVal = trim((string)($dist['value'] ?? ''));
                                        if ($dVal === '') continue;
                                        $distLines[] = htmlspecialchars($dLbl === 'পরিবেশক' ? $dVal : ($dLbl . ' ' . $dVal));
                                    }
                                    echo implode('<br>', $distLines);
                                    ?>
                                </td>
                            </tr>
                            <?php endif; ?>
                            <?php if ($printVal !== ''): ?>
                            <tr>
                                <th>মুদ্রণ</th>
                                <td><?= htmlspecialchars($printVal) ?></td>
                            </tr>
                            <?php endif; ?>
                            <?php foreach ($extraCredits as $ec): ?>
                            <tr>
                                <th><?= htmlspecialchars($ec['label']) ?></th>
                                <td><?= htmlspecialchars($ec['value']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if ($colPriceBdt !== '' || $colPriceUsd !== '' || $colIsbn !== ''): ?>
                            <tr>
                                <th>মূল্য</th>
                                <td>
                                    <?php
                                    $priceLines = [];
                                    if ($colPriceBdt !== '') $priceLines[] = htmlspecialchars($colPriceBdt);
                                    if ($colPriceUsd !== '') $priceLines[] = htmlspecialchars($colPriceUsd);
                                    if ($colIsbn !== '') $priceLines[] = '<span class="mw-col-isbn-label">ISBN</span> : ' . htmlspecialchars($colIsbn);
                                    echo implode('<br>', $priceLines);
                                    ?>
                                </td>
                            </tr>
                            <?php endif; ?>
                        </table>
                    </div>
                </div>
                <?php endif; ?>

                <!-- ৪. গুরুত্বপূর্ণ টীকা, নোট, ব্যাখ্যা ও সূত্রতথ্য বক্স (নিচ পর্যন্ত বিস্তৃত) -->
                <div class="mw-ib-card mw-ib-notes-card">
                    <div class="mw-notes-head">
                        <span class="mw-notes-title">✦ গুরুত্বপূর্ণ টীকা, নোট, ব্যাখ্যা ও সূত্রতথ্য</span>
                        <span class="mw-notes-count"><?= toBengaliNum(count($bookNotes)) ?></span>
                    </div>
                    <div class="mw-notes-body">
                        <?php if (!empty($bookNotes)): ?>
                            <?php foreach ($bookNotes as $ni => $bn):
                                $cls = $bn['type'] === 'ব্যাখ্যা' ? 'is-byakhya' : ($bn['type'] === 'নোট' ? 'is-note' : ($bn['type'] === 'সূত্রতথ্য' ? 'is-sutra' : 'is-tika'));
                            ?>
                                <div class="mw-note-item <?= $cls ?>" data-anchor="<?= htmlspecialchars($bn['anchor'] ?? '') ?>" data-needle="<?= htmlspecialchars($bn['needle']) ?>" onclick="scrollToNote(this)" title="মূল বইয়ে দেখতে ক্লিক করুন">
                                    <div class="mw-note-meta">
                                        <span class="mw-note-badge"><?= htmlspecialchars($bn['label'] ?? $bn['type']) ?></span>
                                        <?php if (!empty($bn['title']) && $bn['title'] !== ($bn['label'] ?? '')): ?>
                                            <span class="mw-note-heading"><?= htmlspecialchars($bn['title']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="mw-note-text"><?= renderNoteBodyWithCites($bn['body'], $citeMap) ?></div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="mw-notes-empty">এই অধ্যায়ে আলাদা কোনো টীকা, নোট, ব্যাখ্যা বা সূত্রতথ্য চিহ্নিত হয়নি।</div>
                        <?php endif; ?>
                    </div>
                    <div class="mw-notes-footer">✦ টীকা, নোট, ব্যাখ্যা ও সূত্রতথ্য সমাপ্ত ✦</div>
                </div>
            </aside>

            <div class="mw-article-main">
                <header class="mw-pub-hero">
                    <div class="mw-pub-hero-meta">
                        <span class="mw-pub-cat"><?= htmlspecialchars($book['category'] ?? 'গ্রন্থ') ?></span>
                        <?php if (!empty($volInfo['is_series']) && !empty($volInfo['volume'])): ?>
                            <span class="mw-pub-stat">📚 খণ্ড <?= htmlspecialchars($volInfo['volume_bn']) ?> / <?= htmlspecialchars($volInfo['total_bn']) ?> (<?= htmlspecialchars($volInfo['label']) ?>)</span>
                        <?php endif; ?>
                        <?php if (!empty($book['pages'])): ?>
                            <span class="mw-pub-stat">📄 <?= htmlspecialchars($book['pages']) ?></span>
                        <?php endif; ?>
                        <span class="mw-pub-stat">⏱️ পাঠকাল: ~<?= toBengaliNum($readMinutes) ?> মিনিট</span>
                        <?php if (!empty($bookNotes)): ?>
                            <span class="mw-pub-stat">✦ টীকা ও নোট: <?= toBengaliNum(count($bookNotes)) ?>টি</span>
                        <?php endif; ?>
                        <span class="mw-pub-stat">📜 <?= htmlspecialchars($currentPaperName) ?></span>
                    </div>
                    <h1 class="mw-pub-hero-title"><?= htmlspecialchars($book['title']) ?></h1>
                    <p class="mw-pub-hero-sub">লেখক: <b><?= htmlspecialchars($book['author'] ?? '') ?></b><?php if (!empty($currentChapter['title']) && $currentChapter['title'] !== ($book['title'] ?? '')): ?> · <?= htmlspecialchars($currentChapter['title']) ?><?php endif; ?></p>
                </header>
                <div class="mw-body <?= $paperIdx !== 'default' ? 'papered' : '' ?>" id="editableContent" contenteditable="false" spellcheck="false">
                    <?= $isHtml ? $bodyHtml : nl2br($bodyHtml) ?>
                </div>

                <!-- তথ্যসূত্র -->
                <div class="mw-references">
                    <h2>তথ্যসূত্র</h2>
                    <?php if (!empty($references)): ?>
                        <ol>
                            <?php foreach ($references as $ref): ?>
                                <li><?= htmlspecialchars($ref) ?></li>
                            <?php endforeach; ?>
                        </ol>
                    <?php else: ?>
                        <p class="mw-ref-note">এই অধ্যায়ের জন্য এখনো কোনো তথ্যসূত্র যুক্ত করা হয়নি।</p>
                    <?php endif; ?>
                </div>
            </div>
        </article>
    </div>
</div>
</div>

<?php if ($isAdminUser): ?>
<!-- এডিট সেভ করার গোপন ফর্ম -->
<form id="saveForm" method="POST" style="display:none;">
    <input type="hidden" name="save_edit" value="1">
    <input type="hidden" name="edited_title" id="hiddenTitle">
    <input type="hidden" name="edited_content" id="hiddenContent">
    <input type="hidden" name="redirect_public" id="hiddenRedirectPublic" value="<?= $isPublicView ? '1' : '0' ?>">
</form>
<?php endif; ?>

<!-- বইয়ের ভেতরে সার্চ মডাল (Word-style Find, Replace & Go To) -->
<div class="bs-modal" id="bookSearchModal">
    <div class="bs-box" id="bsModalBox">
        <div class="bs-head" id="bsModalHeader">
            <h3>খুঁজুন ও পরিবর্তন করুন (Find and Replace)</h3>
            <button type="button" class="bs-close" onclick="closeBookSearch()" title="বন্ধ করুন">&times;</button>
        </div>
        <div class="bs-tabs" role="tablist">
            <button type="button" class="bs-tab active" id="bsTabFind" role="tab" onclick="switchSearchTab('find')">খুঁজুন (Find)</button>
            <?php if (!$isPublicView): ?>
            <button type="button" class="bs-tab" id="bsTabReplace" role="tab" onclick="switchSearchTab('replace')">পরিবর্তন (Replace)</button>
            <?php endif; ?>
            <button type="button" class="bs-tab" id="bsTabGoto" role="tab" onclick="switchSearchTab('goto')">যান (Go To)</button>
        </div>

        <!-- Find & Replace ফর্ম -->
        <div class="bs-form" id="bsFindReplacePanel">
            <div class="bs-row">
                <label for="bookSearchInput">কী খুঁজবেন:</label>
                <div class="bs-input-wrap">
                    <input type="text" id="bookSearchInput" autocomplete="off" placeholder="শব্দ বা বাক্য লিখুন (স্পেসসহ)..." onfocus="onBookSearchInputFocus()" oninput="onBookSearchInputChange(this.value)" onkeydown="handleSearchInputKeydown(event, this)">
                    <button type="button" class="bs-suggest-toggle" id="bsSuggestToggle" title="পুরো বই থেকে সাজেশন দেখুন" onmousedown="event.preventDefault();toggleBookAutoSuggest()">▾</button>
                </div>
            </div>
            <?php if (!$isPublicView): ?>
            <div class="bs-row" id="bsReplaceRow" style="display:none;">
                <label for="bookReplaceInput">যা দিয়ে বদলাবেন:</label>
                <input type="text" id="bookReplaceInput" placeholder="নতুন শব্দ (মুছতে চাইলে ফাঁকা রাখুন)..." onkeydown="handleReplaceInputKeydown(event)">
            </div>
            <?php endif; ?>
            <div class="bs-options" id="bsOptionsPanel">
                <label><input type="checkbox" id="bsMatchCase" onchange="onSearchOptionChange()"> অক্ষরের কেস মিলান (Match case)</label>
                <label><input type="checkbox" id="bsWholeWord" onchange="onSearchOptionChange()"> পূর্ণ শব্দ (Whole words)</label>
            </div>
            <div class="bs-actions">
                <button type="button" class="bs-btn" id="bsMoreBtn" onclick="toggleSearchOptions()">আরও &gt;&gt;</button>
                <div class="bs-actions-right">
                    <?php if (!$isPublicView): ?>
                    <button type="button" class="bs-btn" id="bsBtnReplace" style="display:none;" onclick="replaceCurrentMatch()">পরিবর্তন (Replace)</button>
                    <button type="button" class="bs-btn" id="bsBtnReplaceAll" style="display:none;" onclick="replaceAllMatches()">সব পরিবর্তন (Replace All)</button>
                    <?php endif; ?>
                    <button type="button" class="bs-btn" id="bsBtnFindPrev" onclick="findPrevFromModal()">পূর্ববর্তী</button>
                    <button type="button" class="bs-btn primary" id="bsBtnFindNext" onclick="findNextFromModal()">পরবর্তী খুঁজুন (Find Next)</button>
                    <button type="button" class="bs-btn" onclick="closeBookSearch()">বাতিল (Cancel)</button>
                </div>
            </div>
            <div class="bs-status" id="bsActionStatus"></div>
        </div>

        <!-- Go To প্যানেল -->
        <div class="bs-goto-panel" id="bsGotoPanel">
            <div class="bs-row">
                <label for="bsGotoType">কোথায় যাবেন:</label>
                <select id="bsGotoType" onchange="updateGotoInputs()">
                    <option value="chapter">অধ্যায় (Chapter)</option>
                    <option value="paragraph">অনুচ্ছেদ (Paragraph)</option>
                    <option value="heading">শিরোনাম (Heading)</option>
                </select>
            </div>
            <div class="bs-row" id="bsGotoNumberRow" style="display:none;">
                <label for="bsGotoNumber" id="bsGotoNumberLabel">নম্বর লিখুন:</label>
                <input type="number" id="bsGotoNumber" min="1" value="1" placeholder="যেমন: ১" onkeydown="if(event.key==='Enter'){event.preventDefault();executeGoTo();}">
            </div>
            <div class="bs-row" id="bsGotoSelectRow">
                <label for="bsGotoSelect" id="bsGotoSelectLabel">নির্বাচন করুন:</label>
                <select id="bsGotoSelect" onkeydown="if(event.key==='Enter'){event.preventDefault();executeGoTo();}"></select>
            </div>
            <div class="bs-actions">
                <span class="bs-status" id="bsGotoStatus"></span>
                <div class="bs-actions-right">
                    <button type="button" class="bs-btn" id="bsBtnGotoPrev" style="display:none;" onclick="stepGoToParagraph(-1)">পূর্ববর্তী</button>
                    <button type="button" class="bs-btn primary" onclick="executeGoTo()">যান (Go To)</button>
                    <button type="button" class="bs-btn" onclick="closeBookSearch()">বাতিল (Cancel)</button>
                </div>
            </div>
        </div>

        <div class="bs-results" id="bookSearchResults"></div>
        <div class="bs-resize-handle nw" data-dir="nw" title="আকার পরিবর্তন করুন"></div>
        <div class="bs-resize-handle ne" data-dir="ne" title="আকার পরিবর্তন করুন"></div>
        <div class="bs-resize-handle sw" data-dir="sw" title="আকার পরিবর্তন করুন"></div>
        <div class="bs-resize-handle se" data-dir="se" title="আকার পরিবর্তন করুন"></div>
    </div>
    <div class="bs-suggest-list" id="bsAutoSuggest" role="listbox" aria-label="পুরো বই থেকে অটো সাজেশন"></div>
</div>

<div class="mw-search-nav" id="mwSearchNav" aria-label="সার্চ ম্যাচ নেভিগেশন">
    <span class="mw-search-nav-label" id="mwSearchNavLabel"></span>
    <span class="mw-search-nav-count" id="mwSearchNavCount"></span>
    <button type="button" onclick="stepBookSearchMatch(-1)" title="পূর্ববর্তী মিল">▲</button>
    <button type="button" onclick="stepBookSearchMatch(1)" title="পরবর্তী মিল">▼</button>
    <button type="button" class="mw-sn-close" onclick="clearBookSearchHighlights()" title="হাইলাইট সরান">✕</button>
</div>

<script>
/* ---------- বইয়ের ভেতরে সার্চ ---------- */
let BOOK_CHAPTERS = null;
let _bookChaptersLoading = false;
let _bookChaptersQueue = [];
let _openFirstResultWhenLoaded = false;
const BOOK_ID = <?= json_encode((string)$id, JSON_UNESCAPED_UNICODE) ?>;
const BOOK_PAPER = <?= json_encode((string)$paperIdx, JSON_UNESCAPED_UNICODE) ?>;
const BOOK_CHAP = <?= (int)$chapIdx ?>;
const IS_PUBLIC_VIEW = <?= $isPublicView ? 'true' : 'false' ?>;
const BOOK_TOC = <?= json_encode($toc ?? [], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
const BOOK_APPENDIX_TOC = <?= json_encode($appendixToc ?? [], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
let searchQuery = '';
let _searchHitIdx = -1;
let _searchDomDirty = false;
let _lastSearchCursorOffset = -1;
let _activeSearchTab = 'find';

function isMatchCase() {
    const el = document.getElementById('bsMatchCase');
    return !!(el && el.checked);
}

function isWholeWord() {
    const el = document.getElementById('bsWholeWord');
    return !!(el && el.checked);
}

function isWordChar(ch) {
    if (!ch) return false;
    try {
        return /[\p{L}\p{N}\p{M}_]/u.test(ch);
    } catch (e) {
        return /[A-Za-z0-9_\u0980-\u09FF]/.test(ch);
    }
}

function isWholeWordMatch(text, pos, len) {
    const prev = pos > 0 ? text.charAt(pos - 1) : '';
    const next = (pos + len) < text.length ? text.charAt(pos + len) : '';
    return !isWordChar(prev) && !isWordChar(next);
}

function normalizeSearchText(s, matchCase) {
    const norm = String(s == null ? '' : s).replace(/\u00A0/g, ' ');
    return matchCase ? norm : norm.toLocaleLowerCase();
}

function getSearchHitGroups(body) {
    if (!body) return [];
    const marks = body.querySelectorAll('mark.mw-search-hit');
    const groups = [];
    const byId = Object.create(null);
    marks.forEach(function (m) {
        const gid = m.getAttribute('data-hit-idx');
        if (gid !== null && gid !== '') {
            if (!byId[gid]) {
                byId[gid] = [];
                groups.push(byId[gid]);
            }
            byId[gid].push(m);
        } else {
            groups.push([m]);
        }
    });
    return groups;
}

function getCharOffsetInElement(root, targetNode, targetOffset) {
    try {
        const r = document.createRange();
        r.setStart(root, 0);
        r.setEnd(targetNode, targetOffset);
        return r.toString().length;
    } catch (e) {
        return -1;
    }
}

function clearBookSearchHighlights() {
    const body = document.getElementById('editableContent');
    if (body) {
        const marks = body.querySelectorAll('mark.mw-search-hit');
        if (marks.length) {
            marks.forEach(function (m) {
                const parent = m.parentNode;
                if (!parent) return;
                while (m.firstChild) parent.insertBefore(m.firstChild, m);
                parent.removeChild(m);
            });
            body.normalize();
        }
    }
    _searchHitIdx = -1;
    _searchDomDirty = false;
    const nav = document.getElementById('mwSearchNav');
    if (nav) nav.classList.remove('show');
}

function updateBookSearchNav(total) {
    const nav = document.getElementById('mwSearchNav');
    const lbl = document.getElementById('mwSearchNavLabel');
    const cnt = document.getElementById('mwSearchNavCount');
    const statusEl = document.getElementById('bsActionStatus');
    if (!searchQuery || total <= 0) {
        if (nav) nav.classList.remove('show');
        if (statusEl && !searchQuery) statusEl.textContent = '';
        return;
    }
    const posText = (_searchHitIdx >= 0 ? (_searchHitIdx + 1) : 0) + ' / ' + total;
    if (lbl) lbl.textContent = '🔍 "' + searchQuery + '"';
    if (cnt) cnt.textContent = posText;
    if (nav) nav.classList.add('show');
    if (statusEl) statusEl.textContent = 'এই অধ্যায়ে মিল: ' + posText;
}

function isSearchModalOpen() {
    const m = document.getElementById('bookSearchModal');
    return !!(m && m.style.display === 'flex');
}

function getTopToolbarClearance() {
    let bottom = 12;
    const topbar = document.querySelector('.mw-topbar');
    if (topbar) {
        const r = topbar.getBoundingClientRect();
        if (r.height > 0 && r.bottom > bottom) bottom = r.bottom;
    }
    const edBar = document.querySelector('.mw-editor-toolbar');
    if (edBar && edBar.offsetParent !== null) {
        const r = edBar.getBoundingClientRect();
        if (r.height > 0 && r.bottom > bottom) bottom = r.bottom;
    }
    return bottom;
}

function moveSearchBoxOutOfWay(markRect) {
    const box = document.getElementById('bsModalBox');
    if (!box || !isSearchModalOpen() || !markRect) return;
    const boxRect = box.getBoundingClientRect();
    const pad = 16;
    const horizOverlap = !(markRect.right + pad < boxRect.left || markRect.left - pad > boxRect.right);
    const vertOverlap = !(markRect.bottom + pad < boxRect.top || markRect.top - pad > boxRect.bottom);
    if (!horizOverlap || !vertOverlap) return;

    const m = box.style.transform.match(/translate\(([-\d.]+)px,\s*([-\d.]+)px\)/);
    const curX = m ? parseFloat(m[1]) : 0;
    const curY = m ? parseFloat(m[2]) : 0;

    const topLimit = getTopToolbarClearance() + 8;
    const spaceBelow = window.innerHeight - (markRect.bottom + pad) - 12;
    const spaceAbove = (markRect.top - pad) - topLimit;

    let deltaY = 0;
    if (spaceBelow >= boxRect.height) {
        deltaY = (markRect.bottom + pad) - boxRect.top;
    } else if (spaceAbove >= boxRect.height) {
        deltaY = (markRect.top - pad) - boxRect.bottom;
    } else if (spaceBelow >= spaceAbove) {
        deltaY = (markRect.bottom + pad) - boxRect.top;
        const maxBottom = window.innerHeight - 8;
        if (boxRect.bottom + deltaY > maxBottom) {
            deltaY = maxBottom - boxRect.bottom;
        }
    } else {
        deltaY = (markRect.top - pad) - boxRect.bottom;
        if (boxRect.top + deltaY < topLimit) {
            deltaY = topLimit - boxRect.top;
        }
    }
    if (Math.abs(deltaY) > 1) {
        if (box.style.position === 'fixed') {
            const curTop = parseFloat(box.style.top) || boxRect.top;
            const maxTop = Math.max(8, window.innerHeight - boxRect.height - 8);
            box.style.top = Math.min(Math.max(8, curTop + deltaY), maxTop) + 'px';
        } else {
            box.style.transform = 'translate(' + curX + 'px, ' + (curY + deltaY) + 'px)';
        }
    }
}

let _searchScrollRaf = 0;
let _searchScrollCancelListeners = null;

function cancelSearchScrollSettle() {
    if (_searchScrollRaf) {
        cancelAnimationFrame(_searchScrollRaf);
        _searchScrollRaf = 0;
    }
    if (_searchScrollCancelListeners) {
        _searchScrollCancelListeners();
        _searchScrollCancelListeners = null;
    }
}

function scrollSearchMarkIntoView(markEl) {
    if (!markEl) return;
    cancelSearchScrollSettle();

    // content-visibility: auto থাকায় টার্গেট ব্লকটি আগে visible করে লেআউট স্থির করা হয়
    const body = document.getElementById('editableContent');
    let blockHost = markEl;
    while (blockHost && blockHost.parentElement && blockHost.parentElement !== body) {
        blockHost = blockHost.parentElement;
    }
    if (blockHost && blockHost.parentElement === body && blockHost.style) {
        blockHost.style.contentVisibility = 'visible';
    }

    // টেবিলের মতো অনুভূমিক স্ক্রল কন্টেইনারসহ এলিমেন্টটিকে ভিউপোর্টে আনা
    markEl.scrollIntoView({ behavior: 'auto', block: 'center', inline: 'center' });

    const topClearance = getTopToolbarClearance() + 14;
    const bottomClearance = window.innerHeight - 20;

    function computeDesiredTop(markRect) {
        const box = document.getElementById('bsModalBox');
        if (!isSearchModalOpen() || !box) {
            return topClearance + Math.max(0, (bottomClearance - topClearance - markRect.height) * 0.42);
        }
        const boxRect = box.getBoundingClientRect();
        const pad = 18;
        const horizOverlap = !(markRect.right + pad < boxRect.left || markRect.left - pad > boxRect.right);
        if (!horizOverlap) {
            return topClearance + Math.max(0, (bottomClearance - topClearance - markRect.height) * 0.42);
        }
        const spaceBelow = bottomClearance - (boxRect.bottom + pad);
        const spaceAbove = (boxRect.top - pad) - topClearance;
        if (spaceBelow >= Math.max(80, markRect.height + 24)) {
            return boxRect.bottom + pad + Math.min(60, Math.max(0, (spaceBelow - markRect.height) * 0.35));
        }
        if (spaceAbove >= Math.max(80, markRect.height + 24)) {
            return topClearance + Math.max(0, (spaceAbove - markRect.height) * 0.45);
        }
        return topClearance + Math.max(0, (bottomClearance - topClearance - markRect.height) * 0.42);
    }

    function alignMark() {
        const markRect = markEl.getBoundingClientRect();
        if (markRect.width === 0 && markRect.height === 0 && markEl.getClientRects().length === 0) {
            return true;
        }
        const desiredTop = computeDesiredTop(markRect);
        const rawTargetY = window.scrollY + (markRect.top - desiredTop);
        const maxScrollY = Math.max(0, document.documentElement.scrollHeight - window.innerHeight);
        const targetScrollY = Math.max(0, Math.min(maxScrollY, rawTargetY));

        const diff = targetScrollY - window.scrollY;
        if (Math.abs(diff) > 2) {
            window.scrollTo({ top: targetScrollY, behavior: 'auto' });
        }

        const finalRect = markEl.getBoundingClientRect();
        moveSearchBoxOutOfWay(finalRect);

        const inView = finalRect.top >= topClearance - 4 && finalRect.bottom <= bottomClearance + 4;
        return inView && Math.abs(finalRect.top - desiredTop) <= 6;
    }

    let userAborted = false;
    function onUserScroll() {
        userAborted = true;
        cancelSearchScrollSettle();
    }
    window.addEventListener('wheel', onUserScroll, { once: true, passive: true });
    window.addEventListener('touchstart', onUserScroll, { once: true, passive: true });
    _searchScrollCancelListeners = function () {
        window.removeEventListener('wheel', onUserScroll);
        window.removeEventListener('touchstart', onUserScroll);
    };

    alignMark();
    let framesLeft = 10;
    function settleStep() {
        _searchScrollRaf = 0;
        if (userAborted || !document.body.contains(markEl)) {
            cancelSearchScrollSettle();
            return;
        }
        const settled = alignMark();
        framesLeft--;
        if (!settled && framesLeft > 0) {
            _searchScrollRaf = requestAnimationFrame(settleStep);
        } else {
            cancelSearchScrollSettle();
        }
    }
    _searchScrollRaf = requestAnimationFrame(settleStep);
}

function focusBookSearchHit(idx, shouldFocusEditor) {
    const body = document.getElementById('editableContent');
    if (!body) return false;
    const groups = getSearchHitGroups(body);
    if (!groups.length) {
        updateBookSearchNav(0);
        return false;
    }
    body.querySelectorAll('mark.mw-search-hit.is-current').forEach(function (h) {
        h.classList.remove('is-current');
    });
    const targetIdx = ((idx % groups.length) + groups.length) % groups.length;
    _searchHitIdx = targetIdx;
    const targetGroup = groups[targetIdx];
    targetGroup.forEach(function (h) { h.classList.add('is-current'); });
    updateBookSearchNav(groups.length);

    const firstMark = targetGroup[0];
    const lastMark = targetGroup[targetGroup.length - 1];
    _lastSearchCursorOffset = getCharOffsetInElement(body, lastMark, lastMark.childNodes.length);
    scrollSearchMarkIntoView(firstMark);
    if (shouldFocusEditor && !isSearchModalOpen() && body.getAttribute('contenteditable') === 'true') {
        try {
            const range = document.createRange();
            range.setStart(firstMark, 0);
            range.setEnd(lastMark, lastMark.childNodes.length);
            body.focus({ preventScroll: true });
            const sel = window.getSelection();
            if (sel) {
                sel.removeAllRanges();
                sel.addRange(range);
            }
        } catch (e) {}
    }
    return true;
}

function stepBookSearchMatch(delta) {
    const body = document.getElementById('editableContent');
    if (!body) return false;
    if (_searchDomDirty && searchQuery) {
        let cursorOffset = -1;
        const sel = window.getSelection();
        if (sel && sel.rangeCount > 0) {
            const r = sel.getRangeAt(0);
            if (body.contains(r.startContainer)) {
                cursorOffset = getCharOffsetInElement(
                    body,
                    delta >= 0 ? r.endContainer : r.startContainer,
                    delta >= 0 ? r.endOffset : r.startOffset
                );
            }
        }
        if (cursorOffset < 0 && _lastSearchCursorOffset >= 0) {
            cursorOffset = _lastSearchCursorOffset;
        }
        if (cursorOffset < 0) {
            const curMark = body.querySelector('mark.mw-search-hit.is-current');
            if (curMark) {
                cursorOffset = getCharOffsetInElement(body, curMark, 0);
            }
        }
        const total = highlightAllInDocument(searchQuery, false);
        if (!total) {
            const statusEl = document.getElementById('bsActionStatus');
            if (statusEl) statusEl.textContent = 'এই অধ্যায়ে আর কোনো মিল পাওয়া যায়নি।';
            return false;
        }
        const groups = getSearchHitGroups(body);
        let targetIdx = delta >= 0 ? 0 : (groups.length - 1);
        if (cursorOffset >= 0) {
            if (delta >= 0) {
                for (let i = 0; i < groups.length; i++) {
                    const off = getCharOffsetInElement(body, groups[i][0], 0);
                    if (off >= cursorOffset) {
                        targetIdx = i;
                        break;
                    }
                }
            } else {
                for (let i = groups.length - 1; i >= 0; i--) {
                    const off = getCharOffsetInElement(body, groups[i][0], 0);
                    if (off < cursorOffset) {
                        targetIdx = i;
                        break;
                    }
                }
            }
        }
        return focusBookSearchHit(targetIdx, isEditModeActive());
    }
    const groups = getSearchHitGroups(body);
    if (!groups.length) {
        if (searchQuery) {
            const total = highlightAllInDocument(searchQuery, true);
            return total > 0;
        }
        return false;
    }
    const nextIdx = _searchHitIdx < 0 ? 0 : (_searchHitIdx + delta);
    return focusBookSearchHit(nextIdx, isEditModeActive());
}

function highlightAllInDocument(q, jumpToFirst) {
    clearBookSearchHighlights();
    if (!q || !String(q).trim()) return 0;
    const body = document.getElementById('editableContent');
    if (!body) return 0;
    const matchCase = isMatchCase();
    const wholeWord = isWholeWord();
    const needle = normalizeSearchText(q, matchCase);
    if (!needle) return 0;

    const BLOCK_TAGS = {
        P: 1, DIV: 1, H1: 1, H2: 1, H3: 1, H4: 1, H5: 1, H6: 1,
        LI: 1, TD: 1, TH: 1, TR: 1, BLOCKQUOTE: 1, PRE: 1,
        SECTION: 1, ARTICLE: 1, HEADER: 1, FOOTER: 1, ASIDE: 1,
        FIGCAPTION: 1, TABLE: 1, UL: 1, OL: 1, DL: 1, DT: 1, DD: 1
    };
    function getBlockAncestor(el) {
        let cur = el;
        while (cur && cur !== body) {
            if (cur.nodeType === 1 && BLOCK_TAGS[cur.tagName]) return cur;
            cur = cur.parentNode;
        }
        return body;
    }

    const runs = [];
    let currentRun = [];
    let currentBlock = null;
    const walker = document.createTreeWalker(body, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT, null);
    let node;
    while ((node = walker.nextNode())) {
        if (node.nodeType === 1) {
            if (node.tagName === 'BR' || node.tagName === 'HR') {
                if (currentRun.length) { runs.push(currentRun); currentRun = []; }
            }
            continue;
        }
        const p = node.parentElement;
        if (!p) continue;
        const tag = p.tagName;
        if (tag === 'SCRIPT' || tag === 'STYLE' || tag === 'NOSCRIPT' || tag === 'TEMPLATE' || tag === 'SVG') continue;
        if (p.closest && p.closest('mark.mw-search-hit, [hidden], template, svg, script, style, noscript')) continue;
        if (!node.nodeValue || node.nodeValue.length === 0) continue;
        const blk = getBlockAncestor(p);
        if (blk !== currentBlock) {
            if (currentRun.length) { runs.push(currentRun); currentRun = []; }
            currentBlock = blk;
        }
        currentRun.push(node);
    }
    if (currentRun.length) runs.push(currentRun);

    let total = 0;
    runs.forEach(function (runNodes) {
        let combined = '';
        const map = [];
        for (let i = 0; i < runNodes.length; i++) {
            const tn = runNodes[i];
            const start = combined.length;
            combined += tn.nodeValue;
            map.push({ node: tn, start: start, end: combined.length });
        }
        const lower = normalizeSearchText(combined, matchCase);
        const matches = [];
        let from = 0;
        let pos = lower.indexOf(needle, from);
        while (pos !== -1) {
            if (!wholeWord || isWholeWordMatch(combined, pos, needle.length)) {
                matches.push({ start: pos, end: pos + q.length, hitIdx: total++ });
            }
            from = pos + q.length;
            pos = lower.indexOf(needle, from);
        }
        if (!matches.length) return;

        for (let m = matches.length - 1; m >= 0; m--) {
            const match = matches[m];
            for (let i = map.length - 1; i >= 0; i--) {
                const entry = map[i];
                if (entry.end <= match.start || entry.start >= match.end) continue;
                const tn = entry.node;
                if (!tn.parentNode) continue;
                const localStart = Math.max(0, match.start - entry.start);
                const localEnd = Math.min(tn.nodeValue.length, match.end - entry.start);
                if (localEnd <= localStart) continue;
                const targetNode = localStart > 0 ? tn.splitText(localStart) : tn;
                const sliceLen = localEnd - localStart;
                if (sliceLen < targetNode.nodeValue.length) {
                    targetNode.splitText(sliceLen);
                }
                const mark = document.createElement('mark');
                mark.className = 'mw-search-hit';
                mark.setAttribute('data-hit-idx', String(match.hitIdx));
                targetNode.parentNode.insertBefore(mark, targetNode);
                mark.appendChild(targetNode);
            }
        }
    });

    if (total > 0) {
        if (jumpToFirst) {
            focusBookSearchHit(0, isEditModeActive());
        } else {
            _searchHitIdx = 0;
            const groups = getSearchHitGroups(body);
            if (groups.length) {
                groups[0].forEach(function (h) { h.classList.add('is-current'); });
                if (isSearchModalOpen()) {
                    const r = groups[0][0].getBoundingClientRect();
                    if (r.bottom > 0 && r.top < window.innerHeight) {
                        moveSearchBoxOutOfWay(r);
                    }
                }
            }
            updateBookSearchNav(total);
        }
    } else {
        updateBookSearchNav(0);
    }
    return total;
}

function isEditModeActive() {
    const body = document.getElementById('editableContent');
    return !!(body && body.getAttribute('contenteditable') === 'true');
}

function ensureBookChaptersLoaded(cb) {
    if (BOOK_CHAPTERS !== null) { if (cb) cb(); return; }
    if (cb) _bookChaptersQueue.push(cb);
    if (_bookChaptersLoading) return;
    _bookChaptersLoading = true;
    fetch('?id=' + encodeURIComponent(BOOK_ID) + '&chap=' + BOOK_CHAP + '&ajax=search_data')
        .then(function (r) { return r.json(); })
        .then(function (data) {
            BOOK_CHAPTERS = Array.isArray(data) ? data : [];
            _bookChaptersLoading = false;
            var q = _bookChaptersQueue.splice(0);
            q.forEach(function (fn) { fn(); });
        })
        .catch(function () {
            BOOK_CHAPTERS = [];
            _bookChaptersLoading = false;
            var q = _bookChaptersQueue.splice(0);
            q.forEach(function (fn) { fn(); });
        });
}

function switchSearchTab(tab) {
    if (IS_PUBLIC_VIEW && tab === 'replace') tab = 'find';
    _activeSearchTab = tab;
    const tabFind = document.getElementById('bsTabFind');
    const tabReplace = document.getElementById('bsTabReplace');
    const tabGoto = document.getElementById('bsTabGoto');
    if (tabFind) tabFind.classList.toggle('active', tab === 'find');
    if (tabReplace) tabReplace.classList.toggle('active', tab === 'replace');
    if (tabGoto) tabGoto.classList.toggle('active', tab === 'goto');

    const frPanel = document.getElementById('bsFindReplacePanel');
    const gotoPanel = document.getElementById('bsGotoPanel');
    const resultsEl = document.getElementById('bookSearchResults');
    const repRow = document.getElementById('bsReplaceRow');
    const btnRep = document.getElementById('bsBtnReplace');
    const btnRepAll = document.getElementById('bsBtnReplaceAll');
    const btnPrev = document.getElementById('bsBtnFindPrev');

    if (tab === 'goto') {
        hideBookAutoSuggest();
        if (frPanel) frPanel.style.display = 'none';
        if (resultsEl) resultsEl.style.display = 'none';
        if (gotoPanel) gotoPanel.classList.add('show');
        populateGotoTypeOptions(false);
        updateGotoInputs();
        ensureBookChaptersLoaded(function () {
            populateGotoTypeOptions(true);
            updateGotoInputs();
        });
    } else {
        if (frPanel) frPanel.style.display = 'flex';
        if (resultsEl) resultsEl.style.display = 'block';
        if (gotoPanel) gotoPanel.classList.remove('show');
        const isRep = (tab === 'replace');
        if (repRow) repRow.style.display = isRep ? 'flex' : 'none';
        if (btnRep) btnRep.style.display = isRep ? 'inline-block' : 'none';
        if (btnRepAll) btnRepAll.style.display = isRep ? 'inline-block' : 'none';
        if (btnPrev) btnPrev.style.display = isRep ? 'none' : 'inline-block';
        const inp = document.getElementById('bookSearchInput');
        if (inp) inp.focus();
    }
}

function toggleSearchOptions() {
    const panel = document.getElementById('bsOptionsPanel');
    const btn = document.getElementById('bsMoreBtn');
    if (!panel || !btn) return;
    const shown = panel.classList.toggle('show');
    btn.textContent = shown ? 'কম <<' : 'আরও >>';
}

function onSearchOptionChange() {
    if (searchQuery) {
        runBookSearch(document.getElementById('bookSearchInput').value);
    }
}

function openBookSearch(initialTab) {
    _openFirstResultWhenLoaded = false;
    const modal = document.getElementById('bookSearchModal');
    const box = document.getElementById('bsModalBox');
    modal.style.display = 'flex';
    if (box) {
        box.style.transform = '';
        if (box.style.position === 'fixed') {
            const rect = box.getBoundingClientRect();
            const maxLeft = Math.max(8, window.innerWidth - rect.width - 8);
            const maxTop = Math.max(8, window.innerHeight - 60);
            box.style.left = Math.min(Math.max(8, rect.left), maxLeft) + 'px';
            box.style.top = Math.min(Math.max(8, rect.top), maxTop) + 'px';
        }
    }
    const inp = document.getElementById('bookSearchInput');
    inp.value = searchQuery;
    const tab = initialTab || (isEditModeActive() ? 'replace' : 'find');
    switchSearchTab(tab);
    inp.focus();
    inp.select();
    ensureBookChaptersLoaded(function () {
        if (searchQuery) runBookSearch(searchQuery);
        if (_activeSearchTab === 'goto') updateGotoInputs();
    });
}

function closeBookSearch() {
    _openFirstResultWhenLoaded = false;
    hideBookAutoSuggest();
    document.getElementById('bookSearchModal').style.display = 'none';
}

function findNextFromModal() {
    const inp = document.getElementById('bookSearchInput');
    const q = inp ? inp.value : '';
    const statusEl = document.getElementById('bsActionStatus');
    if (!q || !q.trim()) {
        if (statusEl) statusEl.textContent = 'খোঁজার জন্য কিছু লিখুন।';
        if (inp) inp.focus();
        return;
    }
    if (q !== searchQuery) {
        runBookSearch(q);
    }
    const body = document.getElementById('editableContent');
    const groups = getSearchHitGroups(body);
    if (!groups.length && !_searchDomDirty) {
        const total = highlightAllInDocument(q, true);
        if (!total && statusEl) {
            statusEl.textContent = 'এই অধ্যায়ে কোনো মিল পাওয়া যায়নি।';
        }
        return;
    }
    if (!stepBookSearchMatch(1) && statusEl) {
        statusEl.textContent = 'এই অধ্যায়ে আর কোনো মিল পাওয়া যায়নি।';
    }
}

function findPrevFromModal() {
    const inp = document.getElementById('bookSearchInput');
    const q = inp ? inp.value : '';
    const statusEl = document.getElementById('bsActionStatus');
    if (!q || !q.trim()) {
        if (statusEl) statusEl.textContent = 'খোঁজার জন্য কিছু লিখুন।';
        if (inp) inp.focus();
        return;
    }
    if (q !== searchQuery) {
        runBookSearch(q);
    }
    if (!stepBookSearchMatch(-1) && statusEl) {
        statusEl.textContent = 'এই অধ্যায়ে আর কোনো মিল পাওয়া যায়নি।';
    }
}

function syncCurrentChapterPlain() {
    const edBody = document.getElementById('editableContent');
    if (!edBody || !Array.isArray(BOOK_CHAPTERS)) return;
    const curPlain = edBody.textContent || '';
    for (let ci = 0; ci < BOOK_CHAPTERS.length; ci++) {
        if (Number(BOOK_CHAPTERS[ci].idx) === Number(BOOK_CHAP)) {
            BOOK_CHAPTERS[ci].plain = curPlain;
            break;
        }
    }
}

function ensureEditModeForReplace() {
    if (IS_PUBLIC_VIEW) return false;
    if (!isEditModeActive()) {
        const editTab = document.querySelector('.mw-tab[onclick*="setEditMode(true"]');
        if (typeof setEditMode === 'function') {
            setEditMode(true, editTab);
        }
    }
    return isEditModeActive();
}

function replaceHitGroupWithText(group, replacement) {
    if (!group || !group.length) return null;
    const first = group[0];
    const parent = first.parentNode;
    if (!parent) return null;
    let insertedNode = null;
    if (replacement !== '') {
        insertedNode = document.createTextNode(replacement);
        parent.insertBefore(insertedNode, first);
    }
    for (let i = 0; i < group.length; i++) {
        const m = group[i];
        if (m.parentNode) m.parentNode.removeChild(m);
    }
    return insertedNode;
}

function replaceCurrentMatch() {
    if (!ensureEditModeForReplace()) return;
    const inp = document.getElementById('bookSearchInput');
    const repInp = document.getElementById('bookReplaceInput');
    const statusEl = document.getElementById('bsActionStatus');
    const q = inp ? inp.value : '';
    const rep = repInp ? repInp.value : '';
    if (!q || !q.trim()) {
        if (statusEl) statusEl.textContent = 'খোঁজার জন্য শব্দ লিখুন।';
        if (inp) inp.focus();
        return;
    }
    const body = document.getElementById('editableContent');
    if (!body) return;

    if (q !== searchQuery || _searchDomDirty) {
        const total = highlightAllInDocument(q, true);
        if (!total) {
            if (statusEl) statusEl.textContent = 'এই অধ্যায়ে কোনো মিল পাওয়া যায়নি।';
            return;
        }
        searchQuery = q;
        return;
    }

    const groups = getSearchHitGroups(body);
    if (!groups.length) {
        const total = highlightAllInDocument(q, true);
        if (!total && statusEl) {
            statusEl.textContent = 'এই অধ্যায়ে কোনো মিল পাওয়া যায়নি।';
        }
        return;
    }

    const curIdx = (_searchHitIdx >= 0 && _searchHitIdx < groups.length) ? _searchHitIdx : 0;
    const targetGroup = groups[curIdx];
    const startOff = getCharOffsetInElement(body, targetGroup[0], 0);
    const afterOffset = startOff >= 0 ? (startOff + rep.length) : -1;

    replaceHitGroupWithText(targetGroup, rep);
    body.normalize();
    window._mwDirty = true;
    _searchDomDirty = false;
    _lastSearchCursorOffset = afterOffset;
    syncCurrentChapterPlain();

    const remaining = highlightAllInDocument(q, false);
    if (remaining > 0) {
        const newGroups = getSearchHitGroups(body);
        let nextIdx = 0;
        if (afterOffset >= 0) {
            for (let i = 0; i < newGroups.length; i++) {
                const off = getCharOffsetInElement(body, newGroups[i][0], 0);
                if (off >= afterOffset) {
                    nextIdx = i;
                    break;
                }
            }
        }
        focusBookSearchHit(nextIdx, false);
        if (statusEl) statusEl.textContent = '✓ ১টি পরিবর্তন করা হয়েছে — বাকি মিল: ' + (nextIdx + 1) + ' / ' + remaining;
    } else {
        if (statusEl) statusEl.textContent = '✓ ১টি পরিবর্তন করা হয়েছে। এই অধ্যায়ে আর কোনো মিল নেই।';
    }
    if (BOOK_CHAPTERS !== null) runBookSearch(q);
}

function replaceAllMatches() {
    if (!ensureEditModeForReplace()) return;
    const inp = document.getElementById('bookSearchInput');
    const repInp = document.getElementById('bookReplaceInput');
    const statusEl = document.getElementById('bsActionStatus');
    const q = inp ? inp.value : '';
    const rep = repInp ? repInp.value : '';
    if (!q || !q.trim()) {
        if (statusEl) statusEl.textContent = 'খোঁজার জন্য শব্দ লিখুন।';
        if (inp) inp.focus();
        return;
    }
    const body = document.getElementById('editableContent');
    if (!body) return;

    searchQuery = q;
    const total = highlightAllInDocument(q, false);
    if (!total) {
        if (statusEl) statusEl.textContent = 'এই অধ্যায়ে কোনো মিল পাওয়া যায়নি।';
        return;
    }
    const groups = getSearchHitGroups(body);
    let replacedCount = 0;
    for (let i = groups.length - 1; i >= 0; i--) {
        replaceHitGroupWithText(groups[i], rep);
        replacedCount++;
    }
    body.normalize();
    window._mwDirty = true;
    _searchDomDirty = false;
    _lastSearchCursorOffset = -1;
    clearBookSearchHighlights();
    syncCurrentChapterPlain();

    if (statusEl) statusEl.textContent = '✓ এই অধ্যায়ে মোট ' + replacedCount + 'টি মিল পরিবর্তন করা হয়েছে।';
    if (typeof window.showToast === 'function') {
        window.showToast('✓ মোট ' + replacedCount + 'টি মিল পরিবর্তন করা হয়েছে');
    }
    if (BOOK_CHAPTERS !== null) runBookSearch(q);
}

function handleReplaceInputKeydown(e) {
    if (e.key === 'Enter') {
        e.preventDefault();
        replaceCurrentMatch();
    }
}

function getGotoParagraphs() {
    const body = document.getElementById('editableContent');
    if (!body) return [];
    return Array.prototype.slice.call(body.querySelectorAll('p, h1, h2, h3, h4, h5, h6, li, blockquote'));
}

function getGotoHeadings() {
    const body = document.getElementById('editableContent');
    if (!body) return [];
    return Array.prototype.slice.call(body.querySelectorAll('h1, h2, h3, h4, .mw-chapter-title, .mw-sub-title'));
}

function populateGotoTypeOptions(forceRefresh) {
    const typeEl = document.getElementById('bsGotoType');
    if (!typeEl) return;
    if (!forceRefresh && typeEl.dataset.populated === '1') return;

    const prevVal = typeEl.value;
    typeEl.innerHTML = '';

    const hasToc = Array.isArray(BOOK_TOC) && BOOK_TOC.length > 0;
    const hasChapters = Array.isArray(BOOK_CHAPTERS) && BOOK_CHAPTERS.length > 0;

    if (hasToc) {
        BOOK_TOC.forEach(function (ch, ci) {
            const opt = document.createElement('option');
            opt.value = 'toc-chap-' + ci;
            opt.textContent = (ci + 1) + '. ' + (ch.title || ('অধ্যায় ' + (ci + 1)));
            typeEl.appendChild(opt);
        });
        if (Array.isArray(BOOK_APPENDIX_TOC) && BOOK_APPENDIX_TOC.length > 0) {
            const opt = document.createElement('option');
            opt.value = 'toc-appendix';
            opt.textContent = 'পরিশিষ্ট (Appendix)';
            typeEl.appendChild(opt);
        }
    } else if (hasChapters) {
        BOOK_CHAPTERS.forEach(function (ch) {
            const idx = Number(ch.idx);
            const opt = document.createElement('option');
            opt.value = 'book-chap-' + idx;
            opt.textContent = (idx + 1) + '. ' + (ch.title || ('অধ্যায় ' + (idx + 1)));
            typeEl.appendChild(opt);
        });
    } else {
        const opt = document.createElement('option');
        opt.value = 'book-chap-' + BOOK_CHAP;
        opt.textContent = 'অধ্যায় লোড হচ্ছে...';
        typeEl.appendChild(opt);
    }

    const optPara = document.createElement('option');
    optPara.value = 'paragraph';
    optPara.textContent = 'অনুচ্ছেদ (Paragraph)';
    typeEl.appendChild(optPara);

    const optHead = document.createElement('option');
    optHead.value = 'heading';
    optHead.textContent = 'শিরোনাম (Heading)';
    typeEl.appendChild(optHead);

    let restored = false;
    if (prevVal) {
        for (let i = 0; i < typeEl.options.length; i++) {
            if (typeEl.options[i].value === prevVal) {
                typeEl.value = prevVal;
                restored = true;
                break;
            }
        }
    }
    if (!restored) {
        if (hasToc) {
            typeEl.value = 'toc-chap-0';
        } else if (hasChapters) {
            typeEl.value = 'book-chap-' + BOOK_CHAP;
        }
    }
    typeEl.dataset.populated = '1';
}

function updateGotoInputs() {
    const typeEl = document.getElementById('bsGotoType');
    const numRow = document.getElementById('bsGotoNumberRow');
    const selRow = document.getElementById('bsGotoSelectRow');
    const numInp = document.getElementById('bsGotoNumber');
    const selInp = document.getElementById('bsGotoSelect');
    const btnPrev = document.getElementById('bsBtnGotoPrev');
    const statusEl = document.getElementById('bsGotoStatus');
    if (!typeEl || !selInp) return;

    if (typeEl.dataset.populated !== '1') {
        populateGotoTypeOptions(false);
    }

    const kind = typeEl.value;
    if (statusEl) statusEl.textContent = '';

    if (kind === 'paragraph') {
        const paras = getGotoParagraphs();
        if (numRow) numRow.style.display = 'flex';
        if (selRow) selRow.style.display = 'none';
        if (btnPrev) btnPrev.style.display = 'inline-block';
        if (numInp) {
            numInp.max = Math.max(1, paras.length);
            if (!numInp.value || Number(numInp.value) < 1) numInp.value = 1;
        }
        if (statusEl) statusEl.textContent = 'মোট অনুচ্ছেদ: ' + paras.length;
    } else if (kind === 'heading') {
        const heads = getGotoHeadings();
        if (numRow) numRow.style.display = 'none';
        if (selRow) selRow.style.display = 'flex';
        if (btnPrev) btnPrev.style.display = 'none';
        selInp.innerHTML = '';
        if (!heads.length) {
            const opt = document.createElement('option');
            opt.value = '';
            opt.textContent = 'কোনো শিরোনাম পাওয়া যায়নি';
            selInp.appendChild(opt);
        } else {
            heads.forEach(function (h, i) {
                const opt = document.createElement('option');
                opt.value = String(i);
                const txt = (h.textContent || '').replace(/\s+/g, ' ').trim();
                opt.textContent = (i + 1) + '. ' + (txt.length > 65 ? txt.slice(0, 65) + '…' : txt);
                selInp.appendChild(opt);
            });
        }
        if (statusEl) statusEl.textContent = 'মোট শিরোনাম: ' + heads.length;
    } else if (kind.indexOf('toc-chap-') === 0) {
        const ci = parseInt(kind.slice(9), 10);
        const ch = (Array.isArray(BOOK_TOC) && BOOK_TOC[ci]) ? BOOK_TOC[ci] : null;
        const subs = (ch && Array.isArray(ch.subs)) ? ch.subs : [];
        if (numRow) numRow.style.display = 'none';
        if (selRow) selRow.style.display = 'flex';
        if (btnPrev) btnPrev.style.display = 'none';
        selInp.innerHTML = '';
        if (subs.length) {
            subs.forEach(function (sh, si) {
                const opt = document.createElement('option');
                opt.value = 'toc-sub-' + ci + '-' + si;
                const txt = String(sh || '').replace(/\s+/g, ' ').trim();
                opt.textContent = (si + 1) + '. ' + (txt.length > 75 ? txt.slice(0, 75) + '…' : txt);
                selInp.appendChild(opt);
            });
            if (statusEl) statusEl.textContent = 'মোট উপশিরোনাম: ' + subs.length;
        } else {
            const opt = document.createElement('option');
            opt.value = 'toc-chap-' + ci;
            opt.textContent = 'অধ্যায়ের শুরু (' + (ch ? ch.title : '') + ')';
            selInp.appendChild(opt);
            if (statusEl) statusEl.textContent = 'এই অধ্যায়ে কোনো উপশিরোনাম নেই';
        }
    } else if (kind === 'toc-appendix') {
        const apps = Array.isArray(BOOK_APPENDIX_TOC) ? BOOK_APPENDIX_TOC : [];
        if (numRow) numRow.style.display = 'none';
        if (selRow) selRow.style.display = 'flex';
        if (btnPrev) btnPrev.style.display = 'none';
        selInp.innerHTML = '';
        apps.forEach(function (appTitle, ai) {
            const opt = document.createElement('option');
            opt.value = 'toc-app-' + ai;
            const txt = String(appTitle || '').replace(/\s+/g, ' ').trim();
            opt.textContent = (ai + 1) + '. ' + (txt.length > 75 ? txt.slice(0, 75) + '…' : txt);
            selInp.appendChild(opt);
        });
        if (statusEl) statusEl.textContent = 'মোট পরিশিষ্ট: ' + apps.length;
    } else if (kind.indexOf('book-chap-') === 0) {
        const chapIdx = parseInt(kind.slice(10), 10);
        if (numRow) numRow.style.display = 'none';
        if (selRow) selRow.style.display = 'flex';
        if (btnPrev) btnPrev.style.display = 'none';
        selInp.innerHTML = '';
        if (chapIdx === Number(BOOK_CHAP)) {
            const heads = getGotoHeadings();
            if (heads.length) {
                heads.forEach(function (h, i) {
                    const opt = document.createElement('option');
                    opt.value = 'head-' + i;
                    const txt = (h.textContent || '').replace(/\s+/g, ' ').trim();
                    opt.textContent = (i + 1) + '. ' + (txt.length > 75 ? txt.slice(0, 75) + '…' : txt);
                    selInp.appendChild(opt);
                });
                if (statusEl) statusEl.textContent = 'মোট উপশিরোনাম: ' + heads.length;
            } else {
                const opt = document.createElement('option');
                opt.value = 'chap-nav-' + chapIdx;
                opt.textContent = 'অধ্যায়ের শুরু';
                selInp.appendChild(opt);
                if (statusEl) statusEl.textContent = 'কোনো উপশিরোনাম পাওয়া যায়নি';
            }
        } else {
            const opt = document.createElement('option');
            opt.value = 'chap-nav-' + chapIdx;
            opt.textContent = 'অধ্যায়ে যান';
            selInp.appendChild(opt);
            if (statusEl) statusEl.textContent = 'অন্য অধ্যায় — যান ক্লিক করলে খুলবে';
        }
    }
}

function flashGotoElement(el) {
    if (!el) return;
    scrollTargetBelowTopbar(el);
    el.classList.remove('mw-note-flash');
    void el.offsetWidth;
    el.classList.add('mw-note-flash');
}

function findTocTargetElement(targetId) {
    if (!targetId) return null;
    let el = document.getElementById(targetId);
    if (el) return el;
    const link = document.querySelector('.mw-toc-list a[data-target="' + targetId + '"]');
    if (link) {
        const key = (link.getAttribute('data-key') || '').trim();
        if (key && typeof tocTargets === 'object' && tocTargets && tocTargets[key]) {
            return tocTargets[key];
        }
    }
    return null;
}

function syncSidebarTocActive(targetId) {
    if (!targetId) return;
    const link = document.querySelector('.mw-toc-list a[data-target="' + targetId + '"]');
    if (!link) return;
    document.querySelectorAll('.mw-toc-list a.active').forEach(function (a) { a.classList.remove('active'); });
    link.classList.add('active');
    const chapLi = link.closest('.mw-toc-chapter');
    if (chapLi && chapLi.classList.contains('collapsed')) {
        chapLi.classList.remove('collapsed');
        const caret = chapLi.querySelector('.mw-caret');
        if (caret) caret.textContent = '▼';
    }
}

function stepGoToParagraph(delta) {
    const numInp = document.getElementById('bsGotoNumber');
    if (!numInp) return;
    const paras = getGotoParagraphs();
    if (!paras.length) return;
    let next = (parseInt(numInp.value, 10) || 1) + delta;
    if (next < 1) next = 1;
    if (next > paras.length) next = paras.length;
    numInp.value = next;
    executeGoTo();
}

function executeGoTo() {
    const typeEl = document.getElementById('bsGotoType');
    const statusEl = document.getElementById('bsGotoStatus');
    if (!typeEl) return;
    const kind = typeEl.value;
    if (kind === 'paragraph') {
        const paras = getGotoParagraphs();
        const numInp = document.getElementById('bsGotoNumber');
        const idx = (parseInt(numInp ? numInp.value : '1', 10) || 1) - 1;
        if (idx < 0 || idx >= paras.length) {
            if (statusEl) statusEl.textContent = '১ থেকে ' + paras.length + '-এর মধ্যে নম্বর দিন।';
            return;
        }
        flashGotoElement(paras[idx]);
        if (statusEl) statusEl.textContent = '✓ অনুচ্ছেদ ' + (idx + 1) + ' / ' + paras.length;
    } else if (kind === 'heading') {
        const heads = getGotoHeadings();
        const selInp = document.getElementById('bsGotoSelect');
        const idx = parseInt(selInp ? selInp.value : '', 10);
        if (isNaN(idx) || !heads[idx]) return;
        flashGotoElement(heads[idx]);
        if (statusEl) statusEl.textContent = '✓ শিরোনাম ' + (idx + 1) + '-এ যাওয়া হয়েছে';
    } else if (kind.indexOf('toc-chap-') === 0 || kind === 'toc-appendix') {
        const selInp = document.getElementById('bsGotoSelect');
        const targetId = selInp ? selInp.value : '';
        if (!targetId) return;
        if (Number(BOOK_CHAP) !== 0) {
            if (window._mwDirty && !confirm('অধ্যায় পরিবর্তনের আগে আপনার করা পরিবর্তনগুলো সংরক্ষিত হয়নি। সংরক্ষণ না করেই যেতে চান?')) {
                return;
            }
            let href = '?id=' + encodeURIComponent(BOOK_ID) + '&paper=' + encodeURIComponent(BOOK_PAPER) + '&chap=0';
            if (IS_PUBLIC_VIEW) href += '&view=public';
            else if (isEditModeActive()) href += '&edit=1';
            window.location.href = href + '#' + encodeURIComponent(targetId);
            return;
        }
        let targetEl = findTocTargetElement(targetId);
        if (!targetEl && kind.indexOf('toc-chap-') === 0) {
            targetEl = findTocTargetElement(kind);
        }
        if (targetEl) {
            flashGotoElement(targetEl);
            syncSidebarTocActive(targetId);
            const selOpt = selInp.options[selInp.selectedIndex];
            const labelTxt = selOpt ? selOpt.textContent : '';
            if (statusEl) statusEl.textContent = '✓ ' + (labelTxt.length > 45 ? labelTxt.slice(0, 45) + '…' : labelTxt);
        } else {
            if (statusEl) statusEl.textContent = 'নির্বাচিত উপশিরোনামটি পৃষ্ঠায় পাওয়া যায়নি।';
        }
    } else if (kind.indexOf('book-chap-') === 0) {
        const selInp = document.getElementById('bsGotoSelect');
        const val = selInp ? selInp.value : '';
        if (val.indexOf('head-') === 0) {
            const hi = parseInt(val.slice(5), 10);
            const heads = getGotoHeadings();
            if (!isNaN(hi) && heads[hi]) {
                flashGotoElement(heads[hi]);
                if (statusEl) statusEl.textContent = '✓ উপশিরোনাম ' + (hi + 1) + '-এ যাওয়া হয়েছে';
            }
            return;
        }
        const chapIdx = parseInt(kind.slice(10), 10);
        if (isNaN(chapIdx)) return;
        if (chapIdx === Number(BOOK_CHAP)) {
            closeBookSearch();
            window.scrollTo({ top: 0, behavior: 'smooth' });
            return;
        }
        if (window._mwDirty && !confirm('অধ্যায় পরিবর্তনের আগে আপনার করা পরিবর্তনগুলো সংরক্ষিত হয়নি। সংরক্ষণ না করেই যেতে চান?')) {
            return;
        }
        let href = '?id=' + encodeURIComponent(BOOK_ID) + '&paper=' + encodeURIComponent(BOOK_PAPER) + '&chap=' + chapIdx;
        if (IS_PUBLIC_VIEW) href += '&view=public';
        else if (isEditModeActive()) href += '&edit=1';
        window.location.href = href;
    }
}

function escapeHtml(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
}

function highlightSnippet(s) {
    const esc = escapeHtml(String(s == null ? '' : s).replace(/\u00A0/g, ' '));
    if (!searchQuery) return esc;
    const q = escapeHtml(searchQuery.replace(/\u00A0/g, ' ')).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    if (!q) return esc;
    return esc.replace(new RegExp(q, 'gi'), '<mark>$&</mark>');
}

function runBookSearch(q) {
    const rawQuery = String(q == null ? '' : q);
    searchQuery = rawQuery.trim() ? rawQuery : '';
    const resultsEl = document.getElementById('bookSearchResults');
    if (!searchQuery) {
        _openFirstResultWhenLoaded = false;
        clearBookSearchHighlights();
        resultsEl.innerHTML = '<p class="bs-empty">খুঁজতে কিছু লিখুন।</p>';
        return;
    }
    highlightAllInDocument(searchQuery, false);
    if (BOOK_CHAPTERS === null) {
        resultsEl.innerHTML = '<p class="bs-empty">সার্চ ডেটা লোড হচ্ছে...</p>';
        ensureBookChaptersLoaded(function () { runBookSearch(searchQuery); });
        return;
    }
    const edBody = document.getElementById('editableContent');
    if (edBody && (isEditModeActive() || window._mwDirty)) {
        const curPlain = edBody.textContent || '';
        for (let ci = 0; ci < BOOK_CHAPTERS.length; ci++) {
            if (Number(BOOK_CHAPTERS[ci].idx) === Number(BOOK_CHAP)) {
                BOOK_CHAPTERS[ci].plain = curPlain;
                break;
            }
        }
    }
    const matchCase = isMatchCase();
    const wholeWord = isWholeWord();
    const needle = normalizeSearchText(searchQuery, matchCase);
    const out = [];
    BOOK_CHAPTERS.forEach(function (ch) {
        const text = ch.plain || '';
        const lower = normalizeSearchText(text, matchCase);
        const titleMatch = normalizeSearchText(ch.title || '', matchCase).indexOf(needle) !== -1;
        let from = 0, count = 0, snippet = '';
        while (count < 100) {
            const pos = lower.indexOf(needle, from);
            if (pos === -1) break;
            if (!wholeWord || isWholeWordMatch(text, pos, needle.length)) {
                if (count === 0) {
                    const start = Math.max(0, pos - 40);
                    const end = Math.min(text.length, pos + searchQuery.length + 60);
                    snippet = (start > 0 ? '…' : '') + text.slice(start, end).replace(/\s+/g, ' ').trim() + (end < text.length ? '…' : '');
                }
                count++;
            }
            from = pos + searchQuery.length;
        }
        if (count > 0 || titleMatch) {
            if (!snippet) snippet = 'অধ্যায়ের শিরোনামে মিল পাওয়া গেছে।';
            out.push({ idx: ch.idx, title: ch.title, count: count, snippet: snippet });
        }
    });
    if (!out.length) { _openFirstResultWhenLoaded = false; resultsEl.innerHTML = '<p class="bs-empty">কোনো ফলাফল পাওয়া যায়নি।</p>'; return; }
    let html = '<p class="bs-count">মোট ' + out.length + 'টি অধ্যায়ে পাওয়া গেছে:</p>';
    out.forEach(function (r) {
        let link = '?id=' + encodeURIComponent(BOOK_ID) + '&paper=' + encodeURIComponent(BOOK_PAPER) + '&chap=' + r.idx + '&q=' + encodeURIComponent(searchQuery);
        if (IS_PUBLIC_VIEW) link += '&view=public';
        else if (isEditModeActive()) link += '&edit=1';
        html += '<a class="bs-result" data-chap="' + r.idx + '" href="' + link + '" onclick="return handleSearchResultClick(event, ' + r.idx + ', this.href)">'
            + '<span class="bs-rtitle">' + escapeHtml(r.title) + ' <span class="bs-badge">' + (r.count || 'শিরোনাম') + '</span></span>'
            + '<span class="bs-snippet">' + highlightSnippet(r.snippet) + '</span></a>';
    });
    resultsEl.innerHTML = html;
    if (_openFirstResultWhenLoaded) {
        _openFirstResultWhenLoaded = false;
        openFirstSearchResult();
    }
}

let _bookSuggestWordIndex = null;
let _bookSuggestTocItems = null;
let _bsSuggestItems = [];
let _bsSuggestActiveIdx = -1;

function buildBookSuggestIndex() {
    if (_bookSuggestTocItems === null) {
        const tocSet = new Set();
        const tocArr = [];
        if (Array.isArray(BOOK_TOC)) {
            BOOK_TOC.forEach(function (ch) {
                const t = String((ch && ch.title) || '').replace(/\s+/g, ' ').trim();
                if (t && !tocSet.has(t)) {
                    tocSet.add(t);
                    tocArr.push({ text: t, norm: t.toLocaleLowerCase(), type: 'অধ্যায়' });
                }
                if (ch && Array.isArray(ch.subs)) {
                    ch.subs.forEach(function (sh) {
                        const s = String(sh || '').replace(/\s+/g, ' ').trim();
                        if (s && !tocSet.has(s)) {
                            tocSet.add(s);
                            tocArr.push({ text: s, norm: s.toLocaleLowerCase(), type: 'উপশিরোনাম' });
                        }
                    });
                }
            });
        }
        if (Array.isArray(BOOK_APPENDIX_TOC)) {
            BOOK_APPENDIX_TOC.forEach(function (app) {
                const a = String(app || '').replace(/\s+/g, ' ').trim();
                if (a && !tocSet.has(a)) {
                    tocSet.add(a);
                    tocArr.push({ text: a, norm: a.toLocaleLowerCase(), type: 'পরিশিষ্ট' });
                }
            });
        }
        _bookSuggestTocItems = tocArr;
    }

    if (_bookSuggestWordIndex === null && Array.isArray(BOOK_CHAPTERS)) {
        const freq = Object.create(null);
        const orig = Object.create(null);
        const tokenRe = /[^\s.,;:!?'"()\[\]{}<>\/\\|।॥\-–—=+*&^%$#@~`]+/g;
        for (let ci = 0; ci < BOOK_CHAPTERS.length; ci++) {
            const txt = BOOK_CHAPTERS[ci].plain || '';
            let m;
            tokenRe.lastIndex = 0;
            while ((m = tokenRe.exec(txt)) !== null) {
                const w = m[0];
                if (w.length < 2) continue;
                const norm = w.toLocaleLowerCase();
                if (!freq[norm]) {
                    freq[norm] = 1;
                    orig[norm] = w;
                } else {
                    freq[norm]++;
                }
            }
        }
        const arr = [];
        const keys = Object.keys(freq);
        for (let i = 0; i < keys.length; i++) {
            const k = keys[i];
            arr.push({ text: orig[k], norm: k, count: freq[k] });
        }
        arr.sort(function (a, b) { return b.count - a.count; });
        _bookSuggestWordIndex = arr;
    }
}

function getBookAutoSuggestions(rawQ) {
    buildBookSuggestIndex();
    const q = String(rawQ == null ? '' : rawQ).replace(/\s+/g, ' ').trim();
    const needle = q.toLocaleLowerCase();
    const results = [];
    const seen = new Set();

    if (!needle) {
        if (Array.isArray(_bookSuggestTocItems)) {
            for (let i = 0; i < _bookSuggestTocItems.length && results.length < 10; i++) {
                const item = _bookSuggestTocItems[i];
                if (!seen.has(item.norm)) {
                    seen.add(item.norm);
                    results.push({ text: item.text, meta: item.type });
                }
            }
        }
        if (Array.isArray(_bookSuggestWordIndex)) {
            for (let i = 0; i < _bookSuggestWordIndex.length && results.length < 16; i++) {
                const w = _bookSuggestWordIndex[i];
                if (w.text.length >= 3 && !seen.has(w.norm)) {
                    seen.add(w.norm);
                    results.push({ text: w.text, meta: w.count + ' বার' });
                }
            }
        }
        return results;
    }

    if (Array.isArray(_bookSuggestTocItems)) {
        for (let i = 0; i < _bookSuggestTocItems.length && results.length < 5; i++) {
            const item = _bookSuggestTocItems[i];
            if (item.norm.indexOf(needle) !== -1 && !seen.has(item.norm)) {
                seen.add(item.norm);
                results.push({ text: item.text, meta: item.type });
            }
        }
    }

    if (needle.indexOf(' ') !== -1 && Array.isArray(BOOK_CHAPTERS)) {
        const phraseMap = Object.create(null);
        const phraseOrig = Object.create(null);
        for (let ci = 0; ci < BOOK_CHAPTERS.length; ci++) {
            const txt = BOOK_CHAPTERS[ci].plain || '';
            const lower = txt.toLocaleLowerCase();
            let from = 0;
            let guard = 0;
            while (guard < 80) {
                const pos = lower.indexOf(needle, from);
                if (pos === -1) break;
                guard++;
                const slice = txt.slice(pos, Math.min(txt.length, pos + q.length + 32));
                const cleaned = slice.split(/[\r\n।॥.?!;]/)[0].trim();
                const words = cleaned.split(/\s+/).slice(0, q.split(/\s+/).length + 2).join(' ');
                if (words && words.length >= q.length) {
                    const wn = words.toLocaleLowerCase();
                    phraseMap[wn] = (phraseMap[wn] || 0) + 1;
                    if (!phraseOrig[wn]) phraseOrig[wn] = words;
                }
                from = pos + needle.length;
            }
        }
        const phraseKeys = Object.keys(phraseMap).sort(function (a, b) { return phraseMap[b] - phraseMap[a]; });
        for (let i = 0; i < phraseKeys.length && results.length < 15; i++) {
            const pk = phraseKeys[i];
            if (!seen.has(pk)) {
                seen.add(pk);
                results.push({ text: phraseOrig[pk], meta: phraseMap[pk] + ' বার' });
            }
        }
    } else if (Array.isArray(_bookSuggestWordIndex)) {
        const containsMatches = [];
        for (let i = 0; i < _bookSuggestWordIndex.length && results.length < 15; i++) {
            const w = _bookSuggestWordIndex[i];
            if (seen.has(w.norm)) continue;
            const idx = w.norm.indexOf(needle);
            if (idx === 0) {
                seen.add(w.norm);
                results.push({ text: w.text, meta: w.count + ' বার' });
            } else if (idx > 0 && containsMatches.length < 10) {
                containsMatches.push(w);
            }
        }
        for (let i = 0; i < containsMatches.length && results.length < 15; i++) {
            const w = containsMatches[i];
            if (!seen.has(w.norm)) {
                seen.add(w.norm);
                results.push({ text: w.text, meta: w.count + ' বার' });
            }
        }
    }
    return results;
}

function positionBookAutoSuggest() {
    const inp = document.getElementById('bookSearchInput');
    const box = document.getElementById('bsAutoSuggest');
    if (!inp || !box) return;
    const rect = inp.getBoundingClientRect();
    box.style.left = Math.max(8, rect.left) + 'px';
    box.style.top = Math.min(window.innerHeight - 80, rect.bottom + 3) + 'px';
    box.style.width = Math.max(200, rect.width) + 'px';
}

function hideBookAutoSuggest() {
    const box = document.getElementById('bsAutoSuggest');
    if (box) {
        box.classList.remove('show');
        box.innerHTML = '';
    }
    _bsSuggestItems = [];
    _bsSuggestActiveIdx = -1;
}

function renderBookAutoSuggest(q) {
    const box = document.getElementById('bsAutoSuggest');
    const modal = document.getElementById('bookSearchModal');
    if (!box || !modal || modal.style.display === 'none' || _activeSearchTab === 'goto') {
        hideBookAutoSuggest();
        return;
    }
    if (BOOK_CHAPTERS === null) {
        positionBookAutoSuggest();
        box.innerHTML = '<div class="bs-suggest-head">পুরো বইয়ের তথ্য লোড হচ্ছে...</div>';
        box.classList.add('show');
        ensureBookChaptersLoaded(function () {
            const inp = document.getElementById('bookSearchInput');
            renderBookAutoSuggest(inp ? inp.value : q);
        });
        return;
    }
    const items = getBookAutoSuggestions(q);
    _bsSuggestItems = items;
    _bsSuggestActiveIdx = -1;
    if (!items.length) {
        hideBookAutoSuggest();
        return;
    }
    const cleanQ = String(q == null ? '' : q).trim();
    const headLabel = cleanQ ? 'পুরো বই থেকে সাজেশন (' + items.length + ')' : 'পুরো বই থেকে দ্রুত খুঁজুন';
    let html = '<div class="bs-suggest-head">' + headLabel + '</div>';
    const escRe = cleanQ ? new RegExp(cleanQ.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'gi') : null;
    items.forEach(function (it, idx) {
        let disp = escapeHtml(it.text);
        if (escRe) {
            disp = disp.replace(escRe, '<mark>$&</mark>');
        }
        html += '<div class="bs-suggest-item" role="option" data-idx="' + idx + '" onmousedown="event.preventDefault();applyBookAutoSuggestion(' + idx + ')">'
            + '<span class="bs-suggest-text">' + disp + '</span>'
            + '<span class="bs-suggest-meta">' + escapeHtml(it.meta) + '</span>'
            + '</div>';
    });
    box.innerHTML = html;
    positionBookAutoSuggest();
    box.classList.add('show');
}

function applyBookAutoSuggestion(idx) {
    const item = _bsSuggestItems[idx];
    if (!item) return;
    const inp = document.getElementById('bookSearchInput');
    if (inp) {
        inp.value = item.text;
        inp.focus();
    }
    hideBookAutoSuggest();
    runBookSearch(item.text);
}

function toggleBookAutoSuggest() {
    const box = document.getElementById('bsAutoSuggest');
    const inp = document.getElementById('bookSearchInput');
    if (box && box.classList.contains('show')) {
        hideBookAutoSuggest();
        return;
    }
    if (inp) inp.focus();
    renderBookAutoSuggest(inp ? inp.value : '');
}

function onBookSearchInputFocus() {
    const inp = document.getElementById('bookSearchInput');
    renderBookAutoSuggest(inp ? inp.value : '');
}

function onBookSearchInputChange(val) {
    runBookSearch(val);
    renderBookAutoSuggest(val);
}

function handleSearchInputKeydown(e, inputEl) {
    const box = document.getElementById('bsAutoSuggest');
    const isSuggestOpen = !!(box && box.classList.contains('show') && _bsSuggestItems.length > 0);
    if (e.key === 'ArrowDown' && isSuggestOpen) {
        e.preventDefault();
        _bsSuggestActiveIdx = (_bsSuggestActiveIdx + 1) % _bsSuggestItems.length;
        updateSuggestActiveClass();
        return;
    }
    if (e.key === 'ArrowUp' && isSuggestOpen) {
        e.preventDefault();
        _bsSuggestActiveIdx = (_bsSuggestActiveIdx <= 0 ? _bsSuggestItems.length - 1 : _bsSuggestActiveIdx - 1);
        updateSuggestActiveClass();
        return;
    }
    if (e.key === 'Escape' && isSuggestOpen) {
        e.preventDefault();
        e.stopPropagation();
        hideBookAutoSuggest();
        return;
    }
    if (e.key === 'Enter') {
        e.preventDefault();
        if (isSuggestOpen && _bsSuggestActiveIdx >= 0 && _bsSuggestItems[_bsSuggestActiveIdx]) {
            applyBookAutoSuggestion(_bsSuggestActiveIdx);
            return;
        }
        hideBookAutoSuggest();
        if (inputEl && inputEl.value !== searchQuery) {
            runBookSearch(inputEl.value);
        } else {
            findNextFromModal();
        }
    }
}

function updateSuggestActiveClass() {
    const box = document.getElementById('bsAutoSuggest');
    if (!box) return;
    const rows = box.querySelectorAll('.bs-suggest-item');
    rows.forEach(function (el, i) {
        const active = (i === _bsSuggestActiveIdx);
        el.classList.toggle('active', active);
        if (active) el.scrollIntoView({ block: 'nearest' });
    });
}

function handleSearchResultClick(e, chapIdx, href) {
    if (Number(chapIdx) === Number(BOOK_CHAP)) {
        e.preventDefault();
        closeBookSearch();
        jumpToQueryInDocument(searchQuery);
        return false;
    }
    if (isEditModeActive() && href.indexOf('edit=1') === -1) {
        e.preventDefault();
        window.location.href = href + (href.indexOf('?') !== -1 ? '&' : '?') + 'edit=1';
        return false;
    }
    return true;
}

function openFirstSearchResult() {
    const first = document.querySelector('#bookSearchResults .bs-result');
    if (!first) return;
    const chapIdx = Number(first.getAttribute('data-chap'));
    if (chapIdx === Number(BOOK_CHAP)) {
        closeBookSearch();
        jumpToQueryInDocument(searchQuery);
        return;
    }
    let href = first.getAttribute('href');
    if (isEditModeActive() && href.indexOf('edit=1') === -1) {
        href += (href.indexOf('?') !== -1 ? '&' : '?') + 'edit=1';
    }
    window.location.href = href;
}

function jumpToQueryInDocument(q) {
    if (!q || !String(q).trim()) return false;
    searchQuery = String(q);
    if (highlightAllInDocument(searchQuery, true) > 0) {
        return true;
    }
    const body = document.getElementById('editableContent');
    if (!body) return false;
    const needle = q.toLocaleLowerCase();
    const walker = document.createTreeWalker(body, NodeFilter.SHOW_TEXT, null);
    let node;
    const textNodes = [];
    while ((node = walker.nextNode())) {
        const t = node.nodeValue || '';
        const pos = t.toLocaleLowerCase().indexOf(needle);
        if (pos !== -1) {
            return selectAndScrollRange(body, node, pos, node, pos + q.length);
        }
        if (t.length > 0) textNodes.push(node);
    }
    // ফরম্যাটিং ট্যাগের (যেমন span/b) ভেতর ভেঙে থাকা শব্দের জন্য ফলব্যাক
    let combined = '';
    const map = [];
    for (let i = 0; i < textNodes.length; i++) {
        const tn = textNodes[i];
        const start = combined.length;
        combined += tn.nodeValue;
        map.push({ node: tn, start: start, end: combined.length });
    }
    const idx = combined.toLocaleLowerCase().indexOf(needle);
    if (idx === -1) return false;
    const endIdx = idx + q.length;
    let startInfo = null, endInfo = null;
    for (let i = 0; i < map.length; i++) {
        if (!startInfo && idx >= map[i].start && idx < map[i].end) startInfo = map[i];
        if (!endInfo && endIdx > map[i].start && endIdx <= map[i].end) endInfo = map[i];
        if (startInfo && endInfo) break;
    }
    if (startInfo && endInfo) {
        return selectAndScrollRange(body, startInfo.node, idx - startInfo.start, endInfo.node, endIdx - endInfo.start);
    }
    return false;
}

function selectAndScrollRange(body, startNode, startOffset, endNode, endOffset) {
    const range = document.createRange();
    range.setStart(startNode, startOffset);
    range.setEnd(endNode, endOffset);
    if (body.getAttribute('contenteditable') === 'true') {
        body.focus({ preventScroll: true });
    }
    const sel = window.getSelection();
    sel.removeAllRanges();
    sel.addRange(range);
    const rect = range.getBoundingClientRect();
    if (rect && (rect.width > 0 || rect.height > 0)) {
        window.scrollBy({ top: rect.top - window.innerHeight / 2, behavior: 'smooth' });
    } else if (startNode.parentElement) {
        startNode.parentElement.scrollIntoView({ behavior: 'smooth', block: 'center' });
    } else {
        body.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
    return true;
}

// অন্য অধ্যায়ে গিয়ে q প্যারামিটারের শব্দটি সিলেক্ট করে স্ক্রল করা
function selectQueryOnLoad() {
    const params = new URLSearchParams(window.location.search);
    if (params.get('edit') === '1' && !IS_PUBLIC_VIEW) {
        const editTab = document.querySelector('.mw-tab[onclick*="setEditMode(true"]');
        if (editTab && typeof setEditMode === 'function') {
            setEditMode(true, editTab);
        }
    }
    const q = params.get('q');
    if (!q) return;
    jumpToQueryInDocument(q);
}

document.addEventListener('mousedown', function (e) {
    const box = document.getElementById('bsAutoSuggest');
    if (!box || !box.classList.contains('show')) return;
    if (e.target && (e.target.closest('.bs-input-wrap') || e.target.closest('#bsAutoSuggest'))) return;
    hideBookAutoSuggest();
});

window.addEventListener('resize', function () {
    const box = document.getElementById('bsAutoSuggest');
    if (box && box.classList.contains('show')) positionBookAutoSuggest();
});

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
        const box = document.getElementById('bsAutoSuggest');
        if (box && box.classList.contains('show')) {
            hideBookAutoSuggest();
            return;
        }
        closeBookSearch();
        return;
    }
    if ((e.ctrlKey || e.metaKey) && !e.altKey) {
        const k = (e.key || '').toLowerCase();
        if (k === 'h' && !IS_PUBLIC_VIEW) {
            e.preventDefault();
            openBookSearch('replace');
        } else if (k === 'g') {
            e.preventDefault();
            openBookSearch('goto');
        }
    }
});
document.addEventListener('DOMContentLoaded', function () {
    const edBody = document.getElementById('editableContent');
    if (edBody) {
        function trackEditorCursor() {
            const sel = window.getSelection();
            if (sel && sel.rangeCount > 0) {
                const r = sel.getRangeAt(0);
                if (edBody.contains(r.endContainer)) {
                    const off = getCharOffsetInElement(edBody, r.endContainer, r.endOffset);
                    if (off >= 0) _lastSearchCursorOffset = off;
                }
            }
        }
        edBody.addEventListener('input', function () {
            if (searchQuery) _searchDomDirty = true;
            trackEditorCursor();
        });
        edBody.addEventListener('keyup', trackEditorCursor);
        edBody.addEventListener('mouseup', trackEditorCursor);
    }
    // পপ-আপ ড্র্যাগ ও যেকোনো কোনা ধরে ছোট-বড় (রিসাইজ) করার সুবিধা
    const modalHeader = document.getElementById('bsModalHeader');
    const modalBox = document.getElementById('bsModalBox');
    if (modalHeader && modalBox) {
        function anchorModalBox() {
            if (modalBox.style.position !== 'fixed') {
                const rect = modalBox.getBoundingClientRect();
                modalBox.style.position = 'fixed';
                modalBox.style.left = rect.left + 'px';
                modalBox.style.top = rect.top + 'px';
                modalBox.style.width = rect.width + 'px';
                modalBox.style.margin = '0';
                modalBox.style.transform = '';
            }
        }

        let dragging = false, dragStartX = 0, dragStartY = 0, dragOrigLeft = 0, dragOrigTop = 0;
        modalHeader.addEventListener('pointerdown', function (e) {
            if (e.target && e.target.closest('button')) return;
            anchorModalBox();
            dragging = true;
            dragStartX = e.clientX;
            dragStartY = e.clientY;
            dragOrigLeft = parseFloat(modalBox.style.left) || modalBox.getBoundingClientRect().left;
            dragOrigTop = parseFloat(modalBox.style.top) || modalBox.getBoundingClientRect().top;
            e.preventDefault();
        });

        let resizing = false, resizeDir = '', resStartX = 0, resStartY = 0;
        let resOrigLeft = 0, resOrigTop = 0, resOrigW = 0, resOrigH = 0;
        modalBox.querySelectorAll('.bs-resize-handle').forEach(function (handle) {
            handle.addEventListener('pointerdown', function (e) {
                e.preventDefault();
                e.stopPropagation();
                anchorModalBox();
                const rect = modalBox.getBoundingClientRect();
                resizing = true;
                resizeDir = handle.getAttribute('data-dir') || 'se';
                resStartX = e.clientX;
                resStartY = e.clientY;
                resOrigLeft = rect.left;
                resOrigTop = rect.top;
                resOrigW = rect.width;
                resOrigH = rect.height;
                modalBox.classList.add('is-resized');
                document.body.style.userSelect = 'none';
            });
        });

        document.addEventListener('pointermove', function (e) {
            if (dragging) {
                const rect = modalBox.getBoundingClientRect();
                const newLeft = Math.min(Math.max(8, dragOrigLeft + (e.clientX - dragStartX)), Math.max(8, window.innerWidth - rect.width - 8));
                const newTop = Math.min(Math.max(8, dragOrigTop + (e.clientY - dragStartY)), Math.max(8, window.innerHeight - 60));
                modalBox.style.left = newLeft + 'px';
                modalBox.style.top = newTop + 'px';
                return;
            }
            if (!resizing) return;
            const dx = e.clientX - resStartX;
            const dy = e.clientY - resStartY;
            const minW = 260, minH = 210;
            const maxW = Math.max(minW, window.innerWidth - 16);
            const maxH = Math.max(minH, window.innerHeight - 16);

            let newW = resOrigW, newH = resOrigH, newLeft = resOrigLeft, newTop = resOrigTop;
            if (resizeDir.indexOf('e') !== -1) {
                newW = Math.min(Math.max(minW, resOrigW + dx), maxW - resOrigLeft + 8);
            }
            if (resizeDir.indexOf('w') !== -1) {
                const proposedW = resOrigW - dx;
                const clampedW = Math.min(Math.max(minW, proposedW), resOrigLeft + resOrigW - 8);
                newLeft = resOrigLeft + (resOrigW - clampedW);
                newW = clampedW;
            }
            if (resizeDir.indexOf('s') !== -1) {
                newH = Math.min(Math.max(minH, resOrigH + dy), maxH - resOrigTop + 8);
            }
            if (resizeDir.indexOf('n') !== -1) {
                const proposedH = resOrigH - dy;
                const clampedH = Math.min(Math.max(minH, proposedH), resOrigTop + resOrigH - 8);
                newTop = resOrigTop + (resOrigH - clampedH);
                newH = clampedH;
            }
            modalBox.style.left = newLeft + 'px';
            modalBox.style.top = newTop + 'px';
            modalBox.style.width = newW + 'px';
            modalBox.style.height = newH + 'px';
        });

        function stopModalDragResize() {
            if (dragging || resizing) {
                dragging = false;
                resizing = false;
                document.body.style.userSelect = '';
            }
        }
        document.addEventListener('pointerup', stopModalDragResize);
        document.addEventListener('pointercancel', stopModalDragResize);
    }
    selectQueryOnLoad();
});

// মূল লেখা ও টীকার [নম্বর]-এর উপর কার্সার রাখলে গ্রন্থপঞ্জি থেকে সূত্রের বিস্তারিত (সত্যতা) দেখানো
var MW_CITES = <?= json_encode((object)($citeMap ?? []), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
(function () {
    var tip = null, activeRef = null;
    function bn(n) { return String(n).replace(/[0-9]/g, function (d) { return '০১২৩৪৫৬৭৮৯'[d]; }); }
    function getTip() {
        if (!tip) {
            tip = document.createElement('div');
            tip.className = 'mw-cite-tip';
            tip.setAttribute('role', 'tooltip');
            document.body.appendChild(tip);
        }
        return tip;
    }
    // মার্কারের ঠিক আগে থাকা বন্ধনীর উদ্ধৃতি, যেমন (বেদ, ঋগ্বেদ পরিচয়, পৃষ্ঠা-২৬)
    function citeContext(ref) {
        var block = ref.closest('p, li, td, .mw-note-text, h1, h2, h3, h4, h5, h6') || ref.parentNode;
        if (!block) return '';
        var before = '';
        try {
            var range = document.createRange();
            range.setStart(block, 0);
            range.setEndBefore(ref);
            before = range.toString();
        } catch (e) { return ''; }
        before = before.replace(/[\s\[]+$/, '').replace(/[।\.,;]+$/, '').replace(/\s+$/, '');
        if (before.slice(-1) !== ')') return '';
        var depth = 0;
        for (var i = before.length - 1; i >= 0; i--) {
            var c = before.charAt(i);
            if (c === ')') depth++;
            else if (c === '(') { depth--; if (depth === 0) return before.slice(i + 1, before.length - 1).replace(/\s+/g, ' ').trim(); }
        }
        return '';
    }
    function locators(ctx) {
        var re = /(?<![\u0980-\u09FFA-Za-z])(পৃষ্ঠা|পৃ\.|শ্লোক(?:\s*নং)?|আয়াত|আয়াত|সূরা|সূ|ঋ|মন্ত্র|অধ্যায়|অধ্যায়|খণ্ড|পরিচ্ছেদ|হাদিস(?:\s*নং)?|হাদীস(?:\s*নং)?|page|p\.)(?:\s+[^\s,০-৯0-9\-–]+)?\s*[-:–]?\s*[০-৯0-9][০-৯0-9\-–\/,\s]*/gi;
        var out = [], m;
        while ((m = re.exec(ctx)) !== null) out.push(m[0].replace(/[\s,]+$/, ''));
        return out.join(', ');
    }
    function addRow(t, icon, label, value) {
        if (!value) return;
        var row = document.createElement('div');
        row.className = 'mw-cite-row';
        var k = document.createElement('span');
        k.className = 'mw-cite-k';
        k.textContent = icon + ' ' + label + ':';
        row.appendChild(k);
        row.appendChild(document.createTextNode(' ' + value));
        t.appendChild(row);
    }
    function showTip(ref) {
        var num = ref.getAttribute('data-cn');
        var info = MW_CITES[num];
        if (!info) return;
        var t = getTip();
        t.innerHTML = '';
        var head = document.createElement('div');
        head.className = 'mw-cite-tip-num';
        head.textContent = info.auto
            ? '✔ সূত্রতথ্য · বইয়ের উদ্ধৃতি ক্রমিক [' + bn(num) + ']'
            : '✔ সূত্র যাচাই · গ্রন্থপঞ্জি ক্রমিক [' + bn(num) + ']';
        t.appendChild(head);
        var ctx = citeContext(ref);
        addRow(t, '📘', info.auto ? 'উৎস' : 'গ্রন্থ', info.title);
        addRow(t, '✍️', 'লেখক/সম্পাদক', info.author);
        addRow(t, '🗂️', info.auto ? 'ধরন' : 'গ্রন্থপঞ্জির বিভাগ', info.section);
        addRow(t, '🖨️', 'সংস্করণ/মুদ্রণ', info.edition);
        addRow(t, '📅', 'প্রকাশকাল', info.date);
        addRow(t, '🏢', 'প্রকাশক', info.publisher);
        addRow(t, '📍', 'ঠিকানা', info.address);
        addRow(t, '🔢', 'ISBN', info.isbn);
        addRow(t, '🌐', 'অনলাইন উৎস', info.url);
        addRow(t, '📝', 'এখানে উদ্ধৃত অংশ', ctx);
        addRow(t, '📄', 'পৃষ্ঠা/শ্লোক/অধ্যায়', locators(ctx));
        if (info.count) addRow(t, '📊', 'এই বইয়ে মোট উদ্ধৃত', bn(info.count) + ' বার');
        if (info.full) {
            var full = document.createElement('div');
            full.className = 'mw-cite-full';
            full.textContent = (info.auto ? 'পূর্ণ সূত্র: ' : 'গ্রন্থপঞ্জিতে পূর্ণ তথ্য: ') + info.full;
            t.appendChild(full);
        }
        t.classList.add('show');
        if (activeRef && activeRef !== ref) activeRef.classList.remove('is-active');
        activeRef = ref;
        ref.classList.add('is-active');
        var r = ref.getBoundingClientRect();
        var tw = t.offsetWidth, th = t.offsetHeight, gap = 8;
        var left = Math.min(Math.max(8, r.left + r.width / 2 - tw / 2), window.innerWidth - tw - 8);
        var top = r.top - th - gap;
        if (top < 8) top = r.bottom + gap;
        t.style.left = left + 'px';
        t.style.top = top + 'px';
    }
    function hideTip() {
        if (tip) tip.classList.remove('show');
        if (activeRef) activeRef.classList.remove('is-active');
        activeRef = null;
    }
    document.addEventListener('mouseover', function (e) {
        var ref = e.target.closest && e.target.closest('.mw-cite-ref');
        if (ref) showTip(ref);
    });
    document.addEventListener('mouseout', function (e) {
        var ref = e.target.closest && e.target.closest('.mw-cite-ref');
        if (ref && !ref.contains(e.relatedTarget)) hideTip();
    });
    document.addEventListener('focusin', function (e) {
        if (e.target.classList && e.target.classList.contains('mw-cite-ref')) showTip(e.target);
    });
    document.addEventListener('focusout', function (e) {
        if (e.target.classList && e.target.classList.contains('mw-cite-ref')) hideTip();
    });
    // টাচ ডিভাইসে ট্যাপ করলে দেখানো (নোট-আইটেমের স্ক্রল ক্লিক বাধাগ্রস্ত না করে শুধু নম্বরে)
    document.addEventListener('click', function (e) {
        var ref = e.target.closest && e.target.closest('.mw-cite-ref');
        if (ref && !ref.isContentEditable) {
            e.stopPropagation();
            e.preventDefault();
            if (activeRef === ref && tip && tip.classList.contains('show')) hideTip(); else showTip(ref);
        } else if (activeRef) {
            hideTip();
        }
    }, true);
    window.addEventListener('scroll', hideTip, true);
    window.addEventListener('resize', hideTip);
})();

function scrollToNote(el) {
    var anchorId = el.getAttribute('data-anchor') || '';
    if (anchorId) {
        var target = document.getElementById(anchorId);
        if (target) {
            var block = target.closest('p, h1, h2, h3, h4, h5, h6, li') || target;
            block.scrollIntoView({ behavior: 'smooth', block: 'center' });
            block.classList.remove('mw-note-flash');
            void block.offsetWidth;
            block.classList.add('mw-note-flash');
            return;
        }
    }
    var needle = (el.getAttribute('data-needle') || '').replace(/\s+/g, ' ').trim();
    if (!needle) return;
    var body = document.getElementById('editableContent');
    if (!body) return;
    var shortNeedle = needle.slice(0, 32);
    var els = body.querySelectorAll('p, h1, h2, h3, h4, h5, h6, li');
    for (var i = 0; i < els.length; i++) {
        var txt = (els[i].textContent || '').replace(/\s+/g, ' ').trim();
        if (txt.indexOf(shortNeedle) !== -1) {
            els[i].scrollIntoView({ behavior: 'smooth', block: 'center' });
            els[i].classList.remove('mw-note-flash');
            void els[i].offsetWidth;
            els[i].classList.add('mw-note-flash');
            break;
        }
    }
}

function toggleSub(btn) {
    var li = btn.closest('li');
    li.classList.toggle('collapsed');
    btn.textContent = li.classList.contains('collapsed') ? '▸' : '▼';
}

// সূচিপত্রের যেকোনো শিরোনামে ক্লিক করলে লেখার ভেতরে সেই অংশে স্ক্রল করা।
// বইয়ের শুরুর front matter (বাণী ইত্যাদি) ও ছাপা সূচিপত্র বাদ দিয়ে,
// ২-ধাপে ম্যাচ করা হয়: (১) সব অধ্যায়ের সূচনা-শিরোনাম, (২) প্রতি অধ্যায়ের
// উপশিরোনাম নিজ নিজ অধ্যায়ের সীমার ভেতরে।
var tocTargets = {};

function normalizeKey(s) {
    return String(s == null ? '' : s).normalize('NFC')
        .replace(/^[০-৯0-9]+\s*[\.\)।\/]\s*/, '')
        .replace(/\s+/g, '');
}
function bengaliPrefix(s) {
    var m = String(s || '').normalize('NFC').match(/[\u0980-\u09FF]{5}/);
    return m ? m[0] : '';
}

function buildParaIndex() {
    var body = document.getElementById('editableContent');
    if (!body) return null;
    var els = body.querySelectorAll('h1,h2,h3,h4,h5,h6,p');
    var arr = [];
    for (var i = 0; i < els.length; i++) {
        var raw = (els[i].textContent || '').replace(/\s+/g, ' ').trim();
        if (raw) arr.push({ el: els[i], n: normalizeKey(raw), raw: raw });
    }
    return arr;
}

function findInIndex(idx, key, from, end) {
    var kn = normalizeKey(key);
    if (!kn || kn.length < 2) return -1;
    if (end == null) end = idx.length;
    var i, s;
    for (i = from; i < end; i++) if (idx[i].n === kn) return i;
    for (i = from; i < end; i++) {
        s = idx[i].n;
        if (idx[i].raw.length <= 100 && s.length >= 5 && (s.indexOf(kn) === 0 || kn.indexOf(s) === 0)) return i;
    }
    var bp = bengaliPrefix(key);
    if (bp) for (i = from; i < end; i++) if (idx[i].n.indexOf(bp) === 0) return i;
    return -1;
}

function precomputeTocTargets() {
    tocTargets = {};
    var links = Array.prototype.slice.call(document.querySelectorAll('.mw-toc-list a[data-key]'));
    if (!links.length) return;

    // দ্রুত O(1) ম্যাপিং: সার্ভার-সাইডে ইতিমধ্যে id="toc-chap-..." বসানো থাকলে DOM স্ক্যান এড়িয়ে যাওয়া
    var hasServerAnchors = !!document.getElementById('toc-chap-0');
    if (hasServerAnchors) {
        links.forEach(function (a) {
            var tid = (a.getAttribute('data-target') || '').trim();
            var key = (a.getAttribute('data-key') || '').trim();
            if (tid && key) {
                var el = document.getElementById(tid);
                if (el) tocTargets[key] = el;
            }
        });
        return;
    }

    var idx = buildParaIndex();
    if (!idx || !idx.length) return;

    // কনটেন্টের সূচনা: "সূচিপত্র" / "সূচীপত্র" শিরোনামের পরের অনুচ্ছেদ থেকে
    var cs = 0;
    for (var i = 0; i < idx.length; i++) if (idx[i].raw.indexOf('সূচিপত্র') !== -1 || idx[i].raw.indexOf('সূচীপত্র') !== -1) { cs = i + 1; break; }

    var chapLinks = links.filter(function (a) { return a.hasAttribute('data-firstsub'); });

    // ধাপ ১: অধ্যায়ের সূচনা-শিরোনাম (স্বতন্ত্র কার্সর)
    var cCur = cs - 1;
    var chapPos = chapLinks.map(function (a) {
        var key = a.getAttribute('data-firstsub') || a.getAttribute('data-key') || '';
        var p = findInIndex(idx, key, cCur + 1, idx.length);
        if (p >= 0) cCur = p;
        return p;
    });
    for (var c = 0; c < chapPos.length; c++) {
        if (chapPos[c] < 0) {
            for (var d = c + 1; d < chapPos.length; d++) if (chapPos[d] >= 0) { chapPos[c] = chapPos[d]; break; }
        }
    }
    chapLinks.forEach(function (a, ci) {
        if (chapPos[ci] >= 0) tocTargets[a.getAttribute('data-key')] = idx[chapPos[ci]].el;
    });

    // ধাপ ২: উপশিরোনাম — নিজ নিজ অধ্যায়ের সীমার ভেতরে ক্রমানুসারে
    var ci = -1, subCur = 0;
    links.forEach(function (a) {
        if (a.hasAttribute('data-appendix')) return;
        if (a.hasAttribute('data-firstsub')) { ci++; subCur = (chapPos[ci] >= 0 ? chapPos[ci] - 1 : 0); return; }
        if (ci < 0) return;
        var start = chapPos[ci];
        if (start < 0) return;
        var end = (ci + 1 < chapPos.length && chapPos[ci + 1] >= 0) ? chapPos[ci + 1] : idx.length;
        var key = a.getAttribute('data-key') || '';
        var p = findInIndex(idx, key, subCur + 1, end);
        if (p >= 0) { tocTargets[key] = idx[p].el; subCur = p; }
    });

    // যে উপশিরোনাম মেলেনি, তার লিংককে সংশ্লিষ্ট অধ্যায়ের সূচনায় পাঠানো হয়
    ci = -1;
    links.forEach(function (a) {
        if (a.hasAttribute('data-appendix')) return;
        if (a.hasAttribute('data-firstsub')) { ci++; return; }
        var key = a.getAttribute('data-key') || '';
        if (!tocTargets[key] && ci >= 0 && chapPos[ci] >= 0) tocTargets[key] = idx[chapPos[ci]].el;
    });

    // ধাপ ৩: সূচির নিচের পরিশিষ্ট শিরোনামসমূহ — শেষ অধ্যায়ের পর থেকে ক্রমানুসারে
    var appLinks = links.filter(function (a) { return a.hasAttribute('data-appendix'); });
    if (appLinks.length) {
        var lastChapPos = -1;
        for (var k = chapPos.length - 1; k >= 0; k--) {
            if (chapPos[k] >= 0) { lastChapPos = chapPos[k]; break; }
        }
        var appCur = lastChapPos >= 0 ? lastChapPos : cs - 1;
        appLinks.forEach(function (a) {
            var key = a.getAttribute('data-key') || '';
            var p = findInIndex(idx, key, appCur + 1, idx.length);
            if (p >= 0) {
                tocTargets[key] = idx[p].el;
                appCur = p;
            }
        });
    }
}

function closeMobileSidebar() {
    var sb = document.getElementById('mwSidebar');
    if (sb) sb.classList.remove('open');
}

function syncTopbarHeight() {
    var topbar = document.querySelector('.mw-topbar');
    if (!topbar) return;
    var topH = Math.ceil(topbar.getBoundingClientRect().height);
    if (topH > 0) document.documentElement.style.setProperty('--mw-topbar-only-h', topH + 'px');
    var edBar = document.getElementById('mwEditorToolbar');
    var edH = (edBar && edBar.offsetParent !== null) ? Math.ceil(edBar.getBoundingClientRect().height) : 0;
    var totalH = topH + edH;
    if (totalH > 0) document.documentElement.style.setProperty('--mw-topbar-h', totalH + 'px');
}

function scrollTargetBelowTopbar(target) {
    if (!target) return;
    syncTopbarHeight();
    var topbar = document.querySelector('.mw-topbar');
    var edBar = document.getElementById('mwEditorToolbar');
    var topbarH = (topbar ? topbar.getBoundingClientRect().height : 0) +
        (edBar && edBar.offsetParent !== null ? edBar.getBoundingClientRect().height : 0);
    var rect = target.getBoundingClientRect();
    var y = window.pageYOffset + rect.top - topbarH - 16;
    window.scrollTo({ top: Math.max(0, y), behavior: 'smooth' });
}

function scrollToToc(el) {
    closeMobileSidebar();
    document.querySelectorAll('.mw-toc-list a.active').forEach(function (a) { a.classList.remove('active'); });
    el.classList.add('active');
    var chapLi = el.closest('.mw-toc-chapter');
    if (chapLi && chapLi.classList.contains('collapsed')) {
        chapLi.classList.remove('collapsed');
        var caret = chapLi.querySelector('.mw-caret');
        if (caret) caret.textContent = '▼';
    }
    var targetId = (el.getAttribute('data-target') || '').trim();
    if (targetId) {
        var byId = document.getElementById(targetId);
        if (byId) {
            scrollTargetBelowTopbar(byId);
            return false;
        }
    }
    var key = (el.getAttribute('data-key') || '').trim();
    if (!key) return true;
    var target = tocTargets[key];
    if (target) {
        scrollTargetBelowTopbar(target);
        return false;
    }
    return true;
}

document.addEventListener('DOMContentLoaded', function () {
    syncTopbarHeight();
    var topbar = document.querySelector('.mw-topbar');
    var edBar = document.getElementById('mwEditorToolbar');
    if (typeof ResizeObserver !== 'undefined') {
        var ro = new ResizeObserver(syncTopbarHeight);
        if (topbar) ro.observe(topbar);
        if (edBar) ro.observe(edBar);
    }
});
window.addEventListener('resize', syncTopbarHeight);
window.addEventListener('load', syncTopbarHeight);

document.addEventListener('click', function (e) {
    var sb = document.getElementById('mwSidebar');
    if (!sb || !sb.classList.contains('open')) return;
    if (sb.contains(e.target) || e.target.closest('.mw-menu-btn')) return;
    sb.classList.remove('open');
});

window.addEventListener('load', function () {
    if (typeof requestIdleCallback === 'function') {
        requestIdleCallback(precomputeTocTargets, { timeout: 500 });
    } else {
        setTimeout(precomputeTocTargets, 0);
    }
});

function setEditMode(on, btn) {
    var titleEl = document.getElementById('editableTitle');
    if (titleEl) titleEl.setAttribute('contenteditable', on ? 'true' : 'false');
    var bodyEl = document.getElementById('editableContent');
    if (bodyEl) {
        bodyEl.setAttribute('contenteditable', on ? 'true' : 'false');
        if (!on) bodyEl.style.cursor = '';
    }
    var edBar = document.getElementById('mwEditorToolbar');
    if (edBar) edBar.classList.toggle('is-editing', !!on);
    var guide = document.getElementById('mwColResizeGuide');
    if (!on && guide) guide.style.display = 'none';
    document.querySelectorAll('.mw-tab').forEach(function (t) { t.classList.remove('active'); });
    if (btn) btn.classList.add('active');
}

/* ---------- ফুল এডিটর টুলবার লজিক ---------- */
var _savedEdRange = null;

function isNodeInEditor(node) {
    var bodyEl = document.getElementById('editableContent');
    var titleEl = document.getElementById('editableTitle');
    if (!node) return false;
    return (bodyEl && bodyEl.contains(node)) || (titleEl && titleEl.contains(node));
}

function saveEditorSelection() {
    var sel = window.getSelection();
    if (!sel || sel.rangeCount === 0) return;
    var range = sel.getRangeAt(0);
    if (isNodeInEditor(range.commonAncestorContainer)) {
        _savedEdRange = range.cloneRange();
    }
}

function restoreEditorSelection() {
    var bodyEl = document.getElementById('editableContent');
    if (_savedEdRange) {
        var sel = window.getSelection();
        if (sel) {
            sel.removeAllRanges();
            sel.addRange(_savedEdRange);
        }
    } else if (bodyEl) {
        bodyEl.focus();
    }
}

function ensureEditMode() {
    var bodyEl = document.getElementById('editableContent');
    if (!bodyEl) return false;
    if (bodyEl.getAttribute('contenteditable') !== 'true') {
        var editTab = document.querySelector('.mw-tab[onclick*="setEditMode(true"]');
        setEditMode(true, editTab);
    }
    restoreEditorSelection();
    return true;
}

function execEd(cmd, value) {
    if (!ensureEditMode()) return;
    document.execCommand('styleWithCSS', false, true);
    document.execCommand(cmd, false, value !== undefined ? value : null);
    window._mwDirty = true;
    saveEditorSelection();
    updateToolbarState();
}

function execEdBlock(tag) {
    if (!tag || !ensureEditMode()) return;
    document.execCommand('formatBlock', false, '<' + tag + '>');
    window._mwDirty = true;
    saveEditorSelection();
    updateToolbarState();
}

function applyFontSize(px) {
    px = parseInt(px, 10);
    if (!px || isNaN(px) || !ensureEditMode()) return;
    var sel = window.getSelection();
    var bodyEl = document.getElementById('editableContent');
    if (!sel || !bodyEl) return;

    if (sel.isCollapsed) {
        var span = document.createElement('span');
        span.style.fontSize = px + 'px';
        span.appendChild(document.createTextNode('\u200B'));
        var range = sel.getRangeAt(0);
        range.insertNode(span);
        range.setStart(span.firstChild, 1);
        range.collapse(true);
        sel.removeAllRanges();
        sel.addRange(range);
    } else {
        document.execCommand('styleWithCSS', false, false);
        document.execCommand('fontSize', false, '7');
        var fonts = bodyEl.querySelectorAll('font[size="7"]');
        var lastEl = null;
        fonts.forEach(function (f) {
            var sp = document.createElement('span');
            sp.style.fontSize = px + 'px';
            while (f.firstChild) sp.appendChild(f.firstChild);
            f.parentNode.replaceChild(sp, f);
            lastEl = sp;
        });
        if (lastEl) {
            var r = document.createRange();
            r.selectNodeContents(lastEl);
            sel.removeAllRanges();
            sel.addRange(r);
        }
    }
    var sizeSel = document.getElementById('edFontSize');
    if (sizeSel) {
        var opt = sizeSel.querySelector('option[value="' + px + '"]');
        sizeSel.value = opt ? String(px) : '';
    }
    window._mwDirty = true;
    saveEditorSelection();
}

function getCurrentSelectionFontSize() {
    var sel = window.getSelection();
    var node = sel && sel.anchorNode ? sel.anchorNode : null;
    if (node && node.nodeType === 3) node = node.parentNode;
    if (node && node.nodeType === 1 && isNodeInEditor(node)) {
        var fs = parseFloat(window.getComputedStyle(node).fontSize);
        if (!isNaN(fs) && fs > 0) return Math.round(fs);
    }
    return 18;
}

function stepFontSize(delta) {
    if (!ensureEditMode()) return;
    var cur = getCurrentSelectionFontSize();
    var next = Math.max(10, Math.min(72, cur + delta));
    applyFontSize(next);
}

function applyTextColor(color) {
    var bar = document.getElementById('edForeColorBar');
    if (bar) bar.style.background = color;
    execEd('foreColor', color);
}

function applyBackColor(color) {
    var bar = document.getElementById('edBackColorBar');
    if (bar) bar.style.background = color;
    if (!ensureEditMode()) return;
    document.execCommand('styleWithCSS', false, true);
    if (!document.execCommand('hiliteColor', false, color)) {
        document.execCommand('backColor', false, color);
    }
    window._mwDirty = true;
    saveEditorSelection();
}

function insertEdLink() {
    if (!ensureEditMode()) return;
    var url = window.prompt('লিংকের URL লিখুন (যেমন: https://example.com):', 'https://');
    if (!url || url === 'https://') return;
    restoreEditorSelection();
    document.execCommand('createLink', false, url);
    window._mwDirty = true;
    saveEditorSelection();
}

function insertEdImage() {
    if (!ensureEditMode()) return;
    var url = window.prompt('ছবির URL লিখুন:', '');
    if (!url) return;
    restoreEditorSelection();
    document.execCommand('insertImage', false, url);
    window._mwDirty = true;
    saveEditorSelection();
}

/* ---------- Word-এর মতো টেবিল টুল ---------- */
var MW_TBL_CELL_STYLE = 'border:1px solid #cbd5e1; padding:6px 10px; vertical-align:top;';
var MW_TBL_HEAD_STYLE = MW_TBL_CELL_STYLE + ' background:#f1f5f9; font-weight:700;';
var MW_BN_DIGITS = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];

function mwBnNum(n) {
    return String(n).replace(/\d/g, function (d) { return MW_BN_DIGITS[+d]; });
}

function mwEscHtml(s) {
    return String(s == null ? '' : s)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

/* data: 2D array; opts: {header, striped, boldLastRow, firstColHead} */
function mwBuildTableHtml(data, opts) {
    opts = opts || {};
    var cols = 0;
    data.forEach(function (row) { cols = Math.max(cols, row.length); });
    if (!data.length || !cols) return '';
    var html = '<table style="width:100%; border-collapse:collapse; margin:12px 0;"><tbody>';
    data.forEach(function (row, r) {
        var isHead = !!opts.header && r === 0;
        var isLast = !!opts.boldLastRow && r === data.length - 1;
        var trStyle = (opts.striped && !isHead && r % 2 === 0) ? ' style="background:#f8fafc;"' : '';
        html += '<tr' + trStyle + '>';
        for (var c = 0; c < cols; c++) {
            var txt = row[c] != null ? String(row[c]) : '';
            var useTh = isHead || (opts.firstColHead && c === 0);
            var tag = useTh ? 'th' : 'td';
            var style = useTh ? MW_TBL_HEAD_STYLE : MW_TBL_CELL_STYLE;
            if (isLast) style += ' font-weight:700; border-top:2px solid #64748b;';
            html += '<' + tag + ' style="' + style + '">' + (txt.trim() ? mwEscHtml(txt) : '<br>') + '</' + tag + '>';
        }
        html += '</tr>';
    });
    return html + '</tbody></table><p><br></p>';
}

function mwInsertTableHtml(html, range) {
    if (!html || !ensureEditMode()) return;
    if (range) _savedEdRange = range;
    restoreEditorSelection();
    document.execCommand('insertHTML', false, html);
    window._mwDirty = true;
    saveEditorSelection();
    closeTableMenu();
}

function mwEmptyGrid(rows, cols, header) {
    var data = [];
    for (var r = 0; r < rows; r++) {
        var row = [];
        for (var c = 0; c < cols; c++) row.push(header && r === 0 ? 'শিরোনাম ' + mwBnNum(c + 1) : '');
        data.push(row);
    }
    return data;
}

function insertEdTable(rows, cols, header) {
    rows = Math.max(1, Math.min(parseInt(rows, 10) || 3, 60));
    cols = Math.max(1, Math.min(parseInt(cols, 10) || 3, 20));
    mwInsertTableHtml(mwBuildTableHtml(mwEmptyGrid(rows, cols, header !== false), { header: header !== false }));
}

/* ---- ড্রপডাউন ও গ্রিড ---- */
function buildTableGridPicker() {
    var grid = document.getElementById('mwTblGrid');
    if (!grid || grid.childElementCount) return;
    var ROWS = 8, COLS = 10;
    var label = document.getElementById('mwTblGridLabel');
    for (var r = 1; r <= ROWS; r++) {
        for (var c = 1; c <= COLS; c++) {
            var s = document.createElement('span');
            s.dataset.r = r;
            s.dataset.c = c;
            grid.appendChild(s);
        }
    }
    function paint(rr, cc) {
        grid.querySelectorAll('span').forEach(function (s) {
            s.classList.toggle('on', +s.dataset.r <= rr && +s.dataset.c <= cc);
        });
        if (label) label.textContent = rr ? (mwBnNum(cc) + ' × ' + mwBnNum(rr) + ' টেবিল') : 'টেবিল যুক্ত করুন';
    }
    grid.addEventListener('mouseover', function (e) {
        var s = e.target.closest('span');
        if (s) paint(+s.dataset.r, +s.dataset.c);
    });
    grid.addEventListener('mouseleave', function () { paint(0, 0); });
    grid.addEventListener('click', function (e) {
        var s = e.target.closest('span');
        if (!s) return;
        insertEdTable(+s.dataset.r, +s.dataset.c, true);
        paint(0, 0);
    });
}

function toggleTableMenu(e) {
    if (e) e.stopPropagation();
    var dd = document.getElementById('mwTblDd');
    if (!dd) return;
    if (dd.classList.contains('open')) { closeTableMenu(); return; }
    buildTableGridPicker();
    dd.classList.add('open');
    document.getElementById('mwTblBtn').setAttribute('aria-expanded', 'true');
    var menu = document.getElementById('mwTblMenu');
    menu.style.left = '0';
    menu.style.right = 'auto';
    var rect = menu.getBoundingClientRect();
    if (rect.right > window.innerWidth - 8) {
        menu.style.left = 'auto';
        menu.style.right = '0';
    }
    var sub = menu.querySelector('.mw-tbl-sub');
    if (sub) {
        var openLeft = menu.getBoundingClientRect().right + 240 > window.innerWidth;
        sub.style.left = openLeft ? 'auto' : '100%';
        sub.style.right = openLeft ? '100%' : 'auto';
    }
}

function closeTableMenu() {
    var dd = document.getElementById('mwTblDd');
    if (!dd || !dd.classList.contains('open')) return;
    dd.classList.remove('open');
    var btn = document.getElementById('mwTblBtn');
    if (btn) btn.setAttribute('aria-expanded', 'false');
}

document.addEventListener('mousedown', function (e) {
    var dd = document.getElementById('mwTblDd');
    if (dd && dd.classList.contains('open') && !dd.contains(e.target)) closeTableMenu();
});
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeTableMenu();
});

/* ---- লেখা থেকে টেবিল ---- */
function mwParseTextToRows(text, sep) {
    var lines = String(text || '').replace(/\r\n?/g, '\n').replace(/\u00a0/g, ' ').split('\n')
        .filter(function (l) { return l.trim() !== ''; });
    if (!lines.length) return [];
    if (sep === 'auto') {
        var joined = lines.join('\n');
        if (joined.indexOf('\t') !== -1) sep = 'tab';
        else if (lines.filter(function (l) { return l.indexOf('|') !== -1; }).length >= Math.ceil(lines.length / 2)) sep = 'pipe';
        else if (lines.filter(function (l) { return / {2,}/.test(l.trim()); }).length >= Math.ceil(lines.length / 2)) sep = 'spaces';
        else if (lines.filter(function (l) { return l.indexOf(',') !== -1; }).length === lines.length) sep = 'comma';
        else sep = 'spaces';
    }
    var rows = [];
    lines.forEach(function (l) {
        var cells;
        if (sep === 'tab') cells = l.split('\t');
        else if (sep === 'pipe') {
            var t = l.trim();
            if (/^\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?$/.test(t)) return; // markdown separator line
            t = t.replace(/^\|/, '').replace(/\|$/, '');
            cells = t.split('|');
        } else if (sep === 'comma') cells = l.split(',');
        else if (sep === 'semicolon') cells = l.split(';');
        else if (sep === 'spaces') cells = l.trim().split(/ {2,}|\t+/);
        else cells = l.split(sep);
        rows.push(cells.map(function (c) { return c.trim(); }));
    });
    return rows;
}

function mwSelectionText(range) {
    if (!range || range.collapsed) return '';
    var holder = document.createElement('div');
    holder.style.cssText = 'position:fixed; left:-99999px; top:0; white-space:pre-wrap;';
    holder.appendChild(range.cloneContents());
    holder.querySelectorAll('td, th').forEach(function (cell) {
        if (cell.nextElementSibling) cell.appendChild(document.createTextNode('\t'));
    });
    document.body.appendChild(holder);
    var txt = holder.innerText;
    holder.remove();
    return txt;
}

/* ---- ডায়ালগ ---- */
function openTableDialog(kind) {
    closeTableMenu();
    if (!ensureEditMode()) return;
    var range = _savedEdRange ? _savedEdRange.cloneRange() : null;
    var bg = document.createElement('div');
    bg.className = 'mw-tbl-modal-bg';
    var title, body;
    var sepSelect = '<label>বিভাজক (কলাম আলাদা করবে): <select data-f="sep">' +
        '<option value="auto">স্বয়ংক্রিয়</option><option value="tab">ট্যাব (Excel)</option>' +
        '<option value="pipe">| (খাড়া দাগ)</option><option value="comma">, (কমা)</option>' +
        '<option value="semicolon">; (সেমিকোলন)</option><option value="spaces">২+ স্পেস</option></select></label>';
    var headerChk = '<label><input type="checkbox" data-f="header" checked> প্রথম সারি শিরোনাম</label>';
    if (kind === 'insert') {
        title = 'টেবিল যুক্ত করুন';
        body = '<label>কলাম সংখ্যা: <input type="number" data-f="cols" min="1" max="20" value="3"></label>' +
            '<label>সারি সংখ্যা: <input type="number" data-f="rows" min="1" max="60" value="3"></label>' + headerChk;
    } else {
        var sel = kind === 'convert' ? mwSelectionText(range) : '';
        title = kind === 'convert' ? 'লেখাকে টেবিলে রূপান্তর' : 'Excel / স্প্রেডশিট থেকে পেস্ট';
        body = '<div class="mw-tbl-hint">' + (kind === 'convert'
                ? 'ভাঙা টেবিলের লেখা সিলেক্ট করে এখানে আনুন। প্রতিটি লাইন = একটি সারি; বিভাজক দিয়ে কলাম আলাদা হবে।'
                : 'Excel, Google Sheets বা Word টেবিল কপি করে নিচে পেস্ট করুন (Ctrl+V)।') + '</div>' +
            '<textarea data-f="text" placeholder="নাম\tবয়স\tশহর&#10;করিম\t৩০\tঢাকা">' + mwEscHtml(sel) + '</textarea>' +
            sepSelect + headerChk + '<div class="mw-tbl-hint" data-f="preview"></div>';
    }
    bg.innerHTML = '<div class="mw-tbl-modal" role="dialog" aria-modal="true"><h3>' + title + '</h3>' + body +
        '<div class="mw-tbl-modal-actions"><button type="button" data-a="cancel">বাতিল</button>' +
        '<button type="button" class="primary" data-a="ok">ঠিক আছে</button></div></div>';
    document.body.appendChild(bg);
    var f = function (name) { return bg.querySelector('[data-f="' + name + '"]'); };
    var close = function () { bg.remove(); _savedEdRange = range; restoreEditorSelection(); };
    var updatePreview = function () {
        if (!f('preview')) return;
        var rows = mwParseTextToRows(f('text').value, f('sep').value);
        var cols = 0;
        rows.forEach(function (r) { cols = Math.max(cols, r.length); });
        f('preview').textContent = rows.length ? ('ফলাফল: ' + mwBnNum(cols) + ' কলাম × ' + mwBnNum(rows.length) + ' সারি') : '';
    };
    if (f('text')) {
        f('text').addEventListener('input', updatePreview);
        f('sep').addEventListener('change', updatePreview);
        f('text').addEventListener('keydown', function (e) {
            if (e.key === 'Tab') {
                e.preventDefault();
                var ta = e.target, s = ta.selectionStart;
                ta.value = ta.value.slice(0, s) + '\t' + ta.value.slice(ta.selectionEnd);
                ta.selectionStart = ta.selectionEnd = s + 1;
                updatePreview();
            }
        });
        updatePreview();
    }
    bg.addEventListener('mousedown', function (e) { if (e.target === bg) close(); });
    bg.addEventListener('keydown', function (e) { if (e.key === 'Escape') { e.stopPropagation(); close(); } });
    bg.querySelector('[data-a="cancel"]').onclick = close;
    bg.querySelector('[data-a="ok"]').onclick = function () {
        var header = f('header').checked;
        bg.remove();
        _savedEdRange = range;
        if (kind === 'insert') {
            insertEdTable(f('rows').value, f('cols').value, header);
            return;
        }
        var rows = mwParseTextToRows(f('text').value, f('sep').value);
        if (!rows.length) { restoreEditorSelection(); return; }
        mwInsertTableHtml(mwBuildTableHtml(rows, { header: header }), range);
    };
    var first = bg.querySelector('textarea, input');
    if (first) { first.focus(); if (first.select && first.tagName === 'INPUT') first.select(); }
}

/* ---- দ্রুত টেবিল ---- */
function insertQuickTable(kind) {
    var data, opts = { header: true };
    if (kind === 'simple') {
        data = mwEmptyGrid(4, 3, true);
    } else if (kind === 'striped') {
        data = [['ক্রম', 'নাম', 'বিবরণ', 'মন্তব্য']];
        for (var i = 1; i <= 6; i++) data.push([mwBnNum(i), '', '', '']);
        opts.striped = true;
    } else if (kind === 'keyvalue') {
        data = [['বিষয়', 'বিবরণ'], ['', ''], ['', ''], ['', ''], ['', '']];
        opts.firstColHead = true;
    } else if (kind === 'matrix') {
        data = [['', 'কলাম ক', 'কলাম খ', 'কলাম গ', 'কলাম ঘ']];
        ['সারি ১', 'সারি ২', 'সারি ৩', 'সারি ৪'].forEach(function (r) { data.push([r, '', '', '', '']); });
        opts.firstColHead = true;
    } else if (kind === 'numbered') {
        data = [['ক্রম', 'বিষয়', 'বিবরণ']];
        for (var n = 1; n <= 5; n++) data.push([mwBnNum(n), '', '']);
    } else if (kind === 'calendar') {
        var now = new Date();
        var months = ['জানুয়ারি', 'ফেব্রুয়ারি', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগস্ট', 'সেপ্টেম্বর', 'অক্টোবর', 'নভেম্বর', 'ডিসেম্বর'];
        var firstDay = new Date(now.getFullYear(), now.getMonth(), 1).getDay();
        var days = new Date(now.getFullYear(), now.getMonth() + 1, 0).getDate();
        data = [['রবি', 'সোম', 'মঙ্গল', 'বুধ', 'বৃহঃ', 'শুক্র', 'শনি']];
        var week = [];
        for (var b = 0; b < firstDay; b++) week.push('');
        for (var d = 1; d <= days; d++) {
            week.push(mwBnNum(d));
            if (week.length === 7) { data.push(week); week = []; }
        }
        if (week.length) { while (week.length < 7) week.push(''); data.push(week); }
        mwInsertTableHtml('<p style="text-align:center;"><b>' + months[now.getMonth()] + ' ' + mwBnNum(now.getFullYear()) + '</b></p>' + mwBuildTableHtml(data, opts));
        return;
    } else if (kind === 'tabular') {
        data = [['বিবরণ', 'পরিমাণ', 'মূল্য'], ['', '', ''], ['', '', ''], ['', '', ''], ['মোট', '', '']];
        opts.boldLastRow = true;
    } else {
        return;
    }
    mwInsertTableHtml(mwBuildTableHtml(data, opts));
}

/* ---- বর্তমান টেবিলে কাজ ---- */
function mwCurrentCell() {
    var bodyEl = document.getElementById('editableContent');
    var node = null;
    var sel = window.getSelection();
    if (sel && sel.rangeCount && bodyEl && bodyEl.contains(sel.anchorNode)) node = sel.anchorNode;
    else if (_savedEdRange) node = _savedEdRange.startContainer;
    if (node && node.nodeType === 3) node = node.parentNode;
    var cell = node && node.closest ? node.closest('td, th') : null;
    return (cell && bodyEl && bodyEl.contains(cell)) ? cell : null;
}

function mwTableMap(table) {
    var rows = Array.prototype.filter.call(table.rows, function (tr) { return tr.closest('table') === table; });
    var grid = [], info = new Map(), cols = 0;
    rows.forEach(function (tr, r) {
        grid[r] = grid[r] || [];
        var c = 0;
        Array.prototype.forEach.call(tr.cells, function (cell) {
            while (grid[r][c]) c++;
            var rs = Math.max(1, Math.min(cell.rowSpan || 1, rows.length - r));
            var cs = Math.max(1, cell.colSpan || 1);
            info.set(cell, { r0: r, c0: c, rs: rs, cs: cs });
            for (var i = 0; i < rs; i++) {
                grid[r + i] = grid[r + i] || [];
                for (var j = 0; j < cs; j++) grid[r + i][c + j] = cell;
            }
            c += cs;
        });
    });
    grid.forEach(function (row) { cols = Math.max(cols, row.length); });
    return { rows: rows, grid: grid, info: info, cols: cols };
}

function mwNewCell(tag, rowspan) {
    var cell = document.createElement(tag || 'td');
    cell.setAttribute('style', tag === 'th' ? MW_TBL_HEAD_STYLE : MW_TBL_CELL_STYLE);
    if (rowspan > 1) cell.rowSpan = rowspan;
    cell.innerHTML = '<br>';
    return cell;
}

function mwTableOuter(table) {
    var p = table.parentElement;
    return (p && p.classList.contains('mw-table-wrap') && p.children.length === 1) ? p : table;
}

function mwIsBlankNode(n) {
    if (n.nodeType === 3) return !n.textContent.trim();
    if (n.nodeType !== 1) return true;
    if (n.matches('table, img, hr, iframe, video, svg') || n.querySelector('table, img, hr, iframe, video, svg')) return false;
    return !n.textContent.replace(/\u200B/g, '').trim();
}

function mwNextTable(table) {
    var outer = mwTableOuter(table);
    var blanks = [];
    var n = outer.nextSibling;
    while (n && mwIsBlankNode(n)) { blanks.push(n); n = n.nextSibling; }
    if (!n || n.nodeType !== 1) return null;
    var next = n.tagName === 'TABLE' ? n : (n.classList.contains('mw-table-wrap') ? n.querySelector(':scope > table') : null);
    return next ? { table: next, outer: n, blanks: blanks } : null;
}

function mwPadTable(table) {
    var map = mwTableMap(table);
    var cols = map.cols;
    map.rows.forEach(function (tr, r) {
        if (!tr.cells.length) { tr.remove(); return; }
        var missing = 0;
        for (var c = 0; c < cols; c++) if (!map.grid[r] || !map.grid[r][c]) missing++;
        var tag = tr.cells[tr.cells.length - 1].tagName.toLowerCase();
        for (var k = 0; k < missing; k++) tr.appendChild(mwNewCell(tag));
    });
    map.info.forEach(function (inf, cell) { if ((cell.rowSpan || 1) > inf.rs) cell.rowSpan = inf.rs; });
}

function mwFixTable(table) {
    var merged = 0;
    var next;
    while ((next = mwNextTable(table)) && confirm('এই টেবিলের ঠিক পরে আরেকটি টেবিল আছে (সম্ভবত ভেঙে আলাদা হয়ে গেছে)। দুটোকে জোড়া লাগাবো?')) {
        var target = table.tBodies.length ? table.tBodies[table.tBodies.length - 1] : table;
        Array.prototype.slice.call(next.table.rows).forEach(function (tr) {
            if (tr.closest('table') === next.table) target.appendChild(tr);
        });
        next.blanks.forEach(function (b) { b.remove(); });
        next.outer.remove();
        merged++;
    }
    var colgroup = table.querySelector(':scope > colgroup');
    if (colgroup) colgroup.remove();
    table.removeAttribute('data-mw-table-resized');
    table.removeAttribute('width');
    table.style.tableLayout = '';
    table.style.width = '100%';
    table.style.maxWidth = '100%';
    table.style.borderCollapse = 'collapse';
    mwPadTable(table);
    table.querySelectorAll('td, th').forEach(function (cell) {
        if (cell.closest('table') !== table) return;
        cell.removeAttribute('width');
        cell.style.width = '';
        if (!cell.style.border && !cell.style.borderTop) cell.style.border = '1px solid #cbd5e1';
        if (!cell.style.padding) cell.style.padding = '6px 10px';
        if (!cell.innerHTML.trim()) cell.innerHTML = '<br>';
    });
    return merged;
}

function mwInsertRowAt(table, b) {
    var map = mwTableMap(table);
    var tr = document.createElement('tr');
    var done = new Set();
    for (var c = 0; c < map.cols; c++) {
        var cell = (b > 0 && b < map.rows.length && map.grid[b]) ? map.grid[b][c] : null;
        var inf = cell ? map.info.get(cell) : null;
        if (inf && inf.r0 < b) {
            if (!done.has(cell)) { cell.rowSpan = inf.rs + 1; done.add(cell); }
            c += inf.cs - 1;
            continue;
        }
        tr.appendChild(mwNewCell('td'));
    }
    var ref = map.rows[b];
    if (ref) ref.parentNode.insertBefore(tr, ref);
    else map.rows[map.rows.length - 1].parentNode.appendChild(tr);
    return tr.cells[0] || null;
}

function mwInsertColAt(table, b) {
    var map = mwTableMap(table);
    var done = new Set(), firstNew = null;
    map.rows.forEach(function (tr, r) {
        var row = map.grid[r] || [];
        if (b < map.cols && row[b]) {
            var cell = row[b], inf = map.info.get(cell);
            if (inf.c0 < b) {
                if (!done.has(cell)) { cell.colSpan = inf.cs + 1; done.add(cell); }
                return;
            }
            if (inf.r0 !== r) return;
            var nc = mwNewCell(cell.tagName.toLowerCase(), inf.rs);
            tr.insertBefore(nc, cell);
            firstNew = firstNew || nc;
        } else {
            var last = row[Math.min(b, row.length) - 1];
            if (last) {
                var li = map.info.get(last);
                if (li.r0 !== r || done.has(last)) return;
                done.add(last);
                var nc2 = mwNewCell(last.tagName.toLowerCase(), li.rs);
                last.parentNode.insertBefore(nc2, last.nextSibling);
                firstNew = firstNew || nc2;
            } else {
                var nc3 = mwNewCell('td');
                tr.appendChild(nc3);
                firstNew = firstNew || nc3;
            }
        }
    });
    return firstNew;
}

function mwDeleteRow(table, r) {
    var map = mwTableMap(table);
    var tr = map.rows[r];
    if (!tr) return;
    var done = new Set();
    (map.grid[r] || []).forEach(function (cell) {
        if (!cell || done.has(cell)) return;
        done.add(cell);
        var inf = map.info.get(cell);
        if (inf.rs <= 1) return;
        cell.rowSpan = inf.rs - 1;
        if (inf.r0 === r && map.rows[r + 1]) {
            var nextTr = map.rows[r + 1];
            var before = Array.prototype.find.call(nextTr.cells, function (nc) {
                var ni = map.info.get(nc);
                return ni && ni.c0 > inf.c0;
            });
            nextTr.insertBefore(cell, before || null);
        }
    });
    tr.remove();
}

function mwDeleteCol(table, c) {
    var map = mwTableMap(table);
    var done = new Set();
    map.rows.forEach(function (tr, r) {
        var cell = map.grid[r] && map.grid[r][c];
        if (!cell || done.has(cell)) return;
        done.add(cell);
        if ((cell.colSpan || 1) > 1) cell.colSpan = cell.colSpan - 1;
        else cell.remove();
    });
    map.rows.forEach(function (tr) { if (!tr.cells.length) tr.remove(); });
}

function mwPlaceCaret(el) {
    if (!el) return;
    var r = document.createRange();
    r.selectNodeContents(el);
    r.collapse(true);
    var sel = window.getSelection();
    sel.removeAllRanges();
    sel.addRange(r);
    _savedEdRange = r.cloneRange();
}

function tableAction(action) {
    closeTableMenu();
    if (!ensureEditMode()) return;
    var cell = mwCurrentCell();
    if (!cell) {
        alert('প্রথমে যে টেবিলে কাজ করবেন তার কোনো ঘরে (cell) ক্লিক করুন, তারপর আবার এই অপশন বেছে নিন।');
        return;
    }
    var table = cell.closest('table');
    var map = mwTableMap(table);
    var inf = map.info.get(cell) || { r0: 0, c0: 0, rs: 1, cs: 1 };
    var focus = cell;
    switch (action) {
        case 'fix':
            var merged = mwFixTable(table);
            map = mwTableMap(table);
            alert('টেবিল ঠিক করা হয়েছে: ' + mwBnNum(map.cols) + ' কলাম × ' + mwBnNum(map.rows.length) + ' সারি' +
                (merged ? ' (' + mwBnNum(merged) + 'টি ভাঙা অংশ জোড়া লাগানো হয়েছে)' : '') + '।');
            break;
        case 'rowAbove': focus = mwInsertRowAt(table, inf.r0); break;
        case 'rowBelow': focus = mwInsertRowAt(table, inf.r0 + inf.rs); break;
        case 'colLeft': focus = mwInsertColAt(table, inf.c0); break;
        case 'colRight': focus = mwInsertColAt(table, inf.c0 + inf.cs); break;
        case 'delRow':
            mwDeleteRow(table, inf.r0);
            focus = null;
            if (!table.rows.length) mwTableOuter(table).remove();
            break;
        case 'delCol':
            mwDeleteCol(table, inf.c0);
            focus = null;
            if (!table.rows.length) mwTableOuter(table).remove();
            break;
        case 'toText':
            var frag = document.createDocumentFragment();
            map.rows.forEach(function (tr) {
                var p = document.createElement('p');
                p.textContent = Array.prototype.map.call(tr.cells, function (c) { return c.innerText.replace(/\s+/g, ' ').trim(); }).join(' | ');
                frag.appendChild(p);
            });
            var outer = mwTableOuter(table);
            focus = frag.firstChild;
            outer.parentNode.replaceChild(frag, outer);
            break;
        case 'delTable':
            if (!confirm('পুরো টেবিলটি মুছে ফেলবেন?')) return;
            var o = mwTableOuter(table);
            var p2 = document.createElement('p');
            p2.innerHTML = '<br>';
            o.parentNode.replaceChild(p2, o);
            focus = p2;
            break;
    }
    window._mwDirty = true;
    if (focus && focus.isConnected) mwPlaceCaret(focus);
    if (typeof updateToolbarState === 'function') updateToolbarState();
}

/* ---------- ডিজাইন কপি-পেস্ট (Format Painter) ও পছন্দের উপশিরোনাম ডিজাইন ---------- */
window._copiedEdDesign = null;
var _designUndoStack = [];
var _designRedoStack = [];

function updateDesignHistoryButtons() {
    var uBtn = document.getElementById('edUndoDesignBtn');
    var rBtn = document.getElementById('edRedoDesignBtn');
    if (uBtn) uBtn.disabled = (_designUndoStack.length === 0);
    if (rBtn) rBtn.disabled = (_designRedoStack.length === 0);
}

function captureBlockSnapshots(blocks) {
    var items = [];
    if (!blocks || !blocks.length) return items;
    blocks.forEach(function (blk) {
        if (!blk || !blk.parentNode) return;
        var idx = Array.prototype.indexOf.call(blk.parentNode.children, blk);
        if (idx >= 0) {
            items.push({
                parent: blk.parentNode,
                index: idx,
                beforeHtml: blk.outerHTML,
                afterHtml: blk.outerHTML
            });
        }
    });
    return items;
}

function commitDesignHistory(items) {
    if (!items || !items.length) return;
    var changed = false;
    items.forEach(function (it) {
        if (it.parent && it.parent.children[it.index]) {
            it.afterHtml = it.parent.children[it.index].outerHTML;
            if (it.afterHtml !== it.beforeHtml) changed = true;
        }
    });
    if (!changed) return;
    _designUndoStack.push(items);
    if (_designUndoStack.length > 30) _designUndoStack.shift();
    _designRedoStack = [];
    updateDesignHistoryButtons();
}

function applyDesignSnapshot(items, useAfter) {
    if (!items || !items.length) return;
    var lastEl = null;
    for (var i = items.length - 1; i >= 0; i--) {
        var it = items[i];
        var html = useAfter ? it.afterHtml : it.beforeHtml;
        if (!it.parent || !it.parent.isConnected) continue;
        var target = it.parent.children[it.index];
        if (!target) continue;
        var tmp = document.createElement('div');
        tmp.innerHTML = html;
        var newEl = tmp.firstElementChild;
        if (newEl) {
            it.parent.replaceChild(newEl, target);
            lastEl = newEl;
        }
    }
    if (lastEl) {
        try {
            var r = document.createRange();
            r.selectNodeContents(lastEl);
            var sel = window.getSelection();
            if (sel) {
                sel.removeAllRanges();
                sel.addRange(r);
            }
        } catch (e) {}
    }
    window._mwDirty = true;
    saveEditorSelection();
    updateToolbarState();
    if (typeof precomputeTocTargets === 'function') precomputeTocTargets();
}

function undoEdDesign() {
    if (!_designUndoStack.length) return;
    if (!ensureEditMode()) return;
    var items = _designUndoStack.pop();
    applyDesignSnapshot(items, false);
    _designRedoStack.push(items);
    updateDesignHistoryButtons();
    if (window.showToast) window.showToast('ডিজাইন পূর্বাবস্থায় ফেরানো হয়েছে');
}

function redoEdDesign() {
    if (!_designRedoStack.length) return;
    if (!ensureEditMode()) return;
    var items = _designRedoStack.pop();
    applyDesignSnapshot(items, true);
    _designUndoStack.push(items);
    updateDesignHistoryButtons();
    if (window.showToast) window.showToast('ডিজাইন পুনরায় বসানো হয়েছে');
}

function findClosestEditorBlock(node, bodyEl) {
    var cur = node && node.nodeType === 3 ? node.parentNode : node;
    while (cur && cur !== bodyEl) {
        if (cur.nodeType === 1 && /^(P|H1|H2|H3|H4|BLOCKQUOTE|PRE)$/i.test(cur.tagName)) {
            return cur;
        }
        cur = cur.parentNode;
    }
    return null;
}

function getSelectedEditorBlocks(bodyEl, range) {
    var blocks = [];
    if (!bodyEl || !range) return blocks;
    var candidates = bodyEl.querySelectorAll('p, h1, h2, h3, h4, blockquote, pre');
    for (var i = 0; i < candidates.length; i++) {
        var el = candidates[i];
        try {
            if (range.intersectsNode(el)) {
                blocks.push(el);
            }
        } catch (e) {}
    }
    if (!blocks.length) {
        var b = findClosestEditorBlock(range.startContainer, bodyEl);
        if (b) blocks.push(b);
    }
    return blocks;
}

function applySubTitleToBlocks(blocks, variant) {
    if (!blocks || !blocks.length) return;
    blocks.forEach(function (blk) {
        var target = blk;
        if (!/^P$/i.test(blk.tagName)) {
            var p = document.createElement('p');
            for (var i = 0; i < blk.attributes.length; i++) {
                var a = blk.attributes[i];
                p.setAttribute(a.name, a.value);
            }
            while (blk.firstChild) p.appendChild(blk.firstChild);
            blk.parentNode.replaceChild(p, blk);
            target = p;
        }
        if (variant === 'none' || !variant) {
            target.removeAttribute('data-mw-sub');
            target.classList.remove('mw-sub-title');
        } else {
            target.setAttribute('data-mw-sub', String(variant));
            target.classList.add('mw-sub-title');
        }
    });
}

function copyEdDesign() {
    var bodyEl = document.getElementById('editableContent');
    if (!bodyEl) return;
    var sel = window.getSelection();
    var range = (sel && sel.rangeCount > 0 && isNodeInEditor(sel.anchorNode))
        ? sel.getRangeAt(0)
        : _savedEdRange;
    if (!range) {
        if (window.showToast) window.showToast('প্রথমে যেকোনো লেখা সিলেক্ট করুন বা কার্সর রাখুন');
        return;
    }
    var anchor = range.startContainer;
    var el = anchor && anchor.nodeType === 3 ? anchor.parentNode : anchor;
    var blk = findClosestEditorBlock(el, bodyEl);
    var isSubTitle = !!(blk && (blk.classList.contains('mw-sub-title') || blk.hasAttribute('data-mw-sub')));
    var subVariant = blk ? (blk.getAttribute('data-mw-sub') || (isSubTitle ? '1' : '')) : '';

    var cs = (el && el.nodeType === 1) ? window.getComputedStyle(el) : null;
    var bg = cs ? cs.backgroundColor : '';
    if (bg === 'rgba(0, 0, 0, 0)' || bg === 'transparent') bg = '';
    var td = cs ? (cs.textDecorationLine || cs.textDecoration || '') : '';
    var fw = cs ? cs.fontWeight : '';
    var isBold = (fw === 'bold' || fw === 'bolder' || parseInt(fw, 10) >= 600);

    var blockCss = {};
    if (blk && !isSubTitle) {
        ['textAlign', 'background', 'backgroundColor', 'border', 'borderLeft', 'borderRight', 'borderTop', 'borderBottom', 'borderRadius', 'padding', 'boxShadow'].forEach(function (prop) {
            if (blk.style && blk.style[prop]) blockCss[prop] = blk.style[prop];
        });
    }

    window._copiedEdDesign = {
        isSubTitle: isSubTitle,
        subVariant: subVariant,
        blockTag: blk ? blk.tagName.toLowerCase() : 'p',
        blockCss: blockCss,
        color: cs ? cs.color : '',
        backgroundColor: bg,
        fontSize: cs ? Math.round(parseFloat(cs.fontSize) || 0) : 0,
        bold: isBold,
        italic: cs ? cs.fontStyle === 'italic' : false,
        underline: td.indexOf('underline') !== -1,
        strikeThrough: td.indexOf('line-through') !== -1
    };

    var copyBtn = document.getElementById('edCopyDesignBtn');
    var pasteBtn = document.getElementById('edPasteDesignBtn');
    if (copyBtn) copyBtn.classList.add('is-copy-armed');
    if (pasteBtn) pasteBtn.disabled = false;

    if (window.showToast) {
        window.showToast(isSubTitle
            ? 'উপশিরোনাম ডিজাইন কপি হয়েছে — এবার বাদ পড়া লেখা সিলেক্ট করে "ডিজাইন পেস্ট" চাপুন'
            : 'ডিজাইন কপি হয়েছে — এবার লেখা সিলেক্ট করে "ডিজাইন পেস্ট" চাপুন');
    }
}

function pasteEdDesign() {
    var d = window._copiedEdDesign;
    if (!d) {
        if (window.showToast) window.showToast('আগে কোনো লেখার ডিজাইন কপি করুন');
        return;
    }
    if (!ensureEditMode()) return;
    var bodyEl = document.getElementById('editableContent');
    var sel = window.getSelection();
    if (!bodyEl || !sel || sel.rangeCount === 0) return;
    var range = sel.getRangeAt(0);
    var blocks = getSelectedEditorBlocks(bodyEl, range);
    var histItems = captureBlockSnapshots(blocks);

    if (d.isSubTitle) {
        applySubTitleToBlocks(blocks, d.subVariant || '1');
        commitDesignHistory(histItems);
        window._mwDirty = true;
        saveEditorSelection();
        updateToolbarState();
        if (typeof precomputeTocTargets === 'function') precomputeTocTargets();
        if (window.showToast) window.showToast('উপশিরোনামের নান্দনিক ডিজাইন বসানো হয়েছে');
        return;
    }

    // সাধারণ/কাস্টম ডিজাইন পেস্ট: ব্লক স্টাইল (যদি থাকে) ও ইনলাইন ফরম্যাটিং প্রয়োগ
    if (blocks.length) {
        var hasBlockCss = Object.keys(d.blockCss || {}).length > 0;
        if (hasBlockCss || (d.blockTag && /^h[1-4]|blockquote$/i.test(d.blockTag))) {
            applySubTitleToBlocks(blocks, 'none');
            if (d.blockTag && /^h[1-4]|blockquote|p$/i.test(d.blockTag)) {
                document.execCommand('formatBlock', false, '<' + d.blockTag + '>');
                blocks = getSelectedEditorBlocks(bodyEl, window.getSelection().getRangeAt(0));
            }
            blocks.forEach(function (blk) {
                Object.keys(d.blockCss || {}).forEach(function (prop) {
                    blk.style[prop] = d.blockCss[prop];
                });
            });
        }
    }

    if (!range.collapsed) {
        document.execCommand('styleWithCSS', false, true);
        if (d.color) document.execCommand('foreColor', false, d.color);
        if (d.backgroundColor) {
            if (!document.execCommand('hiliteColor', false, d.backgroundColor)) {
                document.execCommand('backColor', false, d.backgroundColor);
            }
        }
        if (!!document.queryCommandState('bold') !== !!d.bold) document.execCommand('bold', false, null);
        if (!!document.queryCommandState('italic') !== !!d.italic) document.execCommand('italic', false, null);
        if (!!document.queryCommandState('underline') !== !!d.underline) document.execCommand('underline', false, null);
        if (!!document.queryCommandState('strikeThrough') !== !!d.strikeThrough) document.execCommand('strikeThrough', false, null);
        if (d.fontSize >= 10 && d.fontSize <= 72) {
            applyFontSize(d.fontSize);
        }
    } else if (blocks.length) {
        blocks.forEach(function (blk) {
            if (d.color) blk.style.color = d.color;
            if (d.backgroundColor) blk.style.backgroundColor = d.backgroundColor;
            if (d.fontSize >= 10 && d.fontSize <= 72) blk.style.fontSize = d.fontSize + 'px';
            blk.style.fontWeight = d.bold ? '700' : '';
            blk.style.fontStyle = d.italic ? 'italic' : '';
        });
    }

    commitDesignHistory(histItems);
    window._mwDirty = true;
    saveEditorSelection();
    updateToolbarState();
    if (window.showToast) window.showToast('কপি করা ডিজাইন বসানো হয়েছে');
}

function applyDesignPreset(preset) {
    var selEl = document.getElementById('edDesignPreset');
    if (!preset) return;
    if (selEl) selEl.value = '';
    if (!ensureEditMode()) return;
    var bodyEl = document.getElementById('editableContent');
    var sel = window.getSelection();
    if (!bodyEl || !sel || sel.rangeCount === 0) {
        if (window.showToast) window.showToast('প্রথমে কোনো উপশিরোনাম বা অনুচ্ছেদ সিলেক্ট করুন');
        return;
    }
    var blocks = getSelectedEditorBlocks(bodyEl, sel.getRangeAt(0));
    if (!blocks.length) {
        if (window.showToast) window.showToast('কোনো অনুচ্ছেদ খুঁজে পাওয়া যায়নি');
        return;
    }
    var histItems = captureBlockSnapshots(blocks);
    applySubTitleToBlocks(blocks, preset);
    commitDesignHistory(histItems);
    window._mwDirty = true;
    saveEditorSelection();
    updateToolbarState();
    if (typeof precomputeTocTargets === 'function') precomputeTocTargets();
    if (window.showToast) {
        window.showToast(preset === 'none' ? 'উপশিরোনাম ডিজাইন সরানো হয়েছে' : 'পছন্দের উপশিরোনাম ডিজাইন বসানো হয়েছে');
    }
}

function deleteEdDesign() {
    if (!ensureEditMode()) return;
    var bodyEl = document.getElementById('editableContent');
    if (!bodyEl) return;
    var sel = window.getSelection();
    var range = (sel && sel.rangeCount > 0 && isNodeInEditor(sel.anchorNode))
        ? sel.getRangeAt(0)
        : _savedEdRange;
    if (!range) {
        if (window.showToast) window.showToast('প্রথমে যে লেখার ডিজাইন ডিলিট করতে চান তা সিলেক্ট করুন বা কার্সর রাখুন');
        return;
    }
    var blocks = getSelectedEditorBlocks(bodyEl, range);
    if (!blocks.length) {
        if (window.showToast) window.showToast('কোনো অনুচ্ছেদ খুঁজে পাওয়া যায়নি');
        return;
    }

    var histItems = captureBlockSnapshots(blocks);
    var cleanedBlocks = [];

    blocks.forEach(function (blk) {
        var target = blk;
        if (!/^P$/i.test(blk.tagName)) {
            var p = document.createElement('p');
            if (blk.hasAttribute('id') && /^toc-/.test(blk.getAttribute('id'))) {
                p.setAttribute('id', blk.getAttribute('id'));
            }
            while (blk.firstChild) p.appendChild(blk.firstChild);
            blk.parentNode.replaceChild(p, blk);
            target = p;
        } else {
            target.removeAttribute('data-mw-sub');
            target.removeAttribute('style');
            target.removeAttribute('align');
            target.removeAttribute('bgcolor');
            target.removeAttribute('color');
            target.classList.remove('mw-sub-title');
            if (!target.className || !target.className.trim()) {
                target.removeAttribute('class');
            }
        }

        var inlineEls = Array.prototype.slice.call(
            target.querySelectorAll('span, font, b, strong, i, em, u, s, strike, del, ins, mark, big, small, sub, sup')
        ).reverse();
        inlineEls.forEach(function (el) {
            if (!el.parentNode) return;
            if (el.tagName === 'SPAN' && el.hasAttribute('id') && /^toc-/.test(el.getAttribute('id'))) {
                el.removeAttribute('style');
                el.removeAttribute('class');
                return;
            }
            while (el.firstChild) {
                el.parentNode.insertBefore(el.firstChild, el);
            }
            el.parentNode.removeChild(el);
        });

        target.normalize();
        cleanedBlocks.push(target);
    });

    if (cleanedBlocks.length && sel) {
        try {
            var newRange = document.createRange();
            newRange.setStartBefore(cleanedBlocks[0]);
            newRange.setEndAfter(cleanedBlocks[cleanedBlocks.length - 1]);
            sel.removeAllRanges();
            sel.addRange(newRange);
        } catch (e) {}
    }

    commitDesignHistory(histItems);
    window._mwDirty = true;
    saveEditorSelection();
    updateToolbarState();
    if (typeof precomputeTocTargets === 'function') precomputeTocTargets();
    if (window.showToast) window.showToast('অপ্রয়োজনীয় ডিজাইন ডিলিট করে লেখাটি সাধারণ (প্লেন) করা হয়েছে');
}

function updateToolbarState() {
    var edBar = document.getElementById('mwEditorToolbar');
    if (!edBar) return;
    var sel = window.getSelection();
    if (!sel || sel.rangeCount === 0 || !isNodeInEditor(sel.anchorNode)) return;

    edBar.querySelectorAll('.mw-tb-btn[data-cmd]').forEach(function (btn) {
        var cmd = btn.getAttribute('data-cmd');
        try {
            btn.classList.toggle('active', !!document.queryCommandState(cmd));
        } catch (e) {}
    });

    var blockSel = document.getElementById('edFormatBlock');
    if (blockSel) {
        try {
            var blk = (document.queryCommandValue('formatBlock') || '').toLowerCase().replace(/[<>]/g, '');
            if (blockSel.querySelector('option[value="' + blk + '"]')) {
                blockSel.value = blk;
            } else {
                blockSel.value = 'p';
            }
        } catch (e) {}
    }

    var sizeSel = document.getElementById('edFontSize');
    if (sizeSel) {
        var curSize = getCurrentSelectionFontSize();
        sizeSel.value = sizeSel.querySelector('option[value="' + curSize + '"]') ? String(curSize) : '';
    }
}

var _tbRaf = 0;
document.addEventListener('selectionchange', function () {
    var bodyEl = document.getElementById('editableContent');
    var titleEl = document.getElementById('editableTitle');
    var editing = (bodyEl && bodyEl.getAttribute('contenteditable') === 'true') ||
        (titleEl && titleEl.getAttribute('contenteditable') === 'true');
    if (!editing) return;
    saveEditorSelection();
    if (!_tbRaf) {
        _tbRaf = requestAnimationFrame(function () {
            _tbRaf = 0;
            updateToolbarState();
        });
    }
});

window._mwDirty = false;
(function () {
    var bodyEl = document.getElementById('editableContent');
    if (bodyEl) {
        bodyEl.addEventListener('input', function () {
            window._mwDirty = true;
        });
    }
})();

/* ---------- সম্পাদনা মোডে মাউস দিয়ে টেবিলের কলাম রিসাইজ ---------- */
(function () {
    var bodyEl = document.getElementById('editableContent');
    if (!bodyEl) return;

    var HIT = 7;
    var MIN_COL_W = 36;
    var guide = document.createElement('div');
    guide.id = 'mwColResizeGuide';
    document.body.appendChild(guide);

    var dragState = null;

    function isEditActive() {
        return bodyEl.getAttribute('contenteditable') === 'true';
    }

    function buildTableGrid(table) {
        var grid = [];
        var rows = table.rows;
        var maxCols = 0;
        for (var r = 0; r < rows.length; r++) {
            if (!grid[r]) grid[r] = [];
            var cIdx = 0;
            var cells = rows[r].cells;
            for (var i = 0; i < cells.length; i++) {
                while (grid[r][cIdx]) cIdx++;
                var cell = cells[i];
                var rs = cell.rowSpan || 1;
                var cs = cell.colSpan || 1;
                for (var rr = 0; rr < rs; rr++) {
                    if (!grid[r + rr]) grid[r + rr] = [];
                    for (var cc = 0; cc < cs; cc++) {
                        grid[r + rr][cIdx + cc] = cell;
                    }
                }
                cIdx += cs;
                if (cIdx > maxCols) maxCols = cIdx;
            }
        }
        return { grid: grid, colCount: maxCols };
    }

    function getCellSpanCols(gridInfo, cell) {
        var row = cell.parentElement;
        if (!row) return null;
        var r = row.rowIndex;
        var rowGrid = gridInfo.grid[r];
        if (!rowGrid) return null;
        var startCol = -1;
        var endCol = -1;
        for (var c = 0; c < gridInfo.colCount; c++) {
            if (rowGrid[c] === cell) {
                if (startCol === -1) startCol = c;
                endCol = c;
            }
        }
        if (startCol === -1) return null;
        return { startCol: startCol, endCol: endCol };
    }

    function detectResizeTarget(e) {
        if (!isEditActive()) return null;
        var target = e.target;
        if (!target || !target.closest) return null;
        var cell = target.closest('td, th');
        if (!cell || !bodyEl.contains(cell)) return null;
        var table = cell.closest('table');
        if (!table || !bodyEl.contains(table)) return null;

        var rect = cell.getBoundingClientRect();
        var gridInfo = buildTableGrid(table);
        if (gridInfo.colCount < 1) return null;
        var span = getCellSpanCols(gridInfo, cell);
        if (!span) return null;

        if (Math.abs(e.clientX - rect.right) <= HIT) {
            return {
                table: table,
                gridInfo: gridInfo,
                colIndex: span.endCol,
                borderX: rect.right
            };
        }
        if (Math.abs(e.clientX - rect.left) <= HIT && span.startCol > 0) {
            return {
                table: table,
                gridInfo: gridInfo,
                colIndex: span.startCol - 1,
                borderX: rect.left
            };
        }
        return null;
    }

    function showGuide(x, tableRect, dragging) {
        guide.style.left = Math.round(x) + 'px';
        guide.style.top = Math.round(tableRect.top) + 'px';
        guide.style.height = Math.round(tableRect.height) + 'px';
        guide.style.display = 'block';
        if (dragging) {
            guide.classList.add('dragging');
        } else {
            guide.classList.remove('dragging');
        }
    }

    function hideGuide() {
        guide.style.display = 'none';
        guide.classList.remove('dragging');
    }

    function prepareTableColumns(table, gridInfo) {
        var colCount = gridInfo.colCount;
        var tableRect = table.getBoundingClientRect();
        var widths = [];

        for (var c = 0; c < colCount; c++) {
            var w = 0;
            for (var r = 0; r < gridInfo.grid.length; r++) {
                var cell = gridInfo.grid[r] && gridInfo.grid[r][c];
                if (cell && (cell.colSpan || 1) === 1) {
                    w = cell.getBoundingClientRect().width;
                    break;
                }
            }
            if (!w || w <= 0) {
                w = tableRect.width / colCount;
            }
            widths.push(w);
        }

        // Remove inline/attribute widths on cells so <colgroup> controls column widths cleanly
        var cells = table.querySelectorAll('td, th');
        for (var i = 0; i < cells.length; i++) {
            cells[i].style.width = '';
            cells[i].removeAttribute('width');
        }

        var colgroup = table.querySelector(':scope > colgroup');
        if (!colgroup) {
            colgroup = document.createElement('colgroup');
            table.insertBefore(colgroup, table.firstChild);
        } else {
            colgroup.innerHTML = '';
        }

        var totalW = widths.reduce(function (a, b) { return a + b; }, 0) || tableRect.width || 1;
        var cols = [];
        for (var k = 0; k < colCount; k++) {
            var col = document.createElement('col');
            col.style.width = ((widths[k] / totalW) * 100).toFixed(3) + '%';
            colgroup.appendChild(col);
            cols.push(col);
        }

        table.setAttribute('data-mw-table-resized', '1');
        table.style.tableLayout = 'fixed';
        if (!table.style.width) {
            table.style.width = '100%';
        }

        return {
            cols: cols,
            widths: widths,
            totalW: totalW
        };
    }

    bodyEl.addEventListener('mousemove', function (e) {
        if (dragState) return;
        var hit = detectResizeTarget(e);
        if (hit) {
            bodyEl.style.cursor = 'col-resize';
            showGuide(hit.borderX, hit.table.getBoundingClientRect(), false);
        } else {
            if (bodyEl.style.cursor === 'col-resize') {
                bodyEl.style.cursor = '';
            }
            hideGuide();
        }
    });

    bodyEl.addEventListener('mouseleave', function () {
        if (dragState) return;
        bodyEl.style.cursor = '';
        hideGuide();
    });

    bodyEl.addEventListener('mousedown', function (e) {
        if (e.button !== 0) return;
        var hit = detectResizeTarget(e);
        if (!hit) return;

        e.preventDefault();
        e.stopPropagation();

        var prep = prepareTableColumns(hit.table, hit.gridInfo);
        var tableRect = hit.table.getBoundingClientRect();

        dragState = {
            table: hit.table,
            colIndex: hit.colIndex,
            colCount: hit.gridInfo.colCount,
            cols: prep.cols,
            startWidths: prep.widths.slice(),
            startTotalW: prep.totalW,
            startX: e.clientX,
            startBorderX: hit.borderX,
            moved: false
        };

        document.body.style.cursor = 'col-resize';
        document.body.style.userSelect = 'none';
        showGuide(hit.borderX, tableRect, true);
    });

    document.addEventListener('mousemove', function (e) {
        if (!dragState) return;
        var dx = e.clientX - dragState.startX;
        if (Math.abs(dx) > 1) dragState.moved = true;

        var idx = dragState.colIndex;
        var widths = dragState.startWidths.slice();
        var totalW = dragState.startTotalW;
        var guideX = dragState.startBorderX + dx;

        if (idx < dragState.colCount - 1) {
            var pairW = widths[idx] + widths[idx + 1];
            var minW = Math.min(MIN_COL_W, Math.max(16, pairW / 4));
            var newW1 = Math.max(minW, Math.min(pairW - minW, widths[idx] + dx));
            var newW2 = pairW - newW1;
            widths[idx] = newW1;
            widths[idx + 1] = newW2;
            guideX = dragState.startBorderX + (newW1 - dragState.startWidths[idx]);
        } else {
            var minLast = Math.min(MIN_COL_W, widths[idx]);
            var newLast = Math.max(minLast, widths[idx] + dx);
            var delta = newLast - widths[idx];
            widths[idx] = newLast;
            totalW = Math.max(160, dragState.startTotalW + delta);
            dragState.table.style.width = Math.round(totalW) + 'px';
            guideX = dragState.startBorderX + delta;
        }

        for (var i = 0; i < dragState.cols.length; i++) {
            dragState.cols[i].style.width = ((widths[i] / totalW) * 100).toFixed(3) + '%';
        }

        showGuide(guideX, dragState.table.getBoundingClientRect(), true);
    });

    function endDrag() {
        if (!dragState) return;
        if (dragState.moved) {
            window._mwDirty = true;
        }
        dragState = null;
        document.body.style.cursor = '';
        document.body.style.userSelect = '';
        bodyEl.style.cursor = '';
        hideGuide();
    }

    document.addEventListener('mouseup', endDrag);
    window.addEventListener('blur', endDrag);
})();

function getDirectBodyChild(bodyEl, node) {
    let cur = node && node.nodeType === 1 ? node : (node ? node.parentElement : null);
    while (cur && cur.parentElement !== bodyEl) {
        cur = cur.parentElement;
    }
    return (cur && cur.parentElement === bodyEl) ? cur : null;
}

function captureSaveRestoreState(bodyEl) {
    const state = {
        scrollY: window.scrollY || window.pageYOffset || 0,
        editMode: !!(bodyEl && bodyEl.getAttribute('contenteditable') === 'true'),
        anchorIdx: -1,
        anchorText: '',
        anchorViewportTop: 0,
        caretOffset: -1,
        searchQuery: typeof searchQuery === 'string' ? searchQuery : '',
        searchHitIdx: typeof _searchHitIdx === 'number' ? _searchHitIdx : -1
    };
    if (!bodyEl) return state;

    let anchorEl = null;
    let caretNode = null;
    let caretOff = 0;

    const sel = window.getSelection();
    if (sel && sel.rangeCount > 0) {
        const r = sel.getRangeAt(0);
        if (bodyEl.contains(r.startContainer)) {
            anchorEl = getDirectBodyChild(bodyEl, r.startContainer);
            caretNode = r.startContainer;
            caretOff = r.startOffset;
        }
    }
    if (!anchorEl && typeof _savedEdRange !== 'undefined' && _savedEdRange && bodyEl.contains(_savedEdRange.startContainer)) {
        anchorEl = getDirectBodyChild(bodyEl, _savedEdRange.startContainer);
        caretNode = _savedEdRange.startContainer;
        caretOff = _savedEdRange.startOffset;
    }
    if (anchorEl) {
        const rect = anchorEl.getBoundingClientRect();
        // কার্সার এলিমেন্টটি স্ক্রিনের বাইরে থাকলে বর্তমান ভিউপোর্টের দৃশ্যমান এলিমেন্টকে অ্যাংকর ধরা
        if (rect.bottom < 0 || rect.top > window.innerHeight) {
            anchorEl = null;
            caretNode = null;
        }
    }
    if (!anchorEl) {
        const topClear = typeof getTopToolbarClearance === 'function' ? getTopToolbarClearance() : 80;
        const children = bodyEl.children;
        for (let i = 0; i < children.length; i++) {
            const r = children[i].getBoundingClientRect();
            if (r.height > 0 && r.bottom > topClear) {
                anchorEl = children[i];
                break;
            }
        }
    }
    if (anchorEl) {
        state.anchorIdx = Array.prototype.indexOf.call(bodyEl.children, anchorEl);
        state.anchorText = (anchorEl.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 80);
        state.anchorViewportTop = Math.round(anchorEl.getBoundingClientRect().top);
        if (caretNode && anchorEl.contains(caretNode) && typeof getCharOffsetInElement === 'function') {
            state.caretOffset = getCharOffsetInElement(anchorEl, caretNode, caretOff);
        }
    }
    return state;
}

function restoreCaretInElement(bodyEl, anchorEl, charOffset) {
    if (!bodyEl || !anchorEl || charOffset < 0) return;
    try {
        const walker = document.createTreeWalker(anchorEl, NodeFilter.SHOW_TEXT, null);
        let remaining = charOffset;
        let node;
        let targetNode = null;
        let targetOff = 0;
        while ((node = walker.nextNode())) {
            const len = node.nodeValue ? node.nodeValue.length : 0;
            if (remaining <= len) {
                targetNode = node;
                targetOff = remaining;
                break;
            }
            remaining -= len;
        }
        if (targetNode) {
            const range = document.createRange();
            range.setStart(targetNode, targetOff);
            range.collapse(true);
            bodyEl.focus({ preventScroll: true });
            const sel = window.getSelection();
            if (sel) {
                sel.removeAllRanges();
                sel.addRange(range);
            }
        }
    } catch (e) {}
}

function findRestoreAnchorElement(bodyEl, state) {
    if (!bodyEl || !state || state.anchorIdx < 0) return null;
    const children = bodyEl.children;
    if (!children || !children.length) return null;
    const idx = Math.min(Math.max(0, state.anchorIdx), children.length - 1);
    const needle = (state.anchorText || '').slice(0, 40);
    const norm = function (el) {
        return (el && el.textContent ? el.textContent : '').replace(/\s+/g, ' ').trim();
    };
    if (!needle || norm(children[idx]).indexOf(needle) !== -1) {
        return children[idx];
    }
    for (let d = 1; d <= 15; d++) {
        if (idx + d < children.length && norm(children[idx + d]).indexOf(needle) !== -1) return children[idx + d];
        if (idx - d >= 0 && norm(children[idx - d]).indexOf(needle) !== -1) return children[idx - d];
    }
    for (let i = 0; i < children.length; i++) {
        if (norm(children[i]).indexOf(needle) !== -1) return children[i];
    }
    return children[idx];
}

function savePage(toPublic) {
    var form = document.getElementById('saveForm');
    if (!form) return;
    var titleEl = document.getElementById('editableTitle');
    document.getElementById('hiddenTitle').value = titleEl ? titleEl.innerText : <?= json_encode($currentChapter['title'], JSON_UNESCAPED_UNICODE) ?>;
    var bodyEl = document.getElementById('editableContent');
    if (!toPublic) {
        try {
            var restoreKey = 'mw_save_restore_' + <?= json_encode($id . '_' . $paperIdx . '_' . $chapIdx) ?>;
            sessionStorage.setItem(restoreKey, JSON.stringify(captureSaveRestoreState(bodyEl)));
        } catch (err) {}
    }
    var cleanClone = bodyEl.cloneNode(true);
    cleanClone.querySelectorAll('mark.mw-search-hit').forEach(function (m) {
        var p = m.parentNode;
        if (!p) return;
        while (m.firstChild) p.insertBefore(m.firstChild, m);
        p.removeChild(m);
    });
    cleanClone.normalize();
    document.getElementById('hiddenContent').value = cleanClone.innerHTML;
    var redirEl = document.getElementById('hiddenRedirectPublic');
    if (redirEl) redirEl.value = toPublic ? '1' : '0';
    form.submit();
}

function goToPublicView(e, href) {
    if (window._mwDirty) {
        if (e) e.preventDefault();
        savePage(true);
        return false;
    }
    return true;
}

window.showToast = function (msg) {
    var t = document.getElementById('mwToast');
    if (!t) return;
    t.textContent = msg;
    t.classList.add('show');
    clearTimeout(t._timer);
    t._timer = setTimeout(function () { t.classList.remove('show'); }, 2600);
};

document.addEventListener('DOMContentLoaded', function () {
    var u = new URL(window.location.href);
    if (u.searchParams.get('saved') === '1') {
        var isPub = u.searchParams.get('view') === 'public' || u.searchParams.get('public') === '1';
        if (!isPub) {
            try {
                var restoreKey = 'mw_save_restore_' + <?= json_encode($id . '_' . $paperIdx . '_' . $chapIdx) ?>;
                var raw = sessionStorage.getItem(restoreKey);
                if (raw) {
                    sessionStorage.removeItem(restoreKey);
                    var state = JSON.parse(raw);
                    if (state && state.editMode && typeof setEditMode === 'function') {
                        var editTab = document.querySelector('.mw-tab[onclick*="setEditMode(true"]');
                        setEditMode(true, editTab);
                        if (typeof syncTopbarHeight === 'function') syncTopbarHeight();
                    }
                    if (state) {
                        var bodyEl = document.getElementById('editableContent');
                        var anchorEl = findRestoreAnchorElement(bodyEl, state);
                        var targetY = typeof state.scrollY === 'number' ? state.scrollY : 0;
                        if (anchorEl || targetY > 0) {
                            if ('scrollRestoration' in history) {
                                try { history.scrollRestoration = 'manual'; } catch (e) {}
                            }
                            var userInteracted = false;
                            var restoreDeadline = Date.now() + 1500;
                            var settleTimer = 0;
                            var bodyRo = null;
                            var stopRestoreSettle = function () {
                                userInteracted = true;
                                if (settleTimer) { clearTimeout(settleTimer); settleTimer = 0; }
                                if (bodyRo) { try { bodyRo.disconnect(); } catch (e) {} bodyRo = null; }
                            };
                            window.addEventListener('wheel', stopRestoreSettle, { once: true, passive: true });
                            window.addEventListener('touchstart', stopRestoreSettle, { once: true, passive: true });
                            window.addEventListener('mousedown', stopRestoreSettle, { once: true, passive: true });
                            window.addEventListener('keydown', stopRestoreSettle, { once: true });

                            var withInstantScroll = function (fn) {
                                var rootEl = document.documentElement;
                                var prevBehavior = rootEl ? rootEl.style.scrollBehavior : '';
                                if (rootEl) rootEl.style.scrollBehavior = 'auto';
                                try {
                                    return fn();
                                } finally {
                                    if (rootEl) rootEl.style.scrollBehavior = prevBehavior;
                                }
                            };

                            var alignSavedPosition = function () {
                                if (userInteracted) return true;
                                return withInstantScroll(function () {
                                    if (anchorEl) {
                                        if (anchorEl.style) anchorEl.style.contentVisibility = 'visible';
                                        var topClear = (typeof getTopToolbarClearance === 'function' ? getTopToolbarClearance() : 80) + 8;
                                        var maxTop = Math.max(topClear + 20, window.innerHeight - 100);
                                        var desiredTop = (typeof state.anchorViewportTop === 'number' && state.anchorViewportTop >= topClear && state.anchorViewportTop <= maxTop)
                                            ? state.anchorViewportTop
                                            : Math.round(topClear + (window.innerHeight - topClear) * 0.28);
                                        var rect = anchorEl.getBoundingClientRect();
                                        if (rect.top < 0 || rect.top > window.innerHeight) {
                                            anchorEl.scrollIntoView({ behavior: 'instant', block: 'center' });
                                            rect = anchorEl.getBoundingClientRect();
                                        }
                                        var delta = rect.top - desiredTop;
                                        if (Math.abs(delta) > 3) {
                                            window.scrollBy({ top: delta, behavior: 'instant' });
                                        }
                                        var afterRect = anchorEl.getBoundingClientRect();
                                        return Math.abs(afterRect.top - desiredTop) <= 4;
                                    } else if (targetY > 0) {
                                        window.scrollTo({ top: targetY, behavior: 'instant' });
                                        return Math.abs((window.scrollY || 0) - targetY) <= 4;
                                    }
                                    return true;
                                });
                            };

                            if (anchorEl && anchorEl.style) anchorEl.style.contentVisibility = 'visible';
                            withInstantScroll(function () {
                                if (anchorEl) anchorEl.scrollIntoView({ behavior: 'instant', block: 'center' });
                            });
                            alignSavedPosition();

                            if (typeof ResizeObserver !== 'undefined' && bodyEl) {
                                bodyRo = new ResizeObserver(function () {
                                    if (userInteracted || Date.now() > restoreDeadline) {
                                        if (bodyRo) { try { bodyRo.disconnect(); } catch (e) {} bodyRo = null; }
                                        return;
                                    }
                                    alignSavedPosition();
                                });
                                bodyRo.observe(bodyEl);
                            }

                            var settleScheduled = false;
                            var scheduleSettle = function () {
                                if (userInteracted || settleScheduled) return;
                                settleScheduled = true;
                                settleTimer = setTimeout(function () {
                                    settleScheduled = false;
                                    requestAnimationFrame(runSettle);
                                }, 60);
                            };

                            var runSettle = function () {
                                if (userInteracted) return;
                                alignSavedPosition();
                                if (Date.now() < restoreDeadline) {
                                    scheduleSettle();
                                } else if (bodyRo) {
                                    try { bodyRo.disconnect(); } catch (e) {}
                                    bodyRo = null;
                                }
                            };
                            requestAnimationFrame(runSettle);

                            window.addEventListener('load', function onSaveRestoreLoad() {
                                window.removeEventListener('load', onSaveRestoreLoad);
                                if (!userInteracted) {
                                    restoreDeadline = Math.max(restoreDeadline, Date.now() + 800);
                                    alignSavedPosition();
                                    requestAnimationFrame(alignSavedPosition);
                                    scheduleSettle();
                                }
                            });
                            if (document.fonts && document.fonts.ready) {
                                document.fonts.ready.then(function () {
                                    if (!userInteracted) {
                                        restoreDeadline = Math.max(restoreDeadline, Date.now() + 500);
                                        alignSavedPosition();
                                        scheduleSettle();
                                    }
                                });
                            }
                        }
                        if (state.searchQuery && typeof highlightAllInDocument === 'function') {
                            searchQuery = state.searchQuery;
                            var totalHits = highlightAllInDocument(searchQuery, false);
                            if (totalHits > 0 && anchorEl && bodyEl) {
                                var groups = getSearchHitGroups(bodyEl);
                                var bestIdx = 0;
                                for (var gi = 0; gi < groups.length; gi++) {
                                    if (anchorEl.contains(groups[gi][0])) { bestIdx = gi; break; }
                                }
                                bodyEl.querySelectorAll('mark.mw-search-hit.is-current').forEach(function (h) { h.classList.remove('is-current'); });
                                _searchHitIdx = bestIdx;
                                if (groups[bestIdx]) groups[bestIdx].forEach(function (h) { h.classList.add('is-current'); });
                                updateBookSearchNav(groups.length);
                            }
                        }
                        if (state.editMode && anchorEl && typeof state.caretOffset === 'number' && state.caretOffset >= 0) {
                            restoreCaretInElement(bodyEl, anchorEl, state.caretOffset);
                        }
                    }
                }
            } catch (err) {}
        }
        window.showToast(isPub ? '✓ পরিবর্তনগুলো সংরক্ষণ করা হয়েছে এবং পাবলিক ভিউতে যুক্ত হয়েছে' : '✓ পরিবর্তনগুলো সংরক্ষণ করা হয়েছে');
        u.searchParams.delete('saved');
        if (window.history && window.history.replaceState) {
            window.history.replaceState({}, '', u.toString());
        }
    }
});

/* ---------- টেক্সট-টু-স্পিচ (বাংলা ও ইংরেজি) ---------- */
let speechUtterance = null;
let availableVoices = [];

function loadVoices() {
    availableVoices = window.speechSynthesis.getVoices();
}
loadVoices();
if (window.speechSynthesis.onvoiceschanged !== undefined) {
    window.speechSynthesis.onvoiceschanged = loadVoices;
}

const voiceProfiles = {
    'f1': { gender: 'female', pitch: 1.15, rate: 0.95, voiceIndex: 0 },
    'f2': { gender: 'female', pitch: 1.08, rate: 0.85, voiceIndex: 1 },
    'f3': { gender: 'female', pitch: 1.25, rate: 1.02, voiceIndex: 2 },
    'f4': { gender: 'female', pitch: 1.32, rate: 0.90, voiceIndex: 3 },
    'f5': { gender: 'female', pitch: 1.02, rate: 0.88, voiceIndex: 4 },
    'm1': { gender: 'male',   pitch: 0.78, rate: 0.90, voiceIndex: 0 },
    'm2': { gender: 'male',   pitch: 0.92, rate: 0.96, voiceIndex: 1 },
    'm3': { gender: 'male',   pitch: 0.85, rate: 0.84, voiceIndex: 2 },
    'm4': { gender: 'male',   pitch: 0.98, rate: 1.04, voiceIndex: 3 },
    'm5': { gender: 'male',   pitch: 0.70, rate: 0.82, voiceIndex: 4 }
};

function getMatchingVoice(isBengali, gender, index) {
    if (availableVoices.length === 0) loadVoices();
    const langPrefix = isBengali ? 'bn' : 'en';
    let langVoices = availableVoices.filter(v => v.lang.toLowerCase().startsWith(langPrefix));
    if (langVoices.length === 0) langVoices = availableVoices;
    const femaleKeywords = ['female', 'woman', 'tanishaa', 'kalpana', 'heera', 'zira', 'samantha', 'victoria', 'google বাংলা', 'microsoft'];
    const maleKeywords = ['male', 'man', 'bashkar', 'hemant', 'david', 'mark', 'daniel', 'ravi', 'alex'];
    let filtered = langVoices.filter(v => {
        const name = v.name.toLowerCase();
        if (gender === 'female') return femaleKeywords.some(k => name.includes(k));
        return maleKeywords.some(k => name.includes(k));
    });
    const pool = filtered.length > 0 ? filtered : langVoices;
    return pool[index % pool.length] || null;
}

function startReadingBook() {
    window.speechSynthesis.cancel();
    var titleEl = document.getElementById('editableTitle');
    const titleText = titleEl ? titleEl.innerText : '';
    const bodyText = document.getElementById('editableContent').innerText;
    const fullText = (titleText ? titleText + "। " : '') + bodyText;
    if (!fullText.trim()) { alert("পড়ার জন্য কোনো লেখা পাওয়া যায়নি।"); return; }
    const sel = document.getElementById('voiceSelector');
    const selectedKey = sel ? sel.value : 'f1';
    const profile = voiceProfiles[selectedKey] || voiceProfiles['f1'];
    const sentences = fullText.match(/[^।\.!\?]+[।\.!\?]+/g) || [fullText];
    let currentIndex = 0;
    function speakNextSentence() {
        if (currentIndex < sentences.length) {
            const textChunk = sentences[currentIndex].trim();
            speechUtterance = new SpeechSynthesisUtterance(textChunk);
            const isBengali = /[\u0980-\u09FF]/.test(textChunk);
            speechUtterance.lang = isBengali ? 'bn-BD' : 'en-US';
            const chosenVoice = getMatchingVoice(isBengali, profile.gender, profile.voiceIndex);
            if (chosenVoice) speechUtterance.voice = chosenVoice;
            speechUtterance.pitch = profile.pitch;
            speechUtterance.rate = profile.rate;
            speechUtterance.onend = function () { currentIndex++; speakNextSentence(); };
            window.speechSynthesis.speak(speechUtterance);
        }
    }
    speakNextSentence();
}

function stopReadingBook() {
    window.speechSynthesis.cancel();
}

window.onbeforeunload = function () { window.speechSynthesis.cancel(); };

function toggleReaderSidebar() {
    if (document.body.classList.contains('mw-focus')) {
        toggleFocusMode();
        return;
    }
    var sb = document.getElementById('mwSidebar');
    if (sb) sb.classList.toggle('open');
}

<?php if ($isPublicView): ?>
/* ---------- পাবলিক ভিউ পাঠকবান্ধব কন্ট্রোল ---------- */
(function () {
    const FONT_KEY = 'mw_pub_font_size';
    const THEME_KEY = 'mw_pub_theme';
    const bnDigits = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];
    const toBn = n => String(n).replace(/[0-9]/g, d => bnDigits[+d]);

    let currentFontSize = parseInt(localStorage.getItem(FONT_KEY) || '18', 10);
    if (isNaN(currentFontSize) || currentFontSize < 14 || currentFontSize > 26) currentFontSize = 18;

    function applyFontSize(sz) {
        currentFontSize = Math.max(14, Math.min(26, sz));
        const bodyEl = document.getElementById('editableContent');
        if (bodyEl) bodyEl.style.fontSize = currentFontSize + 'px';
        const lbl = document.getElementById('mwFontLabel');
        if (lbl) lbl.textContent = toBn(currentFontSize);
        localStorage.setItem(FONT_KEY, String(currentFontSize));
    }
    window.adjustReaderFont = function (delta) {
        applyFontSize(currentFontSize + delta);
    };

    window.setReaderTheme = function (theme) {
        document.body.classList.remove('mw-theme-sepia', 'mw-theme-dark');
        if (theme === 'sepia') document.body.classList.add('mw-theme-sepia');
        else if (theme === 'dark') document.body.classList.add('mw-theme-dark');
        else theme = 'day';
        document.querySelectorAll('[data-theme-btn]').forEach(btn => {
            btn.classList.toggle('active', btn.getAttribute('data-theme-btn') === theme);
        });
        localStorage.setItem(THEME_KEY, theme);
    };

    window.toggleFocusMode = function () {
        const active = document.body.classList.toggle('mw-focus');
        const btn = document.getElementById('mwFocusBtn');
        if (btn) {
            btn.classList.toggle('primary', active);
            btn.textContent = active ? '📖 সাধারণ' : '📖 ফোকাস';
        }
    };

    window.copyPublicLink = function () {
        const u = new URL(window.location.href);
        u.searchParams.set('view', 'public');
        const urlStr = u.toString();
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(urlStr).then(() => showToast('✓ পাবলিক লিংক কপি হয়েছে'));
        } else {
            const ta = document.createElement('textarea');
            ta.value = urlStr;
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            document.body.removeChild(ta);
            showToast('✓ পাবলিক লিংক কপি হয়েছে');
        }
    };

    function updateScrollUI() {
        const doc = document.documentElement;
        const maxScroll = Math.max(1, doc.scrollHeight - window.innerHeight);
        const pct = Math.min(100, Math.max(0, (window.scrollY / maxScroll) * 100));
        const bar = document.getElementById('mwReadProgressBar');
        if (bar) bar.style.width = pct.toFixed(1) + '%';

        const backTop = document.getElementById('mwBackTop');
        if (backTop) backTop.classList.toggle('show', window.scrollY > 420);

        // সক্রিয় সূচিপত্র হাইলাইট (Scroll-Spy)
        if (typeof tocTargets === 'object' && tocTargets) {
            let activeKey = null;
            let bestTop = -Infinity;
            const threshold = 140;
            Object.keys(tocTargets).forEach(k => {
                const el = tocTargets[k];
                if (!el) return;
                const top = el.getBoundingClientRect().top;
                if (top <= threshold && top > bestTop) {
                    bestTop = top;
                    activeKey = k;
                }
            });
            if (activeKey) {
                document.querySelectorAll('.mw-toc-list a.active').forEach(a => a.classList.remove('active'));
                const targetLink = Array.prototype.find.call(
                    document.querySelectorAll('.mw-toc-list a[data-key]'),
                    a => a.getAttribute('data-key') === activeKey
                );
                if (targetLink) {
                    targetLink.classList.add('active');
                    const sb = document.getElementById('mwSidebar');
                    if (sb && targetLink.offsetParent !== null) {
                        const lr = targetLink.getBoundingClientRect();
                        const sr = sb.getBoundingClientRect();
                        if (lr.top < sr.top + 40 || lr.bottom > sr.bottom - 40) {
                            sb.scrollTop += (lr.top - sr.top) - sb.clientHeight / 2 + lr.height / 2;
                        }
                    }
                }
            }
        }
    }

    let scrollTick = false;
    window.addEventListener('scroll', function () {
        if (scrollTick) return;
        scrollTick = true;
        requestAnimationFrame(function () {
            scrollTick = false;
            updateScrollUI();
        });
    }, { passive: true });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && document.body.classList.contains('mw-focus')) {
            toggleFocusMode();
        }
    });

    applyFontSize(currentFontSize);
    setReaderTheme(localStorage.getItem(THEME_KEY) || 'day');
    window.addEventListener('load', updateScrollUI);
})();
<?php else: ?>
/* ---------- মোবাইল ভিউ প্রিভিউ (375×812) ---------- */
function openMobilePreview(targetUrl) {
    const modal = document.getElementById('mobilePreviewModal');
    const frame = document.getElementById('mobilePreviewFrame');
    const url = targetUrl || window.location.href;
    if (frame.getAttribute('data-src') !== url) {
        frame.src = url;
        frame.setAttribute('data-src', url);
    }
    modal.style.display = 'flex';
}

function closeMobilePreview() {
    document.getElementById('mobilePreviewModal').style.display = 'none';
}

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
        const mv = document.getElementById('mobilePreviewModal');
        if (mv && mv.style.display === 'flex') closeMobilePreview();
    }
});

(function () {
    const progressBar = document.getElementById('mwReadProgressBar');
    const backTop = document.getElementById('mwBackTop');
    function updateDefaultScrollUI() {
        const doc = document.documentElement;
        const maxScroll = Math.max(1, doc.scrollHeight - window.innerHeight);
        const y = window.scrollY || window.pageYOffset || 0;
        if (progressBar) {
            progressBar.style.width = Math.min(100, Math.max(0, (y / maxScroll) * 100)).toFixed(2) + '%';
        }
        if (backTop) {
            backTop.classList.toggle('show', y > 360);
        }
    }
    let tick = false;
    window.addEventListener('scroll', function () {
        if (tick) return;
        tick = true;
        requestAnimationFrame(function () {
            tick = false;
            updateDefaultScrollUI();
        });
    }, { passive: true });
    window.addEventListener('load', updateDefaultScrollUI);
})();
<?php endif; ?>
</script>

<div class="mw-toast" id="mwToast" role="status" aria-live="polite"></div>
<button type="button" class="mw-backtop" id="mwBackTop" onclick="window.scrollTo({top:0,behavior:'smooth'})" title="উপরে যান" aria-label="উপরে যান">↑</button>
<?php if (!$isPublicView): ?>
<!-- মোবাইল ভিউ প্রিভিউ মডাল -->
<div class="mv-modal" id="mobilePreviewModal" onclick="if(event.target===this)closeMobilePreview()">
    <div class="mv-box">
        <div class="mv-head">
            <h3>📱 মোবাইল ভিউ (375×812)</h3>
            <div class="mv-actions">
                <button type="button" class="mw-tool" onclick="openMobilePreview(window.location.href)">এই পেজ</button>
                <button type="button" class="mw-tool" onclick="openMobilePreview('index.php')">মূল পেজ</button>
                <button type="button" class="bs-close" onclick="closeMobilePreview()" aria-label="বন্ধ করুন">&times;</button>
            </div>
        </div>
        <div class="mv-phone">
            <iframe id="mobilePreviewFrame" title="মোবাইল ভিউ প্রিভিউ"></iframe>
        </div>
    </div>
</div>
<?php endif; ?>
</body>
</html>