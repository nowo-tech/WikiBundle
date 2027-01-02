<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Controller;

use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\Dto\WikiTemplateFormData;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Form\WikiIconPickerType;
use Nowo\WikiBundle\Form\WikiPostActionType;
use Nowo\WikiBundle\Form\WikiSpaceIconType;
use Nowo\WikiBundle\Form\WikiTemplateType;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Routing\WikiRouteLoader;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Security\WikiTokenGuard;
use Nowo\WikiBundle\Service\WikiPageIconService;
use Nowo\WikiBundle\Service\WikiPageNotFoundException;
use Nowo\WikiBundle\Template\WikiTemplateException;
use Nowo\WikiBundle\Template\WikiTemplateInput;
use Nowo\WikiBundle\Template\WikiTemplateInvalidException;
use Nowo\WikiBundle\Template\WikiTemplateLimitException;
use Nowo\WikiBundle\Template\WikiTemplateNotFoundException;
use Nowo\WikiBundle\Template\WikiTemplatePurposeTakenException;
use Nowo\WikiBundle\Template\WikiTemplateRenderer;
use Nowo\WikiBundle\Template\WikiTemplates;
use Nowo\WikiBundle\Template\WikiTemplateSummary;
use Nowo\WikiBundle\Template\WikiTemplateVersionConflictException;
use Nowo\WikiBundle\Template\WikiTemplateView;
use Nowo\WikiBundle\Transaction\WikiConflictAnswer;
use Nowo\WikiBundle\Ui\WikiPageFactory;
use Nowo\WikiBundle\Ui\WikiPages;
use Nowo\WikiBundle\ValueObject\WikiSpaceIcon;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

use function is_string;
use function trim;

/**
 * 2.19 (WK-TEMPLATES, `templates.enabled`): the template pages of a space, for its managers (View, Create, Edit and
 * Manage on the space, and the create / edit role gates; {@see WikiTemplates::canManage()}):
 *
 * | Route key | Path | |
 * |---|---|---|
 * | `space_templates` | `GET/POST …/spaces/{spaceSlug}/templates` | the list; `?new=1` the new-template form, POST creates |
 * | `space_template_edit` | `GET/POST …/templates/{templateId}/edit` | the edit form (optimistic: the version it opened on) |
 * | `space_template_delete` | `POST …/templates/{templateId}/delete` | |
 * | `page_save_as_template` | `POST …/pages/{pageSlug}/save-as-template` | then the edit form of the new template |
 *
 * Every refusal of rights, a template id of another space, a missing or purged one, and a space the person may not
 * view answer the **same** 404 (ID-oracle, design §5). POST forms carry the space's CSRF token
 * (`wiki_templates_<space id>`). Stateless.
 */
final class WikiTemplateController extends AbstractController
{
    use WikiCsrfTrait;

    /** A template id (lowercase UUID). */
    public const TEMPLATE_ID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /**
     * @param array<string, array{path: string, name: string}> $routes the configured routes
     * @param array<string, mixed> $iconPicker `page_icon` picker settings (as the page form)
     */
    public function __construct(
        private readonly WikiSpaceGuard $spaceGuard,
        private readonly WikiPageRepositoryInterface $pageRepository,
        private readonly WikiPageFactory $pageFactory,
        private readonly WikiPages $pages,
        private readonly array $routes = [],
        private readonly ?WikiTemplates $templates = null,
        private readonly ?TranslatorInterface $translator = null,
        private readonly ?WikiTokenGuard $tokenGuard = null,
        private readonly bool $pageIconField = false,
        private readonly array $iconPicker = [],
        private readonly ?WikiPageIconService $pageIcons = null,
        private readonly ?WikiConflictAnswer $conflicts = null,
    ) {
    }

    /** CSRF token id of the template forms of a space. */
    public static function csrfTokenId(WikiSpace $space): string
    {
        return 'wiki_templates_' . $space->getId();
    }

    /**
     * The list, the new-template form (`?new=1`) and its POST.
     *
     * @throws NotFoundHttpException without templates, or without the manage rights
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/templates', name: 'nowo_wiki_space_templates', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'space_templates'], methods: ['GET', 'POST'])]
    public function list(Request $request, string $spaceSlug): Response
    {
        [$templates, $user, $space] = $this->manager($spaceSlug);
        $actor                      = WikiUserRefs::fromUser($user);
        if ($request->isMethod('POST') || $request->query->getString('new') !== '') {
            $form = $this->templateForm(new WikiTemplateFormData(), $space, false);
            $form->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid()) {
                /** @var WikiTemplateFormData $data */
                $data = $form->getData();
                try {
                    $created = $templates->createTemplate($space->getId(), self::input($data), $actor);
                    $this->flash('success', new TranslatableMessage('wiki.template.created', ['%title%' => $created->title], WikiPages::DOMAIN));

                    return $this->redirectToRoute($this->routes['space_templates']['name'], ['spaceSlug' => $space->getSlug()]);
                } catch (WikiTemplateInvalidException|WikiTemplateLimitException|WikiTemplatePurposeTakenException|TransientStorageFailure $exception) {
                    return $this->refused($request, $space, null, $form, $exception);
                }
            }

            return $this->renderForm($space, null, $form, null, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
        }
        $list        = $templates->templates($space->getId(), $actor, $request->getLocale());
        $deleteForms = [];
        foreach ($list as $template) {
            if (!$template->isHost()) {
                $deleteForms[$template->key] = $this->postForm(self::csrfTokenId($space));
            }
        }

        return $this->renderWikiPage('space_templates', $this->pageFactory->spaceTemplates($space, $list, $deleteForms));
    }

    /**
     * The edit form of a space template and its POST.
     *
     * @throws NotFoundHttpException without templates, without the manage rights or for a template of no space of theirs
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/templates/{templateId}/edit', name: 'nowo_wiki_space_template_edit', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'templateId' => self::TEMPLATE_ID], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'space_template_edit'], methods: ['GET', 'POST'])]
    public function edit(Request $request, string $spaceSlug, string $templateId): Response
    {
        [$templates, $user, $space] = $this->manager($spaceSlug);
        $actor                      = WikiUserRefs::fromUser($user);
        $view                       = $templates->template($space->getId(), $templateId, $actor, $request->getLocale());
        if (!$view instanceof WikiTemplateView || $view->summary->isHost()) {
            throw new NotFoundHttpException('Template not found.');
        }
        $summary = $view->summary;
        $form    = $this->templateForm(new WikiTemplateFormData($summary->title, $view->bodyMarkdown, $summary->icon, $summary->purpose, $summary->version ?? 1), $space, true);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var WikiTemplateFormData $data */
            $data = $form->getData();
            try {
                $templates->updateTemplate($space->getId(), $templateId, self::input($data), $data->version, $actor);
                $this->flash('success', new TranslatableMessage('wiki.template.saved', ['%title%' => $data->title], WikiPages::DOMAIN));

                return $this->redirectToRoute($this->routes['space_templates']['name'], ['spaceSlug' => $space->getSlug()]);
            } catch (WikiTemplateNotFoundException) {
                throw new NotFoundHttpException('Template not found.');
            } catch (WikiTemplateInvalidException|WikiTemplatePurposeTakenException|WikiTemplateVersionConflictException|TransientStorageFailure $exception) {
                return $this->refused($request, $space, $summary, $form, $exception);
            }
        }

        return $this->renderForm($space, $summary, $form, null, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /**
     * Deletes a space template (a template already gone is answered as done).
     *
     * @throws NotFoundHttpException without templates or without the manage rights
     * @throws AccessDeniedHttpException without a valid token
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/templates/{templateId}/delete', name: 'nowo_wiki_space_template_delete', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'templateId' => self::TEMPLATE_ID], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'space_template_delete'], methods: ['POST'])]
    public function delete(Request $request, string $spaceSlug, string $templateId): RedirectResponse
    {
        [$templates, $user, $space] = $this->manager($spaceSlug);
        if (!$this->isValidCsrf($request, self::csrfTokenId($space))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
        $templates->deleteTemplate($space->getId(), $templateId, WikiUserRefs::fromUser($user));
        $this->flash('success', new TranslatableMessage('wiki.template.deleted', [], WikiPages::DOMAIN));

        return $this->redirectToRoute($this->routes['space_templates']['name'], ['spaceSlug' => $space->getSlug()]);
    }

    /**
     * "Save as template": a template from the page's current revision, then its edit form.
     *
     * @throws NotFoundHttpException without templates, without the manage rights, or for a page the person may not read
     * @throws AccessDeniedHttpException without a valid token
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/save-as-template', name: 'nowo_wiki_page_save_as_template', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'pageSlug' => WikiRouteLoader::PAGE_SLUG], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'page_save_as_template'], methods: ['POST'])]
    public function saveAsTemplate(Request $request, string $spaceSlug, string $pageSlug): Response
    {
        [$templates, $user, $space] = $this->manager($spaceSlug);
        // The token first (audit ZWC-5): a wrong token never tells whether a page slug exists.
        if (!$this->isValidCsrf($request, self::csrfTokenId($space))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
        // Missing, archived or not readable: the same 404.
        $page = $this->pageRepository->findBySlug($space, $pageSlug);
        if (!$page instanceof WikiPage || $page->isArchived()) {
            throw new NotFoundHttpException('Page not found.');
        }
        $back = ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()];
        try {
            $created = $templates->saveAsTemplate($page->getId(), WikiUserRefs::fromUser($user));
        } catch (WikiPageNotFoundException|WikiTemplateNotFoundException) {
            throw new NotFoundHttpException('Page not found.');
        } catch (TransientStorageFailure $failure) {
            // A lock conflict: 409 + X-Conflict-Code (Retry-After for CONFLICT_001), as every template write (ZWC-4).
            return ($this->conflicts ?? new WikiConflictAnswer())->answer($request, $failure) ?? throw $failure;
        } catch (WikiTemplateInvalidException|WikiTemplateLimitException|WikiTemplatePurposeTakenException $exception) {
            $this->flash('error', $this->refusal($exception));

            return $this->redirectToRoute($this->routes['page_view']['name'], $back);
        }
        $this->flash('success', new TranslatableMessage('wiki.template.created', ['%title%' => $created->title], WikiPages::DOMAIN));

        return $this->redirectToRoute($this->routes['space_template_edit']['name'], ['spaceSlug' => $space->getSlug(), 'templateId' => $created->key]);
    }

    /**
     * The service, the person and the space when the person manages its templates; one 404 for every other case.
     *
     * @throws NotFoundHttpException
     *
     * @return array{0: WikiTemplates, 1: UserInterface, 2: WikiSpace}
     */
    private function manager(string $spaceSlug): array
    {
        $templates = $this->templates ?? throw new NotFoundHttpException('Not found.');
        $user      = $this->tokenGuard instanceof WikiTokenGuard && !$this->tokenGuard->isTokenTrusted() ? null : $this->getUser();
        if (!$user instanceof UserInterface) {
            throw new AccessDeniedHttpException('Authentication required.');
        }
        $space = $this->spaceGuard->requireSpace($user, $spaceSlug);
        if (!$templates->canManage($user, $space)) {
            throw new NotFoundHttpException('Space not found.');
        }

        return [$templates, $user, $space];
    }

    private static function input(WikiTemplateFormData $data): WikiTemplateInput
    {
        $icon    = is_string($data->icon) && trim($data->icon) !== '' ? trim($data->icon) : null;
        $purpose = is_string($data->purpose) && trim($data->purpose) !== '' ? trim($data->purpose) : null;

        return new WikiTemplateInput($data->title, $data->bodyMarkdown, $icon, $purpose);
    }

    /**
     * @return FormInterface<WikiTemplateFormData>
     */
    private function templateForm(WikiTemplateFormData $data, WikiSpace $space, bool $edit): FormInterface
    {
        $iconField = $this->pageIconField && $this->pageIcons instanceof WikiPageIconService;

        return $this->createForm(WikiTemplateType::class, $data, [
            'csrf_token_id'      => self::csrfTokenId($space),
            'edit'               => $edit,
            'icon_field'         => $iconField,
            'icon_field_type'    => ($this->iconPicker['page']['picker'] ?? 'text') === 'icon_selector' ? WikiIconPickerType::class : WikiSpaceIconType::class,
            'icon_field_options' => ['allowed_prefixes' => $this->iconPicker['page']['prefixes'] ?? WikiSpaceIcon::DEFAULT_PREFIXES],
        ]);
    }

    /**
     * @param FormInterface<WikiTemplateFormData> $form
     */
    private function renderForm(WikiSpace $space, ?WikiTemplateSummary $summary, FormInterface $form, ?string $error, int $status): Response
    {
        $response = $this->renderWikiPage('space_template_edit', [
            'page'         => $this->pageFactory->templateForm($space, $summary, $form->createView()),
            'error'        => $error,
            'placeholders' => WikiTemplateRenderer::BUILT_INS,
        ]);

        return $response->setStatusCode($status);
    }

    /**
     * The form again with the reason of a refused write: 422 for an invalid field or the space's cap, 409 for a taken
     * purpose or a stale version; a lock conflict answers 409 with the REQ-RUNTIME-003 rule 6 headers (`X-Conflict-Code`,
     * `Retry-After` for `CONFLICT_001`: nothing was written; {@see WikiConflictAnswer}), audit ZWC-4.
     *
     * @param FormInterface<WikiTemplateFormData> $form
     */
    private function refused(Request $request, WikiSpace $space, ?WikiTemplateSummary $summary, FormInterface $form, WikiTemplateException|TransientStorageFailure $exception): Response
    {
        $status   = $exception instanceof WikiTemplateInvalidException || $exception instanceof WikiTemplateLimitException ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_CONFLICT;
        $response = $this->renderForm($space, $summary, $form, $this->refusal($exception), $status);
        $conflict = $exception instanceof TransientStorageFailure ? ($this->conflicts ?? new WikiConflictAnswer())->answer($request, $exception) : null;
        if ($conflict instanceof Response) {
            $response->setStatusCode($conflict->getStatusCode());
            foreach (['Retry-After', 'X-Conflict-Code', 'Cache-Control'] as $name) {
                if ($conflict->headers->has($name)) {
                    $response->headers->set($name, $conflict->headers->get($name));
                }
            }
        }

        return $response;
    }

    /** The sentence of a refused template write. */
    private function refusal(WikiTemplateException|TransientStorageFailure $exception): string
    {
        $key = match (true) {
            $exception instanceof WikiTemplateLimitException           => 'wiki.template.error.limit_reached',
            $exception instanceof WikiTemplatePurposeTakenException    => 'wiki.template.error.purpose_taken',
            $exception instanceof WikiTemplateVersionConflictException => 'wiki.template.error.version_conflict',
            $exception instanceof WikiTemplateInvalidException         => 'wiki.template.error.invalid_' . $exception->field,
            default                                                    => 'wiki.template.error.conflict',
        };
        $params = $exception instanceof WikiTemplateLimitException ? ['%count%' => $exception->limit] : [];

        return $this->translator?->trans($key, $params, WikiPages::DOMAIN) ?? $key;
    }

    private function postForm(string $tokenId): FormView
    {
        return $this->container->get('form.factory')->createNamed('', WikiPostActionType::class, null, ['csrf_token_id' => $tokenId])->createView();
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function renderWikiPage(string $page, array $vars): Response
    {
        return new Response($this->renderView($this->pages->template($page), $this->pages->context($vars)));
    }

    private function flash(string $type, string|TranslatableMessage $message): void
    {
        $this->addFlash($type, $message instanceof TranslatableMessage && $this->translator instanceof TranslatorInterface ? $message->trans($this->translator) : $message);
    }
}
