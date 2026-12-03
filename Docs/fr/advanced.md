# Fonctionnalités avancées

## Envoi différé (async)

Vous pouvez planifier un envoi à une date/heure future via Symfony Messenger (un worker est requis).

```php
use Neox\WrapNotificatorBundle\Notification\DeliveryContext;

$ctx = DeliveryContext::create(deferAt: new \DateTimeImmutable('+15 minutes'));
$facade->notifySms('Rappel dans 15min', '+33600000000', [], $ctx);
```

### Formats acceptés (CLI)
- `--send-at` : ISO 8601 ou `Y-m-d H:i`.
- `--in` : ISO 8601 `PT10M`, ou formats courts `15m`, `2h`, `1d`, `1h30m`.

Via le CLI :
```bash
php bin/console notify:send --channel=sms --to=+33600000000 --text="Rappel" --in=15m
```

## Corrélation & Idempotence

Le `DeliveryContext` permet de gérer la déduplication pour éviter les envois en double.

```php
// Clé métier stable (empêche les doublons pendant 15min)
$ctx = DeliveryContext::for('reminder:user:42:2025-12-01', ttlSeconds: 900);
$facade->notifyEmail('Rappel', 'Bonjour', 'user@example.com', true, [], [], $ctx);
```

## Forcer le mode d'envoi (transport)

Vous pouvez forcer le transport Messenger (ex: `asyncRabbitMq` ou `sync`) pour une notification spécifique, sans changer la configuration globale.

```php
use Neox\WrapNotificatorBundle\Notification\DeliveryContext;

// 1) Forcer l'ASYNC (file) sur RabbitMQ
$ctx = DeliveryContext::create(viaTransport: 'asyncRabbitMq');
$facade->notifySms('Ping async', '+33600000000', [], $ctx);

// 2) Forcer le SYNCHRONE (immédiat)
$ctx = DeliveryContext::create(viaTransport: 'sync');
$facade->notifyChat('slack', 'Immédiat', 'Urgent', ['channel' => 'ops'], [], $ctx);
```

**Notes :**
- Requiert Messenger pour forcer un transport. Si le bus est indisponible, l'envoi échouera.
- `viaTransport: 'sync'` exécute l'envoi dans le processus courant (pas de retry automatique).
- Le routage global reste la valeur par défaut si `viaTransport` n'est pas fourni.

## Diagnostic

Une commande est disponible pour tester la connectivité Mercure et Messenger :

```bash
php bin/console wrap:notificator:diagnose
```

## Logging & Notification de statut

### Logging des notifications
Par défaut, si le logging est activé, le bundle utilise les logs standard de Symfony (via Monolog).

1. Activez le logging :
```yaml
wrap_notificator:
  logging:
    enabled: true
```
Les notifications seront alors visibles dans vos fichiers de logs (ex: `var/log/dev.log`) avec le préfixe `[WrapNotificator]`.

### Logging personnalisé (Base de données)
Pour enregistrer les notifications dans une base de données, vous devez implémenter l'interface `NotificationLoggerInterface`.

1. Créez votre service :
```php
namespace App\Service;

use Neox\WrapNotificatorBundle\Contract\NotificationLoggerInterface;
use Neox\WrapNotificatorBundle\Notification\DeliveryStatus;

class MyNotificationLogger implements NotificationLoggerInterface
{
    public function log(DeliveryStatus $status): void
    {
        // Enregistrez $status->toArray() dans votre base de données
    }
}
```

### Notification de statut via Mercure
Si `mercure.notify_status` est activé, le bundle publiera automatiquement un `Update` Mercure pour chaque envoi.

Le topic utilisé est soit :
- Le `correlationId` s'il est présent dans le `DeliveryContext`.
- Le topic par défaut `wrap_notificator/status`.

```php
$ctx = DeliveryContext::create(correlationId: 'user-unique-id');
$facade->send($dto, [], $ctx);
// Un update sera publié sur le topic "user-unique-id"
```

## Live Flash (sans refresh)

Le bundle peut publier les messages flash Symfony via Mercure au moment de `kernel.response`, afin de les afficher instantanément dans le navigateur (toasts), sans rechargement de page.

### Activation globale

```yaml
wrap_notificator:
  live_flash:
    enabled: true
```

### Regrouper plusieurs messages flash en un seul popup

Par défaut, chaque message flash est publié et affiché comme une notification distincte.

Si vous souhaitez regrouper tous les messages du `FlashBag` en un seul popup (liste), activez :

```yaml
wrap_notificator:
  live_flash:
    group_messages: true
```

### Activation ciblée via attribut

Vous pouvez activer/désactiver localement via l’attribut `#[LiveFlash]` (classe ou méthode) :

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

### Topic Mercure et écoute côté Twig

Par défaut, le topic est `wrap_notificator/flash/{sessionId}`. Dans votre layout :

```twig
{{ wrap_notify_bootstrap() }}
{{ wrap_notify_browser(['wrap_notificator/flash/' ~ app.session.id]) }}
```

### Topics privés génériques

`PrivateTopicNotifier` publie une mise à jour privée, ajoute le topic au grant du cookie Mercure de la réponse courante et l'ajoute automatiquement à l'écoute Twig choisie. Le contrôleur doit construire le topic avec l'identité de l'utilisateur autorisé : tout topic enregistré par ce service est accordé dans le cookie de la requête.

```php
use Neox\WrapNotificatorBundle\Service\PrivateTopicNotifier;
use Symfony\Component\HttpFoundation\Response;

public function notifications(PrivateTopicNotifier $mercure): Response
{
        $mercure->publish('users/42/notifications', [
        'title' => 'Commande prête',
        'message' => 'Votre commande peut être récupérée.',
        ], PrivateTopicNotifier::TARGET_BOTH); // browser, system ou both (valeur par défaut)

    return $this->render('notifications.html.twig');
}
```

Dans le layout, incluez le bootstrap puis l'écouteur sans liste explicite :

```twig
{{ wrap_notify_bootstrap() }}
{{ wrap_notify_browser() }}
```

Pour autoriser un abonnement privé sans publier immédiatement, appelez `$mercure->subscribe($topic, $target)` dans l'action qui rend la page. `$target` vaut `PrivateTopicNotifier::TARGET_BROWSER`, `TARGET_SYSTEM` ou `TARGET_BOTH` (défaut). Cet appel inscrit le topic et sa cible dans les attributs de la requête courante. Lors du traitement de la réponse, le subscriber Mercure ajoute le topic au JWT du cookie `mercureAuthorization`. Ensuite `wrap_notify_browser()` et/ou `wrap_notify_system()` récupèrent uniquement les topics qui leur sont destinés et ouvrent l'EventSource avec `withCredentials: true`. Le cookie est lié à la réponse qui rend la page : appelez `subscribe()` avant `render()`.

Exemple : Windows uniquement, sans toast navigateur :

```php
$mercure->subscribe($topic, PrivateTopicNotifier::TARGET_SYSTEM);
return $this->render('notifications/index.html.twig');
```

```twig
{{ wrap_notify_bootstrap() }}
{{ wrap_notify_system() }}
```

Utilisez `TARGET_BROWSER` avec `wrap_notify_browser()`, ou `TARGET_BOTH` avec les deux helpers pour obtenir les deux affichages.

Configuration du hub et du cookie abonné :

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

Contrôleur qui autorise l'utilisateur connecté à écouter son topic :

```php
use Neox\WrapNotificatorBundle\Service\PrivateTopicNotifier;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;

final class OrderController extends AbstractController
{
    public function notifications(PrivateTopicNotifier $mercure): Response
    {
        $user = $this->getUser();
        if (null === $user) {
            throw $this->createAccessDeniedException();
        }

        $topic = 'users/'.$user->getUserIdentifier().'/notifications';
        $mercure->subscribe($topic); // Grant + écoute Twig, sans publication

        return $this->render('notifications/index.html.twig');
    }
}
```

Dans `templates/notifications/index.html.twig` (ou le layout commun) :

```twig
{{ wrap_notify_bootstrap() }}
{{ wrap_notify_browser() }}
```

Un producteur distinct peut ensuite publier une mise à jour privée sur exactement le même topic, par exemple avec `NotifierFacade` :

```php
$notifier->notifyBrowser($topic, [
    'title' => 'Commande mise à jour',
    'message' => 'Votre commande est prête.',
], ['private' => true]);
```

`subscribe()` accorde uniquement le topic transmis par le code serveur pour la réponse courante. Construisez-le depuis l'utilisateur authentifié et après vérification des droits ; ne le prenez pas directement depuis les paramètres de la requête. Le hub public doit être joignable par le navigateur sur le domaine configuré afin que le cookie fonctionne.

### Rendu iziToast (toast) si disponible

Si iziToast est chargé dans la page (présence de `window.iziToast`), le bundle affichera automatiquement les notifications (Mercure et Live Flash) via **iziToast**.

Sinon, le rendu retombe sur les **toasts Bootstrap**.

### Flash Symfony "classiques" (sans Mercure)

Si vous ne souhaitez pas utiliser Mercure (ou si `live_flash.enabled=false`), vous pouvez quand même afficher les flash messages Symfony avec le thème WrapNotificator.

Dans votre layout, incluez d'abord les helpers UI :

```twig
{{ wrap_notify_bootstrap() }}
```

Puis affichez les flashes (consommation via `app.flashes`) :

```twig
{{ wrap_notify_flashes(app.flashes) }}
```

Options supportées :

```twig
{# Désactiver localement #}
{{ wrap_notify_flashes(app.flashes, { enabled: false }) }}

{# Filtrer par types (niveaux) #}
{{ wrap_notify_flashes(app.flashes, { only: ['success', 'danger'] }) }}

{# Titre commun (optionnel) #}
{{ wrap_notify_flashes(app.flashes, { title: 'Notification' }) }}

{# Désactiver la file (toastQueue) et déclencher directement #}
{{ wrap_notify_flashes(app.flashes, { useQueue: false }) }}
```

## Dépannage rapide

- **Aucun toast ?** Vérifiez `wrap_notify_bootstrap()`, `wrap_notificator.mercure.enabled=true`, et l’URL publique Mercure.
- **Pas de styles ?** Vérifiez que les assets sont installés (`assets:install`).
- **Différé (async) ne fonctionne pas ?** Assurez‑vous qu’un worker Messenger tourne et que le transport supporte `DelayStamp`.
