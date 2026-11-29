<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use Nowo\WikiBundle\Form\WikiSearchType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;

use function hash;
use function in_array;
use function is_string;
use function mb_substr;
use function trim;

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
    ) {
    }

    public function spaces(Request $request, string $scope): Response
    {
        $owner  = $this->scope($scope);
        $spaces = $this->reader->spaces($owner);
        if ($spaces === []) {
            throw new NotFoundHttpException();
        }
        $query     = $request->query->get('q');
        $query     = is_string($query) ? mb_substr(trim($query), 0, 200) : '';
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
            'results'     => $query === '' ? null : $this->search->search($owner, $query, $this->searchLimit, $spaceSlug),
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
        $response->setMaxAge($this->maxAge);
        if ($this->maxAge === 0) {
            $response->headers->addCacheControlDirective('no-cache');
        }
        $response->setEtag(hash('sha256', (string) $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }
}
