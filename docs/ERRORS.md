# Error codes

When something goes wrong, the merchant does not see technical details. The page in the panel iframe shows only an error code and a reference id:

> Wystąpił problem z aplikacją. Spróbuj ponownie za chwilę.
> Jeśli problem się powtarza, skontaktuj się z nami i podaj kod błędu: **SA-207 / 7F3K-92QD**

The full exception (message, stack trace, shop, route, path) is logged with the same code and reference id. To find the cause, search the log for the reference id:

```bash
grep 7F3K-92QD var/log/prod.log
```

## Where the code appears

| Request | Response |
|---|---|
| Panel iframe (browser, `Accept: text/html`) | HTML page `@Appstore/error.html.twig` |
| Vue / XHR / JSON (`Accept: application/json`, `X-Requested-With`) | `{"error": {"code": "SA-207", "ref": "7F3K-92QD"}}` |
| Billing routes (`billing_*`), webhooks, other non-browser calls | plain text `SA-301 7F3K-92QD` |
| Every handled error | headers `X-Appstore-Error-Code` and `X-Appstore-Error-Ref` |
| `shoper:token:refresh` | `✗ shop — message [SA-104]` |

The HTTP status code stays meaningful (Shoper resends billing messages and webhooks on any non-200 answer).

## Codes

### SA-1xx: shop connection

| Code | HTTP | Meaning | Typical cause | What to do |
|---|---|---|---|---|
| SA-101 | 409 | Shop not found in the database | App never installed, or the `install` message failed; a billing/upgrade message arrived before `install` | Check logs for the `install` message of the shop. Billing/upgrade messages are resent by Shoper and pass once `install` is processed. |
| SA-102 | 409 | Shop has no OAuth token | App uninstalled, or `install` failed after the shop row was created | Merchant reinstalls the app (the page tells them). |
| SA-103 | 403 | Invalid or missing `hash` of the panel request | Panel URL opened outside Shoper, expired/modified link, wrong `appstoreSecret` | Check `appstoreSecret` in `.env.local`; otherwise usually harmless. |
| SA-104 | 4xx | Shoper rejected the refresh token | Token revoked, refresh token already used, app reinstalled elsewhere | Merchant reinstalls the app (the page tells them). |

### SA-2xx: Shoper REST API

| Code | HTTP | Meaning | Typical cause | What to do |
|---|---|---|---|---|
| SA-200 | 400 / 4xx | Request rejected | Invalid data sent by the app (`invalid_request`) | Fix the request; the log contains Shoper's error description. |
| SA-201 | 401 | Authentication error after token refresh | Token invalid and refresh did not help | Check the token row of the shop; reinstall if it repeats. |
| SA-202 | 402 | Payment required | Shop or app subscription not paid | Contact the merchant. |
| SA-203 | 403 | Missing permission (scope) | App version lacks the scope for the resource | Add the scope in the Appstore app settings and release a new version. |
| SA-204 | 404 | Object does not exist | Product/category deleted in the shop | Usually data out of sync; handle in the app. |
| SA-205 | 409 | Object locked | Another administrator is editing the object | Retry later. |
| SA-206 | 429 | Request limit exceeded | Limit still exceeded after `rateLimit.maxRetries` retries | Reduce traffic, use bulk requests, increase `maxRetries`. |
| SA-207 | 5xx | Shoper server error or unavailable | Shoper outage, shop locked by administrator (503) | Retry later; check Shoper status. |
| SA-208 | 502 | Network error or timeout | Shop host unreachable, `http.timeout` / `http.maxDuration` exceeded | Check shop URL and connectivity; raise timeouts for slow endpoints. |
| SA-209 | 502 | Invalid (non-JSON) response | Shop returned HTML (maintenance page, proxy error) | Retry later; inspect the raw response in the log. |

### SA-3xx: messages sent by Shoper

| Code | HTTP | Meaning | Typical cause | What to do |
|---|---|---|---|---|
| SA-301 | 403 | Billing message with invalid or missing hash | Wrong `appstoreSecret`, or a request not sent by Shoper | Check `appstoreSecret`. |
| SA-302 | 400 | Billing message without a valid `action` | Malformed request | Usually not from Shoper; ignore. |
| SA-303 | 403 | Webhook with invalid signature or missing headers | Wrong webhook secret, Appstore/shop webhook mode mismatch (`checksum(..., false)`) | Check the secret passed to `checksum()`. |
| SA-304 | 400 | `appstoreSecret` not configured | Missing `APPSTORE_SECRET` in `.env.local` | Configure it. |
| SA-305 | 200 | Unknown billing action (acknowledged, only logged) | Shoper introduced a new message type | Add a handler if needed. |

### SA-4xx and SA-500

| Code | Meaning |
|---|---|
| SA-4xx | HTTP error of the application itself, with the same number, e.g. **SA-404** page not found, **SA-405** method not allowed. |
| SA-500 | Any other unexpected error (bug in the app or the bundle). The log entry has the full stack trace. |

## Configuration

```yaml
shoper_appstore:
    errors:
        catchAll: true   # coded page for every exception (default); false = only Shoper API errors
```

- With `APP_DEBUG=1` other exceptions keep Symfony's debug page; Shoper API errors show the coded page plus a debug box with the details.
- Login and permission exceptions of Symfony Security are never taken over (the firewall still redirects to the login page).
- Listeners with a higher priority than 10 on `kernel.exception` run first and can render their own page.

## Own codes in an application

Implement `CodedExceptionInterface` in an application exception to show your own code (use your own prefix, e.g. `NP-`):

```php
use PanKrok\ShoperAppstoreBundle\Exception\CodedExceptionInterface;

final class BackupFailedException extends \RuntimeException implements CodedExceptionInterface
{
    public function getErrorCode(): string
    {
        return 'NP-201';
    }
}
```

Other helpers: `ErrorCode::fromThrowable($e)` (code of any exception), `ErrorCode::describe($code)`, `ErrorCode::all()` (whole catalogue).

## Custom page

Override the template in the application: create `templates/bundles/ShoperAppstoreBundle/error.html.twig` and clear the cache. Available variables: `code`, `ref`, `status_code`, `reinstall_required`, `debug`, `debug_message`, `error`, `error_description` (the last two only for Shoper API errors; do not show them to merchants).
