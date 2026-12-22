<?php

namespace OSS\WP;

use Exception;

class Delete
{
    private $oc;
    private $installerFiles = [];

    public function __construct($ossClient)
    {
        $this->oc = $ossClient;

        if (Config::$noLocalSaving) {
            add_filter('wp_generate_attachment_metadata', array($this, 'deleteLocalOriginImage'), 60);
        } else {
            add_filter('wp_delete_file', array($this, 'deleteRemoteFile'));
        }

        add_action('delete_attachment', array($this, 'deleteRemoteAttachment'), 10);
        add_action('oss_delete_file', array($this, 'deleteRemoteFile'), 9);
    }

    /**
     * 删除附件时，删除 OSS 上对应的文件
     *
     * @param $post_id
     */
    public function deleteRemoteAttachment($post_id)
    {
        if (get_post_meta($post_id, '_wp_attachment_context', true) === 'upgrader') {
            $this->installerFiles[] = get_attached_file($post_id, true);
            return;
        }
        if (Config::isInstallerRequest() || $this->isFileShared($post_id)) {
            return;
        }
        foreach ($this->attachmentFiles($post_id) as $file) {
            // WordPress 只对本地存在的文件触发 wp_delete_file，本地没有的文件需要在这里删除
            if (Config::$noLocalSaving || !file_exists($file)) {
                $this->deleteRemoteFile($file);
            }
        }
    }

    /**
     * 附件的所有文件：缩略图、压缩或编辑前的原图等，与 wp_delete_attachment_files 的范围一致
     * 主文件放在最后，中途失败时附件仍然可用，可以重试
     *
     * @param $post_id
     * @return array
     */
    private function attachmentFiles($post_id)
    {
        $file = get_attached_file($post_id);
        if (!$file) {
            return [];
        }
        // 读取未经过滤的元数据，图片服务会把其中的文件名改成带参数的地址
        $meta = wp_get_attachment_metadata($post_id, true) ?: [];
        $backups = get_post_meta($post_id, '_wp_attachment_backup_sizes', true) ?: [];

        $names = array_merge(array_column($meta['sizes'] ?? [], 'file'), array_column($backups, 'file'));
        foreach (['original_image', 'source_image', 'animated_video', 'animated_video_poster'] as $key) {
            empty($meta[$key]) || $names[] = $meta[$key];
        }
        $files = array_map(function ($name) use ($file) {
            return dirname($file) . '/' . $name;
        }, $names);
        $files[] = $file;
        return array_unique($files);
    }

    /**
     * 是否有其他附件使用同一个文件，例如多语言插件为每种语言创建的附件
     *
     * @param $post_id
     * @return bool
     */
    private function isFileShared($post_id)
    {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT post_id FROM $wpdb->postmeta WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d LIMIT 1",
            get_post_meta($post_id, '_wp_attached_file', true),
            $post_id
        ));
    }

    /**
     * 删除 OSS 上的单个文件
     *
     * @param $file
     * @return mixed
     */
    public function deleteRemoteFile($file)
    {
        if (Config::isInstallerRequest() || in_array($file, $this->installerFiles, true)) {
            return $file;
        }
        // wp_delete_file 也会被用来删除 uploads 之外的文件，这些文件不在 OSS 上
        if (path_is_absolute($file) && strpos($file, Config::$baseDir . '/') !== 0) {
            return $file;
        }
        $del_file = ltrim(str_replace(Config::$baseDir, Config::$storePath, $file), '/');
        try {
            $this->oc->deleteObject(Config::$bucket, $del_file);
        } catch (Exception $e) {
            // 后台操作直接报错以便重试；前台、cron 等入口只记录日志，不因 OSS 故障中断请求
            if (is_admin() || defined('REST_REQUEST')) {
                throw $e;
            }
            error_log('Aliyun OSS: failed to delete ' . $del_file . ': ' . $e->getMessage());
        }

        return $file;
    }

    /**
     * 删除本地的原图 (本地不保留文件开启时)
     * 由于缩略图等操作时依赖原图,所以原图需要在最后单独删掉
     *
     * @param $metadata
     * @return mixed
     */
    public function deleteLocalOriginImage($metadata)
    {
        self::deleteLocalFile(Config::$baseDir.'/'.$metadata['file']);
        return $metadata;
    }

    /**
     * 删除本地的文件
     *
     * @param $file
     * @return bool
     */
    public static function deleteLocalFile($file)
    {
        try {
            //文件不存在
            if (!@file_exists($file)) {
                return true;
            }
            //删除文件
            if (!@unlink($file)) {
                return false;
            }
            return true;
        } catch (Exception $ex) {
            return false;
        }
    }
}
