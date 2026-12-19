<?php

declare(strict_types=1);

namespace Omouren\McpOauthBundle\Tests\Unit\EventListener;

use Omouren\McpOauthBundle\Cimd\ClientIdMetadataResolver;
use Omouren\McpOauthBundle\EventListener\CimdRequestListener;
use Omouren\McpOauthBundle\McpOauthSettings;
use Omouren\McpOauthBundle\OAuth\CanonicalResourceUri;
use Omouren\McpOauthBundle\OAuth\IssuerResolver;
use Omouren\McpOauthBundle\OAuth\LeagueClientSynchronizer;
use Omouren\McpOauthBundle\OAuth\McpRequestGuard;
use Omouren\McpOauthBundle\Tests\Fixtures\InMemoryClientManager;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class CimdRequestListenerTest extends TestCase
{
    private const URL = 'https://claude.ai/oauth/client-metadata.json';

    private MockHttpClient $http;
    private InMemoryClientManager $clients;

    public function testRewritesHttpsClientIdAndStoresTheClientOnMcpAuthorizeWithAUser(): void
    {
        $request = Request::create('https://mcp.example.test/oauth2/authorize', 'GET', [
            'scope' => 'mcp',
            'client_id' => self::URL,
        ]);
        $event = $this->event($request);
        $this->listener(self::URL)->__invoke($event);

        self::assertNull($event->getResponse());
        self::assertSame(LeagueClientSynchronizer::hashClientId(self::URL), $request->query->get('client_id'));
        self::assertSame(self::URL, $request->attributes->get('mcp_oauth.original_client_id'));
        self::assertSame('Claude', $request->attributes->get('mcp_oauth.client_name'));
        self::assertSame('Claude', $this->clients->find(LeagueClientSynchronizer::hashClientId(self::URL))?->getName());
    }

    public function testLeavesAnonymousMcpAuthorizeAloneWithoutFetchingOrStoring(): void
    {
        $request = Request::create('https://mcp.example.test/oauth2/authorize', 'GET', [
            'scope' => 'mcp',
            'client_id' => self::URL,
        ]);
        $event = $this->event($request);
        $this->listener(self::URL, authenticated: false)->__invoke($event);

        self::assertNull($event->getResponse());
        self::assertSame(self::URL, $request->query->get('client_id'));
        self::assertSame(0, $this->http->getRequestsCount());
        self::assertSame([], $this->clients->list(null));
    }

    public function testRejectsTokenRequestForAnUnknownCimdClientWithoutFetchingOrStoring(): void
    {
        $request = Request::create('https://mcp.example.test/oauth2/token', 'POST', [
            'grant_type' => 'authorization_code',
            'scope' => 'mcp',
            'client_id' => self::URL,
        ]);
        $event = $this->event($request);
        $this->listener(self::URL, authenticated: false)->__invoke($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('invalid_client', (string) $response->getContent());
        self::assertSame(0, $this->http->getRequestsCount());
        self::assertSame([], $this->clients->list(null));
    }

    public function testMapsTokenRequestToAStoredCimdClient(): void
    {
        $request = Request::create('https://mcp.example.test/oauth2/token', 'POST', [
            'grant_type' => 'authorization_code',
            'scope' => 'mcp',
            'client_id' => self::URL,
        ]);
        $event = $this->event($request);
        $listener = $this->listener(self::URL, authenticated: false);
        $stored = new Client('Stored', LeagueClientSynchronizer::hashClientId(self::URL), null);
        $this->clients->save($stored);

        $listener->__invoke($event);

        self::assertNull($event->getResponse());
        self::assertSame(LeagueClientSynchronizer::hashClientId(self::URL), $request->request->get('client_id'));
        self::assertSame([$stored], $this->clients->list(null));
        self::assertSame('Stored', $stored->getName());
    }

    public function testIgnoresOpaqueClientId(): void
    {
        $request = Request::create('https://mcp.example.test/oauth2/authorize', 'GET', [
            'scope' => 'mcp',
            'client_id' => 'already-registered',
        ]);
        $this->listener('https://claude.ai/oauth/client-metadata.json')->__invoke($this->event($request));

        self::assertSame('already-registered', $request->query->get('client_id'));
    }

    private function listener(string $metadataUrl, bool $authenticated = true): CimdRequestListener
    {
        $settings = $this->settings();
        $canonical = new CanonicalResourceUri();
        $guard = new McpRequestGuard($settings, new IssuerResolver($settings, $canonical), $canonical);
        $this->http = new MockHttpClient([
            new MockResponse(json_encode([
                'client_id' => $metadataUrl,
                'client_name' => 'Claude',
                'redirect_uris' => ['https://claude.ai/callback'],
            ], \JSON_THROW_ON_ERROR)),
        ]);
        $resolver = new ClientIdMetadataResolver($this->http, new ArrayAdapter(), $settings);
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($authenticated ? $this->createMock(UserInterface::class) : null);
        $this->clients = new InMemoryClientManager();

        return new CimdRequestListener($settings, $resolver, $guard, $security, new LeagueClientSynchronizer($settings, $this->clients));
    }

    private function event(Request $request): RequestEvent
    {
        return new RequestEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );
    }

    private function settings(): McpOauthSettings
    {
        return new McpOauthSettings(
            resourcePaths: ['/_mcp'],
            authorizationPrefix: '/oauth2',
            scopes: ['mcp'],
            loginRoute: 'app_login',
            redirectQueryParam: '_target_path',
            consent: 'page',
            cimdEnabled: true,
            trustedDomains: ['claude.ai'],
            dcrEnabled: true,
            resourceIndicators: true,
            issuerIdentification: true,
            publicBaseUrl: 'https://mcp.example.test',
        );
    }
}
