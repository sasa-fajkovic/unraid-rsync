<?php

declare(strict_types=1);

/**
 * Rsync.php - build the rsync invocation as an ARGV ARRAY (never a shell
 * string) from a job's whitelisted options, and map the resulting exit code to
 * a run state.
 *
 * Why argv, never a string: a shell string would let any path/flag/secret be
 * re-parsed by /bin/sh, which is the classic rsync command-injection footgun
 * (CVE-2019-3463 and friends). We compose a plain string[] and hand it to
 * proc_open WITHOUT a shell, so nothing the user typed is ever word-split,
 * glob-expanded, or treated as a flag by the shell.
 *
 * This class is split into:
 *   - PURE composition (buildArgv, optionTokens, logLevelFlags, exitToState):
 *     no I/O, no live system, unit-tested by asserting on the returned arrays.
 *   - A thin run() seam that spawns the process; the spawn is injectable
 *     ($runner) so tests can supply a fake rsync and assert on argv + drive the
 *     exit code without a real binary.
 *
 * SCOPE: only the whitelisted, structured options object is mapped to
 * tokens. There is deliberately no free-form flag string anywhere in the
 * plugin, so an unlisted flag simply cannot be emitted - the map below is the
 * single source of truth, and it mirrors the keys Job.php normalises and
 * _options_form.php renders.
 */

require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Job.php';
require_once __DIR__ . '/Credentials.php';
require_once __DIR__ . '/ProcIO.php';
require_once __DIR__ . '/Util.php';
require_once __DIR__ . '/Logger.php';

class Rsync
{
    /**
     * Whitelisted BOOLEAN option key -> rsync flag. Mirrors
     * Job::BOOL_OPTION_KEYS exactly; a key present here but absent there (or
     * vice versa) would be a bug. The test suite asserts the two stay aligned
     * (RsyncTest::testWhitelistKeysMatchJobModel).
     *
     * @var array<string,string>
     */
    const BOOL_FLAGS = [
        'recursive'       => '-r',
        'archive'         => '-a',
        'compress'        => '-z',
        'humanReadable'   => '-h',
        'times'           => '-t',
        'omitDirTimes'    => '-O',
        'omitLinkTimes'   => '-J',
        'perms'           => '-p',
        'owner'           => '-o',
        'group'           => '-g',
        // -D is the pair --devices --specials; it has no long positive form in
        // rsync's option table, and its negation --no-D clears both.
        'devices'         => '-D',
        'xattrs'          => '-X',
        'acls'            => '-A',
        'symlinks'        => '-l',
        'hardlinks'       => '-H',
        'sparse'          => '-S',
        'numericIds'      => '--numeric-ids',
        'partial'         => '--partial',
        'inplace'         => '--inplace',
        'checksum'        => '-c',
        'update'          => '-u',
        'wholeFile'       => '-W',
        'sizeOnly'        => '--size-only',
        'ignoreExisting'  => '--ignore-existing',
        'delete'          => '--delete',
        'deleteExcluded'  => '--delete-excluded',
        'mkpath'          => '--mkpath',
    ];

    /**
     * Whitelisted SCALAR value key -> rsync long-flag stem. Each emits
     * `<flag>=<value>` only when the stored value is a non-empty string.
     * `backupDir` additionally pulls in a bare `--backup` (rsync requires
     * --backup for --backup-dir to take effect).
     *
     * @var array<string,string>
     */
    const SCALAR_FLAGS = [
        'maxDelete'      => '--max-delete',
        'bwlimit'        => '--bwlimit',
        'timeout'        => '--timeout',
        'contimeout'     => '--contimeout',
        'maxSize'        => '--max-size',
        'minSize'        => '--min-size',
        'chmod'          => '--chmod',
        'tempDir'        => '--temp-dir',
        'backupDir'      => '--backup-dir',
        'compressLevel'  => '--compress-level',
        'modifyWindow'   => '--modify-window',
        // The rsync binary on the REMOTE host. Unlike every other scalar here,
        // this value is handed to the far side to invoke, so Job::validate
        // constrains it to a bare absolute path (no spaces/shell characters).
        'remoteRsyncPath' => '--rsync-path',
        'protocol'       => '--protocol',
    ];

    /**
     * The options `-a` IMPLIES, mapped to the flag that turns each back OFF.
     *
     * rsync applies -a at PARSE TIME (options.c `case 'a'`: it sets recurse,
     * preserve_links, preserve_perms, preserve_mtimes, preserve_gid,
     * preserve_uid, preserve_devices and preserve_specials), so merely OMITTING
     * the positive flag for an option the user unticked does NOTHING - -a has
     * already turned it on. The only way to turn one back off is an explicit
     * --no-* AFTER the -a, which is why optionTokens() emits these immediately
     * after -a. From the man page: "The order of the options is important: if
     * you specify --no-r -a, the -r option would end up being turned on, the
     * opposite of -a --no-r."
     *
     * Every key here must also be a key of BOOL_FLAGS (asserted by
     * RsyncTest::testArchiveImpliedKeysAreAllRealBooleanOptions).
     *
     * @var array<string,string>
     */
    const ARCHIVE_IMPLIED = [
        'recursive' => '--no-recursive',
        'symlinks'  => '--no-links',
        'perms'     => '--no-perms',
        'times'     => '--no-times',
        'owner'     => '--no-owner',
        'group'     => '--no-group',
        'devices'   => '--no-D',
    ];

    /**
     * Filter rule type -> rsync flag. Each stored filter emits one
     * `<flag>=<pattern>` token, IN STORED ORDER - see optionTokens().
     *
     * @var array<string,string>
     */
    const FILTER_FLAGS = [
        'include' => '--include',
        'exclude' => '--exclude',
    ];

    /** --timeout (seconds) for an rsync daemon transfer whose options leave it blank. */
    const DAEMON_DEFAULT_TIMEOUT = 900;

    /**
     * The canonical rsync binary location. rsync ships in Unraid's BASE OS at
     * /usr/bin/rsync, so it is ALWAYS present on a healthy system - the plugin
     * deliberately does NOT install rsync (there is no clean Slackware artifact
     * to pin, and a bundled copy would shadow the base binary). We only guard
     * against a broken/misconfigured system with a defensive presence check
     * (rsyncAvailable() below).
     *
     * Overridable for tests via $rsyncPathOverride so the run path can be driven
     * with a present/absent binary without touching the real /usr/bin/rsync.
     */
    const RSYNC_PATH = '/usr/bin/rsync';

    /**
     * Optional explicit rsync path override (tests set this; '' simulates a
     * missing binary). When null, rsyncPath() returns the RSYNC_PATH constant.
     *
     * @var string|null
     */
    public static ?string $rsyncPathOverride = null;

    /** Resolve the rsync binary path to check/run (honours the test override). */
    public static function rsyncPath(): string
    {
        if (static::$rsyncPathOverride !== null) {
            return (string) static::$rsyncPathOverride;
        }
        return self::RSYNC_PATH;
    }

    /**
     * True when the rsync binary is present and executable. rsync is part of
     * Unraid's base OS, so this should normally always be true; a false here
     * means the system is misconfigured. PURE-ish: a single is_executable()
     * stat, no process spawned. Overridable via $rsyncPathOverride / the
     * isExecutable() seam.
     */
    public static function rsyncAvailable(): bool
    {
        $path = static::rsyncPath();
        if ($path === '') {
            return false;
        }
        return static::isExecutable($path);
    }

    /** The user-facing message logged when rsync is missing from the base OS. */
    public static function rsyncMissingMessage(): string
    {
        return 'rsync not found at ' . static::rsyncPath()
            . ' - it is normally part of Unraid; your system may be misconfigured.';
    }

    /**
     * The first line of `rsync --version` (e.g. "rsync  version 3.2.7 ...") for
     * display on the Status tab, or '' when rsync is absent / the probe fails.
     * The version probe is injectable via the runVersionProbe() seam so the UI
     * helper is testable without spawning a process.
     */
    public static function rsyncVersionLine(): string
    {
        if (!static::rsyncAvailable()) {
            return '';
        }
        return Util::firstLine(static::runVersionProbe(static::rsyncPath()));
    }

    /**
     * is_executable() seam (overridable in tests). Kept protected so a test
     * subclass can simulate present/absent without touching the filesystem.
     */
    protected static function isExecutable(string $path): bool
    {
        return is_executable($path);
    }

    /** Wall-clock limit on the `rsync --version` probe, in seconds; tests lower it. */
    public static int $versionProbeTimeout = 10;

    /**
     * Run `<rsync> --version` (no shell) and return its STDOUT (rsync prints its
     * version banner to stdout), or '' when it did not finish within
     * $versionProbeTimeout. Both pipes are drained together and the child is
     * killed and reaped past the deadline (ProcIO::capture), so the Status tab
     * can never wedge a php-fpm worker on it. Overridable in tests.
     */
    protected static function runVersionProbe(string $rsyncPath): string
    {
        [, $stdout, , $timedOut] = ProcIO::capture([$rsyncPath, '--version'], null, static::$versionProbeTimeout);
        return $timedOut ? '' : $stdout;
    }

    // --- Run state names (also used in the run summary on /boot). ---
    const STATE_SUCCESS = 'SUCCESS';
    const STATE_WARNING = 'WARNING';
    const STATE_PARTIAL = 'PARTIAL';
    const STATE_TIMEOUT = 'TIMEOUT';
    const STATE_ABORTED = 'ABORTED';
    const STATE_FAILED  = 'FAILED';
    const STATE_PENDING = 'PENDING';   // never run; represented by NO summary.
    const STATE_SKIPPED = 'SKIPPED';   // a scheduled run that found the job still running; History only.
    const STATE_CRASHED = 'CRASHED';   // the runner died mid-run; summary only (its History record is FAILED/crashed).

    /**
     * Resolve the EFFECTIVE rsync options for a job: when useGlobalDefaults is
     * on, the job uses the global default options; otherwise its own options.
     * Both are run through Config::mergeRsyncOptions so the shape is always the
     * full, canonical whitelist (no missing keys).
     *
     * @param array<string,mixed> $job    a (normalised) job
     * @param array<string,mixed> $global the config's `global` block
     * @return array<string,mixed>
     */
    public static function effectiveOptions(array $job, array $global): array
    {
        $useGlobal = !empty($job['useGlobalDefaults']);
        if ($useGlobal) {
            $opts = (isset($global['defaultRsyncOptions']) && is_array($global['defaultRsyncOptions']))
                ? $global['defaultRsyncOptions']
                : [];
        } else {
            $opts = (isset($job['rsyncOptions']) && is_array($job['rsyncOptions']))
                ? $job['rsyncOptions']
                : [];
        }
        return Config::mergeRsyncOptions($opts);
    }

    /**
     * Map a (canonical) options object to its rsync flag tokens: booleans (in
     * BOOL_FLAGS order, with any -a negations right after -a), then scalars
     * (SCALAR_FLAGS order), then the filter rules IN STORED ORDER. PURE.
     *
     * Only two things here are order-SENSITIVE to rsync, and both are load-
     * bearing: the --no-* negations must follow -a, and the filter rules must
     * keep the order the user put them in. Everything else is emitted at most
     * once and rsync does not care where it lands.
     *
     * @param array<string,mixed> $opts a canonical whitelist options object
     * @param string|null $transport the transport these options will run under,
     *        when the caller knows it. null = unknown (the Global Settings
     *        preview, whose block is shared by jobs of every transport), which
     *        emits every whitelisted option exactly as before. Exactly ONE
     *        option depends on it: --contimeout, which rsync refuses outright on
     *        anything but a daemon connection (main.c:1558, exit 1 RERR_SYNTAX),
     *        so it is dropped for any non-DAEMON value; and a DAEMON value with
     *        no --timeout gets DAEMON_DEFAULT_TIMEOUT. The gate lives HERE and
     *        not in buildArgv so the live options preview - which calls this
     *        mapper directly, and whose whole point is to show what will really
     *        run - cannot disagree with the argv that really runs.
     * @return array<int,string>
     */
    public static function optionTokens(array $opts, ?string $transport = null): array
    {
        if ($transport !== null && strtoupper(trim($transport)) !== 'DAEMON') {
            unset($opts['contimeout']);
        }
        // A daemon transfer has no ServerAlive to notice a stalled rsyncd, which
        // then holds the job lock forever and every scheduled run is skipped.
        if ($transport !== null && strtoupper(trim($transport)) === 'DAEMON' && trim((string) ($opts['timeout'] ?? '')) === '') {
            $opts['timeout'] = (string) self::DAEMON_DEFAULT_TIMEOUT;
        }

        $tokens = [];

        foreach (self::BOOL_FLAGS as $key => $flag) {
            if (!empty($opts[$key])) {
                $tokens[] = $flag;
            }
            // Negate anything -a implies but the user left off. Emitted here,
            // directly after the -a token, because a --no-* only wins if rsync
            // parses it AFTER the -a that set it (see ARCHIVE_IMPLIED). An
            // implied option that IS on needs nothing: -a already turned it on,
            // and its own positive flag is emitted by this same loop.
            if ($key === 'archive' && !empty($opts['archive'])) {
                foreach (self::ARCHIVE_IMPLIED as $impliedKey => $noFlag) {
                    if (empty($opts[$impliedKey])) {
                        $tokens[] = $noFlag;
                    }
                }
            }
        }

        foreach (self::SCALAR_FLAGS as $key => $flag) {
            $val = isset($opts[$key]) ? trim((string) $opts[$key]) : '';
            if ($val === '') {
                continue;
            }
            // backup-dir only works in tandem with --backup; add it once, just
            // before the --backup-dir token, so rsync actually keeps backups.
            if ($key === 'backupDir') {
                $tokens[] = '--backup';
            }
            $tokens[] = $flag . '=' . $val;
        }

        // Filter rules, in STORED ORDER. rsync builds one ordered filter list
        // and acts on the FIRST rule that matches, so this loop must never
        // reorder or group by type: emitting all the excludes before all the
        // includes is exactly what made `exclude *` + `include A*` transfer
        // nothing (issue #128).
        foreach (Config::normalizeFilters($opts['filters'] ?? []) as $entry) {
            $tokens[] = self::FILTER_FLAGS[$entry['type']] . '=' . $entry['pattern'];
        }

        return $tokens;
    }

    /**
     * The verbosity flags for a log level. PURE. Always paired with
     * --log-file=<runlog> by buildArgv(); these are only the verbosity/info
     * tokens, per the plan's "Log levels -> flags" table.
     *
     * `--log-file-format=` (EMPTY value) is the ONLY thing that silences the
     * per-file lines. -v/-q control rsync's STDOUT; the --log-file fd has its
     * own format, defaulting to "%i %n%L", and rsync writes a line per
     * transferred file through it REGARDLESS of -v or -q. Verified against
     * rsync 3.5.0: at `quiet` (-q) the run log still listed every file, which
     * is why the level that promised the least output produced a full listing.
     * An empty --log-file-format drops those lines and keeps the errors and the
     * end-of-run summary.
     *
     * `summary` therefore carries NO -v at all (nothing per-file on stdout
     * either) and no stats2 (the log-file fd already writes the one-line
     * "sent/received/total size" summary, so asking for stats2 would print the
     * whole block a second time). What is left is --info=progress2's single
     * overall-progress line, which Logger::sink() collapses to one line per 5%
     * or 30s - the forum request this level exists for.
     *
     * @return array<int,string>
     */
    public static function logLevelFlags(string $logLevel, string $statsMode = 'current'): array
    {
        $statsMode = Config::normalizeStatsMode($statsMode);
        switch ($logLevel) {
            case 'quiet':
                return ['-q', '--log-file-format='];
            case 'summary':
                return ['--info=progress2', '--log-file-format='];
            case 'verbose':
                if ($statsMode === 'legacy') {
                    return ['-vv', '--info=progress2', '--stats', '--itemize-changes'];
                }
                if ($statsMode === 'none') {
                    return ['-vv', '--info=progress2', '--itemize-changes'];
                }
                return ['-vv', '--info=progress2,stats2', '--itemize-changes'];
            case 'debug':
                return ['-vvv', '--debug=all', '--stderr=all'];
            case 'normal':
            default:
                if ($statsMode === 'legacy') {
                    return ['-v', '--info=progress2', '--stats'];
                }
                if ($statsMode === 'none') {
                    return ['-v', '--info=progress2'];
                }
                return ['-v', '--info=stats2,progress2'];
        }
    }

    /**
     * Compose the FULL rsync argv array for a single source->dest pair.
     *
     * Order:
     *   <rsyncPath()>                              (the resolved binary, default /usr/bin/rsync)
     *   <whitelisted option tokens>
     *   <extra tokens>                             (code-computed, extraTokens())
     *   <log-level verbosity flags>
     *   --log-file=<runLog>
     *   [--dry-run]                                (when $dryRun)
     *   --port=N [--password-file=<path>]          (DAEMON transport only)
     *     - or -
     *   -e <dashE>                                 (SSH transport only)
     *   --
     *   <src> <dest>
     *
     * The leading `--` ends rsync option parsing so a path beginning with '-'
     * can never be read as a flag (option-injection guard on top of Job.php's
     * path guardrails). PASSWORD auth adds NOTHING to this argv: it is carried
     * entirely by the child ENVIRONMENT (Ssh::buildAuthEnv), so there is no
     * wrapper program to prepend (see Ssh.php). A DAEMON module secret is the
     * one exception, and even there only the PATH of a 0600 tmpfs file reaches
     * the argv - never the secret itself.
     *
     * @param array<string,mixed> $opts    canonical whitelist options
     * @param string              $logLevel one of Job::LOG_LEVELS
     * @param string              $runLog   absolute path of the per-run log file
     * @param string              $src      source operand (already direction-resolved)
     * @param string              $dest     destination operand
     * @param array{
     *   dashE?: string,
     *   sshEnv?: array<string,string>,
     *   daemon?: bool,
     *   daemonPort?: int,
     *   passwordFile?: string
     * }|null $ssh
     *        Transport pieces. null/[] for LOCAL transport. SSH sets dashE +
     *        sshEnv (Ssh::materialize). DAEMON sets daemon=true, daemonPort,
     *        passwordFile ('' for an anonymous module) and sshEnv=[]. `daemon`
     *        and `dashE` are MUTUALLY EXCLUSIVE by construction below.
     * @param bool                $dryRun
     * @param array<int,string>   $extraTokens code-computed tokens, see extraTokens()
     * @return array<int,string>
     */
    public static function buildArgv(
        array $opts,
        string $logLevel,
        string $runLog,
        string $src,
        string $dest,
        ?array $ssh = null,
        bool $dryRun = false,
        array $extraTokens = []
    ): array {
        $dashE = '';
        if (is_array($ssh) && isset($ssh['dashE']) && is_string($ssh['dashE'])) {
            $dashE = $ssh['dashE'];
        }
        $daemon = is_array($ssh) && !empty($ssh['daemon']);

        // --contimeout is a HARD FAILURE on every non-daemon transfer: rsync
        // main.c:1558 prints "The --contimeout option may only be used when
        // connecting to an rsync daemon." and exit_cleanup(RERR_SYNTAX). It is
        // reached for remote-shell AND local transfers - only the daemon socket
        // path returns earlier, at main.c:1550. optionTokens() owns that gate
        // (see its $transport parameter) so the live preview and this argv are
        // produced by one rule instead of two. buildArgv only ever knows
        // daemon-or-not; every non-DAEMON label drops the option identically,
        // so 'SSH' stands in for LOCAL too. The option stays in the whitelist,
        // so no stored value is lost, and Job::validate warns at save time.
        $optionTransport = $daemon ? 'DAEMON' : 'SSH';

        $argv = [];

        // Use the SAME resolved binary the presence check validates
        // (rsyncPath(), default /usr/bin/rsync) as argv[0], rather than the bare
        // name "rsync" resolved via PATH. This closes a gap where rsyncAvailable()
        // could pass for /usr/bin/rsync while a different "rsync" earlier on PATH
        // actually ran (a PATH-hijack vector), and makes $rsyncPathOverride affect
        // the real run, not just the check. proc_open is fed the argv array
        // without a shell, so this absolute path is exec'd directly.
        $argv[] = self::rsyncPath();

        foreach (self::optionTokens($opts, $optionTransport) as $tok) {
            $argv[] = $tok;
        }
        foreach (self::extraTokens($extraTokens) as $tok) {
            $argv[] = $tok;
        }
        // A DRY RUN is never quieter than `normal`. The quiet levels suppress
        // exactly the per-file lines a dry run exists to show: at `summary` a
        // `--delete` preview named neither a file nor a deletion nor even a
        // count (no stats2), so the Dry-run button - the repo's destructive-
        // change safety affordance - reported nothing at all. Verified against
        // rsync 3.5.0. This is the only place a level is overridden; the job's
        // stored level is untouched.
        $effectiveLevel = ($dryRun && in_array($logLevel, ['quiet', 'summary'], true))
            ? 'normal'
            : $logLevel;
        foreach (self::logLevelFlags($effectiveLevel, Config::normalizeStatsMode($opts['statsMode'] ?? null)) as $tok) {
            $argv[] = $tok;
        }

        // Kept for DAEMON transport too, deliberately. rsyncd.conf.5 says a
        // daemon forcibly refuses log-file*, but server_options() (options.c,
        // 415 lines) never emits --log-file, so it is never transmitted to the
        // far side and the refusal is unreachable. Client-side --log-file is
        // local-only (-M/--remote-option is the forwarding path). Do NOT add a
        // transport gate here - it would change SSH and LOCAL argv bytes for no
        // reason. The same proof covers --rsync-path, which is simply inert on
        // daemon transport rather than an error.
        $argv[] = '--log-file=' . $runLog;
        // A fixed plugin flag, not an option: stdout otherwise escapes UTF-8
        // names as \#ooo while the --log-file lines beside them do not.
        $argv[] = '--8-bit-output';

        if ($dryRun) {
            $argv[] = '--dry-run';
        }

        if ($daemon) {
            // ALWAYS emit --port, with no "only if != 873" branch: one less
            // branch, and a port-22 mistake becomes visible in the run log
            // instead of silent. A "host::module" operand cannot carry an
            // inline port (parse_hostspec is called with a NULL port_ptr for
            // the bare hostspec form), so this flag is the only way to say it.
            $argv[] = '--port=' . (int) ($ssh['daemonPort'] ?? Credentials::RSYNCD_PORT);
            $passwordFile = (string) ($ssh['passwordFile'] ?? '');
            if ($passwordFile !== '') {
                // Only the PATH reaches the argv; the secret itself never does.
                // RSYNC_PASSWORD is deliberately not used - rsync.1 warns that
                // environment variables can be world-visible.
                $argv[] = '--password-file=' . $passwordFile;
            }
        } elseif ($dashE !== '') {
            // elseif, not a second if: this is what makes daemon-over-remote-
            // shell structurally unreachable. rsync does not reject `-e` beside
            // a "host::module" operand - it silently switches transport
            // (main.c:1435), which would send the module secret to whatever the
            // default remote shell reaches.
            $argv[] = '-e';
            $argv[] = $dashE;
        }

        $argv[] = '--';
        $argv[] = $src;
        $argv[] = $dest;

        return $argv;
    }

    const MAX_LINK_DEST = 20;

    /**
     * Validate code-computed tokens for buildArgv(). This is NOT a user option
     * path: the whitelist stays closed, so anything but --link-dest=<abs path>
     * (at most MAX_LINK_DEST, rsync's own limit) and one --info=stats2 throws.
     *
     * @param array<mixed> $tokens
     * @return array<int,string>
     * @throws InvalidArgumentException
     */
    public static function extraTokens(array $tokens): array
    {
        $linkDests = 0;
        $stats2 = false;
        foreach ($tokens as $tok) {
            if ($tok === '--info=stats2' && !$stats2) {
                $stats2 = true;
                continue;
            }
            if (!is_string($tok) || !str_starts_with($tok, '--link-dest=')) {
                throw new InvalidArgumentException('extra rsync token not allowed: ' . var_export($tok, true));
            }
            $path = substr($tok, strlen('--link-dest='));
            if (
                !str_starts_with($path, '/')
                || preg_match('/[\x00-\x1f\x7f]/', $path)
                || in_array('..', explode('/', $path), true)
            ) {
                throw new InvalidArgumentException('--link-dest needs an absolute path without control characters or "..": ' . var_export($path, true));
            }
            if (++$linkDests > self::MAX_LINK_DEST) {
                throw new InvalidArgumentException('at most ' . self::MAX_LINK_DEST . ' --link-dest tokens');
            }
        }
        return array_values($tokens);
    }

    /**
     * argv for a small auxiliary rsync over a job's transport - the run-time
     * destination checks. It carries the transfer's --rsync-path and transport
     * pieces (-e, or --port/--password-file) and none of its other options.
     *
     * @param array<int,string>        $flags    leading flags (e.g. --list-only)
     * @param array<string,mixed>      $opts     the job's EFFECTIVE options
     * @param array<string,mixed>|null $ssh      transport pieces, as buildArgv()
     * @param array<int,string>        $operands placed after `--`
     * @return array<int,string>
     */
    public static function auxArgv(array $flags, array $opts, ?array $ssh, array $operands): array
    {
        $argv = array_merge([self::rsyncPath()], $flags);
        $remoteRsync = trim((string) ($opts['remoteRsyncPath'] ?? ''));
        if ($remoteRsync !== '') {
            $argv[] = '--rsync-path=' . $remoteRsync;
        }
        if (is_array($ssh) && !empty($ssh['daemon'])) {
            $argv[] = '--port=' . (int) ($ssh['daemonPort'] ?? Credentials::RSYNCD_PORT);
            if ((string) ($ssh['passwordFile'] ?? '') !== '') {
                $argv[] = '--password-file=' . $ssh['passwordFile'];
            }
        } elseif (is_array($ssh) && (string) ($ssh['dashE'] ?? '') !== '') {
            $argv[] = '-e';
            $argv[] = (string) $ssh['dashE'];
        }
        $argv[] = '--';
        return array_merge($argv, $operands);
    }

    /**
     * Map a process exit code (or terminating signal, encoded as 128+signal by
     * the shell convention) to a run state. PURE.
     *
     *   0          -> SUCCESS
     *   24, 25     -> WARNING   (24: files vanished; 25: --max-delete limit hit)
     *   23         -> PARTIAL   (partial transfer due to some files/attrs)
     *   30, 35     -> TIMEOUT   (30: I/O timeout; 35: --contimeout reached)
     *   20, 143    -> ABORTED   (20: SIGUSR1/SIGINT/SIGTERM seen by rsync;
     *                            143 = 128+15, killed by SIGTERM - our abort path)
     *   anything else -> FAILED
     *
     * @return string one of the STATE_* constants (never STATE_PENDING).
     */
    public static function exitToState(int $exitCode): string
    {
        switch ($exitCode) {
            case 0:
                return self::STATE_SUCCESS;
            case 24:
            case 25:
                return self::STATE_WARNING;
            case 23:
                return self::STATE_PARTIAL;
            case 30:
            case 35:
                return self::STATE_TIMEOUT;
            case 20:
            case 143: // 128 + SIGTERM(15): the abort path SIGTERMs rsync.
                return self::STATE_ABORTED;
            default:
                return self::STATE_FAILED;
        }
    }

    /** Short meanings of rsync's exit values (rsync(1) EXIT VALUES) for notifications. */
    const EXIT_MEANINGS = [
        0   => 'success',
        1   => 'syntax or usage error',
        2   => 'protocol incompatibility',
        3   => 'errors selecting input/output files or dirs',
        4   => 'requested action not supported',
        5   => 'error starting client-server protocol',
        6   => 'daemon unable to append to log-file',
        10  => 'error in socket I/O',
        11  => 'error in file I/O',
        12  => 'error in rsync protocol data stream',
        13  => 'errors with program diagnostics',
        14  => 'error in IPC code',
        20  => 'received SIGUSR1 or SIGINT',
        21  => 'some error returned by waitpid()',
        22  => 'error allocating core memory buffers',
        23  => 'partial transfer due to error',
        24  => 'files vanished during transfer',
        25  => 'max-delete limit reached, deletions stopped: the destination is incomplete',
        30  => 'timeout in data send/receive',
        35  => 'timeout waiting for daemon connection',
        143 => 'aborted (SIGTERM)',
        255 => 'remote shell (ssh) failed',
    ];

    /**
     * Reduce a set of per-pair exit codes to the single WORST state for the run.
     * "Worst" follows a severity ordering so a run that had one FAILED pair and
     * one SUCCESS pair is reported FAILED. ABORTED outranks everything (the user
     * stopped the run), then FAILED, TIMEOUT, PARTIAL, WARNING, SUCCESS.
     *
     * @param array<int,int> $exitCodes per-pair exit codes (in run order)
     * @return array{state:string,exitCode:int} the worst state + the exit code
     *         that produced it (0 with SUCCESS when no pairs ran).
     */
    public static function worstOutcome(array $exitCodes): array
    {
        // Higher rank = worse.
        $rank = [
            self::STATE_SUCCESS => 0,
            self::STATE_WARNING => 1,
            self::STATE_PARTIAL => 2,
            self::STATE_TIMEOUT => 3,
            self::STATE_FAILED  => 4,
            self::STATE_ABORTED => 5,
        ];

        $worstState = self::STATE_SUCCESS;
        $worstCode  = 0;
        $worstRank  = -1;

        foreach ($exitCodes as $code) {
            $code  = (int) $code;
            $state = self::exitToState($code);
            $r     = $rank[$state] ?? 0;
            if ($r > $worstRank) {
                $worstRank  = $r;
                $worstState = $state;
                $worstCode  = $code;
            }
        }

        return ['state' => $worstState, 'exitCode' => $worstCode];
    }

    const SKIPPED_LINE_PREFIX = 'skipping non-regular file "';

    const SKIPPED_KINDS = 'symlinks, device or special files';

    public static function countSkipped(string $chunk, string &$partial): int
    {
        $lines   = explode("\n", $partial . strtr($chunk, "\r", "\n"));
        $partial = substr((string) array_pop($lines), 0, strlen(self::SKIPPED_LINE_PREFIX));
        return count(array_filter($lines, static fn(string $l): bool => str_starts_with($l, self::SKIPPED_LINE_PREFIX)));
    }

    /**
     * Run an rsync argv array to completion, streaming combined stdout+stderr
     * to a callback line-buffer, and return the exit code. proc_open is fed the
     * ARGV ARRAY directly (no shell), so nothing is re-parsed.
     *
     * The spawn is injectable for tests: set Rsync::$runner to a callable
     * `fn(array $argv, callable $onOutput, ?array $env, ?int $timeoutSec): int`
     * and this method delegates to it instead of touching a real binary. A stub
     * declaring only the first two parameters still works - PHP ignores the
     * extra arguments.
     * The default $runner uses proc_open.
     *
     * @param array<int,string>          $argv     full rsync argv
     * @param callable(string):void|null $onOutput called with each output chunk
     * @param array<string,string>|null  $env      full child environment, or null
     *        to inherit. PASSWORD auth passes the SSH_ASKPASS vars here; rsync
     *        hands them to the ssh it spawns.
     * @param int|null $timeoutSec wall-clock deadline; past it the child is
     *        killed and 35 (RERR_CONTIMEOUT) returned. null = none (transfers).
     * @param (callable():bool)|null $stopWhen polled at least once a second
     *        while the child runs; true stops it (SIGTERM, SIGKILL 5 s later)
     *        and returns its exit code.
     * @return int the process exit code (128+signal when terminated by a signal)
     */
    public static function run(array $argv, ?callable $onOutput = null, ?array $env = null, ?int $timeoutSec = null, ?callable $stopWhen = null): int
    {
        $sink = $onOutput ?? static function (string $_chunk): void {
            // default: discard (the run log is fed by rsync's own --log-file).
        };

        if (self::$runner !== null) {
            return (self::$runner)($argv, $sink, $env, $timeoutSec, $stopWhen);
        }
        return self::defaultRun($argv, $sink, $env, $timeoutSec, $stopWhen);
    }

    /**
     * Injectable process runner. null => use defaultRun (real proc_open).
     * Signature: fn(array $argv, callable(string):void $onOutput, ?array $env, ?int $timeoutSec, ?callable $stopWhen): int
     *
     * @var (\Closure(array<int,string>, callable(string):void, array<string,string>|null, int|null, (callable():bool)|null): int)|null
     */
    public static ?\Closure $runner = null;

    /**
     * The live process runner: proc_open with the argv array (no shell), pumping
     * combined child output to $onOutput and returning the exit code. A negative
     * proc_close result (signalled child) is normalised to 128+signal so the
     * SIGTERM abort path maps cleanly to 143 -> ABORTED.
     *
     * @param array<int,string>        $argv
     * @param callable(string):void     $onOutput
     * @param array<string,string>|null $env full child environment, or null to inherit
     */
    private static function defaultRun(array $argv, callable $onOutput, ?array $env = null, ?int $timeoutSec = null, ?callable $stopWhen = null): int
    {
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $log = false;
        $logPath = '';
        $ownLog = false;
        foreach ($argv as $i => $arg) {
            if (str_starts_with($arg, '--log-file=')) {
                $logPath = substr($arg, strlen('--log-file='));
                $log = Logger::pinnedLogHandle($logPath) ?? false;
                if ($log === false) {
                    $log = Logger::openLog($logPath, 'ab');
                    if ($log === false) {
                        $onOutput("Unable to open the run log safely.\n");
                        return 127;
                    }
                    $ownLog = true;
                    Logger::pinLog($logPath, $log);
                }
                $descriptors[3] = $log;
                // rsync's C fopen() of its own fd 3 reopens the pinned inode, so a
                // parent directory replaced mid-run cannot redirect its writes.
                $argv[$i] = '--log-file=' . (PHP_OS_FAMILY === 'Linux' ? '/proc/self/fd/3' : '/dev/fd/3');
                break;
            }
        }
        try {
            $pipes = [];
            $proc  = @proc_open($argv, $descriptors, $pipes, null, $env);
            if (!is_resource($proc)) {
                $onOutput("Failed to start rsync.\n");
                return 127;
            }

            // Non-blocking reads so a slow/long transfer streams to the log rather
            // than buffering until exit. The shared drain loop selects across stdout
            // and stderr (reading one to EOF first could deadlock). [ROB-01]
            $deadline = $timeoutSec !== null ? microtime(true) + $timeoutSec : null;
            $stopped  = false;
            ProcIO::drainPipes(
                [1 => $pipes[1], 2 => $pipes[2]],
                static function (int $fd, string $chunk) use ($onOutput): void {
                    $onOutput($chunk);
                },
                $deadline,
                $stopWhen === null ? null : static function () use ($stopWhen, &$stopped): bool {
                    return $stopped = (bool) $stopWhen();
                }
            );

            if ($stopped) {
                // 143 as well when a child that survived SIGKILL had to be abandoned.
                return ProcIO::terminate($proc, 5.0) ?? 143;
            }
            if ($deadline !== null && self::waitOrKill($proc, $deadline)) {
                $onOutput("rsync did not finish within $timeoutSec seconds and was stopped.\n");
                return 35;
            }
            return self::reapExitCode($proc);
        } finally {
            if ($ownLog) {
                Logger::unpinLog($logPath);
                fclose($log);
            }
        }
    }

    /**
     * Wait for $proc to exit, or kill it once $deadline passes; true when it was
     * killed (and then already closed or abandoned by ProcIO::terminate). EOF on
     * both pipes is NOT proof the child has exited: one that closes stdout and
     * stderr and lingers would otherwise leave proc_close() blocking.
     *
     * @param resource $proc
     */
    private static function waitOrKill($proc, float $deadline): bool
    {
        if (ProcIO::waitFor($proc, $deadline)[1] === '') {
            return false;
        }
        ProcIO::terminate($proc, 0.0);
        return true;
    }

    /**
     * Close a proc_open handle that has exited (or must be waited for) and return
     * its exit code (ProcIO::reapExitCode, the status captured BEFORE proc_close).
     *
     * @param resource $proc
     */
    private static function reapExitCode($proc): int
    {
        $status = (array) @proc_get_status($proc);
        return ProcIO::reapExitCode($status, proc_close($proc));
    }

    /**
     * Wall-clock budget for the daemon module-listing probe, in seconds. A FIXED
     * constant, deliberately NOT the connection's stored connectTimeout (which
     * mergeConnection clamps to 1-600 and would wedge a php-fpm worker for ten
     * minutes on a black-holed host). Mirrors KeyTools::DISCOVER_TIMEOUT_MAX.
     */
    const DAEMON_PROBE_TIMEOUT = 20;

    /** Effective probe deadline; tests lower it so the deadline tests do not wait 20 s each. */
    public static int $daemonProbeTimeout = self::DAEMON_PROBE_TIMEOUT;

    /** Hard cap on bytes captured from a probe (a hostile or huge daemon MOTD). */
    const DAEMON_PROBE_MAX_BYTES = 65536;

    /**
     * Injectable probe runner, mirroring self::$runner. When set, called as
     * fn(array $argv): array{0:int,1:string} returning [exitCode, combined
     * output] instead of spawning. Tests set this; production leaves it null.
     *
     * @var \Closure|null
     */
    public static ?\Closure $daemonProbeRunner = null;

    /**
     * List an rsync daemon's public modules: `rsync --port=N -- [user@]host::`.
     *
     * PRE-AUTH, and that is not a limitation we can remove: start_daemon()
     * answers a bare module-list request with send_listing() and returns
     * (clientserver.c:1420-1424) BEFORE rsync_module() (:1445) ever reaches
     * auth_server() and its @RSYNCD: AUTHREQD. So a listing NEVER verifies the
     * username or the module secret, and a --password-file here would never be
     * read - it is therefore deliberately absent from the argv below, and the
     * success message says so in as many words.
     *
     * @param array<string,mixed> $conn a MERGED connection (Credentials::mergeConnection)
     * @return array{ok:bool,reason:string,message:string,modules:array<int,string>}
     *         reason: 'ok'|'config'|'unreachable'|'refused'|'timeout'|'error'
     */
    public static function listDaemonModules(array $conn): array
    {
        $host     = trim((string) ($conn['host'] ?? ''));
        $username = trim((string) ($conn['username'] ?? ''));

        $cause = '';
        if ((string) ($conn['transport'] ?? 'SSH') !== 'DAEMON') {
            $cause = 'it does not use rsync daemon (rsyncd) transport.';
        } elseif ($host === '' || $username === '') {
            $cause = 'it needs both a host and a username.';
        } elseif (!Credentials::isSafeDaemonToken($host)) {
            $cause = 'the host is not valid for an rsync daemon operand.';
        } elseif (!Credentials::isSafeDaemonToken($username)) {
            $cause = 'the username is not valid for an rsync daemon operand.';
        }
        if ($cause !== '') {
            return [
                'ok'      => false,
                'reason'  => 'config',
                'message' => 'This Connection is not usable for an rsync daemon probe: ' . $cause,
                'modules' => [],
            ];
        }

        // The `--` ends rsync option parsing so an operand can never be read as
        // a flag, exactly as buildArgv does. No option from the whitelist and no
        // -e: this probe is deliberately the smallest daemon conversation there
        // is. --timeout guards a daemon that accepts the TCP connection and then
        // says nothing; --contimeout guards one that never accepts it.
        $argv = [
            self::rsyncPath(),
            '--contimeout=' . self::$daemonProbeTimeout,
            '--timeout=' . self::$daemonProbeTimeout,
            '--port=' . (int) ($conn['port'] ?? Credentials::RSYNCD_PORT),
            '--',
            $username . '@' . $host . '::',
        ];

        $timedOut = false;
        if (static::$daemonProbeRunner !== null) {
            $probe = (static::$daemonProbeRunner)($argv);
            $exit  = (int) ($probe[0] ?? 1);
            $out   = (string) ($probe[1] ?? '');
        } else {
            $descriptors = [
                0 => ['file', '/dev/null', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $pipes = [];
            $proc  = @proc_open($argv, $descriptors, $pipes, null, null);
            if (!is_resource($proc)) {
                return [
                    'ok'      => false,
                    'reason'  => 'error',
                    'message' => 'Could not start rsync to probe the daemon.',
                    'modules' => [],
                ];
            }

            $out      = '';
            $captured = 0;
            $deadline = microtime(true) + self::$daemonProbeTimeout;
            ProcIO::drainPipes(
                [1 => $pipes[1], 2 => $pipes[2]],
                static function (int $fd, string $chunk) use (&$out, &$captured): void {
                    // Cap INSIDE the callback, never by trimming afterwards: a
                    // hostile daemon can stream an unbounded MOTD, and this runs
                    // in a php-fpm worker.
                    $room = self::DAEMON_PROBE_MAX_BYTES - $captured;
                    if ($room <= 0) {
                        return;
                    }
                    $take      = substr($chunk, 0, $room);
                    $out      .= $take;
                    $captured += strlen($take);
                },
                $deadline
            );

            // drainPipes honours the deadline but never touches the process
            // handle: a lingering child would wedge this php-fpm worker in
            // proc_close(), exactly what DAEMON_PROBE_TIMEOUT exists to prevent.
            $timedOut = self::waitOrKill($proc, $deadline);
            $exit     = $timedOut ? 35 : self::reapExitCode($proc);
        }

        if ($timedOut) {
            // Our own wall-clock kill wins over whatever code the reap reported
            // (137 from the SIGKILL, most likely) - we know why it died.
            $exit = 35;
        }

        switch ($exit) {
            case 0:
                $reason = 'ok';
                break;
            case 30:  // RERR_TIMEOUT
            case 35:  // RERR_CONTIMEOUT
            case 143: // 128 + SIGTERM
                $reason = 'timeout';
                break;
            case 5:   // RERR_STARTCLIENT
            case 10:  // RERR_SOCKETIO
                $reason = 'unreachable';
                break;
            case 1:   // RERR_SYNTAX
            case 2:   // RERR_PROTOCOL - e.g. an sshd answering on this port
            case 4:   // RERR_UNSUPPORTED
                $reason = 'refused';
                break;
            default:
                $reason = 'error';
                break;
        }

        if ($reason !== 'ok') {
            $messages = [
                'unreachable' => 'Could not reach the rsync daemon. Check the host, the port and the network.',
                'timeout'     => 'The rsync daemon did not answer within ' . self::$daemonProbeTimeout . ' seconds.',
                'refused'     => 'The rsync daemon answered but refused the request (rsync exit ' . $exit . ').'
                    . ' Check that the daemon is really rsyncd and not an SSH server.',
                'error'       => 'The rsync daemon probe failed (rsync exit ' . $exit . ').',
            ];
            return ['ok' => false, 'reason' => $reason, 'message' => $messages[$reason], 'modules' => []];
        }

        $modules = self::parseModuleListing($out);
        $note    = ' NOTE: a module listing is answered BEFORE authentication, so this does NOT verify'
            . ' the username or the module secret. Run a dry-run to test those.';
        $message = ($modules === [])
            ? 'Connected to the rsync daemon, but it listed no public modules'
                . ' (a module can be hidden with "list = no").' . $note
            : 'Connected to the rsync daemon and listed ' . count($modules) . ' module(s): '
                . implode(', ', $modules) . '.' . $note;

        return ['ok' => true, 'reason' => 'ok', 'message' => $message, 'modules' => $modules];
    }

    /**
     * Pull the module names out of a daemon listing. send_listing() emits one
     * "%-15s\t%s\n" line per listed module (clientserver.c:1261-1272), so the
     * name is everything before the first tab; anything else on the stream (the
     * daemon's MOTD, an @RSYNCD line, rsync's own diagnostics) is noise the name
     * regex below drops rather than trust - no separate '@' test, that branch
     * was unreachable, since '@' already fails the regex's first character. PURE.
     *
     * @return array<int,string>
     */
    private static function parseModuleListing(string $out): array
    {
        $modules = [];
        foreach (explode("\n", $out) as $line) {
            // A listing is answered before auth, so anyone who can reach the
            // port can put text here: cap the list rather than mirror whatever
            // arrives into the UI.
            if (count($modules) >= 200) {
                break;
            }
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $tab  = strpos($line, "\t");
            $name = trim($tab === false ? $line : substr($line, 0, $tab));
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $name)) {
                $modules[] = $name;
            }
        }
        return $modules;
    }
}
