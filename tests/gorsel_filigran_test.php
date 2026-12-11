<?php
// com_numistr görsel görünümü: filigranlı büyük görsel (numistr_make_watermarked) kaynağı büyütmemeli (1.5.7).
// Joomla'sız çalışır: işlev kaynak dosyadan metin olarak alınıp tanımlanır.
//   php tests/gorsel_filigran_test.php <DejaVuSans.ttf içeren kök: <kök>/media/fonts/DejaVuSans.ttf> [eski view.raw.php]
// İkinci dosya verilirse (ör. `git show HEAD~1:…`), tavandan büyük kaynakta eski ve yeni çıktının birebir aynı olduğu da sınanır.
if (!extension_loaded('gd')) { fwrite(STDERR, "gd yok\n"); exit(2); }
define('JPATH_ROOT', rtrim($argv[1] ?? '', '/'));
is_file(JPATH_ROOT . '/media/fonts/DejaVuSans.ttf') || exit("yazı tipi yok: " . JPATH_ROOT . "/media/fonts/DejaVuSans.ttf\n");

function islev_al(string $dosya, string $yeniAd): void {
    $s = file_get_contents($dosya);
    $b = strpos($s, 'function numistr_make_watermarked(');
    $e = strpos($s, "if (!function_exists('numistr_emit_image'))", $b);
    $g = rtrim(substr($s, $b, $e - $b));
    $g = rtrim(substr($g, 0, strrpos($g, '}')));          // function_exists sarmalayıcısının kapanışı
    eval(str_replace('function numistr_make_watermarked(', "function $yeniAd(", $g));
}
function numistr_ensure_dir(string $d): void { if (!is_dir($d)) mkdir($d, 0775, true); }
islev_al(__DIR__ . '/../components/com_numistr/views/gorsel/view.raw.php', 'yeni_wm');
if (!empty($argv[2])) islev_al($argv[2], 'eski_wm');

$tmp = sys_get_temp_dir() . '/nm_wm_' . getmypid(); mkdir($tmp);
function kaynak(string $yol, int $w, int $h): void {
    $im = imagecreatetruecolor($w, $h);
    for ($i = 0; $i < 40; $i++) imagefilledellipse($im, ($i * 97) % $w, ($i * 53) % $h, max(8, intdiv($w, 6)), max(8, intdiv($h, 6)), imagecolorallocate($im, 40 + $i * 5, 90, 200 - $i * 4));
    imagejpeg($im, $yol, 92);
}
$gecti = 0; $kaldi = 0;
function sina(string $ad, bool $k): void { global $gecti, $kaldi; if ($k) { $gecti++; } else { $kaldi++; echo "KALDI: $ad\n"; } }

foreach ([[302, 280, 302, 280], [500, 500, 500, 500], [1600, 1500, 1600, 1500], [3000, 2000, 1600, 1067], [1200, 2400, 800, 1600], [1, 1, 1, 1]] as [$w, $h, $bw, $bh]) {
    $src = "$tmp/k_{$w}x{$h}.jpg"; $out = "$tmp/c_{$w}x{$h}.jpg";
    kaynak($src, $w, $h);
    yeni_wm($src, $out, 1600, null);
    $i = getimagesize($out);
    sina("{$w}x{$h} → {$bw}x{$bh} (bulunan {$i[0]}x{$i[1]})", $i[0] === $bw && $i[1] === $bh);
    if ($w > 100) {                                         // filigran basılmış: çıktı düz yeniden kodlamadan farklı
        $duz = imagecreatetruecolor($bw, $bh); imagecopyresampled($duz, imagecreatefromjpeg($src), 0, 0, 0, 0, $bw, $bh, $w, $h);
        imagejpeg($duz, "$tmp/duz.jpg", 83);
        sina("{$w}x{$h} filigran var", md5_file("$tmp/duz.jpg") !== md5_file($out));
        // filigran görselin içinde: fark yalnız kenara sıkışmış değil (sol üst çeyrekte de fark var)
        $a = imagecreatefromjpeg($out); $b = imagecreatefromjpeg("$tmp/duz.jpg"); $fark = 0;
        for ($x = 0; $x < intdiv($bw, 2); $x += max(1, intdiv($bw, 60))) for ($y = 0; $y < $bh; $y += max(1, intdiv($bh, 60)))
            if (abs((imagecolorat($a, $x, $y) & 0xFF) - (imagecolorat($b, $x, $y) & 0xFF)) > 12) $fark++;
        sina("{$w}x{$h} filigran görselin sol yarısında görünüyor ($fark nokta)", $fark >= 5);
    }
    if (function_exists('eski_wm') && max($w, $h) >= 1600) {
        eski_wm($src, "$tmp/eski.jpg", 1600, null);
        sina("{$w}x{$h} eski çıktıyla birebir", md5_file("$tmp/eski.jpg") === md5_file($out));
    }
}
array_map('unlink', glob("$tmp/*")); rmdir($tmp);
echo "$gecti geçti, $kaldi kaldı\n";
exit($kaldi ? 1 : 0);
