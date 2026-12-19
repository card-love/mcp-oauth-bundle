<?php

declare(strict_types=1);

namespace Omouren\McpOauthBundle\Tests\Functional;

use League\Bundle\OAuth2ServerBundle\Manager\ClientManagerInterface;
use Omouren\McpOauthBundle\Cimd\ClientIdMetadataDocument;
use Omouren\McpOauthBundle\EventListener\CimdRequestListener;
use Omouren\McpOauthBundle\EventListener\LoginRedirectListener;
use Omouren\McpOauthBundle\OAuth\LeagueClientSynchronizer;
use Omouren\McpOauthBundle\Tests\Fixtures\TestKernel;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\SecurityBundle\EventListener\FirewallListener;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelEvents;

final class CimdClientCreationTest extends WebTestCase
{
    private const CLIENT_ID = 'https://claude.ai/oauth/client-metadata.json';

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    protected function tearDown(): void
    {
        $this->cache()->deleteItem(self::cacheKey());
        parent::tearDown();
    }

    public function testAnonymousAuthorizeIsSentToLoginWithoutCreatingAClient(): void
    {
        $client = self::createClient();
        $this->seedMetadataDocument();

        $client->request('GET', '/oauth2/authorize?'.http_build_query(['resource' => 'https://mcp.example.test/_mcp', 'client_id' => self::CLIENT_ID]));

        self::assertResponseRedirects();
        self::assertStringStartsWith('/login?', (string) $client->getResponse()->headers->get('Location'));
        self::assertNull($this->clientManager()->find(LeagueClientSynchronizer::hashClientId(self::CLIENT_ID)));
    }

    public function testTokenRejectsAnUnknownCimdClientWithoutCreatingIt(): void
    {
        $client = self::createClient();
        $this->seedMetadataDocument();

        $client->request('POST', '/oauth2/token', ['grant_type' => 'authorization_code', 'resource' => 'https://mcp.example.test/_mcp', 'client_id' => self::CLIENT_ID]);

        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('invalid_client', (string) $client->getResponse()->getContent());
        self::assertNull($this->clientManager()->find(LeagueClientSynchronizer::hashClientId(self::CLIENT_ID)));
    }

    public function testRunsAfterTheFirewallAndTheLoginRedirect(): void
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        $priorities = [];
        foreach ($dispatcher->getListeners(KernelEvents::REQUEST) as $listener) {
            $service = \is_array($listener) ? $listener[0] : $listener;
            if (\is_object($service)) {
                $priorities[$service::class] = $dispatcher->getListenerPriority(KernelEvents::REQUEST, $listener);
            }
        }

        self::assertLessThan($priorities[FirewallListener::class], $priorities[LoginRedirectListener::class]);
        self::assertLessThan($priorities[LoginRedirectListener::class], $priorities[CimdRequestListener::class]);
    }

    private function seedMetadataDocument(): void
    {
        $cache = $this->cache();
        $item = $cache->getItem(self::cacheKey());
        $item->set(new ClientIdMetadataDocument(self::CLIENT_ID, 'Claude', ['https://claude.ai/api/mcp/auth_callback']));
        $cache->save($item);
    }

    private static function cacheKey(): string
    {
        return 'mcp_oauth_cimd_'.hash('sha256', self::CLIENT_ID);
    }

    private function cache(): CacheItemPoolInterface
    {
        $cache = self::getContainer()->get('cache.app');
        \assert($cache instanceof CacheItemPoolInterface);

        return $cache;
    }

    private function clientManager(): ClientManagerInterface
    {
        $clientManager = self::getContainer()->get(ClientManagerInterface::class);
        \assert($clientManager instanceof ClientManagerInterface);

        return $clientManager;
    }
}
