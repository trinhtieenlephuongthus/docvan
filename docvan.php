<?php
/**
 * LINK BÁO -> GIỌNG ĐỌC + ẢNH -> VIDEO  (bản chạy được trên InfinityFree)
 *
 * Không dùng ffmpeg. Phân công:
 *  - PHP (server): lấy bài viết, lấy ảnh, lấy giọng đọc Google (đóng vai proxy vì trình duyệt bị chặn CORS).
 *  - Piper (tùy chọn): gọi piper.exe trên máy chủ để đọc bằng các giọng .onnx trong thư mục ./piper.
 *  - JavaScript (trình duyệt): ghép giọng đọc, vẽ ảnh lên canvas và quay thành video bằng MediaRecorder.
 */

// ===== VieNeu-TTS (tùy chọn) =====
// Địa chỉ máy chủ VieNeu đang chạy apps.openai_speech, ví dụ 'https://ten-cua-ban.trycloudflare.com'
// (không có dấu / ở cuối). Để trống thì ẩn lựa chọn VieNeu và chỉ dùng giọng Google.
const VIENEU_API = '';
const VIENEU_KEY = '';   // để trống nếu máy chủ không yêu cầu khóa
const VIENEU_MODEL = 'vieneu-v3-turbo';

// ===== Piper-TTS (tùy chọn, giọng offline trong thư mục ./piper) =====
// Đường dẫn tới piper.exe (bản CLI của piper-tts). Để trống để tự dò theo thứ tự:
//   1. ./piper/piper.exe
//   2. D:\CapCapTTS\python-portable-cpu\Scripts\piper.exe  (bản đang có trên máy này)
//   3. piper.exe trong PATH
// Có thể đặt piper.exe ngay trong thư mục piper cho gọn, hoặc sửa hằng số này.
// Lưu ý: máy chủ PHP phải bật proc_open thì Piper mới chạy được.
const PIPER_EXE = '';
const PIPER_DIR = __DIR__ . DIRECTORY_SEPARATOR . 'piper';
const PIPER_VOICES_JSON = PIPER_DIR . DIRECTORY_SEPARATOR . 'voices.json';
const PIPER_CONFIG_JSON = PIPER_DIR . DIRECTORY_SEPARATOR . 'config.json';
const PIPER_MAX_CHARS = 400;   // giới hạn ký tự mỗi lần gọi piper
const PIPER_TIMEOUT = 120;     // giây
const PIPER_CACHE = true;      // lưu lại âm thanh đã tạo trong work/piper-cache

const MAX_CHARS = 6000;   // giới hạn số ký tự đọc
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';

$action = $_GET['action'] ?? '';

function json_out(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function http_get(string $url, string $referer = '', ?string &$ctype = null, int $maxBytes = 8000000) {
    if (!function_exists('curl_init')) throw new Exception('Host không bật cURL.');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => UA,
        CURLOPT_REFERER => $referer ?: $url,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_HTTPHEADER => ['Accept-Language: vi,en;q=0.8'],
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ctype = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false || $code >= 400) throw new Exception("Không tải được (HTTP $code) $err");
    if (strlen($body) > $maxBytes) throw new Exception('Tệp quá lớn.');
    return $body;
}

function is_public_url(string $url): bool {
    $p = parse_url($url);
    if (!$p || !isset($p['host']) || !preg_match('#^https?$#i', $p['scheme'] ?? '')) return false;
    $ip = gethostbyname($p['host']);
    return (bool)filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
}

function abs_url(string $src, string $base): string {
    $src = trim($src);
    if ($src === '' || str_starts_with($src, 'data:')) return '';
    if (preg_match('#^https?://#i', $src)) return $src;
    $p = parse_url($base);
    $scheme = $p['scheme'] ?? 'https';
    $host = $p['host'] ?? '';
    if (str_starts_with($src, '//')) return "$scheme:$src";
    if (str_starts_with($src, '/')) return "$scheme://$host$src";
    $path = rtrim(dirname($p['path'] ?? '/'), '/');
    return "$scheme://$host$path/$src";
}

function extract_article(string $html, string $base): array {
    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xp = new DOMXPath($dom);

    $meta = function (string $prop) use ($xp) {
        $n = $xp->query("//meta[@property='$prop' or @name='$prop']/@content");
        return $n->length ? trim($n->item(0)->nodeValue) : '';
    };
    $title = $meta('og:title');
    if (!$title) { $h = $xp->query('//h1'); $title = $h->length ? trim($h->item(0)->textContent) : ''; }
    if (!$title) { $t = $xp->query('//title'); $title = $t->length ? trim($t->item(0)->textContent) : 'Bai viet'; }
    $title = preg_replace('/\s+/u', ' ', $title);
    $ogImage = $meta('og:image');

    foreach ($xp->query('//script|//style|//noscript|//figcaption|//nav|//footer|//aside|//form|//iframe') as $n) {
        $n->parentNode?->removeChild($n);
    }

    $scores = []; $nodes = [];
    foreach ($xp->query('//p') as $p) {
        $t = trim(preg_replace('/\s+/u', ' ', $p->textContent));
        if (mb_strlen($t) < 25) continue;
        $par = $p->parentNode;
        $key = $par->getNodePath();
        $scores[$key] = ($scores[$key] ?? 0) + mb_strlen($t);
        $nodes[$key] = $par;
    }
    if (!$scores) throw new Exception('Không tìm thấy đoạn văn nào trong trang.');
    arsort($scores);
    $best = $nodes[array_key_first($scores)];

    $paras = [];
    foreach ($xp->query('.//p', $best) as $p) {
        $t = trim(preg_replace('/\s+/u', ' ', $p->textContent));
        if (mb_strlen($t) < 20) continue;
        if (preg_match('/^(Xem thêm|Đọc thêm|Tin liên quan|Nguồn:|Ảnh:)/iu', $t)) continue;
        $paras[] = $t;
    }

    $images = [];
    if ($ogImage) $images[] = abs_url($ogImage, $base);
    foreach ($xp->query('.//img', $best) as $img) {
        foreach (['data-src', 'data-original', 'data-lazy-src', 'src'] as $attr) {
            $v = $img->getAttribute($attr);
            if ($v) { $u = abs_url($v, $base); if ($u) $images[] = $u; break; }
        }
    }
    $images = array_values(array_unique(array_filter($images)));

    $text = implode("\n", $paras);
    if (mb_strlen($text) > MAX_CHARS) $text = mb_substr($text, 0, MAX_CHARS) . '…';
    return ['title' => $title, 'text' => $text, 'images' => array_slice($images, 0, 14)];
}

/* ---------- Piper (giọng offline) ---------- */

function piper_which(string $name): string {
    if (!function_exists('shell_exec') || !function_exists('escapeshellarg')) return '';
    $cmd = PHP_OS_FAMILY === 'Windows'
        ? 'where ' . escapeshellarg($name) . ' 2>NUL'
        : 'command -v ' . escapeshellarg($name) . ' 2>/dev/null';
    $out = @shell_exec($cmd);
    if (!is_string($out)) return '';
    foreach (preg_split('/\R/', $out) as $line) {
        $line = trim($line);
        if ($line !== '' && is_file($line)) return $line;
    }
    return '';
}

function piper_exe(): string {
    static $exe = null;
    if ($exe !== null) return $exe;
    $bin = PHP_OS_FAMILY === 'Windows' ? 'piper.exe' : 'piper';
    $cands = [];
    if (PIPER_EXE !== '') {
        if (strpbrk(PIPER_EXE, '\\/') === false) {
            $found = piper_which(PIPER_EXE);
            if ($found !== '') return $exe = $found;
        }
        $cands[] = PIPER_EXE;
    }
    $cands[] = PIPER_DIR . DIRECTORY_SEPARATOR . $bin;
    $cands[] = 'D:\\CapCapTTS\\python-portable-cpu\\Scripts\\piper.exe';
    foreach ($cands as $c) {
        if ($c !== '' && is_file($c)) return $exe = $c;
    }
    return $exe = piper_which($bin);
}

// Danh sách giọng lấy từ piper/voices.json, chỉ giữ các giọng có file .onnx tồn tại.
function piper_voices(): array {
    static $voices = null;
    if ($voices !== null) return $voices;
    $voices = [];
    $raw = @file_get_contents(PIPER_VOICES_JSON);
    if ($raw === false) return $voices;
    $list = json_decode($raw, true);
    if (!is_array($list)) return $voices;
    foreach ($list as $v) {
        if (!is_array($v)) continue;
        $name = trim((string)($v['name'] ?? ''));
        $path = trim((string)($v['audio_path'] ?? ''));
        if ($name === '' || $path === '') continue;
        if (!preg_match('/^[\p{L}\p{N} ._()\-]+$/u', $name)) continue;
        $file = preg_match('#^(?:[A-Za-z]:[\\\\/]|/)#', $path)
            ? $path
            : __DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
        if (!is_file($file)) continue;
        $voices[$name] = [
            'name' => $name,
            'gender' => (string)($v['gender'] ?? ''),
            'description' => (string)($v['description'] ?? ''),
            'file' => $file,
        ];
    }
    return $voices;
}

// piper.exe đọc config tại "<model>.onnx.json"; tạo từ config.json nếu còn thiếu.
function piper_ensure_config(string $model): void {
    $cfg = $model . '.json';
    if (is_file($cfg)) return;
    if (!is_file(PIPER_CONFIG_JSON)) throw new Exception('Thiếu file cấu hình piper/config.json.');
    if (!@copy(PIPER_CONFIG_JSON, $cfg)) {
        throw new Exception('Không tạo được ' . basename($cfg) . '. Hãy chép piper/config.json thành ' . basename($cfg) . ' trong thư mục piper.');
    }
}

function piper_clean_cache(string $dir): void {
    $files = @glob($dir . DIRECTORY_SEPARATOR . '*.wav');
    if (!$files || count($files) <= 300) return;
    usort($files, fn($a, $b) => @filemtime($a) <=> @filemtime($b));
    foreach (array_slice($files, 0, count($files) - 300) as $f) @unlink($f);
}

// Chạy piper.exe cho một đoạn văn, trả về nội dung WAV.
function piper_synth(string $exe, string $model, string $text): string {
    if (!function_exists('proc_open')) {
        throw new Exception('Máy chủ PHP đã tắt proc_open nên không chạy được Piper. Hãy dùng VieNeu hoặc Google.');
    }
    piper_ensure_config($model);

    $norm = preg_replace('/\s+/u', ' ', $text);
    $text = trim($norm !== null ? $norm : $text);
    if ($text === '') throw new Exception('Đoạn văn rỗng.');

    $cacheDir = __DIR__ . DIRECTORY_SEPARATOR . 'work' . DIRECTORY_SEPARATOR . 'piper-cache';
    if (PIPER_CACHE && !is_dir($cacheDir)) @mkdir($cacheDir, 0775, true);
    $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . sha1(basename($model) . "\0" . $text) . '.wav';
    if (PIPER_CACHE && is_file($cacheFile) && filesize($cacheFile) > 500) {
        $cached = @file_get_contents($cacheFile);
        if ($cached !== false) return $cached;
    }

    $workDir = __DIR__ . DIRECTORY_SEPARATOR . 'work' . DIRECTORY_SEPARATOR . 'piper';
    if (!is_dir($workDir) && !@mkdir($workDir, 0775, true) && !is_dir($workDir)) {
        throw new Exception('Không tạo được thư mục tạm work/piper.');
    }
    $base = $workDir . DIRECTORY_SEPARATOR . 'tts_' . bin2hex(random_bytes(6));
    $txt = $base . '.txt';
    $wav = $base . '.wav';
    if (@file_put_contents($txt, $text . "\n") === false) throw new Exception('Không ghi được file văn bản tạm.');

    // Dùng mảng lệnh để không phải qua shell, tránh lỗi dấu cách/tiếng Việt trong đường dẫn.
    $cmd = [$exe, '-m', $model, '-i', $txt, '-f', $wav];
    $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open($cmd, $desc, $pipes, __DIR__);
    if (!is_resource($proc)) {
        @unlink($txt);
        throw new Exception('Không chạy được piper.exe: ' . $exe);
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $err = '';
    $deadline = microtime(true) + PIPER_TIMEOUT;
    $status = proc_get_status($proc);
    while ($status['running']) {
        $err .= (string)stream_get_contents($pipes[2]);
        if (microtime(true) > $deadline) { @proc_terminate($proc, 9); break; }
        usleep(20000);
        $status = proc_get_status($proc);
    }
    $err .= (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    @proc_close($proc);
    @unlink($txt);

    if (!is_file($wav) || filesize($wav) < 500) {
        @unlink($wav);
        $msg = trim(preg_replace('/\s+/', ' ', $err));
        if (mb_strlen($msg) > 300) $msg = mb_substr($msg, -300);
        throw new Exception('Piper không tạo được âm thanh.' . ($msg !== '' ? ' ' . $msg : ''));
    }
    $bin = @file_get_contents($wav);
    @unlink($wav);
    if ($bin === false || substr($bin, 0, 4) !== 'RIFF') throw new Exception('Piper trả về tệp không hợp lệ.');

    if (PIPER_CACHE) {
        @file_put_contents($cacheFile, $bin);
        piper_clean_cache($cacheDir);
    }
    return $bin;
}

/* ---------- API ---------- */

if ($action === 'article') {
    try {
        $url = trim($_GET['url'] ?? '');
        if (!is_public_url($url)) throw new Exception('Link không hợp lệ.');
        $ct = null;
        $html = http_get($url, '', $ct, 3000000);
        $art = extract_article($html, $url);
        if (mb_strlen($art['text']) < 100) throw new Exception('Không trích xuất được nội dung bài viết.');
        json_out(['ok' => true] + $art);
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => $e->getMessage()], 200);
    }
}

if ($action === 'tts') {
    $q = trim($_GET['q'] ?? '');
    if ($q === '' || mb_strlen($q) > 220) { http_response_code(400); exit('Bad text'); }
    try {
        $u = 'https://translate.google.com/translate_tts?ie=UTF-8&client=tw-ob&tl=vi&q=' . urlencode($q);
        $ct = null;
        $mp3 = http_get($u, 'https://translate.google.com/', $ct, 2000000);
        if (strlen($mp3) < 200) throw new Exception('Google không trả về âm thanh.');
        header('Content-Type: audio/mpeg');
        header('Content-Length: ' . strlen($mp3));
        header('Cache-Control: public, max-age=86400');
        echo $mp3;
    } catch (Throwable $e) {
        http_response_code(502);
        echo $e->getMessage();
    }
    exit;
}

function vieneu_request(string $path, ?array $json, int $timeout): array {
    if (VIENEU_API === '') throw new Exception('Chưa cấu hình VIENEU_API.');
    if (!function_exists('curl_init')) throw new Exception('Host không bật cURL.');
    $ch = curl_init(rtrim(VIENEU_API, '/') . $path);
    $headers = ['Accept: */*'];
    if (VIENEU_KEY !== '') $headers[] = 'Authorization: Bearer ' . VIENEU_KEY;
    $opt = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_USERAGENT => UA,
    ];
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        $opt[CURLOPT_POST] = true;
        $opt[CURLOPT_POSTFIELDS] = json_encode($json, JSON_UNESCAPED_UNICODE);
    }
    $opt[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opt);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ct = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false || $code >= 400) throw new Exception("Máy chủ VieNeu lỗi (HTTP $code) $err");
    return [$body, $ct];
}

if ($action === 'voices') {
    try {
        [$body] = vieneu_request('/v1/voices', null, 10);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo $body;
    } catch (Throwable $e) {
        json_out(['error' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'vtts') {
    @set_time_limit(90);
    $q = trim($_GET['q'] ?? '');
    $voice = trim($_GET['voice'] ?? '');
    if ($q === '' || mb_strlen($q) > 400) { http_response_code(400); exit('Bad text'); }
    if ($voice === '' || mb_strlen($voice) > 60 || preg_match('/[\x00-\x1f"\\\\]/', $voice)) { http_response_code(400); exit('Bad voice'); }
    try {
        [$wav] = vieneu_request('/v1/audio/speech', [
            'model' => VIENEU_MODEL,
            'voice' => $voice,
            'input' => $q,
            'response_format' => 'wav',
        ], 80);
        if (strlen($wav) < 500) throw new Exception('VieNeu không trả về âm thanh.');
        header('Content-Type: audio/wav');
        header('Content-Length: ' . strlen($wav));
        echo $wav;
    } catch (Throwable $e) {
        http_response_code(502);
        echo $e->getMessage();
    }
    exit;
}

if ($action === 'pvoices') {
    $exe = piper_exe();
    $canRun = function_exists('proc_open');
    $list = [];
    foreach (piper_voices() as $v) {
        $list[] = ['name' => $v['name'], 'gender' => $v['gender'], 'description' => $v['description']];
    }
    $ok = $canRun && $exe !== '' && count($list) > 0;
    $error = '';
    if (!$ok) {
        if (!$canRun) {
            $error = 'Máy chủ PHP đã tắt proc_open nên không chạy được Piper.';
        } elseif ($exe === '') {
            $error = 'Chưa tìm thấy piper.exe. Hãy đặt piper.exe vào thư mục piper/ hoặc sửa PIPER_EXE trong docvan.php.';
        } else {
            $error = 'Không đọc được giọng nào trong piper/voices.json (kiểm tra các file .onnx).';
        }
    }
    json_out(['ok' => $ok, 'available' => $ok, 'voices' => $list, 'error' => $error]);
}

if ($action === 'pipertts') {
    @set_time_limit(PIPER_TIMEOUT + 30);
    $q = trim($_GET['q'] ?? '');
    $voice = trim($_GET['voice'] ?? '');
    if ($q === '' || mb_strlen($q) > PIPER_MAX_CHARS) { http_response_code(400); exit('Bad text'); }
    $voices = piper_voices();
    if ($voice === '' || !isset($voices[$voice])) { http_response_code(400); exit('Bad voice'); }
    try {
        $exe = piper_exe();
        if ($exe === '') throw new Exception('Chưa tìm thấy piper.exe trên máy chủ.');
        $wav = piper_synth($exe, $voices[$voice]['file'], $q);
        header('Content-Type: audio/wav');
        header('Content-Length: ' . strlen($wav));
        header('Cache-Control: no-store');
        echo $wav;
    } catch (Throwable $e) {
        http_response_code(502);
        echo $e->getMessage();
    }
    exit;
}

if ($action === 'img') {
    try {
        $u = trim($_GET['u'] ?? '');
        if (!is_public_url($u)) throw new Exception('Link ảnh không hợp lệ.');
        $ct = null;
        $bin = http_get($u, '', $ct, 8000000);
        if (!@getimagesizefromstring($bin)) throw new Exception('Không phải ảnh.');
        header('Content-Type: ' . ($ct ?: 'image/jpeg'));
        header('Content-Length: ' . strlen($bin));
        header('Cache-Control: public, max-age=86400');
        echo $bin;
    } catch (Throwable $e) {
        http_response_code(502);
        echo $e->getMessage();
    }
    exit;
}

// Dữ liệu cho giao diện chính
$piperVoiceList = [];
foreach (piper_voices() as $v) {
    $piperVoiceList[] = ['name' => $v['name'], 'gender' => $v['gender'], 'description' => $v['description']];
}
$piperProc = function_exists('proc_open');
$piperAvailable = $piperProc && piper_exe() !== '' && count($piperVoiceList) > 0;
$piperWhy = $piperAvailable ? '' : (!$piperProc
    ? 'máy chủ tắt proc_open'
    : (count($piperVoiceList) === 0 ? 'chưa có giọng trong piper/voices.json' : 'chưa tìm thấy piper.exe'));
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Đọc link báo thành video</title>
<style>
  :root{--bg:#101418;--panel:#171d24;--line:#27313c;--text:#e8edf2;--muted:#8a97a5;--accent:#4cc9b0;--accent-ink:#06211c;--err:#ff7a7a}
  *{box-sizing:border-box}
  html,body{margin:0}
  body{background:var(--bg);color:var(--text);font:16px/1.55 "Segoe UI",system-ui,sans-serif;min-height:100vh;padding:48px 20px}
  .wrap{max-width:760px;margin:0 auto}
  h1{font-size:clamp(28px,5vw,42px);line-height:1.15;margin:0 0 8px;font-weight:700;letter-spacing:-.02em}
  .sub{color:var(--muted);margin:0 0 32px;max-width:56ch}
  .panel{background:var(--panel);border:1px solid var(--line);border-radius:14px;padding:24px}
  label,.lbl{display:block;font-size:14px;color:var(--muted);margin:0 0 6px}
  input[type=url],select{width:100%;background:#0d1116;color:var(--text);border:1px solid var(--line);border-radius:10px;padding:13px 14px;font:inherit}
  input:focus,select:focus,button:focus-visible,.seg input:focus-visible+span{outline:2px solid var(--accent);outline-offset:1px}
  .opts{display:grid;grid-template-columns:1fr 1fr;gap:18px;margin-top:18px}
  @media(max-width:600px){.opts{grid-template-columns:1fr}}
  .seg{display:flex;border:1px solid var(--line);border-radius:10px;overflow:hidden}
  .seg label{flex:1;margin:0;cursor:pointer}
  .seg input{position:absolute;opacity:0;pointer-events:none}
  .seg span{display:block;text-align:center;padding:12px 8px;color:var(--text);font-size:15px}
  .seg input:checked+span{background:var(--accent);color:var(--accent-ink);font-weight:700}
  .speedhead{display:flex;justify-content:space-between;align-items:baseline}
  #speedval{color:var(--text);font-weight:700;font-variant-numeric:tabular-nums}
  input[type=range]{width:100%;accent-color:var(--accent);margin:10px 0 0}
  .ticks{display:flex;justify-content:space-between;font-size:12px;color:var(--muted)}
  .btn{margin-top:18px;width:100%;border:0;border-radius:10px;padding:14px;font:inherit;font-weight:700;cursor:pointer}
  .primary{background:var(--accent);color:var(--accent-ink);margin-top:22px}
  .ghost{background:transparent;color:var(--text);border:1px solid var(--line)}
  .btn:disabled,input:disabled+span{opacity:.55;cursor:progress}
  .folder{font-size:13px;color:var(--muted);margin-top:8px;word-break:break-all}
  .status{margin-top:24px;display:none}
  .bar{height:8px;background:#0d1116;border-radius:99px;overflow:hidden;border:1px solid var(--line)}
  .bar>i{display:block;height:100%;width:0;background:var(--accent);transition:width .3s}
  .msg{margin-top:10px;color:var(--muted);font-size:14px;word-break:break-word}
  .msg.err{color:var(--err)}
  .warn{margin-top:10px;font-size:13px;color:#e8c26b}
  .result{margin-top:24px;display:none}
  .result h2{font-size:18px;margin:0 0 12px}
  canvas,video{width:100%;border-radius:10px;background:#000;border:1px solid var(--line);display:block}
  canvas.portrait,video.portrait{max-width:360px;margin-inline:auto}
  #cv{margin-top:20px;display:none}
  .saved{margin:12px 0 0;font-size:14px;color:var(--muted);word-break:break-all}
  .dl{display:inline-block;margin-top:12px;color:var(--accent);font-weight:600}
  @media (prefers-reduced-motion:reduce){.bar>i{transition:none}}
</style>
</head>
<body>
<div class="wrap">
  <h1>Dán link báo, nhận video có giọng đọc</h1>
  <p class="sub">Công cụ lấy nội dung bài viết, đọc thành tiếng, ghép với ảnh trong bài và tạo video ngay trên trình duyệt của bạn.</p>

  <form class="panel" id="f">
    <label for="url">Link bài viết</label>
    <input type="url" id="url" required placeholder="https://thethao247.vn/…html">

    <div class="opts">
      <div>
        <span class="lbl">Tỷ lệ khung hình</span>
        <div class="seg" role="radiogroup" aria-label="Tỷ lệ khung hình">
          <label><input type="radio" name="ratio" value="16:9" checked><span>16:9 (ngang)</span></label>
          <label><input type="radio" name="ratio" value="9:16"><span>9:16 (dọc)</span></label>
        </div>
      </div>
      <div>
        <div class="speedhead">
          <label for="speed">Tốc độ video</label>
          <span id="speedval">1.00x</span>
        </div>
        <input type="range" id="speed" min="0.5" max="2" step="0.05" value="1">
        <div class="ticks"><span>0.5x chậm</span><span>1x</span><span>2x nhanh</span></div>
      </div>
    </div>

    <div class="opts">
      <div>
        <span class="lbl">Chữ chạy trong video</span>
        <div class="seg" role="radiogroup" aria-label="Chữ chạy trong video">
          <label><input type="radio" name="sub" value="off"><span>Tắt</span></label>
          <label><input type="radio" name="sub" value="line"><span>Theo câu</span></label>
          <label><input type="radio" name="sub" value="word" checked><span>Chạy từng từ</span></label>
        </div>
      </div>
      <div>
        <div class="speedhead">
          <label for="subsize">Cỡ chữ</label>
          <span id="subsizeval">100%</span>
        </div>
        <input type="range" id="subsize" min="70" max="150" step="5" value="100">
        <div class="ticks"><span>Nhỏ</span><span>Vừa</span><span>Lớn</span></div>
      </div>
    </div>

    <div style="margin-top:18px">
      <label for="engine">Nguồn giọng đọc</label>
      <select id="engine">
        <option value="google">Google (đổi giọng bằng hiệu ứng cao độ)</option>
        <option value="vieneu">VieNeu-TTS (25 giọng thật, nhiều vùng miền)</option>
        <option value="piper"<?= $piperAvailable ? '' : ' disabled' ?>><?= $piperAvailable ? 'Piper (giọng offline, ' . count($piperVoiceList) . ' giọng)' : 'Piper (không dùng được — ' . $piperWhy . ')' ?></option>
      </select>
    </div>

    <div id="gBox" style="margin-top:18px">
      <label for="voice">Giọng đọc</label>
      <select id="voice">
        <option value="base">Giọng gốc (nữ)</option>
        <option value="high">Nữ cao, trong</option>
        <option value="low">Nam trầm</option>
        <option value="deep">Nam rất trầm</option>
        <option value="kid">Giọng trẻ, vui</option>
        <option value="duo" selected>2 giọng luân phiên (nữ và nam)</option>
        <option value="trio">3 giọng luân phiên (nữ cao, nữ gốc, nam trầm)</option>
      </select>
    </div>

    <div id="vBox" style="margin-top:18px;display:none">
      <div class="opts" style="margin-top:0">
        <div>
          <label for="v1">Giọng 1</label>
          <select id="v1"></select>
        </div>
        <div>
          <label for="v2">Giọng 2 (đọc xen kẽ từng câu)</label>
          <select id="v2"></select>
        </div>
      </div>
      <div class="folder" id="vnote">Đang tải danh sách giọng…</div>
    </div>

    <div id="pBox" style="margin-top:18px;display:none">
      <div class="opts" style="margin-top:0">
        <div>
          <label for="p1">Giọng Piper 1</label>
          <select id="p1"></select>
        </div>
        <div>
          <label for="p2">Giọng Piper 2 (đọc xen kẽ từng câu)</label>
          <select id="p2"></select>
        </div>
      </div>
      <div class="folder" id="pnote">Đang nạp danh sách giọng Piper…</div>
    </div>

    <div style="margin-top:18px">
      <span class="lbl">Màu chữ chạy</span>
      <div class="seg" role="radiogroup" aria-label="Màu chữ chạy">
        <label><input type="radio" name="color" value="one"><span>Một màu vàng</span></label>
        <label><input type="radio" name="color" value="word" checked><span>Mỗi từ một màu</span></label>
        <label><input type="radio" name="color" value="chunk"><span>Mỗi câu một màu</span></label>
      </div>
    </div>

    <div style="margin-top:18px">
      <span class="lbl">Ảnh chân dung nhép miệng (tùy chọn)</span>
      <input type="file" id="pfile" accept="image/jpeg,image/png,image/webp" style="width:100%;color:var(--muted)">
      <div id="pbox" style="display:none;margin-top:12px">
        <div class="folder" style="margin:0 0 8px">Bấm vào khe miệng (chỗ giữa hai môi) trên ảnh, rồi chỉnh độ rộng cho vừa miệng. Ảnh xem thử tự mở miệng liên tục để bạn kiểm tra.</div>
        <canvas id="pcv" width="360" height="480" style="max-width:360px;cursor:crosshair"></canvas>
        <div class="speedhead" style="margin-top:12px">
          <label for="pmw">Độ rộng miệng</label>
          <span id="pmwval">14%</span>
        </div>
        <input type="range" id="pmw" min="5" max="30" step="0.5" value="14">
        <div style="margin-top:12px">
          <span class="lbl">Bố cục trong video</span>
          <div class="seg" role="radiogroup" aria-label="Bố cục chân dung">
            <label><input type="radio" name="layout" value="full" checked><span>Chân dung toàn khung</span></label>
            <label><input type="radio" name="layout" value="pip"><span>Ảnh bài viết + chân dung ở góc</span></label>
          </div>
        </div>
        <button type="button" class="btn ghost" id="pclear" style="margin-top:12px">Bỏ ảnh chân dung</button>
      </div>
    </div>

    <button type="button" class="btn ghost" id="pick">Chọn thư mục lưu video</button>
    <div class="folder" id="folder">Chưa chọn. Khi chọn thư mục (ví dụ D:\giongdoc\dọc link bao), video sẽ tự lưu vào đó.</div>

    <button type="submit" class="btn primary" id="go">Tạo video</button>
    <div class="warn">Giữ tab này mở và hiển thị trong lúc tạo. Video được quay theo thời gian thực, nên thời gian chờ bằng đúng độ dài video (tốc độ càng cao càng nhanh xong).</div>

    <div class="status" id="status">
      <div class="bar"><i id="fill"></i></div>
      <div class="msg" id="msg">Đang bắt đầu…</div>
    </div>
    <canvas id="cv" width="1280" height="720"></canvas>
  </form>

  <div class="panel result" id="result">
    <h2 id="rtitle"></h2>
    <video id="player" controls></video>
    <p class="saved" id="saved"></p>
    <a class="dl" id="dl" href="#">Tải video về máy</a>
  </div>
</div>

<script>
const $ = s => document.querySelector(s);
const VIENEU_ON = <?= VIENEU_API !== '' ? 'true' : 'false' ?>;
const PIPER_ON = <?= $piperAvailable ? 'true' : 'false' ?>;
const PIPER_VOICES = <?= json_encode($piperVoiceList, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
let ENGINE = 'google'; // google | vieneu | piper
let VN1 = '', VN2 = '';
let P1 = '', P2 = '';
let PORTRAIT = null;               // {bmp, mx, my, mw, bg} tọa độ tính theo pixel ảnh gốc
let LAYOUT = 'full';               // full | pip
let ENV = null;                    // {n, open, wid, teeth}: hình miệng theo giọng đọc, 60 mẫu/giây
let BUSY = false;

// Danh sách dự phòng nếu không đọc được từ máy chủ (theo tài liệu VieNeu-TTS v3 Turbo)
const VN_FALLBACK = ['Mai Anh', 'Hải Đăng', 'Adam bựa', 'Trúc Ly', 'Thiện Minh', 'Thùy Dung', 'Thiền Tâm Đức',
  'Ngọc Huyền', 'Quang Sơn', 'Ngọc Trân', 'Minh Đức', 'Phạm Tuyên', 'Xuân Vĩnh', 'Thanh Bình', 'Ngọc Linh',
  'Đoan Trang', 'Quỳnh Anh', 'Quốc Tuấn', 'Adam', 'Thái Sơn', 'Thục Đoan', 'Minh Triết', 'Mỹ Duyên', 'Đức Trí', 'Kim Thanh'];
let vnLoaded = false;

function parseVoices(j) {
  const arr = Array.isArray(j) ? j : (j && (j.voices || j.data)) || [];
  const names = arr.map(x => typeof x === 'string' ? x : (x && (x.name || x.id || x.label || x.voice_id)) || '').filter(Boolean);
  return [...new Set(names)];
}

async function loadVnVoices() {
  if (vnLoaded) return;
  vnLoaded = true;
  let names = [];
  try {
    const r = await fetch('?action=voices');
    names = parseVoices(await r.json());
  } catch (_) {}
  const live = names.length > 0;
  if (!live) names = VN_FALLBACK;
  const opt = n => `<option value="${n.replace(/"/g, '&quot;')}">${n}</option>`;
  $('#v1').innerHTML = names.map(opt).join('');
  $('#v2').innerHTML = '<option value="">Không dùng (chỉ 1 giọng)</option>' + names.map(opt).join('');
  if (names.includes('Mai Anh')) $('#v1').value = 'Mai Anh';
  const second = names.find(n => n === 'Hải Đăng') || names.find(n => n !== $('#v1').value) || '';
  $('#v2').value = second;
  $('#vnote').textContent = live
    ? `Đã tải ${names.length} giọng từ máy chủ VieNeu.`
    : 'Không đọc được danh sách từ máy chủ VieNeu nên dùng danh sách mặc định. Nếu đọc lỗi, kiểm tra VIENEU_API.';
}

function fillPiperVoices() {
  const vs = Array.isArray(PIPER_VOICES) ? PIPER_VOICES : [];
  const label = v => v.name + (v.gender === 'male' ? ' — nam' : v.gender === 'female' ? ' — nữ' : '');
  const fill = (sel, emptyLabel) => {
    sel.innerHTML = '';
    if (emptyLabel) {
      const o = document.createElement('option');
      o.value = '';
      o.textContent = emptyLabel;
      sel.appendChild(o);
    }
    for (const v of vs) {
      const o = document.createElement('option');
      o.value = v.name;
      o.textContent = label(v);
      if (v.description) o.title = v.description;
      sel.appendChild(o);
    }
  };
  fill($('#p1'), '');
  fill($('#p2'), 'Không dùng (chỉ 1 giọng)');
  if (vs.length) {
    const first = vs.find(v => v.name === 'Ban Mai') || vs[0];
    $('#p1').value = first.name;
    const second = vs.find(v => v.gender && first.gender && v.gender !== first.gender) || vs.find(v => v.name !== first.name);
    if (second) $('#p2').value = second.name;
  }
  $('#pnote').textContent = vs.length
    ? `${vs.length} giọng Piper có sẵn trong thư mục piper. Giọng 2 để trống nếu chỉ muốn đọc một giọng.`
    : 'Không có giọng Piper nào. Kiểm tra piper/voices.json và các file .onnx trong thư mục piper.';
}
fillPiperVoices();

(function initEngine() {
  const sel = $('#engine');
  if (!VIENEU_ON) {
    const o = sel.querySelector('[value=vieneu]');
    o.disabled = true;
    o.textContent += ' (chưa cấu hình VIENEU_API trong docvan.php)';
  }
  if (!PIPER_ON) {
    const o = sel.querySelector('[value=piper]');
    if (o) o.disabled = true;
  }
  const sync = () => {
    const vn = sel.value === 'vieneu';
    const pi = sel.value === 'piper';
    $('#gBox').style.display = (vn || pi) ? 'none' : '';
    $('#vBox').style.display = vn ? '' : 'none';
    $('#pBox').style.display = pi ? '' : 'none';
    if (vn) loadVnVoices();
  };
  sel.addEventListener('change', sync);
  sync();
})();
const FPS = 30;
let W = 1280, H = 720;
let dirHandle = null;
let SUB = 'word';      // off | line | word
let SUBSCALE = 1;      // hệ số cỡ chữ phụ đề
let COLORMODE = 'word'; // one | word | chunk
let VOICE = 'duo';      // khóa trong VOICES
// Hệ số cao độ cho từng câu (luân phiên theo thứ tự). >1 là cao hơn, <1 là trầm hơn.
const VOICES = {
  base: [1],
  high: [1.15],
  low:  [0.82],
  deep: [0.72],
  kid:  [1.35],
  duo:  [1.12, 0.82],
  trio: [1.15, 1, 0.80]
};
let timeline = [];     // [{text, start, end}] thời điểm từng đoạn giọng đọc

const setP = (pct, msg, err = false) => {
  $('#fill').style.width = pct + '%';
  $('#msg').textContent = msg;
  $('#msg').className = 'msg' + (err ? ' err' : '');
};

/* ---------- Tốc độ ---------- */
const speedEl = $('#speed');
const showSpeed = () => { $('#speedval').textContent = Number(speedEl.value).toFixed(2) + 'x'; };
speedEl.addEventListener('input', showSpeed);
showSpeed();
const subsizeEl = $('#subsize');
subsizeEl.addEventListener('input', () => { $('#subsizeval').textContent = subsizeEl.value + '%'; });

/* ---------- Chọn thư mục lưu ---------- */
if (!window.showDirectoryPicker || !window.isSecureContext) {
  $('#pick').disabled = true;
  $('#folder').textContent = window.showDirectoryPicker
    ? 'Chọn thư mục cần trang chạy bằng https. Video sẽ được tải về thư mục Downloads.'
    : 'Trình duyệt này không hỗ trợ chọn thư mục (dùng Chrome hoặc Edge). Video sẽ được tải về thư mục Downloads.';
}
$('#pick').onclick = async () => {
  try {
    dirHandle = await window.showDirectoryPicker({ mode: 'readwrite' });
    $('#folder').textContent = 'Sẽ lưu vào thư mục: ' + dirHandle.name;
  } catch (_) {}
};

/* ---------- Tiện ích ---------- */
function slugify(s) {
  return s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd')
    .replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 60) || 'video';
}

function splitChunks(text, max = 180) {
  const sentences = text.split(/(?<=[.!?…;:])\s+|\n+/).map(s => s.trim()).filter(Boolean);
  const chunks = []; let cur = '';
  for (let s of sentences) {
    while (s.length > max) {
      let cut = s.lastIndexOf(',', max);
      if (cut < 40) cut = s.lastIndexOf(' ', max);
      if (cut < 40) cut = max;
      if (cur) { chunks.push(cur); cur = ''; }
      chunks.push(s.slice(0, cut + 1).trim());
      s = s.slice(cut + 1).trim();
    }
    if (!s) continue;
    if ((cur + ' ' + s).trim().length <= max) cur = (cur + ' ' + s).trim();
    else { if (cur) chunks.push(cur); cur = s; }
  }
  if (cur) chunks.push(cur);
  return chunks;
}

async function fetchRetry(url, tries = 3) {
  let last;
  for (let i = 0; i < tries; i++) {
    try {
      const r = await fetch(url);
      if (!r.ok) throw new Error(await r.text());
      return r;
    } catch (e) { last = e; await new Promise(r => setTimeout(r, 600 * (i + 1))); }
  }
  throw last;
}

/* ---------- Tạo giọng đọc ---------- */
async function buildAudio(ctx, chunks) {
  const buffers = new Array(chunks.length);
  let done = 0, next = 0;
  async function worker() {
    while (next < chunks.length) {
      const i = next++;
      let url;
      if (ENGINE === 'vieneu') {
        url = '?action=vtts&q=' + encodeURIComponent(chunks[i]) + '&voice=' + encodeURIComponent(chunkVoice(i));
      } else if (ENGINE === 'piper') {
        url = '?action=pipertts&q=' + encodeURIComponent(chunks[i]) + '&voice=' + encodeURIComponent(chunkVoice(i));
      } else {
        url = '?action=tts&q=' + encodeURIComponent(chunks[i]);
      }
      const r = await fetchRetry(url);
      buffers[i] = await ctx.decodeAudioData(await r.arrayBuffer());
      done++;
      setP(10 + Math.round(50 * done / chunks.length), `Đang tạo giọng đọc… ${done}/${chunks.length}`);
    }
  }
  const workers = ENGINE === 'google' ? 3 : 2;
  await Promise.all(Array.from({ length: workers }, () => worker()));

  const sr = ctx.sampleRate, gap = Math.round(sr * 0.12);
  const rate = chunks.map((_, i) => voiceFactor(i));
  const rs = buffers.map((b, i) => resample(b.getChannelData(0), rate[i]));
  const total = rs.reduce((n, b) => n + b.length + gap, 0);
  const out = ctx.createBuffer(1, total, sr);
  const data = out.getChannelData(0);
  let pos = 0;
  timeline = [];
  rs.forEach((b, i) => {
    data.set(b, pos);
    timeline.push({ i, f: rate[i], text: chunks[i], start: pos / sr, end: (pos + b.length) / sr });
    pos += b.length + gap;
  });
  return out;
}

// Giọng cho câu thứ i: luân phiên giữa giọng 1 và giọng 2 (nếu có chọn)
function chunkVoice(i) {
  const v = (ENGINE === 'piper' ? [P1, P2] : [VN1, VN2]).filter(Boolean);
  return v.length ? v[i % v.length] : '';
}

function voiceFactor(i) {
  if (ENGINE !== 'google') return 1;
  const a = VOICES[VOICE] || [1];
  return a[i % a.length];
}

// Lấy mẫu lại để đổi cao độ: f>1 giọng cao hơn (và ngắn hơn), f<1 giọng trầm hơn (và dài hơn)
function resample(d, f) {
  if (f === 1) return d;
  const n = Math.floor(d.length / f);
  const out = new Float32Array(n);
  const last = d.length - 1;
  for (let i = 0; i < n; i++) {
    const x = i * f, i0 = Math.floor(x), fr = x - i0;
    out[i] = d[i0] * (1 - fr) + d[Math.min(i0 + 1, last)] * fr;
  }
  return out;
}

// AudioBuffer -> WAV, để phát bằng thẻ <audio> (đổi tốc độ mà không méo giọng)
function toWav(buf) {
  const d = buf.getChannelData(0), sr = buf.sampleRate;
  const ab = new ArrayBuffer(44 + d.length * 2);
  const v = new DataView(ab);
  const str = (o, s) => { for (let i = 0; i < s.length; i++) v.setUint8(o + i, s.charCodeAt(i)); };
  str(0, 'RIFF'); v.setUint32(4, 36 + d.length * 2, true); str(8, 'WAVE');
  str(12, 'fmt '); v.setUint32(16, 16, true); v.setUint16(20, 1, true); v.setUint16(22, 1, true);
  v.setUint32(24, sr, true); v.setUint32(28, sr * 2, true); v.setUint16(32, 2, true); v.setUint16(34, 16, true);
  str(36, 'data'); v.setUint32(40, d.length * 2, true);
  for (let i = 0; i < d.length; i++) {
    const s = Math.max(-1, Math.min(1, d[i]));
    v.setInt16(44 + i * 2, s < 0 ? s * 0x8000 : s * 0x7fff, true);
  }
  return new Blob([ab], { type: 'audio/wav' });
}

/* ---------- Tải ảnh ---------- */
async function loadImages(urls) {
  const out = [];
  for (const u of urls) {
    if (out.length >= 8) break;
    try {
      const r = await fetch('?action=img&u=' + encodeURIComponent(u));
      if (!r.ok) continue;
      const bmp = await createImageBitmap(await r.blob());
      if (bmp.width < 300 || bmp.height < 200) continue;
      out.push(bmp);
      setP(5 + Math.min(5, out.length), 'Đã tải ảnh ' + out.length);
    } catch (_) {}
  }
  return out;
}

/* ---------- Vẽ khung hình ---------- */
// Nền mờ phủ kín khung (để ảnh ngang không để lại dải đen trong video dọc)
function makeBg(bmp) {
  const cv = document.createElement('canvas');
  cv.width = W; cv.height = H;
  const c = cv.getContext('2d');
  c.fillStyle = '#0d1116'; c.fillRect(0, 0, W, H);
  if ('filter' in c) {
    const s = Math.max(W / bmp.width, H / bmp.height) * 1.15;
    c.filter = 'blur(28px) brightness(.55)';
    c.drawImage(bmp, (W - bmp.width * s) / 2, (H - bmp.height * s) / 2, bmp.width * s, bmp.height * s);
  }
  return cv;
}

function drawSlide(c, slide, zoom, alpha) {
  const bmp = slide.bmp;
  const s = Math.min(W / bmp.width, H / bmp.height) * zoom;
  const w = bmp.width * s, h = bmp.height * s;
  c.globalAlpha = alpha;
  c.drawImage(slide.bg, 0, 0);
  c.drawImage(bmp, (W - w) / 2, (H - h) / 2, w, h);
  c.globalAlpha = 1;
}

function wrapLines(c, text, maxW) {
  const lines = []; let line = '';
  for (const w of text.split(' ')) {
    const t = line ? line + ' ' + w : w;
    if (c.measureText(t).width > maxW && line) { lines.push(line); line = w; } else line = t;
  }
  if (line) lines.push(line);
  return lines;
}

function drawTitle(c, title, hasImages) {
  const portrait = H > W;
  const fs = portrait ? 46 : 40, lh = fs * 1.3;
  c.font = `700 ${fs}px "Segoe UI", sans-serif`;
  c.textBaseline = 'top';
  c.textAlign = 'left';
  const lines = wrapLines(c, title, W - 110);
  const bh = lines.length * lh + 50;
  let top;
  if (hasImages) {
    top = H - (portrait ? 170 : 0) - bh;
    c.fillStyle = 'rgba(0,0,0,.62)';
    c.fillRect(0, top, W, bh);
  } else {
    top = (H - bh) / 2;
  }
  c.fillStyle = '#fff';
  lines.forEach((l, i) => c.fillText(l, 55, top + 25 + i * lh));
}

function drawFrame(c, t, slides, per, title) {
  c.fillStyle = '#0d1116';
  c.fillRect(0, 0, W, H);

  const fullFace = !!PORTRAIT && LAYOUT === 'full';
  const hasVis = slides.length > 0 || fullFace;

  if (fullFace) {
    drawPortraitFull(c, t);
  } else if (slides.length) {
    const idx = Math.min(Math.floor(t / per), slides.length - 1);
    const local = t - idx * per;
    const zoom = 1 + 0.05 * Math.min(local / per, 1);
    if (idx > 0 && local < 0.6) drawSlide(c, slides[idx - 1], 1.05, 1);
    drawSlide(c, slides[idx], zoom, idx > 0 ? Math.min(local / 0.6, 1) : 1);
  } else {
    const g = c.createLinearGradient(0, 0, W, H);
    g.addColorStop(0, '#16202b'); g.addColorStop(1, '#0d1116');
    c.fillStyle = g; c.fillRect(0, 0, W, H);
  }
  if (PORTRAIT && !fullFace) drawPortraitPip(c, t);
  if (SUB === 'off') {
    if (!hasVis || t < 6) drawTitle(c, title, hasVis);
  } else {
    // Đoạn đọc đầu tiên chính là tiêu đề nên phụ đề đã hiện tiêu đề rồi
    if (!hasVis) drawTitle(c, title, false);
    drawSubtitle(c, t);
  }
}

/* ---------- Chân dung nhép miệng ---------- */
// Phân tích giọng đọc 60 lần/giây:
//  - độ to       -> độ mở miệng
//  - "màu âm"    -> hình miệng: tròn (u, o), mở rộng (a), bè (e, i), lộ răng (s, x)
// Đây là ước lượng từ âm thanh, không nhận dạng chữ, nên chỉ khớp tương đối.
const FFT_N = 512;
const spectralCentroid = (() => {
  const n = FFT_N, bits = Math.log2(n);
  const rev = new Uint32Array(n), cosT = new Float32Array(n / 2), sinT = new Float32Array(n / 2);
  for (let i = 0; i < n; i++) { let r = 0; for (let b = 0; b < bits; b++) if ((i >> b) & 1) r |= 1 << (bits - 1 - b); rev[i] = r; }
  for (let i = 0; i < n / 2; i++) { cosT[i] = Math.cos(2 * Math.PI * i / n); sinT[i] = -Math.sin(2 * Math.PI * i / n); }
  const win = new Float32Array(n);
  for (let i = 0; i < n; i++) win[i] = 0.5 - 0.5 * Math.cos(2 * Math.PI * i / (n - 1));
  const re = new Float32Array(n), im = new Float32Array(n);
  return function (d, start, sr) {
    for (let i = 0; i < n; i++) {
      const k = start + i;
      re[rev[i]] = (k >= 0 && k < d.length ? d[k] : 0) * win[i];
      im[rev[i]] = 0;
    }
    for (let size = 2; size <= n; size <<= 1) {
      const half = size >> 1, step = n / size;
      for (let i = 0; i < n; i += size) {
        for (let j = 0, k = 0; j < half; j++, k += step) {
          const a = i + j, b = a + half;
          const tr = re[b] * cosT[k] - im[b] * sinT[k];
          const ti = re[b] * sinT[k] + im[b] * cosT[k];
          re[b] = re[a] - tr; im[b] = im[a] - ti;
          re[a] += tr; im[a] += ti;
        }
      }
    }
    const binHz = sr / n, maxBin = Math.min(n / 2, Math.floor(6000 / binHz));
    let num = 0, den = 0;
    for (let k = 1; k < maxBin; k++) { const mag = Math.hypot(re[k], im[k]); num += mag * k * binHz; den += mag; }
    return den > 1e-9 ? num / den : 1000;
  };
})();

const KNOTS   = [500, 900, 1300, 2000, 3000];   // tâm phổ (Hz)
const K_OPEN  = [0.72, 1.0, 1.0, 0.62, 0.38];   // hệ số mở miệng
const K_WID   = [0.74, 0.92, 1.0, 1.0, 1.0];    // bề rộng khoang miệng
const K_TEETH = [0.10, 0.20, 0.40, 0.80, 1.0];  // mức lộ răng
function lerpKnots(c, arr) {
  if (c <= KNOTS[0]) return arr[0];
  for (let i = 1; i < KNOTS.length; i++) {
    if (c <= KNOTS[i]) return arr[i - 1] + (arr[i] - arr[i - 1]) * (c - KNOTS[i - 1]) / (KNOTS[i] - KNOTS[i - 1]);
  }
  return arr[arr.length - 1];
}

function computeVisemes(buf) {
  const d = buf.getChannelData(0), sr = buf.sampleRate;
  const hop = Math.max(1, Math.round(sr / 60));
  const n = Math.max(1, Math.floor(d.length / hop));
  const rms = new Float32Array(n), cen = new Float32Array(n);
  for (let i = 0; i < n; i++) {
    const o = i * hop; let sum = 0;
    for (let j = 0; j < hop; j++) { const v = d[o + j] || 0; sum += v * v; }
    rms[i] = Math.sqrt(sum / hop);
    cen[i] = spectralCentroid(d, o + (hop >> 1) - FFT_N / 2, sr);
  }
  const ref = Math.max(1e-4, Float32Array.from(rms).sort()[Math.floor(n * 0.92)] || 1e-4);
  const open = new Float32Array(n), wid = new Float32Array(n), teeth = new Float32Array(n);
  let so = 0, sw = 0.95, st = 0.2, sc = 1000;
  for (let i = 0; i < n; i++) {
    let e = Math.min(1, rms[i] / ref);
    e = Math.max(0, (e - 0.1) / 0.9);                       // bỏ tiếng ồn nền
    if (e > 0.08) sc += (cen[i] - sc) * 0.35;               // chỉ cập nhật màu âm khi có tiếng
    const target = Math.min(1, Math.pow(e, 0.85) * lerpKnots(sc, K_OPEN) * 1.05);
    so += (target - so) * (target > so ? 0.7 : 0.3);        // mở nhanh, khép chậm hơn
    sw += (lerpKnots(sc, K_WID) - sw) * 0.3;
    st += (lerpKnots(sc, K_TEETH) - st) * 0.3;
    open[i] = so; wid[i] = sw; teeth[i] = st;
  }
  return { n, open, wid, teeth };
}

const _m = { open: 0, wid: 1, teeth: 0.2 };
function faceParams(t) {
  if (!ENV) { _m.open = 0; _m.wid = 1; _m.teeth = 0.2; return _m; }
  // miệng chuyển động trước tiếng một chút (khoảng 45 ms) nên nhìn tự nhiên hơn
  const x = Math.max(0, (t + 0.045) * 60);
  const i = Math.floor(x), f = x - i;
  const i0 = Math.min(ENV.n - 1, i), i1 = Math.min(ENV.n - 1, i + 1);
  _m.open = ENV.open[i0] * (1 - f) + ENV.open[i1] * f;
  _m.wid = ENV.wid[i0] * (1 - f) + ENV.wid[i1] * f;
  _m.teeth = ENV.teeth[i0] * (1 - f) + ENV.teeth[i1] * f;
  return _m;
}

let _patch = null;
function patchCanvas(w, h) {
  if (!_patch) _patch = document.createElement('canvas');
  if (_patch.width !== w || _patch.height !== h) { _patch.width = w; _patch.height = h; }
  return _patch;
}

// Vẽ khuôn mặt trong hệ tọa độ pixel của ảnh gốc; m = {open, wid, teeth}
function drawFace(c, dx, dy, s, m, t) {
  const P = PORTRAIT, iw = P.bmp.width, ih = P.bmp.height, mw = P.mw;
  c.save();
  c.translate(dx, dy);
  c.scale(s, s);

  // đầu cử động quanh cổ: trôi chậm, thở nhẹ, hơi gật khi nói to
  const px = iw / 2, py = ih * 0.98;
  const rot = Math.sin(t * 0.9) * 0.0045 + Math.sin(t * 0.37 + 1.3) * 0.004 + Math.sin(t * 2.3) * 0.0012;
  const breathe = 1 + Math.sin(t * 1.15) * 0.0035;
  c.translate(px, py);
  c.rotate(rot);
  c.scale(breathe, breathe);
  c.translate(0, (m.open - 0.25) * mw * 0.05);
  c.translate(-px, -py);

  c.drawImage(P.bmp, 0, 0);

  if (m.open > 0.035) {
    const h = m.open * mw * 0.6;            // độ mở theo chiều dọc
    const rx = mw * m.wid;                  // nửa bề rộng khoang miệng
    const cy = P.my + h / 2;
    const ry = h / 2 + mw * 0.035;

    // khoang miệng, viền mờ hòa vào môi
    c.save();
    c.translate(P.mx, cy); c.scale(rx, ry);
    const g = c.createRadialGradient(0, 0, 0, 0, 0, 1);
    g.addColorStop(0, '#4a141c'); g.addColorStop(0.7, '#2a0b10'); g.addColorStop(1, 'rgba(30,8,12,0)');
    c.fillStyle = g;
    c.beginPath(); c.arc(0, 0, 1, 0, Math.PI * 2); c.fill();
    c.restore();

    // lưỡi và răng trên, cắt trong khoang miệng
    c.save();
    c.beginPath(); c.ellipse(P.mx, cy, rx * 0.9, ry * 0.95, 0, 0, Math.PI * 2); c.clip();
    if (m.open > 0.4) {
      c.fillStyle = 'rgba(168,72,84,.85)';
      c.beginPath(); c.ellipse(P.mx, P.my + h * 0.82, rx * 0.5, h * 0.2, 0, 0, Math.PI * 2); c.fill();
    }
    const th = h * (0.14 + 0.3 * m.teeth);
    const tg = c.createLinearGradient(0, P.my, 0, P.my + th);
    tg.addColorStop(0, '#d8d1ca'); tg.addColorStop(1, '#f4efe9');
    c.fillStyle = tg;
    c.fillRect(P.mx - rx, P.my - 2, rx * 2, th + 2);
    c.restore();

    // viền môi trên
    c.strokeStyle = 'rgba(95,28,38,.5)';
    c.lineWidth = Math.max(1, mw * 0.04);
    c.beginPath(); c.ellipse(P.mx, cy, rx * 0.98, ry, 0, Math.PI * 1.08, Math.PI * 1.92); c.stroke();

    // hàm dưới: cắt phần cằm, làm mờ mép rồi hạ xuống
    const sw = Math.max(2, Math.round(Math.min(iw, mw * 2.8)));
    const sh = Math.max(2, Math.round(Math.min(mw * 1.6, ih - P.my - 1)));
    if (sh > 3) {
      const sx = Math.max(0, Math.min(iw - sw, Math.round(P.mx - sw / 2)));
      const oc = patchCanvas(sw, sh), ox = oc.getContext('2d');
      ox.globalCompositeOperation = 'source-over';
      ox.clearRect(0, 0, sw, sh);
      ox.drawImage(P.bmp, sx, Math.round(P.my), sw, sh, 0, 0, sw, sh);
      ox.globalCompositeOperation = 'destination-in';
      ox.save();
      ox.translate(sw / 2, sh * 0.46); ox.scale(sw / 2, sh * 0.56);
      const mg = ox.createRadialGradient(0, 0, 0, 0, 0, 1);
      mg.addColorStop(0, 'rgba(0,0,0,1)'); mg.addColorStop(0.7, 'rgba(0,0,0,1)'); mg.addColorStop(1, 'rgba(0,0,0,0)');
      ox.fillStyle = mg; ox.fillRect(-1, -1, 2, 2);
      ox.restore();
      ox.globalCompositeOperation = 'source-over';
      c.drawImage(oc, sx, Math.round(P.my) + h);
    }
  }
  c.restore();
}

function drawPortraitFull(c, t) {
  const P = PORTRAIT, iw = P.bmp.width, ih = P.bmp.height;
  if (P.bg) c.drawImage(P.bg, 0, 0);
  const s = Math.min(W / iw, H / ih);
  drawFace(c, (W - iw * s) / 2, (H - ih * s) / 2, s, faceParams(t), t);
}

function drawPortraitPip(c, t) {
  const P = PORTRAIT, iw = P.bmp.width, ih = P.bmp.height;
  const d = Math.round(Math.min(W, H) * 0.36);
  const x = W - d - 28, y = H > W ? 60 : 28;
  c.save();
  c.beginPath(); c.arc(x + d / 2, y + d / 2, d / 2, 0, Math.PI * 2); c.clip();
  c.fillStyle = '#0d1116'; c.fillRect(x, y, d, d);
  const s = Math.max(d / iw, d / ih);
  drawFace(c, x + (d - iw * s) / 2, y + (d - ih * s) * 0.15, s, faceParams(t), t);
  c.restore();
  c.lineWidth = 5; c.strokeStyle = '#ffffff';
  c.beginPath(); c.arc(x + d / 2, y + d / 2, d / 2, 0, Math.PI * 2); c.stroke();
}

/* --- Xem thử ngay trên trang --- */
let previewRunning = false;
const PV_SEQ = [
  { open: 0.0, wid: 1.0, teeth: 0.2 },   // ngậm
  { open: 0.9, wid: 0.94, teeth: 0.2 },  // a
  { open: 0.5, wid: 0.74, teeth: 0.1 },  // u
  { open: 0.55, wid: 1.0, teeth: 0.8 },  // e
  { open: 0.3, wid: 1.0, teeth: 1.0 },   // i, s
  { open: 0.7, wid: 0.76, teeth: 0.1 },  // o
];
const pv = { open: 0, wid: 1, teeth: 0.2 };
function previewLoop(ms) {
  if (!PORTRAIT || BUSY) { previewRunning = false; return; }
  const cv = $('#pcv'), c = cv.getContext('2d');
  const s = cv.width / PORTRAIT.bmp.width;
  c.fillStyle = '#0d1116'; c.fillRect(0, 0, cv.width, cv.height);
  const tg = PV_SEQ[Math.floor(ms / 300) % PV_SEQ.length];
  for (const k of ['open', 'wid', 'teeth']) pv[k] += (tg[k] - pv[k]) * 0.25;
  drawFace(c, 0, 0, s, pv, ms / 1000);
  c.strokeStyle = 'rgba(76,201,176,.8)'; c.lineWidth = 1.5;
  c.beginPath(); c.arc(PORTRAIT.mx * s, PORTRAIT.my * s, Math.max(4, PORTRAIT.mw * s), 0, Math.PI * 2); c.stroke();
  requestAnimationFrame(previewLoop);
}
function startPreview() {
  if (!previewRunning && PORTRAIT) { previewRunning = true; requestAnimationFrame(previewLoop); }
}

$('#pfile').addEventListener('change', async e => {
  const f = e.target.files[0];
  if (!f) return;
  try {
    let bmp = await createImageBitmap(f);
    const m = Math.max(bmp.width, bmp.height);
    if (m > 1600) {   // thu nhỏ ảnh chụp từ điện thoại cho nhẹ
      const k = 1600 / m;
      bmp = await createImageBitmap(bmp, { resizeWidth: Math.round(bmp.width * k), resizeHeight: Math.round(bmp.height * k), resizeQuality: 'high' });
    }
    PORTRAIT = { bmp, mx: bmp.width * 0.5, my: bmp.height * 0.66, mw: bmp.width * 0.14 / 2, bg: null };
    const cv = $('#pcv');
    cv.width = 360;
    cv.height = Math.round(360 * bmp.height / bmp.width);
    $('#pmw').value = 14;
    $('#pmwval').textContent = '14%';
    $('#pbox').style.display = 'block';
    startPreview();
  } catch (err) {
    alert('Không đọc được ảnh: ' + err.message);
  }
});

$('#pcv').addEventListener('click', e => {
  if (!PORTRAIT) return;
  const r = e.currentTarget.getBoundingClientRect();
  const k = PORTRAIT.bmp.width / r.width;
  PORTRAIT.mx = (e.clientX - r.left) * k;
  PORTRAIT.my = (e.clientY - r.top) * k;
});

$('#pmw').addEventListener('input', e => {
  if (!PORTRAIT) return;
  const v = parseFloat(e.target.value) || 14;
  PORTRAIT.mw = PORTRAIT.bmp.width * v / 100 / 2;
  $('#pmwval').textContent = v + '%';
});

$('#pclear').addEventListener('click', () => {
  PORTRAIT = null;
  $('#pfile').value = '';
  $('#pbox').style.display = 'none';
});

/* ---------- Phụ đề chạy chữ ---------- */
const PAL = ['#ffd84d', '#ff6b6b', '#4cc9b0', '#6bb8ff', '#c792ff', '#ff9f43', '#7dff7d', '#ff7ad9'];

// Từ đã đọc (hoặc cả câu, ở kiểu "Theo câu") được tô màu; từ chưa đọc để trắng
function wordColor(item, wd, p, lay) {
  const spoken = SUB === 'word' && p >= lay.fracs[wd.idx];
  const lit = SUB === 'line' ? COLORMODE !== 'one' : spoken;
  if (!lit) return '#ffffff';
  if (COLORMODE === 'chunk') return PAL[item.i % PAL.length];
  if (COLORMODE === 'word') return PAL[(item.i * 3 + wd.idx) % PAL.length];
  return PAL[0];
}
function layoutSub(c, item, fs, maxW) {
  const key = W + 'x' + fs;
  if (item.lay && item.lay.key === key) return item.lay;
  c.font = `700 ${fs}px "Segoe UI", sans-serif`;
  const space = c.measureText(' ').width;
  const words = item.text.split(/\s+/).filter(Boolean);
  const totalChars = words.reduce((n, w) => n + w.length + 1, 0) || 1;
  const lines = []; const fracs = [];
  let cur = [], w = 0, idx = 0, chars = 0;
  for (const word of words) {
    const ww = c.measureText(word).width;
    if (cur.length && w + space + ww > maxW) { lines.push({ words: cur, width: w }); cur = []; w = 0; }
    w += (cur.length ? space : 0) + ww;
    cur.push({ word, w: ww, idx: idx++ });
    fracs.push(chars / totalChars);
    chars += word.length + 1;
  }
  if (cur.length) lines.push({ words: cur, width: w });
  item.lay = { key, lines, fracs, space };
  return item.lay;
}

function drawSubtitle(c, t) {
  if (!timeline.length) return;
  const item = timeline.find(x => t >= x.start && t < x.end + 0.15);
  if (!item) return;

  const portrait = H > W;
  const fs = Math.round((portrait ? 40 : 34) * SUBSCALE);
  const lh = Math.round(fs * 1.35);
  const maxW = W - (portrait ? 90 : 200);
  const lay = layoutSub(c, item, fs, maxW);

  c.font = `700 ${fs}px "Segoe UI", sans-serif`;
  c.textBaseline = 'top';
  c.textAlign = 'left';

  const bh = lay.lines.length * lh + 28;
  const bw = Math.max(...lay.lines.map(l => l.width)) + 56;
  const bottom = H - (portrait ? 190 : 46);
  const top = bottom - bh;

  c.fillStyle = 'rgba(0,0,0,.68)';
  c.beginPath();
  if (c.roundRect) c.roundRect((W - bw) / 2, top, bw, bh, 16); else c.rect((W - bw) / 2, top, bw, bh);
  c.fill();

  const p = Math.min(1, (t - item.start) / Math.max(0.1, item.end - item.start));
  lay.lines.forEach((line, li) => {
    let x = (W - line.width) / 2;
    const y = top + 14 + li * lh;
    for (const wd of line.words) {
      c.fillStyle = wordColor(item, wd, p, lay);
      c.fillText(wd.word, x, y);
      x += wd.w + lay.space;
    }
  });
}

/* ---------- Quay video ---------- */
function pickMime() {
  const list = [
    'video/mp4;codecs=avc1.42E01E,mp4a.40.2', 'video/mp4',
    'video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8,opus', 'video/webm'
  ];
  return list.find(m => window.MediaRecorder && MediaRecorder.isTypeSupported(m)) || '';
}

async function record(ctx, audioBuf, images, title, speed) {
  const canvas = $('#cv'), c = canvas.getContext('2d');
  canvas.width = W; canvas.height = H;
  canvas.classList.toggle('portrait', H > W);
  canvas.style.display = 'block';

  const mime = pickMime();
  if (!mime) throw new Error('Trình duyệt không hỗ trợ quay video. Hãy dùng Chrome hoặc Edge mới nhất.');

  const slides = images.map(bmp => ({ bmp, bg: makeBg(bmp) }));

  // Âm thanh phát bằng thẻ <audio> để đổi tốc độ mà vẫn giữ cao độ giọng
  const audio = new Audio();
  audio.preload = 'auto';
  audio.preservesPitch = audio.mozPreservesPitch = audio.webkitPreservesPitch = true;
  audio.src = URL.createObjectURL(toWav(audioBuf));
  await new Promise((res, rej) => {
    audio.onloadedmetadata = res;
    audio.onerror = () => rej(new Error('Không nạp được âm thanh.'));
  });
  // Mỗi đoạn đã đổi cao độ nên độ dài bị đổi theo; chia lại tốc độ phát để nhịp đọc vẫn tự nhiên
  const rateFor = f => Math.min(4, Math.max(0.3, speed / f));
  const r0 = rateFor((timeline[0] && timeline[0].f) || 1);
  audio.defaultPlaybackRate = r0;
  audio.playbackRate = r0;

  const dest = ctx.createMediaStreamDestination();
  ctx.createMediaElementSource(audio).connect(dest);

  const stream = new MediaStream([
    ...canvas.captureStream(FPS).getVideoTracks(),
    ...dest.stream.getAudioTracks()
  ]);
  const rec = new MediaRecorder(stream, { mimeType: mime, videoBitsPerSecond: 3000000, audioBitsPerSecond: 128000 });
  const parts = [];
  const dur = audioBuf.duration;
  const per = slides.length ? Math.max(3, dur / slides.length) : dur;

  return new Promise((resolve, reject) => {
    let timer;
    rec.ondataavailable = e => e.data.size && parts.push(e.data);
    rec.onerror = e => { clearInterval(timer); reject(e.error || new Error('Lỗi quay video')); };
    rec.onstop = () => {
      clearInterval(timer);
      resolve({ blob: new Blob(parts, { type: mime.split(';')[0] }), mime });
    };

    drawFrame(c, 0, slides, per, title);
    rec.start(1000);
    audio.playbackRate = r0;
    audio.play().catch(reject);

    timer = setInterval(() => {
      const t = audio.currentTime;
      const it = timeline.find(x => t >= x.start && t < x.end + 0.12);
      if (it) {
        const r = rateFor(it.f);
        if (Math.abs(audio.playbackRate - r) > 0.001) audio.playbackRate = r;
      }
      drawFrame(c, t, slides, per, title);
      const left = Math.max(0, Math.ceil((dur - t) / audio.playbackRate));
      setP(65 + Math.round(33 * Math.min(t / dur, 1)), `Đang quay video… còn khoảng ${left} giây`);
    }, 1000 / FPS);

    audio.onended = () => setTimeout(() => rec.stop(), 400);
  });
}

/* ---------- Lưu file ---------- */
async function saveVideo(blob, name) {
  if (dirHandle) {
    try {
      const fh = await dirHandle.getFileHandle(name, { create: true });
      const w = await fh.createWritable();
      await w.write(blob);
      await w.close();
      return 'Đã lưu vào thư mục "' + dirHandle.name + '": ' + name;
    } catch (e) {
      return 'Không ghi được vào thư mục đã chọn (' + e.message + '). Hãy bấm "Tải video về máy".';
    }
  }
  return 'Chưa chọn thư mục nên chưa lưu tự động. Hãy bấm "Tải video về máy".';
}

/* ---------- Luồng chính ---------- */
$('#f').addEventListener('submit', async e => {
  e.preventDefault();
  const ratio = document.querySelector('input[name=ratio]:checked').value;
  const speed = Math.min(2, Math.max(0.5, parseFloat(speedEl.value) || 1));
  if (ratio === '9:16') { W = 720; H = 1280; } else { W = 1280; H = 720; }
  SUB = document.querySelector('input[name=sub]:checked').value;
  SUBSCALE = (parseInt(subsizeEl.value, 10) || 100) / 100;
  COLORMODE = document.querySelector('input[name=color]:checked').value;
  VOICE = $('#voice').value;
  ENGINE = $('#engine').value;
  LAYOUT = document.querySelector('input[name=layout]:checked').value;
  VN1 = $('#v1').value;
  VN2 = $('#v2').value;
  P1 = $('#p1').value;
  P2 = $('#p2').value;
  if (ENGINE === 'vieneu' && !VN1) {
    setP(0, 'Lỗi: chưa chọn giọng VieNeu (danh sách giọng chưa tải xong).', true);
    $('#status').style.display = 'block';
    return;
  }
  if (ENGINE === 'piper' && !P1) {
    setP(0, 'Lỗi: chưa chọn giọng Piper (kiểm tra thư mục piper/voices.json).', true);
    $('#status').style.display = 'block';
    return;
  }
  timeline = [];

  $('#go').disabled = true;
  BUSY = true;
  $('#status').style.display = 'block';
  $('#result').style.display = 'none';
  $('#cv').style.display = 'none';

  const ctx = new (window.AudioContext || window.webkitAudioContext)();
  try {
    await ctx.resume();

    setP(3, 'Đang tải bài viết…');
    const url = $('#url').value.trim();
    const r = await fetch('?action=article&url=' + encodeURIComponent(url));
    const art = await r.json();
    if (!art.ok) throw new Error(art.error);

    setP(5, 'Đang tải ảnh…');
    const images = (PORTRAIT && LAYOUT === 'full') ? [] : await loadImages(art.images);

    const chunks = splitChunks(art.title + '.\n' + art.text, ENGINE === 'vieneu' ? 170 : (ENGINE === 'piper' ? 220 : 180));
    setP(10, 'Đang tạo giọng đọc…');
    const audioBuf = await buildAudio(ctx, chunks);
    if (PORTRAIT) {
      setP(62, 'Đang phân tích giọng đọc để nhép miệng…');
      ENV = computeVisemes(audioBuf);
      PORTRAIT.bg = makeBg(PORTRAIT.bmp);
    }

    const { blob, mime } = await record(ctx, audioBuf, images, art.title, speed);
    const ext = mime.startsWith('video/mp4') ? 'mp4' : 'webm';
    const name = `${slugify(art.title)}_${ratio.replace(':', 'x')}_${speed.toFixed(2)}x_${Date.now()}.${ext}`;

    setP(99, 'Đang lưu video…');
    const savedMsg = await saveVideo(blob, name);

    const objUrl = URL.createObjectURL(blob);
    $('#rtitle').textContent = art.title;
    $('#player').classList.toggle('portrait', H > W);
    $('#player').src = objUrl;
    $('#dl').href = objUrl;
    $('#dl').download = name;
    $('#saved').textContent = savedMsg + (ext === 'webm' ? ' (Trình duyệt này xuất định dạng WebM thay vì MP4.)' : '');
    $('#result').style.display = 'block';
    $('#cv').style.display = 'none';
    setP(100, 'Hoàn tất.');
  } catch (err) {
    setP(0, 'Lỗi: ' + err.message, true);
  } finally {
    ctx.close();
    $('#go').disabled = false;
    BUSY = false;
    startPreview();
  }
});
</script>
</body>
</html>
