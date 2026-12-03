<?php

declare(strict_types=1);

namespace Neox\WrapNotificatorBundle\Tests\Integration;

use Neox\WrapNotificatorBundle\EventSubscriber\MercureAuthorizationCookieSubscriber;
use Neox\WrapNotificatorBundle\Notification\MessageFactory;
use Neox\WrapNotificatorBundle\Notification\TypedSender;
use Neox\WrapNotificatorBundle\Service\NotifierFacade;
use Neox\WrapNotificatorBundle\Service\PrivateTopicNotifier;
use Neox\WrapNotificatorBundle\Twig\WrapNotifyExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\Jwt\TokenProviderInterface;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** End-to-end in-process test of publication, private cookie grant and browser listener configuration. */
final class PrivateMercureTopicFlowTest extends TestCase
{
    public function testPrivateTopicFlowsFromControllerToBrowserListenerAndPublication(): void
    {
        $topic = 'users/42/notifications';
        $request = Request::create('https://example.com/notifications');
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $request->setSession($session);
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $factory = $this->createMock(TokenFactoryInterface::class);
        $factory->expects(self::once())->method('create')
            ->with(self::callback(static function (array $grants) use ($topic): bool {
                foreach ($grants as $grant) {
                    if (in_array($topic, $grant->topics, true)) {
                        return true;
                    }
                }
                return false;
            }), self::anything())
            ->willReturn(self::jwt([
                'authorization_details' => [[
                    'type' => 'https://mercure.rocks/authorization-detail',
                    'actions' => ['subscribe'],
                    'topics' => [['match' => $topic]],
                ]],
            ]));

        $publishedUpdate = null;
        $hub = new MockHub(
            'https://example.com/.well-known/mercure',
            $this->createMock(TokenProviderInterface::class),
            static function (Update $update) use (&$publishedUpdate): string {
                $publishedUpdate = $update;
                return 'update-1';
            },
            $factory,
            protocolVersion: ProtocolVersion::V1,
        );

        // This is the controller's publish($topic, $data) call. It registers
        // the topic, and the real sender publishes an actual private Update.
        $facade = new NotifierFacade(new MessageFactory(), new TypedSender(hub: $hub));
        $status = (new PrivateTopicNotifier($facade, $requestStack))->publish($topic, ['message' => 'Ready']);
        self::assertSame('sent', $status->status);
        self::assertInstanceOf(Update::class, $publishedUpdate);
        self::assertSame([$topic], $publishedUpdate->getTopics());
        self::assertTrue($publishedUpdate->isPrivate());

        // Kernel response creates the real subscriber cookie using the grant
        // that the browser will present to the hub.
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
        $subscriber->onResponse(new ResponseEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, new Response()));

        $cookies = $request->attributes->get('_mercure_authorization_cookies');
        $cookie = array_values($cookies)[0];
        self::assertSame('__Secure-mercure_access_token', $cookie->getName());
        $claims = self::decodeJwt($cookie->getValue());
        self::assertSame($topic, $claims['authorization_details'][0]['topics'][0]['match']);

        // Render the same browser listener used by the page. These assertions
        // verify the EventSource topic and cookie credentials match the update.
        $html = (new WrapNotifyExtension(
            ['enabled' => true, 'public_url' => 'https://example.com/.well-known/mercure'],
            $requestStack,
            $hub,
        ))->renderBrowser();
        self::assertStringContainsString('window.subscribeMercure("https://example.com/.well-known/mercure", ["'.$topic.'"]', $html);
        self::assertStringContainsString('"withCredentials":true', $html);
        self::assertStringContainsString('"protocolVersion":"1.0"', $html);
        self::assertSame($publishedUpdate->getTopics()[0], $claims['authorization_details'][0]['topics'][0]['match']);
        self::assertStringContainsString("protocolVersion === '1.0' ? 'match' : 'topic'", (new WrapNotifyExtension(['enabled' => true]))->renderBootstrap());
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
}
