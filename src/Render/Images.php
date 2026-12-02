<?php

declare(strict_types=1);

namespace Folio\Render;

use Folio\Util\Zlib;

/**
 * JPEG / PNG parsing for PDF embedding.
 * Port of folio/src/render/images.js.
 */
final class Images
{
    /**
     * Fetch a remote URL, honouring the usual proxy env vars (https_proxy /
     * HTTPS_PROXY / http_proxy / HTTP_PROXY) when set — PHP's http wrapper
     * does not read them on its own, and the proxy address must be rewritten
     * from http://user:pass@host:port to a tcp:// socket with a
     * Proxy-Authorization header. Returns the bytes, or throws with a clear
     * message. No proxy is used when no env var is set.
     */
    public static function fetchUrl(string $url): string
    {
        $proxy = getenv('https_proxy') ?: getenv('HTTPS_PROXY') ?: getenv('http_proxy') ?: getenv('HTTP_PROXY') ?: null;
        $ctx = null;
        if ($proxy) {
            $u = parse_url($proxy);
            if ($u !== false && isset($u['host'])) {
                $http = ['proxy' => 'tcp://' . $u['host'] . ':' . ($u['port'] ?? 3128)];
                if (!empty($u['user'])) {
                    $http['header'] = 'Proxy-Authorization: Basic ' . base64_encode(urldecode($u['user']) . ':' . urldecode($u['pass'] ?? ''));
                }
                $ctx = stream_context_create(['http' => $http]);
            }
        }
        $b = @file_get_contents($url, false, $ctx);
        if ($b === false) {
            throw new \RuntimeException('Cannot fetch remote image (check the URL and that allow_url_fopen is on): ' . substr($url, 0, 120));
        }

        return $b;
    }

    /**
     * Load bytes from a data: URI, an http(s) URL or a file path.
     * Remote URLs are fetched with file_get_contents (needs allow_url_fopen).
     */
    public static function loadImageBytes(string $href): string
    {
        if (str_starts_with($href, 'data:')) {
            $comma = strpos($href, ',');
            $meta = substr($href, 5, $comma - 5);
            $body = substr($href, $comma + 1);

            return preg_match('/;base64/i', $meta) ? \Folio\Util\Bytes::fromBase64($body) : rawurldecode($body);
        }
        if (preg_match('/^https?:/i', $href)) {
            return self::fetchUrl($href);
        }
        $b = @file_get_contents($href);
        if ($b === false) {
            throw new \RuntimeException('Cannot load image from path: ' . $href);
        }

        return $b;
    }

    /** @return 'jpeg'|'png'|'svg'|null */
    public static function sniff(string $b): ?string
    {
        if (strlen($b) >= 2 && ord($b[0]) === 0xFF && ord($b[1]) === 0xD8) {
            return 'jpeg';
        }
        if (strlen($b) >= 4 && $b[0] === "\x89" && $b[1] === 'P' && $b[2] === 'N' && $b[3] === 'G') {
            return 'png';
        }
        $head = strtolower(substr($b, 0, 200));
        if (str_contains($head, '<svg') || str_contains($head, '<?xml')) {
            return 'svg';
        }

        return null;
    }

    /** @return array{kind:string,height:int,width:int,comps:int,adobe:bool,data:string} */
    public static function parseJPEG(string $b): array
    {
        $n = strlen($b);
        $i = 2;
        $adobe = false;
        while ($i < $n) {
            if (ord($b[$i]) !== 0xFF) {
                $i++;
                continue;
            }
            if ($i + 3 >= $n) {
                break;
            }
            $m = ord($b[$i + 1]);
            $len = (ord($b[$i + 2]) << 8) | ord($b[$i + 3]);
            if ($m === 0xEE && $i + 5 < $n && $b[$i + 4] === 'A' && $b[$i + 5] === 'd') {
                $adobe = true;
            }
            if ($m >= 0xC0 && $m <= 0xCF && $m !== 0xC4 && $m !== 0xC8 && $m !== 0xCC) {
                if ($i + 9 >= $n) {
                    break;
                }

                return [
                    'kind' => 'jpeg',
                    'height' => (ord($b[$i + 5]) << 8) | ord($b[$i + 6]),
                    'width' => (ord($b[$i + 7]) << 8) | ord($b[$i + 8]),
                    'comps' => ord($b[$i + 9]),
                    'adobe' => $adobe,
                    'data' => $b,
                ];
            }
            $i += 2 + $len;
        }
        throw new \RuntimeException('Invalid JPEG');
    }

    private static function be32(string $b, int $o): int
    {
        return ((ord($b[$o]) << 24) | (ord($b[$o + 1]) << 16) | (ord($b[$o + 2]) << 8) | ord($b[$o + 3]));
    }

    /**
     * @return array{kind:string,width:int,height:int,w:int,h:int,depth:int,ctype:int,interlace:int,plte:?string,trns:?string,idat:string}
     */
    public static function parsePNG(string $b): array
    {
        $n = strlen($b);
        $o = 8;
        $ihdr = null;
        $plte = null;
        $trns = null;
        $idat = [];
        while ($o < $n) {
            if ($o + 8 > $n) {
                break;
            }
            $len = self::be32($b, $o);
            $type = substr($b, $o + 4, 4);
            $d = substr($b, $o + 8, $len);
            if ($type === 'IHDR') {
                $ihdr = [
                    'w' => self::be32($d, 0), 'h' => self::be32($d, 4),
                    'depth' => ord($d[8]), 'ctype' => ord($d[9]), 'interlace' => ord($d[12]),
                ];
            } elseif ($type === 'PLTE') {
                $plte = $d;
            } elseif ($type === 'tRNS') {
                $trns = $d;
            } elseif ($type === 'IDAT') {
                $idat[] = $d;
            } elseif ($type === 'IEND') {
                break;
            }
            $o += 12 + $len;
        }
        if (!$ihdr) {
            throw new \RuntimeException('Invalid PNG');
        }
        if ($ihdr['interlace']) {
            throw new \RuntimeException('Interlaced PNG is not supported; re-save the image as non-interlaced');
        }

        return [
            'kind' => 'png', 'width' => $ihdr['w'], 'height' => $ihdr['h'],
            'w' => $ihdr['w'], 'h' => $ihdr['h'],
            'depth' => $ihdr['depth'], 'ctype' => $ihdr['ctype'], 'interlace' => $ihdr['interlace'],
            'plte' => $plte, 'trns' => $trns, 'idat' => implode('', $idat),
        ];
    }

    /**
     * Convert a parsed PNG into PDF image parts (data already Flate-encoded).
     *
     * @param array $p parsePNG() result
     * @return array{dict:array,data:string,compressed:true,smask?:array{dict:array,data:string,compressed:true}}
     */
    public static function pngToPDF(array $p): array
    {
        $w = $p['w'];
        $h = $p['h'];
        $depth = $p['depth'];
        $ctype = $p['ctype'];
        $plte = $p['plte'];
        $trns = $p['trns'];
        $chans = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4][$ctype];
        $needDecode = $ctype === 4 || $ctype === 6 || ($ctype === 3 && $trns !== null);
        if (!$needDecode) {
            $dict = [
                'Width' => $w, 'Height' => $h, 'BitsPerComponent' => $depth, 'Filter' => '/FlateDecode',
                'DecodeParms' => ['Predictor' => 15, 'Colors' => $chans, 'BitsPerComponent' => $depth, 'Columns' => $w],
            ];
            if ($ctype === 0) {
                $dict['ColorSpace'] = '/DeviceGray';
            } elseif ($ctype === 2) {
                $dict['ColorSpace'] = '/DeviceRGB';
            } else {
                $dict['ColorSpace'] = ['/Indexed', '/DeviceRGB', strlen($plte) / 3 - 1, ['raw' => '<' . bin2hex($plte) . '>']];
            }
            if ($trns !== null && $ctype === 0) {
                $v = (ord($trns[0]) << 8) | ord($trns[1]);
                $dict['Mask'] = [$v, $v];
            }
            if ($trns !== null && $ctype === 2) {
                $r = (ord($trns[0]) << 8) | ord($trns[1]);
                $g = (ord($trns[2]) << 8) | ord($trns[3]);
                $bl = (ord($trns[4]) << 8) | ord($trns[5]);
                $dict['Mask'] = [$r, $r, $g, $g, $bl, $bl];
            }

            return ['dict' => $dict, 'data' => $p['idat'], 'compressed' => true];
        }
        // decode scanlines
        $raw = Zlib::inflate($p['idat']);
        $bpp = max(1, ($chans * $depth) >> 3);
        $rowBytes = (int) ceil($w * $chans * $depth / 8);
        if (strlen($raw) < $h * ($rowBytes + 1)) {
            throw new \RuntimeException('Invalid PNG data');
        }
        $pix = str_repeat("\x00", $rowBytes * $h);
        for ($y = 0; $y < $h; $y++) {
            $f = ord($raw[$y * ($rowBytes + 1)]);
            $src = $y * ($rowBytes + 1) + 1;
            $dst = $y * $rowBytes;
            for ($x = 0; $x < $rowBytes; $x++) {
                $a = $x >= $bpp ? ord($pix[$dst + $x - $bpp]) : 0;
                $up = $y ? ord($pix[$dst - $rowBytes + $x]) : 0;
                $c = $x >= $bpp && $y ? ord($pix[$dst - $rowBytes + $x - $bpp]) : 0;
                $v = ord($raw[$src + $x]);
                if ($f === 1) {
                    $v += $a;
                } elseif ($f === 2) {
                    $v += $up;
                } elseif ($f === 3) {
                    $v += ($a + $up) >> 1;
                } elseif ($f === 4) {
                    $pp = $a + $up - $c;
                    $pa = abs($pp - $a);
                    $pb = abs($pp - $up);
                    $pc = abs($pp - $c);
                    $v += $pa <= $pb && $pa <= $pc ? $a : ($pb <= $pc ? $up : $c);
                }
                $pix[$dst + $x] = chr($v & 255);
            }
        }
        $isGrayAlpha = $ctype === 4;
        $color = str_repeat("\x00", $w * $h * ($isGrayAlpha ? 1 : 3));
        $alpha = str_repeat("\x00", $w * $h);
        $step = $depth === 16 ? 2 : 1;
        for ($i = 0; $i < $w * $h; $i++) {
            if ($ctype === 6) {
                $o = $i * 4 * $step;
                $color[$i * 3] = $pix[$o];
                $color[$i * 3 + 1] = $pix[$o + $step];
                $color[$i * 3 + 2] = $pix[$o + 2 * $step];
                $alpha[$i] = $pix[$o + 3 * $step];
            } elseif ($ctype === 4) {
                $o = $i * 2 * $step;
                $color[$i] = $pix[$o];
                $alpha[$i] = $pix[$o + $step];
            } else { // palette + tRNS
                $y = intdiv($i, $w);
                $x = $i % $w;
                $bit = $x * $depth;
                $byte = ord($pix[$y * $rowBytes + ($bit >> 3)]);
                $idx = $depth === 8 ? $byte : (($byte >> (8 - $depth - ($bit & 7))) & ((1 << $depth) - 1));
                $color[$i * 3] = $plte[$idx * 3];
                $color[$i * 3 + 1] = $plte[$idx * 3 + 1];
                $color[$i * 3 + 2] = $plte[$idx * 3 + 2];
                $alpha[$i] = $idx < strlen($trns) ? $trns[$idx] : "\xFF";
            }
        }

        return [
            'dict' => [
                'Width' => $w, 'Height' => $h, 'BitsPerComponent' => 8,
                'ColorSpace' => $isGrayAlpha ? '/DeviceGray' : '/DeviceRGB',
                'Filter' => '/FlateDecode',
            ],
            'data' => Zlib::deflate($color),
            'compressed' => true,
            'smask' => [
                'dict' => [
                    'Width' => $w, 'Height' => $h, 'BitsPerComponent' => 8,
                    'ColorSpace' => '/DeviceGray', 'Filter' => '/FlateDecode',
                ],
                'data' => Zlib::deflate($alpha),
                'compressed' => true,
            ],
        ];
    }
}
