<?php
/**
 * NumisTR - Görsel Servisi
 *
 *  wm=0 : thumb (küçük, filigransız)
 *  wm=1 : popup (büyük, watermark'lı; merkezde diagonal ve büyük)
 *
 * - Lokal yoksa whitelist edilen uzak kaynaktan indirir (cURL).
 * - CA bundle otomatik: php.ini → /_secure/certs/cacert.pem
 * - British Museum "full_*" 404 fallback zinciri: large_ → small_ (tüm aileler).
 * - SSL chain hatasında (CA problemi) tek sefer insecure retry (WHITELIST alanlar).
 * - Debug: &debug=1  |  Test amaçlı TLS kapatma: &allow_insecure=1
 */

defined('_JEXEC') or die;

// --- SAFE GUARD: emit fonksiyonu yoksa tanımla (wm=0/1 çıktısı için) ---
if (!function_exists('numistr_emit_image')) {
    function numistr_emit_image(string $filePath): void {
        header('Content-Type: image/jpeg');
        header('Cache-Control: public, max-age=31536000, immutable');
        readfile($filePath);
        exit;
    }
}



use Joomla\CMS\Factory;
use Joomla\CMS\Component\ComponentHelper;
// Admin panelden watermark yazısı (güvenli okuma)
$wmText = 'NumisTR';
try {
    $compParams = \Joomla\CMS\Component\ComponentHelper::getParams('com_numistr');
    if (is_object($compParams) && method_exists($compParams, 'get')) {
        $val = $compParams->get('watermark_text', '');
        if ($val !== null && $val !== '') { $wmText = trim((string)$val); }
    }
} catch (\Throwable $e) { /* ignore */ }
$GLOBALS['__NUMISTR_WM_TEXT'] = $wmText;

/* ================== Helpers (guard'lı, çakışmasız) ================== */

if (!function_exists('numistr_ensure_dir')) {
function numistr_ensure_dir(string $dir): void { if (!is_dir($dir)) @mkdir($dir, 0775, true); }
}
if (!function_exists('numistr_basename')) {
function numistr_basename(string $path): string {
    $b = basename(str_replace('\\','/',$path));
    // UTF-8 karakterlere izin ver (ø, ü, ö, ş, ç, ğ, ı vb.)
    // Sadece tehlikeli karakterleri (path traversal, null byte) filtrele
    // \p{L} = Unicode harfler, \p{N} = Unicode rakamlar
    return preg_replace('~[^\p{L}\p{N}._()\+\- ]+~u','_',$b);
}
}
if (!function_exists('numistr_is_http')) {
function numistr_is_http(string $url): bool {
    $s = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    return $s === 'http' || $s === 'https';
}
}
if (!function_exists('numistr_host')) {
function numistr_host(string $url): string { return strtolower((string)parse_url($url, PHP_URL_HOST)); }
}
if (!function_exists('numistr_is_whitelisted_host')) {
function numistr_is_whitelisted_host(string $url, array $whitelist): bool {
    $h = numistr_host($url);
    return $h !== '' && in_array($h, $whitelist, true);
}
}
if (!function_exists('numistr_pick_cainfo_path')) {
function numistr_pick_cainfo_path(): ?string {
    $ini = ini_get('curl.cainfo');
    if ($ini && @is_file($ini)) return $ini;
    $fallback = JPATH_ROOT . '/_secure/certs/cacert.pem';
    if (@is_file($fallback)) return $fallback;
    return null;
}
}
if (!function_exists('numistr_is_ssl_chain_error')) {
function numistr_is_ssl_chain_error(string $msg): bool {
    $m = strtolower($msg);
    return str_contains($m, 'ssl certificate problem') || str_contains($m, 'unable to get local issuer certificate');
}
}
if (!function_exists('numistr_bm_fallback_urls')) {
/**
 * BM "full_*" 404'lerinde denenecek yedek URL'ler (kaliteden düşüğe).
 * Ölçüm 2026-09-18: DB'deki 5.198 "full_" URL'in tamamı 404; 28 örnekte
 * large_ 26/28, small_ 28/28 çalışıyor. Bu yüzden tek desen değil zincir.
 * Yalnız dosya adının önekine dokunulur (dizin yolundaki "full_" korunur).
 */
function numistr_bm_fallback_urls(string $url): array {
    if (numistr_host($url) !== 'media.britishmuseum.org') return [];
    $pos = strrpos($url, '/');
    if ($pos === false) return [];
    $dir  = substr($url, 0, $pos + 1);
    $base = substr($url, $pos + 1);
    if (strncmp($base, 'full_', 5) !== 0) return [];
    $rest = substr($base, 5);
    return [$dir . 'large_' . $rest, $dir . 'small_' . $rest];
}
}
if (!function_exists('numistr_bm_try_fallbacks')) {
/**
 * Yedek URL'leri sırayla dener; ilk başarılı olanın cache dosya yolunu döndürür.
 * Hiçbiri tutmazsa null → çağıran taraf mevcut 404 davranışını sürdürür.
 */
function numistr_bm_try_fallbacks(string $url, string $cacheDir, int $maxMB, $cainfo, bool $insecure, $dbg): ?string {
    foreach (numistr_bm_fallback_urls($url) as $cand) {
        $key = sha1($cand);
        $tmp = $cacheDir.'/'.$key.'.tmp';
        $fin = $cacheDir.'/'.$key.'.bin';
        if (@is_file($fin)) return $fin;
        try {
            numistr_download_remote_curl($cand,$tmp,$fin,$maxMB,$cainfo,$insecure,$dbg,'https://www.britishmuseum.org/');
            return $fin;
        } catch (\Throwable $e) {
            // bu aday tutmadı; sıradakini dene
        }
    }
    return null;
}
}
if (!function_exists('numistr_download_remote_curl')) {
function numistr_download_remote_curl(
    string $url, string $tmp, string $final, int $maxMB,
    ?string $cainfo, bool $allowInsecure, int $dbg, ?string $referer = null
): string {
    if (!function_exists('curl_init')) throw new RuntimeException('curl_missing');
    $fh = @fopen($tmp, 'wb'); if (!$fh) throw new RuntimeException('tmp_open_fail');

    $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
    if ($referer === null) {
        $sch = parse_url($url, PHP_URL_SCHEME) ?: 'https';
        $hst = parse_url($url, PHP_URL_HOST) ?: '';
        if ($hst) $referer = $sch . '://' . $hst . '/';
    }

    $ch = curl_init($url);
    $opts = [
        CURLOPT_FILE            => $fh,
        CURLOPT_FOLLOWLOCATION  => true,
        CURLOPT_MAXREDIRS       => 5,
        CURLOPT_TIMEOUT         => 25,
        CURLOPT_CONNECTTIMEOUT  => 8,
        CURLOPT_USERAGENT       => $ua,
        CURLOPT_HTTPHEADER      => ['Accept: image/*','Accept-Language: en-US,en;q=0.9,tr;q=0.8'],
        CURLOPT_ENCODING        => '',
        CURLOPT_IPRESOLVE       => CURL_IPRESOLVE_V4,
        CURLOPT_REFERER         => $referer,
        CURLOPT_FAILONERROR     => true,
    ];
    if ($allowInsecure) {
        $opts[CURLOPT_SSL_VERIFYPEER] = false; $opts[CURLOPT_SSL_VERIFYHOST] = 0;
    } else {
        $opts[CURLOPT_SSL_VERIFYPEER] = true;  $opts[CURLOPT_SSL_VERIFYHOST] = 2;
        if ($cainfo && @is_file($cainfo)) $opts[CURLOPT_CAINFO] = $cainfo;
    }
    curl_setopt_array($ch, $opts);

    $ok   = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $ct   = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $err  = (string)curl_error($ch);
    fflush($fh); fclose($fh);

    if (!$ok || $code >= 400) { @unlink($tmp); throw new RuntimeException('http='.$code.' err='.$err); }
    if (stripos($ct, 'image/') !== 0) { @unlink($tmp); throw new RuntimeException('not_image ct='.$ct); }
    $bytes = @filesize($tmp);
    if ($bytes === false || $bytes > $maxMB*1024*1024) { @unlink($tmp); throw new RuntimeException('too_large bytes='.(int)$bytes); }
    if (!@rename($tmp, $final)) { @unlink($tmp); throw new RuntimeException('rename_fail'); }
    return $final;
}
}
if (!function_exists('numistr_fetch_remote_cached')) {
/**
 * Uzak görsel diskte: sikke_cache/original/<sha1(url)>.bin — bir kez indirilir, DEĞİŞTİRİLMEDEN saklanır
 * (ADR-008 §3.1-4: baytlar aynı, EXIF/telif korunur), sonraki istekler diskten. Başarısızsa null; çağıran
 * eski anlık akışa düşer. Deneme sırası eski satır içi bloğun aynısı: güvenli → (SSL zincir hatası ya da
 * allow_insecure) güvensiz → BM ise large_/small_ yedekleri.
 *
 * - Geçici dosya süreç başına tekil: aynı görsele eşzamanlı iki istek (liste + ısıtma) aynı .tmp'ye yazmasın.
 * - BM yedeği bulunursa asıl anahtara da bağlanır: yoksa her istek önce "full_" 404'ünü yeniden indirirdi.
 * - $kind: 'cache' (diskten) | 'fetch' (şimdi indirildi).
 */
function numistr_fetch_remote_cached(string $url, string $cacheDir, int $maxMB, bool $insecureRetry, int $dbg, ?string &$kind = null): ?string {
    $key   = sha1($url);
    $final = $cacheDir.'/'.$key.'.bin';
    if (@is_file($final)) { $kind = 'cache'; return $final; }

    $kind   = 'fetch';
    $tmp    = $cacheDir.'/'.$key.'.'.getmypid().'-'.bin2hex(random_bytes(3)).'.tmp';
    $cainfo = numistr_pick_cainfo_path();
    $ref    = (numistr_host($url) === 'media.britishmuseum.org') ? 'https://www.britishmuseum.org/' : null;
    $bm     = null;

    try {
        return numistr_download_remote_curl($url,$tmp,$final,$maxMB,$cainfo,false,$dbg,$ref);
    } catch (\Throwable $e) {
        $msg  = $e->getMessage();
        $code = (preg_match('~http=(\d+)~',$msg,$m)?(int)$m[1]:0);
    }

    if (numistr_is_ssl_chain_error($msg) || $insecureRetry) {
        try {
            return numistr_download_remote_curl($url,$tmp,$final,$maxMB,$cainfo,true,$dbg,$ref);
        } catch (\Throwable $e2) {
            $msg = $e2->getMessage();
            $bm  = numistr_bm_try_fallbacks($url,$cacheDir,$maxMB,$cainfo,true,$dbg);
        }
    } elseif ($code >= 400) {
        $bm = numistr_bm_try_fallbacks($url,$cacheDir,$maxMB,$cainfo,false,$dbg);
    }

    if ($bm) {
        if (!@link($bm, $final)) @copy($bm, $final);
        return $bm;
    }
    if ($dbg && !headers_sent()) header('X-Debug-Remote-Fail: '.substr(preg_replace('~\s+~',' ',$msg),0,200));
    return null;
}
}
// ---------------------------------------------------------------------------
// ADR-006 Faz 2 — HD (filigransız, kaynak çözünürlüğü) yardımcıları
// İmza algoritması plugin'deki NumisTRImageSign ile BİREBİR aynı; iki uzantı arasında
// require bağı bilinçli olarak kurulmadı. Ortak test vektörü: plugin tests/Images/HdSignatureTest.php
// ---------------------------------------------------------------------------
if (!function_exists('numistr_hd_secret')) {
function numistr_hd_secret($params, ?string &$src = null): string {
    // Tek kaynak: plugin secrets.php ('image_hd_secret'); bileşen ayarı yalnız yedek.
    $f = JPATH_PLUGINS . '/webservices/numistr/config/secrets.php';
    if (@is_file($f)) {
        $arr = @include $f;
        if (is_array($arr) && !empty($arr['image_hd_secret'])) { $src = 'plugin'; return (string)$arr['image_hd_secret']; }
        $src = is_array($arr) ? 'plugin-dosya-var-anahtar-yok' : 'plugin-dosya-okunamadi';
    } else {
        $src = 'plugin-dosya-yok';
    }
    $p = (string)($params->get('hd_sign_secret', '') ?? '');
    if ($p !== '') $src = 'bilesen-param';
    return $p;
}
function numistr_hd_sign(int $imageId, int $userId, int $exp, string $secret): string {
    $raw = hash_hmac('sha256', 'hd|' . $imageId . '|' . $userId . '|' . $exp, $secret, true);
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}
function numistr_hd_verify(int $imageId, int $userId, int $exp, string $sig, string $secret, ?int $now = null): bool {
    if ($secret === '' || $sig === '' || $imageId <= 0 || $userId <= 0) return false;
    if ($exp <= ($now ?? time())) return false;
    return hash_equals(numistr_hd_sign($imageId, $userId, $exp, $secret), $sig);
}
function numistr_hd_authorized(int $imageId, $params): bool {
    $app = \Joomla\CMS\Factory::getApplication();
    // (a) imzalı URL (mobil uygulama; plugin Pro kararını verip imzalar)
    $u   = (int)$app->input->getInt('u', 0);
    $exp = (int)$app->input->getInt('exp', 0);
    $sig = (string)$app->input->getString('sig', '');
    $secret = numistr_hd_secret($params, $secretSrc);
    if ((int)$app->input->getInt('debug', 0) === 1) {
        // Teşhis: sırrın kendisi ASLA yazılmaz; yalnız uzunluk/kaynak ve istek parametrelerinin şekli
        header('X-Debug-HD: secret_len=' . strlen($secret) . ' src=' . ($secretSrc ?? 'none') . ' u=' . $u
            . ' exp_delta=' . ($exp - time()) . ' sig_len=' . strlen($sig) . ' sig_head=' . substr($sig, 0, 6));
    }
    if ($sig !== '' && numistr_hd_verify($imageId, $u, $exp, $sig, $secret)) {
        header('X-NumisTR-HD-Auth: sig');
        return true;
    }
    // (b) web oturumu: Pro grubundaki kullanıcı (numistr_gallery.php lightbox'ı wm=2 üretir)
    try {
        $user = $app->getIdentity();
        if ($user && !$user->guest) {
            $proGroupId = (int)$params->get('pro_group_id', 10);
            if ($proGroupId > 0 && in_array($proGroupId, $user->getAuthorisedGroups(), true)) {
                header('X-NumisTR-HD-Auth: session');
                return true;
            }
        }
    } catch (\Throwable $e) { /* oturum yoksa reddet */ }
    return false;
}
/** Kaynak çözünürlüğünde (büyütme yok, yalnız $maxEdge tavanı), filigransız, EXIF'siz JPEG. */
function numistr_make_hd(string $src, string $out, int $maxEdge = 2400): string {
    numistr_ensure_dir(dirname($out));
    if (extension_loaded('imagick')) {
        $im = new \Imagick($src);
        $im->setImageOrientation(\Imagick::ORIENTATION_TOPLEFT);
        if (max($im->getImageWidth(), $im->getImageHeight()) > $maxEdge) {
            $im->thumbnailImage($maxEdge, $maxEdge, true, false);
        }
        $im->setImageFormat('jpeg');
        $im->setImageCompression(\Imagick::COMPRESSION_JPEG);
        $im->setImageCompressionQuality(90);
        $im->stripImage();
        if (!$im->writeImage($out)) { $im->destroy(); throw new \RuntimeException('hd_write'); }
        $im->destroy();
        return $out;
    }
    $info = @getimagesize($src); if (!$info) throw new \RuntimeException('bad_image');
    [$w, $h, $type] = $info;
    $ratio = (max($w, $h) > $maxEdge) ? $maxEdge / max($w, $h) : 1.0;
    $nw = max(1, (int)round($w * $ratio)); $nh = max(1, (int)round($h * $ratio));
    switch ($type) {
        case IMAGETYPE_JPEG: $in = imagecreatefromjpeg($src); break;
        case IMAGETYPE_PNG:  $in = imagecreatefrompng($src);  break;
        case IMAGETYPE_WEBP: $in = function_exists('imagecreatefromwebp') ? imagecreatefromwebp($src) : null; break;
        default: $in = null;
    }
    if (!$in) throw new \RuntimeException('unsupported_image_type');
    $outIm = imagecreatetruecolor($nw, $nh);
    imagecopyresampled($outIm, $in, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imagejpeg($outIm, $out, 90);
    return $out;
}
}

if (!function_exists('numistr_make_thumb')) {
function numistr_make_thumb(string $src, string $out, int $maxEdge = 480): string {
    numistr_ensure_dir(dirname($out));
    if (extension_loaded('imagick')) {
        $im = new \Imagick($src);
        $im->setImageOrientation(\Imagick::ORIENTATION_TOPLEFT);
        $im->thumbnailImage($maxEdge, $maxEdge, true, true);
        $im->setImageFormat('jpeg');
        $im->setImageCompression(\Imagick::COMPRESSION_JPEG);
        $im->setImageCompressionQuality(82);
        $im->stripImage();
        if (!$im->writeImage($out)) { $im->destroy(); throw new RuntimeException('thumb_write'); }
        $im->destroy();
        return $out;
    }

    $info = @getimagesize($src); if(!$info) throw new RuntimeException('bad_image');
    [$w,$h,$type] = $info;
    $ratio = ($w >= $h) ? $maxEdge/$w : $maxEdge/$h;
    $nw = max(1,(int)round($w*$ratio)); $nh = max(1,(int)round($h*$ratio));
    switch ($type) {
        case IMAGETYPE_JPEG: $in=imagecreatefromjpeg($src); break;
        case IMAGETYPE_PNG:  $in=imagecreatefrompng($src);  break;
        case IMAGETYPE_WEBP: $in=function_exists('imagecreatefromwebp')?imagecreatefromwebp($src):null; break;
        default: $in=null;
    }
    if(!$in) throw new RuntimeException('unsupported_image_type');
    $outIm=imagecreatetruecolor($nw,$nh);
    imagecopyresampled($outIm,$in,0,0,0,0,$nw,$nh,$w,$h);
    imagejpeg($outIm,$out,82);
    return $out;
}
}
if (!function_exists('numistr_stream_remote_by_image_id')) {
function numistr_stream_remote_by_image_id(int $imageId): bool
{
    try {
        $db = \Joomla\CMS\Factory::getDbo();

        // İlk önce coin_id ve remote_url'yi al
        $q  = $db->getQuery(true)
            ->select([$db->quoteName('coin_id'), $db->quoteName('remote_url')])
            ->from($db->quoteName('coins_images'))
            ->where($db->quoteName('image_id') . ' = ' . (int)$imageId)
            ->setLimit(1);
        $db->setQuery($q);
        $row = $db->loadObject();

        if (!$row) return false;

        // DİREKT coins_images.remote_url kullan (image_id bazlı)
        $remote = trim((string)($row->remote_url ?? ''));

        // NOT: sikke-gorsel-url custom field'i SADECE intro image içindir
        // Her görselin kendi remote_url'i coins_images tablosunda vardır
    } catch (\Throwable $e) {
        return false;
    }

    $remote = trim($remote ?? '');
    if ($remote === '' || !preg_match('~^https?://~i', $remote)) return false;

    // cURL tercih; yoksa stream fallback
    $data = null; $type = 'image/jpeg'; $len = 0; $ok = false;

    if (function_exists('curl_init')) {
        $ch = curl_init($remote);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT      => 'NumisTR-ImageProxy/1.1',
        ]);
        $data = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ct   = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $len  = (int)curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
        if ($ct !== '' && stripos($ct, 'image/') === 0) $type = $ct;
        $ok = ($code >= 200 && $code < 400 && $data !== false && $data !== '');
    } else {
        $ctx  = stream_context_create(['http'=>['method'=>'GET','timeout'=>15,'ignore_errors'=>true]]);
        $data = @file_get_contents($remote, false, $ctx);
        $ok   = ($data !== false && $data !== '');
        $len  = strlen((string)$data);
    }

    if (!$ok) return false;

    if (!headers_sent()) {
        header('Content-Type: ' . $type);
        if ($len > 0) header('Content-Length: ' . (string)$len);
        header('Cache-Control: public, max-age=86400');
        header('X-NumisTR-Remote: 1');
    }
    echo $data;
    \Joomla\CMS\Factory::getApplication()->close();
    return true;
}
}

if (!function_exists('numistr_make_watermarked')) {
function numistr_make_watermarked(string $src, string $out, int $maxEdge = 1600, ?string $wmPng = null): string {
    numistr_ensure_dir(dirname($out));

    // Tercihler
    $ANGLE_DEG        = -33;   // diyagonal açı
    $OPACITY          = 0.24;  // 0..1
    $TOPRIGHT_SCALE   = 0.70;  // ≈ %30 küçült
    $PAD_K_INNER      = 0.28;  // metin label iç tamponu = fontSize * k
    $PAD_K_PLACED     = 0.03;  // köşeden dış tampon = min(W,H) * k
    // Sağ-üstten içeri ofset (döndürülmüş kutunun)
    $INSET_X_FR       = 0.55;  // daha sola almak için artırdım (0.50 → 0.75)
    $INSET_Y_FR       = 0.28;  // biraz daha aşağı

    // Debug header (aktif tanım çalışıyor mu görmek için)
    $__DBG = isset($_GET['wmdebug']) ? (int)$_GET['wmdebug'] : 0;
    if ($__DBG) {
        header('X-Numis-WM-Func: active');
        header('X-Numis-WM-Params: INSET_X_FR='.$INSET_X_FR.'; INSET_Y_FR='.$INSET_Y_FR.'; SCALE='.$TOPRIGHT_SCALE);
    }
    $text = isset($GLOBALS['__NUMISTR_WM_TEXT']) ? (string)$GLOBALS['__NUMISTR_WM_TEXT'] : 'NumisTR';
    // TTF font arama (ilk bulunan kullanılır)
    $fontCandidates = [
        JPATH_ROOT . '/media/fonts/DejaVuSans.ttf',
        '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
        '/usr/share/fonts/TTF/DejaVuSans.ttf',
        '/usr/share/fonts/dejavu/DejaVuSans.ttf',
    ];
    $FONT_PATH = null;
    foreach ($fontCandidates as $fc) { if (@is_file($fc)) { $FONT_PATH = $fc; break; } }

    if (extension_loaded('imagick')) {
        $im = new \Imagick($src);
        $im->setImageOrientation(\Imagick::ORIENTATION_TOPLEFT);
        // 1.5.7: kaynak tavandan küçükse büyütülmez (ADR-006: kaynak çözünürlüğünde, büyütme yok).
        if (max($im->getImageWidth(), $im->getImageHeight()) > $maxEdge) {
            $im->thumbnailImage($maxEdge, $maxEdge, true, true);
        }

        $W = $im->getImageWidth();
        $H = $im->getImageHeight();
        $placePad = (int)round(min($W, $H) * $PAD_K_PLACED);
        if ($placePad < 6) $placePad = 6;

        if ($wmPng && is_file($wmPng)) {
            // --- PNG WATERMARK (sağ-üst + içe ofset) ---
            $wm = new \Imagick($wmPng);
            $wm->setImageAlphaChannel(\Imagick::ALPHACHANNEL_ACTIVATE);
            $wm->setImageBackgroundColor(new \ImagickPixel('transparent'));

            // görsel genişliğinin ~%70'i hedef (küçültme)
            $targetW = (int)floor($W * $TOPRIGHT_SCALE);
            if ($targetW < 300) $targetW = 300;
            $wm->thumbnailImage($targetW, 0, true);

            if (method_exists($wm, 'setImageOpacity')) { $wm->setImageOpacity($OPACITY); }
            $wm->rotateImage(new \ImagickPixel('transparent'), $ANGLE_DEG);

            $wmW = $wm->getImageWidth();
            $wmH = $wm->getImageHeight();

            $x = max(0, $W - $placePad - $wmW - (int)round($wmW * $INSET_X_FR));
            $y = max(0, $placePad + (int)round($wmH * $INSET_Y_FR));

            if ($__DBG) header('X-Numis-WM-XY: x='.$x.', y='.$y.', W='.$W.', H='.$H.', mode=png');
            $im->compositeImage($wm, \Imagick::COMPOSITE_OVER, $x, $y);
            $wm->destroy();
        } else {
            // --- METİN WATERMARK (label + sağ-üst, içe ofset) ---
            $diag     = sqrt($W*$W + $H*$H);
            $baseSize = max(36, (int)round($diag * 0.13));
            $baseSize = (int)floor($baseSize * $TOPRIGHT_SCALE); // %30 küçült
            if ($baseSize < 24) $baseSize = 24;

            $draw = new \ImagickDraw();
            if ($FONT_PATH) { $draw->setFont($FONT_PATH); }
            $draw->setTextAntialias(true);
            $draw->setFillColor(new \ImagickPixel('white'));
            if (method_exists($draw, 'setFillOpacity'))   { $draw->setFillOpacity($OPACITY); }
            $draw->setStrokeColor(new \ImagickPixel('black'));
            if (method_exists($draw, 'setStrokeOpacity')) { $draw->setStrokeOpacity($OPACITY); }
            $draw->setStrokeWidth(3);
            $draw->setGravity(\Imagick::GRAVITY_CENTER);
            $draw->setFontSize($baseSize);

            $metrics = @$im->queryFontMetrics($draw, $text);
            $tw = isset($metrics['textWidth'])  ? (float)$metrics['textWidth']  : (float)($baseSize * 6.2);
            $th = isset($metrics['textHeight']) ? (float)$metrics['textHeight'] : (float)($baseSize * 1.25);
            $innerPad = (int)round($baseSize * $PAD_K_INNER);
            if ($innerPad < 4) $innerPad = 4;

            $labelW = (int)ceil($tw + 2*$innerPad);
            $labelH = (int)ceil($th + 2*$innerPad);
            if ($labelW < 10) $labelW = 10;
            if ($labelH < 10) $labelH = 10;

            $label = new \Imagick();
            $label->newImage($labelW, $labelH, new \ImagickPixel('transparent'));
            $label->setImageAlphaChannel(\Imagick::ALPHACHANNEL_ACTIVATE);

            // Metni label merkezine yaz, sonra döndür
            $label->annotateImage($draw, 0, 0, 0, $text);
            $label->rotateImage(new \ImagickPixel('transparent'), $ANGLE_DEG);

            $wmW = $label->getImageWidth();
            $wmH = $label->getImageHeight();
            
            // EK AYARLAMA DEĞERLERİ
            $offsetX = 60; // Sağ tarafa kaç piksel kaydırmak istediğiniz (örneğin 30 piksel)
            $offsetY = 30; // Aşağıya kaç piksel kaydırmak istediğiniz (örneğin 30 piksel)
            
            $x = $placePad + $offsetX; // Sol kenardan boşluk + ek sağa kaydırma
            $y = $placePad + $offsetY; // Üst kenardan boşluk + ek aşağıya kaydırma

            if ($__DBG) header('X-Numis-WM-XY: x='.$x.', y='.$y.', W='.$W.', H='.$H.', mode=text');
            $im->compositeImage($label, \Imagick::COMPOSITE_OVER, $x, $y);
            $label->destroy();
        }

        // JPEG çıkış
        $im->setImageFormat('jpeg');
        $im->setImageCompression(\Imagick::COMPRESSION_JPEG);
        $im->setImageCompressionQuality(83);
        $im->stripImage();
        if (!$im->writeImage($out)) { $im->destroy(); throw new \RuntimeException('wm_write'); }
        $im->destroy();
        return $out;
    }

    // --- GD fallback (yaklaşık sağ-üst) ---
    $info = @getimagesize($src); if(!$info) throw new \RuntimeException('bad_image');
    [$w,$h,$type] = $info;
    // 1.5.7: kaynak tavandan küçükse büyütülmez (eskiden 302 px'lik görsel 1.600 px'e büyütülüp bulanık çıkıyordu;
    // ADR-006: kaynak çözünürlüğünde, büyütme yok). Filigranın yeri ve en küçük puntosu da görselle birlikte ölçeklenir.
    $ratio = min(1.0, $maxEdge / max(1, max($w, $h)));
    $olcek = max(1, max($w, $h)) * $ratio / $maxEdge;   // 1 = tavan boyunda görsel (eski davranışla aynı)
    $nw = max(1,(int)round($w*$ratio)); $nh = max(1,(int)round($h*$ratio));
    switch ($type) {
        case IMAGETYPE_JPEG: $in=imagecreatefromjpeg($src); break;
        case IMAGETYPE_PNG:  $in=imagecreatefrompng($src);  break;
        case IMAGETYPE_WEBP: $in=function_exists('imagecreatefromwebp')?imagecreatefromwebp($src):null; break;
        default: $in=null;
    }
    if(!$in) throw new \RuntimeException('unsupported_image_type');
    $outIm=imagecreatetruecolor($nw,$nh);
    imagecopyresampled($outIm,$in,0,0,0,0,$nw,$nh,$w,$h);

   
    $placePad = (int)round(min($nw,$nh) * $PAD_K_PLACED);
    if ($placePad < 6) $placePad = 6;

    if (function_exists('imagettftext') && ($FONT_PATH || @is_file($fontCandidates[0]) )) {
        $ttf = $FONT_PATH ?: $fontCandidates[0];
        $fs  = max((int)round(24 * max($olcek, 0.4)), (int)round(sqrt($nw*$nw+$nh*$nh) * 0.13 * $TOPRIGHT_SCALE));
        $black = imagecolorallocatealpha($outIm, 0, 0, 0, (int)round(127*(1-$OPACITY)));
        $white = imagecolorallocatealpha($outIm,255,255,255,(int)round(127*(1-$OPACITY)));
        // Döndürülmüş metnin kaplayacağı alanı tam olarak hesapla
        $bbox = imagettfbbox($fs, -33, $ttf, $text);

        // EK AYARLAMA DEĞERLERİ
        $offsetX = (int)round(180 * $olcek); // sağa kaydırma (1.600 px'lik görselde 180 px)
        $offsetY = (int)round(120 * $olcek); // aşağı kaydırma (1.600 px'lik görselde 120 px)
        
        $x = $placePad - $bbox[6] + $offsetX; // Sol kenarı hizala + ek sağa kaydırma
        $y = $placePad - $bbox[7] + $offsetY; // Üst kenarı hizala + ek aşağıya kaydırma

        if ($__DBG) header('X-Numis-WM-XY: x='.$x.', y='.$y.', W='.$nw.', H='.$nh.', mode=gd');
        imagettftext($outIm, $fs, -33, $x, $y, $black, $ttf, $text);
        imagettftext($outIm, $fs, -33, $x, $y, $white, $ttf, $text);
    } else {
        $alpha = (int)round(127 * (1 - $OPACITY));
        $col=imagecolorallocatealpha($outIm,255,255,255,$alpha);
        imagestring($outIm,5,$nw-$placePad-70,$placePad,$text,$col);
    }

    imagejpeg($outIm,$out,83);
    return $out;
}
}


if (!function_exists('numistr_emit_image')) {
function numistr_emit_image(string $filePath): void {
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=31536000, immutable');
    readfile($filePath);
    exit;
}
}

/* ================== Main ================== */

$app     = Factory::getApplication();
$db      = Factory::getDbo();
$params  = ComponentHelper::getParams('com_numistr');

$id      = (int)$app->input->getInt('id', 0);
$wm      = (int)$app->input->getInt('wm', 0);        // 0: thumb, 1: popup
$dbg     = (int)$app->input->getInt('debug', 0);
$insecQ  = (int)$app->input->getInt('allow_insecure', 0); // sadece test
$force   = (int)$app->input->getInt('force', 0); // test için cache kırma
$vw   = (int)$app->input->getInt('vw', 0);
$vh   = (int)$app->input->getInt('vh', 0);
$dpr  = (float)$app->input->getFloat('dpr', 0);
// watermark fonksiyonu içinde erişelim diye global'e koyuyoruz
$GLOBALS['__NUMISTR_VW'] = $vw;
$GLOBALS['__NUMISTR_VH'] = $vh;
$GLOBALS['__NUMISTR_DPR']= $dpr;



if ($id <= 0) { http_response_code(400); exit('bad request'); }

// Bölge eşlemesi (Options → JSON)
$regionJson = null;
foreach (['region_map_json','region_map','bolge_map_json','region_mapping_json'] as $k) {
    $v = $params->get($k, null);
    if ($v !== null && $v !== '') { $regionJson = (string)$v; break; }
}
$REGION_MAP = [];
if ($regionJson) {
    $tmp = json_decode($regionJson, true);
    if (is_array($tmp)) {
        $REGION_MAP = $tmp;
    }
}

// DEBUG: Region map yüklendi mi?
if ($dbg && empty($REGION_MAP)) {
    header('X-NumisTR-RegionMap: EMPTY or NOT LOADED');
    header('X-NumisTR-RegionJson: ' . ($regionJson ? 'found' : 'null'));
}

// Whitelist (CSV/JSON)
$whitelistRaw = (string)($params->get('remote_whitelist', '') ?? '');
$WHITELIST = [];
if ($whitelistRaw !== '') {
    $mj = json_decode($whitelistRaw, true);
    $WHITELIST = is_array($mj)
        ? array_values(array_filter(array_map(fn($s)=>strtolower(trim((string)$s)), $mj)))
        : array_values(array_filter(array_map(fn($s)=>strtolower(trim($s)), explode(',', $whitelistRaw))));
}
if (!$WHITELIST) $WHITELIST = ['gallica.bnf.fr','media.britishmuseum.org'];

// Yollar
$PRIVATE_ORIG_BASE = rtrim(JPATH_ROOT,'/').'/../sikke';
$CACHE_BASE        = rtrim(JPATH_ROOT,'/').'/../sikke_cache';
$CACHE_ORIG_DIR    = $CACHE_BASE . '/original';
$CACHE_TH_DIR      = $CACHE_BASE . '/thumbs';
$CACHE_WM_DIR      = $CACHE_BASE . '/large_wm';
$CACHE_HD_DIR      = $CACHE_BASE . '/hd';
$WATERMARK_PNG     = JPATH_ROOT . '/media/watermark.png';

// === ADR-006 Faz 2: wm=2 (filigransız, kaynak çözünürlüğü) YALNIZ yetkiliye ===
// Yetki: (a) plugin'in ürettiği süreli HMAC imzası (u/exp/sig) ya da (b) Pro grubundaki
// oturum açmış web kullanıcısı. İkisi de yoksa 403 — thumb'a sessizce DÜŞÜLMEZ (yanlış
// tasarlanmış kapı 72K görsellik arşivi sızdırır; ret açık olmalı). wm=0/1 eskisi gibi açık.
if ($wm === 2 && !numistr_hd_authorized($id, $params)) {
    http_response_code(403);
    header('Cache-Control: no-store');
    header('X-NumisTR-Tier: hd-denied');
    exit('forbidden');
}
$THUMB_MAX_EDGE    = 480;
$LARGE_MAX_EDGE    = 1600;
$HD_MAX_EDGE       = 2400; // ADR-006 Faz 2: Pro filigransız — büyütme YOK, yalnız tavan
$REMOTE_MAX_MB     = 15;

// Dizinleri hazırla
numistr_ensure_dir($CACHE_BASE);
numistr_ensure_dir($CACHE_ORIG_DIR);
numistr_ensure_dir($CACHE_TH_DIR);
numistr_ensure_dir($CACHE_WM_DIR);

// Kayıt
$q = $db->getQuery(true)
    ->select(['ci.coin_id','ci.filename','ci.remote_url','ci.license_ok','ci.source_unavailable'])
    ->from($db->quoteName('coins_images','ci'))
    ->where('ci.image_id='.(int)$id)->setLimit(1);
$db->setQuery($q);
$row = $db->loadObject();
if (!$row) { http_response_code(404); exit('not found'); }

// Kategori alias → klasör
$q = $db->getQuery(true)
    ->select(['cat.alias AS cat_alias'])
    ->from($db->quoteName('#__content','c'))
    ->join('INNER',$db->quoteName('#__categories','cat').' ON cat.id=c.catid')
    ->where('c.id='.(int)$row->coin_id)->setLimit(1);
$db->setQuery($q);
$cat = $db->loadObject();
$catAlias = $cat ? (string)$cat->cat_alias : '';
$folder   = $REGION_MAP[$catAlias] ?? $catAlias ?: 'unknown';


// Kaynak: önce local
$src = null;
$filenameOnly = '';
if (!empty($row->filename)) {
    $filenameOnly = numistr_basename((string)$row->filename);
    $local = rtrim($PRIVATE_ORIG_BASE,'/').'/'.$folder.'/'.$filenameOnly;

    // DEBUG: Dosya yolu detayları
    if ($dbg) {
        header('X-Debug-ID: ' . $id);
        header('X-Debug-CatAlias: ' . $catAlias);
        header('X-Debug-Folder: ' . $folder);
        header('X-Debug-Filename-Raw: ' . urlencode($row->filename));
        header('X-Debug-Filename-Clean: ' . urlencode($filenameOnly));
        header('X-Debug-Local-Path: ' . urlencode($local));
        header('X-Debug-PRIVATE_ORIG_BASE: ' . urlencode($PRIVATE_ORIG_BASE));
        header('X-Debug-File-Exists: ' . (file_exists($local) ? 'YES' : 'NO'));
        header('X-Debug-Is-File: ' . (is_file($local) ? 'YES' : 'NO'));
        header('X-Debug-Is-Readable: ' . (is_readable($local) ? 'YES' : 'NO'));
        // Realpath kontrol
        $realLocal = @realpath($local);
        header('X-Debug-Realpath: ' . ($realLocal ? urlencode($realLocal) : 'FALSE'));
    }

    if (@is_file($local)) $src = $local;
}

// Local yoksa: beyaz listedeki uzak görsel disk önbelleğinden (yoksa bir kez indirilip değiştirilmeden saklanır).
// 2026-09-27: eskiden ÖNCE anlık akış deneniyor ve başarılı olunca çıkılıyordu → bu önbellek katmanı hiç
// çalışmıyor, her istek müzeden yeniden indiriliyordu (tekrar isteklerde 2,1–3,6 sn; paylaşımlı sunucuda
// PHP işlemi o süre meşgul, eşzamanlı API istekleri 0,15 → 0,6–0,8 sn). Beyaz liste koşulu aynen korunur.
$srcKind = $src ? 'local' : '';

// 1.5.5 (G12, 2026-10-16): kaynağı erişilemeyen diye işaretli görsel yerelde ve kalıcı önbellekte de yoksa uzağa hiç
// gidilmez (kaynak engelli/ölü — ör. Gallica Cloudflare). Listeler bu görselleri artık vermiyor ama tam sayfa önbelleğindeki
// eski galeriler bir süre daha isteyecek; her istek kaynağa boşuna çıkmasın.
if (!$src && (int)($row->source_unavailable ?? 0) === 1
    && !@is_file($CACHE_ORIG_DIR . '/' . sha1((string)($row->remote_url ?? '')) . '.bin')) {
    http_response_code(404);
    header('Cache-Control: public, max-age=86400');
    header('X-NumisTR-Source: unavailable');
    exit('not found');
}

if (!$src && !empty($row->remote_url) && numistr_is_http($row->remote_url) && numistr_is_whitelisted_host($row->remote_url,$WHITELIST)) {
    $src = numistr_fetch_remote_cached((string)$row->remote_url, $CACHE_ORIG_DIR, $REMOTE_MAX_MB, (bool)$insecQ, $dbg, $srcKind);
}

// Beyaz liste dışı ya da saklanamadı (image/* değil, 15 MB üstü, zaman aşımı…): eski davranış — anlık akış.
if (!$src) {
    if ($dbg) {
        header('X-Debug-Local-Failed: YES');
        header('X-Debug-Remote-URL: ' . urlencode($row->remote_url ?? ''));
    }
    if (numistr_stream_remote_by_image_id($id)) {
        exit; // Stream başarılı, çık
    }
}

if (!$src) { http_response_code(404); exit('not found'); }
header('X-NumisTR-Src: ' . $srcKind); // local | cache | fetch — ölçüm ve ısıtma için

// === ADR-008 revizyonu (2026-09-25): serbest lisanslı OLMAYAN görsel değiştirilmeden verilir ===
// Filigran yalnız serbest lisanslı (license_ok=1) görsellere basılır; Pro'nun filigransız avantajı yalnız
// onlarda geçerli. NC / lisansı doğrulanmamış görselde wm=1 ve wm=2 aynı çıktıyı verir: kaynak dosya olduğu
// gibi — filigran yok, yeniden kodlama yok, EXIF/telif bilgisi korunur (ADR-008 §3.1-4). Beyaz listedeki uzak
// görseller de (1.5.3'ten beri) değiştirilmeden saklanan disk kopyasından bu bloktan geçer; liste dışı ve
// saklanamayanlar numistr_stream_remote_by_image_id() ile anlık akar. wm=0 (480 px önizleme) değişmez. wm=2 yetki kapısı
// yukarıda aynen çalışır.
if ($wm !== 0 && (int)($row->license_ok ?? 0) !== 1) {
    $info = @getimagesize($src);
    $mime = (is_array($info) && !empty($info['mime'])) ? (string)$info['mime'] : 'image/jpeg';
    header('Content-Type: ' . $mime);
    header('Cache-Control: public, max-age=604800');
    header('X-NumisTR-Lisans: ozgun');
    readfile($src);
    exit;
}

// === ÇIKIŞ YOLLARI (safety) ===
if (!isset($baseName) || $baseName === '') {
    $baseName = ($filenameOnly ?? '') !== '' ? pathinfo($filenameOnly, PATHINFO_FILENAME)
                                             : sha1((string)($row->remote_url ?? '') . '_' . (string)$id);
}
$thumbDir  = rtrim($CACHE_TH_DIR, '/').'/'.$folder;  numistr_ensure_dir($thumbDir);
$wmDir     = rtrim($CACHE_WM_DIR,  '/').'/'.$folder; numistr_ensure_dir($wmDir);
$WM_VER = 2;
$thumbPath = $thumbDir . '/' . $baseName . '.jpg';
$wmPath    = $wmDir    . '/' . $baseName . '_v' . $WM_VER . '.jpg';
if ($force && @is_file($wmPath)) { @unlink($wmPath); }

if ($wm === 0) {
    if (!@is_file($thumbPath)) {
        try { numistr_make_thumb($src,$thumbPath,$THUMB_MAX_EDGE); }
        catch (\Throwable $e) {
            if ($dbg) { header('Content-Type: text/plain; charset=UTF-8'); echo 'thumb gen failed: '.$e->getMessage(); exit; }
            http_response_code(500); exit('thumb gen failed');
        }
    }
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=31536000, immutable');
    readfile($thumbPath);
    exit;
} elseif ($wm === 2) {
    // ADR-006 Faz 2 — yetki yukarıda doğrulandı (imza ya da Pro oturumu)
    $hdDir  = rtrim($CACHE_HD_DIR, '/') . '/' . $folder; numistr_ensure_dir($hdDir);
    $hdPath = $hdDir . '/' . $baseName . '_hd1.jpg';
    if ($force && @is_file($hdPath)) { @unlink($hdPath); }
    if (!@is_file($hdPath)) {
        try { numistr_make_hd($src, $hdPath, $HD_MAX_EDGE); }
        catch (\Throwable $e) {
            if ($dbg) { header('Content-Type: text/plain; charset=UTF-8'); echo 'hd gen failed: ' . $e->getMessage(); exit; }
            http_response_code(500); exit('hd gen failed');
        }
    }
    header('Content-Type: image/jpeg');
    header('Cache-Control: private, max-age=3600'); // imzalı URL kişiye özel; ortak önbelleğe girmesin
    header('X-NumisTR-Tier: hd');
    readfile($hdPath);
    exit;
} else {
    if (!@is_file($wmPath)) {
        try { numistr_make_watermarked($src,$wmPath,$LARGE_MAX_EDGE,null); }
        catch (\Throwable $e) {
            if ($dbg) { header('Content-Type: text/plain; charset=UTF-8'); echo 'wm gen failed: '.$e->getMessage(); exit; }
            http_response_code(500); exit('wm gen failed');
        }
    }
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=31536000, immutable');
    readfile($wmPath);
    exit;
}