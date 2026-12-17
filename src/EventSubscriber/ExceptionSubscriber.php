<?php

namespace PanKrok\ShoperAppstoreBundle\EventSubscriber;

use PanKrok\ShoperAppstoreBundle\Error\ErrorCode;
use PanKrok\ShoperAppstoreBundle\Exception\ShoperApiException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

/**
 * Turns exceptions into a neutral error page with an error code and a reference id.
 *
 * The merchant sees only "SA-207 / 7F3K-92QD"; the full exception is logged with the
 * same code and reference, so the cause can be found in var/log with one grep.
 *
 * - HTML for the panel iframe, JSON ({"error": {"code", "ref"}}) for XHR/JSON requests,
 *   plain text for server-to-server calls (billing routes, webhooks).
 * - ShoperApiException is always handled (as before). Other exceptions are handled when
 *   appstore.errors.catchAll is true (default) and the kernel is not in debug mode,
 *   so APP_DEBUG=1 keeps Symfony's debug page.
 */
class ExceptionSubscriber implements EventSubscriberInterface
{
    public const HEADER_CODE = 'X-Appstore-Error-Code';
    public const HEADER_REF  = 'X-Appstore-Error-Ref';

    /**
     * Exceptions handled later by other framework listeners (Security turns these into a
     * login redirect or a 403); taking them over here would break the admin login.
     */
    protected const PASS_THROUGH = [
        'Symfony\\Component\\Security\\Core\\Exception\\AuthenticationException',
        'Symfony\\Component\\Security\\Core\\Exception\\AccessDeniedException',
        'Symfony\\Component\\Security\\Core\\Exception\\LazyResponseException',
    ];

    private bool $catchAll = true;
    private bool $debug    = false;

    public function __construct(
        private readonly Environment $twig,
        private readonly ?LoggerInterface $logger = null,
        ?ParameterBagInterface $parameters = null,
    ) {
        if (null !== $parameters) {
            $config         = $parameters->has('appstore') ? (array) $parameters->get('appstore') : [];
            $this->catchAll = (bool) ($config['errors']['catchAll'] ?? true);
            $this->debug    = $parameters->has('kernel.debug') && (bool) $parameters->get('kernel.debug');
        }
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        $isApiError = $exception instanceof ShoperApiException;

        if (!$isApiError && (!$this->catchAll || $this->debug || $this->isPassThrough($exception))) {
            return;
        }

        $request = $event->getRequest();
        $code    = ErrorCode::fromThrowable($exception);
        $ref     = ErrorCode::newReference();
        $status  = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : ErrorCode::httpStatus($code);
        $headers = ($exception instanceof HttpExceptionInterface ? $exception->getHeaders() : []) + [
            self::HEADER_CODE => $code,
            self::HEADER_REF  => $ref,
        ];

        $this->log($exception, $request, $code, $ref, $status);

        $response = match ($this->format($request)) {
            'json' => new JsonResponse(['error' => ['code' => $code, 'ref' => $ref]], $status, $headers),
            'text' => new Response($code . ' ' . $ref, $status, $headers + ['Content-Type' => 'text/plain; charset=UTF-8']),
            default => new Response($this->renderHtml($exception, $code, $ref, $status), $status, $headers),
        };

        $event->setResponse($response);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onKernelException', 10],
        ];
    }

    protected function isPassThrough(\Throwable $exception): bool
    {
        foreach (static::PASS_THROUGH as $class) {
            if ($exception instanceof $class) {
                return true;
            }
        }

        return false;
    }

    protected function format(Request $request): string
    {
        $route = (string) $request->attributes->get('_route', '');
        if (str_starts_with($route, 'billing_')) {
            return 'text';
        }

        $accept = (string) $request->headers->get('Accept', '');
        if ($request->isXmlHttpRequest() || str_contains($accept, 'json') || 'json' === $request->getContentTypeFormat()) {
            return 'json';
        }

        // Browsers (panel iframe) ask for text/html; a GET without a specific Accept is
        // treated as a browser too. Other callers (webhooks, cURL POSTs) get plain text.
        if (str_contains($accept, 'text/html') || ('GET' === $request->getMethod() && ('' === $accept || '*/*' === trim($accept)))) {
            return 'html';
        }

        return 'text';
    }

    protected function renderHtml(\Throwable $exception, string $code, string $ref, int $status): string
    {
        $context = [
            'status_code'        => $status,
            'code'               => $code,
            'ref'                => $ref,
            'reinstall_required' => in_array($code, ErrorCode::REINSTALL_REQUIRED, true),
            'debug'              => $this->debug,
            'debug_message'      => $this->debug ? $exception->getMessage() : null,
            // kept for templates overridden in applications (bundle < 2.3)
            'error'              => $exception instanceof ShoperApiException ? $exception->getShoperError() : null,
            'error_description'  => $exception instanceof ShoperApiException ? $exception->getShoperErrorDescription() : null,
        ];

        try {
            // "@ShoperAppstore" (registered by TwigBundle) checks templates/bundles/ShoperAppstoreBundle/
            // of the application first, so the page can be overridden there.
            $template = $this->twig->getLoader()->exists('@ShoperAppstore/error.html.twig')
                ? '@ShoperAppstore/error.html.twig'
                : '@Appstore/error.html.twig';

            return $this->twig->render($template, $context);
        } catch (\Throwable) {
            return sprintf(
                '<!DOCTYPE html><html lang="pl"><meta charset="UTF-8"><title>Błąd</title><p>Wystąpił problem z aplikacją. Kod błędu: <strong>%s / %s</strong></p></html>',
                htmlspecialchars($code),
                htmlspecialchars($ref)
            );
        }
    }

    protected function log(\Throwable $exception, Request $request, string $code, string $ref, int $status): void
    {
        if (null === $this->logger) {
            return;
        }

        $level = match (true) {
            $status >= 500 => LogLevel::ERROR,
            404 === $status => LogLevel::NOTICE,
            default => LogLevel::WARNING,
        };

        $this->logger->log($level, 'Appstore error {code} [{ref}]: {message}', [
            'code'        => $code,
            'ref'         => $ref,
            'description' => ErrorCode::describe($code),
            'message'     => $exception->getMessage(),
            'shop'        => $request->query->get('shop') ?? $request->request->get('shop') ?? $request->headers->get('X-SHOP-LICENSE'),
            'route'       => $request->attributes->get('_route'),
            'method'      => $request->getMethod(),
            'path'        => $request->getPathInfo(),
            'status'      => $status,
            'exception'   => $exception,
        ]);
    }
}
