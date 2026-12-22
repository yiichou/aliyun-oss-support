<?php

require dirname(__DIR__) . '/src/Config.php';
require dirname(__DIR__) . '/src/Delete.php';

use OSS\WP\Config;
use OSS\WP\Delete;

function add_action($hook, $callback, $priority = 10, $arguments = 1) { $GLOBALS['hooks'][$hook] = $callback; }
function add_filter($hook, $callback, $priority = 10, $arguments = 1) { $GLOBALS['hooks'][$hook] = $callback; }
function path_is_absolute($path) { return strpos($path, '/') === 0 || preg_match('#^[a-zA-Z]:#', $path); }
function get_attached_file($id, $unfiltered = false) { return $GLOBALS['file'] ? Config::$baseDir . '/' . $GLOBALS['file'] : false; }
function get_post_meta($id, $key, $single)
{
    return ['_wp_attached_file' => $GLOBALS['file'], '_wp_attachment_backup_sizes' => $GLOBALS['backups']][$key] ?? '';
}
function wp_get_attachment_metadata($id, $unfiltered = false)
{
    check($unfiltered, 'Filtered metadata contains image service URLs instead of file names');
    return $GLOBALS['meta'];
}
function check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
class RecordingClient
{
    public $deleted = [];
    public function deleteObject($bucket, $key) { $this->deleted[] = $key; }
}
$GLOBALS['wpdb'] = new class {
    public $postmeta = 'wp_postmeta';
    public $shared = false;
    public $arguments;
    public function prepare($query, ...$arguments) { $this->arguments = $arguments; return $query; }
    public function get_var($query) { return $this->shared ? '8' : null; }
};

function deleteAttachment($noLocalSaving)
{
    Config::$noLocalSaving = $noLocalSaving;
    $GLOBALS['hooks'] = [];
    $client = new RecordingClient();
    new Delete($client);
    $GLOBALS['hooks']['delete_attachment'](7);
    // WordPress 随后删除本地存在的文件，并对每个文件触发 wp_delete_file
    foreach (glob(Config::$baseDir . '/2026/12/*') as $file) {
        isset($GLOBALS['hooks']['wp_delete_file']) && $GLOBALS['hooks']['wp_delete_file']($file);
    }
    return $client->deleted;
}

Config::$bucket = 'test-bucket';
Config::$storePath = '/media';
Config::$baseDir = sys_get_temp_dir() . '/oss-cleanup-' . bin2hex(random_bytes(6));
mkdir(Config::$baseDir . '/2026/12', 0755, true);

$file = '2026/12/photo@2x-scaled.jpg';
$backups = ['full-orig' => ['file' => 'photo@2x-before-edit.jpg'], 'thumbnail-orig' => ['file' => 'photo@2x-150x150.jpg']];
$meta = [
    'file' => $file,
    'sizes' => ['thumbnail' => ['file' => 'photo@2x-150x150.jpg'], 'medium' => ['file' => 'photo@2x-300x200.jpg']],
    'original_image' => 'photo@2x.jpg',
    'source_image' => 'photo@2x.heic',
    'animated_video' => 'photo@2x.mp4',
    'animated_video_poster' => 'photo@2x-poster.jpg',
];
$expected = array_map(function ($name) { return 'media/2026/12/photo@2x' . $name; }, [
    '-150x150.jpg', '-300x200.jpg', '-before-edit.jpg', '.jpg', '.heic', '.mp4', '-poster.jpg', '-scaled.jpg',
]);

try {
    check(deleteAttachment(true) === $expected, 'Every file must be deleted once, with the main file last');
    check(deleteAttachment(false) === $expected, 'Files that no longer exist locally must be deleted from OSS after the setting is turned off');

    $wpdb->shared = true;
    check(deleteAttachment(true) === [] && deleteAttachment(false) === [], 'Files used by another attachment must be kept');
    check($wpdb->arguments === [$file, 7], 'Shared files must be looked up by path, excluding the deleted attachment');
    $wpdb->shared = false;

    foreach ($expected as $key) {
        touch(Config::$baseDir . substr($key, strlen('media')));
    }
    $deleted = deleteAttachment(false);
    sort($deleted);
    $sorted = $expected;
    sort($sorted);
    check($deleted === $sorted, 'Files that exist locally must be deleted from OSS exactly once');

    $file = '2026/12/manual.pdf';
    $meta = false;
    $backups = '';
    check(deleteAttachment(true) === ['media/2026/12/manual.pdf'], 'Attachments without metadata must be deleted');
    $file = '';
    check(deleteAttachment(true) === [], 'Attachments without a file must not send requests');
} finally {
    array_map('unlink', glob(Config::$baseDir . '/2026/12/*'));
    rmdir(Config::$baseDir . '/2026/12');
    rmdir(Config::$baseDir . '/2026');
    rmdir(Config::$baseDir);
}
echo "PASS: 8 cases covering thumbnails, originals, backups, companions, shared files and both local-saving modes.\n";
