<?php

// 加载真实的插件入口，模拟既不触发 admin_init 也不触发 rest_api_init 的请求（前台表单、XML-RPC、WP-CLI、cron）
namespace OSS\WP {
    class OssClientAdapter
    {
        public static $created = 0;
        public static $calls = [];
        public static $fail = false;

        public function __construct($key, $secret, $endpoint, $region)
        {
            self::$created++;
        }

        public function multiuploadFile($bucket, $object, $file, $headers) { $this->record('PUT', $object); }
        public function deleteObject($bucket, $object) { $this->record('DELETE', $object); }

        private function record($method, $object)
        {
            if (self::$fail) {
                throw new \RuntimeException('OSS unavailable');
            }
            self::$calls[] = $method . ' ' . $object;
        }
    }
}

namespace {
    use OSS\WP\Config;
    use OSS\WP\OssClientAdapter;

    $GLOBALS['options'] = [
        'home' => 'http://example.com',
        'oss_options' => [
            'ak' => 'key', 'sk' => 'secret', 'bucket' => 'test-bucket', 'region' => 'oss-cn-shanghai',
            'path' => 'media', 'static_url' => 'cdn.example.com', 'img_service' => false,
        ],
    ];
    $GLOBALS['ssl'] = false;
    $GLOBALS['admin'] = false;
    $GLOBALS['hooks'] = [];

    function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
    function is_ssl() { return $GLOBALS['ssl']; }
    function is_admin() { return $GLOBALS['admin']; }
    function plugin_basename($path) { return basename($path); }
    function path_is_absolute($path) { return strpos($path, '/') === 0; }
    function wp_upload_dir() { return ['basedir' => '/wordpress/uploads', 'baseurl' => 'http://example.com/uploads']; }
    function wp_get_upload_dir() { return wp_upload_dir(); }
    function add_filter($hook, $callback, $priority = 10, $arguments = 1) { $GLOBALS['hooks'][$hook][] = $callback; }
    function add_action($hook, $callback, $priority = 10, $arguments = 1) { add_filter($hook, $callback); }
    function run($hook, $value)
    {
        foreach ($GLOBALS['hooks'][$hook] ?? [] as $callback) {
            $value = $callback($value);
        }
        return $value;
    }
    function check($condition, $message)
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    // 前台访客上传：有 $_FILES，没有登录用户
    $_FILES = ['file' => ['name' => 'photo.jpg']];
    require dirname(__DIR__) . '/aliyun-oss.php';
    check(OssClientAdapter::$created === 0, 'Requests that never touch OSS must not create a client');

    $upload = ['file' => '/wordpress/uploads/photo.jpg', 'type' => 'image/jpeg'];
    check(run('wp_handle_upload', $upload) === $upload, 'Upload result must be preserved');
    check(OssClientAdapter::$calls === ['PUT media/photo.jpg'], 'Uploads must reach OSS exactly once from any entry point');

    OssClientAdapter::$calls = [];
    check(run('wp_delete_file', '/wordpress/uploads/photo.jpg') === '/wordpress/uploads/photo.jpg', 'Local path must be preserved');
    check(OssClientAdapter::$calls === ['DELETE media/photo.jpg'], 'Deletions must reach OSS exactly once from any entry point');
    check(OssClientAdapter::$created === 1, 'The client must be reused');

    OssClientAdapter::$calls = [];
    foreach (['/tmp/photo.jpg', '/wordpress/uploads-backup/photo.jpg'] as $outside) {
        check(run('wp_delete_file', $outside) === $outside, 'Local path must be preserved');
    }
    check(OssClientAdapter::$calls === [], 'Files outside uploads must not be deleted from OSS');

    OssClientAdapter::$fail = true;
    $failed = run('wp_handle_upload', $upload);
    check($failed['error'] === 'OSS unavailable', 'Upload failures must be reported');
    $log = tempnam(sys_get_temp_dir(), 'oss');
    ini_set('log_errors', '1');
    ini_set('error_log', $log);
    run('wp_delete_file', '/wordpress/uploads/photo.jpg');
    $logged = file_get_contents($log);
    unlink($log);
    check(strpos($logged, 'failed to delete media/photo.jpg: OSS unavailable') !== false, 'Failed deletion must be logged');
    $GLOBALS['admin'] = true;
    try {
        run('wp_delete_file', '/wordpress/uploads/photo.jpg');
        $thrown = false;
    } catch (RuntimeException $e) {
        $thrown = true;
    }
    check($thrown, 'Failed deletion must still be reported in the admin');

    foreach ([
        [false, 'http://example.com', 'http://cdn.example.com'],
        [false, 'https://example.com', 'https://cdn.example.com'],
        [true, 'http://example.com', 'https://cdn.example.com'],
    ] as [$ssl, $home, $expected]) {
        $GLOBALS['ssl'] = $ssl;
        $GLOBALS['options']['home'] = $home;
        Config::init();
        check(Config::$staticHost === $expected, 'Wrong attachment URL scheme for ' . $home);
    }

    Config::$ossClient = null;
    $GLOBALS['options']['oss_options']['ak'] = '';
    Config::init();
    check(Config::$ossClient === null, 'Unconfigured plugin must not provide a client');
    echo "PASS: 11 cases covering upload and deletion from any entry point, lazy client creation, failures and URL schemes.\n";
}
