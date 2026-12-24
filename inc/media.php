<?php
/**
 * Media library: list site images, upload new ones (checked, resized and re-saved
 * so they are safe and fast), and delete uploads that are no longer used.
 */
declare(strict_types=1);
defined('SRI') || exit;

const MEDIA_MAX_BYTES = 12 * 1024 * 1024;
const MEDIA_MAX_WIDTH = 2000;

function media_list(): array {
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SITE_ROOT . '/assets/img', FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!preg_match('/\.(jpe?g|png|webp|gif|avif)$/i', $f->getFilename())) continue;
        $rel = 'assets/img/' . str_replace('\\', '/', substr($f->getPathname(), strlen(SITE_ROOT . '/assets/img/')));
        $out[] = ['src' => $rel, 'name' => $f->getFilename(), 'folder' => dirname(substr($rel, 11)) === '.' ? 'general' : dirname(substr($rel, 11)),
                  'kb' => (int)round($f->getSize() / 1024), 'time' => $f->getMTime(), 'upload' => str_starts_with($rel, 'assets/img/uploads/')];
    }
    usort($out, fn($a, $b) => $b['time'] <=> $a['time']);
    return $out;
}

/** Where each image is used, so we never delete one that a page still needs. */
function media_usage(string $src): array {
    $pages = [];
    foreach (site_pages() as $p) if (str_contains((string)file_get_contents(SITE_ROOT . '/' . $p), $src)) $pages[] = $p;
    if (str_contains((string)@file_get_contents(SITE_ROOT . '/assets/css/main.css'), substr($src, 7))) $pages[] = 'main.css';
    return $pages;
}

/** @return array{ok:bool,src?:string,error?:string} */
function media_upload(array $file, int $maxWidth = MEDIA_MAX_WIDTH): array {
    if (($file['error'] ?? 1) !== UPLOAD_ERR_OK) return ['ok' => false, 'error' => 'Upload failed. Try a smaller file (max 12 MB).'];
    if ($file['size'] > MEDIA_MAX_BYTES) return ['ok' => false, 'error' => 'The file is larger than 12 MB.'];
    $info = @getimagesize($file['tmp_name']);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];
    if (!$info || !isset($types[$info[2]])) return ['ok' => false, 'error' => 'Please upload a JPG, PNG, WebP or GIF image.'];
    if (!function_exists('imagecreatetruecolor')) return ['ok' => false, 'error' => 'The GD image extension is not enabled on the server.'];
    if ($info[0] * $info[1] > 40_000_000) return ['ok' => false, 'error' => 'The image dimensions are too large.'];

    $src = match ($info[2]) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($file['tmp_name']),
        IMAGETYPE_PNG  => @imagecreatefrompng($file['tmp_name']),
        IMAGETYPE_WEBP => @imagecreatefromwebp($file['tmp_name']),
        IMAGETYPE_GIF  => @imagecreatefromgif($file['tmp_name']),
    };
    if (!$src) return ['ok' => false, 'error' => 'The image could not be read.'];
    // Respect phone camera rotation
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $o = (int)(@exif_read_data($file['tmp_name'])['Orientation'] ?? 1);
        if ($o === 3) $src = imagerotate($src, 180, 0); elseif ($o === 6) $src = imagerotate($src, -90, 0); elseif ($o === 8) $src = imagerotate($src, 90, 0);
    }
    $w = imagesx($src); $hgt = imagesy($src);
    $alpha = in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true) && image_has_alpha($src);
    if ($w > $maxWidth) {
        $nh = (int)round($hgt * $maxWidth / $w);
        $dst = imagecreatetruecolor($maxWidth, $nh);
        if ($alpha) { imagealphablending($dst, false); imagesavealpha($dst, true); }
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $maxWidth, $nh, $w, $hgt);
        $src = $dst; $w = $maxWidth; $hgt = $nh;
    }
    if (!is_dir(UPLOAD_DIR)) @mkdir(UPLOAD_DIR, 0755, true);
    $base = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(pathinfo((string)$file['name'], PATHINFO_FILENAME))), '-') ?: 'image';
    $base = substr($base, 0, 50);
    $ext = $alpha ? ($info[2] === IMAGETYPE_WEBP ? 'webp' : 'png') : 'jpg';
    $name = $base . '.' . $ext; $i = 2;
    while (is_file(UPLOAD_DIR . '/' . $name)) $name = $base . '-' . $i++ . '.' . $ext;
    $path = UPLOAD_DIR . '/' . $name;
    $ok = match ($ext) {
        'jpg'  => imagejpeg($src, $path, 82),
        'png'  => (function () use ($src, $path) { imagesavealpha($src, true); return imagepng($src, $path, 7); })(),
        'webp' => imagewebp($src, $path, 82),
    };
    if (!$ok) return ['ok' => false, 'error' => 'The image could not be saved. Check folder permissions.'];
    @chmod($path, 0644);
    audit('upload image', $name . " ({$w}×{$hgt})");
    return ['ok' => true, 'src' => 'assets/img/uploads/' . $name, 'width' => $w, 'height' => $hgt, 'kb' => (int)round(filesize($path) / 1024)];
}

function image_has_alpha($img): bool {
    $w = imagesx($img); $h = imagesy($img);
    $step = max(1, (int)($w * $h / 4000));
    for ($i = 0; $i < $w * $h; $i += $step) {
        if (((imagecolorat($img, $i % $w, intdiv($i, $w)) >> 24) & 0x7F) > 0) return true;
    }
    return false;
}

function media_delete(string $src): string {
    if (!preg_match('#^assets/img/uploads/[\w\-.]+\.(jpe?g|png|webp|gif)$#i', $src)) return 'Only uploaded images can be deleted here.';
    if ($used = media_usage($src)) return 'This image is still used on: ' . implode(', ', $used) . '. Replace it there first.';
    @unlink(SITE_ROOT . '/' . $src);
    audit('delete image', $src);
    return '';
}
