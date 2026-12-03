# Advanced Features

## Deferred delivery (async)

You can schedule delivery at a future date/time using Symfony Messenger (worker required).

```php
use Neox\WrapNotificatorBundle\Notification\DeliveryContext;

$ctx = DeliveryContext::create(deferAt: new \DateTimeImmutable('+15 minutes'));
$facade->notifySms('Reminder in 15min', '+33600000000', [], $ctx);
```

### Accepted Formats (CLI)
- `--send-at`: ISO 8601 or `Y-m-d H:i`.
- `--in`: ISO 8601 `PT10M`, or short formats `15m`, `2h`, `1d`, `1h30m`.

Via CLI:
```bash
php bin/console notify:send --channel=sms --to=+33600000000 --text="Reminder" --in=15m
```

## Correlation & Idempotency

`DeliveryContext` allows managing deduplication to avoid duplicate sends.

```php
// Stable business key (prevents duplicates for 15min)
$ctx = DeliveryContext::for('reminder:user:42:2025-12-01', ttlSeconds: 900);
$facade->notifyEmail('Reminder', 'Hello', 'user@example.com', true, [], [], $ctx);
```

## Force delivery mode (transport)

You can force the Messenger transport (e.g., `asyncRabbitMq` or `sync`) for a specific notification, without changing global configuration.

```php
use Neox\WrapNotificatorBundle\Notification\DeliveryContext;

// 1) Force ASYNC (queue) on RabbitMQ
$ctx = DeliveryContext::create(viaTransport: 'asyncRabbitMq');
$facade->notifySms('Ping async', '+33600000000', [], $ctx);

// 2) Force SYNCHRONOUS (immediate)
$ctx = DeliveryContext::create(viaTransport: 'sync');
$facade->notifyChat('slack', 'Immediate', 'Urgent', ['channel' => 'ops'], [], $ctx);
```

**Notes:**
- Requires Messenger to force a transport. If the bus is unavailable, delivery will fail.
- `viaTransport: 'sync'` executes delivery in the current process (no automatic retry).
- Global routing remains the default value if `viaTransport` is not provided.

## Diagnostics

A command is available to test Mercure and Messenger connectivity:

```bash
php bin/console wrap:notificator:diagnose
```

## Logging & Status Notification

### Notification Logging
By default, if logging is enabled, the bundle uses standard Symfony logs (via Monolog).

1. Enable logging:
```yaml
wrap_notificator:
  logging:
    enabled: true
```
Notifications will then be visible in your log files (e.g., `var/log/dev.log`) with the `[WrapNotificator]` prefix.

### Custom Logging (Database)
To record notifications in a database, you must implement the `NotificationLoggerInterface`.

1. Create your service:
```php
namespace App\Service;

use Neox\WrapNotificatorBundle\Contract\NotificationLoggerInterface;
use Neox\WrapNotificatorBundle\Notification\DeliveryStatus;

class MyNotificationLogger implements NotificationLoggerInterface
{
    public function log(DeliveryStatus $status): void
    {
        // Save $status->toArray() to your database
    }
}
```

### Status Notification via Mercure
If `mercure.notify_status` is enabled, the bundle will automatically publish a Mercure `Update` for each send.

The topic used is either:
- The `correlationId` if present in the `DeliveryContext`.
- The default topic `wrap_notificator/status`.

```php
$ctx = DeliveryContext::create(correlationId: 'user-unique-id');
$facade->send($dto, [], $ctx);
// An update will be published to the "user-unique-id" topic
```

## Live Flash (no refresh)

The bundle can publish Symfony flash messages through Mercure on `kernel.response`, so they can be displayed instantly in the browser (toasts) without reloading the page.

### Global enable

```yaml
wrap_notificator:
  live_flash:
    enabled: true
```

### Group multiple flash messages into a single popup

By default, each flash message is published and displayed as a distinct notification.

If you want to group all `FlashBag` messages into a single popup (as a list), enable:

```yaml
wrap_notificator:
  live_flash:
    group_messages: true
```

### Selective enable/disable with attribute

You can enable/disable locally with the `#[LiveFlash]` attribute (class or method):

```php
use Neox\WrapNotificatorBundle\Attribute\LiveFlash;

#[LiveFlash]
final class AdminController
{
    #[LiveFlash(enabled: false)]
    public function export(): Response
    {
        // ...
    }
}
```

### Mercure topic and Twig listener

By default, the topic is `wrap_notificator/flash/{sessionId}`. In your layout:

```twig
{{ wrap_notify_bootstrap() }}
{{ wrap_notify_browser(['wrap_notificator/flash/' ~ app.session.id]) }}
```

### Generic private topics

`PrivateTopicNotifier` connects the current controller request, the subscriber cookie grant, and the selected Twig listener. Use a user-specific topic after checking access to that user's data.

Configure the Mercure hub and enable subscriber cookies:

```dotenv
MERCURE_URL=https://example.com/.well-known/mercure
MERCURE_PUBLIC_URL=https://example.com/.well-known/mercure
MERCURE_JWT_SECRET=change-this-secret
```

```yaml
# config/packages/wrap_notificator.yaml
wrap_notificator:
  mercure:
    enabled: true
    subscriber_cookie: true
```

Register the private topic in the controller that renders the page:

```php
use Neox\WrapNotificatorBundle\Service\PrivateTopicNotifier;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;

final class OrderController extends AbstractController
{
    public function showNotifications(PrivateTopicNotifier $mercure): Response
    {
        $user = $this->getUser();
        if (null === $user) {
            throw $this->createAccessDeniedException();
        }

        $topic = 'users/'.$user->getUserIdentifier().'/notifications';
        // Grant this request's subscriber cookie access and let Twig listen;
        // this call does not publish an update.
        $mercure->subscribe($topic, PrivateTopicNotifier::TARGET_BOTH);

        return $this->render('notifications/index.html.twig');
    }
}
```

Include the listener in the rendered template or its layout:

```twig
{{ wrap_notify_bootstrap() }}
{{ wrap_notify_browser() }}
```

The topic is added automatically to the selected page listeners, with `withCredentials: true`. The target can be `PrivateTopicNotifier::TARGET_BROWSER`, `TARGET_SYSTEM`, or `TARGET_BOTH` (the default). Use `wrap_notify_browser()` for an in-page toast, `wrap_notify_system()` for OS notifications, or both helpers with `TARGET_BOTH`. `subscribe()` only grants and listens; a producer must publish to the same topic separately. For example, inject `NotifierFacade` in the code that creates a notification:

```php
$notifier->notifyBrowser($topic, [
    'title' => 'Order updated',
    'message' => 'Your order is ready.',
], ['private' => true]);
```

The publisher and subscriber must use the exact same topic. The subscriber cookie is issued for the current authenticated request, so call `subscribe()` before rendering the response. Do not accept arbitrary topics from request input; derive them from the authenticated user and the application's access checks.

To publish and select the display target in one call, pass the target as the third argument to `publish($topic, $data, PrivateTopicNotifier::TARGET_SYSTEM)` (or `TARGET_BROWSER` / `TARGET_BOTH`). The default is `TARGET_BOTH`.

### iziToast rendering (toast) when available

If iziToast is loaded on the page (presence of `window.iziToast`), the bundle will automatically render notifications (Mercure and Live Flash) using **iziToast**.

Otherwise, it falls back to **Bootstrap toasts**.

### Classic Symfony flashes (without Mercure)

If you don't want to use Mercure (or if `live_flash.enabled=false`), you can still display Symfony flash messages using the WrapNotificator theme.

In your layout, include the UI helpers first:

```twig
{{ wrap_notify_bootstrap() }}
```

Then render flashes (consumed via `app.flashes`):

```twig
{{ wrap_notify_flashes(app.flashes) }}
```

Supported options:

```twig
{# Disable locally #}
{{ wrap_notify_flashes(app.flashes, { enabled: false }) }}

{# Filter by levels/types #}
{{ wrap_notify_flashes(app.flashes, { only: ['success', 'danger'] }) }}

{# Shared title (optional) #}
{{ wrap_notify_flashes(app.flashes, { title: 'Notification' }) }}

{# Disable queue (toastQueue) and fire directly #}
{{ wrap_notify_flashes(app.flashes, { useQueue: false }) }}
```

## Quick Troubleshooting

- **No toast showing?** Ensure `wrap_notify_bootstrap()` is included, `wrap_notificator.mercure.enabled=true`, and the Mercure public URL is correct.
- **No styles?** Check that assets are installed (`assets:install`).
- **Deferred (async) not working?** Make sure a Messenger worker is running and your transport supports `DelayStamp`.
