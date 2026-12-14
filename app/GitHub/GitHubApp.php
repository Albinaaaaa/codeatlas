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

    /** @return array<string,mixed> Server-only authorization data. */
    public function discover(#[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier): array
    {
        $started = now()->timestamp;
        $exchange = $this->request('/login/oauth/access_token', null, [
            'client_id' => config('services.github.client_id'),
            'client_secret' => config('services.github.client_secret'),
            'redirect_uri' => config('services.github.callback_url'),
            'code' => $code,
            'code_verifier' => $verifier,
        ]);
        $token = $exchange['access_token'] ?? null;
        $lifetime = array_key_exists('expires_in', $exchange) ? $exchange['expires_in'] : 600;
        if (isset($exchange['error']) || ! is_string($token) || ! preg_match('/^[!-~]+$/D', $token)
            || ! is_int($lifetime) || $lifetime <= 0) {
            throw new RuntimeException('GitHub authorization failed.');
        }

        $user = $this->request('/user', $token);
        if (! is_string($user['login'] ?? null) || $user['login'] === '' || ! is_int($user['id'] ?? null) || $user['id'] < 1) {
            throw new RuntimeException('Invalid GitHub identity.');
        }

        return [
            'login' => $user['login'], 'user_id' => $user['id'], 'token' => $token,
            'expires_at' => $started + min(600, $lifetime),
            'installations' => $this->installations($token),
        ];
    }

    /** @return list<array{id:int,login:string,type:string}> */
    public function installations(#[SensitiveParameter] string $token, ?float $deadline = null): array
    {
        $installations = [];
        $seen = 0;
        for ($page = 1; $page <= 100; $page++) {
            $data = $this->request("/user/installations?per_page=100&page={$page}", $token, deadline: $deadline);
            $items = $data['installations'] ?? null;
            if (! is_array($items) || ! array_is_list($items) || ! is_int($data['total_count'] ?? null) || $data['total_count'] < 0) {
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
                return array_values($installations);
            }
            if ($items === []) {
                break;
            }
        }

        throw new RuntimeException('Incomplete GitHub installation list.');
    }

    /**
     * @param  array{id:int,login:string,type:string}  $installation
     * @return list<array{id:int,owner:string,name:string,full_name:string,visibility:string,default_branch:?string}>
     */
    public function repositories(#[SensitiveParameter] string $token, array $installation, ?int $wanted = null, ?float $deadline = null): array
    {
        $repositories = [];
        $seen = 0;
        for ($page = 1; $page <= 20; $page++) {
            $data = $this->request("/user/installations/{$installation['id']}/repositories?per_page=100&page={$page}", $token, deadline: $deadline);
            $items = $data['repositories'] ?? null;
            if (! is_array($items) || ! array_is_list($items) || ! is_int($data['total_count'] ?? null)
                || $data['total_count'] < 0 || count($items) > 100) {
                throw new RuntimeException('Invalid GitHub repository page.');
            }
            foreach ($items as $item) {
                $owner = $item['owner']['login'] ?? null;
                $name = $item['name'] ?? null;
                $default = $item['default_branch'] ?? null;
                if (! is_int($item['id'] ?? null) || $item['id'] < 1
                    || ! is_string($owner) || ! preg_match('/^[a-z0-9_-]+$/iD', $owner)
                    || ! is_string($name) || ! preg_match('/^(?!\.{1,2}$)[a-z0-9_.-]+$/iD', $name)
                    || ($item['full_name'] ?? null) !== $owner.'/'.$name
                    || ! in_array($item['visibility'] ?? null, ['public', 'private', 'internal'], true)
                    || ($default !== null && ! is_string($default))) {
                    throw new RuntimeException('Invalid GitHub repository.');
                }
                if (strcasecmp($owner, $installation['login']) !== 0 || ($item['permissions']['pull'] ?? true) !== true
                    || ($wanted !== null && $item['id'] !== $wanted)) {
                    continue;
                }
                $repositories[$item['id']] = [
                    'id' => $item['id'], 'owner' => $owner, 'name' => $name, 'full_name' => $item['full_name'],
                    'visibility' => $item['visibility'], 'default_branch' => $default,
                ];
            }
            $seen += count($items);
            if ($seen >= $data['total_count'] || ($wanted !== null && $repositories !== [])) {
                return array_values($repositories);
            }
            if ($items === []) {
                throw new RuntimeException('Incomplete GitHub repository page.');
            }
        }

        throw new RuntimeException('Repository limit exceeded.', 413);
    }

    /** @return list<string> */
    public function branches(#[SensitiveParameter] string $token, string $owner, string $name): array
    {
        $path = '/repos/'.rawurlencode($owner).'/'.rawurlencode($name).'/branches';
        $branches = [];
        for ($page = 1; $page <= 20; $page++) {
            try {
                $items = $this->request($path."?per_page=100&page={$page}", $token, next: $next);
            } catch (RuntimeException $e) {
                if ($e->getCode() === 409 && $page === 1) {
                    return [];
                }
                throw $e;
            }
            if (! array_is_list($items) || count($items) > 100) {
                throw new RuntimeException('Invalid GitHub branch page.');
            }
            foreach ($items as $item) {
                if (! is_string($item['name'] ?? null) || $item['name'] === '') {
                    throw new RuntimeException('Invalid GitHub branch.');
                }
                $branches[] = $item['name'];
            }
            if (! $next) {
                return array_values(array_unique($branches));
            }
        }

        throw new RuntimeException('Branch limit exceeded.', 413);
    }

    public function resolve(#[SensitiveParameter] string $token, string $owner, string $name, string $branch, ?float $deadline = null): string
    {
        $path = '/repos/'.rawurlencode($owner).'/'.rawurlencode($name).'/branches/'.rawurlencode($branch);
        $data = $this->request($path, $token, deadline: $deadline);
        $sha = $data['commit']['sha'] ?? null;
        if (($data['name'] ?? null) !== $branch || ! is_string($sha) || ! preg_match('/^[0-9a-f]{40}$/D', $sha)) {
            throw new RuntimeException('Invalid GitHub branch head.');
        }

        return $sha;
    }

    /**
     * @param  array<string,mixed>|null  $body
     *
     * @param-out bool $next
     *
     * @return array<array-key,mixed>
     */
    private function request(string $path, #[SensitiveParameter] ?string $token, #[SensitiveParameter] ?array $body = null, ?bool &$next = null, ?float $deadline = null): array
    {
        $timeout = $deadline === null ? 10 : GitHubArchive::remaining($deadline);
        $client = Http::connectTimeout(min(3, $timeout))->timeout(min(10, $timeout))->withoutRedirecting()->withUserAgent('CodeAtlas');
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
            $status = $response->status();
            if ($status === 403 && ($response->header('X-RateLimit-Remaining') === '0' || $response->header('Retry-After') !== '')) {
                $status = 429;
            }
            throw new RuntimeException('GitHub request failed.', $status);
        }

        $next = str_contains($response->header('Link'), 'rel="next"');

        return $response->json();
    }
}
