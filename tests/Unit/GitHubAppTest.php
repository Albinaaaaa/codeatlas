<?php

namespace Tests\Unit;

use App\GitHub\GitHubApp;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\ConfiguresGitHub;
use Tests\TestCase;

class GitHubAppTest extends TestCase
{
    use ConfiguresGitHub;

    public function test_scoped_token_uses_a_valid_short_lived_app_jwt(): void
    {
        $this->freezeTime();
        Http::fake(['https://api.github.com/app/installations/42/access_tokens' => Http::response([
            'token' => 'temporary', 'expires_at' => now()->addHour()->toIso8601String(),
        ])]);
        $this->assertSame('temporary', (new GitHubApp)->installationToken(42, 12, 13));
        Http::assertSent(function (Request $request) {
            $this->assertSame('POST', $request->method());
            $this->assertSame([12, 13], $request['repository_ids']);
            $this->assertSame(['contents' => 'read', 'metadata' => 'read'], $request['permissions']);
            [$header,$payload,$signature] = explode('.', substr($request->header('Authorization')[0], 7));
            $decode = fn ($part) => base64_decode(strtr($part, '-_', '+/'));
            $this->assertSame('RS256', json_decode($decode($header))->alg);
            $this->assertSame(1, openssl_verify("$header.$payload", $decode($signature), $this->publicKey, OPENSSL_ALGO_SHA256));
            $this->assertSame(['iat' => now()->timestamp - 60, 'exp' => now()->timestamp + 540, 'iss' => 'test-client'], json_decode($decode($payload), true));

            return true;
        });
    }

    public function test_expired_installation_token_is_rejected(): void
    {
        Http::fake(['*' => Http::response(['token' => 'expired', 'expires_at' => now()->subMinute()->toIso8601String()])]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid installation token response.');
        (new GitHubApp)->installationToken(42, 12);
    }

    public function test_invalid_private_key_disables_integration(): void
    {
        file_put_contents($this->path, 'invalid');
        $app = new GitHubApp;
        $this->assertFalse($app->available());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('GitHub signing unavailable.');
        $app->jwt();
    }

    public function test_branch_discovery_never_follows_external_links_or_returns_a_truncated_list(): void
    {
        Http::fake(['https://api.github.com/repos/alice/demo/branches*' => Http::response(
            [['name' => 'main']], 200, ['Link' => '<https://example.org/next>; rel="next"']
        )]);
        try {
            (new GitHubApp)->branches('temporary', 'alice', 'demo');
            $this->fail('An incomplete list should be rejected.');
        } catch (RuntimeException $error) {
            $this->assertSame(413, $error->getCode());
        }
        Http::assertSentCount(20);
    }

    public function test_repository_discovery_rejects_incomplete_pages(): void
    {
        Http::fake(['*' => Http::response(['total_count' => 2, 'repositories' => []])]);
        $this->expectException(RuntimeException::class);
        (new GitHubApp)->repositories('temporary', ['id' => 10, 'login' => 'alice', 'type' => 'User']);
    }
}
