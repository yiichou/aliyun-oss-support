<?php

require dirname(__DIR__) . '/src/Config.php';
require dirname(__DIR__) . '/src/Upload.php';

function wp_get_upload_dir() { return ['basedir' => '/wordpress/uploads']; }
function wp_generate_password($length, $special) { return 'XYZ'; }
function add_action($hook, $callback, $priority = 10, $arguments = 1) { $GLOBALS['hooks'][$hook] = $callback; }
function add_filter($hook, $callback, $priority = 10, $arguments = 1) { $GLOBALS['hooks'][$hook] = $callback; }
function check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

class ObjectLookup
{
    public $exists = false;
    public $fail = false;
    public $calls = [];

    public function doesObjectExist($bucket, $object)
    {
        $this->calls[] = [$bucket, $object];
        if ($this->fail) {
            throw new RuntimeException('Metadata permission denied');
        }
        return $this->exists;
    }
}

OSS\WP\Config::$bucket = 'test-bucket';
OSS\WP\Config::$baseDir = '/wordpress/uploads';
OSS\WP\Config::$storePath = '/media';

foreach ([false, true] as $noLocalSaving) {
    $GLOBALS['hooks'] = [];
    OSS\WP\Config::$noLocalSaving = $noLocalSaving;
    new OSS\WP\Upload(new ObjectLookup());
    check(isset($GLOBALS['hooks']['wp_unique_filename']) === $noLocalSaving, 'Remote lookup hook must only run without local saving');
}

$lookup = new ObjectLookup();
$upload = new OSS\WP\Upload($lookup);
check($upload->uniqueFilename('photo.jpg', '.jpg', '/outside') === 'photo.jpg' && !$lookup->calls, 'Outside files must not invoke OSS');
check($upload->uniqueFilename('photo.jpg', '.jpg', '/wordpress/uploads/2026/10') === 'photo.jpg', 'Missing remote object must retain its filename');
check($lookup->calls[0] === ['test-bucket', 'media/2026/10/photo.jpg'], 'Remote lookup must use configured storage path');
$lookup->exists = true;
check($upload->uniqueFilename('photo.jpg', '.jpg', '/wordpress/uploads/2026/10') === 'photo-xyz.jpg', 'Existing remote object must change filename');
foreach ([
    ['img.jpg', '.jpg', 'img-xyz.jpg'],
    ['IMG_7690.JPG', '.JPG', 'IMG_7690-xyz.jpg'],
    ['设计图.png', '.png', '设计图-xyz.png'],
    ['a.jpg.jpg', '.jpg', 'a.jpg-xyz.jpg'],
    ['README', '', 'README-xyz'],
] as [$original, $ext, $expected]) {
    $actual = $upload->uniqueFilename($original, $ext, '/wordpress/uploads/2026/10');
    check($actual === $expected, "Suffix must be inserted before the extension of {$original}, got {$actual}");
}

$lookup->exists = false;
$lookup->fail = true;
$log = tempnam(sys_get_temp_dir(), 'oss');
ini_set('log_errors', '1');
ini_set('error_log', $log);
$filename = $upload->uniqueFilename('photo.jpg', '.jpg', '/wordpress/uploads/2026/10');
$logged = file_get_contents($log);
unlink($log);
check($filename === 'photo-xyz.jpg', 'Failed lookup must be treated as a collision instead of breaking the upload');
check(strpos($logged, 'Metadata permission denied') !== false, 'Failed lookup must be logged');
echo "PASS: 12 cases covering conditional metadata checks, storage paths, collisions, extensions and lookup errors.\n";
