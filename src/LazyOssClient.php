<?php

namespace OSS\WP;

/**
 * 首次真正访问 OSS 时才创建 client
 * 上传/删除的钩子在所有请求中都会注册，这样普通页面请求不需要加载 SDK
 */
class LazyOssClient
{
    private $client;

    public function __call($method, $arguments)
    {
        if (!$this->client) {
            $this->client = new OssClientAdapter(Config::$accessKeyId, Config::$accessKeySecret, Config::$endpoint, Config::$region);
        }
        return $this->client->$method(...$arguments);
    }
}
