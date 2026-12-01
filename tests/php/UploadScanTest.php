<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-29
 */

// UploadScan: malicious code in uploaded files (images made with GD here, then changed the way an
// attacker would: code in text chunks, a compressed chunk, appended archives, JPEG comments).
// SupportInfo: the text of the data sent with a support request. Needs no database.

use GlpiPlugin\Menumanager\SupportInfo;
use GlpiPlugin\Menumanager\UploadScan;

require __DIR__ . '/unit.php';

/** A real PNG image made by GD (as a browser would upload it). */
function clean_png(): string
{
    $image = imagecreatetruecolor(40, 20);
    imagefilledrectangle($image, 0, 0, 39, 19, (int) imagecolorallocate($image, 32, 107, 196));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/** A real JPEG image made by GD. */
function clean_jpeg(): string
{
    $image = imagecreatetruecolor(40, 20);
    ob_start();
    imagejpeg($image, null, 85);

    return (string) ob_get_clean();
}

/**
 * A PNG chunk: length (4 bytes, big-endian), type, data, CRC-32 of type and data ("N" = unsigned
 * 32-bit big-endian).
 */
function png_chunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
}

/** The PNG with a chunk inserted before its end (the chunk "IEND", the last 12 bytes). */
function png_with(string $png, string $chunk): string
{
    return substr($png, 0, -12) . $chunk . substr($png, -12);
}

section('Clean files');
$png  = clean_png();
$jpeg = clean_jpeg();
check('a PNG made by GD: nothing found', UploadScan::find($png) === null);
check('a JPEG made by GD: nothing found', UploadScan::find($jpeg) === null);
check('a layout exported as JSON: nothing found', UploadScan::find('{"layout":{"sectors":[{"id":"assets","entries":[]}]},"references":{"profiles":{"4":"Technician"}}}', true) === null);
check('empty file: nothing found', UploadScan::find('') === null);
check('text chunk with an ordinary comment: nothing found', UploadScan::find(png_with($png, png_chunk('tEXt', "Comment\0Made with GIMP"))) === null);
check('a few bytes after the end of the image (some programs leave them): accepted', UploadScan::find($png . '1234') === null);

section('Malicious code');
check('PHP code in a text chunk (polyglot)', UploadScan::find(png_with($png, png_chunk('tEXt', "Comment\0<?php system(\$_GET['c']); ?>"))) === 'PHP code');
check('… also in capitals', UploadScan::find(png_with($png, png_chunk('tEXt', "x\0<?PHP echo 1;"))) === 'PHP code');
check('JavaScript in a JPEG comment', UploadScan::find(substr($jpeg, 0, 2) . "\xFF\xFE\x00\x1A<script>alert(1)</script>" . substr($jpeg, 2)) === 'JavaScript');
check('HTML page in an image', UploadScan::find($png . '<html><body onload=alert(1)>') === 'HTML');
check('a PHAR archive (__halt_compiler)', UploadScan::find($png . '<?xxx __HALT_COMPILER(); ?>') === 'PHP code');
check('a call of PHP (eval, base64_decode)', UploadScan::find(png_with($png, png_chunk('tEXt', "c\0eval(base64_decode('x'))"))) === 'a call of PHP');
check('PHP code in a compressed text chunk (zTXt)', UploadScan::find(png_with($png, png_chunk('zTXt', "Comment\0\0" . gzcompress('<?php phpinfo();')))) === 'PHP code');
check('… and in a compressed international chunk (iTXt)', UploadScan::find(png_with($png, png_chunk('iTXt', "Comment\0\1\0en\0\0" . gzcompress('<script>x</script>')))) === 'JavaScript');
check('… a broken compressed chunk is no error', UploadScan::find(png_with($png, png_chunk('zTXt', "Comment\0\0not compressed"))) === null);
check('an archive appended to the image', UploadScan::find($png . "PK\x03\x04" . str_repeat("\0", 100)) === 'data after the end of the image');
check('short PHP tag only counts in text files (could be chance in image data)', UploadScan::find($png . '<?= 1 ?>') === null && UploadScan::find('{"a":"<?= 1 ?>"}', true) === 'PHP code');

section('Imported layouts (JSON): only real markup or code in the texts');
$json_texts = static fn(string $label): ?string => UploadScan::findInJson(json_decode((string) json_encode(['layout' => ['sectors' => [['id' => 'c1234', 'label' => $label]]]]), true));
check('harmless names that the signs for binary files would refuse: accepted', $json_texts('Betriebssystem(e)') === null && $json_texts('eval(uation)') === null
    && $json_texts('Passthru(ugh) & popen(ings)') === null && $json_texts('Bonus = 5 <3') === null && $json_texts('Hinweis: on=off') === null);
check('PHP code', $json_texts('<?php echo 1;') === 'PHP code' && $json_texts('x <?= 1 ?>') === 'PHP code');
check('JavaScript, also with spaces or control characters in "javascript:"', $json_texts('<SCRIPT>x</script>') === 'JavaScript' && $json_texts('javascript:alert(1)') === 'JavaScript'
    && $json_texts("java\tscript:alert(1)") === 'JavaScript' && $json_texts("JAVA\x00SCRIPT :x") === 'JavaScript');
check('embedding tags and event handlers in markup', $json_texts('<iframe src=x>') === 'HTML' && $json_texts('<object>') === 'HTML' && $json_texts('<embed>') === 'HTML'
    && $json_texts('<img src=x onerror=alert(1)>') === 'HTML' && $json_texts('<svg/onload =x>') === 'HTML' && $json_texts('<b>on=</b>') === null);
check('… also in keys and at any depth; numbers and booleans are no texts', UploadScan::findInJson(['a' => [['<script>' => 1]]]) === 'JavaScript' && UploadScan::findInJson([1, true, null, 2.5]) === null);
check('… a long text without a closing ">" is checked quickly (no backtracking without end)', UploadScan::findInJson(str_repeat('<a ', 200000)) === null);

section('ClamAV');
// Without ClamAV on the server: no scanner, the own checks only
check('scanner found only where it is installed', UploadScan::clamavScanner() === null || is_executable((string) UploadScan::clamavScanner()));

section('Support request');
check('data as "Name: value" lines', SupportInfo::text(['GLPI' => '11.0.9', 'PHP' => '8.4']) === "GLPI: 11.0.9\nPHP: 8.4");
check('receiver: developer-labs.com unless set otherwise', defined('PLUGIN_MENUMANAGER_SUPPORT_URL') || SupportInfo::url() === 'https://developer-labs.com/php/support.php');

finish();
