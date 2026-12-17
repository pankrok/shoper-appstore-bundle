<?php

namespace PanKrok\ShoperAppstoreBundle\Controller;

use PanKrok\ShoperAppstoreBundle\Error\ErrorCode;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;

class AppstoreBillingController
{
    protected EventDispatcherInterface $dispatcher;
    protected array $config;
    protected ?LoggerInterface $logger;

    public function __construct(EventDispatcherInterface $dispatcher, ParameterBagInterface $container, ?LoggerInterface $logger = null)
    {
        $this->dispatcher = $dispatcher;
        $this->config     = $container->get('appstore');
        $this->logger     = $logger;
    }

    /**
     * Verifies a Shoper Appstore billing message and dispatches its events.
     *
     * Any non-200 answer makes Shoper resend the message (up to ~100 times), so only
     * messages that can never succeed are rejected: missing secret (400), bad or missing
     * hash (403), missing/invalid action (400). An unknown but correctly signed action is
     * acknowledged with 200 and logged, so new Shoper message types do not loop.
     */
    public function init(array $request): Response
    {
        if (!isset($this->config['appstoreSecret'])) {
            return $this->reject(Response::HTTP_BAD_REQUEST, ErrorCode::BILLING_NOT_CONFIGURED, $request);
        }

        if (false === $this->checkHash($request, $this->config['appstoreSecret'])) {
            return $this->reject(Response::HTTP_FORBIDDEN, ErrorCode::BILLING_INVALID_HASH, $request);
        }

        $action = $request['action'] ?? null;
        if (!is_string($action) || !preg_match('/^[a-z][a-z_]*$/i', $action)) {
            return $this->reject(Response::HTTP_BAD_REQUEST, ErrorCode::BILLING_INVALID_ACTION, $request);
        }

        $preEventName = '\\PanKrok\\ShoperAppstoreBundle\\Events\\Pre' . $this->camelCase($action) . 'Event';
        $eventName    = '\\PanKrok\\ShoperAppstoreBundle\\Events\\' . $this->camelCase($action) . 'Event';

        if (!class_exists($eventName)) {
            $this->logger?->warning('Appstore error {code}: unsupported Shoper Appstore action "{action}" acknowledged without handling.', [
                'code'   => ErrorCode::BILLING_UNKNOWN_ACTION,
                'action' => $action,
                'shop'   => $request['shop'] ?? null,
            ]);

            return new Response('', Response::HTTP_OK);
        }

        if (class_exists($preEventName)) {
            $preEvent = new $preEventName($request);
            $this->dispatcher->dispatch($preEvent, $preEventName::NAME);
        }

        $event = new $eventName($request);
        $this->dispatcher->dispatch($event, $eventName::NAME);

        return new Response('', Response::HTTP_OK);
    }

    /**
     * Rejected message: the body carries the error code and a reference id that is logged
     * (the status code is what makes Shoper resend; the body is only for diagnostics).
     */
    private function reject(int $status, string $code, array $request): Response
    {
        $ref = ErrorCode::newReference();

        $this->logger?->warning('Appstore error {code} [{ref}]: {description}', [
            'code'        => $code,
            'ref'         => $ref,
            'description' => ErrorCode::describe($code),
            'action'      => is_scalar($request['action'] ?? null) ? $request['action'] : null,
            'shop'        => is_scalar($request['shop'] ?? null) ? $request['shop'] : null,
        ]);

        return new Response($code . ' ' . $ref, $status, [
            'Content-Type'                          => 'text/plain; charset=UTF-8',
            \PanKrok\ShoperAppstoreBundle\EventSubscriber\ExceptionSubscriber::HEADER_CODE => $code,
            \PanKrok\ShoperAppstoreBundle\EventSubscriber\ExceptionSubscriber::HEADER_REF  => $ref,
        ]);
    }

    private function checkHash(array $params, string $appstoreSecret): bool
    {
        $sentHash = $params['hash'] ?? null;
        if (!is_string($sentHash) || '' === $sentHash) {
            return false;
        }

        unset($params['hash']);
        ksort($params);

        $paramPairs = [];
        foreach ($params as $k => $v) {
            if (!is_scalar($v) && null !== $v) {
                return false;
            }
            $paramPairs[] = $k . '=' . $v;
        }

        $hash = hash_hmac('sha512', implode('&', $paramPairs), $appstoreSecret);

        return hash_equals($hash, $sentHash);
    }

    private function camelCase(string $string): string
    {
        return str_replace(' ', '', ucwords(str_replace('_', ' ', $string)));
    }
}
