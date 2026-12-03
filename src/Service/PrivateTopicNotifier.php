<?php

declare(strict_types=1);

namespace Neox\WrapNotificatorBundle\Service;

use Neox\WrapNotificatorBundle\Notification\DeliveryStatus;
use Symfony\Component\HttpFoundation\RequestStack;

/** Publishes a private Mercure update and exposes its topic to the current request's cookie and Twig listener. */
final class PrivateTopicNotifier
{
    public const REQUEST_TOPICS = '_wrap_notificator_private_topics';
    public const TARGET_BROWSER = 'browser';
    public const TARGET_SYSTEM = 'system';
    public const TARGET_BOTH = 'both';

    public function __construct(
        private readonly NotifierFacade $notifier,
        private readonly RequestStack $requestStack,
    ) {
    }

    /** @param array<string, mixed> $data */
    public function publish(string $topic, array $data, string $target = self::TARGET_BOTH): DeliveryStatus
    {
        if (!$this->registerTopic($topic, $target)) {
            return DeliveryStatus::failed('browser', 'Mercure topic or subscription target is invalid');
        }

        return $this->notifier->notifyBrowser($topic, $data, ['private' => true]);
    }

    /** Authorizes a private topic for Twig subscription without publishing to it yet. */
    public function subscribe(string $topic, string $target = self::TARGET_BOTH): bool
    {
        return $this->registerTopic($topic, $target);
    }

    private function registerTopic(string $topic, string $target): bool
    {
        if ('' === trim($topic) || !in_array($target, [self::TARGET_BROWSER, self::TARGET_SYSTEM, self::TARGET_BOTH], true)) {
            return false;
        }

        $request = $this->requestStack->getCurrentRequest();
        if (null !== $request) {
            $topics = (array) $request->attributes->get(self::REQUEST_TOPICS, []);
            $targets = (array) ($topics[$topic] ?? []);
            $targets = array_unique([...$targets, ...match ($target) {
                self::TARGET_BOTH => [self::TARGET_BROWSER, self::TARGET_SYSTEM],
                default => [$target],
            }]);
            $topics[$topic] = array_values($targets);
            $request->attributes->set(self::REQUEST_TOPICS, $topics);
        }

        return true;
    }
}
