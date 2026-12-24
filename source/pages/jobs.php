<?php
/**
 * jobs.php - the Jobs tab body.
 *
 * Renders one list: a card per job inside the add / edit / remove CRUD form.
 * The card's header row is the job's status (state badge, enabled / transport /
 * schedule, last and next run, Logs / Run / Dry-run / Abort); clicking it
 * expands the editable body:
 *       name, enable switch, transport (SSH|LOCAL), direction (PUSH|PULL),
 *       connection (populated from the saved Credentials connections; an
 *       unknown existing connectionId is preserved as an option so edits don't
 *       drop it), per-job cron schedule, add/remove source->dest pair rows,
 *       a "use global defaults" toggle gating the whitelisted rsync options
 *       block, log-level select, notify-mode select, and pre/post hook
 *       textareas.
 *
 * Nested field names round-trip straight back into $_POST, e.g.
 *   jobs[<i>][name]
 *   jobs[<i>][pairs][<k>][local]
 *   jobs[<i>][rsyncOptions][archive]
 *   jobs[<i>][rsyncOptions][filters][type][]
 *   jobs[<i>][rsyncOptions][filters][pattern][]
 *
 * New jobs / pair rows are created client-side by cloning a hidden template and
 * rewriting the row index placeholders, so the indices stay contiguous and the
 * names round-trip. Every rendered value is htmlspecialchars-escaped.
 *
 * Per-job Run / Dry-run / Abort buttons POST to the handler (CSRF-checked) to
 * launch / stop the detached runner; Run/Dry-run are disabled while a job is
 * running (RunState::isRunning), Abort while it is idle. After a click the
 * shared getStatus poller (window.urStatus) refreshes the badges and button
 * state in place (no reload).
 */

require_once '/usr/local/emhttp/plugins/unraid.rsync/include/Config.php';
require_once '/usr/local/emhttp/plugins/unraid.rsync/include/Job.php';
require_once '/usr/local/emhttp/plugins/unraid.rsync/include/Credentials.php';
require_once '/usr/local/emhttp/plugins/unraid.rsync/include/RunState.php';
require_once '/usr/local/emhttp/plugins/unraid.rsync/include/Runner.php';
require_once '/usr/local/emhttp/plugins/unraid.rsync/include/Cron.php';
require_once '/usr/local/emhttp/plugins/unraid.rsync/pages/_options_form.php';

$csrf = ur_render_csrf_token();

// If the on-disk config can't be read (unreadable, corrupt, or from a newer
// schema), render defaults for DISPLAY only but surface a visible warning -
// otherwise it looks like jobs were lost, and the handler will refuse the save
// (409) anyway. We never persist on load.
$loadError = '';
try {
    $config = PageHelpers::config();
} catch (Throwable $e) {
    $config = Config::defaults();
    $loadError = $e->getMessage();
}
$jobs        = (isset($config['jobs']) && is_array($config['jobs'])) ? $config['jobs'] : [];
$globalOpts  = $config['global']['defaultRsyncOptions'] ?? Config::defaultRsyncOptions();
$handlerUrl  = PageHelpers::HANDLER_URL;

// Load the saved connections so the per-job Connection select can be populated.
// Point Credentials at the configured secrets dir (if any) BEFORE loading, so
// a custom global.secretsDir resolves credentials.json from the same place
// the handler writes it - see ur_push_secrets_dir_override(). A credentials
// read error here is non-fatal for the Jobs tab: we just render an empty
// connection list (the Connections tab surfaces the real error).
ur_push_secrets_dir_override();
$urConnections = [];
try {
    $credsForJobs = Credentials::load();
    $urConnections = (isset($credsForJobs['connections']) && is_array($credsForJobs['connections']))
        ? $credsForJobs['connections'] : [];
} catch (Throwable $e) {
    $urConnections = [];
}

function ur_schedule_number(string $class, string $label, int $selected, int $first, int $last, bool $enabled): void
{
    echo '<select class="' . ur_h($class) . '" aria-label="' . ur_h(ur_t_text($label)) . '"' . ($enabled ? '' : ' disabled') . '>';
    for ($i = $first; $i <= $last; $i++) {
        $text = $first === 0 ? sprintf('%02d', $i) : (string) $i;
        echo '<option value="' . $i . '"' . ($i === $selected ? ' selected' : '') . '>' . $text . '</option>';
    }
    echo '</select>';
}

/**
 * Render one editable job card. $index is either an int (an existing job's row
 * index) or the literal placeholder "__IDX__" for the JS template.
 *
 * @param array<string,mixed> $job
 * @param int|string          $index
 */
function ur_render_job_card($job, $index): void
{
    $p   = 'jobs[' . $index . ']';                  // POST name prefix
    $idb = 'ur_job_' . $index;                      // DOM-id base
    $job = is_array($job) ? $job : Config::defaultJob();

    $name        = (string) ($job['name'] ?? '');
    $id          = (string) ($job['id'] ?? '');
    $enabled     = !empty($job['enabled']);
    $manualOnly  = !empty($job['manualOnly']);
    $schedule    = (string) ($job['schedule'] ?? '0 3 * * *');
    $transport   = (string) ($job['transport'] ?? 'SSH');
    $direction   = (string) ($job['direction'] ?? 'PUSH');
    $connId      = (string) ($job['connectionId'] ?? '');
    $useGlobal   = !empty($job['useGlobalDefaults']);
    $logLevel    = (string) ($job['logLevel'] ?? 'normal');
    $notifyMode  = (string) ($job['notifyMode'] ?? 'failure-only');
    $preHook     = (string) ($job['preHook'] ?? '');
    $postHook    = (string) ($job['postHook'] ?? '');
    $marker      = (string) ($job['targetMarker'] ?? '');
    $markerText  = (string) ($job['targetMarkerContent'] ?? '');
    $pairs       = (isset($job['pairs']) && is_array($job['pairs'])) ? $job['pairs'] : [];
    $snapshot    = Config::normalizeSnapshot($job['snapshot'] ?? null);
    $snapOn      = $snapshot !== null;
    $pullSnapshot = $transport === 'SSH' && $direction === 'PULL';
    $snapshot    = $snapshot ?? Config::defaultSnapshot();
    $opts        = (isset($job['rsyncOptions']) && is_array($job['rsyncOptions']))
        ? $job['rsyncOptions'] : Config::defaultRsyncOptions();

    $hasId = ($id !== '' && strpos($id, '__IDX__') === false);
    echo '<div class="ur-job-card" data-index="' . ur_h($index) . '"' . ($hasId ? ' id="' . ur_h('ur-jobcard-' . $id) . '" data-jobid="' . ur_h($id) . '"' : '') . '>';

    // The run controls sit beside the head, not inside it: the head is
    // role="button" and the shared accordion toggles on any click within it.
    $weekdays = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    $preset = PageHelpers::scheduleFrequency($schedule);
    $frequency = $manualOnly ? 'manual' : $preset;
    [$minute, $hour, $monthDay, , $weekday] = explode(' ', $preset === 'custom' ? '0 3 * * *' : $schedule);
    $time = sprintf('%02d:%02d', $hour === '*' ? 3 : (int) $hour, (int) $minute);
    $scheduleLabel = match ($frequency) {
        'manual' => ur_t_text('Manual only'),
        'hourly' => sprintf(ur_t_text('Hourly at minute %d'), (int) $minute),
        'daily' => sprintf(ur_t_text('Daily at %s'), $time),
        'weekly' => sprintf(ur_t_text('Every %s at %s'), ur_t_text($weekdays[(int) $weekday]), $time),
        'monthly' => sprintf(ur_t_text('Monthly on day %d at %s'), (int) $monthDay, $time),
        default => $schedule,
    };
    $summaryBits = array_filter([
        $enabled ? ur_t_text('Enabled') : ur_t_text('Disabled'),
        ur_t_text(PageHelpers::TRANSPORT_LABELS[$transport] ?? $transport),
        $scheduleLabel,
    ]);
    $running = $hasId && PageHelpers::running($id);
    echo '<div class="ur-job-row">';
    echo '<div class="ur-job-head" role="button" tabindex="0" aria-expanded="false" aria-controls="' . ur_h($idb . '_body') . '">';
    echo '<span class="ur-job-caret" aria-hidden="true">&#9654;</span>';
    echo '<span class="ur-job-title" data-untitled="' . ur_h(ur_t_text('(unnamed job)')) . '">' . ur_h($name !== '' ? $name : ur_t_text('(unnamed job)')) . '</span>';
    if ($hasId) {
        $now      = time();
        $summary  = Runner::readSummary($id);
        $lastReal = Runner::lastRealFor($id, $summary);
        $state    = PageHelpers::deriveState($running, $lastReal);
        $dryLine  = PageHelpers::dryRunLine(PageHelpers::lastDryRun($summary), $now);
        $snapLast = $snapOn ? Snapshot::lastSnapshot($summary) : null;
        echo '<span class="ur-badge ur-state-badge ' . ur_h(ur_state_badge_class($state)) . '" data-jobid="' . ur_h($id) . '">' . ur_h(ur_state_label($state)) . '</span>';
    }
    echo '<span class="ur-job-sub">' . ur_h(implode(' · ', $summaryBits)) . '</span>';
    if ($hasId) {
        echo '<div class="ur-last-run-cell" data-label="' . ur_h(ur_t_text('Last run')) . '">' . ur_h(PageHelpers::lastRunLabel($lastReal, $now))
            . ($dryLine !== '' ? '<div class="ur-dry-run">' . ur_h($dryLine) . '</div>' : '')
            . ($snapLast !== null ? '<div class="ur-snap-status" title="' . ur_h($snapLast['stamp']) . '">' . ur_h($snapLast['label']) . '</div>' : '')
            . '</div>';
        echo '<div class="ur-next-run-cell" data-label="' . ur_h(ur_t_text('Next run')) . '">' . ur_h(PageHelpers::nextRunLabel($job, $now)) . '</div>';
    }
    echo '</div>';
    if ($hasId) {
        $label   = $name !== '' ? $name : $id;
        $attrs   = ' data-jobid="' . ur_h($id) . '" data-jobname="' . ur_h($label) . '"';
        $runDis  = $running ? ' disabled' : '';
        echo '<div class="ur-job-row-actions">';
        echo '<button type="button" class="ur-job-viewlog"' . $attrs . ' aria-label="' . ur_h(sprintf(ur_t_text('Logs for %s'), $label)) . '">' . ur_h(ur_t_text('Logs')) . '</button>';
        echo '<button type="button" class="ur-job-run"' . $attrs . ' aria-label="' . ur_h(sprintf(ur_t_text('Run %s'), $label)) . '"' . $runDis . '>' . ur_h(ur_t_text('Run')) . '</button>';
        echo '<button type="button" class="ur-job-dry"' . $attrs . ' aria-label="' . ur_h(sprintf(ur_t_text('Dry-run %s'), $label)) . '"' . $runDis . '>' . ur_h(ur_t_text('Dry-run')) . '</button>';
        echo '<button type="button" class="ur-job-abort"' . $attrs . ' aria-label="' . ur_h(sprintf(ur_t_text('Abort %s'), $label)) . '"' . ($running ? '' : ' disabled') . '>' . ur_h(ur_t_text('Abort')) . '</button>';
        echo '<span class="ur-dirty-note" data-jobid="' . ur_h($id) . '" hidden>' . ur_h(ur_t_text('Apply changes first')) . '</span>';
        echo '</div>';
    }
    echo '</div>'; // .ur-job-row
    if ($hasId) {
        echo '<div class="ur-job-run-result ur-result" data-jobid="' . ur_h($id) . '"></div>';
    }

    // The editable body. `hidden` keeps it collapsed by default; a display:none
    // region still SUBMITS its fields, so saved values are never lost while
    // collapsed. (New cards are expanded by the Add-job handler, and any card
    // with an invalid required field is auto-expanded before submit validation.)
    echo '<div class="ur-job-body" id="' . ur_h($idb . '_body') . '" hidden>';

    // Hidden id (preserved across edits; blank for a new job - handler slugs it).
    echo '<input type="hidden" name="' . ur_h($p . '[id]') . '" value="' . ur_h($id) . '">';

    echo '<dl>';

    // name (required)
    echo '<dt><label for="' . ur_h($idb . '_name') . '">' . ur_h(ur_t_text('Name')) . '</label>' . ur_required_mark() . ':</dt>';
    echo '<dd><input type="text" id="' . ur_h($idb . '_name') . '" name="' . ur_h($p . '[name]') . '" value="' . ur_h($name) . '" required></dd>';

    // enabled (checkbox; styled as a switch by webGui where available)
    echo '<dt><label for="' . ur_h($idb . '_enabled') . '">' . ur_h(ur_t_text('Enabled')) . '</label>:</dt>';
    echo '<dd>';
    echo '<input type="hidden" name="' . ur_h($p . '[enabled]') . '" value="0">';
    echo '<input type="checkbox" class="ur-switch ur-job-enabled" id="' . ur_h($idb . '_enabled') . '" name="' . ur_h($p . '[enabled]') . '" value="1"' . ($enabled ? ' checked' : '') . '>';
    echo '</dd>';

    // transport (drives whether Connection is required - see the JS toggle)
    echo '<dt><label for="' . ur_h($idb . '_transport') . '">' . ur_h(ur_t_text('Transport')) . '</label>:</dt>';
    echo '<dd><select id="' . ur_h($idb . '_transport') . '" class="ur-transport-select" data-conn="' . ur_h($idb . '_conn') . '" name="' . ur_h($p . '[transport]') . '">';
    foreach (['SSH', 'LOCAL', 'DAEMON'] as $val) {
        $sel = ($transport === $val) ? ' selected' : '';
        echo '<option value="' . ur_h($val) . '"' . $sel . '>' . ur_h(ur_t_text(PageHelpers::TRANSPORT_LABELS[$val])) . '</option>';
    }
    echo '</select></dd>';

    // direction
    echo '<dt><label for="' . ur_h($idb . '_direction') . '">' . ur_h(ur_t_text('Direction')) . '</label>:</dt>';
    echo '<dd><select id="' . ur_h($idb . '_direction') . '" class="ur-direction-select" name="' . ur_h($p . '[direction]') . '">';
    foreach (['PUSH' => 'Push (local → remote)', 'PULL' => 'Pull (remote → local)'] as $val => $lbl) {
        $sel = ($direction === $val) ? ' selected' : '';
        echo '<option value="' . ur_h($val) . '"' . $sel . '>' . ur_h(ur_t_text($lbl)) . '</option>';
    }
    echo '</select>';
    echo '<blockquote class="inline_help"><p>' . ur_h(ur_t_text('Direction applies to SSH and rsync daemon transports; a Local job always copies left to right.')) . '</p></blockquote>';
    echo '</dd>';

    // connection (populated from the saved Credentials connections). REQUIRED
    // for every transport EXCEPT Local (which uses no connection at all), so the
    // `required` attribute and the visual marker are toggled by JS off the
    // transport select (and seeded server-side here for the initial transport).
    // Expressed as "not LOCAL" rather than a list of remote transports so an
    // unknown hand-edited value still gets the marker - the safe side, and it
    // matches Job::validate, which requires a Connection for SSH and DAEMON.
    global $urConnections;
    $conns = is_array($urConnections) ? $urConnections : [];
    $connRequired = ($transport !== 'LOCAL');
    echo '<dt><label for="' . ur_h($idb . '_conn') . '">' . ur_h(ur_t_text('Connection')) . '</label>'
        . '<abbr class="ur-required ur-conn-required" title="' . ur_h(ur_t_text('Required')) . '"'
        . ($connRequired ? '' : ' style="display:none"') . '>*</abbr>:</dt>';
    echo '<dd><select id="' . ur_h($idb . '_conn') . '" class="ur-conn-select" data-transport="' . ur_h($idb . '_transport') . '" name="' . ur_h($p . '[connectionId]') . '"' . ($connRequired ? ' required' : '') . '>';
    echo '<option value=""' . ($connId === '' ? ' selected' : '') . '>' . ur_h(ur_t_text('(none)')) . '</option>';
    $connFound = false;
    // Every connection is rendered; the other transport's are hidden, never
    // dropped (a dropped selected option would clear connectionId on save).
    foreach (PageHelpers::connectionOptions($conns, $transport, $connId) as $o) {
        $connFound = $connFound || $o['id'] === $connId;
        echo '<option value="' . ur_h($o['id']) . '" data-transport="' . ur_h($o['transport']) . '" data-label="' . ur_h($o['label']) . '"'
            . ($o['id'] === $connId ? ' selected' : '') . ($o['hidden'] ? ' hidden' : '') . '>'
            . ur_h($o['label'] . ($o['mismatch'] ? ' ' . ur_t_text('(other transport)') : '')) . '</option>';
    }
    // Preserve an existing connectionId that no longer matches a saved
    // connection (e.g. the connection was deleted) so editing doesn't silently
    // drop the reference; flag it as missing.
    if ($connId !== '' && !$connFound) {
        echo '<option value="' . ur_h($connId) . '" selected>' . ur_h($connId) . ' ' . ur_h(ur_t_text('(missing)')) . '</option>';
    }
    echo '</select>';
    if (empty($conns)) {
        echo '<blockquote class="inline_help"><p>' . ur_h(ur_t_text('Add connections in the Connections tab.')) . '</p></blockquote>';
    } else {
        echo '<blockquote class="inline_help"><p>' . ur_h(ur_t_text('Used for SSH and rsync daemon transports. Manage connections in the Connections tab.')) . '</p></blockquote>';
    }
    echo '</dd>';

    $showTime = in_array($frequency, ['daily', 'weekly', 'monthly'], true);
    echo '<dt><label for="' . ur_h($idb . '_frequency') . '">' . ur_h(ur_t_text('Schedule')) . '</label>:</dt>';
    echo '<dd class="ur-schedule" data-preset="' . ur_h($preset) . '">';
    echo '<input type="hidden" class="ur-manual-only" name="' . ur_h($p . '[manualOnly]') . '" value="' . ($manualOnly ? '1' : '0') . '">';
    echo '<div class="ur-schedule-fields">';
    echo '<select class="ur-frequency" id="' . ur_h($idb . '_frequency') . '">';
    foreach (['manual' => 'Manual only', 'hourly' => 'Hourly', 'daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'custom' => 'Custom cron'] as $value => $label) {
        echo '<option value="' . $value . '"' . ($frequency === $value ? ' selected' : '') . '>' . ur_h(ur_t_text($label)) . '</option>';
    }
    echo '</select>';
    echo '<span data-show="weekly"' . ($frequency === 'weekly' ? '' : ' hidden') . '>' . ur_h(ur_t_text('on'));
    echo ' <select class="ur-weekday" aria-label="' . ur_h(ur_t_text('Day of week')) . '"' . ($frequency === 'weekly' ? '' : ' disabled') . '>';
    foreach ($weekdays as $day => $label) {
        echo '<option value="' . $day . '"' . ((int) $weekday === $day ? ' selected' : '') . '>' . ur_h(ur_t_text($label)) . '</option>';
    }
    echo '</select></span>';
    echo '<span data-show="monthly"' . ($frequency === 'monthly' ? '' : ' hidden') . '>' . ur_h(ur_t_text('on day'));
    ur_schedule_number('ur-month-day', 'Day of month', max(1, (int) $monthDay), 1, 31, $frequency === 'monthly');
    echo '</span>';
    $showMinute = $showTime || $frequency === 'hourly';
    echo '<span data-show="hourly daily weekly monthly"' . ($showMinute ? '' : ' hidden') . '>';
    echo '<span data-show="hourly"' . ($frequency === 'hourly' ? '' : ' hidden') . '>' . ur_h(ur_t_text('at minute')) . '</span>';
    echo '<span data-show="daily weekly monthly"' . ($showTime ? '' : ' hidden') . '>' . ur_h(ur_t_text('at'));
    ur_schedule_number('ur-hour', 'Hour', $hour === '*' ? 3 : (int) $hour, 0, 23, $showTime);
    echo '<span aria-hidden="true">:</span></span>';
    ur_schedule_number('ur-minute', 'Minute', (int) $minute, 0, 59, $showMinute);
    echo '</span>';
    echo '<label data-show="custom"' . ($frequency === 'custom' ? '' : ' hidden') . '>' . ur_h(ur_t_text('Cron expression')) . ur_required_mark();
    echo ' <input type="text" class="ur-cron-input" id="' . ur_h($idb . '_schedule') . '" name="' . ur_h($p . '[schedule]') . '" value="' . ur_h($schedule) . '" placeholder="0 3 * * *"' . ($frequency === 'custom' ? ' required' : '') . '></label>';
    echo '</div>';
    echo '<div class="ur-hint" data-show="manual"' . ($manualOnly ? '' : ' hidden') . '>' . ur_h(ur_t_text('This job is never scheduled. Use Run or Dry-run to start it.')) . '</div>';
    echo '<div class="ur-hint ur-short-month"' . ($frequency === 'monthly' && (int) $monthDay > 28 ? '' : ' hidden') . '>' . ur_h(ur_t_text('Months without this day are skipped.')) . '</div>';
    echo '<div data-show="custom"' . ($frequency === 'custom' ? '' : ' hidden') . '>';
    echo '<div class="ur-cron-human" aria-live="polite"></div>';
    echo '<div class="ur-cron-legend"><code>* * * * *</code> = '
        . ur_h(ur_t_text('minute(0-59) hour(0-23) day-of-month(1-31) month(1-12) day-of-week(0-6, Sun=0)'))
        . ' &nbsp;·&nbsp; ' . ur_h(ur_t_text('e.g.')) . ' <code>0 3 * * *</code> = ' . ur_h(ur_t_text('03:00 daily'))
        . ', <code>*/15 * * * *</code> = ' . ur_h(ur_t_text('every 15 min')) . '</div>';
    echo '</div>';
    echo '<div class="ur-schedule-preview" aria-live="polite"' . ($enabled && !$manualOnly ? '' : ' hidden') . '></div>';
    echo '</dd>';

    // pairs
    $pairsRowsId = $idb . '_pairs';
    echo '<dt>' . ur_h(ur_t_text('Path pairs')) . ':</dt>';
    echo '<dd>';
    echo '<div class="ur-pairs" id="' . ur_h($pairsRowsId) . '" data-prefix="' . ur_h($p . '[pairs]') . '">';
    if (empty($pairs)) {
        ur_render_pair_row($p, 0, [], $snapOn, $job);
    } else {
        foreach ($pairs as $k => $pair) {
            ur_render_pair_row($p, (int) $k, is_array($pair) ? $pair : [], $snapOn, $job);
        }
    }
    echo '</div>';
    echo '<div><button type="button" class="ur-pair-add" data-ur-edit data-rows="' . ur_h($pairsRowsId) . '">' . ur_h(ur_t_text('Add pair')) . '</button></div>';
    // The boxes are local|remote by POSITION, not source|destination (Direction
    // decides), and a daemon module name on an SSH job fails with an opaque
    // link_stat error long after save; only the selected transport's paragraph shows.
    echo '<details class="ur-details"><summary>' . ur_h(ur_t_text('How pairs work')) . '</summary><p>'
        . ur_h(ur_t_text('Push reads from the left on this server. Pull reads from the right on the remote host. For Local jobs both paths are on this server.'))
        . '</p><p class="ur-for-transport" data-transport="SSH"' . ur_transport_style($transport, 'SSH') . '>'
        . ur_h(ur_t_text('For SSH, use an absolute path on the remote host instead of an rsync daemon module name. If your NAS "Rsync Server" page shows only a module such as "backup", use the folder that module points at (for example /volume1/Backup/data).'))
        . '</p><p class="ur-for-transport" data-transport="DAEMON"' . ur_transport_style($transport, 'DAEMON') . '>'
        . ur_h(ur_t_text('For an rsync daemon job the right box is a MODULE reference on the daemon - just "rsync_bkp", or "rsync_bkp/photos" for a folder inside it. No host and no leading slash: the host, port, username and module secret all come from the Connection. To find the module names, use Test connection on the Connections tab: it lists the ones the daemon announces. On a Synology the module is normally the name of the shared folder.'))
        . '</p></details>';
    echo '<div class="ur-snap-only"' . ur_snap_style($snapOn) . '><blockquote class="inline_help" style="display:block;margin:6px 0 0"><p>'
        . ur_h(ur_t_text('In snapshot mode enter a sub-directory name for the destination. Each snapshot holds this pair under <root>/<stamp>/<name>/. Use 1 to 64 letters, digits, "_" or "-", starting with a letter or digit; "latest" is reserved, and each pair of the job needs its own name (compared ignoring case).'))
        . '</p><p>'
        . ur_h(ur_t_text('Seed: allow this pair\'s first copy without a previous snapshot to link against: a full copy. Every pair needs it on the job\'s first snapshot, and so does a pair added later. Once the pair is in a snapshot the flag has no effect and can be cleared.'))
        . '</p></blockquote></div>';
    echo '</dd>';

    // While ON the job's own options are hidden, so the line below says what runs.
    echo '<dt><label for="' . ur_h($idb . '_useglobal') . '">' . ur_h(ur_t_text('Use global defaults')) . '</label>:</dt>';
    echo '<dd>';
    echo '<input type="hidden" name="' . ur_h($p . '[useGlobalDefaults]') . '" value="0">';
    echo '<input type="checkbox" class="ur-switch ur-use-global" id="' . ur_h($idb . '_useglobal') . '" name="' . ur_h($p . '[useGlobalDefaults]') . '" value="1"'
        . ($useGlobal ? ' checked' : '') . ' data-target="' . ur_h($idb . '_opts') . '" data-global-preview="' . ur_h($idb . '_globalpreview') . '">';
    echo '<div class="ur-hint">' . ur_h(ur_t_text('When ON, this job uses the rsync options you set on the Global Settings tab (and follows any change you make there). Turn it OFF to give this job its own options below.')) . '</div>';
    global $globalOpts;
    $gOpts  = is_array($globalOpts) ? $globalOpts : Config::defaultRsyncOptions();
    $none   = ur_t_text('(no options set)');
    $gAttrs = '';
    foreach (array_keys(PageHelpers::TRANSPORT_LABELS) as $t) {
        $line    = PageHelpers::optionsLine($gOpts, $t);
        $gAttrs .= ' data-line-' . strtolower($t) . '="' . ur_h($line !== '' ? $line : $none) . '"';
    }
    $gLine = PageHelpers::optionsLine($gOpts, $transport);
    echo '<div class="ur-global-preview" id="' . ur_h($idb . '_globalpreview') . '"' . ($useGlobal ? '' : ' hidden') . '>'
        . ur_h(ur_t_text('Runs with')) . ': <code class="ur-global-line"' . $gAttrs . '>'
        . ur_h($gLine !== '' ? $gLine : $none) . '</code> '
        . '<a href="#ur-settings-form" class="ur-goto localURL">' . ur_h(ur_t_text('Edit on the Global Settings tab')) . '</a></div>';
    echo '</dd>';

    // log level
    echo '<dt><label for="' . ur_h($idb . '_log') . '">' . ur_h(ur_t_text('Log level')) . '</label>:</dt>';
    echo '<dd><select id="' . ur_h($idb . '_log') . '" name="' . ur_h($p . '[logLevel]') . '">';
    foreach (Job::LOG_LEVELS as $lvl) {
        $sel = ($logLevel === $lvl) ? ' selected' : '';
        echo '<option value="' . ur_h($lvl) . '"' . $sel . '>' . ur_h(ur_t_text(ucfirst($lvl))) . '</option>';
    }
    echo '</select>';
    echo '<div class="ur-hint">' . ur_h(ur_t_text('Quiet and Summary keep the log small; Normal logs every transferred file; Verbose and Debug are for troubleshooting.')) . '</div>';
    echo '<blockquote class="inline_help"><p>'
        . ur_h(ur_t_text('Quiet: errors, every deletion, and the end-of-run summary; files rsync skips, such as symlinks, are neither shown nor counted. Summary: adds one overall progress line every 5% or 30 seconds - no per-file lines, so a big backup stays readable. Normal: a line per transferred file. Verbose/Debug: add itemised changes and rsync protocol debugging - for troubleshooting, and they can make the log very large. Errors and deletions are logged at every level, and a Dry-run is never quieter than Normal so the preview always names what it would change.'))
        . '</p></blockquote>';
    echo '</dd>';

    // notify mode
    echo '<dt><label for="' . ur_h($idb . '_notify') . '">' . ur_h(ur_t_text('Notify')) . '</label>:</dt>';
    echo '<dd><select id="' . ur_h($idb . '_notify') . '" name="' . ur_h($p . '[notifyMode]') . '">';
    foreach (['off' => 'Off', 'success-only' => 'Success only', 'failure-only' => 'Failure only', 'always' => 'Always'] as $val => $lbl) {
        $sel = ($notifyMode === $val) ? ' selected' : '';
        echo '<option value="' . ur_h($val) . '"' . $sel . '>' . ur_h(ur_t_text($lbl)) . '</option>';
    }
    echo '</select></dd>';

    // optional target marker (empty = off)
    echo '<dt><label for="' . ur_h($idb . '_marker') . '">' . ur_h(ur_t_text('Target marker')) . '</label>:</dt>';
    echo '<dd><input type="text" id="' . ur_h($idb . '_marker') . '" name="' . ur_h($p . '[targetMarker]')
        . '" value="' . ur_h($marker) . '" placeholder="' . ur_h(ur_t_text('Off — e.g. /mnt/disks/backup/.unraid-rsync-target')) . '" spellcheck="false">';
    echo ' <input type="text" id="' . ur_h($idb . '_marker_content') . '" name="' . ur_h($p . '[targetMarkerContent]')
        . '" value="' . ur_h($markerText) . '" placeholder="' . ur_h(ur_t_text('expected content (optional)')) . '" spellcheck="false"'
        . ' aria-label="' . ur_h(ur_t_text('Target marker expected content')) . '">';
    echo '<div class="ur-hint">' . ur_h(ur_t_text('Optional: a file on the destination that must exist before the run starts, so an unmounted drive is never written to. Empty = off.')) . '</div>';
    echo '<blockquote class="inline_help"><p>'
        . ur_h(ur_t_text('Protects against writing to an unmounted drive. Optional: the path of a small file on the DESTINATION side (on the remote host for a push, on this server for a pull or a local job) that must exist before the run starts - for example a .unraid-rsync-target file in the root of the backup drive. If it is missing, cannot be read, or does not contain the expected content (when one is set, e.g. a UUID), the run fails before the pre-run hook and before anything is copied. Leave empty to turn the check off.'))
        . '</p></blockquote></dd>';

    // snapshot mode. Every field is always rendered (the JS template is this
    // same card) and only shown and enabled while the switch is on: a disabled
    // field is not posted, so a mirror job posts just snapshot[enabled]=0.
    $sp = $p . '[snapshot]';
    echo '<dt><label for="' . ur_h($idb . '_snapon') . '">' . ur_h(ur_t_text('Snapshot mode')) . '</label>:</dt>';
    echo '<dd>';
    echo '<input type="hidden" name="' . ur_h($sp . '[enabled]') . '" value="0">';
    echo '<input type="checkbox" class="ur-switch ur-snap-toggle" id="' . ur_h($idb . '_snapon') . '" name="' . ur_h($sp . '[enabled]') . '" value="1"' . ($snapOn ? ' checked' : '') . '>';
    echo '<blockquote class="inline_help"><p>' . ur_h(ur_t_text('When ON, every run writes a new dated copy (a snapshot) on the receiver instead of updating one mirror. Requires SSH. Push stores snapshots on the remote host. Pull stores them on this server.')) . '</p></blockquote>';
    echo '<div class="ur-snap-only"' . ur_snap_style($snapOn) . '><blockquote class="inline_help" style="display:block;margin:6px 0 0"><p>'
        . ur_h(ur_t_text('A snapshot is a complete, dated copy of every pair under <root>/<stamp>/ on the receiver. Files that did not change since the previous snapshot are hard links to it (rsync --link-dest), so each snapshot only costs the space of what changed. A snapshot counts only once its run finished cleanly; old ones are pruned by the retention below.'))
        . '</p><p>'
        . ur_h(ur_t_text('The target marker and its expected content above become mandatory, and the snapshot root must be the marker\'s directory or lie inside it. You create the root (mode 0700) and its .ur-snapshot-root file holding this job\'s id; the plugin never creates them.'))
        . '</p><p class="ur-snap-pull"' . ur_snap_style($pullSnapshot) . '>'
        . ur_h(ur_t_text('Pull reads the remote source over SSH. Read-only access is enough. This server runs the hooks and manages the snapshots, including deletions. The connection’s sudo setting is ignored.'))
        . '</p><p class="ur-snap-push"' . ur_snap_style(!$pullSnapshot) . '>'
        . ur_h(ur_t_text('The transfer\'s SSH login must be able to read the root as root: either log in as root, or point Remote rsync path at a wrapper on the receiver that runs rsync through sudo, and turn on "Use sudo on the receiver" on the connection.'))
        . '</p><p>'
        . ur_h(ur_t_text('Pruning starts as a dry run: it logs which snapshots it would delete and deletes none until you turn "Prune dry run" off. Unfinished copies left by failed runs are still cleaned up.'))
        . '</p><p><a href="' . ur_h('https://github.com/sasa-fajkovic/unraid-rsync/blob/main/docs/snapshot-mode.md') . '" target="_blank" rel="noopener noreferrer">' . ur_h(ur_t_text('Full guide')) . '</a>'
        . '</p></blockquote></div>';
    echo '</dd>';

    echo '<dt class="ur-snap-only"' . ur_snap_style($snapOn) . '><label for="' . ur_h($idb . '_snaproot') . '">' . ur_h(ur_t_text('Snapshot root')) . '</label>' . ur_required_mark() . ':</dt>';
    echo '<dd class="ur-snap-only"' . ur_snap_style($snapOn) . '><input type="text" class="ur-snap-field" id="' . ur_h($idb . '_snaproot') . '" name="' . ur_h($sp . '[root]')
        . '" value="' . ur_h($snapshot['root']) . '" placeholder="/mnt/backup/snapshots/appdata" spellcheck="false"' . ur_snap_disabled($snapOn) . '>';
    echo '<div class="ur-hint ur-snap-pull"' . ur_snap_style($pullSnapshot) . '>' . ur_h(ur_t_text('Snapshot root and target marker on this Unraid server, under /mnt.')) . '</div>';
    echo '<div class="ur-hint ur-snap-push"' . ur_snap_style(!$pullSnapshot) . '>' . ur_h(ur_t_text('Snapshot root and target marker on the remote host.')) . '</div>';
    echo '<div class="ur-hint ur-snapshot-id">' . ($hasId
        ? ur_h(ur_t_text('First line of .ur-snapshot-root')) . ' <code>' . ur_h($id) . '</code>'
        : ur_h(ur_t_text('Apply the job to see the ID for .ur-snapshot-root here.'))) . '</div>';
    echo '<blockquote class="inline_help"><p>' . ur_h(ur_t_text('Absolute path on the receiver that holds this job\'s snapshots and nothing else; no other job may write into it. At least two directories deep, three under /mnt.')) . '</p></blockquote></dd>';

    echo '<dt class="ur-snap-only"' . ur_snap_style($snapOn) . '>' . ur_h(ur_t_text('Keep snapshots')) . ':</dt>';
    echo '<dd class="ur-snap-only"' . ur_snap_style($snapOn) . '>';
    foreach (['keepDaily' => 'daily', 'keepWeekly' => 'weekly', 'keepMonthly' => 'monthly'] as $key => $lbl) {
        echo '<label>' . ur_h(ur_t_text($lbl)) . ' <input type="text" class="ur-snap-field" inputmode="numeric" size="4" name="' . ur_h($sp . '[' . $key . ']')
            . '" value="' . ur_h((string) $snapshot[$key]) . '"' . ur_snap_disabled($snapOn) . '></label> ';
    }
    echo '<blockquote class="inline_help"><p>' . ur_h(ur_t_text('Keeps the newest snapshot of each of the last N days (0-366), ISO weeks (0-260) and months (0-120) that have one; at least one in total. The newest snapshot is always kept.')) . '</p></blockquote></dd>';

    echo '<dt class="ur-snap-only"' . ur_snap_style($snapOn) . '><label for="' . ur_h($idb . '_snapmax') . '">' . ur_h(ur_t_text('Max deletions per run')) . '</label>:</dt>';
    echo '<dd class="ur-snap-only"' . ur_snap_style($snapOn) . '><input type="text" class="ur-snap-field" inputmode="numeric" size="4" id="' . ur_h($idb . '_snapmax') . '" name="' . ur_h($sp . '[maxPrunePerRun]')
        . '" value="' . ur_h((string) $snapshot['maxPrunePerRun']) . '"' . ur_snap_disabled($snapOn) . '>';
    echo '<blockquote class="inline_help"><p>' . ur_h(ur_t_text('At most this many old snapshots (1-20) are deleted per run; the rest wait for the next run.')) . '</p></blockquote></dd>';

    echo '<dt class="ur-snap-only"' . ur_snap_style($snapOn) . '><label for="' . ur_h($idb . '_snapprune') . '">' . ur_h(ur_t_text('Prune dry run')) . '</label>:</dt>';
    echo '<dd class="ur-snap-only"' . ur_snap_style($snapOn) . '>';
    echo '<input type="hidden" class="ur-snap-field" name="' . ur_h($sp . '[pruneDryRun]') . '" value="0"' . ur_snap_disabled($snapOn) . '>';
    echo '<input type="checkbox" class="ur-switch ur-snap-field" id="' . ur_h($idb . '_snapprune') . '" name="' . ur_h($sp . '[pruneDryRun]') . '" value="1"' . ($snapshot['pruneDryRun'] ? ' checked' : '') . ur_snap_disabled($snapOn) . '>';
    echo '<blockquote class="inline_help"><p>' . ur_h(ur_t_text('When ON, each run only logs which snapshots it would delete. Review those plans for a while, then turn it OFF to let pruning delete. Older unfinished .inprogress copies are cleaned up either way.')) . '</p></blockquote></dd>';

    // pre/post hooks. Both run as ROOT via a SINGLE `bash -c "$hook"` call
    // (Runner::runHook) — the whole textarea value is one bash script, so
    // multi-line hooks just execute top-to-bottom in one shell session
    // (a variable set on line 1 is still set on line 5); it is NOT one
    // process per line. The textareas are styled as small code editors
    // (monospace, resizable, no wrap/spellcheck, line-numbered gutter so a
    // multi-line script and a single long one-liner are unambiguous at a
    // glance) and a VISIBLE helper explains both hooks + the outcome env
    // vars + the root/secret-leak warning. (The stock blockquote.inline_help
    // is hidden by default unless help mode is on, so the explanation would
    // otherwise be invisible.)
    $hookEnvVars = 'UR_JOB_ID, UR_JOB_NAME, UR_DRY_RUN, UR_TRIGGER, UR_JOB_STATUS, UR_EXIT_CODE';
    echo '<dt>' . ur_h(ur_t_text('Pre / post-run hooks')) . ':</dt>';
    echo '<dd><div class="ur-hook-help">';
    echo '<p class="ur-hook-warn">' . ur_h(ur_t_text('Hooks run with full root privileges — be careful what you put here. Their output is captured into the run log (visible in the UI), so do not echo passwords or keys.')) . '</p>';
    echo '<details class="ur-details"><summary>' . ur_h(ur_t_text('About hooks')) . '</summary>';
    echo '<p>' . ur_h(ur_t_text('Optional shell commands run on THIS server as root (via bash -c) around the transfer: the pre-run hook just before rsync starts, the post-run hook just after it finishes. The post-run hook ALWAYS runs — even when the transfer fails or is aborted.')) . '</p>';
    echo '<p>' . ur_h(ur_t_text('A hook that runs longer than the pre-/post-run hook timeout on the Global Settings tab (30 and 60 minutes by default) is killed: a timed-out pre-run hook fails the run, a timed-out post-run hook turns a successful run into a warning.')) . '</p>';
    echo '<p>' . ur_h(ur_t_text('Use them to prepare or clean up around a backup — e.g. mount/unmount a share, spin a disk up or down, or send a custom notification. Write it like a small bash script: one command per line, or a single long one-liner — no shebang needed.')) . '</p>';
    echo '<p>' . ur_h(ur_t_text('The whole box runs as ONE shell session, top to bottom, in order: line 1 finishes before line 2 starts, and a variable or `cd` from an earlier line still applies later — just like running a saved .sh file. The numbers on the left mark each line so you can see exactly what runs and in what order.')) . '</p>';
    echo '<p>' . ur_h(ur_t_text('Available to both hooks as environment variables')) . ': <code>' . ur_h($hookEnvVars) . '</code>. '
        . ur_h(ur_t_text('UR_DRY_RUN is 0/1, UR_TRIGGER is manual/schedule; UR_JOB_STATUS and UR_EXIT_CODE hold the run outcome (post-run hook).')) . '</p>';
    echo '</details></div></dd>';

    $preExample  = ur_t_text("# Runs before the transfer. Example:\n# mount /mnt/remotes/nas-backup");
    $postExample = ur_t_text("# Runs after the transfer (always). Example:\n# [ \"\$UR_JOB_STATUS\" = SUCCESS ] && logger \"backup finished ok\"");
    $preLines    = PageHelpers::hookLineCount($preHook, $preExample);
    $postLines   = PageHelpers::hookLineCount($postHook, $postExample);
    echo '<dt class="ur-hook-dt"><label for="' . ur_h($idb . '_pre') . '">' . ur_h(ur_t_text('Pre-run hook')) . '</label>:</dt>';
    echo '<dd class="ur-hook-dd"><div class="ur-hook-editor">'
        . ur_hook_gutter_html($preLines)
        . '<textarea class="ur-hook-ta" id="' . ur_h($idb . '_pre') . '" name="' . ur_h($p . '[preHook]')
        . '" rows="' . ur_h((string) ($preLines + 1)) . '" spellcheck="false" autocapitalize="off" autocomplete="off" wrap="off" placeholder="' . ur_h($preExample) . '">' . ur_h($preHook) . '</textarea></div></dd>';
    echo '<dt class="ur-hook-dt"><label for="' . ur_h($idb . '_post') . '">' . ur_h(ur_t_text('Post-run hook')) . '</label>:</dt>';
    echo '<dd class="ur-hook-dd"><div class="ur-hook-editor">'
        . ur_hook_gutter_html($postLines)
        . '<textarea class="ur-hook-ta" id="' . ur_h($idb . '_post') . '" name="' . ur_h($p . '[postHook]')
        . '" rows="' . ur_h((string) ($postLines + 1)) . '" spellcheck="false" autocapitalize="off" autocomplete="off" wrap="off" placeholder="' . ur_h($postExample) . '">' . ur_h($postHook) . '</textarea></div></dd>';

    echo '</dl>';

    // rsync options block (whitelist), gated visually by the use-global toggle
    echo '<div class="ur-job-opts" id="' . ur_h($idb . '_opts') . '"' . ($useGlobal ? ' style="display:none"' : '') . '>';
    ur_render_rsync_options($opts, $p . '[rsyncOptions]', $idb . '_opts_fields', $transport);
    echo '</div>';

    echo '<div class="ur-job-card-actions">';
    echo '<button type="button" class="ur-job-del ur-btn-danger">' . ur_h(ur_t_text('Remove job')) . '</button>';
    echo '</div>';
    if (!$hasId) {
        echo '<blockquote class="inline_help"><p>' . ur_h(ur_t_text('Save the job before running it.')) . '</p></blockquote>';
    }

    echo '</div>'; // .ur-job-body
    echo '</div>'; // .ur-job-card
}

/**
 * Build the line-number gutter markup for a hook textarea: numbers 1..N.
 */
function ur_hook_gutter_html(int $lines): string
{
    $nums = implode("\n", range(1, $lines));

    return '<div class="ur-hook-gutter" aria-hidden="true">' . ur_h($nums) . '</div>';
}

/**
 * Render a single source->dest pair row. $k is an int row index or "__PIDX__"
 * for the JS template.
 *
 * @param int|string          $k
 * @param array<string,mixed> $pair
 */
function ur_render_pair_row(string $prefix, $k, array $pair, bool $snapOn, array $job = []): void
{
    $base = $prefix . '[pairs][' . $k . ']';
    $presentation = PageHelpers::pairPresentation($job);
    $hideLocal = $snapOn && ($job['transport'] ?? 'SSH') === 'SSH' && ($job['direction'] ?? 'PUSH') === 'PULL';
    $hideRemote = $snapOn && !$hideLocal;
    $subField = '<label class="ur-pair-path ur-snap-only"' . ur_snap_style($snapOn) . '><span>' . ur_h(PageHelpers::t('pairs.snapshotDest')) . '</span>'
        . '<input type="text" class="ur-snap-field ur-snap-only ur-pair-sub" name="' . ur_h($base . '[sub]') . '" value="' . ur_h((string) ($pair['sub'] ?? ''))
        . '" placeholder="' . ur_h(ur_t_text('sub-directory name, e.g. appdata')) . '" spellcheck="false"'
        . ($snapOn ? ' required' : ' disabled style="display:none"') . '></label>';
    echo '<div class="ur-pair-row">';
    echo '<label class="ur-pair-path ur-pair-local-wrap"' . ur_snap_style(!$hideLocal) . '><span class="ur-pair-local-label">' . ur_h(PageHelpers::t($presentation['local'])) . '</span>';
    echo '<input type="text" class="ur-pair-local" name="' . ur_h($base . '[local]') . '" value="' . ur_h((string) ($pair['local'] ?? '')) . '" placeholder="/mnt/user/share/sub/"' . ($hideLocal ? ' disabled' : ' required') . '></label>';
    echo ($hideLocal ? $subField : '') . '<span class="ur-pair-arrow" aria-hidden="true">' . $presentation['arrow'] . '</span>';
    echo '<label class="ur-pair-path ur-pair-remote-wrap"' . ur_snap_style(!$hideRemote) . '><span class="ur-pair-remote-label">' . ur_h(PageHelpers::t($presentation['remote'])) . '</span>';
    echo '<input type="text" class="ur-pair-remote" name="' . ur_h($base . '[remote]') . '" value="' . ur_h((string) ($pair['remote'] ?? ''))
        . '" placeholder="' . ur_h(PageHelpers::t(strtoupper((string) ($job['transport'] ?? 'SSH')) === 'DAEMON' ? 'pairs.modulePlaceholder' : 'pairs.pathPlaceholder')) . '"' . ($hideRemote ? ' disabled style="display:none"' : ' required') . '></label>';
    echo $hideLocal ? '' : $subField;
    echo '<label class="ur-snap-only"' . ur_snap_style($snapOn) . '> <input type="checkbox" class="ur-snap-field" name="' . ur_h($base . '[seed]') . '" value="1"'
        . (!empty($pair['seed']) ? ' checked' : '') . ur_snap_disabled($snapOn) . '> ' . ur_h(ur_t_text('seed')) . '</label>';
    echo ' <button type="button" class="ur-pair-del ur-btn ur-btn-plain" data-ur-edit aria-label="' . ur_h(ur_t_text('Remove pair')) . '" title="' . ur_h(ur_t_text('Remove pair')) . '">&minus;</button>';
    echo '</div>';
}

/** Inline style of a paragraph that only applies to transport $for. */
function ur_transport_style(string $transport, string $for): string
{
    return $transport === $for ? '' : ' style="display:none"';
}

/** Inline style of a snapshot-only element: hidden in mirror mode. */
function ur_snap_style(bool $snapOn): string
{
    return $snapOn ? '' : ' style="display:none"';
}

/** A snapshot-only control is disabled, so not posted, in mirror mode. */
function ur_snap_disabled(bool $snapOn): string
{
    return $snapOn ? '' : ' disabled';
}

?>

<style>
/* Clear Unraid's fixed bottom status bar (#footer, "Array Started", ~30-40px tall
   + z-index:10000) so the per-job Run / Dry-run / Abort / Remove-job row and the
   Apply button at the foot of the form are never hidden behind it. A bottom
   buffer on the page wrapper reserves space below the overlaid footer. */
.ur-jobs-page { padding-bottom: 90px; }
/* A little breathing room above each job card's action row + the form actions so
   the bottom buttons sit clear of the buffer's edge. */
.ur-job-card-actions { margin-top: 8px; display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
.ur-job-card-actions button { margin: 0; }
.ur-job-row { display: flex; align-items: center; gap: 8px; }
.ur-job-row .ur-job-head { flex: 1 1 auto; min-width: 0; flex-wrap: wrap; }
.ur-job-row-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
.ur-job-row-actions button { margin: 0; }
.ur-job-head .ur-last-run-cell, .ur-job-head .ur-next-run-cell { flex: 0 0 20em; font-size: 12px; color: var(--color-text-secondary, #666); }
.ur-job-head .ur-last-run-cell::before, .ur-job-head .ur-next-run-cell::before { content: attr(data-label) ": "; }
.ur-job-run-result:empty { display: none; }
@media (max-width: 700px) {
  .ur-job-row { flex-wrap: wrap; }
  .ur-job-head .ur-job-sub { margin-left: 0; flex-basis: 100%; white-space: normal; }
  .ur-job-head .ur-last-run-cell, .ur-job-head .ur-next-run-cell { flex-basis: 100%; }
}
.ur-global-preview { margin-top: 6px; font-size: .9em; }
.ur-global-preview code { white-space: pre-wrap; word-break: break-word; }


.ur-snap-status { font-size: 0.85em; color: var(--color-text-secondary, #666); }

.ur-schedule [hidden] { display: none !important; }
.ur-schedule-fields { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; }
.ur-schedule-fields span[data-show] { display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; }
.ur-schedule-fields select { width: auto; margin: 0; padding-right: 1.4em; font-variant-numeric: tabular-nums; }
.ur-schedule-fields .ur-cron-input { width: 16em; max-width: 100%; }
.ur-schedule-preview { margin-top: 4px; min-height: 1.4em; line-height: 1.4; font-size: .92em; opacity: .8; }
.ur-schedule .ur-short-month, .ur-schedule .ur-cron-legend { color: inherit; opacity: .8; }

/* Live cron reading + field-order legend under the schedule input. */
.ur-cron-human { margin-top: 4px; font-size: 0.9em; font-weight: bold; color: var(--blue-800, #1565c0); min-height: 1.1em; }
.ur-cron-legend { margin-top: 3px; font-size: 12px; color: var(--color-text-secondary, #666); }
.ur-cron-legend code { font-family: var(--font-mono, ui-monospace, SFMono-Regular, Menlo, monospace);
  background: rgba(127,127,127,0.15); border-radius: 3px; padding: 0 4px; }

/* The state-badge palette lives in ur_emit_badge_assets() (_options_form.php),
   shared with the Status / History / Overview tabs. */

.ur-log-modal {
  position: fixed; inset: 0; z-index: 1000;
  background: rgba(0,0,0,0.5);
  display: none;
}
.ur-log-modal.ur-open { display: block; }
.ur-log-modal-inner {
  position: absolute; top: 6%; left: 50%; transform: translateX(-50%);
  width: 80%; max-width: 1000px; max-height: 84%;
  background: var(--background-color, #1c1c1c);
  border: 1px solid var(--border-color, #444);
  border-radius: 6px;
  padding: 14px 18px;
  display: flex; flex-direction: column;
  box-shadow: 0 8px 30px rgba(0,0,0,0.4);
}
.ur-log-modal-head { display: flex; align-items: center; gap: 10px; margin-bottom: 8px; }
.ur-log-modal-head .ur-log-title { font-weight: bold; flex: 0 1 auto; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ur-log-modal-head select { flex: 1 1 auto; min-width: 0; }
/* Narrow: the title takes its own line rather than clipping the job name. */
@media (max-width: 700px) {
  .ur-log-modal-head { flex-wrap: wrap; }
  .ur-log-modal-head .ur-log-title { white-space: normal; flex: 1 1 100%; }
}
.ur-pair-row { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 6px; margin-bottom: 8px; }
.ur-pair-row .ur-pair-path { display: flex; flex: 1 1 240px; min-width: 0; flex-direction: column; gap: 4px; }
.ur-pair-path > span { font-size: 0.9em; }
.ur-pair-row .ur-pair-path input { width: 100%; min-width: 0; box-sizing: border-box; margin: 0; }
.ur-pair-arrow { padding-bottom: 5px; }
/* Unraid's global button rules (86px min-width, margins, orange border) would
   make the "−" an empty orange box: same out-ranking reset as History's buttons. */
.ur-pair-row button.ur-pair-del {
  display: inline-block; box-sizing: border-box; height: auto; min-width: 0; margin: 0; padding: 0 9px;
  font-size: 16px; font-weight: bold; line-height: 1.5; letter-spacing: normal; text-transform: none;
  border: 1px solid rgba(127,127,127,0.4); border-radius: 4px; background: rgba(127,127,127,0.15); color: inherit;
  vertical-align: middle; cursor: pointer;
}
.ur-pair-row button.ur-pair-del:hover { background: rgba(127,127,127,0.28); border-color: rgba(127,127,127,0.6); color: inherit; }
.ur-log-pre {
  flex: 1; overflow: auto; margin: 0;
  background: #000; color: #d0d0d0;
  padding: 10px; border-radius: 4px;
  font-family: monospace; font-size: 12px;
  white-space: pre-wrap; word-break: break-word;
  min-height: 240px; max-height: 60vh;
}
/* Confirm dialog (reuses the .ur-log-modal overlay) for destructive actions
   like Remove job. */
.ur-confirm-box {
  position: absolute; top: 28%; left: 50%; transform: translate(-50%, -28%);
  width: min(460px, 92vw);
  background: var(--background-color, #1c1c1c);
  border: 1px solid var(--border-color, #444); border-radius: 6px;
  padding: 18px 20px; box-shadow: 0 8px 30px rgba(0,0,0,0.4);
}
.ur-confirm-box p { margin: 10px 0 0; }
.ur-confirm-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px; }
.ur-confirm-danger { background: var(--red-800, #b71c1c); color: #fff; border: none; font-weight: bold; }

/* Inline spinner shown on a Run/Dry-run button the instant it is clicked. */
.ur-spin {
  display: inline-block; width: 12px; height: 12px;
  border: 2px solid currentColor; border-right-color: transparent;
  border-radius: 50%; vertical-align: middle; margin-right: 6px;
  animation: ur-rot 0.7s linear infinite;
}
@keyframes ur-rot { to { transform: rotate(360deg); } }
/* Transient toast confirming a Run/Dry-run/Abort was picked up. Sits above the
   overlaid Unraid footer (bottom:96px). */
.ur-toast {
  position: fixed; right: 16px; bottom: 96px; z-index: 11000;
  max-width: 360px; padding: 10px 14px; border-radius: 4px;
  color: #fff; background: #2e7d32; box-shadow: 0 2px 8px rgba(0,0,0,0.3);
  opacity: 0; transition: opacity 0.3s ease;
}
.ur-toast.ur-toast-err { background: #c62828; }
.ur-toast.ur-show { opacity: 1; }

/* Pre/post hook editors: users paste shell snippets here, so the textareas read
   as small code editors — monospace, spellcheck off, with a line-number gutter
   (.ur-hook-gutter) so a multi-line script and a single long one-liner are
   unambiguous at a glance ("iterating gray line numbers"). Height is FIXED at
   (line count + 1) rows - no drag-resize handle - and kept in sync with the
   content by JS (rows attribute, set server-side on render and client-side on
   every keystroke via syncHookGutter()); width is fixed too, and lines do NOT
   soft-wrap (white-space: pre) — a long one-liner stays on its own numbered
   row and scrolls HORIZONTALLY instead of folding across several visual rows,
   which would otherwise look like several separate lines (and would also
   throw off the fixed-height row count). .ur-hook-dt/.ur-hook-dd are PLAIN
   dt/dd - no grid-column span, no wrapper, nothing - same as every other
   field's, same as the plain intro dt/dd right above them (the "Pre / post-
   run hooks:" help row). That's deliberate, and the product of getting this
   wrong twice: webGui's dl here is CSS GRID (`grid-template-columns: <label
   track> <value track>`), and it was tempting to assume the value track
   must be narrow, forcing .ur-hook-dd to `grid-column: 1 / -1` to "escape"
   it - but that forces the dd onto a SEPARATE row (a dt sitting normally in
   column 1 collides with a dd spanning columns 1 through -1 on the same
   row, so grid auto-placement bumps the dd down), which is exactly the
   "label stacked above the field" bug this fought for six commits. Wrapping
   dt+dd in an extra flex div to get them back onto one row (tried once)
   traded that bug for a worse one: the wrapper has no idea what width the
   dl's real label column is, so the label renders flush against the page's
   left edge instead of aligned under every other field's label. The value
   track was never actually narrow - `git log` for this block turns up a
   commit that live-measured it directly against the real deployed page:
   ~933px, out of a ~1466px full row. The ONLY real narrowing culprit was
   .ur-hook-ta's own `max-width: none` need - webGui ships a generic
   `textarea { max-width: 400px }` (a sane default for ordinary text
   fields) that clamps the box to 400px regardless of how wide its flex
   container actually is, leaving the remaining width as dead space the
   user can't see or scroll into - and that fix stands on its own, doesn't
   need any dt/dd override to work. .ur-hook-editor keeps a max-width: 960px
   ceiling as a defensive cap for very wide screens; it doesn't bind at the
   ~933px natural track width. The accompanying .ur-hook-help is a VISIBLE
   callout (the stock blockquote.inline_help is hidden unless help mode is
   on).

   The palette is a FIXED dark code-editor look, deliberately NOT theme vars: the
   old `color: var(--font-color)` resolved to its #d0d0d0 fallback on Unraid's
   white theme (--font-color is undefined there) while `--background-color` flipped
   to #f2f2f2, leaving light-grey text on a light-grey box — the actual hook
   content was all but invisible. An explicit dark terminal palette reads clearly
   on BOTH the white and black webGui themes. */
.ur-hook-row {
  grid-column: 1 / -1 !important;
  float: none !important; width: auto !important; margin-left: 0 !important; clear: both;
  display: flex; align-items: flex-start; gap: 10px;
}
.ur-hook-dt {
  flex: 0 0 auto; white-space: nowrap;
  padding-top: 8px; /* lines the label up with the editor's first text row */
}
.ur-hook-dd {
  flex: 1 1 auto; min-width: 0; /* let the box shrink below its content's
    width so the textarea's own overflow-x:auto scroller kicks in instead
    of the row stretching the page wide */
  float: none !important; width: auto !important; margin-left: 0 !important;
  display: block;
}
.ur-hook-editor {
  display: flex; align-items: stretch; width: 100%; max-width: 960px; box-sizing: border-box;
  border: 1px solid var(--border-color, #555); border-radius: 4px; overflow: hidden;
  background: #1e1e1e;
}
.ur-hook-editor:focus-within { border-color: var(--blue-500, #2196f3); }
.ur-hook-gutter {
  flex: 0 0 auto; box-sizing: border-box !important; min-width: 2.5em; padding: 8px 8px 8px 0 !important;
  font-family: var(--font-mono, ui-monospace, SFMono-Regular, Menlo, Consolas, monospace);
  font-size: 12px !important; line-height: 1.5 !important; white-space: pre; overflow: hidden;
  text-align: right; -webkit-user-select: none; user-select: none;
  color: #6e6e6e !important; background: #242424 !important; border-right: 1px solid #3a3a3a;
}
.ur-hook-ta {
  flex: 1 1 auto; width: auto; min-width: 0; max-width: none !important;
  box-sizing: border-box !important; resize: none !important;
  font-family: var(--font-mono, ui-monospace, SFMono-Regular, Menlo, Consolas, monospace);
  /* font-size/line-height/padding are !important - the webGui theme ships a
     generic `textarea { ... }` rule (same one the focus-repaint comment below
     talks about) that otherwise wins on these too, inflating the box past
     what our JS height calc (which reads these back via getComputedStyle -
     see syncHookGutter()) assumes, so the box read as mostly-empty below the
     actual text. Forcing our own metrics keeps JS's measurement and the
     visible box in agreement. Extra right padding (vs left) gives scrolled-to
     the long one-liners breathing room before the border instead of the text
     butting right up against it. */
  font-size: 12px !important; line-height: 1.5 !important; tab-size: 2; -moz-tab-size: 2;
  white-space: pre; overflow-x: auto; overflow-y: hidden;
  /* !important so the dark palette survives FOCUS: the webGui theme ships a
     `textarea:focus` rule that repaints the background light (#e8e8e8) on focus,
     which against our light #e6e6e6 text left the focused box unreadable. An
     !important background/color defeats that non-important focus rule, keeping
     the editor dark and legible whether or not it has focus. */
  background: #1e1e1e !important; color: #e6e6e6 !important;
  border: 0; border-radius: 0; padding: 8px 22px 8px 10px !important;
}
.ur-hook-ta::placeholder { color: #7d7d7d !important; opacity: 1; }
.ur-hook-ta:focus { outline: none; background: #1e1e1e !important; color: #e6e6e6 !important; }
.ur-hook-help {
  margin: 4px 0 10px; padding: 10px 12px; border-radius: 4px;
  background: var(--blue-100, #d9edf7); border: 1px solid var(--blue-200, #bce8f1);
  color: var(--blockquote-text-color, #31708f); font-size: 0.9em;
}
.ur-hook-help p { margin: 0 0 6px; }
.ur-hook-help p:last-child { margin-bottom: 0; }
.ur-hook-help code {
  font-family: var(--font-mono, ui-monospace, SFMono-Regular, Menlo, monospace);
  background: rgba(127,127,127,0.18); border-radius: 3px; padding: 0 4px; word-break: break-word;
}
.ur-hook-warn { font-weight: bold; }
</style>
<?php /* (the markup below re-opens output) */ ?>
<?php
/* Emit the option help CSS/JS once, in LIVE page-body context, BEFORE any
 * <script type="text/html"> template renders below. On a fresh install (no
 * live job cards) the first ur_render_rsync_options() call would otherwise be
 * the one INSIDE the hidden #ur-job-template, trapping these assets as inert
 * text and leaving the "?" help dead page-wide. Emitting here makes the assets
 * deterministically active; the static guard inside the function then makes the
 * template's and Global Settings' later calls no-ops. */
ur_emit_option_help_assets();
/* The ONE state-badge palette + window.urBadge, shared with the Status /
 * History / Overview tabs. Must precede the badge markup and the script below. */
ur_emit_badge_assets();
/* Emit the shared robust-fetch helpers (window.urAjax) so the run/dry/abort and
 * save AJAX surface a non-JSON 403/500 WITH its HTTP status instead of failing
 * silently in r.json() (the same fix the Credentials page already carries). */
ur_emit_ajax_helpers();
/* Re-enable the plugin's own Apply button once the form is edited (Unraid's
 * framework disables it on load and won't re-enable our custom forms). */
ur_emit_form_enable_assets();
/* UR_TZ + window.urFmtLocal, so the JS-updated cells render in the SERVER's
 * timezone and agree with the PHP-rendered ones above them. */
ur_emit_time_helpers();
/* Shared CSS + window.urUtil, and the ONE getStatus poller (window.urStatus)
 * this tab subscribes to alongside Overview and Status. */
ur_emit_status_poller();
?>
<div class="ur-jobs-page">
<div class="title">
  <span class="left">
    <i class="fa fa-list title"></i>&nbsp;<?=_('Jobs')?>
  </span>
</div>

<?php if ($loadError !== ''): ?>
<div class="ur-result ur-err">
  <?=_('The saved configuration could not be read, so defaults are shown below. Saving is blocked until this is resolved')?>:
  <?=htmlspecialchars($loadError, ENT_QUOTES, 'UTF-8')?>
</div>
<?php endif; ?>

<p>
  <?=_('Define independent rsync backup jobs. Each job has its own schedule and runs one rsync per source → destination pair (no cartesian product)')?>.
  <?=_('Choose a schedule or select Manual only. Use Run or Dry-run to start a job on demand')?>.
  <?=_('The badge shows each job\'s live status (updated automatically while a job runs); click a job to edit it, and use the Logs button to view per-run output. Per-job notifications are sent through Unraid\'s notification system — pick when to notify with each job\'s Notify setting')?>. <?=ur_tz_note()?>
</p>

<!-- Per-job run log viewer (modal). A run selector (filled from listRuns) + a
     scrollable <pre> fed by getJobLog. The log text is ALREADY HTML-escaped by
     the handler; we inject it with textContent / as-escaped HTML and never build
     raw innerHTML from unescaped bytes. -->
<div id="ur-log-modal" class="ur-log-modal" aria-hidden="true">
  <div class="ur-log-modal-inner" role="dialog" aria-modal="true" aria-labelledby="ur-log-title">
    <div class="ur-log-modal-head">
      <span class="ur-log-title" id="ur-log-title" title="<?=ur_h(ur_t_text('Run log'))?>"><?=_('Run log')?></span>
      <label for="ur-log-run-select"><?=_('Run')?>:</label>
      <select id="ur-log-run-select"></select>
      <span id="ur-log-live" class="ur-badge ur-badge-running" style="display:none"><?=_('Live')?></span>
      <button type="button" id="ur-log-close"><?=_('Close')?></button>
    </div>
    <div id="ur-log-progress" class="ur-notice" hidden><?=_('Overall progress (--info=progress2) can read 0% for most of a run: rsync keeps growing the total while it scans, so only the final line is reliable')?>.</div>
    <pre id="ur-log-pre" class="ur-log-pre"></pre>
  </div>
</div>

<!-- Confirm dialog for Remove job -------------------------------------------->
<div id="ur-confirm-modal" class="ur-log-modal" aria-hidden="true">
  <div class="ur-confirm-box" role="dialog" aria-modal="true" aria-labelledby="ur-confirm-title">
    <strong id="ur-confirm-title"><?=_('Remove job?')?></strong>
    <p id="ur-confirm-msg"></p>
    <div class="ur-confirm-actions">
      <button type="button" id="ur-confirm-cancel"><?=_('Cancel')?></button>
      <button type="button" id="ur-confirm-ok" class="ur-confirm-danger"><?=_('Remove job')?></button>
    </div>
  </div>
</div>

<!-- CRUD form ---------------------------------------------------------------->
<form markdown="1" method="POST" action="<?=htmlspecialchars($handlerUrl, ENT_QUOTES, 'UTF-8')?>" id="ur-jobs-form" data-ur-action="saveConfig">
  <input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8')?>">
  <!-- Sentinel: marks this as a Jobs-tab submission so the handler rebuilds the
       jobs list even when the user has deleted every card (an intentional
       "clear all jobs"), instead of treating it as "Jobs not submitted". -->
  <input type="hidden" name="jobs_present" value="1">
  <input type="hidden" name="configRevision" value="<?=Config::revision($config)?>">

  <div id="ur-jobs-container">
    <div class="ur-empty-state ur-jobs-empty"<?=empty($jobs) ? '' : ' hidden'?>><?=_('No jobs configured yet')?>.</div>
    <?php foreach ($jobs as $i => $job) {
        ur_render_job_card($job, (int) $i);
    } ?>
  </div>

  <div class="ur-actions">
    <button type="button" id="ur-add-job" data-ur-edit><?=_('Add job')?></button>
    <input type="submit" value="<?=_('Apply')?>">
  </div>
</form>

<div id="ur-jobs-result" class="ur-result"></div>
</div><!-- .ur-jobs-page -->

<!-- Hidden templates for JS cloning. Index placeholders are rewritten on add.
     Rendered with htmlspecialchars too; only the literal placeholders are
     swapped client-side. The new-job template is seeded from the user's saved
     Global Settings (global.defaultRsyncOptions) so a new job starts from the
     configured defaults, not the built-in ones. -->
<script type="text/html" id="ur-job-template">
<?php
    $templateJob = Config::defaultJob();
    $templateJob['rsyncOptions'] = $globalOpts;      // seed from Global Settings
    $templateJob['useGlobalDefaults'] = true;        // new jobs default to "Use global config" ON
    ur_render_job_card($templateJob, '__IDX__');
?>
</script>
<script type="text/html" id="ur-pair-template">
<?php ur_render_pair_row('jobs[__IDX__]', '__PIDX__', [], false); ?>
</script>

<script type="text/javascript">
(function () {
  'use strict';

  /* Next free top-level job index: max existing index + 1, so newly-added
   * cards never collide with edited ones. */
  function nextJobIndex() {
    var cards = document.querySelectorAll('#ur-jobs-container .ur-job-card');
    var max = -1;
    cards.forEach(function (c) {
      var n = parseInt(c.getAttribute('data-index'), 10);
      if (!isNaN(n) && n > max) { max = n; }
    });
    return max + 1;
  }

  /* Next free pair index within a given pairs container: max existing index + 1.
   * Using the row COUNT would reuse an index after a middle row is deleted,
   * producing duplicate pairs[<k>] names that PHP would silently collapse. We
   * parse the [pairs][<k>] index out of each row's first input name instead. */
  function nextPairIndex(rowsEl) {
    var rows = rowsEl.querySelectorAll('.ur-pair-row');
    var max = -1;
    rows.forEach(function (row) {
      var input = row.querySelector('input[name]');
      if (!input) { return; }
      var m = input.name.match(/\[pairs\]\[(\d+)\]/);
      if (m) {
        var n = parseInt(m[1], 10);
        if (!isNaN(n) && n > max) { max = n; }
      }
    });
    return max + 1;
  }

  function syncEmptyState() {
    var container = document.getElementById('ur-jobs-container');
    var empty = container ? container.querySelector('.ur-jobs-empty') : null;
    if (empty) { empty.hidden = !!container.querySelector('.ur-job-card'); }
  }

  function addJob() {
    var tpl = document.getElementById('ur-job-template').innerHTML;
    var idx = nextJobIndex();
    /* Replace every "__IDX__" placeholder (in names, ids, data-index) with the
     * real index. Pair rows inside start at pair index 0. */
    var html = tpl.split('__IDX__').join(String(idx)).split('__PIDX__').join('0');
    var wrap = document.createElement('div');
    wrap.innerHTML = html.trim();
    var card = wrap.firstElementChild;
    document.getElementById('ur-jobs-container').appendChild(card);
    syncEmptyState();
    /* A cloned card defaults to SSH transport, so seed its Connection-required
     * state to match. */
    syncAllConnRequired();
    bindSchedule(card);
    syncAllHookGutters();
    syncSnapshot(card);
    /* Filter reorder arrows + the "implied by -a" group in the cloned card
     * (owned by the shared options partial; its listeners are delegated, only
     * this initial state needs a nudge). */
    if (window.urOptionsForm) { window.urOptionsForm.sync(); }
    /* A just-added card starts EXPANDED (the user wants to fill it in) and gets
     * focus on its name field. */
    setCardOpen(card, true);
    var nameInput = card.querySelector('input[name$="[name]"]');
    if (nameInput && nameInput.focus) { nameInput.focus(); }
  }

  function addPair(rowsEl) {
    var prefix = rowsEl.getAttribute('data-prefix'); // e.g. jobs[2][pairs]
    var tpl = document.getElementById('ur-pair-template').innerHTML;
    var pidx = nextPairIndex(rowsEl);
    /* The pair template uses jobs[__IDX__][pairs][__PIDX__]; rewrite both: the
     * job prefix comes from this container, the pair index is the next slot. */
    var html = tpl
      .split('jobs[__IDX__][pairs]').join(prefix)
      .split('__PIDX__').join(String(pidx));
    var wrap = document.createElement('div');
    wrap.innerHTML = html.trim();
    var row = wrap.firstElementChild;
    rowsEl.appendChild(row);
    /* The template row is a mirror row; match the card's mode. */
    syncSnapshot(rowsEl.closest('.ur-job-card'));
  }

  /* Filter rows (add / remove / reorder) are handled by the shared options
   * partial's delegated listeners, so there is no per-page row builder here. */

  var HANDLER_URL = <?=ur_js($handlerUrl)?>;
  var CSRF_TOKEN  = <?=ur_js($csrf)?>;

  /* Fire a run/dry-run/abort action for a job and show the result inline next
   * to its card. Fire-and-confirm: the response just acknowledges the launch.
   * Instead of a full page reload, we kick the shared status poll so badges and
   * the Run/Dry/Abort enable state update live. */
  /* Lightweight transient toast (no dependency). Auto-removes after ~3.5s. */
  function urToast(msg, ok) {
    var t = document.createElement('div');
    /* Default .ur-toast styling is the success (green) look; only the error
     * variant needs an extra class. */
    t.className = 'ur-toast' + (ok ? '' : ' ur-toast-err');
    t.setAttribute('role', 'status');
    t.textContent = msg;
    document.body.appendChild(t);
    /* next frame -> fade in */
    requestAnimationFrame(function () { t.classList.add('ur-show'); });
    setTimeout(function () {
      t.classList.remove('ur-show');
      setTimeout(function () { if (t.parentNode) { t.parentNode.removeChild(t); } }, 350);
    }, 3500);
  }

  /* Optimistically paint a job's badge RUNNING the instant a launch is accepted;
   * the shared status poll then confirms or corrects it. */
  function setBadgeRunning(jobId) {
    var badges = document.querySelectorAll('.ur-state-badge[data-jobid="' + window.urUtil.cssEsc(jobId) + '"]');
    badges.forEach(function (b) { window.urBadge.apply(b, 'RUNNING'); });
  }

  function postJobAction(action, jobId, btn) {
    if (!jobId) { return; }
    var isLaunch = (action === 'runJob' || action === 'dryRunJob');
    /* A launch posts only the saved id: never run the saved job while the
     * card on screen holds unsaved edits. */
    if (isLaunch && isDirty(jobId)) {
      syncRunButtons(jobId, jobRunning(jobId));
      urToast(urI18n('jobs.applyFirst', 'Apply changes first.'), false);
      return;
    }
    var card = btn && btn.closest ? btn.closest('.ur-job-card') : null;
    var result = card ? card.querySelector('.ur-job-run-result') : null;
    /* Immediate, obvious feedback that the click was picked up: spinner on the
     * clicked button (its label cached so we can restore it), button disabled.
     * Built as nodes - the label is never re-parsed as HTML. */
    var prevLabel = null;
    if (btn) {
      prevLabel = btn.textContent;
      btn.disabled = true;
      var spin = document.createElement('span');
      spin.className = 'ur-spin';
      spin.setAttribute('aria-hidden', 'true');
      btn.insertBefore(spin, btn.firstChild);
    }
    /* Uses the shared robust text->JSON parse (window.urAjax) so a non-JSON
     * 403/500 from the front controller surfaces WITH its HTTP status instead of
     * throwing inside r.json() and showing a generic "Network error". This never
     * rejects, so the result line is ALWAYS updated. */
    window.urAjax.postForm(HANDLER_URL, { action: action, id: jobId }, CSRF_TOKEN)
      .then(function (res) {
        var okLaunch = !!(res.ok && res.body && res.body.ok);
        if (result) {
          if (okLaunch) {
            result.className = 'ur-job-run-result ur-result ur-ok';
            result.textContent = res.body.message || urI18n('done', 'Done.');
          } else {
            result.className = 'ur-job-run-result ur-result ur-err';
            result.textContent = window.urAjax.errText(res, urI18n('jobs.actionFailed', 'Action failed.'));
          }
        }
        /* Restore the clicked button's label. After a failed launch the
         * shared sync decides (the card may have been edited meanwhile); on
         * success the status poll re-derives the enable state. */
        if (btn && prevLabel !== null) { btn.textContent = prevLabel; }
        if (!okLaunch) {
          if (isLaunch) { syncRunButtons(jobId, jobRunning(jobId)); } else if (btn) { btn.disabled = false; }
        }
        if (okLaunch) {
          if (isLaunch) {
            /* Optimistic RUNNING badge + a toast + jump straight to the live log
             * so the user sees it pick up without hunting for the Logs button. */
            setBadgeRunning(jobId);
            urToast(action === 'dryRunJob' ? urI18n('jobs.dryStarted', 'Dry-run started.') : urI18n('jobs.runStarted', 'Run started.'), true);
            var jobName = (btn && btn.getAttribute('data-jobname')) || jobId;
            openLogViewer(jobId, jobName);
          } else {
            urToast(res.body.message || urI18n('done', 'Done.'), true);
          }
        } else {
          urToast(window.urAjax.errText(res, urI18n('jobs.actionFailed', 'Action failed.')), false);
        }
        /* Poll now, and fast for a while, so the badge + buttons pick up the
         * new running state before the runner has even registered. */
        window.urStatus.refresh();
      });
  }

  /* The card accordion is shared with the Connections tab (window.urUtil). */
  var setCardOpen = window.urUtil.setCardOpen;

  /* ---- Remove-job confirmation modal ----
   * Removing a card drops the job (it is deleted from config on the next Apply),
   * so it must be confirmed explicitly rather than on a single stray click. */
  var confirmModal = document.getElementById('ur-confirm-modal');
  var confirmMsg   = document.getElementById('ur-confirm-msg');
  var pendingDelCard = null;

  function askRemoveJob(card) {
    pendingDelCard = card;
    var nameInput = card.querySelector('input[name$="[name]"]');
    var name = (nameInput && nameInput.value.trim()) || '';
    confirmMsg.textContent = name
      ? urI18n('jobs.removeNamed', 'Remove the job "%s"? It is deleted permanently when you click Apply.', name)
      : urI18n('jobs.removeUnnamed', 'Remove this job? It is deleted permanently when you click Apply.');
    confirmModal.classList.add('ur-open');
    confirmModal.setAttribute('aria-hidden', 'false');
    var ok = document.getElementById('ur-confirm-ok');
    if (ok && ok.focus) { ok.focus(); }
  }
  function closeConfirm() {
    confirmModal.classList.remove('ur-open');
    confirmModal.setAttribute('aria-hidden', 'true');
    pendingDelCard = null;
  }
  if (confirmModal) {
    document.getElementById('ur-confirm-cancel').addEventListener('click', closeConfirm);
    document.getElementById('ur-confirm-ok').addEventListener('click', function () {
      if (pendingDelCard && pendingDelCard.parentNode) {
        pendingDelCard.parentNode.removeChild(pendingDelCard);
        syncEmptyState();
        var apply = form ? form.querySelector('input[type=submit]') : null;
        if (apply) { apply.disabled = false; }
      }
      closeConfirm();
    });
    /* Backdrop click closes (only when the press STARTED on the backdrop). */
    var cDown = false;
    confirmModal.addEventListener('mousedown', function (ev) { cDown = (ev.target === confirmModal); });
    confirmModal.addEventListener('click', function (ev) {
      if (ev.target === confirmModal && cDown) { closeConfirm(); }
      cDown = false;
    });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && confirmModal.classList.contains('ur-open')) { closeConfirm(); }
    });
  }

  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!t || !t.classList) { return; }

    if (t.id === 'ur-add-job') {
      addJob();
    } else if (t.classList.contains('ur-pair-add')) {
      var pr = document.getElementById(t.getAttribute('data-rows'));
      if (pr) { addPair(pr); }
    } else if (t.classList.contains('ur-pair-del')) {
      var prow = t.closest ? t.closest('.ur-pair-row') : null;
      if (prow && prow.parentNode) { prow.parentNode.removeChild(prow); }
    } else if (t.classList.contains('ur-job-run')) {
      postJobAction('runJob', t.getAttribute('data-jobid'), t);
    } else if (t.classList.contains('ur-job-dry')) {
      postJobAction('dryRunJob', t.getAttribute('data-jobid'), t);
    } else if (t.classList.contains('ur-job-abort')) {
      postJobAction('abortJob', t.getAttribute('data-jobid'), t);
    } else if (t.classList.contains('ur-job-viewlog')) {
      openLogViewer(t.getAttribute('data-jobid'), t.getAttribute('data-jobname') || t.getAttribute('data-jobid'));
    } else if (t.id === 'ur-log-close') {
      closeLogViewer();
    } else if (t.classList.contains('ur-job-del')) {
      var card = t.closest ? t.closest('.ur-job-card') : null;
      if (card) { askRemoveJob(card); }
    }
    /* ur-row-add / -del / -up / -down (the filter rules) are handled by the
     * shared options partial, which owns that markup. */
  });

  /* Toggle the Connection select's `required` attribute + its visual marker to
   * match the chosen transport: SSH and rsync-daemon jobs need a connection,
   * LOCAL does not. Expressed as "not LOCAL" (rather than a list of the remote
   * transports) so this stays in lockstep with the server rule in Job::validate
   * and with $connRequired above - a LOCAL job is never blocked and a remote job
   * without a connection is caught client-side too. Driven off the transport
   * select (which carries data-conn). */
  function syncConnRequired(transportSel) {
    if (!transportSel) { return; }
    var conn = document.getElementById(transportSel.getAttribute('data-conn'));
    if (!conn) { return; }
    var needsConn = (transportSel.value !== 'LOCAL');
    conn.required = needsConn;
    /* The marker lives in the same card; find it relative to the connection. */
    var card = conn.closest ? conn.closest('.ur-job-card') : null;
    var mark = card ? card.querySelector('.ur-conn-required') : null;
    if (mark) { mark.style.display = needsConn ? '' : 'none'; }
  }

  /* Toggle a job's options block when "use global defaults" changes, and keep
   * the Connection-required state in sync when the transport changes. */
  document.addEventListener('change', function (ev) {
    var t = ev.target;
    if (!t || !t.classList) { return; }
    if (t.classList.contains('ur-use-global')) {
      var target = document.getElementById(t.getAttribute('data-target'));
      if (target) { target.style.display = t.checked ? 'none' : ''; }
      var gp = document.getElementById(t.getAttribute('data-global-preview'));
      if (gp) { gp.hidden = !t.checked; }
    } else if (t.classList.contains('ur-transport-select')) {
      syncConnRequired(t);
      syncTransport(t);
    } else if (t.classList.contains('ur-direction-select')) {
      syncSnapshot(t.closest('.ur-job-card'));
    } else if (t.classList.contains('ur-snap-toggle')) {
      syncSnapshot(t.closest('.ur-job-card'));
    }
  });

  /* PageHelpers::connectionOptions, client side: hide the other transport's
   * connections (never remove them), mark a selected mismatch, filter nothing
   * for a Local job. Also shows the matching "How pairs work" paragraph and the
   * global-options line computed for this transport. */
  function syncTransport(sel) {
    var card = sel.closest ? sel.closest('.ur-job-card') : null;
    if (!card) { return; }
    var tr = sel.value;
    syncSnapshot(card);
    var conn = document.getElementById(sel.getAttribute('data-conn'));
    if (conn) {
      Array.prototype.forEach.call(conn.options, function (o) {
        var ot = o.getAttribute('data-transport');
        if (!ot) { return; }
        var other = tr !== 'LOCAL' && ot !== tr;
        o.hidden = other && !o.selected;
        o.textContent = o.getAttribute('data-label') + ((other && o.selected) ? ' ' + urI18n('jobs.otherTransport', '(other transport)') : '');
      });
    }
    Array.prototype.forEach.call(card.querySelectorAll('.ur-for-transport'), function (el) {
      el.style.display = el.getAttribute('data-transport') === tr ? '' : 'none';
    });
    var gl = card.querySelector('.ur-global-line');
    var line = gl ? gl.getAttribute('data-line-' + tr.toLowerCase()) : null;
    if (line !== null && gl) { gl.textContent = line; }
  }

  /* Run posts only the saved job id, so once a card is edited a Run would run
   * the SAVED job, not what is on screen: block it until Apply reloads the page. */
  function isDirty(jobId) {
    var card = document.getElementById('ur-jobcard-' + jobId);
    return !!(card && card.classList.contains('ur-dirty'));
  }
  function jobRunning(jobId) {
    var last = window.urStatus.last();
    var s = last && last.jobs ? last.jobs[jobId] : null;
    return !!(s && s.running);
  }
  /* The ONE place Run/Dry-run get enabled: markDirty, the status poll and a
   * launch response all go through it, so nothing re-enables a dirty card. */
  function syncRunButtons(jobId, running) {
    var sel = '[data-jobid="' + window.urUtil.cssEsc(jobId) + '"]';
    var dirty = isDirty(jobId);
    document.querySelectorAll('.ur-job-run' + sel + ', .ur-job-dry' + sel).forEach(function (b) { b.disabled = running || dirty; });
    document.querySelectorAll('.ur-dirty-note' + sel).forEach(function (n) { n.hidden = !dirty; });
  }
  function markDirty(card) {
    var jobId = card ? card.getAttribute('data-jobid') : '';
    if (!jobId) { return; }
    card.classList.add('ur-dirty');
    syncRunButtons(jobId, jobRunning(jobId));
  }
  ['input', 'change'].forEach(function (evt) {
    document.addEventListener(evt, function (ev) {
      var t = ev.target;
      if (t && t.name && t.closest) { markDirty(t.closest('.ur-job-card')); }
    }, true);
  });
  document.addEventListener('click', function (ev) {
    var b = ev.target && ev.target.closest ? ev.target.closest('button[data-ur-edit]') : null;
    if (b) { markDirty(b.closest('.ur-job-card')); }
  }, true);

  /* Presentation only: local/remote input names, values and positions never change. */
  function syncPairPresentation(card) {
    if (!card) { return; }
    var tr = card.querySelector('.ur-transport-select').value;
    var pull = (tr === 'SSH' || tr === 'DAEMON') && card.querySelector('.ur-direction-select').value === 'PULL';
    var left = pull ? urI18n('pairs.localDest', 'Destination (this Unraid server)') : urI18n('pairs.localSource', 'Source (this Unraid server)');
    var right = tr === 'LOCAL' ? urI18n('pairs.localSecond', 'Destination (this Unraid server)')
      : tr === 'DAEMON' ? (pull ? urI18n('pairs.moduleSource', 'Source (remote module)') : urI18n('pairs.moduleDest', 'Destination (remote module)'))
      : (pull ? urI18n('pairs.remoteSource', 'Source (remote host)') : urI18n('pairs.remoteDest', 'Destination (remote host)'));
    card.querySelectorAll('.ur-pair-local-label').forEach(function (el) { el.textContent = left; });
    card.querySelectorAll('.ur-pair-remote-label').forEach(function (el) { el.textContent = right; });
    var hint = tr === 'DAEMON' ? urI18n('pairs.modulePlaceholder', 'module/folder/') : urI18n('pairs.pathPlaceholder', '/mnt/disk/backup/ or /remote/path/on/host/');
    card.querySelectorAll('.ur-pair-remote').forEach(function (el) { el.placeholder = hint; });
    card.querySelectorAll('.ur-pair-arrow').forEach(function (el) { el.textContent = pull ? '←' : '→'; });
  }

  function syncSnapshot(card) {
    if (!card) { return; }
    syncPairPresentation(card);
    var toggle = card.querySelector('.ur-snap-toggle');
    var on = !!(toggle && toggle.checked);
    var pull = card.querySelector('.ur-transport-select').value === 'SSH' && card.querySelector('.ur-direction-select').value === 'PULL';
    card.querySelectorAll('.ur-snap-only').forEach(function (el) { el.style.display = on ? '' : 'none'; });
    card.querySelectorAll('.ur-snap-field').forEach(function (el) { el.disabled = !on; });
    card.querySelectorAll('.ur-snap-pull').forEach(function (el) { el.style.display = pull ? '' : 'none'; });
    card.querySelectorAll('.ur-snap-push').forEach(function (el) { el.style.display = pull ? 'none' : ''; });
    card.querySelectorAll('.ur-pair-row').forEach(function (row) {
      var sub = row.querySelector('.ur-pair-sub');
      sub.required = on;
      var arrow = row.querySelector('.ur-pair-arrow');
      if (on && pull) { arrow.before(sub.parentElement); }
      else { row.querySelector('.ur-pair-remote-wrap').after(sub.parentElement); }
      ['local', 'remote'].forEach(function (side) {
        var input = row.querySelector('.ur-pair-' + side);
        var hidden = on && side === (pull ? 'local' : 'remote');
        input.parentElement.style.display = input.style.display = hidden ? 'none' : '';
        input.disabled = hidden;
        input.required = !hidden;
      });
    });
  }
  function syncAllSnapshot() {
    Array.prototype.forEach.call(document.querySelectorAll('#ur-jobs-container .ur-job-card'), syncSnapshot);
  }

  function schedulePreview(epoch) {
    if (!epoch) { return urI18n('cron.noRun', 'No matching run found for this schedule.'); }
    return window.urFmtLocal(epoch, false, function (date, zone) {
      var lang = document.documentElement.lang || 'en-GB';
      var day = date.toLocaleDateString(/^en\b/i.test(lang) ? 'en-GB' : lang, {
        timeZone: zone, weekday: 'short', day: 'numeric', month: 'short', year: 'numeric'
      });
      var time = date.toLocaleTimeString('en-GB', { timeZone: zone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
      return urI18n('cron.preview', 'Next run · %s at %s (%s)', day, time, zone);
    });
  }

  function bindSchedule(card) {
    var box = card.querySelector('.ur-schedule');
    var frequency = box.querySelector('.ur-frequency');
    var manual = box.querySelector('.ur-manual-only');
    var cron = box.querySelector('.ur-cron-input');
    var minute = box.querySelector('.ur-minute');
    var hour = box.querySelector('.ur-hour');
    var weekday = box.querySelector('.ur-weekday');
    var day = box.querySelector('.ur-month-day');
    var human = box.querySelector('.ur-cron-human');
    var enabled = card.querySelector('.ur-job-enabled');
    var preview = box.querySelector('.ur-schedule-preview');
    var custom = box.dataset.preset === 'custom' ? cron.value : null;
    var timer, revision = 0;

    function previewSchedule() {
      var edit = ++revision;
      clearTimeout(timer);
      preview.dataset.edited = '1';
      preview.textContent = '';
      preview.hidden = frequency.value === 'manual' || !enabled.checked;
      if (preview.hidden || box.querySelector(':invalid')) { return; }
      timer = setTimeout(function () {
        window.urAjax.postForm(HANDLER_URL, { action: 'previewSchedule', schedule: cron.value }, CSRF_TOKEN, { timeoutMs: 10000 })
          .then(function (res) {
            if (edit !== revision || !card.isConnected) { return; }
            if (!res.ok || !res.body || !res.body.ok) {
              preview.textContent = urI18n('preview.failed', 'Preview failed');
            } else if (!res.body.valid) {
              human.textContent = '';
              preview.textContent = urI18n('cron.invalid', 'Enter a valid five-field cron expression.');
            } else {
              if (res.body.nextRun === null) { human.textContent = ''; }
              preview.textContent = schedulePreview(res.body.nextRun);
            }
          });
      }, 300);
    }

    function editSchedule(ev) {
      var mode = frequency.value;
      markDirty(card);
      if (ev.target === frequency) {
        manual.value = mode === 'manual' ? '1' : '0';
        box.querySelectorAll('[data-show]').forEach(function (group) {
          group.hidden = group.dataset.show.split(' ').indexOf(mode) === -1;
        });
        box.querySelectorAll('[data-show] select').forEach(function (field) {
          field.disabled = !!field.closest('[data-show][hidden]');
        });
        cron.required = mode === 'custom';
        if (mode === 'custom' && custom !== null) { cron.value = custom; }
      }
      if (ev.target === cron) { custom = cron.value; }
      if (mode !== 'manual' && mode !== 'custom' && !box.querySelector(':invalid')) {
        var expression = [minute.value, mode === 'hourly' ? '*' : hour.value,
          mode === 'monthly' ? day.value : '*', '*', mode === 'weekly' ? weekday.value : '*'];
        var generated = expression.join(' ');
        var original = cron.defaultValue.replace(/\b0+(?=\d)/g, '');
        cron.value = generated === original ? cron.defaultValue : generated;
      }
      box.querySelector('.ur-short-month').hidden = mode !== 'monthly' || +day.value <= 28;
      human.textContent = mode === 'custom' ? describeCron(cron.value) : '';
      previewSchedule();
    }

    box.addEventListener('input', editSchedule);
    box.addEventListener('change', editSchedule);
    enabled.addEventListener('change', previewSchedule);
    if (frequency.value === 'custom') { human.textContent = describeCron(cron.value); }
    if (!card.hasAttribute('data-jobid')) { previewSchedule(); }
  }

  /* Line-number gutter + auto-height for the pre/post hook editors
   * (.ur-hook-ta). The gutter is the textarea's immediate previous sibling
   * inside .ur-hook-editor (see ur_hook_gutter_html() in jobs.php); no
   * id-matching needed. Line count comes from the LIVE value once the user
   * has typed anything; while the field is still empty, it falls back to the
   * placeholder text so an untouched field still shows a sensible gutter
   * (matching the server-rendered initial paint). The textarea has no
   * drag-resize handle (CSS `resize: none`) - height is FIXED at
   * (line count + 1) rows and only ever changes here, as content is typed or
   * deleted, so it always exactly fits what's actually in the box.
   *
   * Height is set as an explicit inline pixel height, NOT left to the native
   * `rows` attribute alone: the `rows`-based intrinsic size is computed by
   * the browser from the textarea's OWN metrics, so if anything upstream
   * (webGui's own textarea CSS, a browser quirk) ever wins over one of our
   * font-size/line-height/padding rules despite the !important guards, `rows`
   * silently produces a box taller than the real text - inline height, read
   * back from the SAME getComputedStyle() the browser itself would use, self-
   * corrects instead of drifting out of sync. */
  function urHookGutterFor(ta) {
    var prev = ta.previousElementSibling;
    return (prev && prev.classList.contains('ur-hook-gutter')) ? prev : null;
  }
  function syncHookGutter(ta) {
    var gutter = urHookGutterFor(ta);
    var basis = ta.value !== '' ? ta.value : (ta.getAttribute('placeholder') || '');
    /* Trim trailing blank lines before counting - see PageHelpers::hookLineCount()
     * for why: the +1 buffer row below already covers that space, so
     * counting a saved trailing "\n" too would double up on blank rows. */
    var trimmed = basis.replace(/\n+$/, '');
    var n = trimmed === '' ? 1 : trimmed.split('\n').length;
    if (gutter) {
      var nums = [];
      for (var i = 1; i <= n; i++) { nums.push(i); }
      gutter.textContent = nums.join('\n');
      gutter.scrollTop = ta.scrollTop;
    }
    var rows = n + 1;
    ta.rows = rows;
    var cs = window.getComputedStyle(ta);
    var lineHeight = parseFloat(cs.lineHeight);
    if (isNaN(lineHeight)) { lineHeight = parseFloat(cs.fontSize) * 1.2; }
    var boxExtra = parseFloat(cs.paddingTop) + parseFloat(cs.paddingBottom)
      + parseFloat(cs.borderTopWidth) + parseFloat(cs.borderBottomWidth);
    ta.style.height = Math.ceil(rows * lineHeight + boxExtra) + 'px';
  }
  function syncAllHookGutters() {
    var tas = document.querySelectorAll('.ur-hook-ta');
    Array.prototype.forEach.call(tas, syncHookGutter);
  }
  /* 'scroll' does not bubble, so this listener must run in the CAPTURE phase
   * to catch it from any .ur-hook-ta via delegation (including cloned cards
   * added after load). */
  document.addEventListener('scroll', function (ev) {
    var t = ev.target;
    if (t && t.classList && t.classList.contains('ur-hook-ta')) {
      var gutter = urHookGutterFor(t);
      if (gutter) { gutter.scrollTop = t.scrollTop; }
    }
  }, true);

  document.addEventListener('input', function (ev) {
    var t = ev.target;
    if (t && t.classList && t.classList.contains('ur-hook-ta')) { syncHookGutter(t); }
  });

  /* Translate a 5-field cron expression into a short plain-English phrase. Covers
   * the common shapes (numbers, asterisk, step values, ranges, lists) and falls
   * back to a field-by-field reading. A reading only, never a verdict: whether
   * the expression is valid is Cron::parseExpression's call on save. */
  function describeCron(expr) {
    expr = (expr || '').trim().replace(/\s+/g, ' ');
    var f = expr.split(' ');
    if (expr === '' || f.length !== 5) { return ''; }
    var DOW = [urI18n('dow.0', 'Sun'), urI18n('dow.1', 'Mon'), urI18n('dow.2', 'Tue'), urI18n('dow.3', 'Wed'),
      urI18n('dow.4', 'Thu'), urI18n('dow.5', 'Fri'), urI18n('dow.6', 'Sat')];
    var MON = ['', urI18n('mon.1', 'Jan'), urI18n('mon.2', 'Feb'), urI18n('mon.3', 'Mar'), urI18n('mon.4', 'Apr'),
      urI18n('mon.5', 'May'), urI18n('mon.6', 'Jun'), urI18n('mon.7', 'Jul'), urI18n('mon.8', 'Aug'),
      urI18n('mon.9', 'Sep'), urI18n('mon.10', 'Oct'), urI18n('mon.11', 'Nov'), urI18n('mon.12', 'Dec')];
    var min = f[0], hour = f[1], dom = f[2], mon = f[3], dow = f[4];
    var isNum = function (x) { return /^\d+$/.test(x); };
    var pad = function (n) { n = parseInt(n, 10); return (n < 10 ? '0' : '') + n; };

    /* every: an "every …" reading already says it repeats daily. */
    var timeStr, every = false;
    if (isNum(min) && isNum(hour)) { timeStr = urI18n('cron.at', 'at %s', pad(hour) + ':' + pad(min)); }
    else if (min === '*' && hour === '*') { timeStr = urI18n('cron.everyMinute', 'every minute'); every = true; }
    else if (/^\*\/\d+$/.test(min) && hour === '*') { timeStr = urI18n('cron.everyMinutes', 'every %s minutes', min.split('/')[1]); every = true; }
    else if (isNum(min) && hour === '*') { timeStr = urI18n('cron.minuteOfHour', 'at minute %s of every hour', +min); }
    else if ((min === '0') && /^\*\/\d+$/.test(hour)) { timeStr = urI18n('cron.everyHours', 'every %s hours', hour.split('/')[1]); every = true; }
    else { timeStr = urI18n('cron.minuteHour', 'minute %s, hour %s', min, hour); }

    function names(field, arr) {
      return field.split(',').map(function (part) {
        var m;
        if ((m = part.match(/^(\d+)-(\d+)$/))) { return (arr[+m[1]] || m[1]) + '–' + (arr[+m[2]] || m[2]); }
        if (isNum(part)) { return arr[+part] || part; }
        return part;
      }).join(', ');
    }

    var parts = [];
    if (dow !== '*') {
      var dn = dow.replace(/7/g, '0');
      parts.push(/^\d+([,-]\d+)*$/.test(dn) ? urI18n('cron.onDays', 'on %s', names(dn, DOW)) : urI18n('cron.onWeekday', 'on weekday %s', dow));
    }
    if (dom !== '*') { parts.push(isNum(dom) ? urI18n('cron.onDay', 'on day %s', +dom) : urI18n('cron.onDayOfMonth', 'on day-of-month %s', dom)); }
    if (mon !== '*') { parts.push(/^\d+([,-]\d+)*$/.test(mon) ? urI18n('cron.inMonths', 'in %s', names(mon, MON)) : urI18n('cron.inMonth', 'in month %s', mon)); }

    var everyDay = (dom === '*' && dow === '*');
    var text;
    if (every && everyDay) { text = timeStr; }
    else if (everyDay) { text = urI18n('cron.everyDay', '%s every day', timeStr); }
    else { text = timeStr + ' ' + parts.join(' '); }
    return text.charAt(0).toUpperCase() + text.slice(1) + '.';
  }

  /* Seed the Connection-required state on load for every existing card (the
   * server already set it for the initial transport, but a JS-cloned new card
   * starts as SSH and must reflect that). Re-run after a card is added. */
  function syncAllConnRequired() {
    var sels = document.querySelectorAll('.ur-transport-select');
    Array.prototype.forEach.call(sels, syncConnRequired);
  }

  /* Submit via fetch; show validation errors/warnings inline. Uses the shared
   * robust text->JSON parse (window.urAjax) so a non-JSON 403/500 from the front
   * controller becomes a VISIBLE error WITH its HTTP status instead of a silent
   * failure inside r.json(). */
  var form = document.getElementById('ur-jobs-form');
  if (form) {
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var result = document.getElementById('ur-jobs-result');
      window.urAjax.show(result, true, urI18n('saving', 'Saving…'));
      window.urAjax.postFormElement(form).then(function (res) {
        if (res.ok && res.body && res.body.ok) {
          var msg = res.body.message || urI18n('saved', 'Saved.');
          if (res.body.warnings && res.body.warnings.length) {
            msg += ' (' + window.urAjax.joinMessages(res.body.warnings) + ')';
          }
          window.urAjax.show(result, true, msg);
          /* Reload so the status rows reflect the saved state; suppressing it
           * on a warning would leave them stale on every save of a job whose
           * remote path legitimately warns (/data, /backup, ...). */
          window.urUtil.reloadSoon(!!(res.body.warnings && res.body.warnings.length));
        } else {
          window.urAjax.show(result, false, window.urAjax.errText(res, urI18n('saveFailed', 'Save failed.')));
        }
      });
    });
  }

  /* ===================================================================
   * Live status polling + per-run log viewer.
   * =================================================================== */

  var U = window.urUtil;

  /* The Last-run / Next-run cells of one job's status row, from a getStatus
   * entry. Scoped to this tab: Overview's rows carry the same data-jobid. */
  function renderTimes(jobId, s, now) {
    var card = document.querySelector('#ur-jobs-container .ur-job-card[data-jobid="' + U.cssEsc(jobId) + '"]');
    if (!card) { return; }
    var cell = card.querySelector('.ur-last-run-cell');
    if (cell) {
      /* The badge's run: a dry run is the neutral second line. */
      cell.textContent = U.lastRunLabel(s.lastReal, now);
      if (s.lastDryRun) {
        var dryLine = document.createElement('div');
        dryLine.className = 'ur-dry-run';
        dryLine.textContent = U.dryRunLine(s.lastDryRun, now);
        cell.appendChild(dryLine);
      }
      /* Snapshot jobs only: the label is built server-side in the system
       * timezone, with the UTC stamp on hover. */
      if (s.snapshot) {
        var snapLine = document.createElement('div');
        snapLine.className = 'ur-snap-status';
        snapLine.title = s.snapshot.stamp;
        snapLine.textContent = s.snapshot.label;
        cell.appendChild(snapLine);
      }
    }
    var nextCell = card.querySelector('.ur-next-run-cell');
    if (nextCell) { nextCell.textContent = U.nextRunLabel(s, now); }
  }

  function renderAllTimes(payload, now) {
    if (!payload || !payload.jobs) { return; }
    Object.keys(payload.jobs).forEach(function (jobId) {
      if (payload.jobs[jobId]) { renderTimes(jobId, payload.jobs[jobId], now); }
    });
  }

  /* Apply a getStatus payload: badge, time cells and the Run/Dry/Abort enable
   * state on each job's card. */
  function applyStatus(payload) {
    var now = window.urStatus.now();
    Object.keys(payload.jobs).forEach(function (jobId) {
      var s = payload.jobs[jobId];
      if (!s) { return; }
      var sel = '[data-jobid="' + U.cssEsc(jobId) + '"]';
      document.querySelectorAll('.ur-state-badge' + sel).forEach(function (b) { window.urBadge.apply(b, s.state); });
      var preview = document.querySelector('#ur-jobs-container .ur-job-card' + sel + ' .ur-schedule-preview:not([data-edited])');
      if (preview) {
        preview.hidden = !s.enabled || s.manualOnly;
        var label = preview.hidden ? '' : schedulePreview(s.nextRun);
        if (preview.textContent !== label) { preview.textContent = label; }
      }
      renderTimes(jobId, s, now);
      syncRunButtons(jobId, !!s.running);
      document.querySelectorAll('.ur-job-abort' + sel).forEach(function (b) { b.disabled = !s.running; });
    });
  }

  window.urStatus.subscribe(applyStatus);
  /* Relative times move every second from the last payload, without a request. */
  setInterval(function () {
    if (!document.hidden) { renderAllTimes(window.urStatus.last(), window.urStatus.now()); }
  }, 1000);

  /* ---- per-run log viewer ---- */
  var viewer = {
    jobId: '', run: '', running: false, timer: null, listedFor: ''
  };
  var modal      = document.getElementById('ur-log-modal');
  var modalTitle = document.getElementById('ur-log-title');
  var modalPre   = document.getElementById('ur-log-pre');
  var modalSel   = document.getElementById('ur-log-run-select');
  var modalLive  = document.getElementById('ur-log-live');
  var modalClose = document.getElementById('ur-log-close');
  var modalProg  = document.getElementById('ur-log-progress');
  /* Element focused before the dialog opened, so focus can be restored on close
   * (basic focus management for the role="dialog" log viewer). */
  var modalReturnFocus = null;

  function openLogViewer(jobId, jobName) {
    if (!jobId || !modal) { return; }
    viewer.jobId = jobId;
    viewer.run = '';
    viewer.listedFor = '';
    if (modalTitle) { modalTitle.textContent = modalTitle.title = urI18n('jobs.logTitle', 'Run log — %s', jobName); }
    if (modalPre) { modalPre.textContent = urI18n('loading', 'Loading…'); }
    if (modalProg) { modalProg.hidden = true; }
    /* Remember what to restore focus to, then move focus into the dialog (the
     * Close button) so keyboard users land inside it. */
    modalReturnFocus = (document.activeElement && document.activeElement.focus)
      ? document.activeElement : null;
    modal.classList.add('ur-open');
    modal.setAttribute('aria-hidden', 'false');
    if (modalClose && modalClose.focus) { modalClose.focus(); }
    refreshRunList(function () {
      fetchJobLog();        // load the latest/selected run
      startLogTail();
    });
  }
  function closeLogViewer() {
    if (modal) {
      modal.classList.remove('ur-open');
      modal.setAttribute('aria-hidden', 'true');
    }
    stopLogTail();
    viewer.jobId = '';
    if (modalProg) { modalProg.hidden = true; }
    /* Restore focus to the control that opened the dialog. */
    if (modalReturnFocus && modalReturnFocus.focus) { modalReturnFocus.focus(); }
    modalReturnFocus = null;
  }

  function refreshRunList(cb) {
    fetch(HANDLER_URL + '?action=listRuns&id=' + encodeURIComponent(viewer.jobId) + '&limit=10',
      { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (body) {
        if (!modalSel) { if (cb) { cb(); } return; }
        var prev = viewer.run;
        modalSel.innerHTML = '';
        var runs = (body && body.runs) ? body.runs : [];
        runs.forEach(function (run, idx) {
          var opt = document.createElement('option');
          opt.value = run.id;            // run-<stamp>.log (server-whitelisted)
          /* Label from run.ts (a UTC epoch listRuns() already returns) rendered
           * in the server timezone. The run.id stamp is UTC by design, so
           * showing it raw put a third timezone in front of the user. */
          var lbl = run.ts ? window.urFmtLocal(run.ts)
                           : run.id.replace(/^run-/, '').replace(/\.log$/, '');
          if (run.ts && run.finishedTs) {
            var fin = window.urFmtLocal(run.finishedTs);
            lbl += ' \u2192 ' + (fin.slice(0, 10) === lbl.slice(0, 10) ? fin.slice(11) : fin);
          }
          if (run.state) { lbl += '  ' + window.urBadge.labelFor(run.state); }
          if (run.dryRun) { lbl += ' ' + urI18n('jobs.dryRunTag', '(dry run)'); }
          if (idx === 0) { lbl += '  ' + urI18n('jobs.latestTag', '(latest)'); }
          opt.textContent = lbl;          // textContent: never raw innerHTML
          opt.title = run.id;             // raw id still reachable for support
          modalSel.appendChild(opt);
        });
        /* Default to the latest run unless the user had picked one still listed. */
        if (prev && Array.prototype.some.call(modalSel.options, function (o) { return o.value === prev; })) {
          modalSel.value = prev;
        } else if (modalSel.options.length) {
          modalSel.selectedIndex = 0;
          viewer.run = '';              // '' => server serves latest
        }
        if (cb) { cb(); }
      })
      .catch(function () { if (cb) { cb(); } });
  }

  function fetchJobLog() {
    if (!viewer.jobId) { return Promise.resolve(); }
    var sel = (modalSel && modalSel.options.length && modalSel.selectedIndex > 0)
      ? modalSel.value : '';
    var url = HANDLER_URL + '?action=getJobLog&id=' + encodeURIComponent(viewer.jobId);
    if (sel) { url += '&run=' + encodeURIComponent(sel); }
    return fetch(url, { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (body) {
        if (!body || !body.ok) { if (modalProg) { modalProg.hidden = true; } return; }
        /* Run opened the viewer before its log existed, so the picker still
         * names the previous run "(latest)": relist once per served run. */
        if (!viewer.run && body.run && modalSel && viewer.listedFor !== body.run
            && (!modalSel.options.length || modalSel.options[0].value !== body.run)) {
          viewer.listedFor = body.run;
          refreshRunList();
        }
        viewer.running = !!body.running;
        if (modalLive) { modalLive.style.display = body.running ? '' : 'none'; }
        if (modalPre) {
          /* body.log is ALREADY HTML-escaped server-side (Logger::tail). Inject
           * it as escaped HTML so a <pre> renders it verbatim; we DO NOT build
           * innerHTML from unescaped bytes. */
          var atBottom = (modalPre.scrollTop + modalPre.clientHeight) >= (modalPre.scrollHeight - 20);
          modalPre.innerHTML = body.log || '';
          if (atBottom) { modalPre.scrollTop = modalPre.scrollHeight; }
        }
        /* Only a whole progress2 tail "(xfr#N, to-chk=N/M)" counts, never a
         * file name that happens to contain to-chk=. */
        if (modalProg) { modalProg.hidden = !/\(xfr#\d+, (?:to|ir)-chk=\d+\/\d+\)/.test(body.log || ''); }
      })
      .catch(function () { if (modalProg) { modalProg.hidden = true; } });
  }

  function startLogTail() {
    stopLogTail();
    /* Auto-tail every 1s while THIS run is running. We always fetch once
     * (already done by openLogViewer) then poll; the poll stops itself when the
     * run is no longer running. */
    viewer.timer = setInterval(function () {
      if (!viewer.jobId) { stopLogTail(); return; }
      fetchJobLog().then(function () {
        if (!viewer.running) {
          /* The run finished: do one final refresh of the run list (state may
           * have landed) and stop tailing. */
          refreshRunList();
          stopLogTail();
        }
      });
    }, 1000);
  }
  function stopLogTail() {
    if (viewer.timer !== null) { clearInterval(viewer.timer); viewer.timer = null; }
  }

  if (modalSel) {
    modalSel.addEventListener('change', function () {
      viewer.run = (modalSel.selectedIndex > 0) ? modalSel.value : '';
      if (modalPre) { modalPre.textContent = urI18n('loading', 'Loading…'); }
      if (modalProg) { modalProg.hidden = true; }
      fetchJobLog().then(function () {
        /* Re-arm tailing only when viewing a running run (the latest). */
        if (viewer.running) { startLogTail(); } else { stopLogTail(); }
      });
    });
  }
  /* Close the modal on backdrop click (but not when clicking inside it). */
  if (modal) {
    modal.addEventListener('click', function (ev) {
      if (ev.target === modal) { closeLogViewer(); }
    });
  }
  /* Esc-to-close the dialog while it is open (basic dialog keyboard semantics). */
  document.addEventListener('keydown', function (ev) {
    if ((ev.key === 'Escape' || ev.key === 'Esc')
        && modal && modal.classList.contains('ur-open')) {
      ev.preventDefault();
      closeLogViewer();
    }
  });

  /* Seed the Connection-required + manual-only + cron-reading + hook-gutter
   * state for all rendered cards. (The hook gutter is already correct from
   * the server-side render; this just keeps JS and markup in lockstep.) */
  syncAllConnRequired();
  document.querySelectorAll('#ur-jobs-container .ur-job-card').forEach(bindSchedule);
  syncAllHookGutters();
  syncAllSnapshot();
})();
</script>
