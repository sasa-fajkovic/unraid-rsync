<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;

/**
 * Tests for the native inline help on the shared rsync-options renderer
 * (source/pages/_options_form.php).
 *
 * The contract under test: EVERY whitelisted rsync option (the keys in
 * Config::defaultRsyncOptions()) has a non-empty, plain-English description, and
 * the shared renderer actually emits that description plus a "?" help affordance
 * for it that toggles a native blockquote.inline_help box. This guards the help
 * so that a future option added to the whitelist WITHOUT a matching description
 * fails CI here, in either place that includes the partial (Global Settings
 * defaults and the per-job options block), since both call the same renderer.
 */
final class OptionsFormHelpTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // The page partial is not loaded by the test bootstrap (it only loads the
        // include/ classes), so pull it in here. It is guarded by function_exists
        // wrappers, so requiring it is idempotent.
        require_once __DIR__ . '/../source/pages/_options_form.php';
    }

    public function testHelpMapCoversEveryWhitelistKey(): void
    {
        $help = ur_option_help();
        $whitelist = array_keys(Config::defaultRsyncOptions());

        foreach ($whitelist as $key) {
            $this->assertArrayHasKey(
                $key,
                $help,
                "Whitelisted rsync option '$key' has no help description in ur_option_help(). "
                . 'Every option control must have a click-to-read description; add one.'
            );
            $this->assertIsString($help[$key]);
            $this->assertNotSame(
                '',
                trim($help[$key]),
                "Help description for '$key' must not be empty."
            );
        }
    }

    public function testHelpMapHasNoUnknownKeys(): void
    {
        // The map must stay canonical: no stray keys that don't correspond to a
        // real whitelisted option (which would be dead help text).
        $help = ur_option_help();
        $whitelist = array_keys(Config::defaultRsyncOptions());

        foreach (array_keys($help) as $key) {
            $this->assertContains(
                $key,
                $whitelist,
                "ur_option_help() has a description for '$key', which is not a whitelisted option."
            );
        }
    }

    public function testHelpMapKeysMatchWhitelistExactly(): void
    {
        $this->assertEqualsCanonicalizing(
            array_keys(Config::defaultRsyncOptions()),
            array_keys(ur_option_help())
        );
    }

    public function testEveryDescriptionNamesTheRsyncFlag(): void
    {
        // Each description states the actual rsync flag it maps to in parentheses,
        // e.g. "(-a)" or "(--delete)". A description missing that parenthetical
        // hint is probably incomplete, so assert the convention holds for all.
        foreach (ur_option_help() as $key => $text) {
            $this->assertMatchesRegularExpression(
                '/\((?:-{1,2}[A-Za-z][\w-]*(?:=[A-Z]+)?)\)/',
                $text,
                "Description for '$key' should name its rsync flag in parentheses, e.g. (-a) or (--delete=N)."
            );
        }
    }

    public function testDestructiveDescriptionsWarn(): void
    {
        // The two destructive options must caution the user (the word DELETE in
        // caps is the agreed cue used by the renderer/help).
        $help = ur_option_help();
        foreach (['delete', 'deleteExcluded'] as $key) {
            $this->assertStringContainsString(
                'DELETE',
                $help[$key],
                "Destructive option '$key' description should warn about deletion."
            );
        }
    }

    public function testRendererEmitsDescriptionAndAffordanceForEveryKey(): void
    {
        // End-to-end: render the shared partial and confirm that for every
        // whitelisted key it emits both a "?" help affordance (with aria-controls
        // pointing at the help block) and the help blockquote itself, carrying the
        // (escaped) description text.
        $html = $this->renderOptions(Config::defaultRsyncOptions(), 'global[defaultRsyncOptions]', 'ur_t1');
        $help = ur_option_help();

        foreach (array_keys(Config::defaultRsyncOptions()) as $key) {
            $helpId = 'ur_t1_' . $key . '_help';
            $this->assertStringContainsString(
                'aria-controls="' . $helpId . '"',
                $html,
                "Renderer did not emit a help affordance for option '$key'."
            );
            $this->assertStringContainsString(
                'id="' . $helpId . '"',
                $html,
                "Renderer did not emit a help block for option '$key'."
            );
            // The description text (HTML-escaped) is present in the output.
            $this->assertStringContainsString(
                htmlspecialchars($help[$key], ENT_QUOTES, 'UTF-8'),
                $html,
                "Renderer did not emit the description text for option '$key'."
            );
        }
    }

    public function testHelpAffordanceIsNativeIconNotAButton(): void
    {
        // Regression guard: the "?" affordance must be a lightweight native icon
        // (a <span role="button" class="ur-help">), NOT a <button>. The webGui base
        // stylesheet renders every <button> as a large bordered uppercase pill,
        // which is exactly what made the previous affordance look like a big
        // "orange HELP button". Keep it a span so it stays a subtle icon.
        $html = $this->renderOptions(Config::defaultRsyncOptions(), 'global[defaultRsyncOptions]', 'ur_t3');

        // The affordance is the native icon span...
        $this->assertMatchesRegularExpression(
            '/<span class="ur-help" role="button"[^>]*aria-controls="/',
            $html,
            'The "?" help affordance must render as <span class="ur-help" role="button">.'
        );
        // ...and the old heavy <button> affordance must be gone.
        $this->assertStringNotContainsString(
            'ur-help-toggle',
            $html,
            'The old <button class="ur-help-toggle"> affordance must not be emitted.'
        );
    }

    public function testHelpBoxUsesNativeInlineHelpBlockquote(): void
    {
        // The revealed help must use Unraid's native blue callout element: a
        // <blockquote class="inline_help …"> — the same markup Markdown.php emits
        // for a "> help" line — so it inherits the stock blue box styling instead
        // of any bespoke widget.
        $html = $this->renderOptions(Config::defaultRsyncOptions(), 'global[defaultRsyncOptions]', 'ur_t4');
        $this->assertMatchesRegularExpression(
            '/<blockquote class="inline_help ur-help-text" id="ur_t4_archive_help">/',
            $html,
            'Help text must render inside a native blockquote.inline_help box.'
        );
    }

    public function testRendererPreservesFieldNamesAndRevealsHelpHidden(): void
    {
        // Purely-additive guarantee: the help UI must not change the form field
        // names/values, and the descriptions start hidden (revealed on click).
        $html = $this->renderOptions(Config::defaultRsyncOptions(), 'jobs[0][rsyncOptions]', 'ur_t2');

        // A representative boolean, a scalar, and a filter row keep their exact
        // POST names. The filter row posts as PARALLEL type[]/pattern[] arrays
        // (paired by index) so the reorder buttons never renumber field names -
        // see Config::normalizeFilters().
        $this->assertStringContainsString('name="jobs[0][rsyncOptions][archive]"', $html);
        $this->assertStringContainsString('name="jobs[0][rsyncOptions][bwlimit]"', $html);
        $this->assertStringContainsString('name="jobs[0][rsyncOptions][protocol]"', $html);
        $this->assertStringContainsString('name="jobs[0][rsyncOptions][statsMode]"', $html);
        $this->assertStringContainsString('<option value="current" selected>', $html);
        $this->assertStringContainsString('name="jobs[0][rsyncOptions][filters][type][]"', $html);
        $this->assertStringContainsString('name="jobs[0][rsyncOptions][filters][pattern][]"', $html);

        // The descriptions render in the NATIVE Unraid help element: a
        // blockquote.inline_help blue box. The base dynamix stylesheet ships
        // `.inline_help { display:none }`, so each block starts collapsed without
        // any inline attribute; the "?" affordance reveals it by adding `ur-open`.
        // The blocks must therefore NOT carry the `ur-open` class at render time.
        $this->assertStringContainsString('class="inline_help ur-help-text"', $html);
        $this->assertDoesNotMatchRegularExpression(
            '/<blockquote class="[^"]*\bur-open\b[^"]*"/',
            $html,
            'Help blockquotes must start collapsed (no ur-open class until clicked).'
        );
    }

    /**
     * The "emit once per page" guard is a per-request static, so it must run in a
     * fresh process to observe the first emit (other tests in this process would
     * otherwise have already consumed the guard). preserveGlobalState=false keeps
     * the child process clean; the partial is re-required by the bootstrap chain.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRendererEmitsToggleAssetsExactlyOncePerPage(): void
    {
        require_once __DIR__ . '/../source/pages/_options_form.php';
        // The toggle CSS/JS is emitted once per page even when several option
        // blocks render (the Jobs tab renders one per card + the template).
        ob_start();
        ur_render_rsync_options(Config::defaultRsyncOptions(), 'jobs[0][rsyncOptions]', 'ur_p1');
        ur_render_rsync_options(Config::defaultRsyncOptions(), 'jobs[1][rsyncOptions]', 'ur_p2');
        $html = (string) ob_get_clean();

        // Count via whitespace-tolerant patterns so reformatting the emitted
        // CSS/JS (indentation, spacing around tokens) can't break the test as long
        // as the assets are still emitted exactly once.
        $this->assertSame(
            1,
            preg_match_all('/window\s*\.\s*urOptionHelpWired\s*=\s*true/', $html),
            'Help toggle JS must be emitted exactly once per page.'
        );
        // Count a selector that appears exactly once within the emitted CSS block
        // (the reveal rule). Counting `.ur-help {` would over-count because the
        // touch-device `@media (hover:none)` query repeats that selector.
        $this->assertSame(
            1,
            preg_match_all('/\.ur-help-text\.ur-open\s*\{/', $html),
            'Help affordance CSS must be emitted exactly once per page.'
        );
    }

    /**
     * Regression for the "help dead on a fresh install" bug: on the Jobs tab
     * with NO configured jobs, the help CSS/JS must be emitted in LIVE page DOM,
     * NOT trapped inside the hidden <script type="text/html"> job template.
     *
     * Previously the first ur_render_rsync_options() call on a fresh install was
     * the one INSIDE #ur-job-template (no live job cards rendered before it), so
     * the once-guarded assets were emitted only as inert text inside that
     * template — `window.urOptionHelpWired` never ran and the help CSS never
     * applied. The page body now emits the assets explicitly at the top, before
     * any template. This test renders the real jobs.php body (empty config) and
     * asserts the `urOptionHelpWired` marker appears OUTSIDE the template block.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testJobsPageEmitsHelpAssetsLiveNotTrappedInTemplate(): void
    {
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/jobs.php');

        // The log viewer carries the progress2 note, shown only for logs with to-chk lines.
        $this->assertStringContainsString('<div id="ur-log-progress" class="ur-notice" hidden>', $html);
        $this->assertStringContainsString("if (modalProg) { modalProg.hidden = !/\\(xfr#\\d+, (?:to|ir)-chk=\\d+\\/\\d+\\)/.test(body.log || ''); }", $html);
        $this->assertSame(5, substr_count($html, 'if (modalProg) { modalProg.hidden = true; }'), 'hidden again on open, run change, a non-ok body, a failed fetch and close');

        // The help JS marker must be present at all...
        $this->assertSame(
            1,
            preg_match_all('/window\s*\.\s*urOptionHelpWired\s*=\s*true/', $html),
            'jobs.php must emit the help toggle JS exactly once.'
        );
        // ...and it must appear BEFORE the hidden job template, i.e. in live DOM,
        // not only inside the inert <script type="text/html"> block.
        $marker = strpos($html, 'urOptionHelpWired');
        $tpl    = strpos($html, '<script type="text/html" id="ur-job-template">');
        $this->assertNotFalse($marker, 'help JS marker not found in jobs.php output.');
        $this->assertNotFalse($tpl, 'job template not found in jobs.php output.');
        $this->assertLessThan(
            $tpl,
            $marker,
            'Help JS must be emitted in live page DOM BEFORE the <script type="text/html"> template '
            . '(on a fresh install with no job cards it must not be trapped inside the inert template).'
        );
        // And the reveal CSS rule must be present in live DOM too.
        $cssPos = strpos($html, '.ur-help-text.ur-open');
        $this->assertNotFalse($cssPos, 'help reveal CSS (.ur-help-text.ur-open) not found in jobs.php output.');
        $this->assertLessThan($tpl, $cssPos, 'Help reveal CSS must be emitted in live DOM before the template.');
    }

    /**
     * The Global Settings tab body must also emit the help assets in live DOM
     * (it renders only one option block and no template, but the assets must be
     * present whether this body is rendered alone or after the Jobs tab).
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSettingsPageEmitsHelpAssetsLive(): void
    {
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/settings.php');
        $this->assertSame(
            1,
            preg_match_all('/window\s*\.\s*urOptionHelpWired\s*=\s*true/', $html),
            'settings.php must emit the help toggle JS exactly once.'
        );
        $this->assertStringContainsString(
            '.ur-help-text.ur-open',
            $html,
            'settings.php must emit the help reveal CSS.'
        );
    }

    /**
     * The shared robust-fetch helpers (window.urAjax) must be emitted exactly once
     * per page by ur_emit_ajax_helpers(), mirroring the option-help once-guard.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAjaxHelpersEmittedExactlyOncePerPage(): void
    {
        require_once __DIR__ . '/../source/pages/_options_form.php';
        ob_start();
        ur_emit_ajax_helpers();
        ur_emit_ajax_helpers(); // second call must be a no-op (static guard)
        $html = (string) ob_get_clean();

        $this->assertSame(
            1,
            preg_match_all('/window\s*\.\s*urAjax\s*=/', $html),
            'Shared AJAX helpers (window.urAjax) must be emitted exactly once per page.'
        );
        // The helper surface the consumers rely on must be present.
        foreach (['postForm', 'postFormElement', 'errText', 'show', 'parseResponse'] as $fn) {
            $this->assertStringContainsString($fn, $html, "window.urAjax must expose $fn().");
        }
        // Settings does not reload after a save, and Jobs shares its page when
        // tabbed: the next Apply needs the revision this save produced, or the
        // handler refuses it as stale.
        $this->assertMatchesRegularExpression(
            '/typeof res\.body\.revision === \'number\'.*querySelectorAll\(\'input\[name="configRevision"\]\'\)/s',
            $html
        );
    }

    /**
     * The Jobs tab's two STATE-CHANGING AJAX handlers (the per-job run/dry/abort
     * action and the save-form submit — review finding #1's scope) must go through
     * the shared robust helpers so a non-JSON 403/500 surfaces WITH its HTTP
     * status instead of throwing in r.json() as a silent "Network error". (The
     * read-only GET pollers — status/log tails — are out of that finding's scope
     * and keep their simple r.json() reads, so we assert the POST path's helpers
     * are present rather than a blanket absence of r.json().)
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testJobsPageUsesRobustAjaxHelpers(): void
    {
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/jobs.php');
        $this->assertSame(
            1,
            preg_match_all('/window\s*\.\s*urAjax\s*=/', $html),
            'jobs.php must emit the shared AJAX helpers exactly once.'
        );
        // The run/dry/abort action uses urAjax.postForm; the save submit uses
        // urAjax.postFormElement; both report failures via urAjax.errText.
        $this->assertStringContainsString('window.urAjax.postForm(', $html,
            'jobs.php run/dry/abort must POST via window.urAjax.postForm.');
        $this->assertStringContainsString('window.urAjax.postFormElement(', $html,
            'jobs.php save must POST via window.urAjax.postFormElement.');
        $this->assertStringContainsString('window.urAjax.errText', $html,
            'jobs.php must surface non-JSON errors via window.urAjax.errText.');
    }

    /**
     * The Global Settings tab must likewise emit + use the shared AJAX helpers and
     * drop the brittle r.json() parse. Regression guard for review finding #1.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSettingsPageUsesRobustAjaxHelpers(): void
    {
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/settings.php');
        $this->assertSame(
            1,
            preg_match_all('/window\s*\.\s*urAjax\s*=/', $html),
            'settings.php must emit the shared AJAX helpers exactly once.'
        );
        $this->assertStringContainsString('window.urAjax.postFormElement(', $html,
            'settings.php save must POST via window.urAjax.postFormElement.');
        $this->assertStringContainsString('window.urAjax.errText', $html,
            'settings.php must surface non-JSON errors via window.urAjax.errText.');
        // settings.php has only the one save handler, so the brittle r.json()
        // parse must be gone entirely from it.
        $this->assertDoesNotMatchRegularExpression(
            '/\.then\(\s*function\s*\(\s*r\s*\)\s*\{\s*return\s+r\.json\(\)/',
            $html,
            'settings.php must not parse responses with the brittle r.json() pattern.'
        );
    }

    // --- CQ-03: shared CSRF-token resolver ---------------------------------

    public function testRenderCsrfTokenReadsVarGlobalAndDefaultsEmpty(): void
    {
        $prev = $GLOBALS['var'] ?? null;
        try {
            $GLOBALS['var'] = ['csrf_token' => 'tok-123'];
            $this->assertSame('tok-123', ur_render_csrf_token());

            // Missing/empty -> '' (a bare preview where the front controller
            // never populated $var).
            $GLOBALS['var'] = ['csrf_token' => ''];
            $this->assertSame('', ur_render_csrf_token());
            unset($GLOBALS['var']);
            $this->assertSame('', ur_render_csrf_token());
        } finally {
            if ($prev === null) {
                unset($GLOBALS['var']);
            } else {
                $GLOBALS['var'] = $prev;
            }
        }
    }

    // --- SEC-05: script-context JSON hardening ------------------------------

    public function testUrJsEscapesScriptBreakingCharacters(): void
    {
        // A value that would otherwise close the <script> element or break out of
        // a JS string must be \u-escaped, never emitted raw.
        $out = ur_js('</script><svg onload=alert(1)>');
        $this->assertStringNotContainsString('</script>', $out);
        $this->assertStringNotContainsString('<', $out);
        $this->assertStringNotContainsString('>', $out);

        // The HEX flags are actually in effect: a bare json_encode would leave
        // & and ' raw and emit the plain escape for the double-quote. Assert the
        // uXXXX hex escapes appear (matched without a backslash) + a round-trip.
        $val  = 'a"b' . "'" . 'c&d';
        $out2 = ur_js($val);
        $this->assertStringContainsString('u0022', $out2); // double-quote -> hex (JSON_HEX_QUOT)
        $this->assertStringContainsString('u0027', $out2); // apostrophe  -> hex (JSON_HEX_APOS)
        $this->assertStringContainsString('u0026', $out2); // ampersand   -> hex (JSON_HEX_AMP)
        $this->assertStringNotContainsString('&', $out2);  // never raw
        $this->assertSame($val, json_decode($out2));       // escapes are valid

        // ...and a normal token still round-trips as valid JSON.
        $this->assertSame('plain-token', json_decode(ur_js('plain-token')));
    }

    public function testPageBodiesEmitCsrfViaUrJsNotRawJsonEncode(): void
    {
        // Defence-in-depth regression: the inline-script HANDLER/CSRF vars must go
        // through ur_js() (HEX flags), never a bare json_encode().
        foreach (['jobs.php', 'status.php', 'credentials.php'] as $page) {
            $src = file_get_contents(__DIR__ . '/../source/pages/' . $page);
            $this->assertIsString($src, "could not read $page");
            $this->assertDoesNotMatchRegularExpression(
                '/=\s*json_encode\(\$(?:csrf|handlerUrl)\b/',
                $src,
                "$page must emit the CSRF/handler JS vars via ur_js(), not raw json_encode()."
            );
        }
    }

    public function testHistoryPageRendersPaginatedTableForConfiguredJob(): void
    {
        // Seed one job, render the History tab body, and confirm it wires the
        // job filter + paginated table + listHistory poller + log modal. Clean up
        // the temp config afterwards so other tests see a fresh default.
        $cfg = Config::defaults();
        $cfg['jobs'][] = Job::normalize([
            'id'        => 'j-hist-ui',
            'name'      => 'My History Job',
            'transport' => 'LOCAL',
            'pairs'     => [['local' => '/mnt/user/x/', 'remote' => '/mnt/disk1/x/']],
        ]);
        Config::save($cfg);
        try {
            $html = $this->renderPageBody(__DIR__ . '/../source/pages/history.php');
            // Job filter carries the configured job (escaped name present).
            $this->assertStringContainsString('id="ur-hist-job"', $html);
            $this->assertStringContainsString('My History Job', $html);
            // Paginated table + the read-only listHistory poller + pager controls.
            $this->assertStringContainsString('id="ur-hist-rows"', $html);
            $this->assertStringContainsString('action=listHistory', $html);
            $this->assertStringContainsString('id="ur-hist-prev"', $html);
            $this->assertStringContainsString('id="ur-hist-next"', $html);
            // Log modal opens a run's log via getJobLog?run=.
            $this->assertStringContainsString("logHref('getJobLog', r)", $html);
            $this->assertStringContainsString("'?action=' + action + '&id='", $html);
            $this->assertStringContainsString('id="ur-hist-modal"', $html);
        } finally {
            @unlink(Config::path());
        }
    }

    public function testHistoryPageShowsEmptyStateWithNoJobs(): void
    {
        @unlink(Config::path()); // ensure no jobs
        // ...and no History of a deleted job, which another test may have left.
        foreach (History::jobIds() as $id) {
            @unlink(History::path($id));
        }
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/history.php');
        $this->assertStringContainsString('No jobs configured yet', $html);
        // The table/poller must NOT render in the empty state.
        $this->assertStringNotContainsString('action=listHistory', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOverviewPageRendersJobRowsAndPoller(): void
    {
        $cfg = Config::defaults();
        $cfg['jobs'][] = Job::normalize([
            'id'        => 'j-ov',
            'name'      => 'Overview Job',
            'transport' => 'LOCAL',
            'pairs'     => [['local' => '/mnt/user/x/', 'remote' => '/mnt/disk1/x/']],
        ]);
        Config::save($cfg);
        try {
            $html = $this->renderPageBody(__DIR__ . '/../source/pages/overview.php');
            // One skeleton row per job, keyed by id, plus the live getStatus poll.
            $this->assertStringContainsString('data-jobid="j-ov"', $html);
            $this->assertStringContainsString('Overview Job', $html);
            $this->assertStringContainsString('action=getStatus', $html);
            $this->assertStringContainsString('id="ur-ov-rows"', $html);
        } finally {
            @unlink(Config::path());
        }
    }

    public function testOverviewPageShowsEmptyStateWithNoJobs(): void
    {
        @unlink(Config::path());
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/overview.php');
        $this->assertStringContainsString('No jobs configured yet', $html);
        $this->assertStringNotContainsString('action=getStatus', $html);
    }

    // --- global.secretsDir must stay visible on page load (not just writes) ---
    //
    // Regression for: a custom Secrets directory (global.secretsDir) makes the
    // handler write keys/connections to the configured /mnt path (handler.php
    // pushes Credentials::$secretsDirOverride before every AJAX action - see
    // handler.php's ur_dispatch(), around the "$urSecretsDir = Config::
    // secretsDir()" line), but a plain page load previously never pushed that
    // override, so Credentials::load() silently fell back to reading the
    // (empty) /boot credentials.json and the Credentials/Connections/Jobs tabs
    // looked empty even though the data was safely on disk at the configured
    // path.
    //
    // Config::sanitizeSecretsDir() confines the value to /mnt/<top>/<leaf> (see
    // Config.php), which doesn't exist on a dev/CI machine - like
    // HandlerCredentialsTest's secretsDir-migration tests, we can't drive a
    // real file move/read under /mnt here, only validate the push mechanism
    // itself (asserting Credentials::$secretsDirOverride ends up matching the
    // configured path after the page renders). The corresponding "override
    // correctly selects which file loads" half is already covered by
    // CredentialsTest::testSaveAndLoadUseOverrideDirNotBoot(); combined, the two
    // fully cover the reported symptom. RunInSeparateProcess isolates the
    // Credentials::$secretsDirOverride static mutation from other tests.

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCredentialsPagePushesConfiguredSecretsDirOverride(): void
    {
        $secretsDir = '/mnt/user/rsync';
        $cfg = Config::defaults();
        $cfg['global']['secretsDir'] = $secretsDir;
        Config::save($cfg);

        Credentials::$secretsDirOverride = null; // simulate a fresh request
        $this->renderPageBody(__DIR__ . '/../source/pages/credentials.php');

        $this->assertSame(
            $secretsDir,
            Credentials::$secretsDirOverride,
            'credentials.php must push the configured global.secretsDir onto '
            . 'Credentials::$secretsDirOverride before loading keys, the same way '
            . "handler.php's ur_dispatch() does for every AJAX action."
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testConnectionsPagePushesConfiguredSecretsDirOverride(): void
    {
        $secretsDir = '/mnt/user/rsync';
        $cfg = Config::defaults();
        $cfg['global']['secretsDir'] = $secretsDir;
        Config::save($cfg);

        Credentials::$secretsDirOverride = null; // simulate a fresh request
        $this->renderPageBody(__DIR__ . '/../source/pages/connections.php');

        $this->assertSame(
            $secretsDir,
            Credentials::$secretsDirOverride,
            'connections.php must push the configured global.secretsDir onto '
            . 'Credentials::$secretsDirOverride before loading keys/connections '
            . "(feeds every 'SSH key' <select>), the same way handler.php's "
            . 'ur_dispatch() does for every AJAX action.'
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testJobsPagePushesConfiguredSecretsDirOverride(): void
    {
        $secretsDir = '/mnt/user/rsync';
        $cfg = Config::defaults();
        $cfg['global']['secretsDir'] = $secretsDir;
        Config::save($cfg);

        Credentials::$secretsDirOverride = null; // simulate a fresh request
        $this->renderPageBody(__DIR__ . '/../source/pages/jobs.php');

        $this->assertSame(
            $secretsDir,
            Credentials::$secretsDirOverride,
            'jobs.php must push the configured global.secretsDir onto '
            . 'Credentials::$secretsDirOverride before loading connections '
            . '(feeds the per-job Connection <select>), the same way '
            . "handler.php's ur_dispatch() does for every AJAX action."
        );
    }

    // --- issue #139: the rsync DAEMON transport ----------------------------

    /**
     * D7 / F1: rsync's main.c:1558 rejects --contimeout outright (exit 1,
     * RERR_SYNTAX) on EVERY non-daemon transfer - remote-shell AND local - so
     * Rsync::buildArgv now drops the key off-daemon. The help must say so
     * instead of the old, actively wrong "Leave blank to use the SSH/rsync
     * default", which implied the flag worked on an SSH job.
     *
     * The reword must keep the "(--contimeout=SECONDS)" parenthetical, because
     * testEveryDescriptionNamesTheRsyncFlag matches every description against
     * the flag regex - asserted here directly so a future reword that drops it
     * fails with a message that says WHY.
     */
    public function testContimeoutHelpSaysItIsRsyncDaemonOnly(): void
    {
        $text = ur_option_help()['contimeout'];

        $this->assertSame(
            'Give up if the connection cannot be established within this many seconds '
            . '(--contimeout=SECONDS). rsync accepts this ONLY when connecting to an rsync '
            . 'daemon (rsyncd) - it rejects it outright on SSH and Local transfers, so it is '
            . 'dropped for those. Leave blank for no connect timeout.',
            $text
        );
        $this->assertStringContainsString('(--contimeout=SECONDS)', $text);
        $this->assertMatchesRegularExpression(
            '/\((?:-{1,2}[A-Za-z][\w-]*(?:=[A-Z]+)?)\)/',
            $text,
            'The contimeout reword must keep a flag parenthetical or '
            . 'testEveryDescriptionNamesTheRsyncFlag breaks.'
        );
        // The old copy claimed a fallback that does not exist: rsync EXITS on
        // this flag off-daemon, it does not fall back to an SSH default.
        $this->assertStringNotContainsString('Leave blank to use the SSH/rsync default', $text);
    }

    /**
     * --port and --password-file are carried in the transport-pieces bag that
     * Rsync::buildArgv receives, NEVER in the closed option whitelist: a
     * user-editable --password-file would be an arbitrary-file-read primitive
     * aimed at a remote daemon, and a whitelisted --port would split the source
     * of truth with the Connection's own port. Guard both the help map and the
     * rendered form so neither can grow a control for them.
     */
    public function testDaemonTransportFlagsNeverBecomeWhitelistOptions(): void
    {
        $helpKeys = array_keys(ur_option_help());
        foreach (['port', 'daemonPort', 'passwordFile', 'password'] as $forbidden) {
            $this->assertNotContains($forbidden, $helpKeys);
        }
        // The help map tracks the option keys, including the statistics mode.
        // (Canonicalizing, like testHelpMapKeysMatchWhitelistExactly: the help
        // map is grouped for reading, not stored in whitelist order.)
        $this->assertEqualsCanonicalizing(array_keys(Config::defaultRsyncOptions()), $helpKeys);
        $this->assertCount(42, $helpKeys);

        $html = $this->renderOptions(Config::defaultRsyncOptions(), 'global[defaultRsyncOptions]', 'ur_t139');
        foreach (['[port]', '[daemonPort]', '[passwordFile]', '--password-file', '--port='] as $needle) {
            $this->assertStringNotContainsString(
                $needle,
                $html,
                "The options form must never render a control for '$needle'."
            );
        }
    }

    /**
     * The Connections tab must render the per-card Transport select, seed it
     * from the stored value, and show the "rsyncd is not encrypted" warning on
     * a daemon card without the page Help toggle (display:block, not the usual
     * blockquote.inline_help default of hidden).
     *
     * Also covers the two things a legacy install depends on: a stored record
     * with NO transport key at all backfills to SSH on port 22, and a daemon
     * record defaults to port 873 - which is mergeConnection's clamp-transport-
     * BEFORE-port ordering, visible here end to end.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testConnectionsPageRendersTransportSelectAndDaemonWarning(): void
    {
        $this->seedConnections();
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/connections.php');

        // One transport select per card, plus one in the clone template.
        $this->assertSame(
            3,
            preg_match_all('/class="ur-conn-transport"/', $html),
            'Every connection card AND the #ur-conn-template must carry a Transport select.'
        );
        $this->assertStringContainsString(
            '<select id="ur_conn_0_transport" class="ur-conn-transport" '
            . 'name="connections[0][transport]" data-idb="ur_conn_0">',
            $html
        );
        $this->assertStringContainsString(
            '<select id="ur_conn___CIDX___transport" class="ur-conn-transport" '
            . 'name="connections[__CIDX__][transport]" data-idb="ur_conn___CIDX__">',
            $html
        );

        // Both options exist, and each card's stored transport is pre-selected:
        // card 0 (legacy, no transport key) SSH, card 1 DAEMON.
        $this->assertSame(
            [
                ['SSH', ' selected'], ['DAEMON', ''],       // card 0 - legacy
                ['SSH', ''], ['DAEMON', ' selected'],       // card 1 - daemon
                ['SSH', ' selected'], ['DAEMON', ''],       // the clone template
            ],
            $this->transportOptions($html)
        );

        // The unencrypted warning: present on every card, forced visible only on
        // the daemon one. It must NOT be behind the page Help toggle.
        $this->assertSame(
            ['display:none', 'display:block', 'display:none'],
            $this->attrList($html, '/<blockquote class="inline_help ur-daemon-warn" style="([^"]*)"/')
        );
        $this->assertStringContainsString(
            'the rsync daemon protocol is NOT encrypted. Only a challenge/response (MD4 with '
            . 'old peers) protects the module secret, and file names and file contents travel in '
            . 'clear over the network. Use SSH transport on any untrusted network.',
            $html
        );

        // mergeConnection clamps the transport BEFORE choosing the port default,
        // so a legacy record lands on 22 and a daemon record on 873.
        $this->assertStringContainsString(
            'id="ur_conn_0_port" name="connections[0][port]" value="22" placeholder="22"',
            $html
        );
        $this->assertStringContainsString(
            'id="ur_conn_1_port" name="connections[1][port]" value="873" placeholder="873"',
            $html
        );

        // The summary table names transport and auth in words, never the raw
        // codes; a daemon row's Auth cell says whether a module secret is set
        // rather than echoing a meaningless authMethod.
        $tbody = $this->collapse($this->between($html, '<tbody>', '</tbody>'));
        $this->assertStringContainsString(
            '<tr> <td>Legacy NAS</td> <td>SSH (rsync over SSH)</td> <td>nas.local:22</td> <td>root</td> <td>Key file on disk</td> </tr>',
            $tbody
        );
        $this->assertStringContainsString(
            '<tr> <td>Daemon NAS</td> <td>rsync daemon (rsyncd)</td> <td>nas2.local:873</td> <td>moduser</td> <td>None</td> </tr>',
            $tbody
        );
        $this->assertStringContainsString(
            '<th>Name</th> <th>Transport</th> <th>Host</th> <th>User</th> <th>Auth</th>',
            $this->collapse($this->between($html, '<thead>', '</thead>'))
        );
    }

    /**
     * Every SSH-only control on a DAEMON card must be seeded hidden SERVER-side
     * (before any JS runs) and every daemon-only control shown - and the exact
     * reverse on an SSH card. Asserted as an invariant over the whole card
     * rather than a list of ids, so a row added later is covered too.
     *
     * The one shared control is the password row: it is the SAME single input
     * on both transports (a second input with the same name would also submit,
     * PHP would keep the last, and the blank-preserves-the-stored-value rule
     * would make an SSH password unchangeable), so it must be visible on the
     * daemon card and must NOT carry ur-ssh-only.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testConnectionsPageHidesSshOnlyControlsOnADaemonCard(): void
    {
        $this->seedConnections();
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/connections.php');

        $daemonCard = $this->between($html, 'data-conn-id="c-daemon"', '<script type="text/html"');
        $this->assertNotSame('', $daemonCard, 'daemon card not found in connections.php output.');

        $sshOnly = $this->tagsWithClass($daemonCard, 'ur-ssh-only');
        $this->assertGreaterThanOrEqual(10, count($sshOnly), 'expected the SSH-only rows on the card.');
        foreach ($sshOnly as $tag) {
            $this->assertStringContainsString(
                'style="display:none"',
                $tag,
                "A .ur-ssh-only element must be seeded hidden on a DAEMON card: $tag"
            );
        }
        foreach ($this->tagsWithClass($daemonCard, 'ur-daemon-only') as $tag) {
            $this->assertStringNotContainsString(
                'display:none',
                $tag,
                "A .ur-daemon-only element must be visible on a DAEMON card: $tag"
            );
        }
        // The single shared password row: visible, relabelled, not SSH-only.
        $this->assertStringContainsString('<dt class="ur-auth-pass" id="ur_conn_1_passrow_dt">', $daemonCard);
        $this->assertStringContainsString('<dd class="ur-auth-pass" id="ur_conn_1_passrow_dd">', $daemonCard);
        $this->assertSame(
            1,
            preg_match_all('/name="connections\[1\]\[password\]"/', $daemonCard),
            'There must be exactly ONE password input per card, relabelled - never a second one.'
        );
        $this->assertStringContainsString('>Module secret</span>', $daemonCard);

        // ...and the mirror image on the SSH card: daemon-only help hidden, the
        // transport-driven SSH rows visible. (The ur-auth-* rows carry their own
        // auth-method hiding, which is a different toggle, so they are excluded.)
        $sshCard = $this->between($html, 'data-conn-id="c-legacy"', 'data-conn-id="c-daemon"');
        $this->assertNotSame('', $sshCard, 'legacy SSH card not found in connections.php output.');
        foreach ($this->tagsWithClass($sshCard, 'ur-daemon-only') as $tag) {
            $this->assertStringContainsString(
                'style="display:none"',
                $tag,
                "A .ur-daemon-only element must be seeded hidden on an SSH card: $tag"
            );
        }
        foreach ($this->tagsWithClass($sshCard, 'ur-ssh-only') as $tag) {
            if (strpos($tag, 'ur-auth-') !== false) {
                continue; // hidden by the auth-method toggle, not the transport one
            }
            $this->assertStringNotContainsString(
                'display:none',
                $tag,
                "A .ur-ssh-only element must be visible on an SSH card: $tag"
            );
        }
    }

    /**
     * The at-rest warning under the password field is transport-specific ADVICE
     * wrapped around a shared fact. The fact (obfuscated, not encrypted, on a
     * world-readable flash) is true for a module secret and must stay; the advice
     * "Prefer key auth" is unactionable on rsyncd, which has no key auth at all,
     * so the blockquote is class-toggled like every other transport-specific box
     * on the card rather than left saying the wrong thing.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPasswordAdviceIsTransportSpecific(): void
    {
        $this->seedConnections();
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/connections.php');

        $daemonCard = $this->between($html, 'data-conn-id="c-daemon"', '<script type="text/html"');
        $this->assertNotSame('', $daemonCard, 'daemon card not found in connections.php output.');
        $sshCard = $this->between($html, 'data-conn-id="c-legacy"', 'data-conn-id="c-daemon"');
        $this->assertNotSame('', $sshCard, 'legacy SSH card not found in connections.php output.');

        // Both variants are rendered on both cards (the toggle is display-only),
        // so look inside the password row and pick the one that is SHOWN there.
        $shownAdvice = static function (string $card): string {
            // NB the needle stops at the quote, not '">': on an SSH card whose
            // auth is not PASSWORD the same <dd> also carries style="display:none".
            $row = (string) strstr((string) strstr($card, '_passrow_dd"'), '</dd>', true);
            $m   = [];
            preg_match_all(
                '/<blockquote class="inline_help (ur-(?:ssh|daemon)-only)"(?: style="([^"]*)")?><p>(.*?)<\/p>/s',
                $row,
                $m,
                PREG_SET_ORDER
            );
            foreach ($m as $bq) {
                if (($bq[2] ?? '') !== 'display:none') {
                    return $bq[3];
                }
            }
            return '';
        };

        $daemonAdvice = $shownAdvice($daemonCard);
        $this->assertStringContainsString('Module secrets are stored OBFUSCATED', $daemonAdvice);
        $this->assertStringContainsString('world-readable USB flash', $daemonAdvice, 'the at-rest fact must stay');
        $this->assertStringContainsString('rsyncd has no key auth', $daemonAdvice);
        $this->assertStringNotContainsString(
            'Prefer key auth',
            $daemonAdvice,
            'rsyncd has no key auth, so that advice must not be the visible one'
        );

        // The SSH variant is still rendered on the daemon card, just seeded hidden.
        $this->assertStringContainsString(
            '<blockquote class="inline_help ur-ssh-only" style="display:none"><p><strong>Warning:</strong> '
            . 'Passwords are stored OBFUSCATED',
            $daemonCard
        );

        // ...and the exact mirror on the SSH card.
        $sshAdvice = $shownAdvice($sshCard);
        $this->assertStringContainsString('Passwords are stored OBFUSCATED', $sshAdvice);
        $this->assertStringContainsString('Prefer key auth', $sshAdvice);
        $this->assertStringContainsString(
            '<blockquote class="inline_help ur-daemon-only" style="display:none"><p><strong>Warning:</strong> '
            . 'Module secrets are stored OBFUSCATED',
            $sshCard
        );
    }

    /**
     * The transport toggle is entirely CLIENT-side: nothing in the rendered HTML
     * proves that switching a card's select actually re-hides anything. The
     * server-seeded state is asserted above; this pins the JS that keeps it in
     * step, against the SOURCE TEXT, exactly as testPagesWireTheJobTransportIntoThePreview
     * pins _options_form.php's listener. Deleting any one of these lines leaves a
     * card that looks right on load and lies the moment the user touches it -
     * and the `el.required = false` line is what stops a HIDDEN required field
     * blocking Apply with an unfocusable-control error.
     */
    public function testConnectionsPageJsTogglesEveryTransportClassAndClearsHiddenRequired(): void
    {
        $js = file_get_contents(__DIR__ . '/../source/pages/connections.php');
        $this->assertIsString($js);

        foreach ([
            ".ur-ssh-only'),    function (el) { el.style.display = isDaemon ? 'none'  : '';      }",
            ".ur-daemon-only'), function (el) { el.style.display = isDaemon ? ''      : 'none';  }",
            ".ur-daemon-warn'), function (el) { el.style.display = isDaemon ? 'block' : 'none';  }",
        ] as $needle) {
            $this->assertStringContainsString($needle, $js, 'syncConnTransport must toggle every class, in the right direction');
        }
        $this->assertStringContainsString(
            "var el = document.getElementById(idb + s); if (el) { el.required = false; }",
            $js,
            'a hidden `required` control must be de-required or the browser refuses to submit'
        );
        $this->assertStringContainsString(
            "if (passInput) { passInput.required = false; }",
            $js,
            'an anonymous module needs no secret, so the shared password input must not stay required'
        );
        $this->assertStringContainsString(
            "if (authSel) { syncAuthRequired(authSel); }",
            $js,
            'switching back to SSH must re-apply the auth-specific hiding'
        );
    }

    public function testConnectionsPageOnlyRewritesAPortStillHoldingTheOtherTransportsDefault(): void
    {
        $js = file_get_contents(__DIR__ . '/../source/pages/connections.php');
        $this->assertIsString($js);

        // Both assignments exist and BOTH are guarded on the field still holding
        // the other transport's default, so a user-chosen 8730 survives a toggle.
        $this->assertStringContainsString(
            "if (isDaemon) { if (v === '' || v === '22')  { port.value = '873'; } }",
            $js
        );
        $this->assertStringContainsString(
            "else          { if (v === '' || v === '873') { port.value = '22';  } }",
            $js
        );
        // ...and the whole rewrite is skipped unless the transport CHANGED under
        // the user's hands: the on-load seeder runs this for every card, and an
        // SSH connection stored on 873 is exactly the misconfiguration the plugin
        // warns about - silently rewriting it to 22 on mere page view would
        // persist a value nobody typed on the next Apply.
        $this->assertStringContainsString(
            "if (prev === undefined || prev === sel.value) { return; }",
            $js,
            'the seeding pass must touch no stored port'
        );
        $this->assertSame(
            2,
            preg_match_all('/port\\.value = \'(?:873|22)\';/', $js),
            'there must be no unguarded port assignment'
        );
    }

    public function testConnectionsPageSeedsTransportAfterAuthAndListensForTransportChanges(): void
    {
        $js = file_get_contents(__DIR__ . '/../source/pages/connections.php');
        $this->assertIsString($js);

        // Ordering constraint: syncConnTransport re-invokes syncAuthRequired on
        // its SSH branch, so it must run LAST or an SSH card's auth-specific
        // hiding is immediately overwritten. Both seeders, both call sites.
        $pairs = [];
        $m     = [];
        preg_match_all('/syncAll(AuthRequired|ConnTransport)\(\);/', $js, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[1] as $hit) {
            $pairs[] = $hit[0];
        }
        $this->assertSame(
            ['AuthRequired', 'ConnTransport', 'AuthRequired', 'ConnTransport'],
            $pairs,
            'both seeders must call syncAllAuthRequired() BEFORE syncAllConnTransport()'
        );

        // And the delegated change listener must actually route the select.
        $this->assertStringContainsString(
            "} else if (t && t.classList && t.classList.contains('ur-conn-transport')) {",
            $js
        );
        $this->assertStringContainsString('syncConnTransport(t);', $js);
    }

    public function testTestConnectionResultIsWrittenWithTextContentNeverInnerHtml(): void
    {
        // A daemon module listing is answered PRE-AUTH (clientserver.c:1420-1424),
        // so anyone who can reach port 873 controls the text in b.message. It is
        // filtered and capped server-side, but the DOM write is the last line of
        // defence and nothing else pins it.
        $js = file_get_contents(__DIR__ . '/../source/pages/connections.php');
        $this->assertIsString($js);

        $this->assertSame(0, preg_match_all('/resultEl\.innerHTML/', $js));
        $this->assertStringContainsString("resultEl.textContent = b.message || urI18n('ok', 'OK');", $js);
        $this->assertStringContainsString(
            "resultEl.textContent = b.message + (b.reason ? ' [' + b.reason + ']' : '');",
            $js
        );
        $this->assertStringContainsString("resultEl.textContent = window.urAjax.errText(res, urI18n('conn.testFailed', 'Connection test failed.'));", $js);

        // Nothing anywhere on the page may put a RESPONSE value into innerHTML.
        // The three innerHTML sites that exist are page-authored markup (the
        // discover progress bar) and the clone template - all static, none
        // server-fed. A fourth needs a look, so the count is pinned.
        $m = [];
        preg_match_all('/^.*\.innerHTML\b.*$/m', $js, $m);
        $this->assertCount(3, $m[0], 'a new innerHTML site needs a look: ' . implode(' | ', $m[0]));
        foreach ($m[0] as $line) {
            foreach (['b.message', 'b.reason', 'res.', 'body'] as $fromServer) {
                $this->assertStringNotContainsString(
                    $fromServer,
                    $line,
                    "daemon output is untrusted and must never reach innerHTML: $line"
                );
            }
        }
    }

    /**
     * The daemon-only help bodies and the reworded SSH ones are asserted to EXIST
     * and be visible elsewhere; this pins their CONTENT, so a blank <p> in the
     * right place cannot pass. Same treatment the password advice already gets.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDaemonOnlyHelpCopyIsPresentVerbatim(): void
    {
        $this->seedConnections();
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/connections.php');

        $this->assertStringContainsString(
            'The remote host&#039;s SSH port (usually 22). This is NOT the &quot;Rsync Server&quot; / '
            . 'rsyncd port 873 that NAS appliances expose - to talk to that, set Transport to '
            . '&quot;rsync daemon (rsyncd)&quot; instead.',
            $html
        );
        $this->assertStringContainsString(
            'The rsync daemon (rsyncd) port - 873 unless the NAS was configured otherwise. '
            . 'This is NOT an SSH port.',
            $html
        );
        $this->assertStringContainsString(
            'The rsyncd module user, from the daemon&#039;s &quot;auth users&quot; setting or the NAS '
            . '&quot;Rsync Server&quot; page - not an SSH account. If the module has no auth users, '
            . 'any value works and no secret is needed.',
            $html
        );
        // The pre-daemon wording claimed the plugin cannot speak rsyncd at all.
        $this->assertStringNotContainsString('a different protocol which this plugin does not speak', $html);
    }

    /**
     * Connect timeout drives exactly one thing - `ssh -o ConnectTimeout=N` in
     * Ssh::buildSshArgv - so on a daemon card it configures nothing and must be
     * hidden with the rest of the SSH-only rows. Showing it promises a bound the
     * daemon transport does not have (that is the --contimeout rsync option).
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testConnectTimeoutIsAnSshOnlyRow(): void
    {
        $this->seedConnections();
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/connections.php');

        $daemonCard = $this->between($html, 'data-conn-id="c-daemon"', '<script type="text/html"');
        $this->assertNotSame('', $daemonCard);
        $this->assertStringContainsString(
            '<dt class="ur-ssh-only" style="display:none"><label for="ur_conn_1_timeout">',
            $daemonCard
        );
        $this->assertStringContainsString(
            '<dd class="ur-ssh-only" style="display:none"><input type="text" id="ur_conn_1_timeout"',
            $daemonCard
        );

        $sshCard = $this->between($html, 'data-conn-id="c-legacy"', 'data-conn-id="c-daemon"');
        $this->assertStringContainsString(
            '<dt class="ur-ssh-only"><label for="ur_conn_0_timeout">',
            $sshCard
        );
    }

    /**
     * The live options preview renders from Rsync::optionTokens(), and its own
     * note says these flags are what runs - so it must be told the transport.
     * --contimeout is emitted only on rsync daemon transport, so an SSH job that
     * sets it previewed a flag the run then dropped.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOptionsPreviewIsRenderedForTheJobsOwnTransport(): void
    {
        $opts = Config::mergeRsyncOptions(['contimeout' => '30']);

        $preview = static function (?string $transport) use ($opts): string {
            ob_start();
            ur_render_rsync_options($opts, 'jobs[0][rsyncOptions]', 'ur_j0', $transport);
            $html = (string) ob_get_clean();
            $m = [];
            preg_match('/<code class="ur-preview-out" aria-live="polite">(.*?)<\/code>/s', $html, $m);
            return $m[1] ?? '';
        };

        $this->assertStringContainsString('--contimeout=30', $preview('DAEMON'));
        $this->assertStringNotContainsString('--contimeout', $preview('SSH'));
        $this->assertStringNotContainsString('--contimeout', $preview('LOCAL'));
        // The Global Settings block passes no transport: shared by jobs of every
        // transport, so it shows the flag (and the global save warns about it).
        $this->assertStringContainsString('--contimeout=30', $preview(null));
    }

    public function testPreviewNoteNamesTheTransportFlagsGenerically(): void
    {
        // The note is the preview's own claim about what else the run adds. It
        // used to say "the SSH transport", which is wrong now: a daemon job's
        // added pieces are --port and --password-file, not -e.
        ob_start();
        ur_render_rsync_options(Config::defaultRsyncOptions(), 'jobs[0][rsyncOptions]', 'ur_j0');
        $html = (string) ob_get_clean();

        $note = $this->between($html, '<div class="ur-preview-note">', '</div>');
        $this->assertStringContainsString(
            'These option flags only. The log-level flags, --log-file, the transport flags and the '
            . 'source/destination paths are added when the job runs.',
            $note
        );
        $this->assertStringNotContainsString('the SSH transport', $html);
    }

    public function testSettingsSecretsHelpNamesTheModuleSecretAsAStoredSecret(): void
    {
        // credentials.json now holds a fourth kind of secret; the secretsDir help
        // is where a user reads what is at rest on the world-readable flash.
        $settings = file_get_contents(__DIR__ . '/../source/pages/settings.php');
        $this->assertIsString($settings);
        $this->assertStringContainsString(
            'your SSH keys, obfuscated passwords and rsync daemon module secrets, and saved host keys',
            $settings
        );
    }

    /**
     * The two halves of that: the job card must hand its transport to the
     * renderer, and the client must send it when it re-previews after an edit -
     * including when the transport select itself changes, which happens OUTSIDE
     * the options block the other listeners are delegated on.
     */
    public function testPagesWireTheJobTransportIntoThePreview(): void
    {
        $jobs = file_get_contents(__DIR__ . '/../source/pages/jobs.php');
        $this->assertIsString($jobs);
        $this->assertStringContainsString(
            "ur_render_rsync_options(\$opts, \$p . '[rsyncOptions]', \$idb . '_opts_fields', \$transport);",
            $jobs,
            'the job card must pass its own transport to the options renderer'
        );

        $form = file_get_contents(__DIR__ . '/../source/pages/_options_form.php');
        $this->assertIsString($form);
        $this->assertStringContainsString("params.append('transport', transport);", $form);
        $this->assertStringContainsString("card.querySelector('.ur-transport-select')", $form);
        $this->assertStringContainsString(
            "if (!t || !t.classList || !t.classList.contains('ur-transport-select')) { return; }",
            $form,
            'changing the transport must re-run the preview'
        );

        // The Global Settings block genuinely has no transport to pass.
        $settings = file_get_contents(__DIR__ . '/../source/pages/settings.php');
        $this->assertIsString($settings);
        $this->assertStringContainsString(
            "ur_render_rsync_options(\$defaultOpts, 'global[defaultRsyncOptions]', 'ur_global');",
            $settings
        );
    }

    /**
     * With no saved connections the empty-state row must span the table's new
     * width (the Transport column took it from 4 columns to 5), and the clone
     * template must still seed a fresh card as SSH on port 22.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testConnectionsPageEmptyStateSpansTheTransportColumn(): void
    {
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/connections.php');

        $this->assertStringContainsString('<td colspan="5">No connections yet', $html);
        $this->assertStringNotContainsString('colspan="4"', $html);
        // Only the clone template renders; a new card defaults to SSH on 22.
        $this->assertSame(
            1,
            preg_match_all('/class="ur-conn-transport"/', $html),
            'With no connections only #ur-conn-template should render a Transport select.'
        );
        $this->assertSame([['SSH', ' selected'], ['DAEMON', '']], $this->transportOptions($html));
        $this->assertStringContainsString(
            'id="ur_conn___CIDX___port" name="connections[__CIDX__][port]" value="22" placeholder="22"',
            $html
        );
    }

    /**
     * The Jobs tab must offer DAEMON as a third transport, require a Connection
     * for it, and explain that a daemon pair's right-hand box is a MODULE
     * reference.
     *
     * The Connection <select> is fed from the RAW (unmerged) credentials array,
     * so a pre-daemon record has no 'transport' key at all: the label suffix
     * must be read with ?? 'SSH' and must NEVER filter or group the options - a
     * dropped option would let the next save silently clear the job's
     * connectionId. Both branches are asserted.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testJobsPageOffersDaemonTransportAndModuleGuidance(): void
    {
        $this->seedConnections();
        $cfg = Config::defaults();
        $cfg['jobs'][] = Job::normalize([
            'id'           => 'j-daemon',
            'name'         => 'Daemon Job',
            'transport'    => 'DAEMON',
            'connectionId' => 'c-daemon',
            'direction'    => 'PULL',
            'pairs'        => [['local' => '/mnt/user/photos/', 'remote' => 'rsync_bkp/photos']],
        ]);
        Config::save($cfg);

        $html = $this->renderPageBody(__DIR__ . '/../source/pages/jobs.php');

        // All three transports, with the stored DAEMON pre-selected on the card.
        $card = $this->between($html, 'id="ur_job_0_transport"', '</select>');
        $this->assertSame(
            '<option value="SSH">SSH (rsync over SSH)</option>'
            . '<option value="LOCAL">Local (this server)</option>'
            . '<option value="DAEMON" selected>rsync daemon (rsyncd)</option>',
            trim($this->between($card, '>', '')),
            'The job Transport select must offer SSH, LOCAL and DAEMON in that order.'
        );

        // A daemon job needs a Connection: both the `required` attribute and the
        // visual marker are seeded server-side ($connRequired = transport !== LOCAL).
        $this->assertStringContainsString(
            'id="ur_job_0_conn" class="ur-conn-select" data-transport="ur_job_0_transport" '
            . 'name="jobs[0][connectionId]" required>',
            $html
        );
        $this->assertStringNotContainsString(
            '<abbr class="ur-required ur-conn-required" title="Required" style="display:none">',
            $html,
            'The Connection required marker must be shown for a DAEMON job.'
        );
        // ...and the client rule matches the server rule (not LOCAL), so a
        // daemon job is never silently un-required in the browser.
        $this->assertStringContainsString("var needsConn = (transportSel.value !== 'LOCAL');", $html);

        // Pair guidance + the reworded direction/connection help.
        $this->assertStringContainsString(
            'For an rsync daemon job the right box is a MODULE reference on the daemon - just '
            . '&quot;rsync_bkp&quot;, or &quot;rsync_bkp/photos&quot; for a folder inside it. No host '
            . 'and no leading slash: the host, port, username and module secret all come from the Connection.',
            $html
        );
        $this->assertStringContainsString(
            'Direction applies to SSH and rsync daemon transports; a Local job always copies left to right.',
            $html
        );
        // The old SSH-only direction copy is gone.
        $this->assertStringNotContainsString('Direction only applies to SSH transport.', $html);
    }

    /**
     * The per-job Connection <select> must RENDER every saved connection,
     * daemon ones included, and HIDE (never drop, never group) the ones whose
     * transport differs from the job's. A connection dropped from this select
     * would let the next save silently clear the job's connectionId; the
     * transport is read with ?? 'SSH' so a record that predates the field
     * still renders, and a selected mismatch stays visible but marked.
     *
     * Driven through ur_render_job_card() directly rather than the whole page:
     * the card renderer reads `global $urConnections`, and renderPageBody()
     * include()s the body inside a METHOD, so the page's own top-level
     * assignment lands in a function-local instead of the global. (On a real
     * webGui page the body is included at global scope, so this is a harness
     * artifact only - the page's own load path is covered by
     * testJobsPagePushesConfiguredSecretsDirOverride.) Feeding the global
     * directly also lets us hand the renderer a record with NO transport key at
     * all, which Credentials::save() would otherwise backfill.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testJobsPageHidesOtherTransportConnectionsWithoutDroppingAny(): void
    {
        // Defines ur_render_job_card() (function declarations are global no
        // matter where the file is included from).
        $this->renderPageBody(__DIR__ . '/../source/pages/jobs.php');

        $GLOBALS['urConnections'] = [
            ['id' => 'c-legacy', 'name' => 'Legacy NAS'],                            // no transport key at all
            ['id' => 'c-ssh',    'name' => 'SSH NAS',    'transport' => 'SSH'],
            ['id' => 'c-daemon', 'name' => 'Daemon NAS', 'transport' => 'DAEMON'],
            ['id' => 'c-lower',  'name' => 'Lower NAS',  'transport' => 'daemon'],   // hand-edited casing
        ];

        ob_start();
        ur_render_job_card(
            Job::normalize([
                'id'           => 'j-daemon',
                'name'         => 'Daemon Job',
                'transport'    => 'DAEMON',
                'connectionId' => 'c-daemon',
                'pairs'        => [['local' => '/mnt/user/photos/', 'remote' => 'rsync_bkp/photos']],
            ]),
            0
        );
        $card = (string) ob_get_clean();

        $select = $this->between($card, 'name="jobs[0][connectionId]"', '</select>');
        $this->assertNotSame('', $select, 'the Connection select did not render.');
        preg_match_all('/<option value="[^"]*"[^>]*>[^<]*<\/option>/', $select, $m);
        $this->assertSame([
            '<option value="">(none)</option>',
            '<option value="c-legacy" data-transport="SSH" data-label="Legacy NAS" hidden>Legacy NAS</option>',
            '<option value="c-ssh" data-transport="SSH" data-label="SSH NAS" hidden>SSH NAS</option>',
            '<option value="c-daemon" data-transport="DAEMON" data-label="Daemon NAS [rsyncd]" selected>Daemon NAS [rsyncd]</option>',
            '<option value="c-lower" data-transport="DAEMON" data-label="Lower NAS [rsyncd]">Lower NAS [rsyncd]</option>',
        ], $m[0]);
        $this->assertStringNotContainsString('<optgroup', $select);

        // An SSH job that still points at a daemon connection keeps it, marked.
        ob_start();
        ur_render_job_card(Job::normalize([
            'id' => 'j-ssh', 'name' => 'SSH Job', 'transport' => 'SSH', 'connectionId' => 'c-daemon',
            'pairs' => [['local' => '/mnt/user/photos/', 'remote' => '/srv/photos/']],
        ]), 1);
        $ssh = $this->between((string) ob_get_clean(), 'name="jobs[1][connectionId]"', '</select>');
        $this->assertStringContainsString('<option value="c-daemon" data-transport="DAEMON" data-label="Daemon NAS [rsyncd]" selected>Daemon NAS [rsyncd] (other transport)</option>', $ssh);
        $this->assertStringContainsString('<option value="c-lower" data-transport="DAEMON" data-label="Lower NAS [rsyncd]" hidden>', $ssh);
        $this->assertStringContainsString('<option value="c-ssh" data-transport="SSH" data-label="SSH NAS">', $ssh);

        // The client re-filters on a transport change the same way.
        $js = (string) file_get_contents(__DIR__ . '/../source/pages/jobs.php');
        $this->assertStringContainsString("var other = tr !== 'LOCAL' && ot !== tr;", $js);
        $this->assertStringContainsString('o.hidden = other && !o.selected;', $js);

        // The help under the select names both remote transports now (this
        // branch only renders when connections exist, which is why it lives
        // here rather than in the whole-page test).
        $this->assertStringContainsString(
            'Used for SSH and rsync daemon transports. Manage connections in the Connections tab.',
            $card
        );
        $this->assertStringNotContainsString('Used for SSH transport.', $card);
    }

    // --- snapshot mode in the Jobs and Connections forms ---------------------

    /** @return array<string,mixed> a stored snapshot job */
    private function snapshotJob(): array
    {
        return Job::normalize([
            'id' => 'j-snap', 'name' => 'Snap', 'transport' => 'SSH', 'connectionId' => 'c-legacy',
            'targetMarker' => '/mnt/backup/.unraid-rsync-target', 'targetMarkerContent' => 'uuid-1',
            'pairs' => [
                ['local' => '/mnt/user/appdata/', 'remote' => '', 'sub' => 'appdata', 'seed' => true],
                ['local' => '/mnt/user/docs/', 'remote' => '', 'sub' => 'docs'],
            ],
            'snapshot' => ['enabled' => true, 'root' => '/mnt/backup/snapshots/snap', 'keepDaily' => 9, 'pruneDryRun' => false],
        ]);
    }

    /** @return array<string,mixed> a stored mirror job */
    private function mirrorJob(): array
    {
        return Job::normalize([
            'id' => 'j-mirror', 'name' => 'Mirror', 'transport' => 'SSH', 'connectionId' => 'c-legacy',
            'pairs' => [['local' => '/mnt/user/appdata/', 'remote' => '/mnt/backup/mirror/']],
        ]);
    }

    /** Render one job card (the page body must have been rendered once). */
    private function card(array $job, int|string $index): Dom\HTMLDocument
    {
        ob_start();
        ur_render_job_card($job, $index);
        return Dom\HTMLDocument::createFromString('<!doctype html><body>' . ob_get_clean(), LIBXML_NOERROR);
    }

    /**
     * Every control name in document order, with the placeholders replaced the
     * way addJob() / addPair() replace them.
     *
     * @return array<int,string>
     */
    private function names(Dom\ParentNode $doc): array
    {
        $out = [];
        foreach ($doc->querySelectorAll('[name]') as $el) {
            $out[] = str_replace(['__IDX__', '__PIDX__'], '0', (string) $el->getAttribute('name'));
        }
        return $out;
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSnapshotBlockRendersOnAndOff(): void
    {
        $this->renderPageBody(__DIR__ . '/../source/pages/jobs.php');

        $on = $this->card($this->snapshotJob(), 0);
        $this->assertTrue($on->querySelector('.ur-snap-toggle')->hasAttribute('checked'));
        $this->assertSame('/mnt/backup/snapshots/snap', $on->querySelector('[name="jobs[0][snapshot][root]"]')->getAttribute('value'));
        $this->assertSame('9', $on->querySelector('[name="jobs[0][snapshot][keepDaily]"]')->getAttribute('value'));
        $this->assertSame('4', $on->querySelector('[name="jobs[0][snapshot][keepWeekly]"]')->getAttribute('value'));
        $this->assertSame('0', $on->querySelector('[name="jobs[0][snapshot][keepMonthly]"]')->getAttribute('value'));
        $this->assertSame('3', $on->querySelector('[name="jobs[0][snapshot][maxPrunePerRun]"]')->getAttribute('value'));
        $this->assertFalse($on->querySelector('input[type="checkbox"][name="jobs[0][snapshot][pruneDryRun]"]')->hasAttribute('checked'));
        foreach ($on->querySelectorAll('.ur-snap-field') as $el) {
            $this->assertFalse($el->hasAttribute('disabled'), (string) $el->getAttribute('name'));
        }
        foreach ($on->querySelectorAll('.ur-snap-only') as $el) {
            $this->assertStringNotContainsString('display:none', (string) $el->getAttribute('style'));
        }

        $off = $this->card($this->mirrorJob(), 0);
        $this->assertFalse($off->querySelector('.ur-snap-toggle')->hasAttribute('checked'));
        // The defaults, with prune dry run on, ready for when the switch is turned on.
        $this->assertSame('7', $off->querySelector('[name="jobs[0][snapshot][keepDaily]"]')->getAttribute('value'));
        $this->assertTrue($off->querySelector('input[type="checkbox"][name="jobs[0][snapshot][pruneDryRun]"]')->hasAttribute('checked'));
        $this->assertSame(9, $off->querySelectorAll('.ur-snap-field')->length, 'seven settings plus one pair\'s sub and seed');
        foreach ($off->querySelectorAll('.ur-snap-field') as $el) {
            $this->assertTrue($el->hasAttribute('disabled'), (string) $el->getAttribute('name'));
        }
        foreach ($off->querySelectorAll('.ur-snap-only') as $el) {
            $this->assertStringContainsString('display:none', (string) $el->getAttribute('style'));
        }
        // The switch itself always posts: a hidden 0, then the box.
        $this->assertSame(2, $off->querySelectorAll('[name="jobs[0][snapshot][enabled]"]:not([disabled])')->length);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testJobCardAndPairRowTemplatesMatchTheRenderedOnes(): void
    {
        $this->seedConnections();
        $cfg = Config::defaults();
        $cfg['jobs'] = [array_merge($this->snapshotJob(), ['pairs' => [$this->snapshotJob()['pairs'][0]]])];
        Config::save($cfg);
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/jobs.php');
        $page = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $html, LIBXML_NOERROR);

        $template = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $page->getElementById('ur-job-template')->textContent, LIBXML_NOERROR);
        $rendered = $page->querySelector('#ur-jobs-container .ur-job-card');
        $this->assertSame($this->names($rendered), $this->names($template), 'a cloned card posts the same fields, in the same order');
        $this->assertContains('jobs[0][snapshot][root]', $this->names($template));
        foreach (['rendered' => $rendered, 'template' => $template] as $which => $card) {
            $link = $card->querySelector('.ur-snap-only blockquote.inline_help a');
            $this->assertNotNull($link, "$which card: the snapshot help links the full guide");
            $this->assertSame('https://github.com/sasa-fajkovic/unraid-rsync/blob/main/docs/snapshot-mode.md', $link->getAttribute('href'), $which);
            $this->assertSame('_blank', $link->getAttribute('target'), $which);
            $this->assertSame('noopener noreferrer', $link->getAttribute('rel'), $which);
            $this->assertSame('Full guide', $link->textContent, $which);
        }

        $pairTpl = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $page->getElementById('ur-pair-template')->textContent, LIBXML_NOERROR);
        $pairRow = $page->querySelector('#ur-jobs-container .ur-pair-row');
        $this->assertSame(
            ['jobs[0][pairs][0][local]', 'jobs[0][pairs][0][remote]', 'jobs[0][pairs][0][sub]', 'jobs[0][pairs][0][seed]'],
            $this->names($pairTpl)
        );
        $this->assertSame($this->names($pairRow), $this->names($pairTpl));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPairRowsSwitchBetweenRemoteAndSubAndSeed(): void
    {
        $this->renderPageBody(__DIR__ . '/../source/pages/jobs.php');

        $snap   = $this->card($this->snapshotJob(), 0);
        $remote = $snap->querySelector('[name="jobs[0][pairs][0][remote]"]');
        $this->assertTrue($remote->hasAttribute('disabled'));
        $this->assertFalse($remote->hasAttribute('required'));
        $this->assertStringContainsString('display:none', (string) $remote->getAttribute('style'));
        $sub = $snap->querySelector('[name="jobs[0][pairs][0][sub]"]');
        $this->assertSame('appdata', $sub->getAttribute('value'));
        $this->assertTrue($sub->hasAttribute('required'));
        $this->assertFalse($sub->hasAttribute('disabled'));
        $this->assertTrue($snap->querySelector('[name="jobs[0][pairs][0][seed]"]')->hasAttribute('checked'));
        $this->assertFalse($snap->querySelector('[name="jobs[0][pairs][1][seed]"]')->hasAttribute('checked'));

        $mirror = $this->card($this->mirrorJob(), 0);
        $remote = $mirror->querySelector('[name="jobs[0][pairs][0][remote]"]');
        $this->assertSame('/mnt/backup/mirror/', $remote->getAttribute('value'));
        $this->assertTrue($remote->hasAttribute('required'));
        $this->assertFalse($remote->hasAttribute('disabled'));
        $this->assertFalse($remote->hasAttribute('style'));
        foreach (['sub', 'seed'] as $field) {
            $el = $mirror->querySelector("[name=\"jobs[0][pairs][0][$field]\"]");
            $this->assertTrue($el->hasAttribute('disabled'), $field);
            $this->assertFalse($el->hasAttribute('required'), $field);
        }
        // A pair added to a snapshot card is switched to the card's mode.
        $this->assertStringContainsString("syncSnapshot(rowsEl.closest('.ur-job-card'));", (string) file_get_contents(__DIR__ . '/../source/pages/jobs.php'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSnapshotHelpTextIsPresent(): void
    {
        $this->renderPageBody(__DIR__ . '/../source/pages/jobs.php');
        ob_start();
        ur_render_job_card($this->snapshotJob(), 0);
        $html = (string) ob_get_clean();
        foreach ([
            'A snapshot is a complete, dated copy of every pair under &lt;root&gt;/&lt;stamp&gt;/ on the receiver.',
            'hard links to it (rsync --link-dest)',
            'The target marker and its expected content above become mandatory, and the snapshot root must be the marker&#039;s directory or lie inside it.',
            'Pruning starts as a dry run',
            'The transfer&#039;s SSH login must be able to read the root as root',
            '&quot;Use sudo on the receiver&quot; on the connection',
            'Use 1 to 64 letters, digits, &quot;_&quot; or &quot;-&quot;, starting with a letter or digit; &quot;latest&quot; is reserved, and each pair of the job needs its own name',
            'Seed: allow this pair&#039;s first copy without a previous snapshot to link against: a full copy.',
            '<a href="https://github.com/sasa-fajkovic/unraid-rsync/blob/main/docs/snapshot-mode.md" target="_blank" rel="noopener noreferrer">Full guide</a>',
        ] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testJobsListShowsTheLastSnapshotOnlyForSnapshotJobs(): void
    {
        $this->seedConnections();
        $cfg = Config::defaults();
        $cfg['jobs'] = [$this->snapshotJob(), $this->mirrorJob()];
        Config::save($cfg);
        foreach (['j-snap', 'j-mirror'] as $id) {
            Runner::writeSummary($id, ['state' => 'SUCCESS', 'startedAt' => '2026-10-21T03:00:00Z', 'finishedAt' => '2026-10-21T03:10:00Z',
                'snapshot' => '2026-10-21T030005Z', 'committed' => true]);
        }
        $page = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $this->renderPageBody(__DIR__ . '/../source/pages/jobs.php'), LIBXML_NOERROR);

        $line = $page->querySelector('#ur-jobs-container .ur-job-card[data-jobid="j-snap"] .ur-job-head .ur-last-run-cell .ur-snap-status');
        $this->assertNotNull($line);
        $this->assertSame('last snapshot 2026-10-21 03:00:05 (committed)', $line->textContent);
        $this->assertSame('2026-10-21T030005Z', $line->getAttribute('title'));
        $this->assertNull($page->querySelector('.ur-job-card[data-jobid="j-mirror"] .ur-snap-status'), 'a mirror row looks as before');
    }

    public function testStatusPollersRenderTheSnapshotLineOnlyWhenGetStatusCarriesOne(): void
    {
        $base = __DIR__ . '/../source/';
        foreach (['pages/jobs.php', 'pages/overview.php', 'UR.Dashboard.page'] as $file) {
            $src = (string) file_get_contents($base . $file);
            $this->assertStringContainsString('.snapshot.label', $src, $file);
            $this->assertStringContainsString('.snapshot.stamp', $src, $file);
            $this->assertMatchesRegularExpression('/(if \(s\.snapshot\)|j\.snapshot \?)/', $src, "$file: mirror entries have no snapshot key");
            $this->assertStringNotContainsString('innerHTML = s.snapshot', $src, $file);
        }
        $hist = (string) file_get_contents($base . 'pages/history.php');
        $this->assertStringContainsString("if ('snapshot' in r) { stTd.appendChild(snapLine(r)); }", $hist);
        $this->assertStringContainsString("sk.textContent = urI18n('hist.skipped', '%s skipped', r.skipped);", $hist);
        $this->assertStringContainsString("urI18n('hist.committed', 'committed: %s', r.committed ? urI18n('hist.yes', 'yes') : urI18n('hist.no', 'no'))", $hist);
        $this->assertStringContainsString("urI18n('hist.pruned', 'pruned: %s', parseInt(r.pruned, 10) || 0)", $hist);
        $this->assertStringContainsString("if (r.suspect) { bits.push(urI18n('hist.suspect', 'SUSPECT')); }", $hist);
        $this->assertStringContainsString('window.urFmtLocal(Date.UTC(', $hist, 'system-local, never the browser zone');
        $this->assertStringContainsString('d.title = r.snapshot;', $hist, 'the UTC stamp on hover');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testConnectionsUseSudoCheckboxIsSshOnly(): void
    {
        $this->seedConnections();
        $creds = Credentials::load();
        $creds['connections'][0]['useSudo'] = true;
        Credentials::save($creds);
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/connections.php');
        $page = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $html, LIBXML_NOERROR);

        $ssh = $page->querySelector('.ur-conn-card[data-conn-id="c-legacy"]');
        $box = $ssh->querySelector('input[type="checkbox"][name="connections[0][useSudo]"]');
        $this->assertTrue($box->hasAttribute('checked'));
        $this->assertSame('0', $ssh->querySelector('input[type="hidden"][name="connections[0][useSudo]"]')->getAttribute('value'));
        $dd = $box->closest('dd');
        $this->assertStringContainsString('ur-ssh-only', (string) $dd->getAttribute('class'));
        $this->assertFalse($dd->hasAttribute('style'));
        $this->assertStringContainsString('needs passwordless sudo for sh on the receiver', $dd->textContent);
        $this->assertStringContainsString('Only the snapshot helper uses it', $dd->textContent);

        $daemon = $page->querySelector('.ur-conn-card[data-conn-id="c-daemon"]');
        $box = $daemon->querySelector('input[type="checkbox"][name="connections[1][useSudo]"]');
        $this->assertFalse($box->hasAttribute('checked'));
        $this->assertSame('display:none', $box->closest('dd')->getAttribute('style'));
        $this->assertSame('display:none', $box->closest('dd')->previousElementSibling->getAttribute('style'));
    }

    /**
     * Seed one PRE-DAEMON connection record (no 'transport' key at all, exactly
     * as an existing install has it on disk) and one daemon record.
     */
    private function seedConnections(): void
    {
        $creds = Credentials::defaults();
        $creds['connections'][] = [
            'id'          => 'c-legacy',
            'name'        => 'Legacy NAS',
            'host'        => 'nas.local',
            'username'    => 'root',
            'authMethod'  => 'KEYFILE',
            'keyFilePath' => '/root/.ssh/id_ed25519',
        ];
        $creds['connections'][] = [
            'id'        => 'c-daemon',
            'name'      => 'Daemon NAS',
            'host'      => 'nas2.local',
            'username'  => 'moduser',
            'transport' => 'DAEMON',
        ];
        Credentials::save($creds);
    }

    /**
     * Every rendered transport <option> as [value, selectedAttr] pairs, in
     * document order.
     *
     * @return array<int,array{0:string,1:string}>
     */
    private function transportOptions(string $html): array
    {
        preg_match_all(
            '/<option value="(SSH|DAEMON)"( selected)?>(?:SSH \(rsync over SSH\)|rsync daemon \(rsyncd\))<\/option>/',
            $html,
            $m,
            PREG_SET_ORDER
        );
        return array_map(static fn(array $x): array => [$x[1], $x[2] ?? ''], $m);
    }

    /**
     * Capture group 1 of every match of $pattern, in document order.
     *
     * @return array<int,string>
     */
    private function attrList(string $html, string $pattern): array
    {
        preg_match_all($pattern, $html, $m);
        return $m[1];
    }

    /**
     * Every opening tag in $html whose class attribute contains $class.
     *
     * @return array<int,string>
     */
    private function tagsWithClass(string $html, string $class): array
    {
        preg_match_all('/<[a-z]+[^>]*\b' . preg_quote($class, '/') . '\b[^>]*>/', $html, $m);
        return $m[0];
    }

    /** The slice of $html strictly between $start and $end ('' when not found). */
    private function between(string $html, string $start, string $end): string
    {
        $i = strpos($html, $start);
        if ($i === false) {
            return '';
        }
        $i += strlen($start);
        if ($end === '') {
            return substr($html, $i);
        }
        $j = strpos($html, $end, $i);
        return $j === false ? '' : substr($html, $i, $j - $i);
    }

    /** Collapse every run of whitespace to a single space, trimmed. */
    private function collapse(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $html));
    }

    /**
     * Render the shared options partial to a string.
     *
     * @param array<string,mixed> $opts
     */
    private function renderOptions(array $opts, string $prefix, string $idBase): string
    {
        ob_start();
        ur_render_rsync_options($opts, $prefix, $idBase);
        return (string) ob_get_clean();
    }

    /**
     * Render a real .php page BODY to a string in this (separate) process.
     *
     * The page bodies hard-code their install-path require_once lines
     * (/usr/local/emhttp/plugins/unraid.rsync/...), which don't exist under the
     * test harness — and the include/ classes plus the shared partial are already
     * loaded by the bootstrap chain. We strip only those install-path requires
     * (keeping the rest of the body verbatim) and include the remainder, so the
     * test exercises the genuine page render ORDER (the thing the bug is about)
     * without a live webGui or the install directory.
     *
     * The transformed source is written to a temp .php file and include()d rather
     * than eval()'d: include keeps PHP parsing behaviour identical to a real file,
     * gives readable file/line numbers if the body ever errors, and sidesteps any
     * null-on-failure surprises from preg_replace().
     */
    // --- P4: one shared poller + shared helpers, emitted once per document ----

    /**
     * Every tab renders into ONE document, so Overview + Jobs + Status together
     * must define the getStatus poller, the shared helpers and the shared CSS
     * exactly once - the per-tab loops and copies are what this replaced.
     */
    // --- P6: Global Settings, History, Status ---------------------------------

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSettingsPutsStorageFirstWithHelpAndSaysWhereCredentialsLive(): void
    {
        @unlink(Config::path());
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/settings.php');

        $storage = strpos($html, 'Storage (logs &amp; secrets)');
        $hooks   = strpos($html, 'Retention &amp; hooks');
        $rsync   = strpos($html, 'Default rsync options');
        $options = strpos($html, '<div class="ur-rsync-options"');
        $this->assertNotFalse($storage);
        $this->assertTrue($storage < $hooks && $hooks < $rsync && $rsync < $options, 'storage, then retention, then the rsync options');

        foreach (['ur_global_logdir', 'ur_global_secretsdir', 'ur_global_retention', 'ur_global_prehook_timeout', 'ur_global_posthook_timeout'] as $id) {
            $this->assertStringContainsString('aria-controls="' . $id . '_help"', $html, "$id has a ? affordance");
            $this->assertStringContainsString('id="' . $id . '_help"', $html, "$id has its help block");
        }

        $this->assertStringContainsString('placeholder="empty = USB flash (/boot)"', $html);
        $this->assertStringNotContainsString('placeholder="/mnt/user/system/unraid.rsync"', $html);
        $this->assertStringContainsString('<code id="ur-cred-path">' . rtrim(UR_CONFIG_BASE, '/') . '/credentials.json</code> <span id="ur-cred-note">— USB flash (FAT32, world-readable)</span>', $html);
        $this->assertStringContainsString('<span id="ur-cred-warn" class="ur-badge ur-badge-warning">Warning</span>', $html);
        // After Apply moves the file, the line follows the save response.
        $this->assertStringContainsString('if (res.body.credentials) { showCredentials(res.body.credentials); }', $html);
        $this->assertStringContainsString('warn.hidden = !c.onFlash;', $html);
        $this->assertStringContainsString('<div class="ur-notice ur-notice-warn">', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSettingsShowsAConfiguredSecretsDirWithoutTheWarning(): void
    {
        $cfg = Config::defaults();
        $cfg['global']['secretsDir'] = '/mnt/user/ur-p6-secrets';
        Config::save($cfg);
        try {
            $html = $this->renderPageBody(__DIR__ . '/../source/pages/settings.php');
        } finally {
            @unlink(Config::path());
            Credentials::$secretsDirOverride = null;
        }
        $this->assertStringContainsString('<code id="ur-cred-path">/mnt/user/ur-p6-secrets/credentials.json</code> <span id="ur-cred-note">(not created yet)</span>', $html);
        $this->assertStringContainsString('<span id="ur-cred-warn" class="ur-badge ur-badge-warning" hidden>', $html);
    }

    public function testImpliedGroupNoLongerShiftsItsRowsAndThePreviewIsCollapsed(): void
    {
        $css = (string) file_get_contents(__DIR__ . '/../source/pages/_options_form.php');
        $this->assertStringNotContainsString('border-left: 3px solid var(--blue-200', $css);
        $this->assertStringContainsString('box-shadow: inset 3px 0 0 var(--blue-200, #bce8f1);', $css);
        $this->assertStringContainsString('var shown = res.body.display || res.body.tokens;', $css);

        ob_start();
        ur_render_rsync_options(Config::defaultRsyncOptions(), 'jobs[0][rsyncOptions]', 'ur_px');
        $html = (string) ob_get_clean();
        $out = html_entity_decode($this->between($html, '<code class="ur-preview-out" aria-live="polite">', '</code>'));
        $expect = implode(' ', PageHelpers::previewTokens(Rsync::optionTokens(Config::defaultRsyncOptions())));
        $this->assertSame($expect, $out);
        $this->assertStringContainsString('Flags that -a already implies are not repeated here', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHistoryFiltersDeletedJobsAndRefreshesFromTheSharedPollerOnlyWhileVisible(): void
    {
        $cfg = Config::defaults();
        $cfg['jobs'][] = Job::normalize([
            'id'        => 'j-hist-live',
            'name'      => 'Live Job',
            'transport' => 'LOCAL',
            'pairs'     => [['local' => '/mnt/user/x/', 'remote' => '/mnt/disk1/x/']],
        ]);
        Config::save($cfg);
        History::append('j-zz-alert-test', ['startedAt' => '2026-10-01T00:00:00Z', 'state' => 'FAILED', 'exitCode' => 11, 'jobName' => 'Alert Test']);
        History::append('j-old-thing', ['startedAt' => '2026-09-01T00:00:00Z', 'state' => 'SUCCESS']);
        try {
            $html = $this->renderPageBody(__DIR__ . '/../source/pages/history.php');
        } finally {
            @unlink(Config::path());
            @unlink(History::path('j-zz-alert-test'));
            @unlink(History::path('j-old-thing'));
        }

        $this->assertStringContainsString('<option value="j-hist-live">Live Job</option>', $html);
        // A deleted job reads as its rows do: the stored name, else the id without "j-".
        $this->assertStringContainsString('<option value="j-zz-alert-test">Alert Test (deleted)</option>', $html);
        $this->assertStringContainsString('<option value="j-old-thing">old-thing (deleted)</option>', $html);
        // View (a <button>) and Download (an <a>) must out-rank Unraid's global
        // button rules to render as one compact pair; names stay whole.
        $this->assertStringContainsString('.ur-hist-table button.ur-btn,', $html);
        $this->assertMatchesRegularExpression('/\.ur-hist-table a\.ur-btn \{[^}]*margin: 0;[^}]*padding: 2px 8px;/', $html);
        $this->assertStringContainsString('.ur-hist-table button.ur-btn:focus-visible', $html);
        $this->assertMatchesRegularExpression('/\.ur-hist-table td\.ur-hist-name \{[^}]*white-space: nowrap;[^}]*min-width: 9em;/', $html);
        $this->assertDoesNotMatchRegularExpression('/td\.ur-hist-name \{[^}]*word-break/', $html);
        $this->assertStringContainsString('<option value="problems">Problems only</option>', $html);
        $this->assertStringContainsString('<option value="1">Dry run</option>', $html);
        $this->assertStringContainsString("'&state=' + encodeURIComponent(stateSel.value) + '&dryRun=' + encodeURIComponent(typeSel.value)", $html);
        $this->assertStringContainsString('id="ur-hist-pageno"', $html);
        $this->assertStringContainsString('<div class="ur-hist-scroll">', $html);
        $this->assertStringContainsString('@media (max-width: 700px)', $html);

        // UXB-8: the exit-code meanings and the reason / last rsync error tooltip.
        $this->assertStringContainsString('"11":"error in file I\/O"', $html);
        $this->assertStringContainsString("urI18n('hist.exitTitle', 'rsync exit %s: %s', r.exitCode, EXIT_MEANINGS[r.exitCode])", $html);
        $this->assertStringContainsString('b.title = r.reason || r.lastError;', $html);
        // UXB-11 / UXB-16: the modal title and a truncation notice that is not help text.
        $this->assertStringContainsString("' · ' + typeLabel(r) + ' · ' + fmtWhen(r.startedAt)", $html);
        $this->assertStringContainsString('<div id="ur-hist-trunc" class="ur-notice" hidden>', $html);
        $this->assertStringContainsString('truncEl.hidden = !body.truncated;', $html);
        $this->assertStringContainsString('<div id="ur-hist-progress" class="ur-notice" hidden>', $html);
        $this->assertStringContainsString('progEl.hidden = !/\(xfr#\d+, (?:to|ir)-chk=\d+\/\d+\)/.test(body.log);', $html);
        $this->assertSame(3, substr_count($html, 'progEl.hidden = true;'), 'hidden again on open, on a failed fetch and on close');
        $this->assertMatchesRegularExpression('/\.ur-hist-table th, \.ur-hist-table td \{ height: auto; padding: 3px 8px; line-height: 1\.4;/', $html);
        $this->assertStringNotContainsString('blockquote class="inline_help"', $html);
        // UXB-10: View and Download are one compact pair.
        $this->assertStringContainsString("btn.className = 'ur-btn ur-btn-plain ur-btn-sm';", $html);
        $this->assertStringContainsString("dl.className = 'ur-btn ur-btn-plain ur-btn-sm ur-hist-dl';", $html);

        // No poller of its own: the shared one, gated on the tab being on screen.
        $this->assertStringContainsString('window.urStatus.subscribe(function (payload) {', $html);
        $this->assertStringContainsString('function onScreen() { return !document.hidden && tableEl.offsetParent !== null; }', $html);
        $this->assertStringContainsString('function refreshIfStale() { if (stale && onScreen()) { stale = false; load(); } }', $html);
        $this->assertStringContainsString('new IntersectionObserver(', $html);
        // A SKIPPED record or a failure that never registered a run changes no
        // running flag and no summary - only the history file's revision.
        $this->assertStringContainsString("+ ':' + (j.historyRev || '')", $html);
        $this->assertStringNotContainsString('setTimeout(load', $html);
        $this->assertStringNotContainsString('body.running', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testStatusPluginLogHasAJobFilterWrapCopyAndDownload(): void
    {
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/status.php');
        $this->assertStringContainsString('<select id="ur-log-job"><option value="">All jobs</option></select>', $html);
        $this->assertStringContainsString('var LINE_JOB = /^\[[^\]]*\] \[([A-Za-z0-9._-]+)\]/;', $html);
        $this->assertStringContainsString('pre.innerHTML = linesHtml(pending);', $html);
        $this->assertStringContainsString("pre.insertAdjacentHTML('beforeend', linesHtml(pending));", $html);
        $this->assertStringContainsString("el.hidden = want !== '' && el.getAttribute('data-job') !== want;", $html);
        $this->assertStringContainsString('id="ur-log-wrap" checked', $html);
        $this->assertStringContainsString("pre.classList.toggle('ur-nowrap', !ev.target.checked);", $html);
        $this->assertStringContainsString("window.urUtil.copyText(pre.innerText || '', copyBtn, pre);", $html);
        $this->assertStringContainsString('href="/plugins/unraid.rsync/include/handler.php?action=downloadPluginLog"', $html);
        $this->assertStringContainsString('window.urUtil.downloadFile(dlLink.href', $html);

        // UXB-17: honest wording, matching icons, Idle grey and Present green.
        $this->assertStringNotContainsString('updates automatically while a job is running', $html);
        $this->assertStringContainsString('<i class="fa fa-bars title"></i>&nbsp;Status', $html);
        $this->assertStringContainsString('Tag="bars"', (string) file_get_contents(__DIR__ . '/../source/UR.Status.page'));
        $this->assertStringContainsString('.ur-badge-idle     { background: #757575; }', $html);
        $this->assertStringContainsString('.ur-badge-success  { background: #1c7d3f; }', $html);
        $this->assertStringContainsString("body.available ? 'ur-badge-success' : 'ur-badge-failed'", $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTabsShareOnePollerAndOneCopyOfTheHelpers(): void
    {
        $cfg = Config::defaults();
        $cfg['jobs'][] = Job::normalize([
            'id'        => 'j-doc',
            'name'      => 'Doc Job',
            'transport' => 'LOCAL',
            'pairs'     => [['local' => '/mnt/user/x/', 'remote' => '/mnt/disk1/x/']],
        ]);
        Config::save($cfg);
        try {
            $html = '';
            foreach (['overview', 'jobs', 'status', 'history', 'connections', 'credentials', 'settings'] as $tab) {
                $html .= $this->renderPageBody(__DIR__ . '/../source/pages/' . $tab . '.php');
            }
        } finally {
            @unlink(Config::path());
        }

        foreach ([
            '/window\.urStatus\s*=/'          => 'the shared getStatus poller',
            '/window\.urUtil\s*=/'            => 'the shared helpers',
            '/function relativeTime\(/'       => 'relativeTime',
            '/function cssEsc\(/'             => 'cssEsc',
            '/function isoToEpoch\(/'         => 'isoToEpoch',
            '/\.ur-required\s*\{/'            => 'the .ur-required rule',
            '/\.ur-empty-state\s*\{/'         => 'the .ur-empty-state rule',
            '/action=getStatus/'              => 'a getStatus request',
            '/addEventListener\(\'visibilitychange\'/' => 'the visibility listener',
        ] as $re => $what) {
            $this->assertSame(1, preg_match_all($re, $html), "$what must appear exactly once per document");
        }
        foreach (['.ur-result {', '.ur-ok {', '.ur-err {'] as $rule) {
            $this->assertStringContainsString($rule, $html, "missing shared result rule $rule");
        }
        $this->assertStringNotContainsString('setInterval(pollStatus', $html);
        $this->assertStringNotContainsString('setInterval(pollPluginLog', $html);
        $this->assertSame(4, substr_count($html, 'window.urStatus.subscribe('), 'Overview, Jobs, Status and History subscribe');
    }

    /**
     * Every string a script renders goes through urI18n('key', 'English'): the
     * key must be in the ONE emitted map, with that same English, and the map
     * must be defined (once) before any script calls it.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEveryScriptStringIsAnEntryOfTheOneEmittedI18nMap(): void
    {
        $html = '';
        foreach (['overview', 'jobs', 'status', 'history', 'connections', 'credentials', 'settings'] as $tab) {
            $html .= $this->renderPageBody(__DIR__ . '/../source/pages/' . $tab . '.php');
        }
        $map = PageHelpers::i18n();

        $this->assertSame(1, preg_match_all('/window\.UR_I18N = (\{.*?\});\n/', $html, $emitted));
        $this->assertSame($map, json_decode($emitted[1][0], true), 'English here, so the emitted map is i18n() verbatim');
        $define = strpos($html, 'window.urI18n = function');
        $this->assertNotFalse($define);

        $this->assertGreaterThan(100, preg_match_all("/urI18n\('([^']+)', '((?:[^'\\\\]|\\\\.)*)'/", $html, $calls, PREG_OFFSET_CAPTURE));
        foreach ($calls[1] as $i => [$key, $offset]) {
            $this->assertGreaterThan($define, $offset, "urI18n('$key') runs before the map is defined");
            $this->assertArrayHasKey($key, $map, "urI18n('$key') has no map entry");
            $this->assertSame($map[$key], stripslashes($calls[2][$i][0]), "urI18n('$key') falls back to different English");
        }
        $used = array_unique(array_column($calls[1], 0));
        $helpers = (string) file_get_contents(__DIR__ . '/../source/include/PageHelpers.php');
        foreach (array_keys(PageHelpers::I18N) as $key) {
            $this->assertTrue(in_array($key, $used, true) || str_contains($helpers, "'$key'"), "map entry $key is never used");
        }
        foreach (array_keys(PageHelpers::STATES) as $state) {
            $this->assertArrayHasKey('state.' . $state, $map, 'urBadge.labelFor reads state.<STATE>');
            $this->assertArrayHasKey('dryRun.' . $state, $map, 'urUtil.dryRunLine reads dryRun.<STATE>');
        }
        $this->assertStringContainsString("urI18n('state.' + k, STATES[k].label)", $html);
        $this->assertStringContainsString("urI18n('dryRun.' + dry.state, dry.label)", $html);
    }

    /**
     * On a translated webGui the server render and the JS repaint read the same
     * translations: PageHelpers::t() for the PHP labels (the badge vocabulary
     * included) and UR_I18N, built from t(), for the scripts.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testServerLabelsAndTheScriptMapShareOneTranslation(): void
    {
        PageHelpers::$translate = static fn(string $s): string => '«' . $s . '»';
        try {
            $this->assertSame('«Failed»', ur_state_label('FAILED'));
            $this->assertSame('«Never run»', ur_state_label('whatever'));
            $this->assertSame('«in 5s»', PageHelpers::relativeTime(105, 100));
            $this->assertSame('«now»', PageHelpers::relativeTime(100, 100));
            $this->assertSame('«manual (on demand)»', PageHelpers::nextRunLabel(['manualOnly' => true], 100));
            $this->assertSame('«disabled»', PageHelpers::nextRunLabel(['enabled' => false], 100));
            $this->assertSame('«Dry-run failed»', PageHelpers::lastDryRun(['state' => 'FAILED', 'dryRun' => true])['label'] ?? null);
            $this->assertSame('«Key "a" generated. Fingerprint: b»', PageHelpers::t('cred.generated', 'a', 'b'));

            $js = $this->emitted('ur_emit_i18n');
            $this->assertSame(1, preg_match('/window\.UR_I18N = (\{.*?\});\n/', $js, $m));
            $map = json_decode($m[1], true);
            $this->assertIsArray($map);
            foreach (['state.FAILED', 'state.PENDING', 'dryRun.SUCCESS', 'rel.future', 'next.manual', 'cron.at'] as $key) {
                $this->assertSame(PageHelpers::t($key), $map[$key], $key);
            }
            $this->assertSame('«Failed»', $map['state.FAILED']);
        } finally {
            PageHelpers::$translate = null;
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testStatusPollerPausesWhenHiddenAndKeepsOneRequestInFlight(): void
    {
        $js = $this->emitted('ur_emit_status_poller');
        $this->assertStringContainsString('document.hidden', $js);
        $this->assertStringContainsString("addEventListener('visibilitychange'", $js);
        $this->assertStringContainsString('if (inflight) { again = true; return; }', $js);
        // A page loaded in a background tab, and a refresh queued behind an
        // in-flight request that lands after the tab was hidden, both go
        // through poll(): it must bail out before marking a request in flight.
        $this->assertSame(1, preg_match('/function poll\(\) \{(.*?)\n  \}/s', $js, $m));
        $guard = strpos($m[1], 'if (document.hidden) { return; }');
        $this->assertNotFalse($guard, 'poll() must not fetch while the document is hidden');
        $this->assertLessThan(strpos($m[1], 'inflight = true'), $guard);
        $this->assertLessThan(strpos($m[1], 'fetch('), $guard);
        $this->assertStringContainsString('if (again) { again = false; poll(); }', $js);
        $this->assertMatchesRegularExpression('/FAST_MS = 2000, IDLE_MS = 15000/', $js);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testStatusPageTailsThePluginLogIncrementallyAndOnlyWhenVisible(): void
    {
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/status.php');
        $this->assertStringContainsString("'?action=getPluginLog&since=' + since", $html);
        $this->assertStringContainsString('pre.offsetParent !== null', $html);
        $this->assertStringContainsString('window.getSelection', $html);
        $this->assertStringContainsString('insertAdjacentHTML', $html);
        $this->assertStringContainsString('id="ur-log-jump"', $html);
        // The follow decision is a flag driven by the user's scroll, never a
        // height measured on a box that may be hidden (zero height) at poll time.
        $this->assertStringContainsString('var follow = true;', $html);
        $this->assertStringContainsString('if (follow) { toBottom(); }', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testJsNextRunLabelKeepsTheClauseOrder(): void
    {
        $js = $this->emitted('ur_emit_page_assets');
        $this->assertSame(1, preg_match('/function nextRunLabel\(s, now\) \{(.*?)\n  \}/s', $js, $m));
        $body = $m[1];
        $order = [
            strpos($body, 's.manualOnly'),
            strpos($body, 's.enabled === false'),
            strpos($body, '!s.nextRun'),
            strpos($body, 'window.urFmtLocal'),
        ];
        $this->assertNotContains(false, $order);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order, 'JS next-run clauses must be manual-only, disabled, em-dash, time');
        $this->assertStringContainsString("'manual (on demand)'", $body);
        $this->assertStringContainsString("'disabled'", $body);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBadgeVocabularyIsRenderedFromTheOnePhpMap(): void
    {
        $js = $this->emitted('ur_emit_badge_assets');
        $this->assertStringContainsString('"PENDING":{"cls":"pending","label":"Never run"}', $js);
        $this->assertStringNotContainsString("case 'SUCCESS'", $js);
        $this->assertSame('ur-badge-warning', ur_state_badge_class('timeout'));
        $this->assertSame('Never run', ur_state_label('PENDING'));
    }

    public function testDashboardTileUsesTheSharedVocabularyAndPausesWhenHidden(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../source/UR.Dashboard.page');
        $body = substr($src, (int) strpos($src, "\n---\n") + 5);
        $body = (string) preg_replace("#^require_once '/usr/local/emhttp/[^']+';$#m", '', $body);
        $base = (string) tempnam(sys_get_temp_dir(), 'ur_dash_');
        $tmp = $base . '.php';
        file_put_contents($tmp, $body);
        try {
            $mytiles = [];
            include $tmp;
        } finally {
            @unlink($tmp);
            @unlink($base);
        }
        $tile = $mytiles['unraid.rsync']['column1'];
        $this->assertStringNotContainsString('__UR_STATES__', $tile);
        $this->assertStringContainsString('"label":"Never run"', $tile);
        $this->assertStringNotContainsString('Pending', $tile);
        $this->assertStringContainsString('if (document.hidden) { return; }', $tile);
        $this->assertStringContainsString("addEventListener('visibilitychange'", $tile);

        // UXB-13/14/20: readable badge, a summary subtitle, one name, a glyph.
        $this->assertMatchesRegularExpression('/\.ur-d-badge \{[^}]*font-size:11px;/', $tile);
        $this->assertStringNotContainsString('.78rem', $tile);
        $this->assertStringContainsString("(ids.length === 1 ? ' job' : ' jobs') + ' · ' + ok + ' OK'", $tile);
        $this->assertStringContainsString("' · next: ' + next.name + ' ' + short(next.at, now, d.tz)", $tile);
        $this->assertStringContainsString('<span class="ur-d-when">', $tile);
        $this->assertStringContainsString('href="/Settings/UnraidRsync" title="\' + esc(tip) + \'"', $tile);
        $this->assertStringContainsString('<i class="fa fa-refresh f32"></i>', $tile);
        $this->assertStringContainsString('<h3 class="tile-header-main">Unraid Rsync</h3>', $tile);
        $this->assertStringNotContainsString('unraid.rsync.png', $tile);
        // The sortable key users' saved layouts hang off is unchanged.
        $this->assertStringContainsString('<tbody class="sortable" title="Rsync Backups">', $tile);
        // Job names reach title attributes, so quotes are escaped too.
        $this->assertStringContainsString(".replace(/\"/g, '&quot;')", $tile);
    }

    public function testOnlyTheSharedEmittersDefineHelpersOrTheHandlerUrl(): void
    {
        foreach (glob(__DIR__ . '/../source/pages/*.php') as $file) {
            if (basename($file) === '_options_form.php') {
                continue;
            }
            $src = (string) file_get_contents($file);
            $name = basename($file);
            foreach (['function cssEsc', 'function isoToEpoch', 'function fmtLocal', 'function fmtDuration', '.ur-required {', '.ur-empty-state {'] as $dup) {
                $this->assertStringNotContainsString($dup, $src, "$name redefines $dup; use the shared emitter");
            }
            $this->assertStringNotContainsString("'/plugins/unraid.rsync/include/handler.php'", $src, "$name: use PageHelpers::HANDLER_URL");
            $this->assertStringNotContainsString('window.location.reload()', $src, "$name: use window.urUtil.reloadSoon");
            // SEC-17: a label is never re-parsed as HTML.
            $this->assertDoesNotMatchRegularExpression('/innerHTML\s*=[^;]*textContent/', $src, "$name re-parses textContent as HTML");
        }
    }

    public function testCronReadingGivesNoClientSideVerdict(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../source/pages/jobs.php');
        $this->assertStringNotContainsString('Not a valid 5-field cron expression', $src);
        $this->assertStringNotContainsString('ur-cron-bad', $src);
        $this->assertStringNotContainsString('fieldOk(', $src);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPreviewRerunsAnEditMadeWhileARequestWasInFlight(): void
    {
        $js = $this->emitted('ur_emit_option_help_assets');
        $this->assertStringContainsString('if (box._urPreviewPending) { box._urPreviewDirty = true; return; }', $js);
        $this->assertStringContainsString('previewDone(box);', $js);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testErrTextPrefersMessageThenError(): void
    {
        $js = $this->emitted('ur_emit_ajax_helpers');
        $this->assertStringContainsString('(res.body.message || res.body.error)', $js);
    }

    // --- UXB-7: _() returns HTML; never escape it a second time --------------

    public function testTranslatedTextIsHtmlAndItsPlainTextFormIsDecoded(): void
    {
        $this->assertSame('rsync&apos;s', ur_t("rsync's"));
        $this->assertSame("rsync's", ur_t_text("rsync's"));
        // A literal asterisk is never read as Unraid's *italic* markup.
        $this->assertSame('include */ then exclude *', ur_t_text('include */ then exclude *'));
        $this->assertStringNotContainsString('<i>', ur_t('include */ then exclude *'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHelpWithAnApostropheRendersOnceEscapedEverywhere(): void
    {
        $this->assertStringContainsString("rsync's", ur_option_help()['compressLevel']);
        ob_start();
        ur_render_rsync_options(Config::defaultRsyncOptions(), 'global[defaultRsyncOptions]', 'urApos');
        $html = (string) ob_get_clean();

        $this->assertStringNotContainsString('&amp;apos;', $html);
        $this->assertStringNotContainsString('&amp;#', $html);
        $this->assertDoesNotMatchRegularExpression('/="[^"]*&apos;[^"]*"/', $html, 'no &apos; inside an attribute');
        $this->assertStringContainsString('rsync&#039;s default level', $html);
        $this->assertStringNotContainsString('&lt;i&gt;', $html, 'filter help asterisks must not turn into <i>');
    }

    public function testNoPageEscapesTranslatedHtmlASecondTime(): void
    {
        foreach (glob(__DIR__ . '/../source/pages/*.php') as $file) {
            $src = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression(
                '/(?:ur_h|htmlspecialchars)\(\s*(?:sprintf\(\s*)?(?:_|ur_t)\(/',
                $src,
                basename($file) . ' escapes _()/ur_t() output, which is already HTML; use ur_t_text()'
            );
        }
    }

    public function testJobsCardLookupIsScopedToTheJobsContainer(): void
    {
        // All tabs share one document and Overview's rows carry the same
        // data-jobid, so an unscoped lookup finds the Overview row and the Jobs
        // cells never update (seen live on 7.3.2).
        $js = (string) file_get_contents(__DIR__ . '/../source/pages/jobs.php');
        $this->assertSame(1, preg_match('/function renderTimes\(jobId, s, now\) \{(.*?)\n  \}\n/s', $js, $m));
        $this->assertStringContainsString("var card = document.querySelector('#ur-jobs-container .ur-job-card[data-jobid=\"' + U.cssEsc(jobId) + '\"]');", $m[1]);
        $this->assertStringContainsString("card.querySelector('.ur-last-run-cell')", $m[1]);
        $this->assertStringContainsString("card.querySelector('.ur-next-run-cell')", $m[1]);
        $this->assertStringNotContainsString('ur-job-list', $js);
        $this->assertStringNotContainsString("querySelector('tr[data-jobid=", $js);
    }

    /** A mouse click leaves focus on the "?", so plain :focus kept a closed help icon showing. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHelpIconRevealsOnFocusVisibleNotOnMouseFocus(): void
    {
        $css = $this->emitted('ur_emit_option_help_assets');
        $this->assertSame(1, preg_match('/([^{}]*)\{\s*opacity:\s*1;\s*\}/', $css, $m), 'the reveal rule');
        $this->assertStringContainsString('.ur-help:focus-visible', $m[1]);
        $this->assertDoesNotMatchRegularExpression('/\.ur-help:focus(?!-visible)/', $css);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testJobsListBadgeAndLastRunFollowTheLastRealRunWithTheDryRunBelow(): void
    {
        $this->seedConnections();
        $cfg = Config::defaults();
        $cfg['jobs'] = [$this->mirrorJob()];
        Config::save($cfg);
        Runner::writeSummary('j-mirror', ['state' => 'FAILED', 'startedAt' => '2026-10-20T03:00:00Z', 'finishedAt' => '2026-10-20T03:05:00Z', 'exitCode' => 12]);
        Runner::writeSummary('j-mirror', ['state' => 'SUCCESS', 'startedAt' => '2026-10-21T09:00:00Z', 'finishedAt' => '2026-10-21T09:01:00Z',
            'exitCode' => 0, 'dryRun' => true]);
        $page = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $this->renderPageBody(__DIR__ . '/../source/pages/jobs.php'), LIBXML_NOERROR);

        $row = $page->querySelector('#ur-jobs-container .ur-job-card[data-jobid="j-mirror"] .ur-job-head');
        $this->assertNotNull($row);
        $this->assertSame('Failed', trim((string) $row->querySelector('.ur-state-badge')?->textContent), 'a dry run never sets the badge');
        $cell = $row->querySelector('.ur-last-run-cell');
        $this->assertStringStartsWith('2026-10-20 03:05 (', (string) $cell?->textContent, 'Last run is the real run');
        $this->assertStringStartsWith('Dry-run OK · 2026-10-21 09:01 (', (string) $cell?->querySelector('.ur-dry-run')?->textContent);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEveryRendererTakesTheBadgeAndTimeFromTheLastRealRun(): void
    {
        // PageHelpers::dryRunLine is label . ' · ' . lastRunLabel; the JS mirror
        // must compose the same two parts in the same order.
        $js = $this->emitted('ur_emit_page_assets');
        $this->assertSame(1, preg_match('/function dryRunLine\(dry, now\) \{(.*?)\n  \}/s', $js, $m));
        $this->assertStringContainsString("dry ? urI18n('dryRun.' + dry.state, dry.label) + ' \\u00b7 ' + lastRunLabel(dry, now) : ''", $m[1]);
        $this->assertStringContainsString('dryRunLine: dryRunLine', $js);
        $dry = ['label' => 'Dry-run OK', 'finishedAt' => '2026-01-01T00:00:00Z'];
        $this->assertSame('Dry-run OK · ' . PageHelpers::lastRunLabel($dry, 1767225660), PageHelpers::dryRunLine($dry, 1767225660));

        $base = __DIR__ . '/../source/';
        foreach (['pages/jobs.php', 'pages/overview.php'] as $file) {
            $src = (string) file_get_contents($base . $file);
            $this->assertStringContainsString('U.lastRunLabel(s.lastReal, now)', $src, $file);
            $this->assertStringContainsString('U.dryRunLine(s.lastDryRun, now)', $src, $file);
            $this->assertStringNotContainsString('lastRunLabel(s.lastRun,', $src, "$file: the time is the real run's");
            $this->assertStringNotContainsString("' · dry-run'", $src, $file);
        }
        $dash = (string) file_get_contents($base . 'UR.Dashboard.page');
        $this->assertStringContainsString('j.lastDryRun ? ', $dash);
        $this->assertStringContainsString('esc(j.lastDryRun.label)', $dash);
        $this->assertStringContainsString("String(j.state || '')", $dash, 'the badge is getStatus state, derived from lastReal');
        // P6's muted last-run time and tooltip are the real run's too.
        $this->assertStringContainsString('var fin = real ? Date.parse(real.finishedAt) / 1000 : 0;', $dash);
        $this->assertStringNotContainsString('j.lastRun.', $dash);
    }

    // --- P5: Jobs, Overview, Connections, Credentials UX ----------------------

    /** The Jobs tab with the mirror job saved, parsed. */
    private function jobsPage(): Dom\HTMLDocument
    {
        $this->seedConnections();
        $cfg = Config::defaults();
        $cfg['jobs'] = [$this->mirrorJob()];
        Config::save($cfg);
        return Dom\HTMLDocument::createFromString('<!doctype html><body>' . $this->renderPageBody(__DIR__ . '/../source/pages/jobs.php'), LIBXML_NOERROR);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEachJobIsOneCardWhoseHeaderRowIsItsStatusRow(): void
    {
        $page = $this->jobsPage();
        $this->assertNull($page->querySelector('table.ur-job-list'), 'one list: no status table above the cards');
        $this->assertNull($page->querySelector('tr[data-jobid]'));
        $this->assertSame(1, $page->querySelectorAll('.ur-job-card[data-jobid="j-mirror"]')->length);
        $card = $page->getElementById('ur-jobcard-j-mirror');
        $this->assertNotNull($card, 'the Overview link target');
        $row = $page->querySelector('#ur-jobcard-j-mirror > .ur-job-row');
        $this->assertNotNull($row, 'the card opens with its status row');

        $head = $page->querySelector('#ur-jobcard-j-mirror > .ur-job-row > .ur-job-head');
        $this->assertSame('button', $head?->getAttribute('role'));
        $classes = [];
        // childNodes, not children: on PHP 8.4 (CI, the box) iterating the
        // HTMLCollection yielded nothing while 8.5 iterates it fine.
        foreach ($head?->childNodes ?? [] as $el) {
            if ($el instanceof Dom\Element) {
                $classes[] = explode(' ', (string) $el->getAttribute('class'))[0];
            }
        }
        $this->assertSame(['ur-job-caret', 'ur-job-title', 'ur-badge', 'ur-job-sub', 'ur-last-run-cell', 'ur-next-run-cell'], $classes);
        $this->assertSame('Mirror', $head?->querySelector('.ur-job-title')?->textContent);
        $badge = $head?->querySelector('span.ur-badge.ur-state-badge[data-jobid="j-mirror"]');
        $this->assertSame(ur_state_label('PENDING'), trim((string) $badge?->textContent));
        $this->assertContains(ur_state_badge_class('PENDING'), explode(' ', (string) $badge?->getAttribute('class')));
        $this->assertSame('Enabled · SSH (rsync over SSH) · Daily at 03:00', $head?->querySelector('.ur-job-sub')?->textContent);
        $this->assertSame('Last run', $head?->querySelector('.ur-last-run-cell')?->getAttribute('data-label'));
        $this->assertSame('—', $head?->querySelector('.ur-last-run-cell')?->textContent);
        $this->assertSame('Next run', $head?->querySelector('.ur-next-run-cell')?->getAttribute('data-label'));
        $this->assertSame(PageHelpers::nextRunLabel($this->mirrorJob(), time()), $head?->querySelector('.ur-next-run-cell')?->textContent);
        // The shared accordion toggles on any click inside .ur-job-head, and a
        // control nested in role="button" is invalid: the actions are its sibling.
        $this->assertNull($head?->querySelector('button, a, input, select, textarea'));
        $accordion = (string) file_get_contents(__DIR__ . '/../source/pages/_options_form.php');
        $this->assertStringContainsString("var head = ev.target && ev.target.closest ? ev.target.closest('.ur-job-head') : null;", $accordion);

        // Same classes as before, so the same handlers and the status poll
        // drive them; distinct accessible names per job.
        $actions = $page->querySelector('#ur-jobcard-j-mirror > .ur-job-row > .ur-job-row-actions');
        $this->assertNotNull($actions);
        $labels = ['button.ur-job-viewlog' => 'Logs for Mirror', 'button.ur-job-run' => 'Run Mirror', 'button.ur-job-dry' => 'Dry-run Mirror', 'button.ur-job-abort' => 'Abort Mirror'];
        foreach ($labels as $sel => $label) {
            $this->assertSame(1, $page->querySelectorAll($sel . '[data-jobid="j-mirror"]')->length, "$sel: one per job");
            $btn = $actions->querySelector($sel . '[data-jobid="j-mirror"]');
            $this->assertSame($label, $btn?->getAttribute('aria-label'), $sel);
            $this->assertSame('button', $btn?->getAttribute('type'), $sel);
            $this->assertSame('Mirror', $btn?->getAttribute('data-jobname'), $sel);
        }
        $this->assertFalse($actions->querySelector('.ur-job-run')?->hasAttribute('disabled'));
        $this->assertTrue($actions->querySelector('.ur-job-abort')?->hasAttribute('disabled'), 'Abort is disabled while idle');
        $this->assertSame(1, $page->querySelectorAll('.ur-dirty-note[data-jobid="j-mirror"]')->length);
        $this->assertTrue($actions->querySelector('.ur-dirty-note[data-jobid="j-mirror"]')?->hasAttribute('hidden'));

        // A Run result shows on a collapsed card; the body keeps only Remove.
        $this->assertNotNull($page->querySelector('#ur-jobcard-j-mirror > .ur-job-run-result[data-jobid="j-mirror"]'));
        $this->assertSame(1, $page->querySelectorAll('.ur-job-run-result')->length);
        $body = $page->querySelector('#ur-jobcard-j-mirror > .ur-job-body');
        $this->assertTrue($body?->hasAttribute('hidden'));
        $buttons = [];
        foreach ($body?->querySelectorAll('.ur-job-card-actions button') ?? [] as $b) {
            $buttons[] = trim((string) $b->textContent);
        }
        $this->assertSame(['Remove job'], $buttons);

        $src = (string) file_get_contents(__DIR__ . '/../source/pages/jobs.php');
        $this->assertSame(1, preg_match('/@media \(max-width: 700px\) \{\s*\.ur-job-row \{ flex-wrap: wrap; \}(.*?)\n\}/s', $src, $m), 'the row wraps on a narrow screen');
        $this->assertStringContainsString('.ur-job-head .ur-job-sub { margin-left: 0; flex-basis: 100%;', $m[1], 'name and badge first, then the rest');
        $this->assertStringContainsString('.ur-job-run-result:empty { display: none; }', $src);
        $this->assertStringContainsString("document.querySelectorAll('.ur-job-run' + sel + ', .ur-job-dry' + sel)", $src, 'every Run/Dry-run of a job, not the first');
        $this->assertStringContainsString('syncRunButtons(jobId, !!s.running);', $src);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnUnsavedCardHasAPlainHeadAndOnlyRemoveInItsBody(): void
    {
        $page = $this->jobsPage();
        $tpl = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $page->getElementById('ur-job-template')?->textContent, LIBXML_NOERROR);
        $card = $tpl->querySelector('.ur-job-card');
        $this->assertNotNull($card);
        $this->assertFalse($card->hasAttribute('data-jobid'));
        $head = $tpl->querySelector('.ur-job-card > .ur-job-row > .ur-job-head');
        $this->assertSame('(unnamed job)', $head?->querySelector('.ur-job-title')?->textContent);
        $this->assertSame('Enabled · SSH (rsync over SSH) · Daily at 03:00', $head?->querySelector('.ur-job-sub')?->textContent);
        foreach (['.ur-state-badge', '.ur-last-run-cell', '.ur-next-run-cell', '.ur-job-row-actions', '.ur-job-viewlog', '.ur-job-run', '.ur-job-dry', '.ur-job-abort', '.ur-dirty-note', '.ur-job-run-result'] as $sel) {
            $this->assertNull($card->querySelector($sel), "a new card has no $sel");
        }
        $actions = $card->querySelector('.ur-job-body .ur-job-card-actions');
        $this->assertSame(1, $actions?->querySelectorAll('button')->length);
        $this->assertNotNull($actions?->querySelector('button.ur-job-del'));
        $this->assertSame('Save the job before running it.', trim((string) $card->querySelector('.ur-job-card-actions + blockquote.inline_help')?->textContent));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNoJobsShowsTheEmptyStateInTheListUntilACardIsAdded(): void
    {
        @unlink(Config::path());
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/jobs.php');
        $page = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $html, LIBXML_NOERROR);
        $this->assertNull($page->querySelector('#ur-jobs-container .ur-job-card'));
        $empty = $page->querySelector('#ur-jobs-container > .ur-empty-state.ur-jobs-empty');
        $this->assertSame('No jobs configured yet.', trim((string) $empty?->textContent));
        $this->assertFalse($empty?->hasAttribute('hidden'));
        // No :has(): older browsers on Unraid admin boxes lack it.
        $this->assertStringNotContainsString(':has(', $html);
        // Add job and Remove job both re-sync it after changing the list.
        $this->assertSame(1, preg_match('/function syncEmptyState\(\) \{(.*?)\n  \}\n/s', $html, $m));
        $this->assertStringContainsString("if (empty) { empty.hidden = !!container.querySelector('.ur-job-card'); }", $m[1]);
        $this->assertSame(1, preg_match('/function addJob\(\) \{(.*?)\n  \}\n/s', $html, $m));
        $this->assertStringContainsString("document.getElementById('ur-jobs-container').appendChild(card);\n    syncEmptyState();", $m[1]);
        $this->assertStringContainsString("pendingDelCard.parentNode.removeChild(pendingDelCard);\n        syncEmptyState();", $html);
    }

    /** Removing the last saved card client-side must leave an empty state to reveal. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSavedJobsStillRenderTheEmptyStateForTheRemovePath(): void
    {
        $page = $this->jobsPage();
        $this->assertNotNull($page->querySelector('#ur-jobs-container > .ur-job-card[data-jobid="j-mirror"]'));
        $empty = $page->querySelector('#ur-jobs-container > .ur-empty-state.ur-jobs-empty');
        $this->assertSame('No jobs configured yet.', trim((string) $empty?->textContent));
        $this->assertTrue($empty?->hasAttribute('hidden'), 'hidden server-side while jobs exist');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnEditedCardBlocksRunUntilApplyAndActionButtonsDoNotEnableApply(): void
    {
        $page = $this->jobsPage();
        $card = $page->getElementById('ur-jobcard-j-mirror');
        $this->assertSame('j-mirror', $card?->getAttribute('data-jobid'));
        $note = $card?->querySelector('.ur-job-row .ur-dirty-note');
        $this->assertSame('Apply changes first', trim((string) $note?->textContent));
        $this->assertTrue($note?->hasAttribute('hidden'));

        $js = (string) file_get_contents(__DIR__ . '/../source/pages/jobs.php');
        $this->assertStringContainsString("if (t && t.name && t.closest) { markDirty(t.closest('.ur-job-card')); }", $js);
        $this->assertStringContainsString("closest('button[data-ur-edit]')", $js);

        $enable = (string) file_get_contents(__DIR__ . '/../source/pages/_options_form.php');
        $this->assertStringContainsString("if (btn && (btn.type !== 'button' || btn.hasAttribute('data-ur-edit'))) { enableSubmit(pluginForm(btn)); }", $enable);
        // Edit controls are marked; actions are not.
        foreach (['.ur-pair-add', '.ur-pair-del', '#ur-add-job', '.ur-row-add', '.ur-row-up', '.ur-row-down', '.ur-row-del'] as $sel) {
            $el = $page->querySelector($sel);
            $this->assertNotNull($el, $sel);
            $this->assertTrue($el->hasAttribute('data-ur-edit'), $sel);
        }
        foreach (['.ur-job-run', '.ur-job-dry', '.ur-job-abort', '.ur-job-viewlog'] as $sel) {
            $this->assertFalse($page->querySelector($sel)->hasAttribute('data-ur-edit'), $sel);
        }
        $this->assertStringContainsString("b.setAttribute('data-ur-edit', '');", $enable, 'JS-built filter rows too');
    }

    /**
     * Run edited-while-pending: a failed launch response must not re-enable a
     * card edited meanwhile, a later edit must still disable it, and the launch
     * itself refuses a dirty card (it would run the SAVED job).
     */
    public function testRunEnableStateHasOneSyncAndALaunchRefusesADirtyCard(): void
    {
        $js = (string) file_get_contents(__DIR__ . '/../source/pages/jobs.php');
        $this->assertSame(1, preg_match('/function postJobAction\(action, jobId, btn\) \{(.*?)\n  \}\n/s', $js, $m));
        $post = $m[1];
        $guard = strpos($post, 'if (isLaunch && isDirty(jobId)) {');
        $this->assertNotFalse($guard, 'the launch is guarded client-side');
        $this->assertLessThan(strpos($post, 'window.urAjax.postForm('), $guard, 'before anything is posted');
        $this->assertStringContainsString("urToast(urI18n('jobs.applyFirst', 'Apply changes first.'), false);", $post);
        $this->assertStringContainsString('if (isLaunch) { syncRunButtons(jobId, jobRunning(jobId)); }', $post, 'a failed launch re-syncs');
        $this->assertStringNotContainsString('if (!okLaunch) { btn.disabled = false; }', $post);

        $this->assertSame(1, preg_match('/function markDirty\(card\) \{(.*?)\n  \}\n/s', $js, $m));
        $this->assertStringNotContainsString("contains('ur-dirty')) { return; }", $m[1], 'every edit re-syncs, not only the first');
        $this->assertStringContainsString('syncRunButtons(jobId, jobRunning(jobId));', $m[1]);

        $this->assertSame(1, preg_match('/function syncRunButtons\(jobId, running\) \{(.*?)\n  \}\n/s', $js, $m));
        $this->assertStringContainsString('b.disabled = running || dirty;', $m[1]);
        $this->assertSame(1, substr_count($js, 'b.disabled = running || dirty;'), 'one place enables Run/Dry-run');
    }

    /** No supported tab control around the target: keep the native #anchor jump. */
    public function testRevealLeavesTheAnchorAloneWithoutATabControl(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../source/pages/_options_form.php');
        $this->assertSame(1, preg_match('/function showTabOf\(el\) \{(.*?)\n  \}\n/s', $src, $m));
        $this->assertStringContainsString("ctl.click(); } return true; }", $m[1]);
        $this->assertStringEndsWith('return false;', rtrim($m[1]), 'no control found');
        $this->assertSame(1, preg_match('/function reveal\(id\) \{(.*?)\n  \}\n/s', $src, $m));
        $this->assertStringContainsString('if (!showTabOf(el)) { return false; }', $m[1]);
        $this->assertStringContainsString(
            "if (a && reveal((a.getAttribute('href') || '').replace(/^#/, ''))) { ev.preventDefault(); }",
            $src,
            'preventDefault only when reveal() handled it'
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRemoveIsAnOutlinedDangerButtonAtTheRightEdge(): void
    {
        $page = $this->jobsPage();
        $actions = $page->getElementById('ur-jobcard-j-mirror')?->querySelector('.ur-job-card-actions');
        $last = $actions?->lastElementChild;
        $this->assertSame('Remove job', trim((string) $last?->textContent));
        $this->assertStringContainsString('ur-btn-danger', (string) $last?->getAttribute('class'));
        $css = (string) file_get_contents(__DIR__ . '/../source/pages/_options_form.php');
        $this->assertSame(1, preg_match('/\.ur-btn-danger, \.ur-btn-danger:hover \{([^}]*)\}/', $css, $m));
        $this->assertStringContainsString('margin-left: auto', $m[1]);
        $this->assertStringContainsString('border: 1px solid var(--red-800, #b71c1c)', $m[1]);
        $this->assertStringContainsString('ur-btn-danger', (string) file_get_contents(__DIR__ . '/../source/pages/connections.php'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testJobCardControlsHaveAccessibleNames(): void
    {
        $card = $this->jobsPage()->getElementById('ur-jobcard-j-mirror');
        $this->assertNotNull($card);
        foreach (['ur_job_0_enabled', 'ur_job_0_useglobal', 'ur_job_0_snapon', 'ur_job_0_snapprune'] as $id) {
            $this->assertSame('checkbox', $card->querySelector('#' . $id)?->getAttribute('type'), $id);
            $this->assertNotNull($card->querySelector('label[for="' . $id . '"]'), "$id has a <label for>");
        }
        $this->assertNotNull($card->querySelector('select#ur_job_0_frequency'));
        $this->assertSame('Schedule', $card->querySelector('label[for="ur_job_0_frequency"]')?->textContent);
        foreach (['hour' => 'Hour', 'minute' => 'Minute', 'weekday' => 'Day of week', 'month-day' => 'Day of month'] as $field => $label) {
            $this->assertSame($label, $card->querySelector('.ur-schedule select.ur-' . $field)?->getAttribute('aria-label'), $field);
        }
        $this->assertNotNull($card->querySelector('.ur-schedule label > .ur-cron-input'));
        $this->assertSame('ur_job_0_body', $card->querySelector('.ur-job-head')?->getAttribute('aria-controls'));
        $this->assertNotNull($card->querySelector('#ur_job_0_body.ur-job-body'));
        $this->assertSame('Remove pair', $card->querySelector('.ur-pair-del')?->getAttribute('aria-label'));
        $this->assertSame('Source (this Unraid server)', $card->querySelector('.ur-pair-local-label')?->textContent);
        $this->assertSame('Destination (remote host)', $card->querySelector('.ur-pair-remote-label')?->textContent);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testScheduleSelectsOfferTheFullRangesAndOnlyPostTheStoredFields(): void
    {
        $box = $this->jobsPage()->querySelector('#ur-jobcard-j-mirror .ur-schedule');
        $this->assertNotNull($box);
        $this->assertNull($box->querySelector('input[type="time"], input[type="number"]'));
        $this->assertEqualsCanonicalizing(['jobs[0][manualOnly]', 'jobs[0][schedule]'], $this->names($box));
        $choices = static function (string $field) use ($box): array {
            $options = [];
            foreach ($box->querySelectorAll("select.ur-$field option") as $option) {
                $options[] = [$option->getAttribute('value'), trim($option->textContent)];
            }
            return $options;
        };
        $this->assertSame([
            ['manual', 'Manual only'], ['hourly', 'Hourly'], ['daily', 'Daily'],
            ['weekly', 'Weekly'], ['monthly', 'Monthly'], ['custom', 'Custom cron'],
        ], $choices('frequency'));
        $this->assertSame(['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'], array_column($choices('weekday'), 1, 0));
        $clock = static fn(int $n): array => [(string) $n, sprintf('%02d', $n)];
        $this->assertSame(array_map($clock, range(0, 23)), $choices('hour'));
        $this->assertSame(array_map($clock, range(0, 59)), $choices('minute'));
        $this->assertSame(array_map(static fn(int $n): array => [(string) $n, (string) $n], range(1, 31)), $choices('month-day'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testScheduleSelectsShowOnlyTheSavedFrequencyFieldsAndPreselectTheirValues(): void
    {
        $this->renderPageBody(__DIR__ . '/../source/pages/jobs.php');
        $cases = [
            ['manual', '15 10 * * 2', []],
            ['hourly', '59 * * * *', ['minute' => '59']],
            ['daily', '05 00 * * *', ['hour' => '0', 'minute' => '5']],
            ['weekly', '0 23 * * 0', ['hour' => '23', 'minute' => '0', 'weekday' => '0']],
            ['monthly', '40 6 31 * *', ['hour' => '6', 'minute' => '40', 'month-day' => '31']],
            ['custom', '*/10 1-3 * * MON-FRI', []],
        ];
        foreach ($cases as [$mode, $schedule, $active]) {
            $job = ['schedule' => $schedule, 'manualOnly' => $mode === 'manual'] + $this->mirrorJob();
            $box = $this->card($job, 0)->querySelector('.ur-schedule');
            $this->assertNotNull($box);
            $this->assertSame($mode, $box->querySelector('select.ur-frequency option[selected]')?->getAttribute('value'));
            $this->assertSame(1, $box->querySelectorAll('.ur-schedule-preview')->length, $mode);
            $this->assertSame('polite', $box->querySelector('.ur-schedule-preview')?->getAttribute('aria-live'), $mode);
            $this->assertStringNotContainsString('Times are shown in the server timezone', $box->textContent, $mode);
            $this->assertSame($mode !== 'custom', $box->querySelector('[data-show][hidden] .ur-cron-input') !== null, $mode);
            foreach (['hour', 'minute', 'weekday', 'month-day'] as $field) {
                $select = $box->querySelector('select.ur-' . $field);
                $this->assertNotNull($select, "$mode $field");
                $hidden = !isset($active[$field]);
                $this->assertSame($hidden, $select->hasAttribute('disabled'), "$mode $field");
                $this->assertSame($hidden, $select->closest('[data-show][hidden]') !== null, "$mode $field");
                if (!$hidden) {
                    $this->assertSame($active[$field], $select->querySelector('option[selected]')?->getAttribute('value'), "$mode $field");
                }
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLongHelpIsCollapsedShortHintsAreVisibleAndTermsAgree(): void
    {
        $card = $this->jobsPage()->getElementById('ur-jobcard-j-mirror');
        $summaries = [];
        foreach ($card?->querySelectorAll('details.ur-details > summary') ?? [] as $sum) {
            $summaries[] = trim((string) $sum->textContent);
        }
        $this->assertSame(['How pairs work', 'About hooks'], $summaries);

        // Only the job's transport's pair paragraph is shown (SSH here).
        $this->assertFalse($card?->querySelector('.ur-for-transport[data-transport="SSH"]')?->hasAttribute('style'));
        $this->assertSame('display:none', $card?->querySelector('.ur-for-transport[data-transport="DAEMON"]')?->getAttribute('style'));

        // The root warning stays outside the collapsed block.
        $warn = $card?->querySelector('.ur-hook-help > .ur-hook-warn');
        $this->assertStringContainsString('full root privileges', (string) $warn?->textContent);
        $this->assertNull($card?->querySelector('details .ur-hook-warn'));

        $hints = '';
        foreach ($card?->querySelectorAll('.ur-hint') ?? [] as $h) {
            $hints .= $h->textContent . "\n";
        }
        foreach (['never scheduled', 'uses the rsync options you set on the Global Settings tab', 'unmounted drive', 'Quiet and Summary'] as $needle) {
            $this->assertStringContainsString($needle, $hints);
        }
        $this->assertSame('Off — e.g. /mnt/disks/backup/.unraid-rsync-target', $card?->querySelector('#ur_job_0_marker')?->getAttribute('placeholder'));
        $this->assertStringContainsString('Use global defaults', (string) $card?->querySelector('label[for="ur_job_0_useglobal"]')?->textContent);
        $this->assertStringContainsString('Path pairs', (string) $card?->textContent);
        $this->assertStringNotContainsString('Use global config', (string) $card?->textContent);

        $css = (string) file_get_contents(__DIR__ . '/../source/pages/_options_form.php');
        $this->assertMatchesRegularExpression('/input::placeholder[^{]*\{ color: var\(--color-text-secondary, #8a8a8a\); opacity: 1; font-style: italic; \}/', $css);
        $this->assertMatchesRegularExpression('/\.ur-help \{[^}]*opacity: \.5;/', $css, 'the "?" is visible before hover');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testUseGlobalDefaultsShowsWhatWillRunForEachTransport(): void
    {
        $this->renderPageBody(__DIR__ . '/../source/pages/jobs.php');
        $GLOBALS['urConnections'] = [];
        $GLOBALS['globalOpts'] = array_merge(Config::defaultRsyncOptions(), ['delete' => true, 'maxDelete' => '25']);
        $job = $this->mirrorJob();
        $job['useGlobalDefaults'] = true;
        $on = $this->card($job, 0);
        $box = $on->querySelector('#ur_job_0_globalpreview');
        $this->assertFalse($box?->hasAttribute('hidden'));
        $code = $box?->querySelector('code.ur-global-line');
        $this->assertSame(PageHelpers::optionsLine($GLOBALS['globalOpts'], 'SSH'), $code?->textContent);
        $this->assertStringContainsString('--delete', (string) $code?->textContent);
        $this->assertSame(PageHelpers::optionsLine($GLOBALS['globalOpts'], 'DAEMON'), $code?->getAttribute('data-line-daemon'));
        $this->assertSame('#ur-settings-form', $box?->querySelector('a.ur-goto')?->getAttribute('href'));
        $this->assertContains('localURL', explode(' ', (string) $box?->querySelector('a.ur-goto')?->getAttribute('class')));
        $this->assertSame('ur_job_0_globalpreview', $on->querySelector('#ur_job_0_useglobal')?->getAttribute('data-global-preview'));

        $job['useGlobalDefaults'] = false;
        $this->assertTrue($this->card($job, 0)->querySelector('#ur_job_0_globalpreview')?->hasAttribute('hidden'));
    }

    public function testOptionsAreGroupedIntoFieldsetsWithoutReorderingTheArgv(): void
    {
        $opts = array_merge(Config::defaultRsyncOptions(), [
            'archive' => true, 'delete' => true,
            'filters' => [['type' => 'include', 'pattern' => '*/'], ['type' => 'exclude', 'pattern' => '*']],
        ]);
        $doc = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $this->renderOptions($opts, 'jobs[0][rsyncOptions]', 'g'), LIBXML_NOERROR);
        $legends = [];
        foreach ($doc->querySelectorAll('.ur-rsync-options > fieldset.ur-opt-group > legend') as $l) {
            $legends[] = $l->textContent;
        }
        $this->assertSame(['Preserve', 'Transfer', 'Deletion', 'Limits', 'Advanced'], $legends);

        // Every whitelist key rendered exactly once (filters as their two arrays).
        foreach (array_keys(Config::defaultRsyncOptions()) as $key) {
            $n = $key === 'filters'
                ? count($doc->querySelectorAll('[name="jobs[0][rsyncOptions][filters][pattern][]"]'))
                : count($doc->querySelectorAll('[name="jobs[0][rsyncOptions][' . $key . ']"]:not([type="hidden"])'));
            $this->assertSame($key === 'filters' ? 2 : 1, $n, $key);
        }
        $this->assertNotNull($doc->querySelector('fieldset.ur-opt-group:nth-of-type(1) #g_archive'));
        $this->assertNotNull($doc->querySelector('fieldset.ur-opt-group:nth-of-type(2) .ur-filter-rows'));
        $this->assertNotNull($doc->querySelector('fieldset.ur-opt-group:nth-of-type(3) #g_delete'));
        $this->assertNotNull($doc->querySelector('fieldset.ur-opt-group:nth-of-type(5) #g_statsMode'));
        // The filter rows keep their stored order, and the preview is the argv's.
        $pats = [];
        foreach ($doc->querySelectorAll('[name="jobs[0][rsyncOptions][filters][pattern][]"]') as $in) {
            $pats[] = $in->getAttribute('value');
        }
        $this->assertSame(['*/', '*'], $pats);
        $this->assertSame(PageHelpers::optionsLine($opts, null), $doc->querySelector('.ur-preview-out')?->textContent);
    }

    public function testOptionRowsShowTheRsyncWhitelistFlagsInAFixedOrder(): void
    {
        $doc = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $this->renderOptions(Config::defaultRsyncOptions(), 'p', 'o'), LIBXML_NOERROR);
        $rows = [];
        foreach ($doc->querySelectorAll('dt.ur-dt > label[for^="o_"]') as $label) {
            $rows[substr((string) $label->getAttribute('for'), 2)] = $label->querySelector('code')?->textContent;
        }
        unset($rows['statsMode']);
        $this->assertSame([
            'archive', 'recursive', 'symlinks', 'perms', 'times', 'owner', 'group', 'devices',
            'xattrs', 'acls', 'hardlinks', 'sparse', 'numericIds', 'omitDirTimes', 'omitLinkTimes',
            'compress', 'compressLevel', 'humanReadable', 'partial', 'inplace', 'checksum', 'update', 'wholeFile', 'sizeOnly', 'ignoreExisting', 'mkpath',
            'delete', 'deleteExcluded', 'maxDelete', 'backupDir',
            'bwlimit', 'timeout', 'contimeout', 'maxSize', 'minSize', 'modifyWindow',
            'chmod', 'tempDir', 'remoteRsyncPath', 'protocol',
        ], array_keys($rows));
        foreach ($rows as $key => $flag) {
            $this->assertSame(Rsync::BOOL_FLAGS[$key] ?? Rsync::SCALAR_FLAGS[$key] . '=', $flag, $key);
        }
        $whitelist = array_keys(Rsync::BOOL_FLAGS + Rsync::SCALAR_FLAGS);
        sort($whitelist);
        $labelled = array_keys(ur_option_labels());
        sort($labelled);
        $this->assertSame($whitelist, $labelled, 'one label per whitelist flag, no more');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPagesReadLimitsFromTheClassConstants(): void
    {
        @unlink(Config::path());
        $conn = $this->renderPageBody(__DIR__ . '/../source/pages/connections.php');
        $this->assertStringContainsString('var DISCOVER_MAX_SECONDS = ' . KeyTools::DISCOVER_TIMEOUT_MAX . ';', $conn);
        $this->assertStringContainsString('= <?=ur_js(KeyTools::DISCOVER_TIMEOUT_MAX)?>;', (string) file_get_contents(__DIR__ . '/../source/pages/connections.php'));

        $creds = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $this->renderPageBody(__DIR__ . '/../source/pages/credentials.php'), LIBXML_NOERROR);
        $types = [];
        foreach ($creds->querySelectorAll('#ur_key_type option') as $o) {
            $types[] = $o->getAttribute('value');
        }
        $this->assertSame(KeyTools::KEY_TYPES, $types);

        $settings = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $this->renderPageBody(__DIR__ . '/../source/pages/settings.php'), LIBXML_NOERROR);
        $ret = $settings->querySelector('#ur_global_retention');
        $this->assertSame((string) Config::MIN_RETENTION, $ret?->getAttribute('min'));
        $this->assertSame((string) Config::MAX_RETENTION, $ret?->getAttribute('max'));
        $this->assertStringContainsString(
            Config::MIN_RETENTION . '–' . Config::MAX_RETENTION . ' (default ' . Config::DEFAULT_RETENTION . ')',
            (string) $settings->querySelector('#ur_global_retention_help')?->textContent
        );
        foreach (['settings', 'credentials'] as $page) {
            $this->assertStringNotContainsString('9999', (string) file_get_contents(__DIR__ . '/../source/pages/' . $page . '.php'));
        }
        $this->assertStringNotContainsString('<option value="ed25519">', (string) file_get_contents(__DIR__ . '/../source/pages/credentials.php'));
    }

    public function testRetentionBoundsOutsideConfigStayInLockstepWithIt(): void
    {
        $this->assertSame(Config::MAX_RETENTION, History::MAX_KEEP);
        $this->assertSame(Config::DEFAULT_RETENTION, Logger::DEFAULT_RETENTION);
        $this->assertFalse(defined('History::DEFAULT_KEEP'), 'unused; the retention setting is Config::DEFAULT_RETENTION');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testConnectionCardsAreAnAccordionWithNameFirst(): void
    {
        $this->seedConnections();
        $page = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $this->renderPageBody(__DIR__ . '/../source/pages/connections.php'), LIBXML_NOERROR);
        $card = $page->querySelector('.ur-conn-card[data-conn-id="c-legacy"]');
        $this->assertStringContainsString('ur-job-card', (string) $card?->getAttribute('class'));
        $this->assertSame('Legacy NAS', $card?->querySelector('.ur-job-head .ur-job-title')?->textContent);
        $this->assertSame('SSH (rsync over SSH) · nas.local:22', $card?->querySelector('.ur-job-head .ur-job-sub')?->textContent);
        $this->assertTrue($card?->querySelector('#ur_conn_0_body')?->hasAttribute('hidden'));
        $this->assertSame('ur_conn_0_name', $card?->querySelector('dl dt label')?->getAttribute('for'), 'Name is the first field');
        $this->assertStringContainsString('ur-switch', (string) $card?->querySelector('#ur_conn_0_sudo')?->getAttribute('class'));
        $this->assertSame('Remove connection', trim((string) $card?->querySelector('.ur-conn-card-actions .ur-btn-danger')?->textContent));
        $opts = [];
        foreach ($card?->querySelectorAll('#ur_conn_0_strict option') ?? [] as $o) {
            $opts[] = $o->textContent;
        }
        $this->assertSame(['accept-new (pin on first connect)', 'yes (pinned key required)', 'no (insecure)'], $opts);
        $auth = [];
        foreach ($card?->querySelectorAll('#ur_conn_0_auth option') ?? [] as $o) {
            $auth[] = $o->textContent;
        }
        $this->assertSame(['Key file on disk', 'Managed key', 'Password'], $auth);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPinnedHostKeyShowsItsFingerprintWithClearAndReplace(): void
    {
        $this->seedConnections();
        $creds = Credentials::load();
        $creds['connections'][0]['remoteHostKey'] = 'nas.local ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFH++n/GvCAHHKUzjnBGVlq/ldPq0biex6u5ivgysR44';
        Credentials::save($creds);
        $page = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $this->renderPageBody(__DIR__ . '/../source/pages/connections.php'), LIBXML_NOERROR);

        $pinned = $page->querySelector('.ur-conn-card[data-conn-id="c-legacy"]');
        $this->assertSame('ssh-ed25519 SHA256:+ZjfDhL77345365Qi0LcRjDa7c+ztg8TCGjlwLbhKx4', $pinned?->querySelector('.ur-hostkey-fps li')?->textContent);
        $this->assertSame('connections[0][clearHostKey]', $pinned?->querySelector('input.ur-hostkey-clear')?->getAttribute('name'));
        $this->assertSame('ur_conn_0', $pinned?->querySelector('button.ur-hostkey-replace')?->getAttribute('data-idb'));
        $ta = $pinned?->querySelector('#ur_conn_0_hostkey');
        $this->assertTrue($ta?->hasAttribute('hidden'), 'the raw key is behind Replace…');
        $this->assertStringContainsString('AAAAC3NzaC1lZDI1NTE5', (string) $ta?->textContent, 'and still posts the pin unchanged');

        $unpinned = $page->querySelector('.ur-conn-card[data-conn-id="c-daemon"]');
        $this->assertNull($unpinned?->querySelector('.ur-hostkey-clear'));
        $this->assertFalse($unpinned?->querySelector('#ur_conn_1_hostkey')?->hasAttribute('hidden'));
        $this->assertStringContainsString('Not pinned yet', (string) $unpinned?->querySelector('.ur-hint')?->textContent);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCredentialsEmptyStateAndSplitGenerateImport(): void
    {
        $this->seedConnections();
        $html = $this->renderPageBody(__DIR__ . '/../source/pages/credentials.php');
        $page = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $html, LIBXML_NOERROR);
        $this->assertNull($page->getElementById('ur-keys-form'), 'no "Save key names" with no keys');
        $heads = [];
        foreach ($page->querySelectorAll('#ur-key-new h3') as $h) {
            $heads[] = $h->textContent;
        }
        $this->assertSame(['Generate a new key', 'Import an existing key'], $heads);
        $this->assertNotNull($page->getElementById('ur_key_import_name'), 'import has its own name field');
        $this->assertStringContainsString('<th>Private key stored</th>', $html);
        $this->assertStringContainsString('Managed keys', $html);
        $this->assertStringContainsString('class="ur-notice"', $html, 'the "only needed if" note is always visible');
        $this->assertStringContainsString("getElementById('ur_key_import_name')", $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCredentialsWithKeysKeepsTheRenameForm(): void
    {
        $creds = Credentials::defaults();
        $creds['keys'][] = ['id' => 'k-1', 'name' => 'backup', 'publicKey' => 'ssh-ed25519 AAAA', 'privateKey' => 'x', 'fingerprint' => 'SHA256:x'];
        Credentials::save($creds);
        $page = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $this->renderPageBody(__DIR__ . '/../source/pages/credentials.php'), LIBXML_NOERROR);
        $this->assertNotNull($page->getElementById('ur-keys-form'));
        $this->assertSame('Yes', trim((string) $page->querySelector('tr[data-key-id="k-1"] td:nth-child(3)')?->textContent));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOverviewFirstPaintIsServerRenderedAndNamesLinkToTheEditor(): void
    {
        $cfg = Config::defaults();
        $cfg['jobs'][] = Job::normalize([
            'id' => 'j-ov', 'name' => 'Overview Job', 'transport' => 'LOCAL', 'manualOnly' => true,
            'pairs' => [['local' => '/mnt/user/x/', 'remote' => '/mnt/disk1/x/']],
        ]);
        Config::save($cfg);
        Runner::writeSummary('j-ov', ['state' => 'FAILED', 'startedAt' => '2026-10-20T03:00:00Z', 'finishedAt' => '2026-10-20T03:05:00Z', 'exitCode' => 12]);
        $page = Dom\HTMLDocument::createFromString('<!doctype html><body>' . $this->renderPageBody(__DIR__ . '/../source/pages/overview.php'), LIBXML_NOERROR);
        $row = $page->querySelector('#ur-ov-rows tr[data-jobid="j-ov"]');
        $badge = $row?->querySelector('.ur-ov-state .ur-badge');
        $this->assertSame('Failed', $badge?->textContent);
        $this->assertStringContainsString('ur-badge-failed', (string) $badge?->getAttribute('class'));
        $this->assertStringStartsWith('2026-10-20 ', (string) $row?->querySelector('.ur-ov-last')?->textContent);
        $this->assertSame('manual (on demand)', $row?->querySelector('.ur-ov-next')?->textContent);
        $this->assertSame('#ur-jobcard-j-ov', $row?->querySelector('a.ur-goto')?->getAttribute('href'));
        $this->assertContains('localURL', explode(' ', (string) $row?->querySelector('a.ur-goto')?->getAttribute('class')));
        $this->assertStringNotContainsString('…', (string) $row?->textContent);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSharedGotoSwitchesTabAndOpensTheCard(): void
    {
        $js = $this->emitted('ur_emit_page_assets');
        $this->assertStringContainsString("closest('a.ur-goto')", $js);
        $this->assertStringContainsString("if (el.classList.contains('ur-job-card')) { setCardOpen(el, true); }", $js);
        $this->assertStringContainsString("p.getAttribute('role') === 'tabpanel'", $js);
        $this->assertStringContainsString("ctl = p.querySelector('input[type=radio]');", $js);
        $this->assertStringContainsString('setCardOpen: setCardOpen,', $js);
    }

    public function testBadgeColoursPassAaAndTheDashboardMatches(): void
    {
        $css = (string) file_get_contents(__DIR__ . '/../source/pages/_options_form.php');
        $dash = (string) file_get_contents(__DIR__ . '/../source/UR.Dashboard.page');
        foreach (['warning' => '#b15c00', 'pending' => '#5f6368', 'aborted' => '#6b6b6b'] as $cls => $bg) {
            $this->assertMatchesRegularExpression('/\.ur-badge-' . $cls . '\s*\{ background: ' . $bg . '; \}/', $css, $cls);
            $this->assertStringContainsString('.ur-d-' . $cls . ' { background:' . $bg . '; }', $dash, $cls);
        }
        $this->assertStringNotContainsString('#1a1a1a', $dash);
        $this->assertStringNotContainsString('#9aa0a6', $css);
    }

    /** Every in-page anchor the plugin builds carries localURL, the class Unraid's external-link guard skips. */
    public function testEveryInPageAnchorIsMarkedLocal(): void
    {
        foreach (glob(__DIR__ . '/../source/pages/*.php') ?: [] as $file) {
            $src = (string) file_get_contents($file);
            preg_match_all('/<a [^>]*href="#[^"]*"[^>]*>/', $src, $m);
            foreach ($m[0] as $tag) {
                if (str_contains($tag, 'class="ur-goto')) {
                    $this->assertStringContainsString('localURL', $tag, basename($file));
                }
            }
        }
        $this->assertStringContainsString("a.className = 'localURL';", (string) file_get_contents(__DIR__ . '/../source/pages/_options_form.php'), 'the blob download anchor');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLogTitleKeepsTheFullNameAndThePairRemoveIsACompactButton(): void
    {
        $page = $this->jobsPage();
        $this->assertSame('Run log', $page->getElementById('ur-log-title')?->getAttribute('title'));
        $js = (string) file_get_contents(__DIR__ . '/../source/pages/jobs.php');
        $this->assertStringContainsString("modalTitle.textContent = modalTitle.title = urI18n('jobs.logTitle', 'Run log — %s', jobName);", $js);
        $this->assertMatchesRegularExpression('/@media \(max-width: 700px\) \{[^}]*\.ur-log-modal-head \{ flex-wrap: wrap; \}\s*\.ur-log-modal-head \.ur-log-title \{ white-space: normal;/', $js);

        $del = $page->querySelector('.ur-pair-row button.ur-pair-del');
        $this->assertSame(['ur-pair-del', 'ur-btn', 'ur-btn-plain'], explode(' ', (string) $del?->getAttribute('class')));
        $this->assertSame('Remove pair', $del?->getAttribute('aria-label'));
        $this->assertSame(1, preg_match('/\.ur-pair-row button\.ur-pair-del \{([^}]*)\}/', $js, $m));
        foreach (['min-width: 0', 'height: auto', 'margin: 0', 'font-size: 16px'] as $rule) {
            $this->assertStringContainsString($rule, $m[1]);
        }
    }

    public function testLogPickerReadsStartToFinishWithTheBadgeLabel(): void
    {
        $js = (string) file_get_contents(__DIR__ . '/../source/pages/jobs.php');
        $this->assertStringContainsString("if (run.ts && run.finishedTs) {", $js);
        $this->assertStringContainsString("lbl += ' \\u2192 '", $js);
        $this->assertStringContainsString('window.urBadge.labelFor(run.state)', $js);
        $this->assertStringContainsString('.ur-log-modal-head .ur-log-title { font-weight: bold; flex: 0 1 auto; min-width: 0; white-space: nowrap;', $js);
    }

    /** Server messages are sentences ending in "."; joined raw with "; " they rendered ".;". */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEverySaveMessageSiteJoinsThroughTheOneSharedHelper(): void
    {
        $ajax = $this->emitted('ur_emit_ajax_helpers');
        $this->assertSame(1, substr_count($ajax, 'function joinMessages('));
        $this->assertStringContainsString('joinMessages: joinMessages', $ajax);
        $this->assertSame(1, substr_count($ajax, ".join('; ')"), 'only joinMessages joins');
        foreach (['jobs.php', 'connections.php', 'settings.php'] as $page) {
            $src = (string) file_get_contents(__DIR__ . '/../source/pages/' . $page);
            $this->assertStringContainsString('window.urAjax.joinMessages(res.body.warnings)', $src, $page);
            $this->assertStringNotContainsString(".join('; ')", $src, $page);
            $this->assertStringNotContainsString('function joinMessages', $src, "$page: no per-tab copy");
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testJoinMessagesDropsTheSentenceStopBeforeTheSeparator(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node is not installed');
        }
        $this->assertSame(1, preg_match('/function joinMessages\(list\) \{.*?\n  \}\n/s', $this->emitted('ur_emit_ajax_helpers'), $m));
        $js = $m[0] . 'process.stdout.write(JSON.stringify(['
            . 'joinMessages(["Job \\"a\\": --delete is forced off in snapshot mode.", "Job \\"a\\": --max-delete is ignored."]),'
            . 'joinMessages(["Wait...", "no stop"]), joinMessages(["one."])]));';
        $out = shell_exec(escapeshellarg($node) . ' -e ' . escapeshellarg($js));
        $this->assertSame(
            ['Job "a": --delete is forced off in snapshot mode; Job "a": --max-delete is ignored', 'Wait...; no stop', 'one'],
            json_decode((string) $out, true)
        );
    }

    /** Run opens the viewer before the new run's log exists: the picker must catch up, once. */
    public function testLogViewerRefreshesAStaleRunPickerOnceWhenTheServedRunIsNewer(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../source/pages/jobs.php');
        $this->assertSame(1, preg_match('/  function fetchJobLog\(\) \{.*?\n  \}\n/s', $src, $m));
        $this->assertStringContainsString('refreshRunList()', $m[0]);
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node is not installed');
        }
        $js = 'var calls = 0; function refreshRunList() { calls++; }'
            . 'var HANDLER_URL = "/h", modalLive = null, modalPre = null, modalProg = null, served, viewer, modalSel;'
            . 'function fetch() { return Promise.resolve({ json: function () { return { ok: true, run: served, log: "", running: true }; } }); }'
            . $m[0]
            . 'async function poll(run, picked, first) {'
            . '  calls = 0; served = run; viewer = { jobId: "j", run: picked, running: false, listedFor: "" };'
            . '  modalSel = { options: first ? [{ value: first }, { value: "run-x.log" }] : [], selectedIndex: picked ? 1 : 0, value: picked || first };'
            . '  await fetchJobLog(); await fetchJobLog(); await fetchJobLog(); return calls; }'
            . '(async function () { process.stdout.write(JSON.stringify(['
            . '  await poll("run-new.log", "", "run-old.log"), await poll("run-new.log", "", ""),'
            . '  await poll("run-old.log", "", "run-old.log"), await poll("run-new.log", "run-x.log", "run-old.log")])); })();';
        $out = shell_exec(escapeshellarg($node) . ' -e ' . escapeshellarg($js));
        $this->assertSame([1, 1, 0, 0], json_decode((string) $out, true));
    }

    private function emitted(string $fn): string
    {
        require_once __DIR__ . '/../source/pages/_options_form.php';
        ob_start();
        $fn();
        return (string) ob_get_clean();
    }

    private function renderPageBody(string $pageFile): string
    {
        require_once __DIR__ . '/../source/pages/_options_form.php';
        PageHelpers::resetRequest();

        $src = file_get_contents($pageFile);
        $this->assertIsString($src, "could not read page body: $pageFile");
        // Remove the install-path require_once lines (already satisfied by
        // bootstrap). Keep the leading <?php so the temp file parses as a normal
        // PHP file. assertIsString guards against preg_replace() returning null.
        // A trailing `// comment` after the semicolon (e.g. credentials.php's
        // `// ur_h / ur_t`) is tolerated so those lines still match.
        $src = preg_replace(
            "#^\\s*require_once\\s+'/usr/local/emhttp/plugins/unraid\\.rsync/[^']+';[ \\t]*(?://[^\\n]*)?$#m",
            '',
            $src
        );
        $this->assertIsString($src, 'preg_replace() failed transforming page body.');

        // tempnam() makes a unique base file; give the include a .php name and
        // clean up BOTH the base and the .php variant in the finally.
        $base = tempnam(sys_get_temp_dir(), 'ur_page_');
        $this->assertIsString($base, 'could not create temp file for page body.');
        $tmp = $base . '.php';
        $this->assertNotFalse(file_put_contents($tmp, $src), "could not write temp page body: $tmp");
        try {
            ob_start();
            include $tmp;
            return (string) ob_get_clean();
        } finally {
            @unlink($tmp);
            @unlink($base);
        }
    }
}
