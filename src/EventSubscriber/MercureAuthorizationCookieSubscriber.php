<?php

declare(strict_types=1);

namespace Neox\WrapNotificatorBundle\EventSubscriber;

use Neox\WrapNotificatorBundle\Contract\MercureGrantProviderInterface;
use Neox\WrapNotificatorBundle\Service\PrivateTopicNotifier;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\Exception\RuntimeException;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Pose le cookie d'autorisation abonné Mercure (nom défini par le hub)
 * à chaque réponse d'un utilisateur authentifié, et demande son
 * expiration quand le navigateur arrive anonyme avec un cookie résiduel
 * (logout, expiration de session).
 *
 * Grants natifs du bundle : `mercure.default_topics` (topics publics du
 * JS) + le canal flash live `{default_topic_prefix}/{sessionId}`. Les
 * grants métier viennent des services tagués
 * `wrap_notificator.mercure_grant_provider`
 * ({@see MercureGrantProviderInterface}).
 *
 * Priorité > SetCookieSubscriber du mercure-bundle (0) : l'attribut
 * `_mercure_authorization_cookies` doit être posé avant qu'il ne soit
 * transformé en en-tête Set-Cookie.
 *
 * Le cookie n'a de sens que si le hub est joint same-origin (proxy
 * `/.well-known/mercure` ou même domaine) — sinon
 * Authorization::setCookie lève une RuntimeException sur le domaine.
 */
final class MercureAuthorizationCookieSubscriber implements EventSubscriberInterface
{
    /**
     * @param iterable<MercureGrantProviderInterface> $grantProviders
     * @param array<string, mixed>                    $mercureConfig
     * @param array<string, mixed>                    $liveFlashConfig
     */
    public function __construct(
        private readonly ?Authorization $authorization,
        private readonly ?HubInterface $hub,
        private readonly ?TokenStorageInterface $tokenStorage,
        private readonly iterable $grantProviders,
        private readonly array $mercureConfig,
        private readonly array $liveFlashConfig,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onResponse', 10]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || null === $this->authorization || null === $this->hub) {
            return;
        }

        $request = $event->getRequest();

        if (null === $this->tokenStorage?->getToken()?->getUser()) {
            // Déconnexion : le navigateur présente encore le cookie →
            // on demande son expiration (Set-Cookie passé en même temps).
            if ($request->cookies->has($this->getCookieName())) {
                try {
                    $this->authorization->clearCookie($request);
                } catch (RuntimeException) {
                    // Domaine public_url incompatible avec l'hôte requis — rien à purger.
                }
            }

            return;
        }

        $topics = [];

        // Topics natifs du bundle : canaux publics souscrits par le JS
        // + canal flash live spécifique à la session.
        foreach ((array) ($this->mercureConfig['default_topics'] ?? []) as $topic) {
            $topics[(string) $topic] = true;
        }

        if ($request->hasSession() && ($session = $request->getSession())->isStarted()) {
            $prefix = (string) ($this->liveFlashConfig['default_topic_prefix'] ?? 'wrap_notificator/flash');
            $flashTopic = $request->attributes->get(LiveFlashControllerSubscriber::ATTR_TOPIC);
            $topics[is_string($flashTopic) && $flashTopic !== ''
                ? $flashTopic
                : rtrim($prefix, '/').'/'.$session->getId()] = true;
        }

        foreach (array_keys((array) $request->attributes->get(PrivateTopicNotifier::REQUEST_TOPICS, [])) as $topic) {
            $topics[(string) $topic] = true;
        }

        // Grants applicatifs : chaque provider autoconfigure-tagué
        // contribue ses topics métier (compagnies, identité…).
        foreach ($this->grantProviders as $provider) {
            foreach ($provider->getGrants($request) as $topic) {
                $topics[(string) $topic] = true;
            }
        }

        // An empty subscriber JWT is never useful. Remove a stale cookie so
        // grants from a previous authenticated session cannot linger.
        if ($topics === []) {
            if ($request->cookies->has($this->getCookieName())) {
                try {
                    $this->authorization->clearCookie($request);
                } catch (RuntimeException) {
                    // The configured hub may not share the browser's host.
                }
            }

            return;
        }

        try {
            $this->authorization->setCookie($request, array_keys($topics));
        } catch (\Throwable $e) {
            // Hôte incompatible avec public_url ou autre erreur :
            // le privé est désactivé pour cette requête, pas de 500.
            ($this->logger ?? new NullLogger())->warning('WrapNotificator: Mercure subscriber cookie non posé — {class}: {msg}', [
                'class' => $e::class,
                'msg' => $e->getMessage(),
            ]);
        }
    }

    private function getCookieName(): string
    {
        if (null !== $this->hub) {
            return self::cookieNameForHub($this->hub);
        }

        return 'mercureAuthorization';
    }

    private static function cookieNameForHub(object $hub): string
    {
        if (method_exists($hub, 'getCookieName')) {
            return $hub->getCookieName();
        }

        return 'mercureAuthorization';
    }
}
