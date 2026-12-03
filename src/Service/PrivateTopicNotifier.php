<?php

declare(strict_types=1);

namespace Neox\WrapNotificatorBundle\Service;

use Neox\WrapNotificatorBundle\Notification\DeliveryStatus;
use Symfony\Component\HttpFoundation\RequestStack;

/** Publishes a private Mercure update and exposes its topic to the current request's cookie and Twig listener. */
final class PrivateTopicNotifier
{
    public const REQUEST_TOPICS = '_wrap_notificator_private_topics';

    public function __construct(
        private readonly NotifierFacade $notifier,
        private readonly RequestStack $requestStack,
    ) {
    }

    /** @param array<string, mixed> $data */
    public function publish(string $topic, array $data): DeliveryStatus
    {
        if (!$this->registerTopic($topic)) {
            return DeliveryStatus::failed('browser', 'Mercure topic cannot be empty');
        }

        return $this->notifier->notifyBrowser($topic, $data, ['private' => true]);
    }

    /** Authorizes a private topic for Twig subscription without publishing to it yet. */
    public function subscribe(string $topic): bool
    {
        return $this->registerTopic($topic);
    }

    private function registerTopic(string $topic): bool
    {
        if ('' === trim($topic)) {
            return false;
        }

        $request = $this->requestStack->getCurrentRequest();
        if (null !== $request) {
            $topics = (array) $request->attributes->get(self::REQUEST_TOPICS, []);
            $topics[$topic] = $topic;
            $request->attributes->set(self::REQUEST_TOPICS, $topics);
        }

        return true;
    }
}
