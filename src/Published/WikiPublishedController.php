<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use Nowo\WikiBundle\Form\WikiSearchType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Twig\Environment;

use function bin2hex;
use function filter_var;
use function hash;
use function in_array;
use function inet_pton;
use function is_string;
use function max;
use function mb_strlen;
use function mb_substr;
use function strlen;
use function substr;
use function time;
use function trim;

use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_IP;

/**
 * 2.3 (`published_spaces`): the anonymous, read-only pages of the `nowo_wiki_published` routes — the owner's
 * published spaces (with `?q=`: the search over their public pages), a space's public index and a public page.
 *
 * Anything hidden — an unknown `{scope}`, an owner without a published space, another owner's space, a page that is not
 * public — is the same 404, never 403. Answers carry `Cache-Control: public, max-age=<max_age>` and a strong `ETag`
 * (304 when it matches); nothing reads or starts a session (the search form is GET without CSRF). No comment, history,
 * author or editor data. Stateless (worker mode).
 */
final readonly class WikiPublishedController
{
    public function __construct(
        private WikiPublishedReaderInterface $reader,
        private WikiPublishedArticleSearchInterface $search,
        private WikiPublishedScopeResolverInterface $scopes,
        private Environment $twig,
        private FormFactoryInterface $forms,
        private string $layout = '@NowoWikiBundle/published/layout.html.twig',
        private int $maxAge = 300,
        private int $searchLimit = 20,
        private int $searchMinLength = WikiPublishedArticleSearch::DEFAULT_MIN_LENGTH,
        private ?RateLimiterFactoryInterface $searchRateLimiter = null,
    ) {
    }

    public function spaces(Request $request, string $scope): Response
    {
        $query    = $request->query->get('q');
        $query    = is_string($query) ? mb_substr(trim($query), 0, 200) : '';
        $tooShort = $query !== '' && mb_strlen($query) < $this->searchMinLength;
        if ($query !== '' && !$tooShort && $this->searchRateLimiter instanceof RateLimiterFactoryInterface) {
            // Audit ZEM-L1 / host request: the host's limiter, per client address, on searches only (pages and indexes
            // are cacheable), before anything is read: the same answer for a known and an unknown scope.
            $limit = $this->searchRateLimiter->create('nowo_wiki_published:' . self::clientKey($request->getClientIp()))->consume();
            if (!$limit->isAccepted()) {
                return new Response('Too Many Requests', Response::HTTP_TOO_MANY_REQUESTS, [
                    'Retry-After'   => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()),
                    'Cache-Control' => 'no-store',
                    'Content-Type'  => 'text/plain; charset=UTF-8',
                ]);
            }
        }
        $owner  = $this->scope($scope);
        $spaces = $this->reader->spaces($owner);
        if ($spaces === []) {
            throw new NotFoundHttpException();
        }
        $spaceSlug = $request->query->get('space');
        $slugs     = [];
        foreach ($spaces as $space) {
            $slugs[] = $space->slug;
        }
        $spaceSlug = is_string($spaceSlug) && in_array($spaceSlug, $slugs, true) ? $spaceSlug : null;
        $form      = $this->forms->create(WikiSearchType::class, ['q' => $query, 'space' => $spaceSlug], [
            'action'         => $request->getBaseUrl() . $request->getPathInfo(),
            'query_required' => false,
        ]);

        return $this->respond($request, '@NowoWikiBundle/published/spaces.html.twig', [
            'scope'       => $scope,
            'spaces'      => $spaces,
            'query'       => $query,
            'too_short'   => $tooShort,
            'min_length'  => $this->searchMinLength,
            'results'     => $query === '' ? null : ($tooShort ? [] : $this->search->search($owner, $query, $this->searchLimit, $spaceSlug)),
            'search_form' => $form->createView(),
        ]);
    }

    public function space(Request $request, string $scope, string $spaceSlug): Response
    {
        $index = $this->reader->space($this->scope($scope), $spaceSlug);
        if (!$index instanceof WikiPublishedSpaceIndex) {
            throw new NotFoundHttpException();
        }

        return $this->respond($request, '@NowoWikiBundle/published/space.html.twig', ['scope' => $scope, 'index' => $index]);
    }

    public function page(Request $request, string $scope, string $spaceSlug, string $pageSlug): Response
    {
        $view = $this->reader->page($this->scope($scope), $spaceSlug, $pageSlug);
        if (!$view instanceof WikiPublishedPageView) {
            throw new NotFoundHttpException();
        }

        return $this->respond($request, '@NowoWikiBundle/published/page.html.twig', ['scope' => $scope, 'view' => $view]);
    }

    /**
     * Audit ZEM-v-I1: the limiter key of a client address — an IPv6 address by its /64 (one host usually owns the whole
     * prefix), an IPv4 address as it is. Behind a proxy the address is the proxy's unless `trusted_proxies` is set.
     */
    public static function clientKey(?string $ip): string
    {
        if ($ip === null || $ip === '') {
            return 'unknown';
        }
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? inet_pton($ip) : false;

        return is_string($packed) && strlen($packed) === 16 ? 'v6:' . bin2hex(substr($packed, 0, 8)) : $ip;
    }

    /** @throws NotFoundHttpException */
    private function scope(string $segment): WikiPublishedScope
    {
        return $this->scopes->resolve($segment) ?? throw new NotFoundHttpException();
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function respond(Request $request, string $template, array $vars): Response
    {
        $response = new Response($this->twig->render($template, ['layout' => $this->layout] + $vars));
        $response->setPublic();
        // Audit ZEM-I2: the texts follow the request locale, which a host may take from Accept-Language.
        $response->setVary('Accept-Language');
        $response->setMaxAge($this->maxAge);
        if ($this->maxAge === 0) {
            $response->headers->addCacheControlDirective('no-cache');
        }
        $response->setEtag(hash('sha256', (string) $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }
}
