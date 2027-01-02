# FrankenPHP worker mode audit (kernel not reset between requests)

| Field | Value |
|-------|-------|
| Package | `nowo-tech/wiki-bundle` (`symfony-bundle`) |
| Audited revision | `v1.3.4` / `f9ccad7` |
| Audit date | 2026-09-23 |
| Method | Manual review of every PHP file under `src/` (DI extension, compiler pass, `services.yaml`, controller, services, repositories, Doctrine listener, security, AI services, interchange, form type, route loader, commands); entities, DTOs and enums skimmed |
| Remediation (2026-09-23) | W-01, W-02, W-03 and W-04 fixed (uncommitted, `[Unreleased]`); W-05 unchanged (Info). Regression tests simulate consecutive requests on one container without `reset()` |
| Re-audit (2026-10-30, 1.9.0) | Every class added or changed for 1.9.0 (space-aware access, tenant paths, page links, attachments, restore / unarchive, events, editor options event, `WikiPostActionType`) re-read: all new services are `final readonly` or hold only `readonly` constructor arguments; no memo cache, static property or `ResetInterface` needed. Host hooks (`WikiSpaceAccessCheckerInterface`, `WikiSpaceLocatorInterface`, `WikiObjectLinkResolverInterface`, `WikiAttachmentStorageInterface`, `WikiAttachmentScannerInterface`, `WikiAttachmentLimitsProviderInterface`) must stay stateless or implement `ResetInterface` (see usage recommendations) |
| Re-audit (2026-11-11, 1.29.1, REQ-RUNTIME-002) | Request memos were emptied only by `kernel.reset` (W-06, security; only where the services resetter does not run — host removes or bypasses it, `messenger:consume --no-reset`, long-running commands; the stock kernel runs it before every request even with `FRANKENPHP_RESET_KERNEL=false`): fixed with `Service\WikiRequestBoundaryResetter` and a request-scoped space-checker memo; worker test `tests/Api/LegacySpaceCheckerWorkerTest.php` |
| Re-audit (2026-11-13, 1.36.0, REQ-ARCH-001) | New state: `Doctrine\WikiEntityManager` (opt-in private manager: dropped at every main request start / `kernel.terminate` / `console.terminate` / Messenger handled or failed through `WikiRequestBoundaryResetter`, last after the memos, and at `kernel.reset`; dropped first, then inspected and cleared, each step guarded; repositories kept per manager only), `User\WikiUsers` (id mode: directory answers per unit of work, bounded 1,000, same boundaries), `Collaboration\WikiCollabCookieListener` (cookies ride on the request attributes only). Port gates and value objects are `final readonly`. Worker tests: `tests/Api/PrivateEntityManager/PrivateEntityManagerWorkerTest.php` and `tests/Api/DddHost/DddHostKernelTest.php` (two people, one kept-alive kernel through `http_kernel->handle()` / `terminate()`, no services resetter, memory bound) |
| Re-audit (2026-11-26, 2.0.1, REQ-RUNTIME-002) | New classes for the hashed seed claims: `Collaboration\WikiCollabSeedClaimant` (static pure functions, no static property), `WikiCollabSeedClaims` (`final readonly`: the runner and `kernel.secret`; every call reads and writes the database within the call, one runner unit per batch, nothing kept), `WikiCollabSeedClaimErasureListener` and `wiki:collab:seed-claims:clear` (`final readonly` / stateless). No memo, no `ResetInterface` needed. Worker test: `tests/Database/WikiCollabSeedClaimsTest::testOneInstanceServesManyPeopleWithoutLeaking` (one instance, 300 alternating exports of two people, each sees only their own row, memory growth under 2 MiB). Igor: 522 service files OK |
| Re-audit (2026-12-30, Unreleased, REQ-RUNTIME-002) | `Interchange\WikiExportNames` (names of an export): static pure functions with local arrays, no static property; the plan is computed for every export and dropped with it. `Space\WikiSpaceImportEventsInterface` is answered by the stateless `WikiSpaceAccessEvents`. `WikiArchiveHelper` registers the archive being written and the directory of a bulk export in its bounded list of pending removals (emptied at `reset()`, entries already gone dropped on every call). Tests: `WikiExportNamesTest::testNothingIsKeptBetweenTwoPlans`, `WikiArchiveHelperTest::testAFileThatCannotBeAddedLeavesNoArchive` (the same helper writes the next archive) |
| Re-audit (2027-01-01, 2.18.0, REQ-RUNTIME-002) | New services `QuickAccess\DoctrineWikiFavouriteStore` and `Import\WikiImportRefs` are `final readonly` (the runner and configuration scalars); every call reads and writes within the call, no memo, no static property. `WikiQuickAccess::readablePages()` / `favouriteLinks()` and `WikiQuickAccessStore::readablePageCandidates()` keep the checker's decisions in locals of the call and load pages and spaces with `HINT_REFRESH`. A host favourite store (`favourites.store`) must be stateless too. Worker test: `tests/Api/WikiReadablePagesWorkerTest.php` (one kernel, grants, hidden page, rename, archive and owner change between calls); igor: 0 findings |
| **Verdict** | ✅ **Viable under scenario B** — repositories and search resolve the EntityManager per call (closed manager recovered, reads refreshed from the database), access decisions ignore a token left by a previous request, failed exports leave no ZIP, and AI calls can use a bundle HTTP client with timeout. Hosts still own the identity-map lifetime and firewall layout (see usage recommendations). |

## Table of contents

- [Execution model assumed](#execution-model-assumed)
- [Summary](#summary)
- [Services reviewed](#services-reviewed)
- [Findings](#findings)
  - [W-01 — Relies on Doctrine's reset for a closed or bloated EntityManager (Medium)](#w-01--relies-on-doctrines-reset-for-a-closed-or-bloated-entitymanager-medium)
  - [W-02 — Security decisions depend on the token storage being reset (Medium)](#w-02--security-decisions-depend-on-the-token-storage-being-reset-medium)
  - [W-03 — Temporary export ZIP can be left behind (Low)](#w-03--temporary-export-zip-can-be-left-behind-low)
  - [W-04 — AI requests have no bundle-level timeout (Low)](#w-04--ai-requests-have-no-bundle-level-timeout-low)
  - [W-05 — `WikiRouteLoader` uses a one-shot `$loaded` flag (Info)](#w-05--wikirouteloader-uses-a-one-shot-loaded-flag-info)
  - [W-06 — Request memos cleared only by `kernel.reset`; revoked memberships kept granting (Medium, security)](#w-06--request-memos-cleared-only-by-kernelreset-revoked-memberships-kept-granting-medium-security)
  - [Igor findings (2026-11-11)](#igor-findings-2026-11-11)
  - [1.39 additions (icon picker, emoji, tree menu, previous / next)](#139-additions-icon-picker-emoji-tree-menu-previous--next)
  - [1.51 additions (read ports, page access by id)](#151-additions-read-ports-page-access-by-id)
- [Usage recommendations in worker mode](#usage-recommendations-in-worker-mode)
- [Re-audit triggers](#re-audit-triggers)

## Execution model assumed

FrankenPHP worker mode boots the Symfony kernel once per worker and serves many requests with the same container. This audit assumes the **strict** variant: the kernel is **not** rebooted between requests, so every shared service, static property and PHP global survives from one request to the next. Two scenarios are evaluated:

- **A — kernel not rebooted, `services_resetter` still runs:** services tagged `kernel.reset` (or implementing `ResetInterface`) are reset between requests.
- **B — no reset at all:** nothing is reset; any per-request state kept in a service leaks into the next request.

A bundle that is safe under **B** is safe under **A** and under classic mode / PHP-FPM.

## Summary

| Area | Status | Notes |
|------|--------|-------|
| Mutable state in shared services | ✅ | Almost every service is `final readonly`; the only mutable properties are `WikiRouteLoader::$loaded` (route build time) and the FormKit trait builder, restored in `finally` |
| Static properties / `static` locals | ✅ | None; only pure static factories in `ValueObject\Uuid` and `static` closures |
| `ResetInterface` / `kernel.reset` coverage | ✅ | Request memos (`LegacyWikiSpaceAccessChecker`, `WikiAvatars`, `WikiFilePreviewFrames`, `WikiRenderContext`, `WikiEventDeferral`, `WikiMemberBadges`) implement `ResetInterface` (each `reset()` unit-tested) **and** are emptied at every request / console / Messenger boundary by `WikiRequestBoundaryResetter` (W-06, 1.29.1); no reliance on Doctrine / Security resets (W-01, W-02 resolved) |
| Request / user / locale captured in services | ✅ | User comes from `getUser()` / `Security::getUser()` at call time, only when `WikiTokenGuard` confirms the main request went through a secured firewall; nothing stored |
| Superglobals, `$_ENV`, `putenv`, `ini_set`, `setlocale`, timezone | ✅ | None used; config is compiled into container parameters |
| Doctrine / EntityManager | ✅ | Repositories and `WikiSearchService` resolve the manager per call through `WikiEntityManagerProvider` (closed manager reset); reads use `refresh()` / `HINT_REFRESH` (W-01 resolved) |
| Output, headers, `exit`, shutdown functions | ✅ | None; responses are Symfony `Response` / `BinaryFileResponse` |
| Resources (files, sockets, cURL) held open | ✅ | `ZipArchive` closed per call; failed exports remove the ZIP in `catch` (W-03 resolved) |
| Memory growth across requests | ✅ Accepted | Bundle has no caches; the identity map of the host's EntityManager is not cleared by the bundle on purpose (clearing would detach host entities) — see W-01 |
| Blocking I/O and timeouts | ✅ | `nowo_wiki.ai.http_client` (`ai.http_timeout`, default 30 s idle + max duration) for the AI platform (W-04 resolved; host wires it) |
| Third-party static state | ✅ | `league/commonmark` / `league/html-to-markdown` converters built once per service and reused; no static state touched |
| PHPStan FrankenPHP rulesets | ✅ | `ruleset-classic.neon` + `ruleset-worker.neon` included in `phpstan.neon.dist` |

## Services reviewed

`src/Resources/config/services.yaml` registers everything under `src/` (minus the excluded folders) as private, autowired, shared services; controllers are public. `WikiExtension` registers repositories, the Doctrine listener, access checkers, the space access resolver and the AI services explicitly.

| Service | Shared | Mutable state | Scenario A | Scenario B |
|---------|--------|---------------|------------|------------|
| `Controller\WikiManageController` | yes (public) | none (`readonly` deps + config arrays) | ✅ | ✅ (W-01, W-02 resolved) |
| `Repository\DoctrineOrmWikiSpaceRepository`, `DoctrineOrmWikiPageRepository`, `DoctrineOrmWikiPageRevisionRepository` | yes | none (`final readonly`, `WikiEntityManagerProvider`) | ✅ | ✅ (W-01 resolved) |
| `Doctrine\WikiEntityManagerProvider` | yes | none (`final readonly`, `ManagerRegistry` + manager name) | ✅ | ✅ |
| `Service\WikiSearchService` | yes | none (`final readonly`, `WikiEntityManagerProvider`) | ✅ | ✅ (W-01 resolved) |
| `Service\WikiAuthorResolver` | yes | none (`final readonly`, EM reference); only used by the CLI import command | ✅ | ✅ Accepted (CLI, see W-01) |
| `Service\WikiPageService`, `WikiSpaceService`, `WikiRevisionDiffService`, `WikiPageTreeBuilder` | yes | none | ✅ | ✅ (depend on repositories) |
| `Service\WikiSpaceAccessResolver` | yes | none (`readonly` scope string); queries accessible spaces on every call, no caching | ✅ | ✅ |
| `Security\ConfigurableWikiAccessChecker` | yes | none (`readonly` role arrays + `Security`) | ✅ | ✅ (W-02 resolved) |
| `Security\WikiTokenGuard` | yes | none (`RequestStack` + `?Security`, read per call) | ✅ | ✅ |
| `Security\AllowAllWikiAccessChecker`, `NullWikiTeamMembershipResolver`, `WikiHtmlSanitizer` | yes | none | ✅ | ✅ |
| `Doctrine\WikiMetadataListener` (`loadClassMetadata`) | yes | none (`readonly` table names); runs only when metadata is loaded | ✅ | ✅ |
| `Ai\SymfonyAiWikiAssistant`, `Ai\WikiContextRetriever`, `Ai\NullWikiAiAssistant` | yes | none (`readonly`); `MessageBag` created per call | ✅ | ✅ |
| `Ai\Tool\WikiKnowledgeSearchTool` | yes | none; reads user from `Security` at call time, guarded by `WikiTokenGuard` | ✅ | ✅ (W-02 resolved) |
| `Interchange\WikiDocumentImporter`, `WikiDocumentExporter`, `WikiExportNames` (static), `WikiDocumentTreeReader`, `WikiFormatDetector`, `WikiFrontMatterParser`, `WikiArchiveHelper` | yes | none; per-call maps (`$pathMap`, `$slugMap`) are local variables | ✅ | ✅ |
| `Interchange\WikiMarkdownConverter` | yes | `readonly` CommonMark + HtmlConverter built in constructor, reused per call | ✅ | ✅ |
| `Form\WikiPageFormType` | yes | FormKit trait: `$formKitBoundBuilder` set and restored in `finally`; config name memoised (constant per class) | ✅ | ✅ |
| `Routing\WikiRouteLoader` | yes | `$loaded` flag (W-05) | ✅ | ✅ |
| `Routing\WikiTenantUrlGenerator`, `WikiTenantPaths` (1.9) | yes | none (`final readonly`; the slug → route mapping is computed per call from the compiled config) | ✅ | ✅ |
| `Security\WikiSpaceGuard`, `Service\AccessibleWikiSpaceLocator` (1.9) | yes | none (`final readonly`) | ✅ | ✅ |
| `Security\LegacyWikiSpaceAccessChecker` (memo since 1.13.0) | yes | `WeakMap` user → space ids of the current main request (bounded, 64 users) | ✅ | ✅ since 1.29.1 (W-06): scoped to one main request, not kept outside a request, emptied by `WikiRequestBoundaryResetter`; ❌ 1.13.0–1.29.0 |
| `Avatar\WikiAvatars` (1.16) | yes | avatar URL per user key (bounded, 500) | ✅ | ✅ since 1.29.1 (W-06, `WikiRequestBoundaryResetter`) |
| `Member\WikiMemberBadges` (spec 234) | yes | host badges per member class + id (bounded, 500) | ✅ | ✅ (`WikiRequestBoundaryResetter`; worker test: two requests, two users, one kernel) |
| `Markdown\Milkdown\WikiFilePreviewFrames` (1.28, file previews on) | yes | frame per one-time token, render suspension counter (bounded, 1,000) | ✅ | ✅ since 1.29.1 (W-06, `WikiRequestBoundaryResetter`) |
| `Markdown\WikiRenderContext`, `Service\WikiEventDeferral` (1.24) | yes | render frames / held events, emptied by their own scope | ✅ | ✅ (also `WikiRequestBoundaryResetter` since 1.29.1) |
| `Service\WikiRequestBoundaryResetter` (1.29.1) | yes | none (`final readonly`, the memos above) | ✅ | ✅ |
| `Doctrine\WikiEntityManager` (1.36; the only mode since 2.0) | yes | the private manager, its stale flag and open transaction levels, repositories per manager | ✅ | ✅ dropped at every boundary (`WikiRequestBoundaryResetter`, last) and `kernel.reset`; recreated when closed, on another connection or after a rollback undid its rows |
| `Doctrine\WikiHostFlushProbe` (1.49, shared manager only) | yes | the (class, write) pairs already reported, the depth of the wiki flush it wraps; its own `HostFlushProbe` without transaction-doctrine's bundle | ✅ | ✅ emptied at every boundary (`WikiRequestBoundaryResetter`) and `kernel.reset`; the shared probe is reset by transaction-doctrine's boundary listener |
| `Doctrine\WikiEntityManagerProvider` with the private manager (1.36) | yes | none (`final readonly`) | ✅ | ✅ |
| `User\WikiUsers` (1.36, `database.user_reference: id`) | yes | directory answers per id (bounded, 1,000; re-checked with `===`) | ✅ | ✅ `WikiRequestBoundaryResetter` and `kernel.reset` |
| `Port\*Gate`, `Service\WikiPageOperations`, `WikiSpaceOperations`, `Link\WikiPageLinkOperations` (1.36) | yes | none (`final readonly`) | ✅ | ✅ |
| `Collaboration\WikiCollabCookieListener` (1.36) | yes | none; the cookies a twin grants ride on the request's attributes | ✅ | ✅ |
| `Controller\WikiAttachmentController` (1.9) | yes (public) | none; the download stream is opened per request and closed by the response callback | ✅ | ✅ |
| `Attachment\WikiAttachmentService`, `LocalWikiAttachmentStorage`, `WikiAttachmentReferenceFilter`, `ConfiguredWikiAttachmentLimitsProvider`, `NullWikiAttachmentScanner` (1.9) | yes | none (`final readonly`); streams opened and closed in the same call | ✅ | ✅ |
| `Link\WikiPageLinkService`, `DoctrineOrmWikiPageLinkRepository`, `DoctrineOrmWikiAttachmentRepository` (1.9) | yes | none (`final readonly`, `WikiEntityManagerProvider`) | ✅ | ✅ |
| `Util\WikiSlugger` | yes | none | ✅ | ✅ |
| `Panel\WikiTreeRail`, `Util\WikiTitleDedupe` (1.29) | yes | none (`final readonly` deps; the rail state is read from the panel state store per call, the dedupe is a pure static function); N-request test with two users in `WikiTreeRailTest` | ✅ | ✅ |
| `ClientApi\*` (2.10.0): `WikiClientAuthenticator`, `WikiClientApiListener`, `WikiClientReader`, `WikiClientLogout`, `WikiClientCommentLevelPolicy`, `WikiClientWebUrls`, the controller | yes | none: the principal, the call, the rate-limit state and the file links live in the request attributes and the render frame; the resolver is asked on every request (never memoised); the comment policy reads the current request from `RequestStack`; E2E tests run many requests on one kernel without a reset | ✅ | ✅ |
| 2 console commands | yes | `readonly` deps; CLI only | ✅ N/A | ✅ N/A |

Entities (`WikiSpace`, `WikiPage`, `WikiPageRevision`), DTOs, events and `Uuid` are created per call and are never stored in a service property. Because the resource block does not exclude `Entity/`, `Dto/` or `ValueObject/`, those classes are also registered as private services; they are never injected, so the container removes them at compile time.

## Findings

### W-01 — Relies on Doctrine's reset for a closed or bloated EntityManager (Medium)

- **Where:** `src/DependencyInjection/WikiExtension.php:125-136` injects `doctrine.orm.<entity_manager>_entity_manager` directly into the three repositories (`src/Repository/DoctrineOrm*Repository.php:13-16`); `src/Service/WikiSearchService.php:19-22` and `src/Service/WikiAuthorResolver.php:17-21` are autowired with `EntityManagerInterface`. Every `save()` calls `persist()` + `flush()` (`src/Repository/DoctrineOrmWikiPageRepository.php:18-22`, same in the other two). `WikiDocumentImporter::import()` calls `WikiPageService::create()` / `saveRevision()` in a loop and only catches `InvalidArgumentException` (`src/Interchange/WikiDocumentImporter.php:73-88`).
- **Worker impact:**
  - Scenario A: DoctrineBundle's `doctrine` registry is reset between requests, which clears the EntityManager and recreates it if it was closed. The bundle is fine.
  - Scenario B: a DBAL error during any `flush()` (unique constraint on slug under concurrency, lost connection, etc.) closes the EntityManager and every later wiki request on that worker fails with "EntityManager is closed". The identity map is never cleared, so pages, revisions and spaces loaded by earlier requests stay in memory (unbounded growth) and are returned stale: `findOneBy()` / `find()` return the already-managed instance without refreshing it, so a page archived or renamed by another worker can still be shown as active here.
- **Recommendation:** keep `services_resetter` enabled (scenario A). If an application runs without it, it must call `ManagerRegistry::resetManager()` / `EntityManager::clear()` at the end of each request. In the bundle, injecting `ManagerRegistry` and resolving the manager per call would make recovery from a closed manager explicit.
- **Status:** Resolved — new `Doctrine\WikiEntityManagerProvider` (`ManagerRegistry` + `database.entity_manager`) resolves the manager on every call and resets it through the registry when a previous request closed it. The three repositories and `WikiSearchService` receive the provider (constructors still accept an `EntityManagerInterface`, BC). Freshness: `findById()` refreshes a space the manager holds and loads any other one (1.55.2: one query, no refresh right after the load; `WikiSpaceBatchFinderInterface::findByIds()` reads many fresh in one query, and `findByIdWithoutRefresh()` is for read paths within one request only), and `findBySlug()`, `findFirstBySlug()`, `findActiveBySpace()`, `findAccessible()` and search queries set `Query::HINT_REFRESH`, so a page archived/renamed or a space renamed by another worker is not served stale. The bundle does not clear or detach the application's EntityManager (wiki entities are referenced by the host and by later writes in the same request); identity-map lifetime stays the host's responsibility. `WikiAuthorResolver` keeps the injected EntityManager: it is only used by the `nowo:wiki:import` CLI command — Accepted. Tests: `tests/Integration/WikiRepositoryWorkerTest.php` (two EntityManagers on one SQLite file = two workers; second request on worker B sees the other worker's changes; closed manager recovered), `tests/Unit/Doctrine/WikiEntityManagerProviderTest.php`.

### W-02 — Security decisions depend on the token storage being reset (Medium)

- **Where:** `src/Controller/WikiManageController.php:496-530` (`denyUnlessFeature()`, `requireUser()` via `getUser()`), `src/Security/ConfigurableWikiAccessChecker.php:87-110` (`Security::isGranted()`), `src/Ai/Tool/WikiKnowledgeSearchTool.php:39` (`Security::getUser()`). The bundle itself stores no user; `requireAccessibleSpace()` (`:532-542`) re-queries accessible spaces on every request.
- **Worker impact:** correct under scenario A, because Symfony tags `security.token_storage` with `kernel.reset`. Under scenario B the previous request's token can survive if the firewall of the current request does not overwrite it (for example a wiki route placed outside any firewall, or a stateless firewall that fails before setting a token). Then user X could be treated as user Y for space listing, page view, edit and AI search. This is a framework-level behaviour, not a bug in the bundle, but the bundle's access control depends on it.
- **Recommendation:** keep `services_resetter` enabled, and always put the wiki routes (`web_ui.path_prefix`) behind a firewall. Never run this bundle in scenario B with `security.allow_unauthenticated: false` expecting per-user isolation.
- **Status:** Resolved — new `Security\WikiTokenGuard` trusts the token only when the main request is handled by a firewall with security enabled (`Security::getFirewallConfig($request)->isSecurityEnabled()`; without SecurityBundle it checks the `_firewall_context` request attribute; outside HTTP it trusts the storage). `WikiManageController` (`getUser()` → `currentUser()`), `ConfigurableWikiAccessChecker` (`isGranted()` returns deny) and `WikiKnowledgeSearchTool` treat an untrusted token as anonymous. The guard is an optional last constructor argument (BC). Residual, host responsibility: a *stateless* secured firewall that fails before setting a new token still runs behind a firewall, so the stale token is not detected by the bundle; such firewalls must not keep the previous token (Symfony's authenticators replace it on success and the firewall rejects on failure). Tests: `tests/Unit/Security/WikiTokenGuardTest.php`, consecutive-request tests in `WikiManageControllerTest`, `ConfigurableWikiAccessCheckerRolesTest`, `WikiKnowledgeSearchToolTest`.

### W-03 — Temporary export ZIP can be left behind (Low)

- **Where:** `src/Controller/WikiManageController.php:343-365`. The working directory is removed in `finally` (`:354-356`), and the ZIP is deleted by `BinaryFileResponse::deleteFileAfterSend(true)` (`:363`). If `export()` or `createZipFromDirectory()` throws after the ZIP file is created, or the response is never fully sent, `$zipPath` stays in `sys_get_temp_dir()`. Import cleans up correctly in `finally` (`:424-428`, `src/Interchange/WikiDocumentImporter.php:90-94`).
- **Worker impact:** no state leak, but in a long-lived worker container nobody cleans `/tmp` at process exit, so failed exports accumulate on disk.
- **Recommendation:** remove `$zipPath` in a `catch` when building the archive fails; mount a tmpfs or cron-clean `wiki-export-*` files.
- **Status:** Resolved — partly not a bug: `ZipArchive` only writes the file in `close()` (last step of `createZipFromDirectory()`), and `BinaryFileResponse` deletes it in `sendContent()`'s `finally`, so the realistic leak window was small. `exportSpace()` now removes `$zipPath` in a `catch (Throwable)` and rethrows; the working directory is still removed in `finally`. Test: `WikiManageControllerTest::testExportSpaceFailureLeavesNoTemporaryFiles`. A response that is built but never sent (client abort before `sendContent()`) remains a host concern (tmpfs / cleanup).

### W-04 — AI requests have no bundle-level timeout (Low)

- **Where:** `src/Ai/SymfonyAiWikiAssistant.php:66` (`$this->agent->call($messages)`), called from `WikiManageController::askAi()` (`src/Controller/WikiManageController.php:473`).
- **Worker impact:** a slow LLM provider blocks one of the limited worker threads for the whole HTTP client timeout configured in `symfony/ai` / `framework.http_client` (the bundle sets none). No state leaks; errors are caught and shown as `wiki.ai.error`.
- **Recommendation:** configure `timeout` / `max_duration` on the HTTP client used by the AI platform, and cap queueing with FrankenPHP `max_wait_time`.
- **Status:** Resolved — `symfony/ai` platforms have no per-call timeout option, so when `ai.enabled` is true the bundle registers `nowo_wiki.ai.http_client` (`http_client->withOptions(timeout, max_duration)`), configurable with the new `ai.http_timeout` (seconds, default 30, 1–600). Hosts set it as `http_client` of their platform in `config/packages/ai.yaml` (the demo does it for OpenAI and Ollama). Tests: `WikiExtensionTest::testAiHttpClientUsesConfiguredTimeout`, `ConfigurationTest`.

### W-05 — `WikiRouteLoader` uses a one-shot `$loaded` flag (Info)

- **Where:** `src/Routing/WikiRouteLoader.php:15`, `:31-35`.
- **Worker impact:** routes are loaded when the router cache is built, not per request, and the Router memoises its collection, so this is not reached in normal worker traffic. It would throw `Wiki routes already loaded.` only if the same loader instance were asked to load routes twice in one process (for example a custom tool that rebuilds routes inside a running worker). This is the standard Symfony custom-loader pattern.
- **Recommendation:** none required.
- **Status:** Accepted — no change.

1.10 (UiKit page contract): `Ui\WikiPages` and `Ui\WikiPageFactory` are `final readonly` (configuration, the router and Twig only; the legacy-layout probe asks Twig on every call and keeps nothing), the view models are immutable UiKit value objects built per request, and `CsrfProtectionPass` runs at compile time. The controller builds a new `Response` per render (no mutation of a shared object).

Good patterns observed: all services are `final readonly` or have no properties; no in-process caches; space access is re-evaluated on every request; the FormKit builder binding is restored in `finally`; imports clean their extracted directory in `finally`.

### W-06 — Request memos cleared only by `kernel.reset`; revoked memberships kept granting (Medium, security)

- **Where:** `src/Security/LegacyWikiSpaceAccessChecker.php` (memo since 1.13.0, CV-L1), `src/Avatar/WikiAvatars.php`
  (1.16.0), `src/Markdown/Milkdown/WikiFilePreviewFrames.php` (1.28.0). Each was tagged `kernel.reset` and nothing else.
- **Precondition (audit MC, 2026-11-11):** only when the services resetter does not run between requests: a host that removes or bypasses `services_resetter` or drives `http_kernel` directly, Messenger consumers started with `messenger:consume --no-reset`, and long-running console commands. The stock Symfony kernel still runs `services_resetter` before every request in FrankenPHP worker mode, even with `FRANKENPHP_RESET_KERNEL=false` (`Kernel::handle()` → `boot()`), so a stock worker was not affected. Scenario B below is that case.
- **Worker impact (scenario B, no services resetter):** the host's EntityManager is not cleared either, so the
  firewall refreshes the signed-in user to the **same managed object** on every request. The space checker's memo was
  keyed by that object: a membership revoked in the database (team left, space moved to another owner) kept granting
  the space in that worker until it restarted. This matters wherever the checker is the gate (a host locator that finds
  spaces by slug, links and search across spaces, the REST API guard) with the default checker; hosts with their own
  `WikiSpaceAccessPolicyInterface` (e.g. the host application) do not use it. Avatar URLs stayed stale after a change, and the memos
  grew up to their bounds.
- **Status:** Resolved in 1.29.1.
  - `Service\WikiRequestBoundaryResetter` (registered by `WikiExtension`, `kernel.event_subscriber`) empties the five
    request memos on the main `kernel.request` (priority 2048, before the firewall and router), `kernel.terminate`,
    `console.terminate` and Messenger `WorkerMessageHandledEvent` / `WorkerMessageFailedEvent` (subscribed by class
    name; `symfony/messenger` stays optional). Only memos already built are reset (`IGNORE_ON_UNINITIALIZED_REFERENCE`,
    as the services resetter does): a boundary instantiates nothing, and services this configuration does not register
    (file previews off, a host checker) are skipped.
  - `LegacyWikiSpaceAccessChecker` scopes its memo to the main request it was read for (`RequestStack`, weak reference):
    a new main request starts empty even if no boundary event ran, and outside a request (console, Messenger) nothing is
    memoised (a host loop over many checks pays one lookup each). Memberships are re-read through
    bundle-side space reach (its existing queries already use `HINT_REFRESH`) when a new request starts. In
    team mode the host's `WikiTeamMembershipSourceInterface` decides how teams are read; its docblock recommends a
    query over a collection loaded on the user entity.
  - **Worker test:** `tests/Api/LegacySpaceCheckerWorkerTest.php` boots one kernel (debug off) and sends every request
    straight through the container's `http_kernel` (`handle()` + `terminate()`), so neither the kernel's boot check nor
    `services_resetter` runs, and the host EntityManager is never cleared. (1) Ana is granted and served her space twice;
    the space is moved with plain SQL; the next request is refused (404). (2) Ana and Bob in turn, 60 rounds × 4
    requests, each sees only their own space; half-way Ana's space moves to Bob with plain SQL and changes hands on the
    very next request; memory from round 5 to the end stays within 2 MiB. Both fail on 1.29.0 (the revoked space is
    still served). Unit tests: `LegacyWikiSpaceAccessCheckerTest` (a new request re-reads, no memo outside a request,
    `reset()`), `WikiRequestBoundaryResetterTest` (every boundary; sub-requests keep the memo), `WikiExtensionSpaceAccessTest`.
    `LegacySpaceCheckerWorkerTest::testABoundaryBuildsNoMemoAndStillEmptiesTheOnesInUse` proves that a boundary does
    not build an unused memo and still empties one in use.

### Igor findings (2026-11-11)

`composer igor` (igor-php 0.10.1) reported four KO on `src/Api/*`. All four are false positives, annotated inline with
`// @igor-ignore` (CI runs `composer igor` since 1.28.1):

| Where | Igor says | Why it is safe |
|-------|-----------|----------------|
| `Api/Operation/WikiApiDelegatedOperations::download()` | mutation of a shared `$response` | The `Response` is returned by the files hook for this call only; the bundle sets its headers before returning it. |
| `Api/Operation/WikiApiCommentWriteOperations::deleteThread()` | closure capturing local state injected into a shared service | `WikiApiComments::call()` and `WikiEventDeferral::run()` invoke the closure at once and never store it. |
| `Api/Security/WikiApiRequestListener` | mutation of the injected rate limiter | Counting failed tokens across requests is the purpose of the host rate limiter (its storage bounds it); the default `DenyingWikiApiRateLimiter` is `readonly` and keeps nothing. |
| `Api/WikiApiInput::ignore()` / `take()` | mutation of `read` / `ignored` | `WikiApiInput` is a per-request value object built by `fromRequest()`; it is not a service. |
| `Controller/WikiManageController::viewPage()` (1.30) | mutation of the injected `breadcrumbCurrentLabel` | Optional BreadcrumbKit >= 2.17 port (`web_ui.breadcrumb_current_label`): BreadcrumbKit scopes the label to the current main request (route and parameters) and drops it at the request boundary; outside a routed request the call is a no-op. Wiki stores nothing. |

### 1.39 additions (icon picker, emoji, tree menu, previous / next)

No new state. `WikiPageNav` and `WikiTreeMenu` are pure static helpers; previous / next is computed per request from
the tree the page view already built (no memo of permissions across requests). The tree menu endpoints
(`WikiTreeController` `rename` / `icon`) keep nothing: the rename goes through the page service under the page lock,
the icon through `WikiPageIconService` (stateless). The emoji catalogue is IconSelector's `EmojiCatalog`, immutable
data read once in its constructor. The `icon_picker` configuration reaches `WikiHtmlTwigExtension` as a constructor
array (read-only).

### 1.51 additions (read ports, page access by id)

No new state. `WikiSpaceQuery`, `WikiPageQuery` and `WikiPageAccess` are `final readonly` services whose only
properties are their collaborators and configuration scalars; every call reads its rows and decides afresh (the
`readablePageIds()` decision memo is a local variable of the call). Pages and spaces are read with `HINT_REFRESH` where
entities are loaded (page access, search), so another worker's change is never hidden by a kept identity map; the
other reads hydrate arrays and never touch an identity map. Covered by the kept-alive two-person run of
`DddHostKernelTest::testTheReadPortsAndThePageRuleWorkOnTheDddHost` (three rounds, private manager cleared between
them, the application's manager left empty).

### 2.19 additions (templates, lazy tree)

`WikiTemplates`, `WikiTemplateRenderer` (its placeholder memo is a local of one `render()` call), `DoctrineWikiTemplateStore`,
`WikiTreeLazyLoader` (the skeleton, the open set and the readability decisions are locals of one call), `WikiLazyTreeUi`
(the rights map is the caller's, per request), `WikiTreeChildrenController` and `WikiTemplateController` are `readonly`
or keep no property written after construction. Host providers and resolvers are asked per call; nothing is cached
between requests. `tests/Api/LazyTreeWebTest.php` serves two people alternately from one booted kernel: each gets their
own rows and drag keys, and a change of rights shows on the next request.

## Usage recommendations in worker mode

- The bundle works without `services_resetter` (scenario B). Keeping it enabled is still recommended for the rest of the application (Doctrine identity map, token storage).
- Put all wiki routes behind a secured firewall: outside one the bundle now treats the user as anonymous. Use a real `security.access_checker` or the default role-based checker; `security.allow_unauthenticated: true` intentionally allows everything.
- Custom `WikiTeamMembershipSourceInterface`, `WikiAccessPolicyInterface` or `WikiSpaceReachInterface` implementations (2.0: the only host ports) must stay stateless (no per-user cache in properties) or empty their cache at every request boundary (`kernel.request` / `kernel.terminate`, Messenger worker events, `console.terminate`) as well as on `kernel.reset`; otherwise team/space membership of one user can leak to the next request. Where the services resetter does not run, prefer reading memberships with a query over a collection loaded on the user entity (the host EntityManager can keep the user across requests).
- The same applies to the 1.9 host hooks: a `WikiSpaceAccessPolicyInterface` that memoises permission decisions per user / space (a common optimisation, since templates ask every `WikiAction` per page), a `WikiSpaceIdLocatorInterface` that caches provisioned spaces, a `WikiObjectLinkSourceInterface` that caches visible objects, or a `WikiAttachmentLimitsPolicyInterface` that caches per-space settings must implement `ResetInterface` (autoconfigured as `kernel.reset`) **and** be safe under scenario B — key the cache by user identifier and clear it at the start of each request — or not cache at all.
- `LocalWikiAttachmentStorage` writes under `attachments.storage_dir`; in a worker that directory must be on a persistent volume shared by every worker / replica (the bundle keeps no file handle open between requests).
- Set `http_client: 'nowo_wiki.ai.http_client'` on the AI platform (tune `nowo_wiki.ai.http_timeout`) and set FrankenPHP `max_wait_time`.
- Large imports run inside the request: keep `import_export.max_upload_bytes` reasonable and prefer `nowo:wiki:import` (CLI) for big archives.
- Inline ignore, recorded exception: `frankenphp.worker.noRegisterShutdownFunction` in `src/Interchange/WikiArchiveHelper.php`, `removeAtShutdown()`. The rule cannot be met, since nothing else runs after a fatal error (audit GV-L3). `ignoreErrors` stays empty.
- `WikiArchiveHelper::removeAtShutdown()` uses `register_shutdown_function()` on purpose (audit GV-L3): only that runs after a fatal error. Each import keeps two small callbacks until the worker restarts; they hold a path and do nothing once the import has cleaned up. Imports are rare, so the growth is negligible.
- If you cannot keep the Doctrine reset, set a low worker `max_requests` (or `FRANKENPHP_LOOP_MAX`) to bound identity-map growth; closed managers are already recovered by the bundle.
- The demo (`demo/symfony8/Caddyfile`) runs FrankenPHP with a `worker` block (`file /app/public/index.php`, `watch`), and `docker-compose.yml` defaults `FRANKENPHP_MODE` to `worker`.

## Re-audit triggers

Re-run this audit when a change adds: a new host hook interface, an attachment storage / scanner with a connection or client held in a property, properties or caches to any service (especially the access resolver, access checker, search service or AI retriever), an event listener/subscriber, a Twig extension with state, a repository or service that injects `EntityManagerInterface` directly instead of `WikiEntityManagerProvider`, a new access decision that reads the token without `WikiTokenGuard`, `ResetInterface` implementations, or any use of `$_SERVER` / `$_ENV` at runtime.
