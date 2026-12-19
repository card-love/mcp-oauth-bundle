<?php

declare(strict_types=1);

namespace Omouren\McpOauthBundle\EventListener;

use Omouren\McpOauthBundle\Cimd\CimdException;
use Omouren\McpOauthBundle\Cimd\ClientIdMetadataResolver;
use Omouren\McpOauthBundle\McpOauthSettings;
use Omouren\McpOauthBundle\OAuth\LeagueClientSynchronizer;
use Omouren\McpOauthBundle\OAuth\McpRequestGuard;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * CIMD: rewrite an HTTPS URL `client_id` before League sees it (identifier column is VARCHAR(32)).
 *
 * @see https://datatracker.ietf.org/doc/html/draft-ietf-oauth-client-id-metadata-document-00
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 6)]
final readonly class CimdRequestListener
{
    public function __construct(
        private McpOauthSettings $settings,
        private ClientIdMetadataResolver $resolver,
        private McpRequestGuard $mcpRequestGuard,
        private Security $security,
        private ?LeagueClientSynchronizer $clientSynchronizer = null,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->settings->cimdEnabled) {
            return;
        }

        $request = $event->getRequest();
        $authorize = $this->mcpRequestGuard->isMcpAuthorize($request);
        if (!$authorize && !$this->mcpRequestGuard->isMcpToken($request)) {
            return;
        }

        $clientId = $this->clientId($request);
        if (null === $clientId || !str_starts_with($clientId, 'https://')) {
            return;
        }

        if ($authorize && null === $this->security->getUser()) {
            return;
        }

        if (!$authorize && true !== $this->clientSynchronizer?->hasCimdClient($clientId)) {
            self::rejectClient($event, 'Unknown client, authorize it first.');

            return;
        }

        try {
            $document = $this->resolver->resolve($clientId);
            if ($authorize) {
                $this->clientSynchronizer?->persistFromCimd($clientId, $document);
            }
        } catch (CimdException $e) {
            self::rejectClient($event, $e->getMessage());

            return;
        }

        $request->attributes->set('mcp_oauth.original_client_id', $clientId);
        $request->attributes->set('mcp_oauth.client_name', $document->clientName);
        $request->attributes->set('mcp_oauth.redirect_uris', $document->redirectUris);
        $identifier = LeagueClientSynchronizer::hashClientId($clientId);
        $request->query->set('client_id', $identifier);
        $request->request->set('client_id', $identifier);
    }

    private static function rejectClient(RequestEvent $event, string $description): void
    {
        $event->setResponse(new JsonResponse(['error' => 'invalid_client', 'error_description' => $description], 400));
    }

    private function clientId(Request $request): ?string
    {
        $value = $request->query->get('client_id') ?? $request->request->get('client_id');

        return \is_string($value) && '' !== $value ? $value : null;
    }
}
