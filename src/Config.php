<?php

namespace OSS\WP;

use Exception;
use OSS\WP\OssClientAdapter;

class Config
{
    public static $bucket = "";
    public static $accessKeyId = "";
    public static $accessKeySecret = "";
    public static $endpoint = "";
    public static $region = "";
    public static $storePath = "/";
    public static $staticHost = "";
    public static $safeStaticHost = "";
    public static $enableImgService = false;
    public static $enableImgStyle = false;
    public static $sourceImgProtect = false;
    public static $customSeparator = "?x-oss-process=style%2F";
    public static $noLocalSaving = false;
    public static $baseDir = "";
    public static $exclude = null;
    public static $ossClient = null;
    public static $pluginPath = "aliyun-oss";
    public static $settingsUrl = "options-general.php?page=aliyun-oss";
    public static $disableUpload = false;
    public static $enableUrlAuth = false;
    public static $urlAuthMethod = "A";
    public static $urlAuthPrimaryKey = "";
    public static $urlAuthAuxKey = "";
    public static $urlAuthExpTime = 1 ;
    public static $enableUrlAuth_debug = false ;
    public static $originOptions = array(
        'bucket' => "",
        'ak' => "",
        'sk' => "",
        'region' => "oss-cn-hangzhou",
        'internal' => false,
        'vpc' => false,
        'path' => "",
        'static_url' => "",
        'img_url' => "",
        'img_service' => false,
        'img_style' => false,
        'source_img_protect' => false,
        'custom_separator' => "",
        'nolocalsaving' => false,
        'disable_upload' => false,
        'exclude' => "",
        'keep_settings' => false,
        'urlAuth' => false,
        'authMethod' => "A",
        'authPrimaryKey' => "",
        'authAuxKey' => "",
        'authExpTime' => 1,
    );


    public static function init($plugin_path = "")
    {
        $plugin_path && self::$pluginPath = plugin_basename($plugin_path);

        $options = array_merge(self::$originOptions, get_option('oss_options', array()));
        self::$bucket = $options['bucket'];
        self::$accessKeyId = $options['ak'];
        self::$accessKeySecret = $options['sk'];
        self::$endpoint = self::getEndPoint($options['region'], $options['internal']);
        self::$region = preg_replace('/^oss-/', '', $options['region']);

        if ($options['static_url']) {
            self::$staticHost = (self::isHttps() ? 'https://' : 'http://') . $options['static_url'];
        }
        self::$safeStaticHost = "https://{$options['bucket']}.{$options['region']}.aliyuncs.com";

        if ($options['img_service'] || $options['img_url']) {
            self::$enableImgService = true;
        }

        if (!empty($options['custom_separator'])) {
            self::$customSeparator = "{$options['custom_separator']}";
        }

        $wp_upload_dir = wp_upload_dir();
        self::$baseDir = $wp_upload_dir['basedir'];
        self::$storePath .= trim($options['path'], '/');
        self::$enableImgStyle = self::$enableImgService && $options['img_style'];
        self::$sourceImgProtect = self::$enableImgStyle && $options['source_img_protect'];
        self::$noLocalSaving = $options['nolocalsaving'];
        isset($options['disable_upload']) && self::$disableUpload = !!$options['disable_upload'];

        !empty($options['exclude']) && self::$exclude = $options['exclude'];
        self:: $enableUrlAuth =  $options['urlAuth'];
        self:: $urlAuthMethod =  $options['authMethod'];
        self:: $urlAuthPrimaryKey =  $options['authPrimaryKey'];
        self:: $urlAuthAuxKey =  $options['authAuxKey'];
        self:: $urlAuthExpTime =  $options['authExpTime'] ;

        if (self::$accessKeyId && self::$accessKeySecret && self::$endpoint) {
            self::$ossClient = new LazyOssClient();
        }
    }

    /**
     * 站点是否使用 https
     * 反向代理终止 TLS 且没有正确传递协议时 is_ssl() 为 false，所以同时检查站点地址
     */
    public static function isHttps(): bool
    {
        return is_ssl() || stripos(get_option('home'), 'https://') === 0;
    }

    public static function monthDir($time)
    {
        $wp_upload_dir = wp_upload_dir($time);
        return $wp_upload_dir['path'];
    }

    public static function baseUrl()
    {
        $wp_upload_dir = wp_upload_dir();
        return $wp_upload_dir['baseurl'];
    }

    public static function isInstallerRequest(): bool
    {
        return isset($_REQUEST['action']) && in_array($_REQUEST['action'], ['upload-plugin', 'upload-theme'], true);
    }

    public static function checkOssConfig($options, ?array &$report = null)
    {
        $report = ['details' => '', 'warning' => ''];
        if (empty($options['ak']) || empty($options['sk'])) {
            // 保存失败后表单不回显 Secret，首次配置时再次提交很容易漏填
            $report['warning'] = __('AccessKey and AccessKeySecret are required. AccessKeySecret is cleared after a failed save, please enter it again.', 'aliyun-oss');
            return false;
        }
        $endPoint = self::getEndPoint($options['region'], $options['internal']);
        try {
            $region = preg_replace('/^oss-/', '', $options['region']);
            $ossClient = new OssClientAdapter($options['ak'], $options['sk'], $endPoint, $region);
        } catch (Exception $e) {
            $report['details'] = __('OSS client initialization failed.', 'aliyun-oss') . "\n" . $e->getMessage();
            return false;
        }

        $prefix = trim($options['path'] ?? '', '/');
        try {
            $ossClient->validateBucketAccess($options['bucket'], $prefix === '' ? '' : $prefix . '/');
            $listing = ['status' => 'passed', 'message' => ''];
        } catch (Exception $e) {
            $listing = ['status' => 'failed', 'message' => $e->getMessage()];
        }
        try {
            $results = $ossClient->verifyWritePermissions($options['bucket']);
        } catch (Exception $e) {
            $report['details'] = __('Upload and delete verification could not be completed.', 'aliyun-oss') . "\n" . $e->getMessage();
            $listingStatus = $listing['status'] === 'passed' ? __('Passed', 'aliyun-oss') : __('Failed', 'aliyun-oss');
            $report['details'] .= "\n" . __('List objects', 'aliyun-oss') . ': ' . $listingStatus . "\n" . $listing['message'];
            return false;
        }

        $checks = [
            __('List objects', 'aliyun-oss') => $listing,
            __('Upload test object', 'aliyun-oss') => $results['upload'],
            __('Delete test object', 'aliyun-oss') => $results['delete'],
        ];
        $success = true;
        $messages = [];
        $details = [];
        foreach ($checks as $label => $result) {
            $passed = $result['status'] === 'passed';
            $success = $success && $passed;
            $status = $passed ? __('Passed', 'aliyun-oss') : __('Failed', 'aliyun-oss');
            if ($result['status'] === 'skipped') {
                $status = __('Not verified: upload failed; cleanup request succeeded.', 'aliyun-oss');
            }
            $messages[] = $label . ': ' . $status;
            if ($result['message'] !== '') {
                $details[] = $label . ":\n" . $result['message'];
            }
        }
        $message = implode(' | ', $messages);
        if ($results['delete']['status'] === 'failed') {
            $report['warning'] = sprintf(
                __('Cleanup failed. A test object may remain at oss://%s/%s. Check and remove it manually.', 'aliyun-oss'),
                $options['bucket'],
                $results['object']
            );
        }
        $report['details'] = $message;
        if ($details) {
            $report['details'] .= "\n\n" . implode("\n\n", $details);
        }
        return $success;
    }

    public static function renderValidationNotice(bool $success, string $summary, string $details = ''): void
    {
        echo '<div class="notice inline is-dismissible '. ($success ? 'notice-success' : 'notice-error') .'"><p>'.
            nl2br(esc_html($summary)) .'</p>';
        if ($details !== '') {
            echo '<details><summary>'. esc_html(__('View details', 'aliyun-oss')) .'</summary><pre style="white-space: pre-wrap; overflow-wrap: anywhere;">'.
                esc_html($details) .'</pre></details>';
        }
        echo '</div>';
    }

    private static function getEndPoint($region, $internal)
    {
        $suffix = $internal ? '-internal.aliyuncs.com' : '.aliyuncs.com';
        return $region . $suffix;
    }
}
