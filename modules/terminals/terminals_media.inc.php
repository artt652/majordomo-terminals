<?php
/*
 * Длительность звуковых и видеофайлов (секунды, с дробью; 0 — не узнали).
 *
 * Order: header parser for MP4/MOV/3GP/M4A and OGG, core getHeaderDurationSeconds() for WAV and MP3,
 * then ffprobe, then core getMediaDurationSeconds() (ffmpeg).
 * Записи из браузера (webm) часто не содержат длительности — её присылает страница «Сообщения».
 */

function terminalsMediaDuration($file)
{
    $file = (string)$file;
    if ($file == '' || !is_file($file) || !is_readable($file)) {
        return 0;
    }
    $fh = @fopen($file, 'rb');
    if (!$fh) {
        return 0;
    }
    $head = (string)fread($fh, 12);
    $size = (int)filesize($file);
    $seconds = 0;
    if (strlen($head) >= 8 && in_array(substr($head, 4, 4), array('ftyp', 'moov', 'mdat', 'free', 'wide', 'skip'), true)) {
        $seconds = terminalsMediaMp4($fh, $size);
    } elseif (substr($head, 0, 4) == 'OggS') {
        $seconds = terminalsMediaOgg($fh, $size);
    } elseif (function_exists('getHeaderDurationSeconds')) {
        $seconds = getHeaderDurationSeconds($file);
    }
    fclose($fh);
    if ($seconds > 0 && $seconds < 86400) {
        return round($seconds, 2);
    }
    return terminalsMediaDurationTool($file);
}

// ffprobe (точно, с дробью), иначе ffmpeg через функцию ядра
function terminalsMediaDurationTool($file)
{
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    if (!function_exists('shell_exec') || in_array('shell_exec', $disabled, true)) {
        return 0;
    }
    if (defined('PATH_TO_FFMPEG')) {
        $ffprobe = preg_replace('/ffmpeg(\.exe)?$/i', 'ffprobe$1', PATH_TO_FFMPEG);
    } elseif (function_exists('IsWindowsOS') && IsWindowsOS()) {
        $ffprobe = SERVER_ROOT . '/apps/ffmpeg/ffprobe.exe';
    } else {
        $ffprobe = 'ffprobe';
    }
    if (strpos($ffprobe, '/') === false || is_file($ffprobe)) {
        $out = trim((string)@shell_exec(escapeshellarg($ffprobe) . ' -v error -show_entries format=duration -of csv=p=0 '
            . escapeshellarg($file) . ' 2>&1'));
        if (preg_match('/^\d+(\.\d+)?$/', $out) && (float)$out > 0) {
            return round((float)$out, 2);
        }
    }
    if (function_exists('getMediaDurationSeconds')) {
        $seconds = getMediaDurationSeconds($file);
        return ($seconds > 0) ? (float)$seconds : 0;
    }
    return 0;
}

// Беззнаковое 64-битное (старшие и младшие 32 бита) как число с плавающей точкой
function terminalsMediaU64($hi, $lo)
{
    return (float)$hi * 4294967296.0 + (float)$lo;
}

// MP4/MOV/3GP/M4A: moov → mvhd (масштаб времени и длительность)
function terminalsMediaMp4($fh, $size)
{
    $pos = 0;
    $end = $size;
    $guard = 0;
    while ($pos + 8 <= $end && $guard++ < 1000) {
        fseek($fh, $pos);
        $hdr = fread($fh, 16);
        if (strlen($hdr) < 8) {
            return 0;
        }
        $box = unpack('Nsize', substr($hdr, 0, 4));
        $len = (float)$box['size'];
        $type = substr($hdr, 4, 4);
        $skip = 8;
        if ($len == 1 && strlen($hdr) >= 16) {
            $big = unpack('Nhi/Nlo', substr($hdr, 8, 8));
            $len = terminalsMediaU64($big['hi'], $big['lo']);
            $skip = 16;
        } elseif ($len == 0) {
            $len = $end - $pos;
        }
        if ($len < $skip) {
            return 0;
        }
        if ($type == 'moov') {
            // внутрь moov
            $end = min($end, $pos + $len);
            $pos += $skip;
            continue;
        }
        if ($type == 'mvhd') {
            fseek($fh, $pos + $skip);
            $data = fread($fh, 32);
            if (strlen($data) < 20) {
                return 0;
            }
            if (ord($data[0]) == 1) {
                $v = unpack('Nscale/Nhi/Nlo', substr($data, 20, 12));
                $duration = terminalsMediaU64($v['hi'], $v['lo']);
            } else {
                $v = unpack('Nscale/Nduration', substr($data, 12, 8));
                $duration = (float)$v['duration'];
            }
            return ($v['scale'] > 0) ? $duration / $v['scale'] : 0;
        }
        $pos += $len;
    }
    return 0;
}

// OGG Vorbis/Opus: частота из заголовка, позиция (granule) последней страницы
function terminalsMediaOgg($fh, $size)
{
    fseek($fh, 0);
    $start = (string)fread($fh, 4096);
    $rate = 0;
    $preskip = 0;
    if (($p = strpos($start, "\x01vorbis")) !== false && strlen($start) >= $p + 16) {
        $v = unpack('Vrate', substr($start, $p + 12, 4));
        $rate = (float)$v['rate'];
    } elseif (($p = strpos($start, 'OpusHead')) !== false && strlen($start) >= $p + 12) {
        $v = unpack('vpreskip', substr($start, $p + 10, 2));
        $preskip = (float)$v['preskip'];
        $rate = 48000.0; // позиция Opus всегда в отсчётах 48 кГц
    }
    if ($rate <= 0) {
        return 0;
    }
    $tail_len = (int)min($size, 65536);
    fseek($fh, $size - $tail_len);
    $tail = (string)fread($fh, $tail_len);
    $p = strrpos($tail, 'OggS');
    if ($p === false || strlen($tail) < $p + 14) {
        return 0;
    }
    $g = unpack('Vlo/Vhi', substr($tail, $p + 6, 8));
    if ($g['hi'] == 0xFFFFFFFF) {
        return 0; // позиция не задана
    }
    $granule = terminalsMediaU64($g['hi'], $g['lo']) - $preskip;
    return ($granule > 0) ? $granule / $rate : 0;
}
