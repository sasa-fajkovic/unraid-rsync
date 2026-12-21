<?php

declare(strict_types=1);

/**
 * handler.php - the single AJAX/REST endpoint for the Unraid Rsync plugin.
 *
 * Actions:
 *   POST saveConfig       validate + persist jobs + global defaults.
 *   POST previewOptions   map a submitted options block to its rsync flag
 *                         tokens (read-only; POST for the uniform CSRF check).
 *   POST saveCredentials  validate + persist keys + connections
 *                         (section-aware: keys and connections are separate
 *                         forms and one never clobbers the other).
 *   POST generateKey      ssh-keygen a new key pair (returns
 *                         fingerprint + public key; NEVER the private key).
 *   POST importKey        import a pasted private/public key.
 *   POST deleteKey        delete a key; BLOCKED when a connection
 *                         references it (returns the dependent connection names).
 *   POST deleteConnection delete a connection; DISABLES dependent jobs
 *                         in config.json and reports which were disabled.
 *   POST discoverHostKey  ssh-keyscan a host -> host key for the form.
 *   POST testConnection   probe a connection once and classify the result
 *                         (auth / host-key / unreachable); for an rsync daemon
 *                         connection, list its modules instead.
 *   POST runJob / dryRunJob  launch the detached runner for a job.
 *   POST abortJob         request an abort of a running job.
 *   GET  getStatus        per-job running / last-run / next-run state.
 *   GET  getJobLog        HTML-escaped tail of a run log.
 *   GET  downloadJobLog   a whole (redacted, size-capped) run log as text/plain.
 *   GET  listRuns         a job's recent run logs.
 *   GET  listHistory      a job's paginated execution history (optional
 *                         state=problems|success and dryRun=0|1 filters).
 *   GET  getPluginLog     HTML-escaped tail of the cross-job plugin.log;
 *                         with since=<byte offset>, only what was appended.
 *   GET  downloadPluginLog the whole plugin.log as text/plain.
 *   GET  getRsyncStatus   rsync binary presence + version line.
 *
 * Every POST action is CSRF-protected with the webGui csrf_token. Secrets
 * (private keys, passwords) are NEVER echoed back to the browser.
 *
 * The endpoint is reached at:
 *   /plugins/unraid.rsync/include/handler.php
 * which the webGui serves through its authenticated PHP front controller.
 *
 * Design notes:
 *   - The CSRF token is the webGui-global $var['csrf_token'], submitted as the
 *     `csrf_token` POST field on every form, and compared with hash_equals to
 *     avoid timing leaks.
 *
 *     ROOT CAUSE of the "every POST fails" bug (diagnosed LIVE on a real Unraid
 *     box; corrects the earlier partial diagnoses). Two independent causes:
 *       1. multipart request bodies STALL at the FastCGI layer. The client JS
 *          posted via `new FormData()` (multipart/form-data); on the live box a
 *          multipart POST to this handler HUNG - the php-fpm worker sat in kernel
 *          skb_wait_for_more_packets waiting to receive a request body that never
 *          completed over the FastCGI socket. The SAME endpoint with an
 *          application/x-www-form-urlencoded body returned in ~13ms. FIX: the
 *          client now sends all POSTs urlencoded (URLSearchParams); see the
 *          window.urAjax helpers in source/pages/_options_form.php. (This - NOT
 *          the "discovery session-lock wedge" hypothesised in PR#24 - is why
 *          POSTs hung. PR#24's session_write_close / detached-keyscan are kept as
 *          harmless hardening.) There are NO file uploads anywhere (SSH keys are
 *          pasted into textareas), so urlencoded is correct and sufficient.
 *       2. the CSRF check rejected the CORRECT token. A urlencoded POST carrying
 *          the byte-identical page token still 403'd, because the old logic picked
 *          the FIRST non-empty token source ($GLOBALS['var'] / $_SESSION) and
 *          compared only that - a stale value there masked the canonical var.ini
 *          token, so the right token never got a chance to match. FIX: the check
 *          now accepts the supplied token if it hash_equals ANY server-side
 *          candidate (var, session, AND var.ini); see ur_csrf_token_candidates()
 *          / ur_check_csrf().
 *     ($GLOBALS['var'] is populated by the webGui front controller only when a
 *     page renders through DefaultPageLayout; a DIRECT POST to this handler never
 *     has it, which is why reading var.ini directly - exactly the value the webGui
 *     embeds in the page's forms - is essential.)
 *   - All responses are JSON with the right Content-Type + status code via the
 *     sendResponse()/sendError() helpers.
 *   - The actual validate/normalise/persist logic lives in Job.php / Config.php
 *     / Credentials.php / Ssh.php / KeyTools.php (I/O-light, unit-tested); this
 *     file is the thin HTTP shell.
 */

require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Job.php';
require_once __DIR__ . '/Credentials.php';
require_once __DIR__ . '/Ssh.php';
require_once __DIR__ . '/KeyTools.php';
require_once __DIR__ . '/Rsync.php';
require_once __DIR__ . '/RunState.php';
require_once __DIR__ . '/Logger.php';
require_once __DIR__ . '/History.php';
require_once __DIR__ . '/Cron.php';
// Runner is used by getStatus (Runner::readSummary). There is no autoloader, so
// it MUST be required explicitly: without this, every getStatus poll throws
// "Class Runner not found" the moment a job exists (the unit tests masked it
// because the bootstrap loads all classes). The detached run itself launches a
// separate runner.php process that requires Runner on its own.
require_once __DIR__ . '/Runner.php';
require_once __DIR__ . '/PageHelpers.php';

/**
 * Re-sync the live crontab to the saved config. This is the single place the
 * handler re-applies scheduling after a config change that can affect a job's
 * schedule or enabled state (saveConfig's jobs path; deleteConnection disabling
 * dependent jobs). Cron::apply() regenerates the one *.cron file from config.json
 * and invokes update_cron.
 *
 * It is best-effort by design: a save has ALREADY succeeded by the time we get
 * here, so a cron-sync failure must NOT turn into a 5xx that makes the UI think
 * the save was lost. It ALWAYS returns a structured result (never null and never
 * rethrows): an unexpected Throwable from apply() is folded into an ok=false
 * result with the message, so a caller can uniformly surface a non-fatal warning
 * by checking `ok` alone - the failure is never silently swallowed.
 *
 * @param array<string,mixed>|null $config a config already in hand (post-mutation)
 *                                          to avoid a re-read race; null => load.
 * @return array{ok:bool,error?:string,updateCronCode?:int} the apply() result, or
 *                                          a synthesised ok=false on a throw.
 */
function ur_resync_cron(?array $config = null): array
{
    try {
        return Cron::apply($config);
    } catch (Throwable $e) {
        return Cron::fail('Unexpected error applying schedule: ' . $e->getMessage());
    }
}

/**
 * Emit a JSON success/data response and stop. Sets Content-Type and the HTTP
 * status code.
 *
 * @param array<string,mixed> $payload
 */
function sendResponse(array $payload, int $code = 200): void
{
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }

    // User-supplied strings (e.g. preHook/postHook) may contain invalid UTF-8,
    // which makes json_encode() return false. Substitute the bad bytes so we
    // always emit a valid JSON body rather than an empty one under a JSON
    // content-type. If even that fails, fall back to a minimal error envelope.
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        $code = 500;
        $json = json_encode(
            ['ok' => false, 'error' => 'Internal error: response could not be encoded.'],
            JSON_UNESCAPED_SLASHES
        );
        if ($json === false) {
            $json = '{"ok":false,"error":"Internal error."}';
        }
    }

    // Only set the status code while headers are still open. On PHP 8.4+
    // http_response_code() emits an E_WARNING ("Cannot set response code -
    // headers already sent") once output has begun; guarding it (symmetric with
    // the header() guard above) avoids that warning if anything was emitted
    // before us, rather than silencing it.
    if (!headers_sent()) {
        http_response_code($code);
    }
    // Test seam (gated, like the exit below): record the intended status code so
    // tests can assert it without depending on SAPI state. Under CLI + PHP 8.4
    // http_response_code() does not track a code once output has begun (and the
    // setter is guarded above anyway), so the getter is unreliable in tests.
    if (defined('UR_HANDLER_TESTING')) {
        $GLOBALS['ur_last_response_code'] = $code;
    }
    echo $json;
    // In the live webGui this is the request end. exit keeps anything appended
    // by the front controller from corrupting the JSON body.
    if (!defined('UR_HANDLER_TESTING')) {
        exit;
    }
}

/**
 * Emit a JSON error response (a `{ "ok": false, "error": "..." }` envelope) and
 * stop. Every failure body carries both, whatever its HTTP code.
 *
 * @param array<string,mixed> $extra
 */
function sendError(string $message, int $code = 400, array $extra = []): void
{
    sendResponse(array_merge(['ok' => false, 'error' => $message], $extra), $code);
}

/**
 * Candidate paths to the Unraid state file that carries csrf_token. The first
 * readable one wins. /var/local/emhttp/var.ini is the canonical location;
 * /usr/local/emhttp/state/var.ini is the historical alias some releases expose.
 * Overridable in tests via the UR_VAR_INI_PATHS constant (an array of paths).
 *
 * @return array<int,string>
 */
function ur_var_ini_candidates(): array
{
    if (defined('UR_VAR_INI_PATHS') && is_array(UR_VAR_INI_PATHS)) {
        return UR_VAR_INI_PATHS;
    }
    return ['/var/local/emhttp/var.ini', '/usr/local/emhttp/state/var.ini'];
}

/**
 * Extract EVERY csrf_token value carried by a single var.ini file, using TWO
 * independent strategies and returning the union (non-empty, de-duplicated):
 *
 *   1. parse_ini_file() - the canonical parse.
 *   2. a tolerant line/regex scan of the raw file text.
 *
 * WHY BOTH (the live root cause): on the real Unraid box parse_ini_file() can
 * return FALSE for the whole var.ini - it is a large, machine-written state file
 * and a SINGLE syntactically-awkward line anywhere in it makes the parser bail,
 * yielding NO csrf_token even though the file is perfectly readable and the token
 * line itself is trivial (csrf_token="...."). When that happens on a DIRECT POST
 * to handler.php (where $GLOBALS['var'] / $_SESSION are not populated, so var.ini
 * is the ONLY candidate source) the correct token never enters the candidate set
 * and EVERY state-changing POST 403s. The regex scan reads just the one line we
 * need and is immune to unrelated malformed lines, so the canonical token is
 * always recovered as long as the file is readable.
 *
 * @return array<int,string> non-empty, de-duplicated tokens found in $path
 */
function ur_csrf_tokens_from_ini(string $path): array
{
    if ($path === '' || !is_file($path) || !is_readable($path)) {
        return [];
    }
    $tokens = [];

    // Strategy 1: parse_ini_file (no sections). Suppress warnings on a malformed
    // file and fall through to the line scan rather than emitting HTML noise.
    $ini = @parse_ini_file($path, false, INI_SCANNER_RAW);
    if (is_array($ini) && isset($ini['csrf_token'])) {
        $tokens[] = (string) $ini['csrf_token'];
    }

    // Strategy 2: tolerant scan, line-by-line so we NEVER slurp the whole (large)
    // state file into memory. Collect EVERY csrf_token line - optional surrounding
    // quotes and whitespace - so an unrelated malformed line elsewhere can't hide
    // the token. Matches `csrf_token = "X"`, `csrf_token=X`, etc.
    $fh = @fopen($path, 'rb');
    if ($fh !== false) {
        while (($line = fgets($fh)) !== false) {
            $line = rtrim($line, "\r\n");
            if (preg_match('/^[ \t]*csrf_token[ \t]*=[ \t]*"?(.*?)"?[ \t]*$/i', $line, $m)) {
                $tokens[] = $m[1];
            }
        }
        fclose($fh);
    }

    return array_values(array_unique(array_filter($tokens, static fn($t) => $t !== '')));
}

/**
 * Collect EVERY server-side-trusted CSRF token the page legitimately echoes,
 * de-duplicated and non-empty:
 *   - $GLOBALS['var']['csrf_token'] (front-controller / tests),
 *   - $_SESSION['csrf_token']       (when a session is active and carries it),
 *   - the var.ini value(s) from ur_var_ini_candidates() (both known paths).
 *
 * WHY MATCH-ANY (the live root cause of the 403s): on the real box a urlencoded
 * POST carrying the CORRECT token (byte-identical to the page's window.csrf_token
 * = var.ini's csrf_token) still 403'd, because the old "pick the FIRST non-empty
 * source and compare only that" logic returned a STALE/different
 * $GLOBALS['var']['csrf_token'] (or $_SESSION value) and short-circuited BEFORE
 * the correct var.ini fallback ever ran - so the page's canonical token never got
 * a chance to match. Comparing the supplied token against ALL candidates fixes
 * this: every candidate is a server-trusted token the page can legitimately
 * present, so accepting a match against the canonical var.ini token (even when a
 * stale $var/$_SESSION value also exists) is correct and secure.
 *
 * @return array<int,string> non-empty, de-duplicated candidate tokens
 */
function ur_csrf_token_candidates(): array
{
    $candidates = [];

    if (isset($GLOBALS['var']) && is_array($GLOBALS['var']) && isset($GLOBALS['var']['csrf_token'])) {
        $candidates[] = (string) $GLOBALS['var']['csrf_token'];
    }
    if (isset($_SESSION['csrf_token'])) {
        $candidates[] = (string) $_SESSION['csrf_token'];
    }
    // var.ini value(s) - read directly so a STANDALONE POST (where $var is never
    // populated) still has the real token to match against. ur_csrf_tokens_from_ini
    // recovers the token even when parse_ini_file() bails on an unrelated malformed
    // line elsewhere in the (large, machine-written) file - see its docblock.
    foreach (ur_var_ini_candidates() as $path) {
        if (!is_string($path)) {
            continue;
        }
        foreach (ur_csrf_tokens_from_ini($path) as $tok) {
            $candidates[] = $tok;
        }
    }

    // Drop empties, then de-duplicate (a stable, non-empty candidate set).
    $candidates = array_values(array_filter($candidates, static fn($t) => $t !== ''));
    return array_values(array_unique($candidates));
}

/**
 * The csrf_token the request SUPPLIED, recovered robustly from whichever place
 * survives into our handler.
 *
 * WHY THIS IS NEEDED (the live root cause of the 403s, finally pinned down): the
 * webGui front controller that fronts a direct POST to handler.php VALIDATES and
 * then STRIPS `csrf_token` out of $_POST before our code runs - so by the time
 * ur_check_csrf reads $_POST['csrf_token'] it is EMPTY, and every state-changing
 * POST 403s, even though the page sent the correct token (confirmed live: a POST
 * routed correctly on $_POST['action'] yet reported postTokenLen=0 for
 * csrf_token, and $GLOBALS['var']['csrf_token'] WAS populated). The raw request
 * body still carries the field, so we recover it from there.
 *
 * Order: $_POST -> the raw urlencoded body (php://input).
 * $rawInput is injectable for tests (php://input is not writable under CLI).
 */
function ur_supplied_csrf_token(?string $rawInput = null): string
{
    if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) && $_POST['csrf_token'] !== '') {
        return (string) $_POST['csrf_token'];
    }
    // Fallback: pull ONLY the csrf_token field out of the raw urlencoded body
    // (the front controller can strip it from $_POST but does not rewrite the raw
    // input stream). We extract just that one parameter with a targeted regex
    // rather than parse_str()-ing the whole payload, so an oversized body can't
    // blow up memory/CPU. The `(?:^|&)` anchor avoids matching a key that merely
    // ends in "csrf_token".
    if ($rawInput === null) {
        $rawInput = @file_get_contents('php://input');
    }
    if (is_string($rawInput) && $rawInput !== ''
        && preg_match('/(?:^|&)csrf_token=([^&]*)/', $rawInput, $m)) {
        $val = urldecode($m[1]);
        if ($val !== '') {
            return $val;
        }
    }
    return '';
}

/**
 * Verify the request carries a CSRF token that matches ANY server-side-trusted
 * candidate. Returns true on success; on failure it has already emitted a 403
 * and (outside tests) exited.
 *
 * The supplied token must be non-empty AND timing-safely equal (hash_equals) to
 * at least one candidate. We iterate ALL candidates (never early-comparing a
 * single source) so a stale $GLOBALS['var']/$_SESSION token can't mask the
 * correct var.ini token. With no candidates, or an empty supplied token, we 403.
 *
 * $rawInput is forwarded to ur_supplied_csrf_token() so tests can exercise the
 * raw-body recovery path (php://input is not writable under CLI); in production
 * it stays null and the token is read from php://input.
 */
function ur_check_csrf(?string $rawInput = null): bool
{
    // Validate the cheap precondition (a token was supplied) BEFORE collecting
    // candidates: ur_csrf_token_candidates() reads var.ini from disk, so we skip
    // that work for an obviously-invalid request that carries no token. Behaviour
    // is unchanged - an empty supplied token still 403s. ur_supplied_csrf_token
    // recovers the token from the raw body when the front controller stripped it
    // out of $_POST (see its docblock).
    $supplied = ur_supplied_csrf_token($rawInput);
    if ($supplied === '') {
        sendError('Invalid or missing CSRF token.', 403);
        return false;
    }

    $candidates = ur_csrf_token_candidates();

    $matched = false;
    foreach ($candidates as $candidate) {
        // hash_equals is timing-safe; iterate all candidates (don't short-circuit
        // on the first source) so the canonical token always gets a chance.
        if (hash_equals($candidate, $supplied)) {
            $matched = true;
        }
    }

    // No candidates (== []) leaves $matched false -> 403, exactly as before.
    if (!$matched) {
        sendError('Invalid or missing CSRF token.', 403);
        return false;
    }
    return true;
}

/**
 * Release the PHP session lock for the rest of the request, if one is held.
 *
 * WHY THIS EXISTS (the production wedge):
 *   handler.php never starts a session itself, but the webGui serves it through
 *   an authenticated front controller that runs as php-fpm's auto_prepend_file
 *   and calls session_start() on EVERY request. PHP's default (files) session
 *   handler then holds an EXCLUSIVE flock on the session file for the WHOLE
 *   request lifetime. Because every request from the same browser carries the
 *   same PHPSESSID, a single long-running POST (e.g. a 30s host-key discovery
 *   against an unreachable host) holds that lock for its entire duration, and
 *   every subsequent same-session request - all the other CSRF-protected POSTs:
 *   saveCredentials, generateKey, ... - BLOCKS inside session_start() waiting on
 *   it. The result is exactly the observed symptom: one slow/stuck discover and
 *   suddenly every POST hangs.
 *
 *   Closing the session as early as possible (we hold nothing in it - the CSRF
 *   check reads its candidate tokens via ur_csrf_token_candidates(), which has
 *   already run by the time we get here) WRITES IT BACK AND RELEASES THE LOCK, so
 *   a long request can never serialise other requests behind its session.
 *
 * Safe to call unconditionally: it is a no-op when no session is active (e.g.
 * the unit tests, or a webGui build that doesn't prepend a session). We guard on
 * session_status() so we never emit a "no active session" warning under
 * failOnWarning, and never *start* a session just to close it.
 */
function ur_release_session_lock(): void
{
    if (function_exists('session_status')
        && session_status() === PHP_SESSION_ACTIVE
        && function_exists('session_write_close')) {
        @session_write_close();
    }
}

/**
 * Whether $a and $b are one directory under two names, judged by what the
 * filesystem shows rather than by path or inode: Unraid's /mnt/user (shfs)
 * shows /mnt/cache's files under other inode numbers, and realpath() maps
 * neither name to the other. A random 0600 marker made in $a is looked for in
 * $b, then removed. Null when no marker could be made in $a. Tests replace it
 * through $GLOBALS['ur_dirs_alias_probe'], since a one-way view needs a union
 * mount.
 */
function ur_dirs_alias(string $a, string $b): ?bool
{
    $marker = '/.ur-alias-' . bin2hex(random_bytes(8));
    $fh     = @fopen($a . $marker, 'x');
    if ($fh === false) {
        return null;
    }
    fclose($fh);
    @chmod($a . $marker, 0600);
    clearstatcache();
    $seen = file_exists($b . $marker);
    @unlink($a . $marker);
    return $seen;
}

/**
 * Relocate credentials.json when the secrets directory changes, so the file
 * always follows the secretsDir pointer. Moves it from $from to $to (each ''
 * meaning the default /boot config dir, UR_CONFIG_BASE), as ONE transaction
 * under Credentials::withLock:
 *   1. copy privately: a 0600 temp file in the (0700) destination dir, fsynced
 *      and renamed into place, then verified by sha256 against the source;
 *   2. Credentials::recordMove() - the record the next writer finishes or
 *      abandons the move from if a crash interrupts what follows;
 *   3. $commit() - the caller's Config::save of the new pointer;
 *   4. only then Credentials::completeMove(): the source's .last-good, the
 *      source, the record.
 * If $commit throws, the copy and the record are removed and the source left as
 * it was, then the exception propagates, so the pointer and the file can never
 * part ways.
 *
 * Returns ['ok' => bool, 'warning' => string]. ok=false means nothing moved and
 * $commit was NOT called: the caller keeps the old pointer. A non-empty warning
 * on an ok=true result is a non-fatal note (the old copy couldn't be removed).
 *
 * Safety:
 *   - copy+unlink, NOT rename(): /boot is FAT32 and /mnt is ext4/xfs/btrfs/zfs,
 *     so a rename across devices fails (EXDEV); a copy works either direction.
 *   - never clobbers: a destination credentials.json with DIFFERENT content
 *     aborts the move, and so does a symlink there. One identical to the
 *     source is a copy an interrupted earlier move left behind: it is chmodded
 *     like a fresh copy and the move completes.
 *   - a source and destination that are one directory (ur_dirs_alias: a
 *     symlink, a bind mount, /mnt/user over /mnt/cache) only move the pointer;
 *     nothing is copied or unlinked.
 *   - removes the source only after the commit, so a move OFF the world-readable
 *     flash never leaves secrets lingering there.
 *
 * @param string        $from   validated source secrets dir ('' = /boot)
 * @param string        $to     validated destination secrets dir ('' = /boot)
 * @param callable|null $commit persists the new pointer; null = nothing to persist
 * @return array{ok: bool, warning: string}
 */
function ur_migrate_credentials(string $from, string $to, ?callable $commit = null): array
{
    return Credentials::withLock(static function () use ($from, $to, $commit): array {
        $base    = rtrim(UR_CONFIG_BASE, '/');
        $srcDir  = ($from !== '') ? rtrim($from, '/') : $base;
        $dstDir  = ($to !== '')   ? rtrim($to, '/')   : $base;
        $srcFile = $srcDir . '/credentials.json';
        $dstFile = $dstDir . '/credentials.json';
        $commit ??= static function (): void {
        };
        $refuse = static fn(string $why): array => [
            'ok'      => false,
            'warning' => 'Secrets directory not changed: ' . $why . ' Credentials stay where they are.',
        ];

        try {
            Credentials::assertStorageAvailable($srcDir);
            Credentials::assertMounted($dstDir);
        } catch (CredentialStorageUnavailable $e) {
            return $refuse($e->getMessage());
        }

        // Nothing stored yet: no file to move. The pointer can change freely; the
        // load path returns an empty keychain at the new location.
        if (!is_file($srcFile)) {
            $commit();
            return ['ok' => true, 'warning' => ''];
        }

        if (is_link($dstFile)) {
            return $refuse($dstFile . ' is a symlink. Remove it first.');
        }
        // A missing /mnt share usually means the array is not started - surface
        // that rather than failing obscurely.
        try {
            Util::mkdirs($dstDir, 0700);
        } catch (RuntimeException $e) {
            return $refuse('could not create ' . $dstDir . ' (is the array started?): ' . $e->getMessage() . '.');
        }

        // Two names for one directory: the file is already where the pointer is
        // going, and unlinking the "source" would delete the only copy. Probed
        // both ways: shfs may place a file made through /mnt/user on a disk that
        // the /mnt/cache name never shows, so one direction alone can miss it.
        $probe = $GLOBALS['ur_dirs_alias_probe'] ?? 'ur_dirs_alias';
        $there = $probe($dstDir, $srcDir);
        $back  = $probe($srcDir, $dstDir);
        if ($there === null || $back === null) {
            return $refuse('could not write to ' . ($there === null ? $dstDir : $srcDir) . '.');
        }
        if ($there !== $back && is_file($dstFile)) {
            return $refuse('cannot tell whether ' . $dstDir . ' and ' . $srcDir
                . ' are one directory, and ' . $dstFile . ' already exists.');
        }
        if ($there || $back) {
            $commit();
            try {
                Credentials::rememberLocation($dstDir);
            } catch (RuntimeException $e) {
                return ['ok' => true, 'warning' => 'Secrets directory changed, but credentials.location could not be saved. Check the flash drive.'];
            }
            return ['ok' => true, 'warning' => ''];
        }

        $hash = @hash_file('sha256', $srcFile);
        if ($hash === false) {
            return $refuse('could not read ' . $srcFile . '.');
        }
        $copied = false;
        if (is_file($dstFile)) {
            if (@hash_file('sha256', $dstFile) !== $hash) {
                return [
                    'ok'      => false,
                    'warning' => 'Secrets directory not changed: ' . $dstDir
                        . ' already contains a different credentials.json. Remove or rename it first.',
                ];
            }
            // About to become THE keychain: the perms a fresh copy would get. The
            // dir itself is never chmodded: secretsDirRefusal vetted it.
            @chmod($dstFile, 0600);
        } else {
            try {
                Util::writeAtomic($dstFile, (string) @file_get_contents($srcFile), 0600);
            } catch (RuntimeException $e) {
                return $refuse('failed to copy credentials to ' . $dstDir . '.');
            }
            $copied = true;
            if (@hash_file('sha256', $dstFile) !== $hash) {
                @unlink($dstFile);
                return $refuse('the copied credentials file did not match the original, so it was discarded.');
            }
        }

        try {
            Credentials::recordMove($srcDir, $dstDir, $hash);
            Credentials::assertMounted($srcDir, $dstDir);
        } catch (CredentialStorageUnavailable $e) {
            return $refuse($e->getMessage());
        } catch (RuntimeException $e) {
            if ($copied) {
                @unlink($dstFile);
            }
            return $refuse('could not record the move in ' . Credentials::movePath() . '.');
        }
        try {
            $commit();
        } catch (Throwable $e) {
            if ($copied) {
                @unlink($dstFile);
            }
            @unlink(Credentials::movePath());
            throw $e;
        }

        return ['ok' => true, 'warning' => Credentials::completeMove()];
    });
}

/**
 * Save $config, moving credentials.json along when $secretsMove = [from, to]:
 * the save is the commit step of ur_migrate_credentials' transaction. A refused
 * move saves with the old pointer and adds its warning.
 *
 * @param array<string,mixed>           $config   carrying the OLD secretsDir
 * @param array{0:string,1:string}|null $secretsMove
 * @param array<int,string>             $warnings
 * @return int the saved revision
 */
function ur_save_config_moving_secrets(array $config, ?array $secretsMove, array &$warnings): int
{
    if ($secretsMove === null) {
        return Config::save($config);
    }
    [$from, $to] = $secretsMove;
    $revision    = 0;
    try {
        $mig = ur_migrate_credentials($from, $to, static function () use ($config, $to, &$revision): void {
            $config['global']['secretsDir'] = $to;
            $revision = Config::save($config);
        });
    } catch (CredentialStorageUnavailable $e) {
        $warnings[] = 'Secrets directory not changed: ' . $e->getMessage();
        return Config::save($config);
    }
    if ($mig['ok']) {
        // Any later credential read in THIS request uses the new path.
        Credentials::$secretsDirOverride = ($to !== '') ? $to : null;
    } else {
        $revision = Config::save($config);
    }
    if ($mig['warning'] !== '') {
        $warnings[] = $mig['warning'];
    }
    return $revision;
}

/**
 * Validate a whole job set against a global block: Job::validate on each job's
 * EFFECTIVE options, plus the cross-job --delete ancestry rule. Messages carry
 * the job's name.
 *
 * @param array<int,mixed>         $jobs
 * @param array<string,mixed>      $global
 * @param array<string,mixed>|null $creds
 * @return array{errors:array<int,string>,warnings:array<int,string>}
 */
function ur_validate_jobs(array $jobs, array $global, ?array $creds): array
{
    $errors   = [];
    $warnings = [];
    foreach (array_values($jobs) as $i => $job) {
        if (!is_array($job)) {
            continue;
        }
        $label    = ((string) ($job['name'] ?? '') !== '') ? (string) $job['name'] : ('#' . ($i + 1));
        $result   = Job::validate($job, $creds, $global);
        $ancestry = Job::ancestryErrors(
            $job,
            Rsync::effectiveOptions($job, $global),
            Job::protectedTargets($jobs, (string) ($job['id'] ?? ''), $creds),
            $creds
        );
        foreach (array_merge($result['errors'], $ancestry, Job::snapshotRootErrors($job, $jobs, $creds)) as $e) {
            $errors[] = "Job \"$label\": $e";
        }
        foreach ($result['warnings'] as $w) {
            $warnings[] = "Job \"$label\": $w";
        }
    }
    return ['errors' => $errors, 'warnings' => $warnings];
}

/**
 * Handle POST saveConfig: rebuild the config from the submission, validate
 * every job, and persist on success. Returns JSON describing the outcome.
 *
 * Expected POST shape (nested form names round-trip into these):
 *   jobs[<i>][name], jobs[<i>][pairs][<k>][local], jobs[<i>][rsyncOptions][...]
 *   global[defaultRsyncOptions][...]
 *   configRevision (optional) - the Config::revision the form rendered from
 */
function ur_action_save_config(): void
{
    Config::withLock('ur_save_config_locked');
}

/**
 * Apply a posted Global Settings section to $config: the default rsync options,
 * retention, hook timeouts, logDir and secretsDir, with their errors and
 * warnings. A field that is not posted is left alone, so a partial POST never
 * wipes it. secretsDir is NOT changed here: the move it needs is returned, for
 * ur_save_config_moving_secrets once every validation has passed.
 *
 * @param array<string,mixed> $config
 * @param array<string,mixed> $globalIn   $_POST['global']
 * @param array<int,string>   $allErrors
 * @param array<int,string>   $allWarnings
 * @return array{0:string,1:string}|null [from, to] secrets dirs, or null for no move
 */
function ur_apply_global_settings(array &$config, array $globalIn, array &$allErrors, array &$allWarnings): ?array
{
    $defaultOptsIn = (isset($globalIn['defaultRsyncOptions']) && is_array($globalIn['defaultRsyncOptions']))
        ? $globalIn['defaultRsyncOptions']
        : [];
    $config['global']['defaultRsyncOptions'] = Job::normalizeRsyncOptions($defaultOptsIn);
    // retention: "keep last N executions" - clamp to [1,9999] (mirrors the
    // client min/max); non-numeric falls back to the default. Only when the
    // field is present, so a partial global POST can't wipe it.
    if (array_key_exists('retention', $globalIn)) {
        $config['global']['retention'] = Config::clampRetention($globalIn['retention']);
    }
    foreach (Config::HOOK_TIMEOUT_DEFAULTS as $key => $default) {
        if (array_key_exists($key, $globalIn)) {
            $config['global'][$key] = Config::clampHookTimeout($globalIn[$key], $default);
        }
    }

    // The global defaults are a bare option object with no job around them, but
    // a job on "use global config" (the default for a new job) takes them
    // verbatim - so they need the same value checks a job's own options get.
    $globalOpts = $config['global']['defaultRsyncOptions'];
    foreach (array_merge(Job::validateRsyncOptions($globalOpts), Job::globalOptionPathErrors($globalOpts)) as $e) {
        $allErrors[] = 'Global settings: ' . $e;
    }

    // Job::validate's --contimeout warning reads the JOB's own options, so a
    // job on "use global config" - whose own contimeout is always '' - never
    // triggers it, and Job::validateRsyncOptions has no transport to reason
    // about. That leaves the one place a connect timeout is naturally set
    // ONCE with no signal at all, while Rsync::buildArgv silently drops the
    // value for every SSH and Local job that inherits it (rsync main.c:1558
    // exits 1 for --contimeout on any non-daemon transfer). Warn here, at the
    // field, rather than on every job that happens to use the defaults.
    if (trim((string) ($config['global']['defaultRsyncOptions']['contimeout'] ?? '')) !== '') {
        $allWarnings[] = 'Global settings: the --contimeout option only applies to rsync daemon '
            . '(rsyncd) transport; rsync rejects it outright on SSH and Local transfers, so it is '
            . 'not sent for jobs on those transports.';
    }

    // A warning, not an error: the global block has no transport, and a
    // LOCAL job inheriting it runs fine (rsync exempts local copies).
    if (Job::protocolTooLowForAclsXattrs($config['global']['defaultRsyncOptions'])) {
        $allWarnings[] = 'Global settings: Preserve ACLs (-A) and Preserve extended attributes (-X) need '
            . 'rsync protocol 30 or higher, so SSH and rsync daemon jobs that use these defaults will '
            . 'fail; raise the --protocol value or turn those options off.';
    }

    // logDir (persistent log directory): validate/confine. A non-empty value that
    // fails the rules keeps the previous setting with a warning. Only when the
    // field is present, so a partial (Jobs-only) POST never wipes it.
    if (array_key_exists('logDir', $globalIn)) {
        $rawLogDir = is_string($globalIn['logDir']) ? trim($globalIn['logDir']) : '';
        $cleanLogDir = Config::sanitizeLogDir($rawLogDir);
        $refusal = $cleanLogDir !== '' ? Logger::logDirRefusal($cleanLogDir) : '';
        if ($rawLogDir !== '' && $cleanLogDir === '') {
            $allWarnings[] = 'Log directory not changed: it must be an absolute path under /mnt.';
        } elseif ($refusal !== '') {
            $allWarnings[] = 'Log directory not changed: ' . $refusal . ' The existing logging setting is kept.';
        } else {
            $config['global']['logDir'] = $cleanLogDir;
            $advice = $cleanLogDir !== '' ? Logger::logDirWarning($cleanLogDir) : '';
            if ($advice !== '') {
                $allWarnings[] = 'Log directory: ' . $advice;
            }
        }
    }

    // secretsDir (where credentials.json lives): validate/confine. Changing it
    // RELOCATES credentials.json so the file always follows the pointer (the load
    // path reads it from wherever this points). The move happens only at save
    // time, after every validation below has passed, and the new pointer is
    // committed only to match where the file actually ended up - see
    // ur_save_config_moving_secrets. Only when the field is present, so a partial
    // (Jobs-only) POST never wipes it.
    $secretsMove = null;
    if (array_key_exists('secretsDir', $globalIn)) {
        $oldSecretsDir   = Config::sanitizeSecretsDir($config['global']['secretsDir'] ?? '');
        $rawSecretsDir   = is_string($globalIn['secretsDir']) ? trim($globalIn['secretsDir']) : '';
        $cleanSecretsDir = Config::sanitizeSecretsDir($rawSecretsDir);
        $refusal         = ($cleanSecretsDir !== '' && $cleanSecretsDir !== $oldSecretsDir)
            ? Config::secretsDirRefusal($cleanSecretsDir) : '';
        if ($rawSecretsDir !== '' && $cleanSecretsDir === '') {
            // Non-empty but invalid: reject, keep the current location.
            $allWarnings[] = 'Secrets directory ignored: it must be an absolute path under /mnt '
                . '(e.g. /mnt/user/system/unraid.rsync). Credentials stay where they are.';
        } elseif ($refusal !== '') {
            $allWarnings[] = 'Secrets directory not changed: ' . $refusal . ' Credentials stay where they are.';
        } elseif ($cleanSecretsDir !== $oldSecretsDir) {
            $secretsMove = [$oldSecretsDir, $cleanSecretsDir];
        }
        $config['global']['secretsDir'] = $oldSecretsDir;
    }

    return $secretsMove;
}

/**
 * ur_action_save_config's body, run under Config::withLock so the load, the
 * revision check and the save cannot interleave with another save.
 */
function ur_save_config_locked(): void
{
    // Start from the on-disk config so we preserve schemaVersion and any keys
    // the form does not submit. If the existing config can't be loaded (corrupt
    // JSON, or a NEWER schema this build doesn't understand), we must NOT fall
    // back to defaults and save - that would silently destroy the user's data.
    // Refuse the save and let the UI surface the problem instead.
    try {
        $config = Config::load();
    } catch (Throwable $e) {
        sendError(
            'Existing configuration could not be read, so the save was refused to '
            . 'avoid overwriting it: ' . $e->getMessage(),
            409
        );
        return;
    }

    // A form rendered from an older config.json would silently undo whatever was
    // saved since (another tab, a deleteConnection). A client without the field
    // predates the check and is let through.
    $revision = Config::revision($config);
    if (array_key_exists('configRevision', $_POST)
        && filter_var($_POST['configRevision'], FILTER_VALIDATE_INT) !== $revision) {
        sendError(
            'Configuration changed since this page loaded; reload and reapply.',
            409,
            ['ok' => false, 'revision' => $revision]
        );
        return;
    }

    // The Jobs tab and the Global Settings tab are separate forms that each
    // submit only their own section. Update a section ONLY when its payload is
    // present, otherwise saving one tab would wipe the other.
    //
    // The Jobs form carries a hidden `jobs_present=1` sentinel so that an
    // intentional "clear all jobs" (the user deleted every card -> no jobs[]
    // fields) is distinguishable from "the Jobs tab wasn't submitted at all".
    // When the sentinel is set we rebuild the jobs list even if it's empty.
    $hasGlobal = isset($_POST['global']) && is_array($_POST['global']);
    $jobsSubmitted = isset($_POST['jobs']) && is_array($_POST['jobs']);
    $jobsSentinel  = !empty($_POST['jobs_present']);
    $hasJobs       = $jobsSubmitted || $jobsSentinel;

    if (!$hasGlobal && !$hasJobs) {
        sendError('Nothing to save: no jobs or global settings were submitted.', 400);
        return;
    }

    $allErrors   = [];
    $allWarnings = [];
    $secretsMove = null;

    // Global settings (the Global Settings tab) - only when sent.
    if ($hasGlobal) {
        $secretsMove = ur_apply_global_settings($config, $_POST['global'], $allErrors, $allWarnings);
    }

    // Jobs (the Jobs tab) - only rebuild the jobs list when it was submitted.
    // Bad global values must be rejected BEFORE the settings-only early return
    // below, which saves and answers 200 - collecting them into $allErrors is
    // not enough, because that array is only inspected further down the
    // jobs-carrying path.
    if (!empty($allErrors)) {
        sendError('Validation failed.', 422, [
            'errors'   => $allErrors,
            'warnings' => $allWarnings,
        ]);
        return;
    }

    if (!$hasJobs) {
        // Settings-only save: every job on "use global config" now runs with
        // these options, so re-validate the stored jobs against them.
        $credsForValidation = null;
        try {
            $credsForValidation = Credentials::load();
        } catch (Throwable $e) {
            $credsForValidation = null;
        }
        $jobCheck    = ur_validate_jobs($config['jobs'] ?? [], $config['global'], $credsForValidation);
        $allWarnings = array_merge($allWarnings, $jobCheck['warnings']);
        if (!empty($jobCheck['errors'])) {
            sendError('Validation failed.', 422, [
                'errors'   => $jobCheck['errors'],
                'warnings' => $allWarnings,
            ]);
            return;
        }
        try {
            $revision = ur_save_config_moving_secrets($config, $secretsMove, $allWarnings);
        } catch (Throwable $e) {
            sendError('Failed to save configuration: ' . $e->getMessage(), 500);
            return;
        }
        sendResponse([
            'ok'          => true,
            'message'     => 'Configuration saved.',
            'warnings'    => $allWarnings,
            'jobs'        => count($config['jobs'] ?? []),
            'revision'    => $revision,
            'credentials' => Credentials::location(),
        ], 200);
        return;
    }

    // $rawJobs is conditional: an explicit clear-all (sentinel set, no jobs[])
    // yields an empty array cleanly without a notice.
    $rawJobs    = $jobsSubmitted ? array_values($_POST['jobs']) : []; // re-key sparse/assoc arrays
    $normalized = [];
    $seenIds    = [];

    // Load credentials once so Job::validate can confirm an SSH job's selected
    // Connection actually exists (server-side source of truth). A read error
    // here is non-fatal: we fall back to the cheap "connection must be non-empty"
    // rule (passing null) rather than failing the whole save.
    $credsForValidation = null;
    try {
        $credsForValidation = Credentials::load();
    } catch (Throwable $e) {
        $credsForValidation = null;
    }

    $storedById = [];
    foreach ($config['jobs'] as $stored) {
        if (is_array($stored)) {
            $storedById[(string) ($stored['id'] ?? '')] = $stored;
        }
    }
    // Leftover logs are looked for where THIS save puts them, not where the
    // request was dispatched with (a post may change global.logDir too).
    $savedLogDir = Config::sanitizeLogDir($config['global']['logDir'] ?? '');
    $logsDir     = $savedLogDir !== '' ? rtrim($savedLogDir, '/') : Logger::base() . '/logs';

    foreach ($rawJobs as $rawJob) {
        if (!is_array($rawJob)) {
            continue;
        }
        // The Jobs form always posts `snapshot`; a post without it comes from a
        // tab opened before snapshot mode existed, and must not silently turn a
        // stored snapshot job into a mirror. A posted key, even with enabled
        // off, is the user's intent.
        // Only an id posted back exactly as stored names that job: a padded or
        // tampered copy (" j-x ", "j-x\n") is a new row, never the stored one.
        $posted = is_scalar($rawJob['id'] ?? null) ? (string) $rawJob['id'] : '';
        $rawId  = ($posted !== '' && ur_safe_job_id($posted) === $posted) ? $posted : '';
        $stored = $rawId !== '' ? ($storedById[$rawId] ?? null) : null;
        if ($stored !== null && !array_key_exists('snapshot', $rawJob) && isset($stored['snapshot'])) {
            $rawJob['snapshot'] = $stored['snapshot'];
            $rawPairs = is_array($rawJob['pairs'] ?? null) ? $rawJob['pairs'] : [];
            if (array_filter($rawPairs, static fn($p) => is_array($p) && array_key_exists('sub', $p)) === []) {
                $posted = Job::normalizePairs($rawPairs);
                if (array_column($posted, 'local') !== array_column($stored['pairs'], 'local')) {
                    $name = is_scalar($rawJob['name'] ?? null) && trim((string) $rawJob['name']) !== ''
                        ? trim((string) $rawJob['name'])
                        : (string) $stored['name'];
                    $msg = "Job \"$name\": this Jobs page is out of date; reload it before changing the pairs of a snapshot job.";
                    sendError($msg, 422, ['errors' => [$msg], 'warnings' => $allWarnings]);
                    return;
                }
                foreach ($stored['pairs'] as $k => $p) {
                    $posted[$k] += array_intersect_key($p, ['sub' => true, 'seed' => true]);
                }
                $rawJob['pairs'] = $posted;
            }
        }
        $job = Job::normalize($rawJob);

        // A stored job posted once keeps its id whatever is on disk (cron lines,
        // summary and History hang off it); every other row is NEW: it must not
        // take an id a stored job holds (whatever the posted order) nor one a
        // removed job left a summary, History, in-flight record or logs under,
        // or it would show that job's last result before ever running (DI-20).
        // Duplicates take the -2/-3 suffix, bounded so ur_safe_job_id accepts it.
        $id = $job['id'];
        if ($stored === null || $id !== $rawId || isset($seenIds[$id])) {
            $baseId = substr($id, 0, 128);
            $id     = $baseId;
            $suffix = 1;
            while (isset($seenIds[$id]) || isset($storedById[$id]) || ur_job_id_has_leftovers($id, $logsDir)) {
                $sfx = '-' . (++$suffix);
                $id  = substr($baseId, 0, 128 - strlen($sfx)) . $sfx;
            }
        }
        $job['id'] = $id;
        $seenIds[$id] = true;
        $normalized[] = $job;
    }

    $jobCheck    = ur_validate_jobs($normalized, $config['global'], $credsForValidation);
    $allErrors   = array_merge($allErrors, $jobCheck['errors']);
    $allWarnings = array_merge($allWarnings, $jobCheck['warnings']);

    if (!empty($allErrors)) {
        sendError('Validation failed.', 422, [
            'errors'   => $allErrors,
            'warnings' => $allWarnings,
        ]);
        return;
    }

    $config['jobs'] = $normalized;

    try {
        $revision = ur_save_config_moving_secrets($config, $secretsMove, $allWarnings);
    } catch (Throwable $e) {
        sendError('Failed to save configuration: ' . $e->getMessage(), 500);
        return;
    }

    // NOTE: removing a job deliberately does NOT delete its persistent history.
    // History is allowed to pile up so a job's past executions remain inspectable
    // (and re-attach automatically if a same-named job is re-created, since job
    // ids are stable name slugs). Per-job growth is still bounded by the
    // retention prune in Runner. History is never deleted by the plugin;
    // uninstall removes the whole /boot plugin dir, history included.

    // Re-sync the live crontab to the just-saved jobs (per-job schedules /
    // enabled state). Best-effort: the save already succeeded, so a cron-sync
    // failure becomes a non-fatal warning rather than a failed save. Pass the
    // in-hand config so apply() schedules exactly what we persisted.
    $cron = ur_resync_cron($config);
    if (empty($cron['ok'])) {
        $allWarnings[] = 'Jobs were saved, but updating the schedule failed: '
            . (string) ($cron['error'] ?? ('update_cron exit ' . ($cron['updateCronCode'] ?? -1)))
            . '. Schedules will be re-applied on the next array start.';
    }

    sendResponse([
        'ok'          => true,
        'message'     => 'Configuration saved.',
        'warnings'    => $allWarnings,
        'jobs'        => count($normalized),
        'revision'    => $revision,
        'credentials' => Credentials::location(),
    ], 200);
}

// =====================================================================
// Credentials actions
// =====================================================================

/**
 * Run a credentials load-modify-save action under Credentials::withLock,
 * re-reading the secretsDir pointer once the lock is held: the dispatcher
 * resolved it before, and a saveConfig holding the lock may have moved
 * credentials.json since - a write to the old path would start a second file.
 */
function ur_with_credentials_lock(callable $action): void
{
    try {
        Credentials::withLock(static function () use ($action): void {
            Credentials::refreshSecretsDir();
            $action();
        });
    } catch (CredentialStorageUnavailable $e) {
        sendError($e->getMessage(), 409);
    }
}

/**
 * Normalise a raw key submission ($_POST['keys'][i]) into the stored shape.
 * The privateKey/publicKey/fingerprint are NEVER taken from the browser on a
 * plain save - they're set only via generateKey / importKey and preserved here
 * from the existing on-disk key (matched by id). The save form carries only id
 * + name (rename), so a save can never inject or alter key material.
 *
 * @param array<string,mixed> $raw       one raw key row from the form
 * @param array<string,mixed> $existing  the loaded credentials structure (to
 *                                        preserve secret material by id)
 * @return array<string,mixed>
 */
function ur_normalize_key_for_save(array $raw, array $existing): array
{
    $key  = Credentials::defaultKey();
    $id   = isset($raw['id']) ? trim((string) $raw['id']) : '';
    $name = isset($raw['name']) ? trim((string) $raw['name']) : '';

    // Preserve existing secret material; the save form only carries id + name.
    if ($id !== '') {
        $prev = Credentials::findKey($existing, $id);
        if ($prev !== null) {
            $key['privateKey']  = (string) ($prev['privateKey'] ?? '');
            $key['publicKey']   = (string) ($prev['publicKey'] ?? '');
            $key['fingerprint'] = (string) ($prev['fingerprint'] ?? '');
        }
    }

    $key['id']   = $id;
    $key['name'] = $name;
    return $key;
}

/**
 * Normalise a raw connection submission into the stored shape. The password is
 * special: an empty submitted password PRESERVES the existing stored
 * (obfuscated) password rather than clearing it (so editing other fields
 * doesn't wipe a set password); a non-empty submitted password is obfuscated
 * and replaces it. Switching auth away from PASSWORD clears the stored password
 * - except on a DAEMON connection, where the same field holds the rsyncd module
 * secret and the (hidden) auth method has nothing to say about it. Changing the
 * TRANSPORT also clears it: a secret typed for one protocol is never carried
 * over to the other.
 *
 * @param array<string,mixed> $raw      one raw connection row
 * @param array<string,mixed> $existing loaded credentials structure
 * @return array<string,mixed>
 */
function ur_normalize_connection_for_save(array $raw, array $existing): array
{
    // Resolve the PREVIOUSLY STORED record BEFORE the merge: the transport
    // default has to come from it, not from a bare 'SSH'. A Connections tab
    // left open across the upgrade has no Transport control, so its POST omits
    // the field entirely - and defaulting an absent field to SSH would not just
    // reset the port, it would flip the password predicate below and DESTROY
    // the stored module secret. An absent field means "unchanged", never "SSH".
    $id            = trim((string) ($raw['id'] ?? ''));
    $prev          = ($id !== '') ? Credentials::findConnection($existing, $id) : null;
    $submittedPass = isset($raw['password']) ? (string) $raw['password'] : '';

    $conn = Credentials::mergeConnection([
        'id'             => isset($raw['id'])             ? (string) $raw['id']             : '',
        'name'           => isset($raw['name'])           ? (string) $raw['name']           : '',
        'transport'      => isset($raw['transport'])      ? (string) $raw['transport']      : (string) ($prev['transport'] ?? 'SSH'),
        'host'           => isset($raw['host'])           ? (string) $raw['host']           : '',
        // '' rather than a literal 22: mergeConnection derives the port default
        // from the RESOLVED transport (22 for SSH, 873 for DAEMON) and treats an
        // out-of-range value as "use the default", which '' is. A hard-coded 22
        // here would silently pin every new daemon connection to the SSH port.
        // An ABSENT field is restored from $prev just below the merge, where the
        // resolved transport is known.
        'port'           => isset($raw['port'])           ? (string) $raw['port']           : '',
        'username'       => isset($raw['username'])       ? (string) $raw['username']       : '',
        // New connections default to KEYFILE (the common Unraid case); an
        // explicit submitted value always wins.
        'authMethod'     => isset($raw['authMethod'])     ? (string) $raw['authMethod']     : 'KEYFILE',
        'keyId'          => isset($raw['keyId'])          ? (string) $raw['keyId']          : '',
        'keyFilePath'    => isset($raw['keyFilePath'])    ? (string) $raw['keyFilePath']    : '',
        'remoteHostKey'  => isset($raw['remoteHostKey'])  ? (string) $raw['remoteHostKey']  : '',
        'strictHostKey'  => isset($raw['strictHostKey'])  ? (string) $raw['strictHostKey']  : 'accept-new',
        'connectTimeout' => isset($raw['connectTimeout']) ? (string) $raw['connectTimeout'] : 10,
        // Absent means unchanged, like transport: a tab opened before the
        // checkbox existed does not post it.
        'useSudo'        => isset($raw['useSudo'])        ? Job::toBool($raw['useSudo'])    : (($prev['useSudo'] ?? null) === true),
        // password handled below
    ]);

    // An ABSENT port means "unchanged", exactly like transport above - but only
    // while the transport is unchanged too: a stored 22 belonged to the SSH
    // connection this card used to be, so on a flip the merged, transport-correct
    // default (873) is the right answer. Without the first half a stale-tab POST
    // would silently reset a deliberate custom daemon port (say 8730) to 873.
    if (!isset($raw['port']) && $prev !== null
        && strtoupper(trim((string) ($prev['transport'] ?? 'SSH'))) === $conn['transport']) {
        $prevPort = (int) ($prev['port'] ?? 0);
        if ($prevPort >= 1 && $prevPort <= 65535) {
            $conn['port'] = $prevPort;
        }
    }

    if ($conn['transport'] !== 'DAEMON' && $conn['authMethod'] !== 'PASSWORD') {
        // KEY auth: never carry a password. A DAEMON connection is exempt: its
        // auth-method select is hidden on the card and still POSTs whatever it
        // last held (display:none does not suppress submission), so gating the
        // module secret on it would throw away the secret of every daemon
        // connection whose card was first created as KEYFILE.
        $conn['password'] = '';
    } elseif ($submittedPass !== '') {
        // New/changed password -> obfuscate and store.
        $conn['password'] = Credentials::obfuscate($submittedPass);
    } elseif ($prev !== null && strtoupper(trim((string) ($prev['transport'] ?? 'SSH'))) === $conn['transport']) {
        // Empty submission -> preserve the existing stored (obfuscated) value,
        // but ONLY while the transport is unchanged. A secret is scoped to the
        // protocol it was typed for: the auth <select> is hidden (not disabled)
        // on a daemon card, so it keeps posting PASSWORD, and without this arm a
        // DAEMON -> SSH flip would carry the rsyncd MODULE SECRET over as the
        // SSH account password and offer it to sshd on the next run - and an SSH
        // -> DAEMON flip would send the account password to the daemon. Falls
        // through to '' below, which is also the only way to blank a stored
        // module secret through the UI (flip away, apply, flip back).
        $conn['password'] = (string) ($prev['password'] ?? '');
    } else {
        $conn['password'] = '';
    }

    // Clear the auth fields that don't belong to the selected method, so a
    // connection never carries stale credentials from a previous auth choice
    // (e.g. a leftover keyId after switching to KEYFILE). The active method's
    // field is kept as submitted; validation checks it.
    if ($conn['authMethod'] !== 'KEY') {
        $conn['keyId'] = '';
    }
    if ($conn['authMethod'] !== 'KEYFILE') {
        // mergeConnection() backfills an empty keyFilePath to the default; for a
        // non-KEYFILE connection we store it empty so the on-disk record reflects
        // that no key file is in use.
        $conn['keyFilePath'] = '';
    }
    if ($prev !== null && $conn['transport'] !== 'DAEMON') {
        $old = Credentials::mergeConnection($prev);
        // A textarea posts CRLF, so "unchanged" cannot mean byte-equal.
        $norm      = static fn(string $k): string => (string) preg_replace('/\R/', "\n", trim($k));
        $oldPin    = $norm($old['remoteHostKey']);
        $submitted = $norm($conn['remoteHostKey']);
        if ($conn['host'] === $old['host'] && $conn['port'] === $old['port']) {
            // A tab opened before a run pinned the host key on first use posts the
            // field empty; that must not wipe the pin while it still belongs to the same host.
            if ($submitted === '' && $oldPin !== '') {
                $conn['remoteHostKey'] = $old['remoteHostKey'];
            }
        } elseif ($oldPin !== '' && ($submitted === '' || $submitted === $oldPin)) {
            // The old pin never matches the new endpoint's known_hosts line, so
            // accept-new would treat every run as first contact and take ANY key.
            $conn['remoteHostKey'] = '';
            try {
                Logger::event('', 'credentials', 'Connection ' . Util::safeFileId($conn['id'])
                    . ': the host or port changed, so its pinned host key was cleared (with accept-new,'
                    . ' the next run or Test connection pins the new one).');
            } catch (Throwable $e) {
            }
        }
    }
    // Explicit "Clear pin": the only way to drop a pin through the UI, since a
    // blank field keeps it (above).
    if (!empty($raw['clearHostKey']) && trim((string) $conn['remoteHostKey']) !== '') {
        $conn['remoteHostKey'] = '';
        try {
            Logger::event('', 'credentials', 'Connection ' . Util::safeFileId($conn['id'])
                . ': its pinned host key was cleared on request.');
        } catch (Throwable $e) {
        }
    }
    if ($conn['transport'] === 'DAEMON') {
        // Same display:none-still-submits problem as the password above: a card
        // switched to DAEMON still posts whatever the hidden SSH controls held.
        // remoteHostKey in particular is cleared by nothing else, ever, so a
        // stale pinned SSH host key would sit on a daemon record forever.
        $conn['keyId']         = '';
        $conn['keyFilePath']   = '';
        $conn['remoteHostKey'] = '';
    }

    return $conn;
}

/**
 * saveCredentials' keys section: apply the posted renames onto the stored keys
 * by id, keep every key the POST omitted, append new named rows, and validate
 * the names across the result (errors appended to $errors).
 *
 * @param array<string,mixed>     $creds
 * @param array<int,mixed>        $rawKeys the posted key rows, re-keyed
 * @param array<int,string>       $errors
 * @return array<int,array<string,mixed>> the resulting keys
 */
function ur_merge_keys(array $creds, array $rawKeys, array &$errors): array
{

    // Index the submitted rows by their (existing) id.
    $submittedById = [];
    $appended      = [];
    foreach ($rawKeys as $rawKey) {
        if (!is_array($rawKey)) {
            continue;
        }
        $key = ur_normalize_key_for_save($rawKey, $creds);
        if ($key['id'] !== '') {
            $submittedById[$key['id']] = $key;     // an edit of an existing key
        } elseif ($key['name'] !== '') {
            $appended[] = $key;                     // a brand-new key row
        }
        // (no id AND no name -> empty template row, ignored)
    }

    // Start from the existing keys, applying any submitted rename; keep keys
    // that weren't submitted untouched (no delete-by-omission).
    $resultKeys = [];
    foreach ($creds['keys'] as $existing) {
        $eid = (string) ($existing['id'] ?? '');
        if ($eid !== '' && isset($submittedById[$eid])) {
            // Preserve secret material (ur_normalize_key_for_save already
            // copied it by id) and apply the new name.
            $resultKeys[] = $submittedById[$eid];
        } else {
            $resultKeys[] = Credentials::mergeKey(is_array($existing) ? $existing : []);
        }
    }
    // Append genuinely-new key rows (rare via this form; keys are normally
    // created through generate/import).
    foreach ($appended as $key) {
        if ($key['id'] === '') {
            $key['id'] = Credentials::generateId(
                $key['name'],
                'k-',
                array_column($resultKeys, 'id')
            );
        }
        $resultKeys[] = $key;
    }

    // Validate names (uniqueness across the whole resulting set). Each key
    // is checked against the names already seen, so a key is never compared
    // against itself and a genuine duplicate is reported once.
    $names = [];
    foreach ($resultKeys as $key) {
        $res = Credentials::validateKey($key, $names);
        foreach ($res['errors'] as $e) {
            $errors[] = 'Key "' . ($key['name'] !== '' ? $key['name'] : $key['id']) . '": ' . $e;
        }
        $names[] = $key['name'];
    }

    return $resultKeys;
}

/**
 * saveCredentials' connections section: apply the posted edits onto the stored
 * connections by id, keep every connection the POST omitted, append new
 * non-empty cards with fresh ids, and validate the result against $creds' keys
 * (errors appended to $errors). Every id the POST edited or added lands in
 * $touchedIds.
 *
 * @param array<string,mixed> $creds
 * @param array<int,mixed>    $rawConns   the posted connection rows, re-keyed
 * @param array<int,string>   $errors
 * @param array<bool>         $touchedIds
 * @return array<int,array<string,mixed>> the resulting connections
 */
function ur_merge_connections(array $creds, array $rawConns, array &$errors, array &$touchedIds): array
{

    $submittedById = [];
    $appended      = [];
    foreach ($rawConns as $rawConn) {
        if (!is_array($rawConn)) {
            continue;
        }
        $conn = ur_normalize_connection_for_save($rawConn, $creds);
        $hasContent = !($conn['name'] === '' && $conn['host'] === '' && $conn['username'] === '');

        if ($conn['id'] !== '') {
            // An edit of an existing connection. Even if all visible fields
            // were cleared we keep it as an (invalid) edit so validation
            // surfaces the problem - we never silently drop a row that
            // carries an id (that path is deleteConnection's job).
            $submittedById[$conn['id']] = $conn;
            $touchedIds[$conn['id']]    = true;
        } elseif ($hasContent) {
            $appended[] = $conn;                    // a brand-new connection
        }
        // (no id AND empty -> blank template card, ignored)
    }

    // Apply edits onto existing connections; preserve omitted ones.
    $resultConns = [];
    foreach ($creds['connections'] as $existing) {
        $eid = (string) ($existing['id'] ?? '');
        if ($eid !== '' && isset($submittedById[$eid])) {
            $resultConns[] = $submittedById[$eid];
        } else {
            $resultConns[] = Credentials::mergeConnection(is_array($existing) ? $existing : []);
        }
    }
    // Append new connections, assigning unique ids.
    foreach ($appended as $conn) {
        $conn['id'] = Credentials::generateId(
            $conn['name'],
            'c-',
            array_column($resultConns, 'id')
        );
        $touchedIds[$conn['id']] = true;
        $resultConns[]           = $conn;
    }

    // Validate the whole resulting set (KEY connections' keyId is checked
    // against the keys we're about to save).
    foreach ($resultConns as $i => $conn) {
        $res   = Credentials::validateConnection($conn, $creds);
        $label = $conn['name'] !== '' ? $conn['name'] : ($conn['id'] !== '' ? $conn['id'] : ('#' . ($i + 1)));
        foreach ($res['errors'] as $e) {
            $errors[] = 'Connection "' . $label . '": ' . $e;
        }
    }

    return $resultConns;
}

/**
 * POST saveCredentials: rebuild keys and/or connections from the submission and
 * persist. Section-aware (like saveConfig): the Keys form and the Connections
 * form each submit only their own section with a *_present sentinel, so saving
 * one never wipes the other. Refuses (409) when the existing credentials.json
 * can't be read, to avoid clobbering a recoverable secrets file.
 */
function ur_action_save_credentials(): void
{
    ur_with_credentials_lock('ur_save_credentials_locked');
}

function ur_save_credentials_locked(): void
{
    try {
        $creds = Credentials::load();
    } catch (Throwable $e) {
        sendError(
            'Existing credentials could not be read, so the save was refused to '
            . 'avoid overwriting them: ' . $e->getMessage(),
            409
        );
        return;
    }

    $keysSubmitted  = isset($_POST['keys']) && is_array($_POST['keys']);
    $keysSentinel   = !empty($_POST['keys_present']);
    $hasKeys        = $keysSubmitted || $keysSentinel;

    $connsSubmitted = isset($_POST['connections']) && is_array($_POST['connections']);
    $connsSentinel  = !empty($_POST['connections_present']);
    $hasConns       = $connsSubmitted || $connsSentinel;

    if (!$hasKeys && !$hasConns) {
        sendError('Nothing to save: no keys or connections were submitted.', 400);
        return;
    }

    $errors = [];

    // IMPORTANT: saveCredentials is UPDATE-AND-APPEND ONLY. It never deletes a
    // key or connection by omission - deletion goes EXCLUSIVELY through the
    // deleteKey / deleteConnection actions, which enforce referential integrity
    // (usedBy block on keys; disable dependent jobs on connections). A submitted
    // row with a known id UPDATES that entry; a row with no id and some content
    // APPENDS a new entry; any existing entry NOT present in the submission is
    // PRESERVED. This stops a cleared field (or a malformed/partial POST) from
    // silently orphaning jobs or leaving connections pointing at a missing key.

    // --- keys (rename existing by id; preserve omitted; append new) ---
    if ($hasKeys) {
        $creds['keys'] = ur_merge_keys($creds, $keysSubmitted ? array_values($_POST['keys']) : [], $errors);
    }

    // Snapshot the PRE-SAVE connections before the block below overwrites
    // $creds['connections']: the post-save warning loop needs the old transport
    // of each connection to spot a transport change, and after the overwrite it
    // is unrecoverable.
    $prevConns = (isset($creds['connections']) && is_array($creds['connections'])) ? $creds['connections'] : [];

    // Ids of the connections THIS request actually submitted (edited or added).
    // The post-save warning loop is scoped to them: a keys-only save, or a
    // connections save that omitted a card, must not lecture the user about a
    // record it never touched.
    $touchedIds = [];

    // --- connections (update existing by id; preserve omitted; append new) ---
    if ($hasConns) {
        $creds['connections'] = ur_merge_connections($creds, $connsSubmitted ? array_values($_POST['connections']) : [], $errors, $touchedIds);
    }

    if (!empty($errors)) {
        sendError('Validation failed.', 422, ['errors' => $errors]);
        return;
    }

    try {
        Credentials::save($creds);
    } catch (Throwable $e) {
        sendError('Failed to save credentials: ' . $e->getMessage(), 500);
        return;
    }

    // Warn (without failing the save) about an SSH connection pointed at the
    // rsync DAEMON - the single most confusing way to misconfigure this plugin,
    // since the daemon accepts the TCP connection and then closes it, which
    // surfaces much later as an opaque "not running SSH" error - and, now that
    // DAEMON is a real transport, about the reverse mistake too.
    $warnings = [];

    // Needed only to NAME the jobs that reference a connection whose transport
    // just changed. An unreadable config must never fail a save that has already
    // been written, so it degrades to "no dependents named".
    $cfgForDeps = null;
    try {
        $cfgForDeps = Config::load();
    } catch (Throwable $e) {
        $cfgForDeps = null;
    }

    foreach ($creds['connections'] as $c) {
        // Only warn about what this request submitted. Without this a keys-only
        // save (renaming an SSH key, no connections in the POST at all) would
        // emit the unencrypted-protocol warning for every stored daemon
        // connection, none of which the user was looking at.
        if (!isset($touchedIds[(string) ($c['id'] ?? '')])) {
            continue;
        }

        $label         = trim((string) ($c['name'] ?? '')) !== '' ? (string) $c['name'] : (string) ($c['host'] ?? '');
        $connTransport = (string) ($c['transport'] ?? 'SSH');

        $note = Credentials::rsyncDaemonNote(
            (int) ($c['port'] ?? 0),
            (string) ($c['host'] ?? ''),
            $connTransport
        );
        if ($note !== '') {
            $warnings[] = ($label !== '' ? $label . ': ' : '') . $note;
        }

        if ($connTransport === 'DAEMON') {
            // The digest is NEGOTIATED, not fixed: authenticate.c:76/:90 hash with
            // valid_auth_checksums.negotiated_nni after negotiate_daemon_auth()
            // (:242/:355), so MD4 is the floor for an old peer, not the ceiling.
            // Saying "weak MD4" flatly would be a false claim about rsync; the
            // load-bearing half is that the payload is in clear either way.
            $warnings[] = ($label !== '' ? $label . ': ' : '')
                . 'The rsync daemon protocol is not encrypted. Only a challenge/response (MD4 with old peers) '
                . 'protects the module secret, and file names and file contents travel in clear. Use SSH '
                . 'transport on any untrusted network.';
        }

        // A connection's transport is a referential constraint on the jobs that
        // reference it (Job::validate cross-checks the pair), but saveCredentials
        // never re-validates jobs - unlike deleteConnection, which disables
        // dependents. Warn, never 422: the save already succeeded and the user
        // may be mid-migration.
        $prev = Credentials::findConnection(['connections' => $prevConns], (string) ($c['id'] ?? ''));
        if ($prev !== null && strtoupper(trim((string) ($prev['transport'] ?? 'SSH'))) !== $connTransport) {
            // ur_normalize_connection_for_save refuses to carry a stored secret
            // across a transport change. Say so, or the drop is silent.
            if ((string) ($prev['password'] ?? '') !== '' && (string) ($c['password'] ?? '') === '') {
                $warnings[] = ($label !== '' ? $label . ': ' : '')
                    . 'The transport changed, so the previously stored password / module secret was cleared: '
                    . 'a secret typed for one protocol is never reused for the other. Type a new one if this '
                    . 'Connection needs it.';
            }
            $deps  = Credentials::usedBy($creds, 'connection', (string) ($c['id'] ?? ''), $cfgForDeps);
            $names = array_map(static fn($j) => (string) $j['name'], $deps['jobs'] ?? []);
            if ($names !== []) {
                $warnings[] = ($label !== '' ? $label . ': ' : '') . sprintf(
                    'Transport changed to %s. These jobs still reference this Connection and will fail until '
                    . 'their own Transport matches: %s.',
                    $connTransport,
                    implode(', ', $names)
                );
            }
        }
    }

    sendResponse([
        'ok'          => true,
        'message'     => 'Credentials saved.',
        'warnings'    => $warnings,
        'keys'        => count($creds['keys']),
        'connections' => count($creds['connections']),
    ], 200);
}

/**
 * Answer 422 and return true when $name is already a key's name (case-insensitive).
 *
 * @param array<string,mixed> $creds
 */
function ur_key_name_taken(array $creds, string $name): bool
{
    $existingNames = array_map(static fn($k) => strtolower(trim((string) ($k['name'] ?? ''))), $creds['keys']);
    if (in_array(strtolower($name), $existingNames, true)) {
        sendError('A key named "' . $name . '" already exists; names must be unique.', 422);
        return true;
    }
    return false;
}

/**
 * Append a generated or imported key to $creds, save, and answer with the
 * non-secret material only (never the private key).
 *
 * @param array<string,mixed> $creds
 * @param array<string,mixed> $material KeyTools::generate / import's result
 * @param string              $verb     'generated' | 'imported'
 * @param array<string,mixed> $extra    appended to the response
 */
function ur_store_new_key(array $creds, string $name, array $material, string $verb, array $extra = []): void
{
    $id = Credentials::generateId($name, 'k-', array_column($creds['keys'], 'id'));
    $creds['keys'][] = [
        'id'          => $id,
        'name'        => $name,
        'privateKey'  => (string) $material['privateKey'],
        'publicKey'   => (string) $material['publicKey'],
        'fingerprint' => (string) $material['fingerprint'],
    ];

    try {
        Credentials::save($creds);
    } catch (Throwable $e) {
        sendError("Failed to save the $verb key: " . $e->getMessage(), 500);
        return;
    }

    sendResponse([
        'ok'          => true,
        'message'     => 'Key ' . $verb . '.',
        'id'          => $id,
        'name'        => $name,
        'publicKey'   => (string) $material['publicKey'],
        'fingerprint' => (string) $material['fingerprint'],
    ] + $extra, 200);
}

/**
 * POST generateKey: ssh-keygen a new key pair, store it, and return the
 * fingerprint + public key (NEVER the private key). The new key is appended to
 * credentials.json so a subsequent connection can reference it immediately.
 */
function ur_action_generate_key(): void
{
    ur_with_credentials_lock('ur_generate_key_locked');
}

function ur_generate_key_locked(): void
{
    try {
        $creds = Credentials::load();
    } catch (Throwable $e) {
        sendError('Existing credentials could not be read: ' . $e->getMessage(), 409);
        return;
    }

    $name = isset($_POST['name']) ? trim((string) $_POST['name']) : '';
    $type = isset($_POST['type']) ? strtolower(trim((string) $_POST['type'])) : 'ed25519';
    if ($name === '') {
        sendError('A key name is required.', 422);
        return;
    }
    // An unsupported key type is CLIENT input -> 422, not a server error.
    if (!in_array($type, KeyTools::KEY_TYPES, true)) {
        sendError('Unsupported key type: ' . $type . '. Choose ed25519 or rsa.', 422);
        return;
    }
    if (ur_key_name_taken($creds, $name)) {
        return;
    }

    $gen = KeyTools::generate($type, $name);
    if (empty($gen['ok'])) {
        // The type is already validated above, so any failure here is a genuine
        // runtime error (ssh-keygen missing / failed) -> 500.
        sendError((string) ($gen['error'] ?? 'Key generation failed.'), 500);
        return;
    }

    ur_store_new_key($creds, $name, $gen, 'generated');
}

/**
 * POST importKey: import a pasted private and/or public key. Derives/validates
 * the public key + fingerprint, stores it, and returns only the non-secret
 * material.
 */
function ur_action_import_key(): void
{
    ur_with_credentials_lock('ur_import_key_locked');
}

function ur_import_key_locked(): void
{
    try {
        $creds = Credentials::load();
    } catch (Throwable $e) {
        sendError('Existing credentials could not be read: ' . $e->getMessage(), 409);
        return;
    }

    $name    = isset($_POST['name']) ? trim((string) $_POST['name']) : '';
    $private = isset($_POST['privateKey']) ? (string) $_POST['privateKey'] : '';
    $public  = isset($_POST['publicKey']) ? (string) $_POST['publicKey'] : '';
    if ($name === '') {
        sendError('A key name is required.', 422);
        return;
    }
    if (ur_key_name_taken($creds, $name)) {
        return;
    }

    $imp = KeyTools::import($private, $public);
    if (empty($imp['ok'])) {
        sendError((string) ($imp['error'] ?? 'Key import failed.'), 422);
        return;
    }

    // A pasted public-key-only import has no private material to run with.
    ur_store_new_key($creds, $name, $imp, 'imported', ['hasPrivate' => trim((string) $imp['privateKey']) !== '']);
}

/**
 * POST deleteKey: delete a key by id. BLOCKED (409) when any connection
 * references it - the response lists the dependent connection names so the user
 * can repoint/remove them first.
 */
function ur_action_delete_key(): void
{
    ur_with_credentials_lock('ur_delete_key_locked');
}

function ur_delete_key_locked(): void
{
    try {
        $creds = Credentials::load();
    } catch (Throwable $e) {
        sendError('Existing credentials could not be read: ' . $e->getMessage(), 409);
        return;
    }

    $id = isset($_POST['id']) ? trim((string) $_POST['id']) : '';
    if ($id === '') {
        sendError('A key id is required.', 422);
        return;
    }
    if (Credentials::findKey($creds, $id) === null) {
        sendError('Key not found.', 404);
        return;
    }

    $used = Credentials::usedBy($creds, 'key', $id);
    $deps = $used['connections'] ?? [];
    if (!empty($deps)) {
        $names = array_map(static fn($c) => (string) $c['name'], $deps);
        sendError(
            'This key is in use and cannot be deleted. Repoint or remove these connections first: '
            . implode(', ', $names) . '.',
            409,
            ['usedBy' => $deps]
        );
        return;
    }

    $creds['keys'] = array_values(array_filter(
        $creds['keys'],
        static fn($k) => (string) ($k['id'] ?? '') !== $id
    ));

    try {
        Credentials::save($creds);
    } catch (Throwable $e) {
        sendError('Failed to delete the key: ' . $e->getMessage(), 500);
        return;
    }

    sendResponse(['ok' => true, 'message' => 'Key deleted.'], 200);
}

/**
 * POST deleteConnection: delete a connection by id. Jobs in config.json that
 * reference it are DISABLED (enabled=false) rather than left silently broken;
 * the response reports which jobs were disabled.
 */
function ur_action_delete_connection(): void
{
    // Writes both files: config lock first, as saveConfig takes them.
    Config::withLock(static fn() => ur_with_credentials_lock('ur_delete_connection_locked'));
}

function ur_delete_connection_locked(): void
{
    try {
        $creds = Credentials::load();
    } catch (Throwable $e) {
        sendError('Existing credentials could not be read: ' . $e->getMessage(), 409);
        return;
    }

    $id = isset($_POST['id']) ? trim((string) $_POST['id']) : '';
    if ($id === '') {
        sendError('A connection id is required.', 422);
        return;
    }
    if (Credentials::findConnection($creds, $id) === null) {
        sendError('Connection not found.', 404);
        return;
    }

    // Load config to find + disable dependent jobs. If config can't be read we
    // refuse, so we don't delete the connection while leaving the dependency
    // state unknown.
    try {
        $config = Config::load();
    } catch (Throwable $e) {
        sendError('Configuration could not be read, so the connection was not deleted: ' . $e->getMessage(), 409);
        return;
    }

    $disabled = [];
    if (isset($config['jobs']) && is_array($config['jobs'])) {
        foreach ($config['jobs'] as $idx => $job) {
            if (is_array($job) && (string) ($job['connectionId'] ?? '') === $id && !empty($job['enabled'])) {
                $config['jobs'][$idx]['enabled'] = false;
                $disabled[] = (string) ($job['name'] ?? $job['id'] ?? '');
            }
        }
    }

    // Remove the connection.
    $creds['connections'] = array_values(array_filter(
        $creds['connections'],
        static fn($c) => (string) ($c['id'] ?? '') !== $id
    ));

    // Persist config first (disabling jobs), then credentials. If disabling
    // jobs is a no-op, skip the config write.
    try {
        if (!empty($disabled)) {
            Config::save($config);
        }
        Credentials::save($creds);
    } catch (Throwable $e) {
        sendError('Failed to delete the connection: ' . $e->getMessage(), 500);
        return;
    }

    // If we disabled any jobs, their schedules must drop out of the live
    // crontab. Re-sync from the mutated config (best-effort; non-fatal).
    $cronWarning = '';
    if (!empty($disabled)) {
        $cron = ur_resync_cron($config);
        if (empty($cron['ok'])) {
            $cronWarning = ' Note: updating the schedule failed; it will be re-applied on the next array start.';
        }
    }

    $msg = 'Connection deleted.';
    if (!empty($disabled)) {
        $msg .= ' Disabled ' . count($disabled) . ' dependent job(s): ' . implode(', ', $disabled) . '.';
    }
    $msg .= $cronWarning;
    sendResponse([
        'ok'             => true,
        'message'        => $msg,
        'disabledJobs'   => $disabled,
    ], 200);
}

/**
 * The KeyTools class the handler delegates host-key discovery to. Normally
 * KeyTools; overridable via the UR_KEYTOOLS_CLASS constant so a test can inject
 * a double that returns a programmed result (e.g. a wall-clock timeout) without
 * a live ssh-keyscan binary. The override must be a KeyTools subclass.
 */
function ur_keytools_class(): string
{
    if (defined('UR_KEYTOOLS_CLASS') && is_string(UR_KEYTOOLS_CLASS) && is_subclass_of(UR_KEYTOOLS_CLASS, KeyTools::class)) {
        return UR_KEYTOOLS_CLASS;
    }
    return KeyTools::class;
}

/**
 * POST discoverHostKey: ssh-keyscan a host:port and return the host key text
 * for the connection form to pin. Does NOT persist anything.
 *
 * Time-bounded: KeyTools::discoverHostKey caps the work at ~30s (ssh-keyscan -T
 * plus a PHP wall-clock deadline that kills a hanging child). A wall-clock
 * timeout is surfaced here as a 504 with a clear message; a "host unreachable /
 * no key" validation failure stays a 422. The body is always clean JSON.
 */
function ur_action_discover_host_key(): void
{
    $host    = isset($_POST['host']) ? trim((string) $_POST['host']) : '';
    // A saved IPv6 host is bracketed for rsync; ssh-keyscan wants the literal.
    if (preg_match('/^\[([^\]]+)\]$/D', $host, $m) && Util::isIpv6Address($m[1])) {
        $host = $m[1];
    }
    $port    = isset($_POST['port']) ? (int) $_POST['port'] : 22;
    $timeout = isset($_POST['timeout']) ? (int) $_POST['timeout'] : 10;

    $cls = ur_keytools_class();

    // Defence-in-depth: even though KeyTools enforces its own ~30s wall-clock
    // deadline (and kills a hanging ssh-keyscan child), cap the PHP execution
    // time of THIS request too, so a wedged request can never live forever and
    // hold resources. The cap is the discover cap plus a grace > the SIGTERM ->
    // SIGKILL teardown window, so a clean timeout still returns its 504 before
    // this fires. Skipped in tests (no live request to bound) and a no-op if the
    // function is disabled. set_time_limit also RESETS the timer, so any time
    // already spent in the request before this point doesn't count against it.
    if (!defined('UR_HANDLER_TESTING') && function_exists('set_time_limit')) {
        @set_time_limit($cls::discoverTimeoutMax() + 10);
    }
    $res = $cls::discoverHostKey($host, $port, $timeout);
    if (empty($res['ok'])) {
        // A wall-clock timeout is distinct from a "host unreachable / no key"
        // validation failure: surface it as a 504 (Gateway Timeout) so the UI
        // can show the elapsed-time message. The body is still clean JSON.
        $code = !empty($res['timedOut']) ? 504 : 422;
        $msg  = (string) ($res['error'] ?? 'Host key discovery failed.');
        // This is where an rsync-daemon port actually bites: rsyncd accepts the
        // connection, refuses to speak SSH and drops it, so keyscan reports a
        // bare "not running SSH". Name the real cause instead of leaving the
        // user to guess (support-forum report).
        $note = Credentials::rsyncDaemonNote($port, $host);
        if ($note !== '') {
            $msg .= ' ' . $note;
        }
        sendError($msg, $code);
        return;
    }
    sendResponse([
        'ok'      => true,
        'hostKey' => (string) $res['hostKey'],
    ], 200);
}

/**
 * POST testConnection: probe a saved connection by id and classify the result.
 * Never returns secrets.
 *
 * Transport-dispatched: an SSH connection gets the ssh probe; a DAEMON
 * connection has no ssh to probe, so it gets an rsync module listing instead.
 * Both branches answer with the SAME shape - ok / reason / message / modules -
 * so the client has one renderer; `modules` is always empty on the SSH branch.
 */
function ur_action_test_connection(): void
{
    try {
        $creds = Credentials::load();
    } catch (Throwable $e) {
        sendError('Existing credentials could not be read: ' . $e->getMessage(), 409);
        return;
    }

    $id = isset($_POST['id']) ? trim((string) $_POST['id']) : '';
    if ($id === '') {
        sendError('A connection id is required.', 422);
        return;
    }
    $found = Credentials::findConnection($creds, $id);
    if ($found === null) {
        sendError('Connection not found.', 404);
        return;
    }

    $conn = Credentials::mergeConnection($found);
    if ((string) $conn['transport'] === 'DAEMON') {
        // Mirrors ur_action_discover_host_key above: cap the PHP execution time
        // of THIS request above the probe's own hard deadline, so a wedged
        // request can never live forever and hold a php-fpm worker. Skipped in
        // tests (no live request to bound); set_time_limit also RESETS the
        // timer, so time already spent doesn't count against it.
        if (!defined('UR_HANDLER_TESTING') && function_exists('set_time_limit')) {
            @set_time_limit(Rsync::DAEMON_PROBE_TIMEOUT + 10);
        }
        $res = Rsync::listDaemonModules($conn);
        sendResponse(ur_probe_envelope($res, array_values($res['modules'])), 200);
        return;
    }

    if (!defined('UR_HANDLER_TESTING') && function_exists('set_time_limit')) {
        @set_time_limit(Ssh::probeTimeout($conn) + 10);
    }
    $res = Ssh::testConnection($creds, $id);
    // 200 regardless of probe success - the probe RAN; the body carries ok +
    // the distinct reason. (A 4xx/5xx is reserved for the request itself
    // failing.)
    // An ssh probe never lists modules; the key is still present so the client
    // has one response shape to render.
    sendResponse(ur_probe_envelope($res, []), 200);
}

/**
 * The testConnection body. A failed probe also carries `error` (= message) so
 * it matches every other failure envelope.
 *
 * @param array<string,mixed> $res
 * @param array<int,mixed>    $modules
 * @return array<string,mixed>
 */
function ur_probe_envelope(array $res, array $modules): array
{
    $out = [
        'ok'      => (bool) $res['ok'],
        'reason'  => (string) $res['reason'],
        'message' => (string) $res['message'],
        'modules' => $modules,
    ];
    if (!$out['ok']) {
        $out['error'] = $out['message'];
    }
    return $out;
}

// =====================================================================
// Execution actions (runJob / dryRunJob / abortJob)
// =====================================================================

/**
 * Resolve the absolute path to the runner CLI. On a live box the plugin lives
 * at /usr/local/emhttp/plugins/unraid.rsync; handler.php is in include/, so the
 * runner is ../scripts/runner.php from here. Overridable via UR_RUNNER_PATH for
 * tests / alternate installs.
 */
function ur_runner_script_path(): string
{
    if (defined('UR_RUNNER_PATH')) {
        return (string) UR_RUNNER_PATH;
    }
    return dirname(__DIR__) . '/scripts/runner.php';
}

/**
 * Locate a CLI `php` interpreter to launch the detached runner with.
 *
 * CRITICAL (the live "Run started but nothing happens" bug): handler.php runs
 * under php-fpm, where PHP_BINARY is the php-fpm SERVER executable, NOT a CLI
 * interpreter. `php-fpm scripts/runner.php --job=...` does NOT execute the
 * script (php-fpm ignores a script argument and tries to run as a FastCGI
 * server), so the backgrounded launch returns exit 0 while the runner never
 * actually runs - no run log, no state, the job silently does nothing. We
 * therefore only trust PHP_BINARY when we are genuinely under the CLI SAPI;
 * otherwise we resolve a real CLI php (Unraid ships /usr/bin/php), falling back
 * to a bare "php" on PATH.
 */
function ur_php_binary(): string
{
    if (PHP_SAPI === 'cli' && defined('PHP_BINARY') && is_executable(PHP_BINARY)) {
        return PHP_BINARY;
    }
    return Util::phpBinary();
}

/**
 * Launch the runner DETACHED for a job, optionally dry-run. The detached launch
 * MUST redirect stdout+stderr to /dev/null and background with `&` or the AJAX
 * request would block until the (potentially very long) rsync finishes.
 *
 * We deliberately use a shell HERE - the one place a shell command line is
 * built in the request path - but every interpolated value is escapeshellarg-
 * quoted: the php binary, the runner script path, and the job id. The job id is
 * additionally constrained to a slug shape before it ever reaches this point.
 * Nothing user-controlled is passed unquoted.
 *
 * Returns true when the launch shell reported success (exit 0). The run itself
 * is detached, so a true result means "the background launch was dispatched",
 * not that rsync succeeded - but a FALSE result (missing runner script, shell
 * failure) is surfaced to the caller so the UI doesn't claim "Run started" when
 * nothing actually detached.
 */
function ur_launch_runner(string $jobId, bool $dryRun, string $gen = ''): bool
{
    $script = ur_runner_script_path();
    // Don't claim a launch when the runner script isn't even present.
    if (!is_file($script)) {
        return false;
    }
    $php = ur_php_binary();

    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($script)
        . ' --job=' . escapeshellarg($jobId);
    if ($dryRun) {
        $cmd .= ' --dry-run';
    }
    // A handler-initiated run is always a MANUAL trigger (the scheduled path is
    // the cron line, which passes --trigger=schedule). Fixed literal -> no
    // escaping needed; placed AFTER --job so RunState::cmdlineMatchesJob still
    // matches the --job=<id> token.
    $cmd .= ' --trigger=manual';
    if ($gen !== '') {
        $cmd .= ' --gen=' . escapeshellarg($gen);
    }
    // MANDATORY: redirect both streams to /dev/null and background, else the
    // request hangs waiting on the child. setsid (when available) detaches the
    // runner into its own session/process group so abort can SIGTERM the whole
    // group (reaping the rsync child); when setsid is absent the launch still
    // works - abort then falls back to signalling the bare runner pid and the
    // abort flag still stops the run between pairs - so it is best-effort, not
    // required for correctness.
    $setsid = ProcIO::which('setsid');
    $full   = ($setsid !== null ? $setsid . ' ' : '') . $cmd . ' >/dev/null 2>&1 &';

    // exec returns immediately because the command backgrounds itself; capture
    // the launching shell's exit so a failed dispatch is reported as such.
    $output = [];
    $code   = 0;
    @exec($full, $output, $code);
    return $code === 0;
}

/**
 * POST runJob / dryRunJob: validate the job id, refuse if already running, then
 * launch the runner detached. Returns a fire-and-confirm response (the live
 * outcome is observed via the run log / state pollers).
 */
function ur_action_run_job(bool $dryRun): void
{
    // Route the POST id through the same confinement gate the GET pollers use, so
    // a malformed/tampered id (path separators, control bytes, etc.) is rejected
    // early and symmetrically. The exact-match-against-config-id below is still
    // the real authority — this just normalises + early-rejects junk first.
    $jobId = ur_safe_job_id(isset($_POST['id']) ? (string) $_POST['id'] : '');
    if ($jobId === '') {
        sendError('A job id is required.', 422);
        return;
    }

    // Resolve the job so we never launch the runner for an id that isn't ours
    // (and so a disabled/missing job is reported clearly).
    try {
        $config = Config::load();
    } catch (Throwable $e) {
        sendError('Configuration could not be read: ' . $e->getMessage(), 409);
        return;
    }
    $found = Runner::findJob($config, $jobId);
    if ($found === null) {
        sendError('Job not found.', 404);
        return;
    }

    // Concurrency guard (PID-reuse-safe).
    if (RunState::isRunning($jobId)) {
        sendError('This job is already running.', 409, ['running' => true]);
        return;
    }

    // Record this launch's generation before the runner exists, so an Abort
    // clicked before it starts is kept for it (and only for it). Under the run
    // lock: a runner that holds it may be writing the same state record.
    try {
        $lock = RunState::acquireLock($jobId);
    } catch (Throwable $e) {
        sendError('Could not prepare the run: ' . $e->getMessage(), 500, ['running' => false]);
        return;
    }
    if ($lock === null) {
        sendError('This job is already running.', 409, ['running' => true]);
        return;
    }
    try {
        $gen = RunState::beginLaunch($jobId);
    } catch (Throwable $e) {
        sendError('Could not prepare the run: ' . $e->getMessage(), 500, ['running' => false]);
        return;
    } finally {
        RunState::releaseLock($lock);
    }

    if (!ur_launch_runner($jobId, $dryRun, $gen)) {
        // The detached launch failed to dispatch (missing runner script / shell
        // failure). Report it rather than misleading the UI into "Run started".
        sendError('Failed to launch the runner process.', 500, ['running' => false]);
        return;
    }

    sendResponse([
        'ok'      => true,
        'message' => $dryRun ? 'Dry-run started.' : 'Run started.',
        'jobId'   => $jobId,
        'dryRun'  => $dryRun,
        'running' => true,
    ], 200);
}

/**
 * POST abortJob: request an abort for a running job. Touches the abort flag AND
 * SIGTERMs the captured runner pid + its process group (so the rsync child is
 * reaped, not just the PHP parent). The runner also polls the flag between
 * pairs, so even if signalling races, the next pair boundary stops the run.
 */
function ur_action_abort_job(): void
{
    // Route the POST id through the same confinement gate the GET pollers use
    // (symmetry + early rejection of a malformed/tampered id). The known-id and
    // run-state checks below remain the authority for whether an abort proceeds.
    $jobId = ur_safe_job_id(isset($_POST['id']) ? (string) $_POST['id'] : '');
    if ($jobId === '') {
        sendError('A job id is required.', 422);
        return;
    }

    // Refuse an unknown id BEFORE touching the filesystem: otherwise a
    // CSRF-authenticated request could create an arbitrary
    // <runtime>/state/<id>.abort file (and leave a stale flag that poisons a
    // future run if the id is later reused). We accept the abort only when the
    // id is a configured job OR a run state file already exists for it (an
    // in-flight run whose job row may have just been edited away).
    $known = false;
    try {
        $known = Runner::findJob(Config::load(), $jobId) !== null;
    } catch (Throwable $e) {
        // Config unreadable: fall back to the state-file check below.
    }
    if (!$known && RunState::read($jobId) === null) {
        sendError('Job not found.', 404);
        return;
    }

    // Set the flag first - the runner polls it between pairs, so this alone
    // guarantees a stop even if the pid is gone / signalling fails. It names
    // the launch it is for: the running one, or the one runJob just recorded.
    RunState::requestAbort($jobId, (string) (RunState::read($jobId)['gen'] ?? ''));

    // isRunning() is PID-reuse-safe and stays true while a SIGKILLed runner's
    // orphaned rsync holds the run lock; signalRun then reaches that group (the
    // runner was setsid'd, pgid = its pid) and never a reused pid.
    $signalled = RunState::isRunning($jobId)
        && RunState::signalRun($jobId, defined('SIGTERM') ? SIGTERM : 15);

    sendResponse([
        'ok'        => true,
        'message'   => 'Abort requested.',
        'jobId'     => $jobId,
        'signalled' => $signalled,
    ], 200);
}

// =====================================================================
// GET pollers (status / log tails / run list)
//
// These are GET, no CSRF, behind the webGui's own authenticated front
// controller. All are reads except one deliberate side effect: getStatus,
// getJobLog and listHistory call RunState::isRunning, which reaps a dead
// runner's state and (once) appends a
// "crashed" History record, sends its notification and deletes the in-flight
// record (Runner::reportCrashed). Every job id and run-file id is
// whitelisted against a safe pattern, and every log read is confined to the
// job's own log dir and BOUNDED in size. Log text returned to the browser is
// ALREADY HTML-escaped by Logger::tail() - the UI injects it verbatim and must
// NEVER re-escape or build raw innerHTML from unescaped log bytes.
// =====================================================================

/** Max bytes a GET log tail returns to the browser (bounds the response). */
const UR_GET_LOG_TAIL_BYTES = 128 * 1024; // 128 KiB

/** Default number of runs listed by listRuns / the run selector. */
const UR_LIST_RUNS_DEFAULT = 10;

/**
 * Whitelist a job id to the slug shape the rest of the plugin produces
 * ("j-" + lowercase/digits/hyphen, by construction) plus a small tolerance for
 * any legacy id. We accept [A-Za-z0-9._-] only and a sane length; ANYTHING with
 * a path separator, "..", NUL, etc. is rejected. This is the gate before a job
 * id is ever used to build a state/log path. Returns the id on success, '' on
 * rejection.
 */
/** True when a removed job's summary, History, in-flight record or log dir still carries this id. */
function ur_job_id_has_leftovers(string $id, string $logsDir): bool
{
    $runs = rtrim(UR_CONFIG_BASE, '/') . '/runs/' . Util::safeFileId($id);
    return is_file($runs . '.summary.json')
        || is_file(History::path($id))
        || is_file(RunState::inflightPath($id))
        || is_dir($logsDir . '/' . Util::safeFileId($id));
}

function ur_safe_job_id(string $id): string
{
    // Reject any embedded NUL/control byte BEFORE trimming: trim() strips NULs
    // and whitespace, which would otherwise silently sanitise a "j-music\0..."
    // id into a valid one rather than rejecting the tampered input.
    if (preg_match('/[\x00-\x1f\x7f]/', $id)) {
        return '';
    }
    $id = trim($id);
    if ($id === '' || strlen($id) > 128) {
        return '';
    }
    // The \D modifier anchors $ at the true string end (not before a trailing
    // newline), so a "valid prefix + newline" can never sneak through.
    if (!preg_match('/^[A-Za-z0-9._-]+$/D', $id)) {
        return '';
    }
    // Reject a pure-dots id ("." / "..") which is a traversal even within the
    // character class above.
    if (preg_match('/^\.+$/', $id)) {
        return '';
    }
    return $id;
}

/**
 * Derive a job's display state from its live running flag + last-run summary.
 * RUNNING (live) OVERRIDES the summary; otherwise the summary's state is used;
 * with no summary the job is PENDING (never run). This is the single source of
 * truth for the badge + the Status tab.
 *
 * @param array<string,mixed>|null $summary the readSummary() result (or null)
 * @return string one of the Rsync STATE_* vocabulary, RUNNING, or PENDING
 */
function ur_derive_state(bool $running, ?array $summary): string
{
    return PageHelpers::deriveState($running, $summary);
}

/**
 * Normalise a last-run summary into the canonical lastRun JSON shape, or null
 * when there is no (valid) summary. Defensive against a partial/corrupt file:
 * any missing field falls back to a safe default. exitCode is null for a run
 * that never produced one (crashed, or failed before it started).
 *
 * @param array<string,mixed>|null $summary
 * @return array{state:string,startedAt:string,finishedAt:string,exitCode:int|null,durationSec:int,dryRun:bool}|null
 */
function ur_last_run_shape(?array $summary): ?array
{
    if (!is_array($summary)) {
        return null;
    }
    return [
        'state'       => (string) ($summary['state'] ?? ''),
        'startedAt'   => (string) ($summary['startedAt'] ?? ''),
        'finishedAt'  => (string) ($summary['finishedAt'] ?? ''),
        'exitCode'    => array_key_exists('exitCode', $summary) && $summary['exitCode'] === null ? null : (int) ($summary['exitCode'] ?? 0),
        'durationSec' => (int) ($summary['durationSec'] ?? 0),
        'dryRun'      => !empty($summary['dryRun']),
    ];
}

/**
 * GET getStatus: a per-job status map for ALL configured jobs. Each entry:
 *   { name, enabled, manualOnly, running, state, lastRun: {...}|null,
 *     lastReal: {...}|null, lastDryRun: {label, finishedAt}|null, nextRun: epoch|null }
 * plus, for a snapshot job only, snapshot: {stamp, committed, label}|null
 * (Snapshot::lastSnapshot of the last run's summary).
 * running  <- RunState::isRunning (PID-reuse-safe, self-heals stale state)
 * lastRun  <- Runner::readSummary (the /boot durable summary): the last
 *             execution of any kind, dry runs included
 * lastReal <- Runner::lastRealFor: the last NON-dry run, which the badge, state
 *             and Last-run time come from
 * lastDryRun <- PageHelpers::lastDryRun: set while the last execution was a dry run
 * state    <- ur_derive_state over lastReal (RUNNING overrides; PENDING when none)
 * nextRun  <- Cron::nextRun for an enabled job with a valid schedule, else null
 * enabled  <- the job's enabled flag, so the UI can render "disabled" for the
 *             Next-run cell (distinct from an enabled job with no computable next)
 *
 * Not side-effect-free, deliberately: isRunning reaps a provably-dead runner's
 * state, and the first poll to see it records the crash in History, notifies
 * and deletes the in-flight record (RunState::reapStale -> Runner::reportCrashed).
 */
function ur_action_get_status(): void
{
    try {
        $config = Config::load();
    } catch (Throwable $e) {
        // A read failure here is non-fatal for a poller: report it so the UI can
        // show a transient error without breaking, rather than 500-ing the poll.
        sendResponse(['ok' => false, 'error' => 'Configuration could not be read: ' . $e->getMessage(), 'jobs' => []], 200);
        return;
    }

    $now  = time();
    $jobs = (isset($config['jobs']) && is_array($config['jobs'])) ? $config['jobs'] : [];
    $out  = [];

    foreach ($jobs as $job) {
        if (!is_array($job)) {
            continue;
        }
        $id = ur_safe_job_id((string) ($job['id'] ?? ''));
        if ($id === '') {
            continue;
        }

        // Per-job resilience: a single job's runtime/state/schedule hiccup must
        // not 500 the WHOLE poller (which would blank the entire Jobs/Status UI).
        // Report that job with an ERROR state and keep going.
        try {
            $running = RunState::isRunning($id);
            $summary = Runner::readSummary($id);

            // A MANUAL-ONLY job has no next run, even though it is `enabled`
            // (enabled + manualOnly is exactly how "run on demand" is stored)
            // and still carries whatever schedule string it was last saved
            // with. Computing one from that stale string made the 1s poller
            // overwrite the correct server-rendered "manual (on demand)" cell
            // with a cron time that will never fire (live-observed on the
            // Overview and Jobs tabs). crond never sees a manual-only job:
            // Cron::build() skips it.
            $nextRun    = null;
            $manualOnly = !empty($job['manualOnly']);
            if (!$manualOnly && !empty($job['enabled'])) {
                $schedule = trim((string) ($job['schedule'] ?? ''));
                if ($schedule !== '') {
                    $next = Cron::nextRun($schedule, $now);
                    $nextRun = ($next === null) ? null : (int) $next;
                }
            }

            $lastReal = Runner::lastRealFor($id, $summary);
            $out[$id] = [
                'name'       => (string) ($job['name'] ?? $id),
                'enabled'    => !empty($job['enabled']),
                'manualOnly' => $manualOnly,
                'running'    => $running,
                'state'      => ur_derive_state($running, $lastReal),
                'lastRun'    => ur_last_run_shape($summary),
                'lastReal'   => $lastReal,
                'lastDryRun' => PageHelpers::lastDryRun($summary),
                'nextRun'    => $nextRun,
            ];
            // Changes on every History append/prune - including a SKIPPED run
            // or a failure that never registered, which move no other field.
            $out[$id]['historyRev'] = History::revision($id);
            // Snapshot jobs only, so a mirror's entry keeps its shape.
            if (Config::normalizeSnapshot($job['snapshot'] ?? null) !== null) {
                $out[$id]['snapshot'] = Snapshot::lastSnapshot($summary);
            }
        } catch (Throwable $e) {
            // Log the detail server-side (webGui PHP log) only - never leak
            // exception text/paths to the browser by default.
            error_log('unraid.rsync getStatus job ' . $id . ': '
                . get_class($e) . ': ' . $e->getMessage()
                . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $out[$id] = [
                'name'       => (string) ($job['name'] ?? $id),
                'enabled'    => !empty($job['enabled']),
                'manualOnly' => !empty($job['manualOnly']),
                'running'    => false,
                // Use the existing badge vocabulary so the UI renders a known
                // state rather than falling through to the default badge.
                'state'      => Rsync::STATE_FAILED,
                'lastRun'    => null,
                'nextRun'    => null,
            ];
        }
    }

    sendResponse(['ok' => true, 'now' => $now, 'tz' => Config::systemTimezone(), 'jobs' => $out], 200);
}

/**
 * Resolve the `id` (+ optional `run`) GET params shared by getJobLog and
 * downloadJobLog into a job id + log path, sending the appropriate 400 and
 * returning null when either param is invalid.
 *
 * @return array{jobId: string, path: string}|null
 */
function ur_resolve_run_log(): ?array
{
    $jobId = ur_safe_job_id(isset($_GET['id']) ? (string) $_GET['id'] : '');
    if ($jobId === '') {
        sendError('A valid job id is required.', 400);
        return null;
    }

    $runId = isset($_GET['run']) ? (string) $_GET['run'] : '';
    if ($runId !== '') {
        $path = Logger::runLogPathById($jobId, $runId);
        if ($path === null) {
            sendError('Invalid run id.', 400);
            return null;
        }
    } else {
        $path = Logger::latestRunLogPath($jobId);
    }

    return ['jobId' => $jobId, 'path' => Logger::safeLogReadPath($path) ?? ''];
}

/**
 * GET getJobLog: the HTML-escaped tail of a single run log for a job, plus the
 * job's live running flag (so the poller knows whether to keep tailing).
 * Params: id (job id, required) + optional run (a run-file id from listRuns).
 * With no run id we serve the CURRENT/latest run log. The run id is whitelisted
 * and confined to the job's log dir (Logger::runLogPathById); a bad/traversing
 * id is a 400. The tail is bounded.
 */
function ur_action_get_job_log(): void
{
    $resolved = ur_resolve_run_log();
    if ($resolved === null) {
        return;
    }
    $jobId = $resolved['jobId'];
    $path  = $resolved['path'];

    // The `running` flag must describe whether the LOG BEING RETURNED is still
    // being written, not merely whether the job is running - otherwise selecting
    // an older run while a new one is in flight would mark the stale log "live"
    // and keep tailing it. The job is running AND the served log is the live one
    // only when the served run matches the current run's log (RunState.currentLog).
    $jobRunning = RunState::isRunning($jobId);
    $servedRun  = ($path !== '') ? Logger::runIdFromPath($path) : '';
    $running    = false;
    if ($jobRunning && $servedRun !== '') {
        $state      = RunState::read($jobId);
        $currentLog = ($state !== null) ? (string) ($state['currentLog'] ?? '') : '';
        // currentLog is an absolute path; compare on its basename (the run id).
        $running = ($currentLog !== '' && basename($currentLog) === $servedRun);
    }

    // tail() returns '' for a missing/empty file and is ALREADY HTML-escaped.
    $log = ($path !== '') ? Logger::tail($path, UR_GET_LOG_TAIL_BYTES) : '';
    clearstatcache(true, $path);

    sendResponse([
        'ok'        => true,
        'jobId'     => $jobId,
        'run'       => $servedRun,
        'log'       => $log,
        'running'   => $running,
        'truncated' => $path !== '' && (int) @filesize($path) > UR_GET_LOG_TAIL_BYTES,
    ], 200);
}

/**
 * GET downloadJobLog: stream the FULL run log for a job as a text/plain
 * attachment (the getJobLog viewer only returns a bounded TAIL, so a large run
 * is truncated at the top there). Params: id (job id, required) + optional run
 * (a run-file id from listRuns/listHistory); with no run id we serve the latest.
 *
 * The stored file is size-capped (UR_MAX_RUN_LOG_BYTES) and redacted by the
 * runner, but only once a pair has finished - and never if the runner was
 * SIGKILLed - so it is streamed through Logger::scrubSecretPaths, like the
 * tail. There is no Content-Length: scrubbing changes the size. It is served as text/plain with X-Content-Type-Options: nosniff and a
 * Content-Disposition attachment, so the browser saves it rather than rendering
 * it as HTML (no log-XSS path). The run id is whitelisted + realpath-confined to
 * the job's log dir by Logger::runLogPathById; a bad/traversing id is a 400.
 * The download filename is built only from the slug-shaped job/run ids and then
 * stripped to a safe charset, so it can't inject a response header.
 */
function ur_action_download_job_log(): void
{
    $resolved = ur_resolve_run_log();
    if ($resolved === null) {
        return;
    }
    $jobId = $resolved['jobId'];
    $path  = $resolved['path'];

    $stream = $path !== '' ? Logger::openLog($path) : false;
    if ($stream === false) {
        // The History record persists across reboots but its tmpfs log does not.
        sendError('Log not found (run logs live in RAM and are cleared on reboot).', 404);
        return;
    }

    $servedRun = Logger::runIdFromPath($path);
    // Build a download filename from already-validated, slug-shaped ids, then
    // strip to a safe charset (defence-in-depth against header injection).
    $fname = $jobId . ($servedRun !== '' ? '-' . $servedRun : '') . '.log';
    $fname = preg_replace('/[^A-Za-z0-9._-]/', '_', $fname);

    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        header('Cache-Control: no-store');
    }

    // Test seam: expose what WOULD be streamed without terminating the process
    // or emitting bytes the test harness can't capture (mirrors sendResponse).
    if (defined('UR_HANDLER_TESTING')) {
        $body = '';
        ur_stream_scrubbed($stream, static function (string $s) use (&$body): void {
            $body .= $s;
        });
        $GLOBALS['ur_last_download'] = ['path' => $path, 'filename' => $fname, 'size' => strlen($body), 'body' => $body];
        $GLOBALS['ur_last_response_code'] = 200;
        return;
    }

    ur_stream_scrubbed($stream, static function (string $s): void {
        echo $s;
    });
    exit;
}

/**
 * plugin.log for READING, or '' when it is missing, a symlink, or resolves
 * outside the logs dir. A persistent logDir is a share other users may write,
 * and a plugin.log -> credentials.json link would otherwise serve the keychain
 * (scrubSecretPaths only removes runtime paths, not file contents).
 */
function ur_plugin_log_read_path(): string
{
    return Logger::safeLogReadPath(Logger::pluginLogPath()) ?? '';
}

/**
 * GET downloadPluginLog: the whole plugin.log as a text/plain attachment
 * (getPluginLog only returns a bounded tail), through the same scrubbing
 * streamer as downloadJobLog. No params.
 */
function ur_action_download_plugin_log(): void
{
    $path = ur_plugin_log_read_path();
    $stream = $path !== '' ? Logger::openLog($path) : false;
    if ($stream === false) {
        sendError('The plugin log is empty (it lives in RAM and is cleared on reboot).', 404);
        return;
    }
    $fname = 'unraid.rsync-plugin.log';

    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        header('Cache-Control: no-store');
    }

    if (defined('UR_HANDLER_TESTING')) {
        $body = '';
        ur_stream_scrubbed($stream, static function (string $s) use (&$body): void {
            $body .= $s;
        });
        $GLOBALS['ur_last_download'] = ['path' => $path, 'filename' => $fname, 'size' => strlen($body), 'body' => $body];
        $GLOBALS['ur_last_response_code'] = 200;
        return;
    }

    ur_stream_scrubbed($stream, static function (string $s): void {
        echo $s;
    });
    exit;
}

/**
 * Feed $path to $emit in chunks with Logger::scrubSecretPaths applied. A chunk
 * is cut at its last newline and the rest carried into the next one, so a
 * secret path split across two reads is still scrubbed (a match never spans a
 * line).
 *
 * @param resource|string|false $source
 * @param callable(string):void $emit
 */
function ur_stream_scrubbed(mixed $source, callable $emit, int $chunkBytes = 65536): void
{
    $fh = is_resource($source) ? $source : (is_string($source) ? @fopen($source, 'rb') : false);
    if ($fh === false) {
        return;
    }
    $carry = '';
    while (($chunk = fread($fh, $chunkBytes)) !== false && $chunk !== '') {
        $carry .= $chunk;
        $nl = strrpos($carry, "\n");
        if ($nl !== false) {
            $emit(Logger::scrubSecretPaths(substr($carry, 0, $nl + 1)));
            $carry = substr($carry, $nl + 1);
        }
    }
    fclose($fh);
    if ($carry !== '') {
        $emit(Logger::scrubSecretPaths($carry));
    }
}

/**
 * GET listRuns: the last N run logs for a job, newest first, as
 * [{ id, ts, state }] for the viewer's run selector. Bounded by a `limit`
 * param (default UR_LIST_RUNS_DEFAULT, capped at 200).
 */
function ur_action_list_runs(): void
{
    $jobId = ur_safe_job_id(isset($_GET['id']) ? (string) $_GET['id'] : '');
    if ($jobId === '') {
        sendError('A valid job id is required.', 400);
        return;
    }

    $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : UR_LIST_RUNS_DEFAULT;
    if ($limit <= 0) {
        $limit = UR_LIST_RUNS_DEFAULT;
    }
    if ($limit > 200) {
        $limit = 200;
    }

    $runs = ur_runs_with_history(Logger::listRuns($jobId, $limit), History::records($jobId));
    sendResponse(['ok' => true, 'jobId' => $jobId, 'runs' => $runs], 200);
}

/**
 * Add each run's finish time (finishedTs, UTC epoch) and dryRun from its
 * History record (matched by logRef), and its state when the summary did not
 * supply one, so the log picker can read "start → finish state".
 *
 * @param array<int,array<string,mixed>> $runs    Logger::listRuns() output
 * @param array<int,array<string,mixed>> $records History::records(), newest first
 * @return array<int,array<string,mixed>>
 */
function ur_runs_with_history(array $runs, array $records): array
{
    $byRef = [];
    foreach ($records as $r) {
        $ref = (string) ($r['logRef'] ?? '');
        if ($ref !== '' && !isset($byRef[$ref])) {
            $byRef[$ref] = $r;
        }
    }
    foreach ($runs as $i => $run) {
        $r = $byRef[(string) ($run['id'] ?? '')] ?? null;
        if ($r === null) {
            continue;
        }
        $fin = DateTime::createFromFormat('Y-m-d\TH:i:s\Z', (string) ($r['finishedAt'] ?? ''), new DateTimeZone('UTC'));
        if ($fin !== false) {
            $runs[$i]['finishedTs'] = $fin->getTimestamp();
        }
        $runs[$i]['dryRun'] = !empty($r['dryRun']);
        if ((string) ($run['state'] ?? '') === '') {
            $runs[$i]['state'] = (string) ($r['state'] ?? '');
        }
    }
    return $runs;
}

/**
 * GET listHistory: paginated, newest-first persistent execution history for a
 * job (real + dry runs, manual + scheduled). A read, apart from the crash reap
 * its RunState::isRunning calls can trigger. Mirrors listRuns: the
 * job id goes through ur_safe_job_id; offset/limit are clamped (limit 1..100).
 * Returns {ok, jobId, total, offset, limit, runs:[<record>...]} where each
 * record is the History record shape (incl. trigger, dryRun, state, logRef).
 */
function ur_action_list_history(): void
{
    // No id (or id=all) => ALL JOBS view (the default). A specific id filters to
    // one job. An invalid non-empty id is a 400.
    $rawId   = isset($_GET['id']) ? (string) $_GET['id'] : '';
    $allJobs = ($rawId === '' || $rawId === 'all');
    $jobId   = $allJobs ? '' : ur_safe_job_id($rawId);
    if (!$allJobs && $jobId === '') {
        sendError('A valid job id is required.', 400);
        return;
    }

    $offset = isset($_GET['offset']) ? (int) $_GET['offset'] : 0;
    if ($offset < 0) {
        $offset = 0;
    }
    $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 25;
    if ($limit <= 0) {
        $limit = 25;
    }
    if ($limit > 100) {
        $limit = 100;
    }

    // A run in progress is NOT a History record yet (records are written when a
    // run finishes), so surface each live run as a synthetic newest "RUNNING"
    // row built from RunState. Running rows are the newest VIRTUAL records, so
    // the logical list is [running... , <persisted, newest-first>]; filtering
    // and paging slice that combined list (nothing is shown twice).
    $names       = [];
    $runningRows = [];
    if ($allJobs) {
        try {
            $cfg = Config::load();
            foreach (($cfg['jobs'] ?? []) as $job) {
                if (!is_array($job)) {
                    continue;
                }
                $jid = (string) ($job['id'] ?? '');
                if ($jid === '') {
                    continue;
                }
                $names[$jid] = (string) ($job['name'] ?? $jid);
                if (RunState::isRunning($jid)) {
                    $st = RunState::read($jid);
                    if ($st !== null) {
                        $runningRows[] = ['jobId' => $jid, 'jobName' => $names[$jid]] + ur_running_history_row($st);
                    }
                }
            }
        } catch (Throwable $e) {
            // A config read error just means no names/running rows; the persisted
            // history still lists.
        }
        $persisted = History::allSorted();
        foreach ($persisted as &$rec) {
            // Older records may lack jobName; fall back to the config map, then id.
            if ((string) ($rec['jobName'] ?? '') === '') {
                $rid = (string) ($rec['jobId'] ?? '');
                $rec['jobName'] = $names[$rid] ?? $rid;
            }
        }
        unset($rec);
    } else {
        $state = RunState::isRunning($jobId) ? RunState::read($jobId) : null;
        if ($state !== null) {
            $runningRows[] = ur_running_history_row($state);
        }
        // Tag every row with the job id so the client resolves View/Download the
        // same way it does in the all-jobs view.
        $persisted = array_map(static fn(array $r): array => $r + ['jobId' => $jobId], History::records($jobId));
        $runningRows = array_map(static fn(array $r): array => $r + ['jobId' => $jobId], $runningRows);
    }

    $running = count($runningRows) > 0;
    $virtual = ur_filter_history(
        array_merge($runningRows, $persisted),
        is_string($_GET['state'] ?? null) ? $_GET['state'] : '',
        is_string($_GET['dryRun'] ?? null) ? $_GET['dryRun'] : ''
    );
    $total = count($virtual);
    $runs  = array_values(array_slice($virtual, $offset, $limit));

    sendResponse([
        'ok'      => true,
        'jobId'   => $jobId,
        'allJobs' => $allJobs,
        'total'   => $total,
        'offset'  => $offset,
        'limit'   => $limit,
        'running' => $running,
        'runs'    => $runs,
    ], 200);
}

/** History states the "Problems only" filter keeps (a crash is recorded FAILED). */
const UR_HISTORY_PROBLEM_STATES = ['FAILED', 'WARNING', 'PARTIAL', 'TIMEOUT', 'ABORTED'];

/**
 * listHistory's optional filters. $state: 'problems' (UR_HISTORY_PROBLEM_STATES)
 * or 'success'; $dryRun: '1' dry runs only, '0' real runs only. Anything else
 * (including '') does not filter, so an old client sees every row.
 *
 * @param array<int,array<string,mixed>> $rows
 * @return array<int,array<string,mixed>>
 */
function ur_filter_history(array $rows, string $state, string $dryRun): array
{
    $keep = match ($state) {
        'problems' => UR_HISTORY_PROBLEM_STATES,
        'success'  => ['SUCCESS'],
        default    => null,
    };
    return array_values(array_filter($rows, static function (array $r) use ($keep, $dryRun): bool {
        if ($keep !== null && !in_array(strtoupper((string) ($r['state'] ?? '')), $keep, true)) {
            return false;
        }
        if ($dryRun === '1' || $dryRun === '0') {
            return !empty($r['dryRun']) === ($dryRun === '1');
        }
        return true;
    }));
}

/**
 * Build the synthetic "RUNNING" History row for an in-flight run from its
 * RunState. Mirrors History's record shape (so the front-end renders it like any
 * other row) with state=RUNNING and unknown exit/duration; logRef is the live
 * run log's basename so View/Download resolve it via Logger::runLogPathById.
 *
 * @param array<string,mixed> $state a RunState::read() result
 * @return array<string,mixed>
 */
function ur_running_history_row(array $state): array
{
    return [
        'startedAt'   => (string) ($state['startedAt'] ?? ''),
        'dryRun'      => !empty($state['dryRun']),
        'trigger'     => (($state['trigger'] ?? '') === 'schedule') ? 'schedule' : 'manual',
        'state'       => 'RUNNING',
        'exitCode'    => 0,
        'durationSec' => 0,
        'logRef'      => basename((string) ($state['currentLog'] ?? '')),
        'running'     => true,
    ];
}

/**
 * GET getPluginLog: the HTML-escaped tail of the rolling cross-job plugin.log.
 * Bounded. No id needed - there is one plugin log.
 *
 * With since=<byte offset> it answers {ok, size, offset, text, truncated, reset}
 * instead: only the complete lines appended after `since` (Logger::readFrom), so
 * a poller stops re-downloading the whole 128 KiB tail every tick. `offset` is
 * the next `since`. Without `since` the response is unchanged.
 */
function ur_action_get_plugin_log(): void
{
    $since = $_GET['since'] ?? null;
    if ($since === null || !is_string($since) || !ctype_digit($since)) {
        $log = Logger::tail(ur_plugin_log_read_path(), UR_GET_LOG_TAIL_BYTES);
        sendResponse(['ok' => true, 'log' => $log], 200);
        return;
    }
    $chunk = Logger::readFrom(ur_plugin_log_read_path(), (int) $since, UR_GET_LOG_TAIL_BYTES);
    sendResponse(['ok' => true] + $chunk, 200);
}

/**
 * GET getRsyncStatus: report whether the rsync binary is present (it ships in
 * Unraid's base OS at /usr/bin/rsync, so it should always be) and, when present,
 * the first line of `rsync --version`. The plugin does NOT install rsync; this
 * is a defensive presence check surfaced on the Status tab. The version string
 * is plain text from the trusted local binary; the UI escapes it before display.
 */
function ur_action_get_rsync_status(): void
{
    $available = Rsync::rsyncAvailable();
    sendResponse([
        'ok'        => true,
        'available' => $available,
        'path'      => Rsync::rsyncPath(),
        'version'   => $available ? Rsync::rsyncVersionLine() : '',
        'message'   => $available ? '' : Rsync::rsyncMissingMessage(),
    ], 200);
}

/**
 * previewOptions: compose the rsync flag tokens for ONE submitted rsync-options
 * block and hand them back, so the options form can show what it is about to
 * save before the user saves it.
 *
 * READ-ONLY: it touches no config, no disk, no process - it normalises the
 * posted block exactly as saveConfig would (Job::normalizeRsyncOptions) and runs
 * the same pure mapper the runner uses (Rsync::optionTokens). Going through the
 * real code path rather than reimplementing the whitelist in JavaScript is the
 * point: a preview built from a second, drifting copy of the flag rules would be
 * worse than no preview. It is a POST (options blocks are large and nested, and
 * the CSRF check is uniform for POSTs) even though it changes nothing.
 *
 * Returns only the OPTION tokens. The log-level flags, --log-file, -e ssh, the
 * -- separator and the paths are added later by Rsync::buildArgv() and depend on
 * run-time state the form does not have.
 */
function ur_action_preview_options(): void
{
    $optsIn = (isset($_POST['rsyncOptions']) && is_array($_POST['rsyncOptions']))
        ? $_POST['rsyncOptions']
        : [];

    // The job's transport, when the caller knows it (the Global Settings block
    // has none). It changes the answer: --contimeout is emitted only on rsync
    // daemon transport, because rsync refuses it outright anywhere else, so a
    // transport-blind preview would promise a flag the run drops. Unvalidated on
    // purpose - optionTokens treats every non-DAEMON value the same way.
    $transport = isset($_POST['transport']) && is_string($_POST['transport']) ? $_POST['transport'] : null;

    $tokens = Rsync::optionTokens(Job::normalizeRsyncOptions($optsIn), $transport);

    sendResponse(['ok' => true, 'tokens' => array_values($tokens), 'display' => PageHelpers::previewTokens($tokens)], 200);
}

function ur_action_preview_schedule(): void
{
    $schedule = is_string($_POST['schedule'] ?? null) ? $_POST['schedule'] : '';
    $valid = Job::isValidCron($schedule);
    $now = time();
    sendResponse([
        'ok'      => true,
        'valid'   => $valid,
        'now'     => $now,
        'nextRun' => $valid ? Cron::nextRun($schedule, $now) : null,
    ], 200);
}

/**
 * Front-controller dispatch. Skipped when included by the test harness
 * (UR_HANDLER_TESTING defined), which calls the individual functions directly.
 *
 * Wraps the routing in a Throwable guard so an unexpected exception from any
 * action becomes a JSON 500 envelope rather than an HTML fatal that the browser
 * would fail to parse as JSON (leaving the UI stuck). The shutdown handler
 * (ur_fatal_shutdown_handler) covers non-catchable fatals (parse/OOM) the same
 * way.
 */
function ur_handle_request(): void
{
    try {
        ur_dispatch();
    } catch (Throwable $e) {
        // Never let an exception escape as an HTML fatal: emit a JSON error so
        // the client always gets parseable JSON and can surface a clear message.
        // Log the detail server-side (webGui PHP log) but return a GENERIC
        // message to the browser - an unexpected exception's text can carry
        // internal paths/config that should not leak to any authenticated UI
        // user or the browser console.
        error_log('unraid.rsync handler: unhandled ' . get_class($e) . ': ' . $e->getMessage());
        sendError('An unexpected internal error occurred. Check the system log for details.', 500);
    }
}

/**
 * The actual action router. Always reaches a send*() helper (each sets a JSON
 * Content-Type + status code), so a well-formed request never falls through
 * without a JSON body.
 */
function ur_dispatch(): void
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = '';
    if ($method === 'POST') {
        $action = isset($_POST['action']) ? (string) $_POST['action'] : '';
    } else {
        $action = isset($_GET['action']) ? (string) $_GET['action'] : '';
    }

    // Load config ONCE per request (Config::logDir()/secretsDir() would each
    // re-run Config::load() - a disk read + JSON parse + migrate + merge - and
    // the action handler below loads it again; getStatus polls this every
    // second). Mirrors logDir()/secretsDir(): '' when load() throws.
    try {
        $cfg = Config::load();
    } catch (Throwable $e) {
        $cfg = null;
    }

    // Point the Logger at the configured persistent log dir (if any) so the
    // read actions (getJobLog / listRuns / downloadJobLog / getPluginLog) resolve
    // logs from the SAME place the Runner writes them; '' => RAM/tmpfs default.
    $urLogDir = ($cfg !== null) ? Config::sanitizeLogDir($cfg['global']['logDir'] ?? '') : '';
    Logger::$logsDirOverride = ($urLogDir !== '') ? $urLogDir : null;

    // Point Credentials at the configured secrets dir (if any) so every action
    // that reads/writes credentials.json resolves it from the SAME place the
    // Runner does; '' => the default /boot config dir. (ur_action_save_config may
    // update this again after migrating credentials.json to a new location.)
    $urSecretsDir = ($cfg !== null) ? Config::sanitizeSecretsDir($cfg['global']['secretsDir'] ?? '') : '';
    Credentials::$secretsDirOverride = ($urSecretsDir !== '') ? $urSecretsDir : null;

    switch ($action) {
        case 'saveConfig':
            if ($method !== 'POST') {
                sendError('saveConfig requires POST.', 405);
                return;
            }
            if (!ur_check_csrf()) {
                return; // ur_check_csrf already responded
            }
            // CSRF is verified (and the session's csrf_token, if any, has been
            // read) - release the webGui session lock so this POST can never
            // serialise other same-session requests behind it.
            ur_release_session_lock();
            ur_action_save_config();
            return;

            // previewOptions rides with the POST actions for its CSRF check even
            // though it is read-only: it only maps a submitted options block to its
            // flag tokens and writes nothing.
        case 'previewOptions':
        case 'previewSchedule':
        case 'saveCredentials':
        case 'generateKey':
        case 'importKey':
        case 'deleteKey':
        case 'deleteConnection':
        case 'discoverHostKey':
        case 'testConnection':
        case 'runJob':
        case 'dryRunJob':
        case 'abortJob':
            if ($method !== 'POST') {
                sendError($action . ' requires POST.', 405);
                return;
            }
            if (!ur_check_csrf()) {
                return; // ur_check_csrf already responded
            }
            // CSRF is verified (and the session's csrf_token, if any, has been
            // read) - release the webGui session lock NOW, before any potentially
            // slow action (notably discoverHostKey's up-to-30s ssh-keyscan). This
            // is what stops a slow/stuck request from blocking every other
            // same-session POST inside session_start(). See ur_release_session_lock.
            ur_release_session_lock();
            switch ($action) {
                case 'previewOptions':    ur_action_preview_options();     return;
                case 'previewSchedule':   ur_action_preview_schedule();    return;
                case 'saveCredentials':   ur_action_save_credentials();   return;
                case 'generateKey':       ur_action_generate_key();       return;
                case 'importKey':         ur_action_import_key();          return;
                case 'deleteKey':         ur_action_delete_key();          return;
                case 'deleteConnection':  ur_action_delete_connection();   return;
                case 'discoverHostKey':   ur_action_discover_host_key();   return;
                case 'testConnection':    ur_action_test_connection();     return;
                case 'runJob':            ur_action_run_job(false);        return;
                case 'dryRunJob':         ur_action_run_job(true);         return;
                case 'abortJob':          ur_action_abort_job();           return;
            }

            // GET pollers (no CSRF). Reads, apart from the crash reap that
            // getStatus/getJobLog/listHistory can trigger via RunState::isRunning;
            // reject a POST to one so the contract is explicit.
            // no break
        case 'getStatus':
        case 'getJobLog':
        case 'downloadJobLog':
        case 'listRuns':
        case 'listHistory':
        case 'getPluginLog':
        case 'downloadPluginLog':
        case 'getRsyncStatus':
            if ($method !== 'GET') {
                sendError($action . ' requires GET.', 405);
                return;
            }
            switch ($action) {
                case 'getStatus':       ur_action_get_status();       return;
                case 'getJobLog':       ur_action_get_job_log();      return;
                case 'downloadJobLog':  ur_action_download_job_log(); return;
                case 'listRuns':        ur_action_list_runs();        return;
                case 'listHistory':     ur_action_list_history();     return;
                case 'getPluginLog':    ur_action_get_plugin_log();   return;
                case 'downloadPluginLog': ur_action_download_plugin_log(); return;
                case 'getRsyncStatus':  ur_action_get_rsync_status(); return;
            }

            // no break
        default:
            sendError('Unknown action.', 400);
            return;
    }
}

/**
 * Last-resort shutdown handler: if the request died on a NON-catchable fatal
 * (e.g. an out-of-memory or a call to an undefined function) AFTER we'd already
 * started, emit a JSON error envelope so the browser still receives parseable
 * JSON instead of a half-rendered HTML fatal. Only fires for genuine fatal
 * error types, and only when no JSON body has been sent yet (best-effort: we
 * can't know for certain output started, so we guard on headers_sent()).
 */
function ur_fatal_shutdown_handler(): void
{
    $err = error_get_last();
    if ($err === null) {
        return;
    }
    $fatalTypes = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;
    if (($err['type'] & $fatalTypes) === 0) {
        return;
    }
    if (headers_sent()) {
        // A (partial) body already went out; we can't cleanly replace it. Append
        // nothing - the client's bad-JSON path will surface an error with status.
        return;
    }
    header('Content-Type: application/json');
    http_response_code(500);
    echo json_encode(
        ['error' => 'The request failed with an internal error.'],
        JSON_UNESCAPED_SLASHES
    );
}

if (!defined('UR_HANDLER_TESTING')) {
    register_shutdown_function('ur_fatal_shutdown_handler');
    ur_handle_request();
}
