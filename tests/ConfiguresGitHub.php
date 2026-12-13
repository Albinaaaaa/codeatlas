<?php

namespace Tests;

use Illuminate\Support\Facades\Http;

trait ConfiguresGitHub
{
    private string $path;

    private string $publicKey;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $config = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        $options = is_file($config) ? ['config' => $config] : [];
        $key = openssl_pkey_new($options);
        $this->publicKey = openssl_pkey_get_details($key)['key'];
        $this->path = tempnam(sys_get_temp_dir(), 'atlas');
        openssl_pkey_export_to_file($key, $this->path, null, $options);
        config(['services.github' => [
            'id' => '123', 'slug' => 'atlas-test', 'client_id' => 'test-client', 'client_secret' => 'secret-marker',
            'private_key_path' => $this->path, 'callback_url' => route('github.callback'),
        ]]);
    }

    protected function tearDown(): void
    {
        if (isset($this->path)) {
            unlink($this->path);
        }
        parent::tearDown();
    }
}
