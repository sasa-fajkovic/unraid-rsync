<?php
/**
 * _options_form.php - shared renderer for the whitelisted rsync-options control
 * set. Used both by the Global Settings tab (as global.defaultRsyncOptions,
 * which seeds new jobs) and per-job on the Jobs tab.
 *
 * It renders ONLY the curated whitelist: boolean flags as checkboxes and
 * value inputs next to the flags that take an argument. There is deliberately
 * no free-form flag string anywhere. This file only renders them; mapping a
 * key to its rsync argv token is Rsync::optionTokens().
 *
 * NATIVE LOOK. The options are laid out in Unraid's native two-column settings
 * style: every option is a definition-list row (<dl><dt>label</dt><dd>control
 * </dd></dl>), exactly like DiskSettings/DockerSettings, so the grid columns,
 * spacing and label alignment come from the inherited dynamix stylesheet
 * (default-base.css `dl/dt/dd`) and the page blends in with the rest of Unraid.
 *
 * NATIVE INLINE HELP. Each row carries a subtle "?" affordance that is hidden
 * until you hover (or keyboard-focus) the row, mirroring how native settings
 * pages reveal help. Clicking it toggles a real <blockquote class="inline_help">
 * blue callout - the same element + class Unraid's Markdown.php emits for a
 * "> help" line, so it picks up the stock blue box styling (--blue-100 fill,
 * --blue-200 top/bottom rules) verbatim. The "?" is deliberately NOT a <button>
 * (the webGui base stylesheet renders every <button> as a big, bordered,
 * uppercase pill - that is what produced the previous "orange HELP button"); it
 * is a small inline span with role="button" so it stays a lightweight icon.
 *
 * The descriptions live in ur_option_help() so they are unit-testable (one per
 * whitelist key) and the same help appears in BOTH the Global Settings defaults
 * form and the per-job options block, since both include this shared partial.
 *
 * Every rendered value is escaped with htmlspecialchars (via the ur_h helper)
 * - no raw interpolation of user data into HTML.
 *
 * The field-name PREFIX lets the same markup live under different POST paths,
 * e.g.:
 *   global[defaultRsyncOptions]            (Global Settings tab)
 *   jobs[3][rsyncOptions]                  (a per-job options block)
 * so the nested names round-trip straight back into $_POST for the handler.
 */

if (!function_exists('ur_h')) {
    /** htmlspecialchars shorthand - escape a value for safe HTML output. */
    function ur_h($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

require_once __DIR__ . '/../include/Config.php';
require_once __DIR__ . '/../include/Credentials.php';
// For the server-rendered initial state of the options preview, so a page with
// many job cards costs zero requests on load (the script only re-previews a
// block the user actually edits).
require_once __DIR__ . '/../include/Rsync.php';
require_once __DIR__ . '/../include/PageHelpers.php';

if (!function_exists('ur_push_secrets_dir_override')) {
    /**
     * Point Credentials at the configured secrets dir (if any) so a page-render
     * read resolves credentials.json from the SAME place handler.php's AJAX
     * actions and the Runner write it. Mirrors the push in
     * handler.php's ur_dispatch() / Runner::run(); '' => the default /boot dir.
     *
     * Every page body that calls Credentials::load() for display must call this
     * first - without it, a custom global.secretsDir makes the Credentials /
     * Connections / Jobs tabs look empty even though the data is safely on disk
     * at the configured path (only writes went through the push in handler.php).
     */
    function ur_push_secrets_dir_override(): void
    {
        try {
            $dir = Config::sanitizeSecretsDir(PageHelpers::config()['global']['secretsDir'] ?? '');
        } catch (Throwable $e) {
            $dir = '';
        }
        Credentials::$secretsDirOverride = ($dir !== '') ? $dir : null;
    }
}

if (!function_exists('ur_t')) {
    /**
     * Translation wrapper. Returns HTML, NOT text: Unraid's _()
     * (dynamix/include/Translations.php) ends with a markup pass that turns
     * ' into &apos;, **x** into <b>x</b> and *x* into <i>x</i>.
     *
     * The rule: emit ur_t() / _() output directly into element content, never
     * through ur_h() (that double-encodes: "rsync&apos;s" on screen). Anything
     * that needs escaping - an attribute, a JS string, a mix with user data -
     * takes ur_t_text() and escapes that.
     *
     * Literal asterisks are pre-encoded, so the filter help (a pattern of * in
     * one sentence, A* in another) is not italicised between them. Off the webGui, _() is either missing or
     * PHP's gettext (which Unraid's userland _() cannot coexist with), so the
     * apostrophe pass is reproduced to keep one contract everywhere.
     */
    function ur_t(string $s): string
    {
        $s = str_replace('*', '&#42;', $s);
        if (function_exists('_') && !extension_loaded('gettext')) {
            return _($s);
        }
        return str_replace("'", '&apos;', $s);
    }
}

if (!function_exists('ur_t_text')) {
    /** ur_t() decoded back to plain text, for callers that escape it themselves. */
    function ur_t_text(string $s): string
    {
        return html_entity_decode(ur_t($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}

if (!function_exists('ur_js')) {
    /**
     * json_encode a value for embedding inside an inline <script> block, with the
     * HTML-context hardening flags set so '<', '>', '&', single/double quotes are
     * \u-escaped. This prevents a value containing "</script>" (or quotes that
     * break out of an attribute/string) from terminating the script element -
     * defence in depth for the handler URL + CSRF token we emit as JS vars.
     *
     * @param mixed $value
     */
    function ur_js($value): string
    {
        try {
            return json_encode(
                $value,
                JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR
            );
        } catch (\JsonException $e) {
            // Never emit a bare `var X = ;` (which would break the whole script
            // block). On an encode failure (e.g. invalid UTF-8) fall back to the
            // syntactically-valid JS literal `null`.
            return 'null';
        }
    }
}

if (!function_exists('ur_render_csrf_token')) {
    /**
     * The webGui CSRF token the page echoes into its hidden inputs / JS, or ''
     * when the front controller has not populated $GLOBALS['var'] (e.g. a bare
     * preview). Every page body derived this identically; centralised here so
     * there is one source. The handler still verifies the SUPPLIED token
     * match-ANY against the server-trusted candidates - this is only what the
     * page renders, never the trust decision.
     */
    function ur_render_csrf_token(): string
    {
        if (isset($GLOBALS['var']) && is_array($GLOBALS['var']) && !empty($GLOBALS['var']['csrf_token'])) {
            return (string) $GLOBALS['var']['csrf_token'];
        }
        return '';
    }
}

if (!function_exists('ur_required_mark')) {
    /**
     * The visual "required" cue appended to a mandatory field's label: a red
     * asterisk with a screen-reader hint. Kept in one place so the marker is
     * consistent across the Jobs and Credentials forms, and so it pairs visually
     * with the HTML5 `required` attribute on the corresponding input. Output is
     * static markup (no user data), so it needs no escaping.
     */
    function ur_required_mark(): string
    {
        return ' <abbr class="ur-required" title="' . ur_h(ur_t_text('Required')) . '">*</abbr>';
    }
}

if (!function_exists('ur_option_help')) {
    /**
     * The plain-English help text for every whitelisted rsync option, keyed by
     * the same key the form uses (and that Config::defaultRsyncOptions() defines).
     *
     * Each entry is one or two short sentences: what the option does, the actual
     * rsync flag it maps to (shown in parentheses, e.g. "(-a)"/"(--delete)"), and
     * a caution for the destructive ones. These strings are what the "?" help
     * affordance reveals in a native blue inline_help box next to each control,
     * and they are asserted complete by OptionsFormHelpTest so a future option
     * added without a description fails CI.
     *
     * Kept as a pure function (no output, no webGui dependency) so it is unit
     * testable in isolation. Wrap the returned strings with ur_t_text() at render time
     * for translation; they are stored untranslated here.
     *
     * @return array<string,string> key => description (never empty per key)
     */
    function ur_option_help(): array
    {
        return [
            // --- boolean flags ---------------------------------------------
            'recursive'      => 'Copy directories and everything inside them (-r). Required for any folder backup — without it (and without Archive) rsync copies only the top-level files and silently skips every sub-directory. On by default. Implied by Archive; unticking it while Archive is on sends --no-recursive.',
            'archive'        => 'A faithful clone: recurse into directories and preserve symlinks, permissions, modification times, group, owner and device files (-a). Ticking this turns ON every option in the group below it, all at once. To keep Archive but drop one of them, untick it there and the plugin adds the matching --no- flag (e.g. -a --no-owner --no-group, the usual fix when pushing to a host where you are not root). Off by default in favour of plain Recurse + Preserve times, because owner/group/permission preservation needs root on both ends and can fail across hosts. With it off, a backup leaves out symlinks and device files, and does not keep owners or permissions, unless you tick those options yourself.',
            'compress'       => 'Compress file data while it is in transit (-z). Helps over slow or metered links; little benefit on a fast local network.',
            'humanReadable'  => 'Show sizes in a human-readable format such as 1.5K or 2.3M instead of raw bytes (-h).',
            'times'          => 'Preserve modification times on the destination (-t). Without it, every file looks changed on the next run. Implied by Archive; unticking it while Archive is on sends --no-times.',
            'omitDirTimes'   => 'Do not set modification times on directories, even when Preserve times is on (-O). Enable this if the destination filesystem cannot set times on directories (some network/cloud-backed mounts) and you are seeing directory-time errors or warnings.',
            'omitLinkTimes'  => 'Do not set modification times on symlinks, even when Preserve times is on (-J). Enable this if the destination filesystem cannot set times on symlinks.',
            'perms'          => 'Preserve file permissions on the destination (-p). Implied by Archive — untick it while Archive is on to send --no-perms and let the destination apply its own permissions instead.',
            'owner'          => 'Preserve the owner of each file (-o). Implied by Archive. Needs root on the receiving side: pushing to a normal user account with this on typically fails with a chown error, so untick it (which sends --no-owner) for cross-host backups.',
            'group'          => 'Preserve the group of each file (-g). Implied by Archive. Like Preserve owner, this generally needs privileges on the receiving side — untick it to send --no-group.',
            'devices'        => 'Preserve device files and special files such as sockets and FIFOs (-D). Implied by Archive. Only meaningful when copying a system directory as root; unticking it while Archive is on sends --no-D.',
            'xattrs'         => 'Preserve extended attributes (-X). Both the source and destination filesystems must support xattrs.',
            'acls'           => 'Preserve Access Control Lists (-A). This implies preserving permissions (-p) as well.',
            'symlinks'       => 'Copy symbolic links as symbolic links (-l). When this is off, symlinks are skipped, not followed: they are missing from the backup and the run still ends as Success. The run log and History show how many were skipped. The destination must be able to store symlinks; an SMB mount usually cannot. Implied by Archive; unticking it while Archive is on sends --no-links.',
            'hardlinks'      => 'Detect hard-linked files in the source and re-create those links on the destination (-H).',
            'sparse'         => 'Handle sparse files efficiently so they take up less space on the destination (-S).',
            'numericIds'     => 'Transfer numeric user and group IDs rather than mapping them by name (--numeric-ids). Useful when the two systems do not share users.',
            'partial'        => 'Keep partially transferred files instead of deleting them, so an interrupted transfer can resume (--partial).',
            'inplace'        => 'Write updates directly into the destination file rather than to a temporary copy (--inplace). Saves space but leaves a partly-written file if the transfer is interrupted.',
            'checksum'       => 'Decide whether a file changed by comparing checksums instead of size and modification time (-c). More accurate but reads every file, so it is slower.',
            'update'         => 'Skip any file that is newer on the receiver than on the sender (-u).',
            'wholeFile'      => 'Copy whole files and skip the delta-transfer algorithm (-W). Often faster on a fast local link or local disks.',
            'sizeOnly'       => 'Treat files whose size matches as unchanged, ignoring modification time (--size-only).',
            'ignoreExisting' => 'Skip any file that already exists on the destination; only brand-new files are copied (--ignore-existing).',
            'mkpath'         => 'Create the destination path, including any missing parent directories, before transferring (--mkpath). On by default so backing up to a brand-new target does not fail with a missing-directory error. Needs rsync 3.2.3 or newer on the receiving side — turn it off if a push fails against an older host.',
            // --- destructive flags -----------------------------------------
            'delete'         => 'DELETE files on the destination that no longer exist in the source (--delete). Destructive: it removes data from the destination — pair it with a Max delete cap.',
            'deleteExcluded' => 'Also DELETE files on the destination that match your exclude filter rules (--delete-excluded). Destructive: excluded files are removed from the destination, not just skipped.',
            // --- filter rules ----------------------------------------------
            'filters'        => 'One ordered list of rules deciding which files are transferred. An exclude row skips everything matching its pattern (--exclude=PATTERN); an include row transfers it anyway (--include=PATTERN). ORDER MATTERS: rsync checks the rules top to bottom and acts on the FIRST one that matches, so an include only overrides an exclude if it sits ABOVE it — an exclude of * at the top makes every rule below it pointless. Also note that an excluded directory is never even scanned, so to keep only A* while excluding the rest you need three rows in this order: include */ (so rsync still descends into subdirectories), include A*, exclude *. Use the Add button and the up/down arrows to get the order right.',
            // --- scalar value inputs ---------------------------------------
            'maxDelete'      => 'Refuse to delete more than this many files on the destination (--max-delete=N): the run aborts (exit 25) instead of deleting more. LEAVE BLANK for no cap — any number may be deleted. Note 0 is NOT unlimited: it means delete nothing and only warn. Only applies when a Delete option is on; the form pre-fills 25 as a safe starting point the first time you enable delete.',
            'bwlimit'        => 'Cap the transfer bandwidth in KB/s (--bwlimit=RATE), e.g. 5000 for about 5 MB/s. Leave blank for no limit (full speed).',
            'timeout'        => 'Abort the transfer if no data is sent or received for this many seconds (--timeout=SECONDS). Leave blank for no timeout (wait indefinitely) - except on rsync daemon (rsyncd) transfers, where blank means 900 seconds; enter 0 there to wait indefinitely.',
            'contimeout'     => 'Give up if the connection cannot be established within this many seconds (--contimeout=SECONDS). rsync accepts this ONLY when connecting to an rsync daemon (rsyncd) - it rejects it outright on SSH and Local transfers, so it is dropped for those. Leave blank for no connect timeout.',
            'maxSize'        => 'Skip any file larger than this size (--max-size=SIZE), e.g. 100M or 2G. Leave blank for no maximum (transfer files of any size).',
            'minSize'        => 'Skip any file smaller than this size (--min-size=SIZE), e.g. 10K. Leave blank for no minimum.',
            'remoteRsyncPath' => 'Absolute path to the rsync binary on the REMOTE host (--rsync-path=PATH). Only used by SSH jobs. Set this when the remote host keeps rsync somewhere that is not on its default SSH PATH - common on NAS appliances - and a run fails with "rsync: command not found". Must be a bare absolute path such as /usr/local/bin/rsync: no arguments, spaces or shell characters. Leave blank to let the remote shell find rsync itself. Set as a GLOBAL default it applies to every job, so if your jobs target hosts that keep rsync in different places, set it per job instead.',
            'chmod'          => 'Force permissions on transferred files and directories (--chmod=CHMOD), e.g. D755,F644 for directories 755 and files 644. Leave blank to keep the existing permissions unchanged.',
            'tempDir'        => 'Place temporary files in this directory during the transfer (--temp-dir=DIR). Leave blank to use the default location (alongside the destination files).',
            'backupDir'      => 'Move changed or deleted files into this directory instead of overwriting them (--backup-dir=DIR); also enables --backup. Leave blank to disable backups (files are overwritten in place).',
            'compressLevel'  => 'Set the zlib compression level from 0 (none) to 9 (maximum) (--compress-level=N). Leave blank for rsync\'s default level. Only matters when Compress is on.',
            'modifyWindow'   => 'Allow this many seconds of tolerance when comparing modification times (--modify-window=SECONDS). Useful for FAT filesystems with coarse timestamps. Leave blank for exact matching (0 seconds).',
            'statsMode'      => 'Choose detailed statistics for Normal and Verbose logs and for dry runs: Current (--info=stats2) keeps existing output; Older rsync (--stats) works with older peers such as rsync 3.0.9; No explicit detailed stats sends neither flag. Overall progress (--info=progress2) remains enabled. Verbose (-vv) may still print statistics on its own. An older receiving rsync may also require turning off Create destination path (--mkpath).',
            'protocol'       => 'Cap the rsync protocol version at N, from 20 to 32 (--protocol=N). Leave blank normally: rsync already negotiates the highest version both sides support, so set this only to work around a peer that misbehaves at that version. Over SSH or rsync daemon, Preserve ACLs and Preserve extended attributes need 30 or higher.',
        ];
    }
}

if (!function_exists('ur_option_help_for')) {
    /**
     * The translated help string (plain text - callers escape it) for a single
     * option key, or '' when the key has no description.
     *
     * The renderer calls this twice per option (affordance + block) and the Jobs
     * tab renders many cards, so the (immutable) help map is built once per
     * request and cached in a static rather than rebuilt on every call; only the
     * cheap ur_t_text() lookup runs per call.
     */
    function ur_option_help_for(string $key): string
    {
        static $map = null;
        if ($map === null) {
            $map = ur_option_help();
        }
        return isset($map[$key]) ? ur_t_text($map[$key]) : '';
    }
}

if (!function_exists('ur_option_help_affordance')) {
    /**
     * Render the native "?" help affordance for one option: a small question-mark
     * icon that stays subtle (hidden until the row is hovered or the icon is
     * focused, exactly like native settings rows) and, on click, toggles the
     * row's blue inline_help box.
     *
     * It is a <span role="button"> rather than a <button> on purpose: the webGui
     * base stylesheet styles EVERY <button>/<input type=submit> as a large,
     * bordered, uppercase pill (min-width:86px, border, text-transform:uppercase),
     * which is what turned the old affordance into a big "orange HELP button".
     * A span escapes that chrome entirely and renders as a light inline icon while
     * still being keyboard-operable (tabindex=0 + aria-* + Enter/Space handled by
     * the shared script). The description is also exposed as a native title=
     * tooltip for good measure.
     *
     * No-op when the key has no description, so callers can invoke it
     * unconditionally. The toggle behaviour is wired by the small script emitted
     * once per page by ur_emit_option_help_assets(); it resolves the help block by
     * the affordance's aria-controls id (with a next-sibling scan only as a
     * fallback), so it works for every layout here and inside JS-cloned job cards.
     * $helpId must therefore match the id of the ur_option_help_block() for the
     * same key.
     *
     * @param string $key    whitelist option key (used only to look up text)
     * @param string $helpId DOM id for the revealed blockquote (aria target)
     */
    function ur_option_help_affordance(string $key, string $helpId): string
    {
        return ur_help_affordance(ur_option_help_for($key), $helpId);
    }
}

if (!function_exists('ur_help_affordance')) {
    /**
     * The "?" affordance for any row: $text is PLAIN text (the title tooltip),
     * $helpId the id of the help blockquote it toggles. '' renders nothing.
     */
    function ur_help_affordance(string $text, string $helpId): string
    {
        if ($text === '') {
            return '';
        }
        return ' <span class="ur-help" role="button" tabindex="0" aria-expanded="false"'
            . ' aria-controls="' . ur_h($helpId) . '"'
            . ' aria-label="' . ur_h(ur_t_text('Help')) . '"'
            . ' title="' . ur_h($text) . '">?</span>';
    }
}

if (!function_exists('ur_option_help_block')) {
    /**
     * The hidden inline_help blockquote that the "?" affordance reveals. Uses the
     * native Unraid inline_help/blockquote element + class so it gets the stock
     * blue callout styling (the same markup Markdown.php emits for a "> help"
     * line). It starts collapsed via the native `.inline_help { display:none }`
     * rule, and the shared script reveals it by adding the `ur-open` class. No-op
     * when the key has no description.
     *
     * @param string $key    whitelist option key
     * @param string $helpId DOM id matching the affordance's aria-controls
     */
    function ur_option_help_block(string $key, string $helpId): string
    {
        $text = ur_option_help_for($key);
        if ($text === '') {
            return '';
        }
        return '<blockquote class="inline_help ur-help-text" id="' . ur_h($helpId) . '">'
            . '<p>' . ur_h($text) . '</p></blockquote>';
    }
}

if (!function_exists('ur_render_rsync_options')) {
    /**
     * @param array<string,mixed> $opts   current option values (already merged
     *                                     to the full whitelist shape)
     * @param string              $prefix HTML name prefix, e.g.
     *                                     "global[defaultRsyncOptions]" or
     *                                     "jobs[0][rsyncOptions]"
     * @param string              $idBase a unique DOM-id base so multiple option
     *                                     blocks on one page don't collide
     * @param string|null         $transport the transport the owning job uses,
     *                                     so the preview can show the flags that
     *                                     will REALLY be emitted. null on the
     *                                     Global Settings block, which has no
     *                                     job and therefore no transport.
     */
    function ur_render_rsync_options(array $opts, string $prefix, string $idBase, ?string $transport = null): void
    {
        // Emit the help CSS + JS exactly once per page, even when several option
        // blocks render (Global Settings has one; the Jobs tab has one per card
        // plus the hidden template). Guarding here keeps the help UI self-contained
        // in this partial, so both including pages get it with no extra wiring.
        ur_emit_option_help_assets();
        ur_emit_ajax_helpers();

        // data-prefix lets the live preview rewrite this block's field names
        // (jobs[3][rsyncOptions][x] / global[defaultRsyncOptions][x]) down to the
        // plain rsyncOptions[x] the previewOptions action expects, without the
        // script having to know which page it is on.
        echo '<div class="ur-rsync-options" data-prefix="' . ur_h($prefix) . '">';

        // Display grouping only: the argv comes from Rsync::optionTokens(), whose
        // order this does not touch, and the filter rows stay one ordered list.
        $groups = [
            'Preserve' => ['xattrs', 'acls', 'hardlinks', 'sparse', 'numericIds', 'omitDirTimes', 'omitLinkTimes'],
            'Transfer' => ['compress', 'compressLevel', 'humanReadable', 'partial', 'inplace', 'checksum', 'update', 'wholeFile', 'sizeOnly', 'ignoreExisting', 'mkpath'],
            'Deletion' => ['delete', 'deleteExcluded', 'maxDelete', 'backupDir'],
            'Limits'   => ['bwlimit', 'timeout', 'contimeout', 'maxSize', 'minSize', 'modifyWindow'],
            'Advanced' => ['chmod', 'tempDir', 'remoteRsyncPath', 'protocol'],
        ];
        foreach ($groups as $legend => $keys) {
            echo '<fieldset class="ur-opt-group"><legend>' . ur_h(ur_t_text($legend)) . '</legend>';
            if ($legend === 'Preserve') {
                ur_render_archive_group($prefix, $idBase, $opts);
            }
            echo '<dl>';
            foreach ($keys as $key) {
                ur_render_option_row($prefix, $idBase, $key, $opts);
            }
            echo '</dl>';
            if ($legend === 'Transfer') {
                ur_render_filter_block($prefix, $idBase, $opts);
            }
            if ($legend === 'Advanced') {
                ur_render_stats_row($prefix, $idBase, $opts);
            }
            echo '</fieldset>';
        }

        // --- live command preview ------------------------------------------
        // Shows the flags these controls actually produce. It matters most for
        // the two things whose ORDER changes their meaning - the filter rules,
        // and the --no-* flags an unticked box under Archive emits - because
        // neither is visible from the controls alone.
        //
        // Rendered server-side from the SAME pure mapper the runner uses, so it
        // is correct on load with no request (a Jobs tab with 20 cards would
        // otherwise fire 20 of them) and it still reads correctly with
        // JavaScript off. The script re-renders a block only once the user edits
        // it, by posting to the read-only previewOptions action - which calls
        // that same mapper, so there is never a JS copy of the flag whitelist to
        // drift out of sync.
        //
        // The transport is passed through because it changes the answer:
        // --contimeout is emitted only on rsync daemon transport (rsync refuses
        // it outright anywhere else), so a preview that ignored the transport
        // would promise a flag the run drops.
        $previewTokens = PageHelpers::previewTokens(Rsync::optionTokens(Config::mergeRsyncOptions($opts), $transport));
        echo '<div class="ur-preview">';
        echo '<div class="ur-preview-label">' . ur_h(ur_t_text('rsync options preview')) . '</div>';
        echo '<code class="ur-preview-out" aria-live="polite">'
            . ur_h($previewTokens ? implode(' ', $previewTokens) : ur_t_text('(no options set)'))
            . '</code>';
        echo '<div class="ur-preview-note">'
            . ur_h(ur_t_text('These option flags only. The log-level flags, --log-file, the transport flags and the source/destination paths are added when the job runs. Flags that -a already implies are not repeated here; the job still passes them.'))
            . '</div>';
        echo '</div>';

        echo '</div>';
    }
}

if (!function_exists('ur_option_labels')) {
    /**
     * The form label of every whitelisted option. The flag shown beside it is
     * Rsync::BOOL_FLAGS / SCALAR_FLAGS; the row order is the groups in
     * ur_render_rsync_options() plus Rsync::ARCHIVE_IMPLIED.
     *
     * @return array<string,string>
     */
    function ur_option_labels(): array
    {
        return [
            'archive'         => 'Archive',
            'recursive'       => 'Recurse into directories',
            'symlinks'        => 'Copy symlinks as symlinks',
            'perms'           => 'Preserve permissions',
            'times'           => 'Preserve times',
            'owner'           => 'Preserve owner',
            'group'           => 'Preserve group',
            'devices'         => 'Preserve devices and special files',
            'compress'        => 'Compress',
            'humanReadable'   => 'Human-readable',
            'omitDirTimes'    => 'Omit directory times',
            'omitLinkTimes'   => 'Omit symlink times',
            'xattrs'          => 'Preserve extended attributes',
            'acls'            => 'Preserve ACLs',
            'hardlinks'       => 'Preserve hard links',
            'sparse'          => 'Handle sparse files efficiently',
            'numericIds'      => 'Use numeric user/group IDs',
            'partial'         => 'Keep partially transferred files',
            'inplace'         => 'Update files in place',
            'checksum'        => 'Compare by checksum',
            'update'          => 'Skip files newer on receiver',
            'wholeFile'       => 'Copy whole files (no delta)',
            'sizeOnly'        => 'Skip files matching size',
            'ignoreExisting'  => 'Skip files that already exist',
            'mkpath'          => 'Create destination path if missing',
            'delete'          => 'Delete extraneous files on destination',
            'deleteExcluded'  => 'Also delete excluded files on destination',
            'maxDelete'       => 'Max delete',
            'bwlimit'         => 'Bandwidth limit (KB/s)',
            'timeout'         => 'I/O timeout (s)',
            'contimeout'      => 'Connect timeout (s)',
            'maxSize'         => 'Max file size',
            'minSize'         => 'Min file size',
            'chmod'           => 'Chmod',
            'tempDir'         => 'Temp dir',
            'backupDir'       => 'Backup dir (enables --backup)',
            'compressLevel'   => 'Compress level',
            'modifyWindow'    => 'Modify window (s)',
            'remoteRsyncPath' => 'Remote rsync path (SSH jobs)',
            'protocol'        => 'Protocol version',
        ];
    }
}

if (!function_exists('ur_render_option_row')) {
    /**
     * One whitelisted option: a checkbox for a Rsync::BOOL_FLAGS key, else a
     * value input for its Rsync::SCALAR_FLAGS flag.
     *
     * @param array<string,mixed> $opts
     */
    function ur_render_option_row(string $prefix, string $idBase, string $key, array $opts): void
    {
        $label = ur_option_labels()[$key];
        if (isset(Rsync::BOOL_FLAGS[$key])) {
            ur_render_bool_row($prefix, $idBase, $key, $label, Rsync::BOOL_FLAGS[$key], !empty($opts[$key]));
        } else {
            ur_render_scalar_row($prefix, $idBase, $key, $label, Rsync::SCALAR_FLAGS[$key] . '=', isset($opts[$key]) ? (string) $opts[$key] : '');
        }
    }
}

if (!function_exists('ur_render_archive_group')) {
    /**
     * Archive, then the options it implies indented beneath it: -a turns all
     * seven on, and the only way to turn one back off is the --no-* that
     * Rsync::optionTokens() emits for an unticked box. The note is marked
     * active by JS while Archive is ticked. The rows follow Rsync::ARCHIVE_IMPLIED.
     *
     * @param array<string,mixed> $opts
     */
    function ur_render_archive_group(string $prefix, string $idBase, array $opts): void
    {
        $archiveOn = !empty($opts['archive']);
        echo '<dl>';
        ur_render_option_row($prefix, $idBase, 'archive', $opts);
        echo '</dl>';
        echo '<div class="ur-implied' . ($archiveOn ? ' ur-implied-active' : '') . '"'
            . ' data-archive="' . ur_h($idBase . '_archive') . '">';
        echo '<p class="ur-implied-note">'
            . ur_h(ur_t_text('Implied by Archive (-a): ticking Archive turns all of these on. Untick one while Archive is on and the plugin adds the matching --no- flag to genuinely turn it off. Each also works on its own with Archive off.'))
            . '</p>';
        echo '<dl>';
        foreach (array_keys(Rsync::ARCHIVE_IMPLIED) as $key) {
            ur_render_option_row($prefix, $idBase, $key, $opts);
        }
        echo '</dl>';
        echo '</div>';
    }
}

if (!function_exists('ur_render_filter_block')) {
    /**
     * The filter rules as ONE ordered, reorderable list: rsync acts on the
     * FIRST rule that matches, so the interleaving IS the ruleset; separate
     * Excludes/Includes boxes made every include inert behind a broad exclude
     * (issue #128).
     *
     * @param array<string,mixed> $opts
     */
    function ur_render_filter_block(string $prefix, string $idBase, array $opts): void
    {
        $filters  = (isset($opts['filters']) && is_array($opts['filters'])) ? $opts['filters'] : [];
        $rowsId   = $idBase . '_filters_rows';
        $helpId   = $idBase . '_filters_help';
        $typeName = $prefix . '[filters][type][]';
        $patName  = $prefix . '[filters][pattern][]';
        echo '<dl>';
        echo '<dt class="ur-dt">' . ur_h(ur_t_text('Filters')) . ' <code>--include= / --exclude=</code>'
            . ur_option_help_affordance('filters', $helpId) . '</dt>';
        echo '<dd>';
        echo '<p class="ur-implied-note">'
            . ur_h(ur_t_text('Evaluated top to bottom; the first rule that matches a file wins. Put an include ABOVE the exclude it is meant to override.'))
            . '</p>';
        // data-type-name / data-pattern-name let the client-side row builder add
        // rows without duplicating the prefix logic.
        echo '<div class="ur-rows ur-filter-rows" id="' . ur_h($rowsId) . '"'
            . ' data-type-name="' . ur_h($typeName) . '"'
            . ' data-pattern-name="' . ur_h($patName) . '">';
        if (empty($filters)) {
            echo ur_render_filter_row($typeName, $patName, 'exclude', '');   // one empty starter row
        } else {
            foreach ($filters as $entry) {
                $type    = (is_array($entry) && isset($entry['type'])) ? (string) $entry['type'] : 'exclude';
                $pattern = (is_array($entry) && isset($entry['pattern'])) ? (string) $entry['pattern'] : '';
                echo ur_render_filter_row($typeName, $patName, $type, $pattern);
            }
        }
        echo '</div>';
        echo '<div><button type="button" class="ur-row-add" data-ur-edit data-rows="' . ur_h($rowsId) . '">'
            . ur_h(ur_t_text('Add')) . '</button></div>';
        echo ur_option_help_block('filters', $helpId);
        echo '</dd>';
        echo '</dl>';
    }
}

if (!function_exists('ur_render_scalar_row')) {
    /**
     * One value option as a native dl row. Numeric scalars get an inputmode
     * hint mirroring Job::INTEGER_SCALAR_KEYS / SIZE_SCALAR_KEYS (integers a
     * numeric keypad, sizes such as "1.5m" a decimal one); the server stays
     * the source of truth.
     */
    function ur_render_scalar_row(string $prefix, string $idBase, string $key, string $label, string $flag, string $val): void
    {
        $inputModes = [
            'maxDelete' => 'numeric', 'timeout' => 'numeric', 'contimeout' => 'numeric',
            'compressLevel' => 'numeric', 'modifyWindow' => 'numeric',
            'bwlimit' => 'decimal', 'maxSize' => 'decimal', 'minSize' => 'decimal',
            'protocol' => 'numeric',
        ];
        $name   = $prefix . '[' . $key . ']';
        $id     = $idBase . '_' . $key;
        $helpId = $id . '_help';
        $imAttr = isset($inputModes[$key]) ? ' inputmode="' . $inputModes[$key] . '"' : '';
        echo '<dt class="ur-dt"><label for="' . ur_h($id) . '">' . ur_h(ur_t_text($label)) . ' <code>' . ur_h($flag) . '</code></label>'
            . ur_option_help_affordance($key, $helpId) . '</dt>';
        echo '<dd><input type="text"' . $imAttr . ' id="' . ur_h($id) . '" name="' . ur_h($name) . '" value="' . ur_h($val) . '">';
        echo ur_option_help_block($key, $helpId);
        echo '</dd>';
    }
}

if (!function_exists('ur_render_stats_row')) {
    /** @param array<string,mixed> $opts */
    function ur_render_stats_row(string $prefix, string $idBase, array $opts): void
    {
        $statsId = $idBase . '_statsMode';
        $statsHelpId = $statsId . '_help';
        $statsMode = Config::normalizeStatsMode($opts['statsMode'] ?? null);
        echo '<dl>';
        echo '<dt class="ur-dt"><label for="' . ur_h($statsId) . '">' . ur_h(ur_t_text('Detailed statistics')) . '</label>'
            . ur_option_help_affordance('statsMode', $statsHelpId) . '</dt>';
        echo '<dd><select id="' . ur_h($statsId) . '" name="' . ur_h($prefix . '[statsMode]') . '">';
        foreach ([
            'current' => 'Current (--info=stats2)',
            'legacy' => 'Older rsync (--stats)',
            'none' => 'No explicit detailed stats',
        ] as $mode => $label) {
            echo '<option value="' . ur_h($mode) . '"' . ($statsMode === $mode ? ' selected' : '') . '>'
                . ur_h(ur_t_text($label)) . '</option>';
        }
        echo '</select>' . ur_option_help_block('statsMode', $statsHelpId) . '</dd>';
        echo '</dl>';
    }
}

if (!function_exists('ur_render_filter_row')) {
    /**
     * Render one filter-rule row: an include/exclude select, the pattern input,
     * and the reorder/remove buttons.
     *
     * The two fields post as PARALLEL arrays (`…[filters][type][]` and
     * `…[filters][pattern][]`) rather than indexed pairs
     * (`…[filters][0][type]`). Browsers submit fields in document order and PHP
     * appends to each `[]` array in arrival order, so index i of one lines up
     * with index i of the other - which means the up/down buttons only have to
     * move a DOM node, with no field-name renumbering. Config::normalizeFilters()
     * zips them back into {type, pattern} maps.
     *
     * @param string $typeName    the `[filters][type][]` field name
     * @param string $patternName the `[filters][pattern][]` field name
     * @param string $type        'include' or 'exclude' (anything else -> exclude)
     * @param string $pattern     the rule's pattern
     */
    function ur_render_filter_row(string $typeName, string $patternName, string $type, string $pattern): string
    {
        $type = ($type === 'include') ? 'include' : 'exclude';
        $html = '<div class="ur-row ur-filter-row">';
        $html .= '<select name="' . ur_h($typeName) . '" class="ur-filter-type" aria-label="' . ur_h(ur_t_text('Rule type')) . '">';
        foreach (['include' => '+ include', 'exclude' => '- exclude'] as $val => $label) {
            $html .= '<option value="' . ur_h($val) . '"' . ($type === $val ? ' selected' : '') . '>'
                . ur_h(ur_t_text($label)) . '</option>';
        }
        $html .= '</select> ';
        $html .= '<input type="text" name="' . ur_h($patternName) . '" value="' . ur_h($pattern) . '"'
            . ' placeholder="' . ur_h(ur_t_text('pattern, e.g. *.tmp')) . '"'
            . ' aria-label="' . ur_h(ur_t_text('Pattern')) . '"> ';
        $html .= '<button type="button" class="ur-row-up" data-ur-edit title="' . ur_h(ur_t_text('Move up')) . '"'
            . ' aria-label="' . ur_h(ur_t_text('Move up')) . '">&uarr;</button>';
        $html .= '<button type="button" class="ur-row-down" data-ur-edit title="' . ur_h(ur_t_text('Move down')) . '"'
            . ' aria-label="' . ur_h(ur_t_text('Move down')) . '">&darr;</button>';
        $html .= '<button type="button" class="ur-row-del" data-ur-edit title="' . ur_h(ur_t_text('Remove')) . '"'
            . ' aria-label="' . ur_h(ur_t_text('Remove')) . '">&minus;</button>';
        $html .= '</div>';
        return $html;
    }
}

if (!function_exists('ur_render_bool_row')) {
    /**
     * Render one boolean-flag option as a native two-column dl row: the label
     * (with its rsync flag and "?" affordance) in the <dt>, the checkbox control
     * and its collapsible inline_help box in the <dd>.
     *
     * A hidden "0" input precedes the checkbox so an unchecked box still submits a
     * (falsey) value at the same name, keeping the stored shape stable. The field
     * name/value/id are unchanged from before so $_POST round-trips identically.
     */
    function ur_render_bool_row(string $prefix, string $idBase, string $key, string $label, string $flag, bool $checked): void
    {
        $name   = $prefix . '[' . $key . ']';
        $id     = $idBase . '_' . $key;
        $helpId = $id . '_help';
        echo '<dt class="ur-dt"><label for="' . ur_h($id) . '">' . ur_h(ur_t_text($label)) . ' <code>' . ur_h($flag) . '</code></label>'
            . ur_option_help_affordance($key, $helpId) . '</dt>';
        echo '<dd>';
        echo '<input type="hidden" name="' . ur_h($name) . '" value="0">';
        echo '<input type="checkbox" id="' . ur_h($id) . '" name="' . ur_h($name) . '" value="1"' . ($checked ? ' checked' : '') . '>';
        echo ur_option_help_block($key, $helpId);
        echo '</dd>';
    }
}

if (!function_exists('ur_emit_i18n')) {
    /**
     * Emit (once per document) window.UR_I18N, PageHelpers::i18n() translated
     * by PageHelpers::t(), and window.urI18n(key, fallback, ...args): the text
     * for key, else the English fallback, with %s / %d filled in order. Every
     * string the scripts render goes through it, so on a translated webGui the
     * first poll no longer repaints translated server-rendered labels in English.
     * The shared emitters call this first, so it precedes every page script.
     */
    function ur_emit_i18n(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        $map = [];
        foreach (array_keys(PageHelpers::i18n()) as $key) {
            $map[$key] = PageHelpers::t($key);
        }
        echo '<script type="text/javascript">window.UR_I18N = ' . ur_js($map) . ";\n"
            . <<<'JS'
window.urI18n = function (key, fallback) {
  var map = window.UR_I18N || {};
  var text = Object.prototype.hasOwnProperty.call(map, key) ? map[key] : fallback;
  var args = Array.prototype.slice.call(arguments, 2), i = 0;
  return args.length ? text.replace(/%[sd]/g, function (m) { return i < args.length ? String(args[i++]) : m; }) : text;
};
JS
            . "\n</script>\n";
    }
}

if (!function_exists('ur_emit_option_help_assets')) {
    /**
     * Emit the CSS + JS that powers the native "?" help affordance, exactly once
     * per page. The first call prints the assets; later calls are no-ops (a static
     * guard), so multiple option blocks on the Jobs tab don't duplicate them.
     *
     * CSS: the "?" is a small circular icon that is invisible (opacity:0) until
     * the row is hovered or the icon focused — matching how native settings rows
     * keep help subtle. The revealed text is a genuine `blockquote.inline_help`,
     * so it inherits the stock blue callout (--blue-100 fill, --blue-200 rules)
     * from the inherited dynamix stylesheet; we only flip it from the native
     * `display:none` to shown via a `.ur-open` class.
     *
     * JS: a single delegated click/keydown listener on document, so it also
     * handles affordances inside job cards that are cloned client-side from the
     * hidden template (their "?" spans exist in the cloned DOM and need no
     * per-card wiring). For an activated "?" it resolves the target
     * .ur-help-text blockquote by the icon's aria-controls id (falling back to a
     * next-sibling scan), toggles that block's `ur-open` class and keeps
     * aria-expanded in sync. All static markup; no user data.
     */
    function ur_emit_option_help_assets(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        ur_emit_i18n();
        ?>
<style>
/* Native two-column rsync options. The dl/dt/dd grid + label alignment come from
   the inherited dynamix stylesheet; these rules only tune the inline bits. */
/* Render each rsync flag (e.g. -a, --delete) as a clear inline code chip so it
   reads as a literal flag name rather than dim prose. The translucent grey
   background + border work on both light and dark webGui themes without
   depending on a specific palette var. */
.ur-rsync-options code {
  font-family: var(--font-mono, ui-monospace, SFMono-Regular, Menlo, Consolas, monospace);
  font-size: 0.85em;
  padding: 1px 6px;
  border-radius: 4px;
  border: 1px solid rgba(127, 127, 127, 0.30);
  background: rgba(127, 127, 127, 0.15);
  white-space: nowrap;
}
.ur-rsync-options .ur-dt { position: relative; }
.ur-opt-group { border: 0; border-top: 1px solid rgba(127, 127, 127, 0.30); margin: .8rem 0 0; padding: 0; min-width: 0; }
.ur-opt-group > legend { padding: 0 .5rem 0 0; font-weight: 600; font-size: .95em; }

/* The "?" help affordance. A small circular icon in the native help-blue, kept
   subtle (opacity:0) until the row is hovered or the icon focused — mirroring how
   native settings rows reveal help. Deliberately a <span role=button>, NOT a
   <button>, so it never inherits the heavy bordered/uppercase webGui button
   chrome (that produced the old "orange HELP button"). */
.ur-help {
  display: inline-flex; align-items: center; justify-content: center;
  width: 16px; height: 16px; margin-left: 6px;
  border-radius: 50%;
  border: 1px solid var(--blue-200, #bce8f1);
  background: var(--blue-100, #d9edf7);
  color: var(--blockquote-text-color, #31708f);
  font-size: 11px; font-weight: bold; line-height: 1;
  text-align: center; cursor: help; vertical-align: middle;
  opacity: .5; transition: opacity .12s ease-in-out;
  -webkit-user-select: none; -moz-user-select: none; user-select: none;
}
/* Reveal on hover or keyboard focus, and keep it visible while open. :focus-visible,
   not :focus: a mouse click leaves focus on the span, which kept a closed "?" shown. */
.ur-dt:hover .ur-help,
.ur-help:hover,
.ur-help:focus-visible,
.ur-help[aria-expanded="true"] { opacity: 1; }
.ur-help:focus-visible { outline: 1px solid var(--blue-200, #bce8f1); outline-offset: 1px; }
/* Touch devices have no hover: always show the icon there. */
@media (hover: none) { .ur-help { opacity: 1; } }

/* The revealed description reuses the native blockquote.inline_help blue box.
   The base stylesheet already ships `.inline_help { display:none }`, but we also
   hide `.ur-help-text` here so the partial is self-contained and the help never
   renders expanded if that upstream rule changes or isn't loaded. Reveal by
   adding the ur-open class. Tighten the native margins so it sits under its row. */
.ur-help-text { display: none; }
.ur-help-text.ur-open { display: block; }
.ur-rsync-options .inline_help { margin: .4rem 0; }

/* The options -a implies, indented under the Archive row so the relationship is
   visible. The note reads dim until Archive is actually ticked (ur-implied-active,
   toggled by the script below), because that is the only state in which unticking
   one of these changes the emitted command. The bar is an inset shadow, not a
   border + padding: those narrowed this dl, so its label column and checkboxes
   sat ~8px off every other row's. */
.ur-implied {
  margin: 0 0 .6rem 0; padding: .1rem 0;
  box-shadow: inset 3px 0 0 var(--blue-200, #bce8f1);
}
.ur-implied > .ur-implied-note { padding-left: .9rem; }
.ur-implied-note {
  margin: .3rem 0 .5rem 0; font-size: .85em; line-height: 1.45;
  color: var(--blockquote-text-color, #31708f); opacity: .65;
}
.ur-implied.ur-implied-active > .ur-implied-note { opacity: 1; font-weight: 600; }

/* Filter rows: the type select stays narrow so the pattern field gets the space,
   and the reorder/remove buttons shed the heavy webGui button chrome (min-width
   86px, uppercase) that would otherwise make three tiny arrows enormous. */
.ur-filter-row { display: flex; align-items: center; gap: .35rem; margin-bottom: .35rem; flex-wrap: wrap; }
.ur-filter-row .ur-filter-type { width: auto; min-width: 9em; flex: 0 0 auto; margin: 0; }
.ur-filter-row input[type="text"] { flex: 1 1 12em; min-width: 8em; margin: 0; }
.ur-filter-row .ur-row-up,
.ur-filter-row .ur-row-down,
.ur-filter-row .ur-row-del {
  flex: 0 0 auto;
  min-width: 0; width: 2em; padding: 0; margin: 0;
  line-height: 1.8; text-transform: none; font-weight: normal;
}
/* First row cannot move up, last cannot move down; the script keeps these in
   sync so the buttons never look available when they would do nothing. */
.ur-filter-row .ur-row-up[disabled],
.ur-filter-row .ur-row-down[disabled] { opacity: .35; cursor: default; }

/* Live preview of the composed option flags. Deliberately plain and quiet: it
   is a read-out, not a control. Wraps rather than scrolls so a long flag list
   stays fully readable. */
.ur-preview { margin: .8rem 0 .2rem 0; }
.ur-preview-label { font-size: .85em; font-weight: 600; opacity: .8; margin-bottom: .25rem; }
.ur-rsync-options .ur-preview-out {
  display: block; white-space: pre-wrap; word-break: break-word;
  padding: .5rem .6rem; min-height: 1.4em; line-height: 1.6;
  border: 1px solid rgba(127, 127, 127, 0.30);
  background: rgba(127, 127, 127, 0.10);
  border-radius: 4px;
}
.ur-preview-out.ur-preview-err { color: var(--red-500, #a94442); }
.ur-preview-note { font-size: .8em; opacity: .6; margin-top: .25rem; line-height: 1.45; }
</style>
<script type="text/javascript">
/* Native-style inline help: one delegated listener toggles the blue
 * blockquote.inline_help box that belongs to each "?" affordance. Works for
 * server-rendered controls and for job cards cloned client-side (the spans live
 * in the cloned DOM, so no per-card wiring is needed). */
(function () {
  'use strict';
  if (window.urOptionHelpWired) { return; }
  window.urOptionHelpWired = true;

  function findHelp(el) {
    /* Prefer the aria-controls target by id; fall back to a forward scan within
     * the same row/cell so the toggle still works if ids ever collide. */
    var id = el.getAttribute('aria-controls');
    if (id) {
      var byId = document.getElementById(id);
      if (byId) { return byId; }
    }
    var dt = el.closest ? el.closest('dt') : null;
    var dd = dt ? dt.nextElementSibling : null;
    if (dd && dd.querySelector) {
      var inDd = dd.querySelector('.ur-help-text');
      if (inDd) { return inDd; }
    }
    var n = el.nextElementSibling;
    while (n) {
      if (n.classList && n.classList.contains('ur-help-text')) { return n; }
      n = n.nextElementSibling;
    }
    return null;
  }

  function toggle(el) {
    var help = findHelp(el);
    if (!help) { return; }
    var show = !help.classList.contains('ur-open');
    if (show) { help.classList.add('ur-open'); } else { help.classList.remove('ur-open'); }
    el.setAttribute('aria-expanded', show ? 'true' : 'false');
  }

  function helpFromEvent(target) {
    var el = target;
    while (el && el !== document) {
      if (el.classList && el.classList.contains('ur-help')) { return el; }
      el = el.parentNode;
    }
    return null;
  }

  document.addEventListener('click', function (ev) {
    var el = helpFromEvent(ev.target);
    if (!el) { return; }
    ev.preventDefault();
    toggle(el);
  });

  /* Keyboard: Enter/Space activate the focused "?" (it is a role=button). */
  document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter' && ev.key !== ' ' && ev.key !== 'Spacebar') { return; }
    var el = ev.target;
    if (!el || !el.classList || !el.classList.contains('ur-help')) { return; }
    ev.preventDefault();
    toggle(el);
  });

  /* Safety UX: when the destructive "Delete extraneous files" (--delete) box is
   * ticked ON and no Max delete cap is set yet, seed a sensible cap (25) so a
   * misconfigured mirror can't wipe an unbounded number of destination files on
   * its first run. Purely presentational — the server stays the source of truth
   * and still warns when --delete has no cap. Delegated so it also covers job
   * cards cloned client-side; matches only the exact [delete] box (NOT
   * [deleteExcluded]) and never overwrites a value the user already typed. */
  document.addEventListener('change', function (ev) {
    var t = ev.target;
    if (!t || t.type !== 'checkbox' || !t.checked) { return; }
    var name = t.getAttribute('name') || '';
    if (!/\[delete\]$/.test(name)) { return; }
    var box = t.closest ? t.closest('.ur-rsync-options') : null;
    if (!box) { return; }
    var md = box.querySelector('input[name$="[maxDelete]"]');
    if (md && String(md.value).trim() === '') { md.value = '25'; }
  });

  /* ---- Filter rules: add / remove / reorder ------------------------------
   * Lives here rather than in jobs.php + settings.php so both pages get the
   * same behaviour from one implementation, and so job cards cloned
   * client-side are covered with no per-card wiring (all listeners are
   * delegated on document).
   *
   * Reordering is a plain DOM node swap. That works because the two fields
   * post as PARALLEL arrays (filters[type][] / filters[pattern][]) rather
   * than indexed pairs: submit order follows document order, so moving the
   * row is the whole operation — no field names to renumber. */
  function filterRowHtml(rowsEl) {
    var typeName = rowsEl.getAttribute('data-type-name') || '';
    var patName  = rowsEl.getAttribute('data-pattern-name') || '';
    var row = document.createElement('div');
    row.className = 'ur-row ur-filter-row';

    var sel = document.createElement('select');
    sel.name = typeName;
    sel.className = 'ur-filter-type';
    sel.setAttribute('aria-label', urI18n('filter.ruleType', 'Rule type'));
    [['include', urI18n('filter.include', '+ include')], ['exclude', urI18n('filter.exclude', '- exclude')]].forEach(function (pair) {
      var o = document.createElement('option');
      o.value = pair[0];
      o.textContent = pair[1];
      sel.appendChild(o);
    });
    sel.value = 'exclude';

    var input = document.createElement('input');
    input.type = 'text';
    input.name = patName;
    input.value = '';
    input.placeholder = urI18n('filter.placeholder', 'pattern, e.g. *.tmp');
    input.setAttribute('aria-label', urI18n('filter.pattern', 'Pattern'));

    row.appendChild(sel);
    row.appendChild(document.createTextNode(' '));
    row.appendChild(input);
    [['ur-row-up', '↑', urI18n('row.up', 'Move up')],
     ['ur-row-down', '↓', urI18n('row.down', 'Move down')],
     ['ur-row-del', '−', urI18n('row.remove', 'Remove')]].forEach(function (spec) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = spec[0];
      b.textContent = spec[1];
      b.title = spec[2];
      b.setAttribute('aria-label', spec[2]);
      b.setAttribute('data-ur-edit', '');
      row.appendChild(b);
    });
    return row;
  }

  /* Grey out the arrows that would do nothing (first row's up, last row's
   * down) so the control never looks available when it is a no-op. */
  function syncArrows(rowsEl) {
    if (!rowsEl) { return; }
    var rows = rowsEl.querySelectorAll('.ur-filter-row');
    for (var i = 0; i < rows.length; i++) {
      var up = rows[i].querySelector('.ur-row-up');
      var dn = rows[i].querySelector('.ur-row-down');
      if (up) { up.disabled = (i === 0); }
      if (dn) { dn.disabled = (i === rows.length - 1); }
    }
  }

  function syncAllArrows() {
    var all = document.querySelectorAll('.ur-filter-rows');
    for (var i = 0; i < all.length; i++) { syncArrows(all[i]); }
  }

  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!t || !t.classList) { return; }

    if (t.classList.contains('ur-row-add')) {
      var rowsEl = document.getElementById(t.getAttribute('data-rows'));
      if (!rowsEl) { return; }
      rowsEl.appendChild(filterRowHtml(rowsEl));
      syncArrows(rowsEl);
      return;
    }

    var row = t.closest ? t.closest('.ur-filter-row') : null;
    if (!row || !row.parentNode) { return; }
    var parent = row.parentNode;

    if (t.classList.contains('ur-row-del')) {
      parent.removeChild(row);
      syncArrows(parent);
    } else if (t.classList.contains('ur-row-up')) {
      var prev = row.previousElementSibling;
      if (prev) { parent.insertBefore(row, prev); syncArrows(parent); }
    } else if (t.classList.contains('ur-row-down')) {
      var next = row.nextElementSibling;
      if (next) { parent.insertBefore(next, row); syncArrows(parent); }
    }
  });

  /* ---- Archive (-a) implied-options group --------------------------------
   * Highlight the "implied by -a" note only while Archive is actually ticked,
   * since that is the only state in which unticking one of the grouped boxes
   * changes the command (it starts emitting the matching --no-* flag). */
  function syncImplied(group) {
    if (!group) { return; }
    var cb = document.getElementById(group.getAttribute('data-archive'));
    if (cb && cb.checked) { group.classList.add('ur-implied-active'); }
    else { group.classList.remove('ur-implied-active'); }
  }

  function syncAllImplied() {
    var groups = document.querySelectorAll('.ur-implied');
    for (var i = 0; i < groups.length; i++) { syncImplied(groups[i]); }
  }

  document.addEventListener('change', function (ev) {
    var t = ev.target;
    if (!t || t.type !== 'checkbox') { return; }
    if (!/\[archive\]$/.test(t.getAttribute('name') || '')) { return; }
    var box = t.closest ? t.closest('.ur-rsync-options') : null;
    if (box) { syncImplied(box.querySelector('.ur-implied')); }
  });

  /* Job cards are cloned client-side from a hidden template, so their filter
   * arrows and implied-group state need re-syncing after the clone lands.
   * Interactions are all delegated and need no wiring; only this initial state
   * does. Exposed for jobs.php's addJob(). */
  /* ---- Live "rsync options preview" -------------------------------------
   * Posts this block's controls to the read-only previewOptions action and
   * renders what Rsync::optionTokens() actually produces. The server does the
   * mapping on purpose: a JavaScript copy of the flag whitelist would be a
   * second source of truth, and a preview that drifts from the real command is
   * worse than none.
   *
   * Field names are rewritten from this block's prefix (jobs[3][rsyncOptions]
   * or global[defaultRsyncOptions]) to the plain rsyncOptions[...] the action
   * reads, so one implementation serves both pages. */
  var PREVIEW_URL  = <?=ur_js(PageHelpers::HANDLER_URL)?>;
  var PREVIEW_CSRF = <?=ur_js(ur_render_csrf_token())?>;

  /* The preview depends on the job's transport: --contimeout is emitted only on
   * rsync daemon transport, because rsync refuses it outright anywhere else.
   * The Global Settings block sits in no job card and so has no transport -
   * sending none makes the server show every option, which is the honest answer
   * for a block shared by jobs of all three transports. */
  function previewTransport(box) {
    var card = box.closest ? box.closest('.ur-job-card') : null;
    var sel  = card ? card.querySelector('.ur-transport-select') : null;
    return sel ? sel.value : '';
  }

  function previewParams(box) {
    var prefix = box.getAttribute('data-prefix') || '';
    var params = new URLSearchParams();
    params.append('action', 'previewOptions');
    if (PREVIEW_CSRF) { params.append('csrf_token', PREVIEW_CSRF); }
    var transport = previewTransport(box);
    if (transport) { params.append('transport', transport); }

    var fields = box.querySelectorAll('input[name], select[name]');
    for (var i = 0; i < fields.length; i++) {
      var f = fields[i];
      var name = f.getAttribute('name') || '';
      if (name.indexOf(prefix) !== 0) { continue; }
      /* An unchecked checkbox submits nothing; the hidden "0" input that
       * precedes it (same name) carries the falsey value, exactly as a real
       * form submission would. */
      if (f.type === 'checkbox' && !f.checked) { continue; }
      params.append('rsyncOptions' + name.slice(prefix.length), f.value);
    }
    return params;
  }

  /* One in-flight request per block, and a trailing debounce so typing a
   * pattern does not fire a request per keystroke. An edit made while a request
   * is in flight marks the block dirty and re-runs it once that one lands, so
   * the preview never settles on a stale answer. */
  function previewDone(box) {
    box._urPreviewPending = false;
    if (box._urPreviewDirty) {
      box._urPreviewDirty = false;
      refreshPreview(box);
    }
  }

  function refreshPreview(box) {
    var out = box.querySelector('.ur-preview-out');
    if (!out) { return; }
    if (box._urPreviewPending) { box._urPreviewDirty = true; return; }
    box._urPreviewPending = true;

    fetch(PREVIEW_URL, {
      method: 'POST',
      body: previewParams(box),
      credentials: 'same-origin'
    })
      .then(window.urAjax.parseResponse)
      .then(function (res) {
        if (res.ok && res.body && res.body.ok && res.body.tokens) {
          var shown = res.body.display || res.body.tokens;
          out.classList.remove('ur-preview-err');
          out.textContent = shown.length ? shown.join(' ') : urI18n('preview.none', '(no options set)');
        } else {
          out.classList.add('ur-preview-err');
          out.textContent = window.urAjax.errText(res, urI18n('preview.failed', 'Preview failed'));
        }
        previewDone(box);
      })
      .catch(function () {
        out.classList.add('ur-preview-err');
        out.textContent = urI18n('preview.unreachable', 'Preview failed: could not reach the server.');
        previewDone(box);
      });
  }

  function schedulePreview(box) {
    if (!box) { return; }
    if (box._urPreviewTimer) { clearTimeout(box._urPreviewTimer); }
    box._urPreviewTimer = setTimeout(function () { refreshPreview(box); }, 400);
  }

  /* Any edit inside a block re-previews that block. 'input' covers typing and
   * 'change' covers checkboxes/selects; 'click' catches the add/remove/reorder
   * buttons, which change the command without changing any field's value. */
  ['input', 'change', 'click'].forEach(function (evt) {
    document.addEventListener(evt, function (ev) {
      var box = ev.target && ev.target.closest ? ev.target.closest('.ur-rsync-options') : null;
      if (box) { schedulePreview(box); }
    });
  });

  /* The transport select lives OUTSIDE the options block, so the delegated
   * handler above never sees it - but changing it changes the preview. */
  document.addEventListener('change', function (ev) {
    var t = ev.target;
    if (!t || !t.classList || !t.classList.contains('ur-transport-select')) { return; }
    var card = t.closest ? t.closest('.ur-job-card') : null;
    if (card) { schedulePreview(card.querySelector('.ur-rsync-options')); }
  });

  /* Previews are server-rendered, so sync() only has to fix up the reorder
   * arrows and the implied-group state (both of which a cloned card gets wrong
   * until the DOM settles). */
  window.urOptionsForm = { sync: function () { syncAllArrows(); syncAllImplied(); } };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', window.urOptionsForm.sync);
  } else {
    window.urOptionsForm.sync();
  }
})();
</script>
        <?php
    }
}

if (!function_exists('ur_emit_ajax_helpers')) {
    /**
     * Emit the shared front-end helpers (window.urAjax = { parseResponse, postForm,
     * postFormElement, show, errText, armOrConfirmDelete, disarmDelete }) exactly
     * once per page, mirroring ur_emit_option_help_assets()'s once-guard.
     *
     * These centralise the "parse the response body as TEXT, then try JSON.parse
     * it" pattern so a non-JSON 403/500 from the front controller becomes a
     * VISIBLE error WITH its HTTP status, instead of throwing inside r.json() and
     * landing in a generic .catch as a silent "Network error" (the exact class of
     * silent-failure the Credentials page already fixed).
     *
     * Consumed by every tab body (jobs, settings, connections, credentials, status).
     * The Connections and Credentials tabs used to carry their own near-identical
     * copies of postForm/show/errText plus the two-step delete confirm; those had
     * already drifted (only one of them handled a client-side timeout), so the
     * single implementation lives here.
     *
     * The CSRF token is NOT baked in here (it is per-page and per-form); callers pass
     * their own. All static markup; no user data is interpolated.
     */
    function ur_emit_ajax_helpers(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        ur_emit_i18n();
        ?>
<script type="text/javascript">
/* Shared robust-fetch helpers. Exposed as window.urAjax so every tab body can
 * surface a non-JSON error (with its HTTP status) instead of failing silently. */
(function () {
  'use strict';
  if (window.urAjax) { return; }

  /* Resolve a fetch Response to { ok, status, body, parseError } WITHOUT ever
   * throwing on a non-JSON body: read the body as text, then try to JSON.parse it.
   *   - ok          the HTTP response was 2xx;
   *   - status      the numeric HTTP status;
   *   - body        the parsed JSON object, or null when the body wasn't JSON;
   *   - parseError  true when a non-empty body was NOT valid JSON (e.g. an HTML
   *                 403/500 from the front controller). */
  function parseResponse(r) {
    return r.text().then(function (text) {
      var body = null, parseError = false;
      try { body = JSON.parse(text); } catch (e) { parseError = (text !== ''); }
      return { ok: r.ok, status: r.status, body: body, parseError: parseError };
    });
  }

  /* POST fields as application/x-www-form-urlencoded and ALWAYS resolve (never
   * reject) to the parseResponse shape, plus { status: 0, networkError: true } on
   * a genuine could-not-reach-server failure, so the UI is ALWAYS updated. The
   * CSRF token is appended when given.
   *
   * We send URLSearchParams (urlencoded), NOT FormData (multipart): a
   * multipart/form-data request body STALLS in php-fpm in the live Unraid
   * environment (the worker waits forever to receive the request body over the
   * FastCGI socket), so every plugin POST hung. urlencoded returns in ~13ms.
   * There are NO file inputs anywhere in the plugin (SSH keys are pasted into
   * textareas), so urlencoded is correct and sufficient. fetch() auto-sets the
   * Content-Type to application/x-www-form-urlencoded for a URLSearchParams body.
   *
   * opts.timeoutMs (optional): abort the fetch after this many ms via an
   * AbortController, so the browser never waits forever if the backend stalls.
   * An abort resolves with { aborted: true, status: 0 } so errText can show a
   * distinct "timed out" message rather than a generic network error. */
  function postForm(handlerUrl, fields, csrfToken, opts) {
    opts = opts || {};
    var params = new URLSearchParams();
    if (csrfToken) { params.append('csrf_token', csrfToken); }
    Object.keys(fields || {}).forEach(function (k) { params.append(k, fields[k]); });

    var init = { method: 'POST', body: params, credentials: 'same-origin' };
    var timer = null;
    if (opts.timeoutMs && typeof AbortController !== 'undefined') {
      var controller = new AbortController();
      init.signal = controller.signal;
      timer = setTimeout(function () { controller.abort(); }, opts.timeoutMs);
    }
    var clearTimer = function () { if (timer) { clearTimeout(timer); timer = null; } };

    return fetch(handlerUrl, init)
      .then(function (r) { return parseResponse(r).then(function (res) { clearTimer(); return res; }); })
      .catch(function (e) {
        clearTimer();
        /* An AbortError is our own client-side timeout; everything else is a
           genuine "could not reach the server" (offline / connection reset), and
           errText renders the two differently. */
        if (e && e.name === 'AbortError') {
          return { ok: false, status: 0, body: null, parseError: false, aborted: true };
        }
        return { ok: false, status: 0, body: null, parseError: false, networkError: true };
      });
  }

  /* POST an existing <form> as urlencoded with the same robust parsing.
   * URLSearchParams(new FormData(form)) serialises the form's text fields to
   * urlencoded (there are no file inputs); nested names like jobs[0][name]
   * round-trip unchanged into $_POST. See postForm for why we avoid multipart.
   *
   * The handler action comes from the form's data-ur-action attribute, NOT from
   * a hidden input named "action". An input of that name becomes a NAMED
   * PROPERTY of the form element, so `form.action` returns the input instead of
   * the URL string - and Unraid's own layout JS does
   * `$(this).prop('action').actionName()` over every form on the page
   * (BodyInlineJS: the escapeQuotes form parser), which then throws
   * "$(...).prop(...).actionName is not a function" and aborts the rest of its
   * ready handler - taking the leave-confirmation guard with it. Keep the wire
   * protocol identical (action=<x> in the body); just never name an INPUT
   * "action" inside a form. Same reason this uses getAttribute('action') rather
   * than form.action for the URL. */
  function postFormElement(form) {
    var params = new URLSearchParams(new FormData(form));
    var act = form.getAttribute('data-ur-action');
    if (act) { params.set('action', act); }
    return fetch(form.getAttribute('action'), { method: 'POST', body: params, credentials: 'same-origin' })
      .then(parseResponse)
      .then(function (res) {
        /* Every config form on the page (Jobs and Global Settings share one page
         * when tabbed) now edits the revision this save produced, so the next
         * Apply is not refused as stale. */
        if (res.ok && res.body && typeof res.body.revision === 'number') {
          Array.prototype.forEach.call(document.querySelectorAll('input[name="configRevision"]'), function (el) {
            el.value = String(res.body.revision);
          });
        }
        return res;
      })
      .catch(function () {
        return { ok: false, status: 0, body: null, parseError: false, networkError: true };
      });
  }

  /* Paint a result element as success/error with a plain-text message. */
  function show(el, ok, msg) {
    if (!el) { return; }
    el.className = 'ur-result ' + (ok ? 'ur-ok' : 'ur-err');
    el.textContent = msg;
  }

  /* Server messages are sentences: drop each one's final "." so a "; " join
   * does not render ".;" (an ellipsis is kept). */
  function joinMessages(list) {
    return list.map(function (m) { return String(m).replace(/([^.])\.\s*$/, '$1'); }).join('; ');
  }

  /* Build a clear failure message from a postForm result, ALWAYS including the
   * HTTP status (or a network/parse hint), so a failure is never silent. */
  function errText(res, fallback) {
    fallback = fallback || urI18n('ajax.failed', 'Request failed');
    /* Our own client-side abort (postForm opts.timeoutMs), not an unreachable
     * server - say so, since the two need different remedies. */
    if (res.aborted) {
      return urI18n('ajax.timedOut', '%s: timed out (no response in time).', fallback);
    }
    if (res.networkError || res.status === 0) {
      return urI18n('ajax.network', '%s: could not reach the server (network error).', fallback);
    }
    /* A 422 body carries `warnings` alongside `errors`; without this they are
     * silently dropped whenever a save fails for some OTHER reason. */
    var warn = (res.body && res.body.warnings && res.body.warnings.length)
      ? ' (' + joinMessages(res.body.warnings) + ')' : '';
    if (res.body && res.body.errors && res.body.errors.length) {
      return joinMessages(res.body.errors) + warn + ' (HTTP ' + res.status + ')';
    }
    /* A probe failure (testConnection) explains itself in `message`; every
     * failure envelope also carries the shorter `error`. */
    if (res.body && (res.body.message || res.body.error)) {
      return (res.body.message || res.body.error) + warn + ' (HTTP ' + res.status + ')';
    }
    if (res.parseError) {
      return urI18n('ajax.nonJson', '%s: the server returned a non-JSON response (HTTP %s).', fallback, res.status);
    }
    return urI18n('ajax.http', '%s (HTTP %s).', fallback, res.status);
  }

  /* ---- two-step inline delete confirm (replaces window.confirm) ----
   * First click on a Remove/Delete button ARMS it: the label becomes "Confirm
   * delete?", a red "armed" class is applied, and the destructive consequence is
   * shown inline in the supplied result element so the warning is never lost. A
   * second click within ARM_WINDOW_MS runs the delete; otherwise it auto-reverts.
   * Arming a DIFFERENT button cancels any other, so two destructive buttons can
   * never be armed at once. This is non-blocking - there is no popup and
   * automation is never frozen. */
  var ARM_WINDOW_MS = 4000;

  // At most ONE delete button is armed at a time.
  var armedDeleteBtn = null;

  function disarmDelete(btn) {
    if (!btn || !btn._urArm) { return; }
    clearTimeout(btn._urArm.timer);
    btn.textContent = btn._urArm.label;
    btn.classList.remove('ur-armed-delete');
    var resultEl = btn._urArm.resultEl;
    var armedMsg = btn._urArm.message;
    if (resultEl && resultEl.getAttribute('data-ur-armed') === '1'
        && resultEl.textContent === armedMsg) {
      resultEl.className = 'ur-result';
      resultEl.textContent = '';
      resultEl.removeAttribute('data-ur-armed');
    } else if (resultEl && resultEl.getAttribute('data-ur-armed') === '1') {
      resultEl.removeAttribute('data-ur-armed');
    }
    btn._urArm = null;
    if (armedDeleteBtn === btn) { armedDeleteBtn = null; }
  }

  function armOrConfirmDelete(btn, opts) {
    if (btn._urArm) {            // second click within the window -> do it
      var run = btn._urArm.run;
      disarmDelete(btn);
      run();
      return;
    }
    // Arming a new button cancels any other still-armed one.
    if (armedDeleteBtn && armedDeleteBtn !== btn) { disarmDelete(armedDeleteBtn); }
    var message = urI18n('delete.confirmHint', '%s Click "Confirm delete?" again to proceed.', opts.warning || '');
    btn._urArm = {
      label: btn.textContent,
      resultEl: opts.resultEl || null,
      message: message,
      run: opts.run,
      timer: setTimeout(function () { disarmDelete(btn); }, ARM_WINDOW_MS)
    };
    armedDeleteBtn = btn;
    btn.textContent = urI18n('delete.confirm', 'Confirm delete?');
    btn.classList.add('ur-armed-delete');
    if (opts.resultEl && opts.warning) {
      opts.resultEl.className = 'ur-result ur-err';
      opts.resultEl.textContent = message;
      opts.resultEl.setAttribute('data-ur-armed', '1');
    }
  }

  window.urAjax = {
    parseResponse: parseResponse,
    postForm: postForm,
    postFormElement: postFormElement,
    show: show,
    errText: errText,
    joinMessages: joinMessages,
    armOrConfirmDelete: armOrConfirmDelete,
    disarmDelete: disarmDelete
  };
})();
</script>
        <?php
    }
}

if (!function_exists('ur_state_badge_class')) {
    /**
     * The CSS modifier class for a state badge, from PageHelpers::STATES - the
     * one vocabulary window.urBadge and the Dashboard tile also render from.
     */
    function ur_state_badge_class(string $state): string
    {
        return 'ur-badge-' . PageHelpers::state($state)['cls'];
    }
}

if (!function_exists('ur_state_label')) {
    /** Plain-text badge label (PENDING reads "Never run"); callers escape it. */
    function ur_state_label(string $state): string
    {
        return PageHelpers::state($state)['label'];
    }
}

if (!function_exists('ur_emit_badge_assets')) {
    /**
     * Emit (once per page) the ONE state-badge palette + the client-side badge
     * vocabulary, mirroring ur_emit_ajax_helpers()'s once-guard.
     *
     * WHY it is shared: the Jobs, Status, History and Overview tabs are separate
     * page bodies and each used to carry its own copy of this CSS and of
     * badgeClassFor()/labelFor(). They had already drifted - History painted
     * SUCCESS with .ur-badge-idle, and History/Overview coloured TIMEOUT red while
     * Jobs (and Runner::notifyImportance, the server's own severity map) treat it
     * as a WARNING. One palette + one vocabulary is the fix.
     *
     * window.urBadge:
     *   CLASSES        every modifier class, so apply() can clear the previous one;
     *   classFor(s)    state -> modifier class (matches ur_state_badge_class);
     *   labelFor(s)    state -> label        (matches ur_state_label);
     *   apply(el, s)   clear + set the class and the textContent in one call.
     * All static markup; no user data is interpolated.
     */
    function ur_emit_badge_assets(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        ur_emit_i18n();
        ?>
<style>
/* State badges. Colors read correctly under any webGui theme (fixed values with
   a dynamix palette var where one exists). */
.ur-badge[hidden] { display: none; }
.ur-badge {
  display: inline-block;
  min-width: 64px;
  padding: 2px 10px;
  border-radius: 10px;
  font-size: 11px;
  font-weight: bold;
  text-align: center;
  color: #fff;
  line-height: 1.6;
  white-space: nowrap;
}
.ur-badge-success  { background: #1c7d3f; }                 /* green  */
/* White text on every badge, each background >= 4.5:1 against it (WCAG AA for
   11px text): warning #b15c00 4.8:1, pending #5f6368 6.0:1, aborted #6b6b6b 5.3:1.
   UR.Dashboard.page carries the same values. */
.ur-badge-warning  { background: #b15c00; }
.ur-badge-failed   { background: var(--red-800, #b71c1c); } /* red    */
.ur-badge-aborted  { background: #6b6b6b; }                 /* grey   */
.ur-badge-pending  { background: #5f6368; }                 /* grey   */
.ur-badge-running  { background: #1565c0; animation: ur-pulse 1.3s ease-in-out infinite; }
/* Not part of the run-state vocabulary: the Status tab's "nothing running"
   indicator. Neutral grey, so idle never reads as a success. */
.ur-badge-idle     { background: #757575; }
@keyframes ur-pulse { 0%,100% { opacity: 1; } 50% { opacity: 0.55; } }
</style>
<script type="text/javascript">
/* The ONE client-side state-badge vocabulary: PageHelpers::STATES, the same map
 * ur_state_badge_class() / ur_state_label() render from. */
(function () {
  'use strict';
  if (window.urBadge) { return; }

  var STATES = <?=ur_js(PageHelpers::STATES)?>;
  var CLASSES = [];
  Object.keys(STATES).forEach(function (k) {
    var c = 'ur-badge-' + STATES[k].cls;
    if (CLASSES.indexOf(c) === -1) { CLASSES.push(c); }
  });

  function key(state) { var k = String(state || '').toUpperCase(); return STATES[k] ? k : 'PENDING'; }
  function classFor(state) { return 'ur-badge-' + STATES[key(state)].cls; }
  function labelFor(state) { var k = key(state); return urI18n('state.' + k, STATES[k].label); }

  /* Repaint a badge element: drop whatever modifier it had, apply this state's
   * class and label. textContent, never innerHTML. */
  function apply(el, state) {
    if (!el) { return; }
    CLASSES.forEach(function (c) { el.classList.remove(c); });
    el.classList.add(classFor(state));
    el.textContent = labelFor(state);
  }

  window.urBadge = {
    STATES: STATES,
    CLASSES: CLASSES,
    classFor: classFor,
    labelFor: labelFor,
    apply: apply
  };
})();
</script>
        <?php
    }
}

if (!function_exists('ur_tz_note')) {
    /**
     * A short "times are shown in <Zone>" sentence for the tabs that print
     * absolute times.
     *
     * WHY it is worth the pixels: times used to render in the BROWSER's zone and
     * now render in the server's, so a remote admin sees every timestamp shift by
     * their offset with no explanation - which reads as a regression. It is also
     * the only surface where Config::systemTimezone() falling all the way back to
     * UTC (every source missed) is visible to the person who can report it.
     *
     * Returns ESCAPED HTML.
     */
    function ur_tz_note(): string
    {
        return ur_h(sprintf(ur_t_text('Times are shown in the server timezone (%s).'), Config::systemTimezone()));
    }
}

if (!function_exists('ur_emit_time_helpers')) {
    /**
     * Emit (once per page) the shared client-side time formatter, mirroring
     * ur_emit_ajax_helpers()'s once-guard.
     *
     * WHY this is not just `new Date(...).getHours()`: the browser formats in the
     * BROWSER's timezone, but every timestamp this plugin shows means something
     * in the SERVER's - that is the zone crond fires in, rsync stamps in, and the
     * PHP-rendered cells on the Jobs tab already print in. Administering the box
     * from a laptop in another zone made the JS-rendered tabs (Overview, History,
     * live Jobs polling) disagree with the PHP-rendered ones by the offset
     * between them (issue #135). So we ship the server's zone to the page and
     * pin every client-side render to it.
     *
     * urFmtLocal(epochSeconds, withSeconds) -> "2026-08-30 19:40[:10]" in UR_TZ,
     * or the em-dash for a falsy/unparseable value. 'sv-SE' is chosen purely
     * because its locale format is already ISO-shaped, so no manual zero-padding
     * is needed.
     */
    function ur_emit_time_helpers(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        echo '<script type="text/javascript">var UR_TZ = ' . ur_js(Config::systemTimezone()) . ";\n"
            . <<<'JS'
/* Render an epoch in the SERVER's timezone (never the browser's). See
 * ur_emit_time_helpers() for why. */
window.urFmtLocal = function (epoch, withSeconds, format) {
  var n = parseInt(epoch, 10);
  if (!n) { return '\u2014'; }
  var d = new Date(n * 1000);
  if (isNaN(d.getTime())) { return '\u2014'; }
  var opts = {
    timeZone: UR_TZ,
    year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit'
  };
  if (withSeconds) { opts.second = '2-digit'; }
  try {
    if (format) { return format(d, opts.timeZone); }
    /* 'sv-SE' is picked only because its format is already ISO-shaped. Some ICU
     * builds still put a comma between date and time for a component bag, so
     * normalise it - the column is fixed-width. */
    return d.toLocaleString('sv-SE', opts).replace(',', '');
  } catch (e) {
    /* An ICU build that does not know UR_TZ must not silently fall back to the
     * BROWSER's zone - that is exactly the bug this function exists to prevent,
     * and it would look like correct output. Render UTC and SAY so, so a wrong
     * time is visibly wrong. */
    opts.timeZone = 'UTC';
    try {
      return d.toLocaleString('sv-SE', opts).replace(',', '') + ' UTC';
    } catch (e2) {
      return d.toISOString().replace('T', ' ').slice(0, withSeconds ? 19 : 16) + ' UTC';
    }
  }
};
JS
            . "\n</script>\n";
    }
}

if (!function_exists('ur_emit_form_enable_assets')) {
    /**
     * Emit (once per page) a tiny delegated handler that RE-ENABLES the plugin's
     * own form submit ("Apply") buttons the moment the user edits a field or
     * clicks an add/remove control inside one of our forms.
     *
     * WHY (a live UI bug): Unraid's settings framework disables a form's submit
     * button on load until IT detects a change - but it only re-enables forms it
     * manages, NOT the plugin's custom forms. The Credentials *connection* form
     * (a non-markdown <form>) is the worst case: its Apply starts disabled and is
     * NEVER re-enabled, so a connection cannot be saved through the UI at all
     * (typing in a field, even with a real keystroke, leaves Apply greyed out).
     * The markdown Jobs/Global-Settings forms can hit the same dead state.
     *
     * Setting disabled=false on input/change/click is idempotent and cannot fight
     * the framework (which itself only ever ENABLES on change); it simply
     * guarantees the plugin's own buttons become clickable once the form is dirty.
     * All static markup; no user data is interpolated.
     */
    function ur_emit_form_enable_assets(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        ?>
<script type="text/javascript">
(function () {
  'use strict';
  if (window.urFormEnableWired) { return; }
  window.urFormEnableWired = true;

  /* The plugin's forms all carry an id beginning "ur-" (ur-jobs-form,
   * ur-keys-form, ur-conns-form, ur-settings-form). */
  function pluginForm(el) {
    return (el && el.closest) ? el.closest('form[id^="ur-"]') : null;
  }
  function enableSubmit(form) {
    if (!form) { return; }
    var btns = form.querySelectorAll('input[type=submit], button[type=submit]');
    for (var i = 0; i < btns.length; i++) { btns[i].disabled = false; }
  }

  /* Capture phase so we still see the event if a child handler stops bubbling. */
  ['input', 'change'].forEach(function (evt) {
    document.addEventListener(evt, function (ev) {
      enableSubmit(pluginForm(ev.target));
    }, true);
  });
  /* Add/remove controls make a form dirty too. A type=button that only acts
   * (Run, Logs, Test connection) does not: those carry no data-ur-edit. */
  document.addEventListener('click', function (ev) {
    var btn = (ev.target && ev.target.closest) ? ev.target.closest('button') : null;
    if (btn && (btn.type !== 'button' || btn.hasAttribute('data-ur-edit'))) { enableSubmit(pluginForm(btn)); }
  }, true);
})();
</script>
        <?php
    }
}

if (!function_exists('ur_emit_page_assets')) {
    /**
     * Emit (once per document) the CSS and JS every tab shares. The webGui
     * renders all seven tabs into ONE document (Tabs="true"), so per-tab copies
     * of these rules and helpers were redefined up to seven times and had
     * drifted: relative times disagreed between Overview and Jobs, and the
     * ur-ok / ur-err classes urAjax.show() assigns had no rule at all, so a
     * failure looked exactly like a success.
     *
     * window.urUtil mirrors PageHelpers (relativeTime, nextRunLabel, lastRunLabel, dryRunLine)
     * and Runner::formatDuration; times render in UR_TZ via window.urFmtLocal.
     */
    function ur_emit_page_assets(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        ur_emit_i18n();
        ur_emit_time_helpers();
        ?>
<style>
/* Paired with the HTML5 `required` attribute; no <abbr> underline. */
.ur-required { color: var(--red-800, #b71c1c); font-weight: bold; text-decoration: none; cursor: help; }
/* NOT blockquote.inline_help: the dynamix base CSS hides that unless help mode is on. */
.ur-empty-state {
  margin: 10px 0; padding: 10px 12px; border-radius: 4px;
  background: var(--blue-100, #d9edf7); border: 1px solid var(--blue-200, #bce8f1);
  color: var(--blockquote-text-color, #31708f);
}
.ur-result { margin: 6px 0; white-space: pre-wrap; }
.ur-ok { color: var(--green-800, #1c7d3f); }
.ur-err { color: var(--red-800, #b71c1c); font-weight: bold; }
/* Small action buttons (log View / Copy / Download). The resets shed the webGui
   <button> chrome (min-width, uppercase, margins) so a <button> and an <a> match. */
.ur-btn {
  display: inline-block; padding: 3px 10px; margin: 0; min-width: 0; border: 1px solid transparent;
  border-radius: 4px; cursor: pointer; vertical-align: middle;
  font-size: 12px; font-weight: bold; line-height: 1.5; letter-spacing: normal;
  text-decoration: none; text-transform: none;
}
.ur-btn-dl    { background: var(--green, #1c7d3f); color: #fff; }
.ur-btn-copy  { background: var(--blue-500, #216feb); color: #fff; }
.ur-btn-plain { background: rgba(127,127,127,0.15); border-color: rgba(127,127,127,0.4); color: inherit; }
.ur-btn-sm    { padding: 1px 8px; font-size: 11px; }
.ur-btn:hover { filter: brightness(1.12); text-decoration: none; }
/* A plain always-visible notice (NOT blockquote.inline_help, which the help toggle hides). */
.ur-notice {
  margin: 0 0 8px; padding: 6px 10px; border-radius: 4px; font-size: 12px; line-height: 1.5;
  background: rgba(127,127,127,0.10); border: 1px solid rgba(127,127,127,0.30);
}
.ur-notice-warn { background: rgba(177,92,0,0.12); border-color: #b15c00; }
/* The dry-run line under Last run: neutral, it never sets the badge. */
.ur-dry-run { font-size: 0.9em; color: var(--color-text-secondary, #666); }
/* Placeholders read as hints, not as configured values. */
.ur-jobs-page input::placeholder, .ur-jobs-page textarea::placeholder,
.ur-settings-page input::placeholder,
#ur-conns-form input::placeholder, #ur-conns-form textarea::placeholder,
#ur-key-new input::placeholder, #ur-key-new textarea::placeholder { color: var(--color-text-secondary, #8a8a8a); opacity: 1; font-style: italic; }
/* A short always-visible hint under a control (inline_help is hidden until the page Help toggle). */
.ur-hint { margin: 4px 0 0; font-size: 12px; line-height: 1.45; color: var(--color-text-secondary, #666); }
/* Long help, collapsed until asked for. */
.ur-details { margin: 6px 0 0; font-size: .9em; }
.ur-details > summary { cursor: pointer; color: var(--blockquote-text-color, #31708f); }
.ur-details > p { margin: 6px 0 0; }
/* Destructive action: outlined red, pushed to the right edge of its (flex) row. */
.ur-btn-danger, .ur-btn-danger:hover {
  margin-left: auto !important; background: transparent !important; background-image: none !important;
  color: var(--red-800, #b71c1c) !important; border: 1px solid var(--red-800, #b71c1c) !important;
}
.ur-dirty-note { font-size: 12px; font-weight: bold; color: #b15c00; }
/* Collapsible cards (jobs and connections): a one-line header, body hidden by default. */
.ur-job-card { border: 1px solid var(--border-color, #444); border-radius: 6px; margin: 8px 0; padding: 6px 8px; }
.ur-job-head {
  display: flex; align-items: center; gap: 8px; cursor: pointer;
  padding: 6px 4px; border-radius: 4px; -webkit-user-select: none; user-select: none;
}
.ur-job-head:hover { background: var(--color-tablebody, rgba(127,127,127,0.12)); }
.ur-job-head:focus { outline: 1px solid var(--blue-200, #bce8f1); outline-offset: 1px; }
.ur-job-caret { display: inline-block; font-size: 11px; transition: transform .12s ease-in-out; opacity: 0.8; }
.ur-job-card.ur-open .ur-job-caret { transform: rotate(90deg); }
.ur-job-title { font-weight: bold; }
.ur-job-sub { margin-left: auto; color: var(--color-text-secondary, #666); font-size: 12px; white-space: nowrap; }
/* Slider switch for boolean rows (a restyled checkbox; the hidden "0" before it
   still posts an unchecked value). */
input.ur-switch {
  -webkit-appearance: none; -moz-appearance: none; appearance: none;
  position: relative; display: inline-block; vertical-align: middle;
  width: 40px; height: 20px; margin: 0; padding: 0;
  border-radius: 20px; cursor: pointer;
  background: var(--color-tablebody, #b0b0b0);
  transition: background .15s ease-in-out;
}
input.ur-switch::before {
  content: ""; position: absolute; top: 2px; left: 2px;
  width: 16px; height: 16px; border-radius: 50%;
  background: #fff; box-shadow: 0 1px 2px rgba(0,0,0,0.3);
  transition: transform .15s ease-in-out;
}
input.ur-switch:checked { background: var(--green, #1c7d3f); }
input.ur-switch:checked::before { transform: translateX(20px); }
input.ur-switch:focus-visible { outline: 2px solid var(--blue-500, #2196f3); outline-offset: 2px; }
input.ur-switch:disabled { opacity: 0.5; cursor: default; }
</style>
<script type="text/javascript">
(function () {
  'use strict';
  if (window.urUtil) { return; }

  var UNITS = [['d', 86400], ['h', 3600], ['m', 60], ['s', 1]];

  /* PageHelpers::relativeTime: two largest adjacent units, the second dropped
   * when zero ("in 1h 36m", "6d 7h ago", "45s ago"). */
  function relativeTime(epoch, now) {
    var delta = Math.round(epoch - now), abs = Math.abs(delta), text = '';
    if (abs < 1) { return urI18n('rel.now', 'now'); }
    for (var i = 0; i < UNITS.length; i++) {
      if (abs < UNITS[i][1]) { continue; }
      text = Math.floor(abs / UNITS[i][1]) + UNITS[i][0];
      if (i + 1 < UNITS.length) {
        var n = Math.floor((abs % UNITS[i][1]) / UNITS[i + 1][1]);
        if (n > 0) { text += ' ' + n + UNITS[i + 1][0]; }
      }
      break;
    }
    return delta > 0 ? urI18n('rel.future', 'in %s', text) : urI18n('rel.past', '%s ago', text);
  }

  /* Runner::formatDuration: "1h 2m 3s", "2m 5s", "45s". */
  function formatDuration(sec) {
    sec = Math.max(0, parseInt(sec, 10) || 0);
    var h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
    if (h > 0) { return h + 'h ' + m + 'm ' + s + 's'; }
    if (m > 0) { return m + 'm ' + s + 's'; }
    return s + 's';
  }

  function isoToEpoch(iso) {
    if (!iso) { return 0; }
    var t = Date.parse(iso);
    return isNaN(t) ? 0 : Math.floor(t / 1000);
  }

  /* Attribute-selector escaper for our slug-shaped ids. */
  function cssEsc(v) { return String(v).replace(/["\\]/g, '\\$&'); }

  /* PageHelpers::nextRunLabel, clause for clause: manual-only, disabled,
   * em-dash, time. A getStatus entry carries manualOnly, enabled, nextRun. */
  function nextRunLabel(s, now) {
    if (s && s.manualOnly) { return urI18n('next.manual', 'manual (on demand)'); }
    if (s && s.enabled === false) { return urI18n('next.disabled', 'disabled'); }
    if (!s || !s.nextRun) { return '\u2014'; }
    return window.urFmtLocal(s.nextRun) + ' (' + relativeTime(s.nextRun, now) + ')';
  }

  /* PageHelpers::lastRunLabel for a getStatus lastReal object. */
  function lastRunLabel(lastRun, now) {
    var fin = lastRun ? isoToEpoch(lastRun.finishedAt) : 0;
    if (!fin) { return '\u2014'; }
    return window.urFmtLocal(fin) + ' (' + relativeTime(Math.min(fin, now), now) + ')';
  }

  /* PageHelpers::dryRunLine for a getStatus lastDryRun object. */
  function dryRunLine(dry, now) {
    return dry ? urI18n('dryRun.' + dry.state, dry.label) + ' \u00b7 ' + lastRunLabel(dry, now) : '';
  }

  /* Reload after a successful save so the server-rendered state is current.
   * Held longer when the save came back with warnings, so they can be read. */
  var RELOAD_MS = 800, RELOAD_WARN_MS = 6000;
  function reloadSoon(hasWarnings) {
    setTimeout(function () { window.location.reload(); }, hasWarnings ? RELOAD_WARN_MS : RELOAD_MS);
  }

  /* Save a log via fetch, not a bare <a download> navigation: a log that is
   * gone (RAM, cleared on reboot) answers with a JSON error envelope, which a
   * plain anchor would save as "handler.json". onError(message) gets the reason. */
  function downloadFile(href, onError) {
    fetch(href, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) {
        var ct = r.headers.get('Content-Type') || '';
        if (!r.ok || ct.indexOf('application/json') !== -1) {
          return r.json().then(
            function (j) { throw new Error((j && j.error) ? j.error : urI18n('log.unavailable', 'Log not available.')); },
            function () { throw new Error(urI18n('log.unavailable', 'Log not available.')); }
          );
        }
        var fname = 'run.log';
        var m = (r.headers.get('Content-Disposition') || '').match(/filename="?([^"]+)"?/);
        if (m) { fname = m[1]; }
        return r.blob().then(function (blob) { return { blob: blob, fname: fname }; });
      })
      .then(function (res) {
        var url = URL.createObjectURL(res.blob);
        var a = document.createElement('a');
        a.className = 'localURL';
        a.href = url; a.download = res.fname;
        document.body.appendChild(a); a.click(); document.body.removeChild(a);
        setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
      })
      .catch(function (err) {
        onError((err && err.message) ? err.message : urI18n('log.notInRam', 'Log not available (run logs live in RAM and are cleared on reboot).'));
      });
  }

  /* Copy text and flash the button; without the Clipboard API (a non-secure
   * context) select fallbackEl so the user can copy it by hand. */
  function copyText(text, btn, fallbackEl) {
    function selectIt() {
      var rng = document.createRange(); rng.selectNodeContents(fallbackEl);
      var sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(rng);
      try { document.execCommand('copy'); } catch (e) { /* left selected */ }
    }
    function flash() { var o = btn.textContent; btn.textContent = urI18n('copied', 'Copied!'); setTimeout(function () { btn.textContent = o; }, 1200); }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(flash).catch(selectIt);
    } else {
      selectIt();
    }
  }

  /* ---- collapsible cards (Jobs + Connections) ---- */
  function setCardOpen(card, open) {
    if (!card) { return; }
    var body = card.querySelector('.ur-job-body');
    var head = card.querySelector('.ur-job-head');
    card.classList.toggle('ur-open', open);
    if (body) { body.hidden = !open; }
    if (head) { head.setAttribute('aria-expanded', open ? 'true' : 'false'); }
  }
  document.addEventListener('click', function (ev) {
    var head = ev.target && ev.target.closest ? ev.target.closest('.ur-job-head') : null;
    if (head) { var c = head.closest('.ur-job-card'); setCardOpen(c, !c.classList.contains('ur-open')); }
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter' && ev.key !== ' ' && ev.key !== 'Spacebar') { return; }
    var head = ev.target && ev.target.classList && ev.target.classList.contains('ur-job-head') ? ev.target : null;
    if (!head) { return; }
    ev.preventDefault();
    var c = head.closest('.ur-job-card');
    setCardOpen(c, !c.classList.contains('ur-open'));
  });
  /* The header title follows the card's Name field. */
  document.addEventListener('input', function (ev) {
    var t = ev.target;
    if (!t || !t.name || !/\[name\]$/.test(t.name) || !t.closest) { return; }
    var card = t.closest('.ur-job-card');
    var title = card ? card.querySelector('.ur-job-title') : null;
    if (title) { title.textContent = (t.value || '').trim() || title.getAttribute('data-untitled') || ''; }
  });
  /* Before the browser validates an Apply, open every collapsed card holding an
   * invalid field: a required control in a hidden region is "not focusable",
   * so the submit would be blocked with no visible bubble. */
  document.addEventListener('click', function (ev) {
    var b = ev.target && ev.target.closest ? ev.target.closest('input[type=submit], button[type=submit]') : null;
    if (!b || !b.form) { return; }
    Array.prototype.forEach.call(b.form.querySelectorAll('.ur-job-card'), function (card) {
      var body = card.querySelector('.ur-job-body');
      if (!card.classList.contains('ur-open') && body && body.querySelector(':invalid')) { setCardOpen(card, true); }
    });
  }, true);

  /* All tabs live in one document; show the tab that holds el. Unraid's tab
   * markup differs by release (a radio inside div.tab, or role=tab buttons
   * driving role=tabpanel), so look for either around el. */
  function showTabOf(el) {
    for (var p = el.parentElement; p && p !== document.body; p = p.parentElement) {
      var ctl = null;
      if (p.getAttribute('role') === 'tabpanel') {
        ctl = document.getElementById(p.getAttribute('aria-labelledby') || '')
          || (p.id ? document.querySelector('[aria-controls="' + cssEsc(p.id) + '"]') : null);
      } else if (p.classList.contains('tab')) {
        ctl = p.querySelector('input[type=radio]');
      }
      if (ctl) { if (!ctl.checked && ctl.getAttribute('aria-selected') !== 'true') { ctl.click(); } return true; }
    }
    return false;
  }
  /* a.ur-goto[href="#id"]: switch to that element's tab, open it when it is a
   * card, and scroll it into view. false when no tab control was found: the
   * caller then leaves the native #anchor navigation alone. */
  function reveal(id) {
    var el = id ? document.getElementById(id) : null;
    if (!el) { return false; }
    if (el.classList.contains('ur-job-card')) { setCardOpen(el, true); }
    if (!showTabOf(el)) { return false; }
    setTimeout(function () {
      el.scrollIntoView({ block: 'start' });
      var f = el.querySelector('.ur-job-head') || el;
      if (f.focus) { f.focus({ preventScroll: true }); }
    }, 0);
    return true;
  }
  document.addEventListener('click', function (ev) {
    var a = ev.target && ev.target.closest ? ev.target.closest('a.ur-goto') : null;
    if (a && reveal((a.getAttribute('href') || '').replace(/^#/, ''))) { ev.preventDefault(); }
  });

  window.urUtil = {
    HANDLER_URL: <?=ur_js(PageHelpers::HANDLER_URL)?>,
    setCardOpen: setCardOpen,
    reveal: reveal,
    relativeTime: relativeTime,
    formatDuration: formatDuration,
    isoToEpoch: isoToEpoch,
    cssEsc: cssEsc,
    nextRunLabel: nextRunLabel,
    lastRunLabel: lastRunLabel,
    dryRunLine: dryRunLine,
    reloadSoon: reloadSoon,
    downloadFile: downloadFile,
    copyText: copyText
  };
})();
</script>
        <?php
    }
}

if (!function_exists('ur_emit_status_poller')) {
    /**
     * Emit (once per document) window.urStatus, the ONE getStatus poller that
     * Overview, Jobs, Status and History subscribe to. Each tab used to run its own loop
     * in the shared document whichever tab was visible - Status at 1 s forever -
     * while the Jobs loop stopped when idle and missed scheduled runs.
     *
     * Cadence: 2 s while any job runs (or for 10 s after refresh(), so a launch
     * shows before its runner registers), else 15 s. One request in flight at a
     * time; nothing is fetched while the document is hidden, and it polls at
     * once when it becomes visible again.
     *
     *   subscribe(fn)  fn(payload) after every successful poll (and at once with
     *                  the last payload); the first subscriber starts polling.
     *   refresh()      poll now and stay fast for a while.
     *   last() / now() the last payload / the server clock estimated from it.
     *   anyRunning()
     */
    function ur_emit_status_poller(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        ur_emit_page_assets();
        ?>
<script type="text/javascript">
(function () {
  'use strict';
  if (window.urStatus) { return; }

  var FAST_MS = 2000, IDLE_MS = 15000, KICK_MS = 10000;
  var subs = [], last = null, lastAt = 0, inflight = false, again = false, timer = null, fastUntil = 0;

  function anyRunning() {
    var jobs = (last && last.jobs) || {};
    return Object.keys(jobs).some(function (k) { return !!(jobs[k] && jobs[k].running); });
  }

  function schedule() {
    if (timer) { clearTimeout(timer); timer = null; }
    if (document.hidden || !subs.length) { return; }
    timer = setTimeout(poll, (anyRunning() || Date.now() < fastUntil) ? FAST_MS : IDLE_MS);
  }

  function poll() {
    /* Covers a page loaded in a background tab and a refresh queued behind a
     * request that lands after the tab was hidden; visibilitychange re-arms. */
    if (document.hidden) { return; }
    if (inflight) { again = true; return; }
    inflight = true;
    fetch(window.urUtil.HANDLER_URL + '?action=getStatus', { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (body) {
        if (!body || !body.ok || !body.jobs) { return; }
        last = body;
        lastAt = Date.now();
        subs.forEach(function (fn) {
          try { fn(body); } catch (e) { if (window.console) { window.console.error(e); } }
        });
      })
      .catch(function () { /* transient; the next tick retries */ })
      .then(function () {
        inflight = false;
        if (again) { again = false; poll(); } else { schedule(); }
      });
  }

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) {
      if (timer) { clearTimeout(timer); timer = null; }
    } else if (subs.length) {
      poll();
    }
  });

  window.urStatus = {
    subscribe: function (fn) {
      subs.push(fn);
      if (last) { fn(last); }
      if (subs.length === 1) { poll(); }
    },
    refresh: function () { fastUntil = Date.now() + KICK_MS; poll(); },
    last: function () { return last; },
    now: function () {
      return last ? (parseInt(last.now, 10) + Math.floor((Date.now() - lastAt) / 1000)) : Math.floor(Date.now() / 1000);
    },
    anyRunning: anyRunning
  };
})();
</script>
        <?php
    }
}
