<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Api\Controller;

use Nowo\WikiBundle\Api\Operation\WikiApiPageWriteOperations;
use Nowo\WikiBundle\Api\Security\WikiApiIdempotencyListener;
use Nowo\WikiBundle\Api\Security\WikiApiRequestListener;
use Nowo\WikiBundle\Api\Value\WikiApiTrashEntry;
use Nowo\WikiBundle\Api\Value\WikiApiWiki;
use Nowo\WikiBundle\Api\WikiApiInput;
use Nowo\WikiBundle\Entity\WikiPage;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_map;

/**
 * 1.24 (spec 218): page writes. Thin: parse, call one operation, answer with the page and the body's `warnings`.
 */
final readonly class WikiApiWriteController
{
    public function __construct(
        private WikiApiPageWriteOperations $pages,
        private int $maxBodyBytes,
    ) {
    }

    public function create(Request $request, string $wiki): JsonResponse
    {
        $input = WikiApiInput::fromRequest($request, $this->maxBodyBytes);

        return $this->answer($request, $input, $this->pages->create(WikiApiRequestListener::principalOf($request), $wiki, $input), Response::HTTP_CREATED);
    }

    public function update(Request $request, string $wiki, string $page): JsonResponse
    {
        $input = WikiApiInput::fromRequest($request, $this->maxBodyBytes);

        return $this->answer($request, $input, $this->pages->update(WikiApiRequestListener::principalOf($request), $wiki, $page, $input));
    }

    public function move(Request $request, string $wiki, string $page): JsonResponse
    {
        $input = WikiApiInput::fromRequest($request, $this->maxBodyBytes);

        return $this->answer($request, $input, $this->pages->move(WikiApiRequestListener::principalOf($request), $wiki, $page, $input));
    }

    public function archive(Request $request, string $wiki, string $page): JsonResponse
    {
        $input = WikiApiInput::fromRequest($request, $this->maxBodyBytes);

        return $this->answer($request, $input, $this->pages->archive(WikiApiRequestListener::principalOf($request), $wiki, $page, true));
    }

    public function unarchive(Request $request, string $wiki, string $page): JsonResponse
    {
        $input = WikiApiInput::fromRequest($request, $this->maxBodyBytes);

        return $this->answer($request, $input, $this->pages->archive(WikiApiRequestListener::principalOf($request), $wiki, $page, false));
    }

    public function restore(Request $request, string $wiki, string $page, string $number): JsonResponse
    {
        $input = WikiApiInput::fromRequest($request, $this->maxBodyBytes);

        return $this->answer($request, $input, $this->pages->restore(WikiApiRequestListener::principalOf($request), $wiki, $page, $number, $input));
    }

    /** 2.4: `POST …/pages/{page}/trash`. */
    public function trash(Request $request, string $wiki, string $page): JsonResponse
    {
        WikiApiInput::fromRequest($request, $this->maxBodyBytes);
        $entry = $this->pages->trash(WikiApiRequestListener::principalOf($request), $wiki, $page);
        WikiApiIdempotencyListener::target($request, $entry->wikiSlug, $page);

        return new JsonResponse($entry->toArray());
    }

    /** 2.4: `POST …/trash/{batch}/restore`. */
    public function trashRestore(Request $request, string $wiki, string $batch): JsonResponse
    {
        WikiApiInput::fromRequest($request, $this->maxBodyBytes);
        $entry = $this->pages->restoreTrashed(WikiApiRequestListener::principalOf($request), $wiki, $batch);
        WikiApiIdempotencyListener::target($request, $entry->wikiSlug, $entry->batch->rootPageId);

        return new JsonResponse($entry->toArray());
    }

    /** 2.4: `GET …/trash`. */
    public function trashList(Request $request, string $wiki): JsonResponse
    {
        [, $entries] = $this->pages->trashEntries(WikiApiRequestListener::principalOf($request), $wiki);

        return new JsonResponse(['batches' => array_map(static fn (WikiApiTrashEntry $entry): array => $entry->toArray(), $entries)]);
    }

    /**
     * @param array{0: array<string, mixed>, 1: WikiApiWiki, 2: WikiPage} $result
     */
    private function answer(Request $request, WikiApiInput $input, array $result, int $status = Response::HTTP_OK): JsonResponse
    {
        [$body, $wiki, $page] = $result;
        WikiApiIdempotencyListener::target($request, $wiki->slug, $page->getId());
        $warnings = $input->warnings();

        return new JsonResponse($warnings === [] ? $body : $body + ['warnings' => $warnings], $status);
    }
}
