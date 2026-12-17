<?php

namespace PanKrok\ShoperAppstoreBundle\Controller\Twig\Extension;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Node;
use Twig\TwigFunction;

/**
 * Replaces Twig's path() so every link keeps the Shoper iframe parameters
 * (shop, place, timestamp, hash, ...) of the current request.
 */
class PathFunction extends AbstractExtension
{
    protected $generator;
    protected $requestStack;

    public function __construct(RequestStack $requestStack, UrlGeneratorInterface $generator)
    {
        $this->requestStack = $requestStack;
        $this->generator    = $generator;
    }

    public function getFunctions()
    {
        return [
            new TwigFunction('path', [$this, 'getPath'], ['is_safe_callback' => [$this, 'isUrlGenerationSafe']]),
        ];
    }

    public function getPath(string $name, array $parameters = [], bool $relative = false)
    {
        $path = $this->generator->generate($name, $parameters, $relative ? UrlGeneratorInterface::RELATIVE_PATH : UrlGeneratorInterface::ABSOLUTE_PATH);

        return $this->appendRequestQuery($path);
    }

    /**
     * Appends the current request's query parameters, URL-encoded (the output is marked
     * HTML-safe, so raw values would allow reflected XSS). Parameters already present in
     * the generated URL win, and a "#fragment" stays at the end.
     */
    protected function appendRequestQuery(string $path): string
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request || str_contains((string) $request->server->get('REQUEST_URI'), '_profiler')) {
            return $path;
        }

        $extra = $request->query->all();
        if ([] === $extra) {
            return $path;
        }

        $fragment = '';
        if (false !== ($hashPos = strpos($path, '#'))) {
            $fragment = substr($path, $hashPos);
            $path     = substr($path, 0, $hashPos);
        }

        $existing = [];
        if (false !== ($queryPos = strpos($path, '?'))) {
            parse_str(substr($path, $queryPos + 1), $existing);
        }

        $query = http_build_query(array_diff_key($extra, $existing), '', '&', PHP_QUERY_RFC3986);
        if ('' === $query) {
            return $path . $fragment;
        }

        return $path . (false === $queryPos ? '?' : '&') . $query . $fragment;
    }

    public function isUrlGenerationSafe(Node $argsNode): array
    {
        // support named arguments
        $paramsNode = $argsNode->hasNode('parameters') ? $argsNode->getNode('parameters') : (
            $argsNode->hasNode(1) ? $argsNode->getNode(1) : null
        );

        if (null === $paramsNode || $paramsNode instanceof ArrayExpression && \count($paramsNode) <= 2 &&
            (!$paramsNode->hasNode(1) || $paramsNode->getNode(1) instanceof ConstantExpression)
        ) {
            return ['html'];
        }

        return [];
    }
}
