<?php

namespace PanKrok\ShoperAppstoreBundle\Tests\EventSubscriber;

use PanKrok\ShoperAppstoreBundle\Controller\ApiController;
use PanKrok\ShoperAppstoreBundle\EventSubscriber\ExceptionSubscriber;
use PanKrok\ShoperAppstoreBundle\EventSubscriber\JsSdkSubscriber;
use PanKrok\ShoperAppstoreBundle\EventSubscriber\RequestSubscriber;
use PanKrok\ShoperAppstoreBundle\Exception\ShoperApiException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

final class KernelSubscribersTest extends TestCase
{
    private function kernel(): HttpKernelInterface
    {
        return $this->createMock(HttpKernelInterface::class);
    }

    // --- ExceptionSubscriber -----------------------------------------------------

    private function exceptionEvent(\Throwable $e, ?Request $request = null): ExceptionEvent
    {
        $request ??= Request::create('/panel?shop=shop-1', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);

        return new ExceptionEvent($this->kernel(), $request, HttpKernelInterface::MAIN_REQUEST, $e);
    }

    private function realTwig(): Environment
    {
        $loader = new \Twig\Loader\FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 2) . '/Resources/views', 'Appstore');

        return new Environment($loader, ['strict_variables' => true]);
    }

    private function params(bool $debug = false, bool $catchAll = true): ParameterBag
    {
        return new ParameterBag(['kernel.debug' => $debug, 'appstore' => ['errors' => ['catchAll' => $catchAll]]]);
    }

    public function testRendersErrorPageForShoperApiException(): void
    {
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())->method('render')
            ->with('@Appstore/error.html.twig', self::callback(fn(array $c) => 403 === $c['status_code'] && 'SA-203' === $c['code']
                && 'insufficient_scope' === $c['error'] && 'no products_read' === $c['error_description']))
            ->willReturn('<h1>403</h1>');

        $event = $this->exceptionEvent(new ShoperApiException(403, 'insufficient_scope', 'no products_read'));
        (new ExceptionSubscriber($twig))->onKernelException($event);

        self::assertSame(403, $event->getResponse()->getStatusCode());
        self::assertSame('<h1>403</h1>', $event->getResponse()->getContent());
        self::assertSame('SA-203', $event->getResponse()->headers->get(ExceptionSubscriber::HEADER_CODE));
        self::assertMatchesRegularExpression('/^[0-9A-F]{4}-[0-9A-F]{4}$/', $event->getResponse()->headers->get(ExceptionSubscriber::HEADER_REF));
    }

    public function testPageShowsCodeAndReferenceButNoTechnicalDetails(): void
    {
        $event = $this->exceptionEvent(new ShoperApiException(500, 'server_error', 'SQLSTATE secret detail'));
        (new ExceptionSubscriber($this->realTwig()))->onKernelException($event);

        $html = $event->getResponse()->getContent();
        $ref  = $event->getResponse()->headers->get(ExceptionSubscriber::HEADER_REF);
        self::assertStringContainsString('class="shoper-error__code"', $html, 'rendered from the bundle template, not the fallback');
        self::assertStringContainsString('Wystąpił problem z aplikacją', $html);
        self::assertStringContainsString('SA-207 / ' . $ref, $html);
        self::assertStringNotContainsString('SQLSTATE', $html);
        self::assertStringNotContainsString('server_error', $html);
        self::assertStringNotContainsString('Zainstaluj', $html);
    }

    public function testReinstallHintOnlyForCodesTheMerchantCanFix(): void
    {
        $event = $this->exceptionEvent(\PanKrok\ShoperAppstoreBundle\Exception\ShopNotConnectedException::tokenMissing('shop-1'));
        (new ExceptionSubscriber($this->realTwig()))->onKernelException($event);

        self::assertSame(409, $event->getResponse()->getStatusCode());
        self::assertStringContainsString('SA-102', $event->getResponse()->getContent());
        self::assertStringContainsString('Zainstaluj ją ponownie', $event->getResponse()->getContent());
    }

    public function testDebugModeShowsDetailsOnThePage(): void
    {
        $event = $this->exceptionEvent(new ShoperApiException(403, 'insufficient_scope', 'no products_read'));
        (new ExceptionSubscriber($this->realTwig(), null, $this->params(debug: true)))->onKernelException($event);

        self::assertStringContainsString('no products_read', $event->getResponse()->getContent());
    }

    public function testOtherExceptionsGetCodedPageAndAreLoggedWithTheSameReference(): void
    {
        $logged = [];
        $logger = new class($logged) extends \Psr\Log\AbstractLogger {
            public function __construct(private array &$logged) {}
            public function log($level, \Stringable|string $message, array $context = []): void { $this->logged[] = [$level, $context]; }
        };

        $boom  = new \TypeError('Argument #1 ($token) must be of type AccessTokens, null given');
        $event = $this->exceptionEvent($boom);
        (new ExceptionSubscriber($this->realTwig(), $logger, $this->params()))->onKernelException($event);

        $response = $event->getResponse();
        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('SA-500', $response->getContent());
        self::assertStringNotContainsString('AccessTokens', $response->getContent());

        self::assertCount(1, $logged);
        [$level, $context] = $logged[0];
        self::assertSame('error', $level);
        self::assertSame('SA-500', $context['code']);
        self::assertSame($response->headers->get(ExceptionSubscriber::HEADER_REF), $context['ref']);
        self::assertSame($boom, $context['exception']);
        self::assertSame('shop-1', $context['shop']);
    }

    public function testIgnoresOtherExceptionsInDebugModeOrWhenCatchAllIsOff(): void
    {
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::never())->method('render');

        foreach ([$this->params(debug: true), $this->params(catchAll: false)] as $params) {
            $event = $this->exceptionEvent(new \RuntimeException('boom'));
            (new ExceptionSubscriber($twig, null, $params))->onKernelException($event);
            self::assertNull($event->getResponse());
        }
    }

    public function testSecurityExceptionsAreLeftToTheFirewall(): void
    {
        if (!class_exists(\Symfony\Component\Security\Core\Exception\AccessDeniedException::class)) {
            self::markTestSkipped('symfony/security-core is not installed in the bundle (verified in the applications).');
        }
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::never())->method('render');

        foreach ([new \Symfony\Component\Security\Core\Exception\AccessDeniedException(), new \Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException()] as $e) {
            $event = $this->exceptionEvent($e);
            (new ExceptionSubscriber($twig, null, $this->params()))->onKernelException($event);
            self::assertNull($event->getResponse(), get_class($e));
        }
    }

    public function testJsonForXhrAndTextForBillingAndWebhooks(): void
    {
        $xhr   = Request::create('/netplace/api/sets', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json, text/plain, */*']);
        $event = $this->exceptionEvent(new ShoperApiException(429, 'temporarily_unavailable', 'x'), $xhr);
        (new ExceptionSubscriber($this->realTwig()))->onKernelException($event);
        $json = json_decode($event->getResponse()->getContent(), true);
        self::assertSame(429, $event->getResponse()->getStatusCode());
        self::assertSame('SA-206', $json['error']['code']);
        self::assertMatchesRegularExpression('/^[0-9A-F]{4}-[0-9A-F]{4}$/', $json['error']['ref']);

        $billing = Request::create('/billing', 'POST', ['shop' => 'shop-1'], [], [], ['HTTP_ACCEPT' => 'text/html']);
        $billing->attributes->set('_route', 'billing_app_billing');
        $event = $this->exceptionEvent(new \PanKrok\ShoperAppstoreBundle\Exception\ShopNotConnectedException('shop-1', 'shop_not_found', 'x'), $billing);
        (new ExceptionSubscriber($this->realTwig()))->onKernelException($event);
        self::assertMatchesRegularExpression('/^SA-101 [0-9A-F]{4}-[0-9A-F]{4}$/', $event->getResponse()->getContent());

        $webhook = Request::create('/webhook', 'POST', [], [], [], ['HTTP_ACCEPT' => '*/*'], '{}');
        $event = $this->exceptionEvent(new \PanKrok\ShoperAppstoreBundle\Exception\InvalidWebhookChecksumException('Webhook signature mismatch.'), $webhook);
        (new ExceptionSubscriber($this->realTwig(), null, $this->params()))->onKernelException($event);
        self::assertSame(403, $event->getResponse()->getStatusCode());
        self::assertStringStartsWith('SA-303 ', $event->getResponse()->getContent());
    }

    public function testApplicationCanOverrideThePageViaBundleOverrideDirectory(): void
    {
        $override = sys_get_temp_dir() . '/sab-override-' . bin2hex(random_bytes(4));
        mkdir($override);
        file_put_contents($override . '/error.html.twig', 'CUSTOM {{ code }} {{ ref }}');

        try {
            // what TwigBundle builds: app override dir first, then the bundle's views
            $loader = new \Twig\Loader\FilesystemLoader();
            $loader->addPath($override, 'ShoperAppstore');
            $loader->addPath(\dirname(__DIR__, 2) . '/Resources/views', 'ShoperAppstore');
            $loader->addPath(\dirname(__DIR__, 2) . '/Resources/views', 'Appstore');

            $event = $this->exceptionEvent(new ShoperApiException(500, 'server_error'));
            (new ExceptionSubscriber(new Environment($loader)))->onKernelException($event);

            self::assertMatchesRegularExpression('/^CUSTOM SA-207 [0-9A-F]{4}-[0-9A-F]{4}$/', $event->getResponse()->getContent());
        } finally {
            unlink($override . '/error.html.twig');
            rmdir($override);
        }
    }

    public function testFallbackPageWhenTemplateFails(): void
    {
        $twig = $this->createMock(Environment::class);
        $twig->method('render')->willThrowException(new \RuntimeException('template broken'));

        $event = $this->exceptionEvent(new ShoperApiException(500, 'server_error'));
        (new ExceptionSubscriber($twig))->onKernelException($event);

        self::assertStringContainsString('Kod błędu: <strong>SA-207 / ', $event->getResponse()->getContent());
    }

    public function testErrorCodeMapping(): void
    {
        $map = [
            'SA-101' => \PanKrok\ShoperAppstoreBundle\Exception\ShopNotConnectedException::shopNotFound('s'),
            'SA-102' => \PanKrok\ShoperAppstoreBundle\Exception\ShopNotConnectedException::tokenMissing('s'),
            'SA-103' => new \PanKrok\ShoperAppstoreBundle\Exception\InvalidHashException(),
            'SA-104' => new \PanKrok\ShoperAppstoreBundle\Exception\InvalidRefreshTokenException(400, 'invalid_grant'),
            'SA-200' => new ShoperApiException(400, 'invalid_request'),
            'SA-201' => new ShoperApiException(401),
            'SA-202' => new ShoperApiException(402),
            'SA-205' => new ShoperApiException(409),
            'SA-207' => new ShoperApiException(503),
            'SA-208' => new \Symfony\Component\HttpClient\Exception\TransportException('timeout'),
            'SA-209' => new \PanKrok\ShoperAppstoreBundle\Exception\InvalidApiResponseException('bad json'),
            'SA-404' => new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException(),
            'SA-500' => new \LogicException('x'),
        ];

        foreach ($map as $code => $e) {
            self::assertSame($code, \PanKrok\ShoperAppstoreBundle\Error\ErrorCode::fromThrowable($e), get_class($e));
        }

        self::assertSame(403, \PanKrok\ShoperAppstoreBundle\Error\ErrorCode::httpStatus('SA-103'));
        self::assertSame(502, \PanKrok\ShoperAppstoreBundle\Error\ErrorCode::httpStatus('SA-208'));
        self::assertSame(500, \PanKrok\ShoperAppstoreBundle\Error\ErrorCode::httpStatus('SA-500'));

        $appException = new class('x') extends \RuntimeException implements \PanKrok\ShoperAppstoreBundle\Exception\CodedExceptionInterface {
            public function getErrorCode(): string { return 'NP-201'; }
        };
        self::assertSame('NP-201', \PanKrok\ShoperAppstoreBundle\Error\ErrorCode::fromThrowable($appException));
    }

    public function testExceptionSubscriberRunsBeforeDefaultHandler(): void
    {
        self::assertSame([KernelEvents::EXCEPTION => ['onKernelException', 10]], ExceptionSubscriber::getSubscribedEvents());
    }

    // --- JsSdkSubscriber ---------------------------------------------------------

    public function testJsSdkGlobalIsRegisteredOnController(): void
    {
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())->method('addGlobal')->with('shoper_js_sdk', 'https://cdn/sdk.js');

        $subscriber = new JsSdkSubscriber($twig, new ParameterBag(['appstore' => ['jssdk' => 'https://cdn/sdk.js']]));
        $subscriber->onControllerEvent(new ControllerEvent($this->kernel(), fn() => null, new Request(), HttpKernelInterface::MAIN_REQUEST));

        self::assertSame([ControllerEvent::class => 'onControllerEvent'], JsSdkSubscriber::getSubscribedEvents());
    }

    // --- RequestSubscriber -------------------------------------------------------

    private function requestEvent(?string $route, array $query = []): RequestEvent
    {
        $request = new Request($query);
        if (null !== $route) {
            $request->attributes->set('_route', $route);
        }

        return new RequestEvent($this->kernel(), $request, HttpKernelInterface::MAIN_REQUEST);
    }

    public function testInitialisesApiFromIframeQueryInOAuthMode(): void
    {
        $api = $this->createMock(ApiController::class);
        $api->method('isOAuthMode')->willReturn(true);
        $api->expects(self::once())->method('initFromRequest')->with(['shop' => 's', 'hash' => 'h']);

        (new RequestSubscriber($api))->onKernelRequest($this->requestEvent('app_dashboard', ['shop' => 's', 'hash' => 'h']));
    }

    public function testSkipsBillingRoutes(): void
    {
        $api = $this->createMock(ApiController::class);
        $api->method('isOAuthMode')->willReturn(true);
        $api->expects(self::never())->method('initFromRequest');

        (new RequestSubscriber($api))->onKernelRequest($this->requestEvent('billing_app_demo', ['shop' => 's']));
    }

    public function testSkipsBasicAuthModeAndUnroutedRequests(): void
    {
        $api = $this->createMock(ApiController::class);
        $api->method('isOAuthMode')->willReturn(false);
        $api->expects(self::never())->method('initFromRequest');

        $subscriber = new RequestSubscriber($api);
        $subscriber->onKernelRequest($this->requestEvent('app_dashboard', ['shop' => 's']));
        $subscriber->onKernelRequest($this->requestEvent(null, ['shop' => 's']));

        self::assertSame(['kernel.request' => 'onKernelRequest'], RequestSubscriber::getSubscribedEvents());
    }
}
