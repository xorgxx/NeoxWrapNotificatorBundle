<?php

declare(strict_types=1);

namespace Neox\WrapNotificatorBundle\Tests\Unit;

use Neox\WrapNotificatorBundle\EventSubscriber\LiveFlashControllerSubscriber;
use Neox\WrapNotificatorBundle\EventSubscriber\MercureAuthorizationCookieSubscriber;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\Jwt\TokenProviderInterface;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class MercureAuthorizationCookieSubscriberTest extends TestCase
{
    public function testCookieJwtGrantsTheTopicUsedForPrivateLiveFlash(): void
    {
        $flashTopic = 'account/42/flash';
        $factory = $this->createMock(TokenFactoryInterface::class);
        $factory->expects(self::once())
            ->method('create')
            ->with(self::callback(static function (array $grants) use ($flashTopic): bool {
                foreach ($grants as $grant) {
                    if (in_array($flashTopic, $grant->topics, true)) {
                        return true;
                    }
                }

                return false;
            }), self::anything())
            ->willReturn('header.'.rtrim(strtr(base64_encode(json_encode(['mercure' => ['subscribe' => [$flashTopic]]], JSON_THROW_ON_ERROR)), '+/', '-_'), '=').'.signature');

        $hub = new MockHub('https://example.com/.well-known/mercure', $this->createMock(TokenProviderInterface::class), static fn (): string => '', $factory);
        $authorization = new Authorization(new HubRegistry($hub));
        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn($this->createMock(UserInterface::class));
        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->method('getToken')->willReturn($token);

        $request = Request::create('https://example.com/test');
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $request->setSession($session);
        $request->attributes->set(LiveFlashControllerSubscriber::ATTR_TOPIC, $flashTopic);
        $event = new ResponseEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, new \Symfony\Component\HttpFoundation\Response());

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');
        $subscriber = new MercureAuthorizationCookieSubscriber($authorization, $hub, $tokenStorage, [], ['default_topics' => []], ['default_topic_prefix' => 'wrap_notificator/flash'], $logger);
        $subscriber->onResponse($event);

        $cookies = $event->getRequest()->attributes->get('_mercure_authorization_cookies');
        $cookie = array_values($cookies)[0];
        self::assertSame('mercureAuthorization', $cookie->getName());
        $payload = base64_decode(strtr(explode('.', $cookie->getValue())[1], '-_', '+/'), true);
        if (false === $payload) {
            throw new \UnexpectedValueException('JWT payload is not valid base64.');
        }

        $claims = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertContains($flashTopic, $claims['mercure']['subscribe']);
    }
}
