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
        if ($file = getenv('ACLI_ACCESS_TOKEN_FILE')) {
            // File token takes priority — skip device token refresh to avoid
            // burning refresh token rotations for a token nothing uses.
            if (!file_exists($file)) {
                throw new AcquiaCliException('Access token file not found at {file}', ['file' => $file]);
            }
            $this->accessToken = new AccessToken(['access_token' => trim(file_get_contents($file), "\"\n")]);
        } elseif ($this->deviceTokenRefresher !== null) {
            $result = $this->deviceTokenRefresher->getValidAccessToken();
            if ($result->accessToken === null) {
                if ($result->serverUnreachable) {
                    throw new AcquiaCliException("Couldn't reach the authorization server to refresh your session. Your credentials are unchanged — check your connection and try again.");
                }
                throw new AcquiaCliException('Device token session expired. Run acli auth:login to re-authenticate.');
            }
            $this->accessToken = new AccessToken(['access_token' => $result->accessToken]);
        }
        return $this->provider->getAuthenticatedRequest(
            $verb,
            $this->getBaseUri() . $path,
            $this->accessToken
        );
    }

    /**
     * Whether this connector relies on a device code session that has ended.
     *
     * An unreachable authorization server is not an ended session: the stored
     * credentials may still be good, so signing in again would be wasted.
     */
    public function hasEndedDeviceSession(): bool
    {
        if ($this->deviceTokenRefresher === null || getenv('ACLI_ACCESS_TOKEN_FILE')) {
            return false;
        }
        $result = $this->deviceTokenRefresher->getValidAccessToken();
        return $result->accessToken === null && !$result->serverUnreachable;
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
