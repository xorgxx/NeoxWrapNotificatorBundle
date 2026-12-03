<?php

declare(strict_types=1);

namespace Neox\WrapNotificatorBundle\Tests\Unit;

use Neox\WrapNotificatorBundle\EventSubscriber\MercureAuthorizationCookieSubscriber;
use Neox\WrapNotificatorBundle\Notification\DeliveryStatus;
use Neox\WrapNotificatorBundle\Service\NotifierFacade;
use Neox\WrapNotificatorBundle\Service\PrivateTopicNotifier;
use Neox\WrapNotificatorBundle\Twig\WrapNotifyExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\Jwt\TokenProviderInterface;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class PrivateTopicNotifierTest extends TestCase
{
    public function testPublishedTopicIsGrantedByCookieAndAddedToTwigListener(): void
    {
        $topic = 'users/42/notifications';
        $request = $this->authenticatedRequest();
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $facade = $this->createMock(NotifierFacade::class);
        $facade->expects(self::once())->method('notifyBrowser')
            ->with($topic, ['message' => 'hello'], ['private' => true])
            ->willReturn(DeliveryStatus::sent('browser'));

        $notifier = new PrivateTopicNotifier($facade, $requestStack);
        self::assertSame('sent', $notifier->publish($topic, ['message' => 'hello'])->status);

        $factory = $this->createMock(TokenFactoryInterface::class);
        $factory->expects(self::once())->method('create')
            ->with(self::callback(static fn (array $grants): bool => self::grantsTopic($grants, $topic)), self::anything())
            ->willReturn(self::jwt(['mercure' => ['subscribe' => [$topic]]]));
        $hub = new MockHub('https://example.com/.well-known/mercure', $this->createMock(TokenProviderInterface::class), static fn (): string => '', $factory);
        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn($this->createMock(UserInterface::class));
        $tokens = $this->createMock(TokenStorageInterface::class);
        $tokens->method('getToken')->willReturn($token);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        $subscriber = new MercureAuthorizationCookieSubscriber(
            new Authorization(new HubRegistry($hub)),
            $hub,
            $tokens,
            [],
            ['default_topics' => []],
            [],
            $logger
        );
        $subscriber->onResponse(new ResponseEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, new \Symfony\Component\HttpFoundation\Response()));

        $cookies = $request->attributes->get('_mercure_authorization_cookies');
        $cookie = array_values($cookies)[0];
        self::assertSame('mercureAuthorization', $cookie->getName());
        $claims = self::decodeJwt($cookie->getValue());
        self::assertContains($topic, $claims['mercure']['subscribe']);

        $html = (new WrapNotifyExtension(['enabled' => true, 'public_url' => 'https://example.com/.well-known/mercure'], $requestStack))->renderBrowser();
        self::assertStringContainsString($topic, $html);
        self::assertStringContainsString('"withCredentials":true', $html);
        $systemHtml = (new WrapNotifyExtension(['enabled' => true, 'public_url' => 'https://example.com/.well-known/mercure'], $requestStack))->renderSystem();
        self::assertStringContainsString($topic, $systemHtml);
        self::assertStringContainsString('"withCredentials":true', $systemHtml);
    }

    public function testPrivateSubscriptionCanBeRegisteredWithoutPublishing(): void
    {
        $request = Request::create('https://example.com/notifications');
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $facade = $this->createMock(NotifierFacade::class);
        $facade->expects(self::never())->method('notifyBrowser');

        $notifier = new PrivateTopicNotifier($facade, $requestStack);
        self::assertTrue($notifier->subscribe('users/42/notifications'));
        self::assertFalse($notifier->subscribe(''));
        self::assertSame([[PrivateTopicNotifier::TARGET_BROWSER, PrivateTopicNotifier::TARGET_SYSTEM]], array_values($request->attributes->get(PrivateTopicNotifier::REQUEST_TOPICS)));
    }

    public function testPrivateSystemSubscriptionDoesNotSubscribeBrowserToast(): void
    {
        $topic = 'users/42/system-alerts';
        $request = Request::create('https://example.com/notifications');
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $notifier = new PrivateTopicNotifier($this->createMock(NotifierFacade::class), $requestStack);

        self::assertTrue($notifier->subscribe($topic, PrivateTopicNotifier::TARGET_SYSTEM));
        self::assertFalse($notifier->subscribe('users/42/bad-target', 'unknown'));

        $extension = new WrapNotifyExtension(['enabled' => true, 'public_url' => 'https://example.com/.well-known/mercure'], $requestStack);
        $browserHtml = $extension->renderBrowser();
        $systemHtml = $extension->renderSystem();

        self::assertStringContainsString('[]', $browserHtml);
        self::assertStringNotContainsString($topic, $browserHtml);
        self::assertStringContainsString($topic, $systemHtml);
        self::assertStringContainsString('"withCredentials":true', $systemHtml);
    }

    /** @param array<int, Grant> $grants */
    private static function grantsTopic(array $grants, string $topic): bool
    {
        foreach ($grants as $grant) {
            if (in_array($topic, $grant->topics, true)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $claims */
    private static function jwt(array $claims): string
    {
        return 'header.'.rtrim(strtr(base64_encode(json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=').'.signature';
    }

    /** @return array<string, mixed> */
    private static function decodeJwt(string $jwt): array
    {
        $payload = base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/'), true);
        if (false === $payload) {
            throw new \UnexpectedValueException('JWT payload is not valid base64.');
        }

        $claims = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($claims)) {
            throw new \UnexpectedValueException('JWT payload must decode to an object.');
        }

        return $claims;
    }

    private function authenticatedRequest(): Request
    {
        $request = Request::create('https://example.com/notifications');
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $request->setSession($session);

        return $request;
    }
}
