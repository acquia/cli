<?php

declare(strict_types=1);

namespace Acquia\Cli\CloudApi;

use Acquia\Cli\Exception\AcquiaCliException;
use AcquiaCloudApi\Connector\Connector;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\GenericProvider;
use League\OAuth2\Client\Token\AccessToken;
use Psr\Http\Message\RequestInterface;

class AccessTokenConnector extends Connector
{
    /**
     * @var \League\OAuth2\Client\Provider\GenericProvider
     */
    protected AbstractProvider $provider;

    /**
     * @param array<string> $config
     */
    public function __construct(
        array $config,
        ?string $baseUri = null,
        ?string $urlAccessToken = null,
        private ?DeviceTokenRefresher $deviceTokenRefresher = null,
    ) {
        $this->accessToken = new AccessToken(['access_token' => $config['access_token']]);
        parent::__construct($config, $baseUri, $urlAccessToken);
    }

    public function createRequest(string $verb, string $path): RequestInterface
    {
        if ($this->deviceTokenRefresher !== null) {
            // An explicit user credential always wins over an IDE-injected
            // ACLI_ACCESS_TOKEN_FILE (CLI-1979). The IDE token lacks the
            // organization:<uuid> scope federated-auth orgs require, so
            // letting it preempt the device token causes every call to 403.
            $result = $this->deviceTokenRefresher->getValidAccessToken();
            if ($result->accessToken === null) {
                if ($result->serverUnreachable) {
                    throw new AcquiaCliException("Couldn't reach the authorization server to refresh your session. Your credentials are unchanged — check your connection and try again.");
                }
                throw new AcquiaCliException('Device token session expired. Run acli auth:login to re-authenticate.');
            }
            $this->accessToken = new AccessToken(['access_token' => $result->accessToken]);
        } elseif ($file = getenv('ACLI_ACCESS_TOKEN_FILE')) {
            // Ambient platform token, a credential of last resort used only
            // when the user has not configured one of their own.
            if (!file_exists($file)) {
                throw new AcquiaCliException('Access token file not found at {file}', ['file' => $file]);
            }
            $this->accessToken = new AccessToken(['access_token' => trim(file_get_contents($file), "\"\n")]);
        }
        return $this->provider->getAuthenticatedRequest(
            $verb,
            $this->getBaseUri() . $path,
            $this->accessToken
        );
    }

    public function setProvider(
        GenericProvider $provider
    ): void {
        $this->provider = $provider;
    }

    public function getAccessToken(): AccessToken
    {
        return $this->accessToken;
    }
}
