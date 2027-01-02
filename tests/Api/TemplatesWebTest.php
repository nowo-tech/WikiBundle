<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api;

use Closure;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\TransactionDoctrine\Symfony\Conflict\ConflictResponsePolicy;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageTemplate;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Transaction\WikiConflictAnswer;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

use function array_values;
use function str_ends_with;
use function str_repeat;

/**
 * 2.19 (WK-TEMPLATES): the template pages and "New page" from a template through a host kernel — the managers' CRUD
 * with CSRF and the version check, Save as template, the template choice of "New page", and the one 404 of every
 * refusal (a person without Manage meets template pages that do not exist).
 */
final class TemplatesWebTest extends ApiTestCase
{
    /** @var array<string, mixed> */
    protected static array $wikiConfig = [
        'templates' => ['enabled' => true, 'max_per_space' => 3],
        'tree'      => ['enabled' => true],
        'page_icon' => ['form_field' => true],
    ];

    protected static bool $slugLocator = true;

    public function testAManagerCreatesEditsAndDeletesTemplates(): void
    {
        $this->signIn($this->ana);
        $crawler = $this->client->request('GET', '/tools/wiki/spaces/eng/templates');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filterXPath('//*[@data-testid="wiki-templates-page"]'));

        $crawler = $this->client->request('GET', '/tools/wiki/spaces/eng/templates?new=1');
        $this->client->submit($this->form($crawler), $this->fields($crawler, ['title' => 'Weekly {{date}}', 'purpose' => 'weekly', 'bodyMarkdown' => "## Notes\n{{author}}", 'icon' => 'tabler:calendar']));
        self::assertSame(302, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $template = $this->template('weekly');
        self::assertSame('tabler:calendar', $template->getIcon(), 'the icon field of the template form');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Weekly {{date}}', (string) $this->client->getResponse()->getContent());

        // The same purpose again: refused with the reason, nothing written.
        $crawler = $this->client->request('GET', '/tools/wiki/spaces/eng/templates?new=1');
        $this->client->submit($this->form($crawler), $this->fields($crawler, ['title' => 'Other', 'purpose' => 'weekly', 'bodyMarkdown' => 'x']));
        self::assertSame(409, $this->client->getResponse()->getStatusCode(), 'a taken purpose is a conflict (audit ZWC-4)');
        self::assertCount(1, $this->client->getCrawler()->filterXPath('//*[@data-testid="wiki-template-error"]'));

        // Edit with the version it opened on; a second save from the same stale form is a conflict.
        $edit  = '/tools/wiki/spaces/eng/templates/' . $template->getId() . '/edit';
        $stale = $this->client->request('GET', $edit);
        $this->client->submit($this->form($stale), $this->fields($stale, ['title' => 'Weekly sync']));
        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        $this->client->submit($this->form($stale), $this->fields($stale, ['title' => 'Lost update']));
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertSame('Weekly sync', $this->template('weekly')->getTitle());

        // Delete through the list's form (POST + CSRF); a wrong token is refused.
        $this->client->request('POST', '/tools/wiki/spaces/eng/templates/' . $template->getId() . '/delete', ['_token' => 'wrong']);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $list = $this->client->request('GET', '/tools/wiki/spaces/eng/templates');
        $this->client->submit($list->filterXPath('//form[contains(@action, "/' . $template->getId() . '/delete")]')->form());
        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->wikiEm()->getRepository(WikiPageTemplate::class)->find($template->getId()));
    }

    public function testSaveAsTemplateAndNewPageFromATemplate(): void
    {
        $this->page($this->eng, 'Incident review', "## Timeline\nWhat happened on {{date}}");
        $this->signIn($this->ana);
        $view = $this->client->request('GET', '/tools/wiki/spaces/eng/pages/incident-review');
        $save = $view->filterXPath('//form[contains(@action, "/pages/incident-review/save-as-template")]');
        self::assertCount(1, $save);
        $this->client->submit($save->form());
        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('/edit', (string) $this->client->getResponse()->headers->get('Location'));
        $templates = $this->wikiEm()->getRepository(WikiPageTemplate::class)->findAll();
        self::assertCount(1, $templates);

        $new    = $this->client->request('GET', '/tools/wiki/spaces/eng/pages/new');
        $choice = $new->filterXPath('//*[@data-testid="wiki-new-page-template"]');
        self::assertCount(1, $choice);
        self::assertStringContainsString('Incident review', $choice->text());
        $form   = $new->filterXPath('//form')->reduce(static fn (Crawler $f): bool => $f->filterXPath('.//*[@data-testid="wiki-new-page-template"]')->count() > 0)->form();
        $values = [];
        foreach ($form->all() as $name => $field) {
            if (str_ends_with($name, '[template]') || $name === 'template') {
                $values[$name] = array_values($templates)[0]->getId();
            }
            if (str_ends_with($name, '[title]') || $name === 'title') {
                $values[$name] = 'Outage 7';
            }
        }
        $this->client->submit($form, $values);
        self::assertSame(302, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $page = $this->wikiEm()->getRepository(WikiPage::class)->findOneBy(['slug' => 'outage-7']);
        self::assertInstanceOf(WikiPage::class, $page);
        self::assertStringContainsString('## Timeline', (string) $page->getCurrentRevision()?->getContentMarkdown());
        self::assertStringNotContainsString('{{date}}', (string) $page->getCurrentRevision()?->getContentMarkdown(), 'the placeholders are filled when the page is created');
    }

    public function testEveryRefusalIsTheSameNotFound(): void
    {
        $this->signIn($this->ana);
        $this->client->request('GET', '/tools/wiki/spaces/eng/templates?new=1');
        $crawler = $this->client->getCrawler();
        $this->client->submit($this->form($crawler), $this->fields($crawler, ['title' => 'Secret template', 'bodyMarkdown' => 'x']));
        $template = $this->wikiEm()->getRepository(WikiPageTemplate::class)->findOneBy(['title' => 'Secret template']);
        self::assertInstanceOf(WikiPageTemplate::class, $template);

        // Bob views eng but does not manage it.
        $this->signIn($this->bob);
        $this->client->catchExceptions(false);
        $missing = $this->refusal('GET', '/tools/wiki/spaces/no-such-space/templates');
        foreach ([
            ['GET', '/tools/wiki/spaces/eng/templates'],
            ['GET', '/tools/wiki/spaces/eng/templates?new=1'],
            ['GET', '/tools/wiki/spaces/eng/templates/' . $template->getId() . '/edit'],
        ] as [$method, $path]) {
            self::assertSame($missing[1], $this->refusal($method, $path)[1], $path);
        }
        $this->client->catchExceptions(true);
        $new = $this->client->request('GET', '/tools/wiki/spaces/eng/pages/new');
        self::assertCount(0, $new->filterXPath('//*[@data-testid="wiki-new-page-template"]'), 'no template field without the use rights');
        self::assertStringNotContainsString('Secret template', (string) $this->client->getResponse()->getContent());

        // Ana's template id under another space of hers: not found.
        ApiTestHost::$grants['u-ana']['ops'] = ApiTestHost::all();
        $this->signIn($this->ana);
        $this->client->request('GET', '/tools/wiki/spaces/ops/templates/' . $template->getId() . '/edit');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        ApiTestHost::$grants['u-ana']['eng'] = [WikiAction::View, WikiAction::Create, WikiAction::Edit];
        $this->client->request('GET', '/tools/wiki/spaces/eng/templates');
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'no Manage');
    }

    public function testTheRefusalsOfTheManagersWrites(): void
    {
        $this->signIn($this->ana);
        // The storage failing for a moment (the write's own Manage check, the second of the POST): the form again, nothing written.
        $crawler                   = $this->client->request('GET', '/tools/wiki/spaces/eng/templates?new=1');
        $checks                    = 0;
        ApiTestHost::$raceOnManage = static function () use (&$checks): bool {
            if (++$checks < 2) {
                return false;
            }

            throw new TransientStorageFailure();
        };
        $this->client->submit($this->form($crawler), $this->fields($crawler, ['title' => 'Flaky', 'purpose' => 'flaky', 'bodyMarkdown' => 'x']));
        // Audit ZWC-4: 409 with the REQ-RUNTIME-003 rule 6 headers (nothing was written: CONFLICT_001, Retry-After).
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertSame('CONFLICT_001', $this->client->getResponse()->headers->get('X-Conflict-Code'));
        self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));
        self::assertCount(1, $this->client->getCrawler()->filterXPath('//*[@data-testid="wiki-template-error"]'));
        self::assertSame(0, (int) $this->wikiEm()->getConnection()->fetchOne("SELECT COUNT(*) FROM wiki_page_templates WHERE purpose = 'flaky'"));

        // Too many placeholders: refused with the field's reason.
        $crawler = $this->client->request('GET', '/tools/wiki/spaces/eng/templates?new=1');
        $this->client->submit($this->form($crawler), $this->fields($crawler, ['title' => 'Many', 'bodyMarkdown' => str_repeat('{{date}} ', 101)]));
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('too many placeholders', (string) $this->client->getResponse()->getContent());

        // A template deleted while its form is open: the save is a 404.
        $crawler = $this->client->request('GET', '/tools/wiki/spaces/eng/templates?new=1');
        $this->client->submit($this->form($crawler), $this->fields($crawler, ['title' => 'Gone soon', 'purpose' => 'gone', 'bodyMarkdown' => 'x']));
        $gone = $this->template('gone');
        $edit = $this->client->request('GET', '/tools/wiki/spaces/eng/templates/' . $gone->getId() . '/edit');
        $this->wikiEm()->getConnection()->executeStatement('DELETE FROM wiki_page_templates WHERE id = ?', [$gone->getId()]);
        $this->client->submit($this->form($edit), $this->fields($edit, ['title' => 'Too late']));
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        // ... and deleted between the form's read and its write (the third Manage check of the POST): the same 404.
        $crawler = $this->client->request('GET', '/tools/wiki/spaces/eng/templates?new=1');
        $this->client->submit($this->form($crawler), $this->fields($crawler, ['title' => 'Raced', 'purpose' => 'raced', 'bodyMarkdown' => 'x']));
        $raced                     = $this->template('raced');
        $edit                      = $this->client->request('GET', '/tools/wiki/spaces/eng/templates/' . $raced->getId() . '/edit');
        $checks                    = 0;
        $db                        = $this->wikiEm()->getConnection();
        ApiTestHost::$raceOnManage = static function () use (&$checks, $db, $raced): bool {
            if (++$checks < 3) {
                return false;
            }
            $db->executeStatement('DELETE FROM wiki_page_templates WHERE id = ?', [$raced->getId()]);

            return true;
        };
        $this->client->submit($this->form($edit), $this->fields($edit, ['title' => 'Too late']));
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertSame(3, $checks);

        // Save as template: an archived page and a page the person may not read are missing; a wrong token is refused.
        $archived = $this->page($this->eng, 'Old notes', 'x');
        $this->wikiEm()->getConnection()->executeStatement('UPDATE wiki_pages SET archived_at = CURRENT_TIMESTAMP WHERE id = ?', [$archived->getId()]);
        $this->page($this->eng, 'Board minutes', 'x');
        $this->page($this->eng, 'Retro', "## Went well\n{{author}}");
        // The token is checked first (audit ZWC-5): a wrong one is 403 whether the page exists or not.
        foreach (['old-notes', 'retro', 'no-such-page'] as $slug) {
            $this->client->request('POST', '/tools/wiki/spaces/eng/pages/' . $slug . '/save-as-template', ['_token' => 'wrong']);
            self::assertSame(403, $this->client->getResponse()->getStatusCode(), $slug);
        }
        $view  = $this->client->request('GET', '/tools/wiki/spaces/eng/pages/board-minutes');
        $token = $view->filterXPath('//form[contains(@action, "/pages/board-minutes/save-as-template")]')->form()->getValues()['_token'] ?? '';
        // With the space's token: missing, archived and unreadable are the same 404.
        foreach (['no-such-page', 'old-notes'] as $slug) {
            $this->client->request('POST', '/tools/wiki/spaces/eng/pages/' . $slug . '/save-as-template', ['_token' => $token]);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $slug);
        }
        ApiTestHost::$hiddenPages = ['board-minutes'];
        $this->client->request('POST', '/tools/wiki/spaces/eng/pages/board-minutes/save-as-template', ['_token' => $token]);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        ApiTestHost::$hiddenPages = [];

        // A lock conflict while saving as template: 409 with the rule 6 headers, nothing written (audit ZWC-4).
        $before                    = (int) $this->wikiEm()->getConnection()->fetchOne('SELECT COUNT(*) FROM wiki_page_templates');
        $checks                    = 0;
        ApiTestHost::$raceOnManage = static function () use (&$checks): bool {
            if (++$checks < 2) {
                return false;
            }

            throw new TransientStorageFailure();
        };
        $this->client->request('POST', '/tools/wiki/spaces/eng/pages/board-minutes/save-as-template', ['_token' => $token]);
        ApiTestHost::$raceOnManage = null;
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertSame('CONFLICT_001', $this->client->getResponse()->headers->get('X-Conflict-Code'));
        self::assertSame($before, (int) $this->wikiEm()->getConnection()->fetchOne('SELECT COUNT(*) FROM wiki_page_templates'));

        // The space is full (templates.max_per_space: 3): Save as template goes back to the page with the reason.
        foreach (['One', 'Two', 'Three'] as $title) {
            $crawler = $this->client->request('GET', '/tools/wiki/spaces/eng/templates?new=1');
            $this->client->submit($this->form($crawler), $this->fields($crawler, ['title' => $title, 'bodyMarkdown' => 'x']));
        }
        $view = $this->client->request('GET', '/tools/wiki/spaces/eng/pages/retro');
        $this->client->submit($view->filterXPath('//form[contains(@action, "/pages/retro/save-as-template")]')->form());
        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        self::assertStringEndsWith('/pages/retro', (string) $this->client->getResponse()->headers->get('Location'));
        $this->client->followRedirect();
        self::assertStringContainsString('already has 3 templates', (string) $this->client->getResponse()->getContent());

        // Without a person: no template page.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/tools/wiki/spaces/eng/templates');
        self::assertNotSame(200, $this->client->getResponse()->getStatusCode());
    }

    public function testTemplateConflictsFollowTheHostPolicy(): void
    {
        // Audit ZWC-v-1: the host's conflict policy (here 503 and Retry-After 7) shapes the template conflict answers.
        $this->client->disableReboot();
        self::getContainer()->set(WikiConflictAnswer::class, new WikiConflictAnswer(new ConflictResponsePolicy(503, 7)));
        $this->signIn($this->ana);
        $this->page($this->eng, 'Retro', 'x');
        $failing = static function (): Closure {
            $checks = 0;

            return static function () use (&$checks): bool {
                if (++$checks < 2) {
                    return false;
                }

                throw new TransientStorageFailure();
            };
        };

        $crawler                   = $this->client->request('GET', '/tools/wiki/spaces/eng/templates?new=1');
        ApiTestHost::$raceOnManage = $failing();
        $this->client->submit($this->form($crawler), $this->fields($crawler, ['title' => 'Flaky', 'bodyMarkdown' => 'x']));
        self::assertSame(503, $this->client->getResponse()->getStatusCode());
        self::assertSame('7', $this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame('CONFLICT_001', $this->client->getResponse()->headers->get('X-Conflict-Code'));

        $view                      = $this->client->request('GET', '/tools/wiki/spaces/eng/pages/retro');
        $form                      = $view->filterXPath('//form[contains(@action, "/pages/retro/save-as-template")]')->form();
        ApiTestHost::$raceOnManage = $failing();
        $this->client->submit($form);
        self::assertSame(503, $this->client->getResponse()->getStatusCode());
        self::assertSame('7', $this->client->getResponse()->headers->get('Retry-After'));
    }

    private function template(string $purpose): WikiPageTemplate
    {
        $this->wikiEm()->clear();
        $template = $this->wikiEm()->getRepository(WikiPageTemplate::class)->findOneBy(['purpose' => $purpose]);
        self::assertInstanceOf(WikiPageTemplate::class, $template);

        return $template;
    }

    private function form(Crawler $crawler): Form
    {
        return $crawler->filterXPath('//form')->reduce(static fn (Crawler $f): bool => $f->filterXPath('.//*[contains(@name, "bodyMarkdown")]')->count() > 0)->form();
    }

    /**
     * The form's field names for the given short names.
     *
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    private function fields(Crawler $crawler, array $values): array
    {
        $out = [];
        foreach ($this->form($crawler)->all() as $name => $field) {
            foreach ($values as $short => $value) {
                if ($name === $short || str_ends_with((string) $name, '[' . $short . ']')) {
                    $out[(string) $name] = $value;
                }
            }
        }

        return $out;
    }

    /** @return array{class-string, int} */
    private function refusal(string $method, string $path): array
    {
        try {
            $this->client->request($method, $path);
        } catch (HttpExceptionInterface $exception) {
            self::assertStringNotContainsString('Secret template', $exception->getMessage());

            return [$exception::class, $exception->getStatusCode()];
        }
        self::fail($path . ' answered ' . $this->client->getResponse()->getStatusCode());
    }

    private function signIn(TestUserEntity $user): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($user, 'main');
    }
}
