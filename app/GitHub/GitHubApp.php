<?php

namespace App\GitHub;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;
use RuntimeException;
use SensitiveParameter;

final class GitHubApp
{
    public function available(): bool
    {
        return filter_var(config('services.github.id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
            && preg_match('/^[a-z0-9-]+$/iD', (string) config('services.github.slug'))
            && filled(config('services.github.client_id'))
            && filled(config('services.github.client_secret'))
            && config('services.github.callback_url') === route('github.callback')
            && $this->privateKey() !== null;
    }

    private function privateKey(): ?OpenSSLAsymmetricKey
    {
        $path = config('services.github.private_key_path');
        if (! is_string($path) || ! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $pem = @file_get_contents($path);
        $key = $pem ? @openssl_pkey_get_private($pem) : false;

        return $key && (openssl_pkey_get_details($key)['type'] ?? null) === OPENSSL_KEYTYPE_RSA ? $key : null;
    }

    public function jwt(): string
    {
        $key = $this->privateKey();
        $now = now()->timestamp;
        $header = self::encode('{"alg":"RS256","typ":"JWT"}');
        $claims = self::encode(json_encode([
            'iat' => $now - 60,
            'exp' => $now + 540,
            'iss' => config('services.github.client_id'),
        ], JSON_THROW_ON_ERROR));
        $data = $header.'.'.$claims;
        if (! $key || ! @openssl_sign($data, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('GitHub signing unavailable.');
        }

        return $data.'.'.self::encode($signature);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public function installationToken(int $installationId, int $repositoryId, int ...$additionalIds): string
    {
        $repositoryIds = [$repositoryId, ...array_values($additionalIds)];
        if ($installationId < 1 || count($repositoryIds) > 500 || min($repositoryIds) < 1) {
            throw new RuntimeException('Invalid installation scope.');
        }

        $data = $this->request("/app/installations/{$installationId}/access_tokens", $this->jwt(), [
            'repository_ids' => $repositoryIds,
            'permissions' => ['contents' => 'read', 'metadata' => 'read'],
        ]);
        if (! is_string($data['expires_at'] ?? null) || strtotime($data['expires_at']) <= now()->timestamp + 60
            || ! is_string($data['token'] ?? null) || $data['token'] === '') {
            throw new RuntimeException('Invalid installation token response.');
        }

        return $data['token'];
    }

    public function authorizeUrl(string $state, #[SensitiveParameter] string $verifier): string
    {
        return 'https://github.com/login/oauth/authorize?'.http_build_query([
            'client_id' => config('services.github.client_id'),
            'redirect_uri' => config('services.github.callback_url'),
            'state' => $state,
            'code_challenge' => self::encode(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ]);
    }

    /** @return array{login:string,installations:list<array{id:int,login:string,type:string}>} */
    public function discover(#[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier): array
    {
        $exchange = $this->request('/login/oauth/access_token', null, [
            'client_id' => config('services.github.client_id'),
            'client_secret' => config('services.github.client_secret'),
            'redirect_uri' => config('services.github.callback_url'),
            'code' => $code,
            'code_verifier' => $verifier,
        ]);
        $token = $exchange['access_token'] ?? null;
        if (isset($exchange['error']) || ! is_string($token) || $token === '' || ($exchange['expires_in'] ?? 1) <= 0) {
            throw new RuntimeException('GitHub authorization failed.');
        }

        $login = $this->request('/user', $token)['login'] ?? null;
        if (! is_string($login) || $login === '') {
            throw new RuntimeException('Invalid GitHub identity.');
        }

        $installations = [];
        $seen = 0;
        for ($page = 1; $page <= 100; $page++) {
            $data = $this->request("/user/installations?per_page=100&page={$page}", $token);
            $items = $data['installations'] ?? null;
            if (! is_array($items) || ! is_int($data['total_count'] ?? null)) {
                break;
            }
            foreach ($items as $item) {
                $account = $item['account'] ?? null;
                if (($item['app_id'] ?? null) === (int) config('services.github.id')
                    && ! isset($item['suspended_at']) && is_int($item['id'] ?? null)
                    && is_string($account['login'] ?? null)
                    && in_array($account['type'] ?? null, ['User', 'Organization'], true)) {
                    $installations[$item['id']] = ['id' => $item['id'], 'login' => $account['login'], 'type' => $account['type']];
                }
            }
            $seen += count($items);
            if ($seen >= $data['total_count']) {
                return ['login' => $login, 'installations' => array_values($installations)];
            }
            if ($items === []) {
                break;
            }
        }

        throw new RuntimeException('Incomplete GitHub installation list.');
    }

    /**
     * @param  array<string,mixed>|null  $body
     * @return array<string,mixed>
     */
    private function request(string $path, #[SensitiveParameter] ?string $token, #[SensitiveParameter] ?array $body = null): array
    {
        $client = Http::connectTimeout(3)->timeout(10)->withoutRedirecting()->withUserAgent('CodeAtlas');
        try {
            if ($token === null) {
                $response = $client->acceptJson()->asForm()->post('https://github.com'.$path, $body);
            } else {
                $client->baseUrl('https://api.github.com')->accept('application/vnd.github+json')
                    ->withHeader('X-GitHub-Api-Version', '2026-03-10')->withToken($token);
                $response = $body === null ? $client->get($path) : $client->post($path, $body);
            }
        } catch (ConnectionException) {
            throw new RuntimeException('GitHub unavailable.');
        }

        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException('GitHub request failed.', $response->status());
        }

        return $response->json();
    }
}
