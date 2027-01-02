<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Repository\WikiSpaceRepositoryInterface;
use Nowo\WikiBundle\Template\WikiTemplatesInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

use function bin2hex;
use function random_bytes;
use function strtoupper;

/**
 * 2.19 demo: "Write postmortem" — a host flow that finds the space's postmortem template by purpose (the space's own
 * wins over the host's) and creates the page with the incident facts as variables.
 */
final class DemoPostmortemController extends AbstractController
{
    /** The "Write postmortem" button of the page header slot (a Symfony Form: REQ-TWIG-005). */
    public function button(string $spaceSlug): Response
    {
        return $this->render('wiki/_postmortem_button.html.twig', ['form' => $this->form($spaceSlug)->createView()]);
    }

    #[Route('/demo/wiki/{spaceSlug}/postmortem', name: 'app_demo_postmortem', methods: ['POST'])]
    public function write(Request $request, string $spaceSlug, WikiTemplatesInterface $templates, WikiSpaceRepositoryInterface $spaces): RedirectResponse
    {
        $user = $this->getUser();
        $form = $this->form($spaceSlug)->handleRequest($request);
        if (!$user instanceof UserInterface || !$form->isSubmitted() || !$form->isValid()) {
            throw new AccessDeniedHttpException();
        }
        // The demo's spaces are per user (space_scope: user).
        $space = $user instanceof User ? $spaces->findBySlug(WikiSpaceOwnerScope::User, (string) $user->getId(), $spaceSlug) : null;
        $actor = WikiUserRefs::fromUser($user);
        $found = $space !== null ? $templates->findByPurpose($space->getId(), 'postmortem', $actor, $request->getLocale()) : null;
        if ($space === null || $found === null) {
            throw new NotFoundHttpException();
        }
        $incident = 'INC-' . strtoupper(bin2hex(random_bytes(2)));
        $page     = $templates->createFromTemplate($space->getId(), $found->key, $actor, [
            'incident.id'    => $incident,
            'incident.title' => 'Checkout errors',
        ], null, null, $request->getLocale());

        return $this->redirectToRoute('nowo_wiki_page_view', ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->slug]);
    }

    private function form(string $spaceSlug): FormInterface
    {
        return $this->container->get('form.factory')->createNamedBuilder('demo_postmortem', FormType::class, null, [
            'action'        => $this->generateUrl('app_demo_postmortem', ['spaceSlug' => $spaceSlug]),
            'csrf_token_id' => 'demo_postmortem',
            'attr'          => ['data-testid' => 'demo-write-postmortem'],
        ])->add('write', SubmitType::class, ['label' => 'Write postmortem', 'attr' => ['class' => 'nowo-ui-btn nowo-ui-btn--outline']])->getForm();
    }
}
