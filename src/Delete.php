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
        if (!Config::$noLocalSaving || Config::isInstallerRequest()) {
            return;
        }
        $file = get_attached_file($post_id);
        $this->deleteRemoteFile($file);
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
        if (false === strpos($file, '@')) {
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
