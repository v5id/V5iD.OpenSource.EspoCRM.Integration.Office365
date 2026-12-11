<?php

namespace Tests\Unit;

use Espo\Modules\Office365Integration\Graph\GraphClientFactory;
use Espo\Tools\OAuth\Exceptions\TokenObtainingFailure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use PHPUnit\Framework\TestCase;

/**
 * Requires EspoCRM classes (ESPOCRM_DIR).
 */
class TokenFailureTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(TokenObtainingFailure::class)) {
            $this->markTestSkipped('Needs ESPOCRM_DIR.');
        }
    }

    private function failure(\Throwable $previous): TokenObtainingFailure
    {
        return new TokenObtainingFailure($previous->getMessage(), 0, $previous);
    }

    public function testNetworkFailureIsTransient(): void
    {
        $this->assertTrue(GraphClientFactory::isTransient($this->failure(
            new ConnectException('cURL error 6: Could not resolve host', new Request('POST', 'https://login.microsoftonline.com'))
        )));
    }

    public function testMicrosoftOutageIsTransient(): void
    {
        $this->assertTrue(GraphClientFactory::isTransient($this->failure(
            new IdentityProviderException('temporarily_unavailable', 0, [])
        )));
        $this->assertTrue(GraphClientFactory::isTransient($this->failure(
            new IdentityProviderException('server_error', 0, [])
        )));
    }

    public function testRevokedGrantRequiresReconnect(): void
    {
        $this->assertFalse(GraphClientFactory::isTransient($this->failure(
            new IdentityProviderException('invalid_grant', 0, ['error_description' => 'AADSTS50173: The provided grant has expired'])
        )));
        $this->assertFalse(GraphClientFactory::isTransient($this->failure(
            new IdentityProviderException('interaction_required', 0, [])
        )));
    }
}
