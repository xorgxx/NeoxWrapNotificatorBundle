# Configuration

## Minimal Configuration

### `.env` file
Supported environment variables (examples):

```env
MAILER_DSN=smtp://localhost:1025
SLACK_DSN=slack://xoxb-***@default?channel=my-channel
TELEGRAM_DSN=telegram://bot-token@default?channel=@my_channel
TWILIO_DSN=twilio://SID:TOKEN@default?from=%2B33600000000
MERCURE_URL=http://localhost:3000/.well-known/mercure
MERCURE_PUBLIC_URL=http://localhost:3000/.well-known/mercure
MERCURE_JWT_SECRET=!ChangeMe!
VAPID_PUBLIC_KEY=yourPublicKey
VAPID_PRIVATE_KEY=yourPrivateKey
VAPID_SUBJECT=mailto:you@example.com
```

### Mercure protocol 0.x or 1.0

Select the protocol on the Symfony Mercure hub. The bundle reads `HubInterface::getProtocolVersion()` to render Twig subscriptions with `topic=` (0.x) or `match=` (1.0); Symfony Mercure uses the hub version to build subscriber JWTs and choose the cookie name.

Protocol 0.x remains the default. To switch to 1.0, configure the hub in `config/packages/mercure.yaml`:

```yaml
mercure:
  hubs:
    default:
      url: '%env(MERCURE_URL)%'
      public_url: '%env(MERCURE_PUBLIC_URL)%'
      protocol_version: '1.0'
      jwt:
        secret: '%env(MERCURE_JWT_SECRET)%'
        claims:
          iss: 'https://example.com'
          sub: 'symfony'
          client_id: 'symfony'
```

Configure Symfony and the hub for the same protocol. Under 1.0, clients subscribe with `match` (exact topic) or `match_urlpattern` (URL Pattern); cookies use the name configured on the hub, defaulting to `__Secure-mercure_access_token`, and require HTTPS. WrapNotificator helpers currently subscribe to exact topics; 0.x URI Templates are not converted to URL Patterns.

#### Trust the issuer on the hub

`claims.iss` must exactly match an `issuer` block identifier configured on the hub. For the example above, the hub's Caddyfile can contain:

```caddyfile
mercure.example.com {
    mercure {
        issuer https://example.com {
            publisher {
                jwt {env.MERCURE_PUBLISHER_JWT_KEY} HS256
            }
            subscriber {
                jwt {env.MERCURE_SUBSCRIBER_JWT_KEY} HS256
            }
        }
    }
}
```

Set `MERCURE_TRUSTED_ISSUERS=https://example.com`, `MERCURE_PUBLISHER_JWT_KEY`, and `MERCURE_SUBSCRIBER_JWT_KEY` in the hub environment. Both keys must match the signing key configured in Symfony (`MERCURE_JWT_SECRET`) for publisher tokens and subscriber cookies. The official Mercure image's Caddyfile uses `MERCURE_TRUSTED_ISSUERS` as the `issuer` identifier. With a custom Caddyfile, set the identifier explicitly as above. The issuer identifies the application signing the JWT; it is not the hub URL.

### Bundle Configuration
Create `config/packages/wrap_notificator.yaml`:

```yaml
wrap_notificator:
  site_name: 'My website'              # Optional: site name displayed in the contact email template
                                      # Fallbacks: Symfony parameter `name_projet` (when available), then request host.
  default_recipients:
    email: 'contact@example.com'       # Default recipient (optional)
  default_senders:
    email: 'noreply@example.com'       # Default sender (used when no `from` is passed to notifyEmail)
  bcc:
    alert: ['admin@example.com']       # Auto BCC when subject contains [alert]
    commande: ['orders@example.com']   # Auto BCC when subject contains [commande]
  logging:
    enabled: false                    # Enable logging (defaults to Symfony / Monolog logs)
  live_flash:
    enabled: false
    consume: true
    group_messages: false
    default_topic_prefix: 'wrap_notificator/flash'
  mercure:
    enabled: true
    notify_status: false              # Automatically notify delivery status via Mercure
    turbo_enabled: false
    only_authenticated: false
    public_url: '%env(string:MERCURE_PUBLIC_URL)%'
    with_credentials_default: false   # default for EventSource; override per-listener via options.withCredentials
    default_topics: ['geo_notificator/stream']
    ui:
      external_css: true
      auto_link_css: true
      renderer: 'auto'                # 'auto' (default), 'izitoast' or 'bootstrap'
      force_theme: 'auto'             # 'auto' (default), 'dark' or 'light' (force UI theme)
      toast_theme: 'default'          # 'default' (default), 'amazon' (or 'amazone'), 'google', 'dark'
      asset_path: '@WrapNotificator/css/wrap_notificator.css'
      asset_fallback_prefix: '/bundles/wrapnotificator'
```

### Default contact email template variables

When `wrap_notificator.email_template.enabled: true`, the bundle uses `@WrapNotificator/email/contact_form.html.twig` and provides (among others):

- **`siteName`**:
  - `wrap_notificator.site_name` when set
  - else Symfony parameter `name_projet` (when available)
  - else `request.host`
- **`siteUrl`** (rendered as a clickable link in the header):
  - Symfony parameter `web_site` (when available)
  - else `request.schemeAndHttpHost`

## UI themes (force_theme vs toast_theme)

- **force_theme**: forces **dark/light** mode (colors)
- **toast_theme**: applies a **CSS skin** (amazon/google/dark) for Bootstrap toasts

When `toast_theme` is not `default` and `renderer: auto`, the bundle automatically prefers the **bootstrap** renderer so the skin CSS applies (iziToast ignores `toast_theme`).

## CSS auto-link (separated files)

If `external_css: true` and `auto_link_css: true`, `wrap_notify_bootstrap()` automatically injects:

- `wrap_notificator.base.css` (always)
- plus an optional theme file depending on `toast_theme`:
  - `wrap_notificator.amazon.css`
  - `wrap_notificator.google.css`
  - `wrap_notificator.dark.css`

## Default sender & automatic BCC

### Default sender (`default_senders.email`)

When `default_senders.email` is configured, `MessageFactory` automatically uses it as the `From` address if no `from` is explicitly passed in `notifyEmail()` opts. This prevents SMTP `550 5.7.1 Sender mismatch` errors when the SMTP server requires the sender to match the authenticated account.

### Automatic BCC by tag (`bcc`)

The bundle supports automatic BCC recipients based on a **tag** in the email subject.

**Configuration:**

```yaml
wrap_notificator:
  bcc:
    alert: ['admin@example.com', 'manager@example.com']
    commande: ['orders@example.com']
```

**Usage:** prefix the subject with `[tag]`:

```php
// The [alert] tag is detected, BCC is applied, then the tag is stripped from the subject
$notifier->notifyEmail('[alert] Stock alerts', $html, 'user@example.com');
// Sent subject: "Stock alerts" (without the tag)
// BCC: admin@example.com, manager@example.com

// The [commande] tag is detected, BCC is applied, then the tag is stripped from the subject
$notifier->notifyEmail('[commande] Order confirmed', $html, 'user@example.com');
// Sent subject: "Order confirmed" (without the tag)
// BCC: orders@example.com
```

- The `[xxx]` tag is **removed** from the subject before sending — it is invisible to the recipient.
- If the tag has no entry in the `bcc` config, no BCC is added.
- If no tag is present in the subject, behavior is unchanged.
- A tag can have multiple BCC addresses.

## Security & CORS

- By default, `withCredentials` is `false`. Enable it per listener (`options.withCredentials`) or globally (`wrap_notificator.mercure.with_credentials_default: true`) when private topics via cookie are required.
- If `withCredentials: true`:
  - `Access-Control-Allow-Credentials: true`, and `Access-Control-Allow-Origin` must be the exact origin (not `*`).
  - Cross‑domain requires JWT cookie `SameSite=None; Secure` + HTTPS.
- EventSource cannot send custom headers -> authentication relies on the hub cookie.
- **Web Push**: HTTPS required and browser/OS permissions.
