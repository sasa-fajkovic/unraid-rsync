<?php
/**
 * connections.php - the Connections tab body.
 *
 * The reusable connection list + add/edit/delete cards. Each card has a
 * TRANSPORT select (SSH -> rsync over an ssh command line; DAEMON -> the rsyncd
 * wire protocol straight to a TCP port), host/port/user, an auth-method select
 * (KEYFILE -> existing on-system key file; KEY -> a managed key from the
 * Credentials tab; PASSWORD -> a write-only password field with a clear
 * recoverable-secret warning), a strict-host-key select, a "Discover host key"
 * button (ssh-keyscan), a connect timeout, and a "Test connection" button. A
 * stored password is shown only as "set / not set"; the field is write-only.
 *
 * Everything that only makes sense over SSH (auth method, key file, managed key,
 * strict host key, pinned host key) carries the class ur-ssh-only and is hidden
 * on a daemon card by syncConnTransport(); the daemon-specific help carries
 * ur-daemon-only. There is exactly ONE password input per card - the same one,
 * relabelled "Module secret" for a daemon - because a second input with the same
 * name would also be submitted (display:none does not suppress submission), PHP
 * would keep the last one, and the blank-preserves-the-stored-value rule would
 * then make an SSH password unchangeable.
 *
 * The managed-key keychain (generate/import SSH keys) lives on the SEPARATE
 * Credentials tab (pages/credentials.php); a connection references one of those
 * keys by id via the KEY auth method.
 *
 * Native webGui styling: dl/dt/dd forms, switchbutton-friendly checkboxes,
 * orange buttons, csrf_token on every POST, _(...) for strings, htmlspecialchars
 * on every rendered value. AJAX via fetch to the plugin handler.
 *
 * SECURITY (documented for the user, enforced server-side):
 *   - credentials.json lives on /boot (FAT32, world-readable). Passwords are
 *     OBFUSCATION-ONLY (reversible) - anyone with flash access can recover them.
 *     A dedicated low-privilege remote account is recommended. Key auth is the
 *     primary, tested path.
 *   - Private keys are materialised to tmpfs at mode 600 only at run time; they
 *     are never sent to the browser.
 */

require_once '/usr/local/emhttp/plugins/unraid.rsync/include/Config.php';
require_once '/usr/local/emhttp/plugins/unraid.rsync/include/Credentials.php';
require_once '/usr/local/emhttp/plugins/unraid.rsync/include/KeyTools.php';
require_once '/usr/local/emhttp/plugins/unraid.rsync/pages/_options_form.php'; // ur_h / ur_t

$csrf = ur_render_csrf_token();

// Point Credentials at the configured secrets dir (if any) BEFORE loading, so
// a custom global.secretsDir resolves credentials.json from the same place
// the handler writes it - see ur_push_secrets_dir_override().
ur_push_secrets_dir_override();

// Load credentials for DISPLAY only; on a read error show defaults + a warning
// (the handler will refuse to save, 409, until it's resolved). Never persist
// on load.
$loadError = '';
try {
    $creds = Credentials::load();
} catch (Throwable $e) {
    $creds = Credentials::defaults();
    $loadError = $e->getMessage();
}
$keys        = (isset($creds['keys']) && is_array($creds['keys'])) ? $creds['keys'] : [];
$connections = (isset($creds['connections']) && is_array($creds['connections'])) ? $creds['connections'] : [];
$handlerUrl  = PageHelpers::HANDLER_URL;


/**
 * Render one connection card. $index is an int row index or "__CIDX__" for the
 * JS template. A blank password field never reveals the stored secret; the
 * "password is set" hint is rendered from server state only.
 *
 * @param array<string,mixed> $conn
 * @param int|string          $index
 * @param array<int,array<string,mixed>> $keys
 */
function ur_render_connection_card($conn, $index, array $keys): void
{
    $conn = is_array($conn) ? Credentials::mergeConnection($conn) : Credentials::defaultConnection();
    $p    = 'connections[' . $index . ']';
    $idb  = 'ur_conn_' . $index;

    $id          = (string) $conn['id'];
    $name        = (string) $conn['name'];
    $host        = (string) $conn['host'];
    $port        = (string) $conn['port'];
    $username    = (string) $conn['username'];
    $auth        = (string) $conn['authMethod'];
    $keyId       = (string) $conn['keyId'];
    $keyFilePath = (string) $conn['keyFilePath'];
    $strict      = (string) $conn['strictHostKey'];
    $timeout     = (string) $conn['connectTimeout'];
    $hostKey     = (string) $conn['remoteHostKey'];
    $hasPass     = ((string) $conn['password']) !== '';
    $transport   = (string) $conn['transport'];
    $isDaemon    = ($transport === 'DAEMON');
    // Inline display styles, seeded server-side so the card is already correct
    // before any JS runs; syncConnTransport() keeps them in step afterwards.
    // An EMPTY string (no style attribute) is deliberate for the shown case: it
    // leaves a blockquote.inline_help behind the page's own Help toggle, exactly
    // as every other help box on this page is.
    $sshOnlyStyle    = $isDaemon ? ' style="display:none"' : '';
    $daemonOnlyStyle = $isDaemon ? '' : ' style="display:none"';
    // A KEYFILE connection always has SOME keyFilePath after merge; offer the
    // conventional default when it's somehow empty so the field is never blank.
    if ($keyFilePath === '') {
        $keyFilePath = Credentials::DEFAULT_KEY_FILE_PATH;
    }

    $untitled = ur_t_text('(unnamed connection)');
    echo '<div class="ur-conn-card ur-job-card" data-index="' . ur_h($index) . '" data-conn-id="' . ur_h($id) . '">';
    echo '<div class="ur-job-head" role="button" tabindex="0" aria-expanded="false" aria-controls="' . ur_h($idb . '_body') . '">';
    echo '<span class="ur-job-caret" aria-hidden="true">&#9654;</span>';
    echo '<span class="ur-job-title" data-untitled="' . ur_h($untitled) . '">' . ur_h($name !== '' ? $name : $untitled) . '</span>';
    echo '<span class="ur-job-sub">' . ur_h(implode(' · ', array_filter([
        ur_t_text(PageHelpers::TRANSPORT_LABELS[$transport] ?? $transport),
        $host !== '' ? $host . ':' . $port : '',
    ]))) . '</span>';
    echo '</div>';
    echo '<div class="ur-job-body" id="' . ur_h($idb . '_body') . '" hidden>';
    echo '<input type="hidden" name="' . ur_h($p . '[id]') . '" value="' . ur_h($id) . '">';
    echo '<dl>';

    // name (required)
    echo '<dt><label for="' . ur_h($idb . '_name') . '">' . ur_h(ur_t_text('Name')) . '</label>' . ur_required_mark() . ':</dt>';
    echo '<dd><input type="text" id="' . ur_h($idb . '_name') . '" name="' . ur_h($p . '[name]') . '" value="' . ur_h($name) . '" required></dd>';

    // transport decides which of the fields below apply: DAEMON speaks the
    // rsyncd protocol on a TCP port, so auth, keys and host-key pinning do not.
    // The handler clears the stale keyId / keyFilePath / remoteHostKey on DAEMON.
    echo '<dt><label for="' . ur_h($idb . '_transport') . '">' . ur_h(ur_t_text('Transport')) . '</label>:</dt>';
    echo '<dd><select id="' . ur_h($idb . '_transport') . '" class="ur-conn-transport" name="' . ur_h($p . '[transport]') . '" data-idb="' . ur_h($idb) . '">';
    foreach (['SSH', 'DAEMON'] as $val) {
        $sel = ($transport === $val) ? ' selected' : '';
        echo '<option value="' . ur_h($val) . '"' . $sel . '>' . ur_h(ur_t_text(PageHelpers::TRANSPORT_LABELS[$val])) . '</option>';
    }
    echo '</select>';
    // display:block, NOT the usual empty style: the base stylesheet ships
    // `.inline_help {display:none}` until the page Help toggle is on, and "this
    // protocol is not encrypted" must never be behind that toggle.
    echo '<blockquote class="inline_help ur-daemon-warn" style="display:' . ($isDaemon ? 'block' : 'none') . '"><p><strong>' . ur_h(ur_t_text('Warning:')) . '</strong> '
        . ur_h(ur_t_text('the rsync daemon protocol is NOT encrypted. Only a challenge/response (MD4 with old peers) protects the module secret, '
            . 'and file names and file contents travel in clear over the network. Use SSH transport on any untrusted network.'))
        . '</p></blockquote>';
    echo '</dd>';

    // host (required)
    echo '<dt><label for="' . ur_h($idb . '_host') . '">' . ur_h(ur_t_text('Host')) . '</label>' . ur_required_mark() . ':</dt>';
    echo '<dd><input type="text" id="' . ur_h($idb . '_host') . '" name="' . ur_h($p . '[host]') . '" value="' . ur_h($host) . '" placeholder="host.example or 10.0.0.5" required></dd>';

    // port (required - defaults to 22 for SSH and 873 for a daemon, but must
    // not be blank; the JS rewrites the value on a transport switch only while
    // it still holds the OTHER transport's default)
    echo '<dt><label for="' . ur_h($idb . '_port') . '">' . ur_h(ur_t_text('Port')) . '</label>' . ur_required_mark() . ':</dt>';
    echo '<dd><input type="number" min="1" max="65535" id="' . ur_h($idb . '_port') . '" name="' . ur_h($p . '[port]') . '" value="' . ur_h($port) . '" placeholder="' . ($isDaemon ? '873' : '22') . '" required>';
    echo '<blockquote class="inline_help ur-ssh-only"' . $sshOnlyStyle . '><p>' . ur_h(ur_t_text('The remote host\'s SSH port (usually 22). This is NOT the "Rsync Server" / rsyncd port 873 that NAS appliances expose - to talk to that, set Transport to "rsync daemon (rsyncd)" instead.')) . '</p></blockquote>';
    echo '<blockquote class="inline_help ur-daemon-only"' . $daemonOnlyStyle . '><p>' . ur_h(ur_t_text('The rsync daemon (rsyncd) port - 873 unless the NAS was configured otherwise. This is NOT an SSH port.')) . '</p></blockquote>';
    echo '</dd>';

    // username (required)
    echo '<dt><label for="' . ur_h($idb . '_user') . '">' . ur_h(ur_t_text('Username')) . '</label>' . ur_required_mark() . ':</dt>';
    echo '<dd><input type="text" id="' . ur_h($idb . '_user') . '" name="' . ur_h($p . '[username]') . '" value="' . ur_h($username) . '" required>';
    echo '<blockquote class="inline_help ur-daemon-only"' . $daemonOnlyStyle . '><p>' . ur_h(ur_t_text('The rsyncd module user, from the daemon\'s "auth users" setting or the NAS "Rsync Server" page - not an SSH account. If the module has no auth users, any value works and no secret is needed.')) . '</p></blockquote>';
    echo '</dd>';

    // auth method. KEYFILE is FIRST (the default + common Unraid case): point at
    // an existing key file already on this server. KEY = a managed keychain key
    // created/imported on the Credentials tab. PASSWORD = obfuscated stored
    // password.
    echo '<dt class="ur-ssh-only"' . $sshOnlyStyle . '><label for="' . ur_h($idb . '_auth') . '">' . ur_h(ur_t_text('Auth method')) . '</label>:</dt>';
    echo '<dd class="ur-ssh-only"' . $sshOnlyStyle . '><select id="' . ur_h($idb . '_auth') . '" class="ur-conn-auth" name="' . ur_h($p . '[authMethod]') . '" data-idb="' . ur_h($idb) . '">';
    foreach (PageHelpers::AUTH_LABELS as $val => $lbl) {
        $sel = ($auth === $val) ? ' selected' : '';
        echo '<option value="' . ur_h($val) . '"' . $sel . '>' . ur_h(ur_t_text($lbl)) . '</option>';
    }
    echo '</select></dd>';

    // KEYFILE: path to an existing private key file on this server (shown +
    // required only when auth=KEYFILE). Nothing is uploaded/read/stored by the
    // plugin - OpenSSH reads the file in place via `ssh -i`.
    // A hidden field must never be `required` - the browser refuses to submit
    // "an invalid form control that is not focusable" - so the daemon case drops
    // it here as well as hiding the row.
    $isKeyFile        = ($auth === 'KEYFILE') && !$isDaemon;
    $keyFileRowStyle  = $isKeyFile ? '' : ' style="display:none"';
    echo '<dt class="ur-auth-keyfile ur-ssh-only" id="' . ur_h($idb . '_keyfilerow_dt') . '"' . $keyFileRowStyle . '><label for="' . ur_h($idb . '_keyfile') . '">' . ur_h(ur_t_text('Key file path')) . '</label>' . ur_required_mark() . ':</dt>';
    echo '<dd class="ur-auth-keyfile ur-ssh-only" id="' . ur_h($idb . '_keyfilerow_dd') . '"' . $keyFileRowStyle . '>';
    echo '<input type="text" id="' . ur_h($idb . '_keyfile') . '" name="' . ur_h($p . '[keyFilePath]') . '" value="' . ur_h($keyFilePath) . '"' . ($isKeyFile ? ' required' : '') . ' placeholder="' . ur_h(Credentials::DEFAULT_KEY_FILE_PATH) . '">';
    echo '<blockquote class="inline_help"><p>'
        . ur_h(ur_t_text('Recommended if you already have an SSH key on this server. Your private key stays in ~/.ssh — '
            . 'nothing is uploaded or stored by the plugin. Make sure the remote already has the matching public key '
            . 'in its authorized_keys. The path must be absolute (e.g. /root/.ssh/id_ed25519); it is checked at run time, '
            . 'so the key only needs to exist when a job runs.'))
        . '</p></blockquote>';
    echo '</dd>';

    // KEY: managed-key picker (shown + required only when auth=KEY)
    $isKey       = ($auth === 'KEY') && !$isDaemon;
    $keyRowStyle = $isKey ? '' : ' style="display:none"';
    echo '<dt class="ur-auth-key ur-ssh-only" id="' . ur_h($idb . '_keyrow_dt') . '"' . $keyRowStyle . '><label for="' . ur_h($idb . '_key') . '">' . ur_h(ur_t_text('SSH key')) . '</label>' . ur_required_mark() . ':</dt>';
    echo '<dd class="ur-auth-key ur-ssh-only" id="' . ur_h($idb . '_keyrow_dd') . '"' . $keyRowStyle . '>';
    echo '<select id="' . ur_h($idb . '_key') . '" name="' . ur_h($p . '[keyId]') . '"' . ($isKey ? ' required' : '') . '>';
    echo '<option value="">' . ur_h(ur_t_text('(select a key)')) . '</option>';
    $found = false;
    foreach ($keys as $k) {
        $kid = (string) ($k['id'] ?? '');
        $kn  = (string) ($k['name'] ?? $kid);
        $sel = ($kid === $keyId) ? ' selected' : '';
        if ($kid === $keyId) {
            $found = true;
        }
        echo '<option value="' . ur_h($kid) . '"' . $sel . '>' . ur_h($kn) . '</option>';
    }
    // Preserve an unknown existing keyId as an option so editing doesn't drop it.
    if ($keyId !== '' && !$found) {
        echo '<option value="' . ur_h($keyId) . '" selected>' . ur_h($keyId) . ' ' . ur_h(ur_t_text('(missing)')) . '</option>';
    }
    echo '</select>';
    echo '<blockquote class="inline_help"><p>' . ur_h(ur_t_text('Uses a key the plugin manages (generated or imported on the Credentials tab). '
        . 'If you already have a key on this server, prefer the "Key file on disk" option instead.')) . '</p></blockquote>';
    echo '</dd>';

    // PASSWORD: write-only field + recoverable-secret warning (shown when
    // auth=PASSWORD). REQUIRED only when PASSWORD auth AND no password is stored
    // yet: on an edit where a password already exists, leaving the field blank
    // KEEPS the stored one, so we must NOT force a value there (it would block a
    // legitimate "edit other fields, keep password" save). The JS toggle mirrors
    // this exact rule, and the server (Credentials::validateConnection) is the
    // source of truth: a PASSWORD connection with no password is rejected.
    // A daemon card always shows this row (its authMethod is irrelevant) and
    // never requires it: an rsyncd module with no `auth users` needs no secret at
    // all, so forcing one would make an anonymous module impossible to save.
    $isPass        = ($auth === 'PASSWORD');
    $passRequired  = $isPass && !$hasPass && !$isDaemon;
    $passRowStyle  = ($isPass || $isDaemon) ? '' : ' style="display:none"';
    echo '<dt class="ur-auth-pass" id="' . ur_h($idb . '_passrow_dt') . '"' . $passRowStyle . '><label for="' . ur_h($idb . '_pass') . '">'
        . '<span class="ur-pass-label-ssh ur-ssh-only"' . $sshOnlyStyle . '>' . ur_h(ur_t_text('Password')) . '</span>'
        . '<span class="ur-pass-label-daemon ur-daemon-only"' . $daemonOnlyStyle . '>' . ur_h(ur_t_text('Module secret')) . '</span>'
        . '</label>'
        . '<abbr class="ur-required ur-pass-required" title="' . ur_h(ur_t_text('Required')) . '"' . ($passRequired ? '' : ' style="display:none"') . '>*</abbr>:</dt>';
    echo '<dd class="ur-auth-pass" id="' . ur_h($idb . '_passrow_dd') . '"' . $passRowStyle . '>';
    echo '<input type="password" id="' . ur_h($idb . '_pass') . '" data-haspass="' . ($hasPass ? '1' : '0') . '" name="' . ur_h($p . '[password]') . '" value="" autocomplete="new-password"' . ($passRequired ? ' required' : '') . ' placeholder="' . ur_h($hasPass ? ur_t_text('(unchanged - leave blank to keep)') : ur_t_text('(not set)')) . '">';
    echo ' <span class="ur-pass-state">' . ur_h($hasPass ? ur_t_text('Password is set') : ur_t_text('No password set')) . '</span>';
    // Same at-rest fact either way; only the ADVICE differs, because rsyncd has
    // no key auth to prefer - telling a daemon user to use one is unactionable.
    echo '<blockquote class="inline_help ur-ssh-only"' . $sshOnlyStyle . '><p><strong>' . ur_h(ur_t_text('Warning:')) . '</strong> '
        . ur_h(ur_t_text('Passwords are stored OBFUSCATED (reversible), not encrypted, on the world-readable USB flash. '
            . 'Anyone with flash access can recover them. Prefer key auth, and use a dedicated low-privilege remote account.'))
        . '</p></blockquote>';
    echo '<blockquote class="inline_help ur-daemon-only"' . $daemonOnlyStyle . '><p><strong>' . ur_h(ur_t_text('Warning:')) . '</strong> '
        . ur_h(ur_t_text('Module secrets are stored OBFUSCATED (reversible), not encrypted, on the world-readable USB flash. '
            . 'Anyone with flash access can recover them. rsyncd has no key auth, so use a secret unique to this module '
            . 'and give the module itself the narrowest export path and the lowest privileges it can do the job with.'))
        . '</p></blockquote>';
    echo '</dd>';

    // strict host key
    echo '<dt class="ur-ssh-only"' . $sshOnlyStyle . '><label for="' . ur_h($idb . '_strict') . '">' . ur_h(ur_t_text('Strict host key checking')) . '</label>:</dt>';
    echo '<dd class="ur-ssh-only"' . $sshOnlyStyle . '><select id="' . ur_h($idb . '_strict') . '" name="' . ur_h($p . '[strictHostKey]') . '">';
    foreach (['accept-new' => 'accept-new (pin on first connect)', 'yes' => 'yes (pinned key required)', 'no' => 'no (insecure)'] as $val => $lbl) {
        $sel = ($strict === $val) ? ' selected' : '';
        echo '<option value="' . ur_h($val) . '"' . $sel . '>' . ur_h(ur_t_text($lbl)) . '</option>';
    }
    echo '</select>';
    echo '<blockquote class="inline_help"><p>' . ur_h(ur_t_text('accept-new pins the host key on the first connection and then refuses a changed key. yes connects only to a host whose key is already pinned below. no never verifies the host - anyone on the network path can impersonate it.')) . '</p></blockquote>';
    echo '</dd>';

    // connect timeout. SSH-ONLY: connectTimeout is read at exactly one site,
    // Ssh::buildSshArgv's `-o ConnectTimeout=N`, so on a daemon card it
    // configures nothing and showing it promises a bound that does not exist.
    // The daemon equivalent is the --contimeout rsync option, whose own help
    // already says it applies to daemon transport only.
    echo '<dt class="ur-ssh-only"' . $sshOnlyStyle . '><label for="' . ur_h($idb . '_timeout') . '">' . ur_h(ur_t_text('Connect timeout (s)')) . '</label>:</dt>';
    echo '<dd class="ur-ssh-only"' . $sshOnlyStyle . '><input type="text" id="' . ur_h($idb . '_timeout') . '" name="' . ur_h($p . '[connectTimeout]') . '" value="' . ur_h($timeout) . '" placeholder="10"></dd>';

    // sudo for the snapshot helper. SSH-only: Credentials forces it off on a
    // daemon connection, so the hidden 0 a daemon card still posts is harmless.
    echo '<dt class="ur-ssh-only"' . $sshOnlyStyle . '><label for="' . ur_h($idb . '_sudo') . '">' . ur_h(ur_t_text('Use sudo on the receiver')) . '</label>:</dt>';
    echo '<dd class="ur-ssh-only"' . $sshOnlyStyle . '>';
    echo '<input type="hidden" name="' . ur_h($p . '[useSudo]') . '" value="0">';
    echo '<input type="checkbox" class="ur-switch" id="' . ur_h($idb . '_sudo') . '" name="' . ur_h($p . '[useSudo]') . '" value="1"' . (($conn['useSudo'] ?? false) === true ? ' checked' : '') . '>';
    echo '<blockquote class="inline_help"><p>' . ur_h(ur_t_text('For Push snapshots with a non-root SSH login only. Pull ignores this setting. When enabled, the snapshot helper runs through sudo -n sh, so that user needs passwordless sudo for sh on the receiver. Only the snapshot helper uses it; transfers and mirror jobs are unaffected. Leave OFF when the login is root.')) . '</p></blockquote>';
    echo '</dd>';

    // Pinned host key: shown as type + fingerprint. The textarea still posts the
    // pin unchanged (blank keeps it, handler side); "Replace…" reveals it.
    $fps = PageHelpers::hostKeyFingerprints($hostKey);
    echo '<dt class="ur-ssh-only"' . $sshOnlyStyle . '><label for="' . ur_h($idb . '_hostkey') . '">' . ur_h(ur_t_text('Pinned host key')) . '</label>:</dt>';
    echo '<dd class="ur-ssh-only"' . $sshOnlyStyle . '>';
    if ($fps !== []) {
        echo '<ul class="ur-hostkey-fps">';
        foreach ($fps as $fp) {
            echo '<li><code>' . ur_h($fp['type']) . '</code> <code>' . ur_h($fp['fingerprint']) . '</code></li>';
        }
        echo '</ul>';
        echo '<div class="ur-hostkey-actions">';
        echo '<label><input type="checkbox" class="ur-hostkey-clear" name="' . ur_h($p . '[clearHostKey]') . '" value="1"> ' . ur_h(ur_t_text('Clear pin on Apply')) . '</label>';
        echo '<button type="button" class="ur-hostkey-replace" data-idb="' . ur_h($idb) . '">' . ur_h(ur_t_text('Replace…')) . '</button>';
        echo '</div>';
    } elseif (trim($hostKey) === '') {
        echo '<div class="ur-hint">' . ur_h(ur_t_text('Not pinned yet. With accept-new, the first run or Test connection pins it.')) . '</div>';
    }
    echo '<textarea id="' . ur_h($idb . '_hostkey') . '" class="ur-hostkey-ta" name="' . ur_h($p . '[remoteHostKey]') . '" rows="2" spellcheck="false"'
        . ' placeholder="' . ur_h(ur_t_text('Paste a known_hosts line, or use "Discover host key"')) . '"' . ($fps !== [] ? ' hidden' : '') . '>' . ur_h($hostKey) . '</textarea>';
    echo '<div><button type="button" class="ur-discover-hostkey" data-ur-edit data-idb="' . ur_h($idb) . '">' . ur_h(ur_t_text('Discover host key')) . '</button></div>';
    echo '</dd>';

    // Actions sit in the value column, aligned with the fields above.
    echo '<dt>&nbsp;</dt><dd>';
    echo '<div class="ur-conn-card-actions">';
    if ($id !== '') {
        echo '<button type="button" class="ur-test-conn" data-conn-id="' . ur_h($id) . '">' . ur_h(ur_t_text('Test connection')) . '</button>';
        echo '<span class="ur-test-result" id="' . ur_h($idb . '_test') . '"></span>';
    }
    echo '<button type="button" class="ur-conn-del ur-btn-danger">' . ur_h(ur_t_text('Remove connection')) . '</button>';
    echo '</div>';
    if ($id !== '') {
        echo '<div class="ur-hint">' . ur_h(ur_t_text('Test uses the last SAVED settings - apply your changes first.')) . '</div>';
    }
    echo '</dd>';
    echo '</dl>';

    echo '</div>'; // .ur-job-body
    echo '</div>'; // .ur-conn-card
}
?>
<style>
/* "Discover host key" progress: a thin determinate bar that fills toward the
   30s server cap plus a live countdown label, so the user sees it working and
   how long it can take. Hidden until a discovery is in flight (set inline by JS).
   Colours fall back to sane defaults when the webGui theme vars are absent. */
.ur-discover-progress { display: none; align-items: center; gap: 8px; margin-top: 6px; font-size: 0.85em; }
.ur-discover-bar { flex: 0 0 160px; height: 8px; border-radius: 4px; overflow: hidden;
  background: var(--color-tablebody, #e0e0e0); }
.ur-discover-bar-fill { width: 0%; height: 100%; border-radius: 4px;
  background: var(--blue-500, #2196f3); transition: width 0.1s linear; }
.ur-discover-label { color: var(--color-text-secondary, #777); white-space: nowrap; }
/* Terminal states for the discover progress: the bar must visibly resolve to
   success (green) or fail (red) rather than just vanishing, so the user always
   sees the outcome. Colours reuse the dynamix palette vars already used in this
   file for the required-asterisk red, with sane fallbacks. */
.ur-discover-progress.is-success .ur-discover-bar-fill { background: var(--green, #1c7d3f); }
.ur-discover-progress.is-success .ur-discover-label { color: var(--green, #1c7d3f); }
.ur-discover-progress.is-fail .ur-discover-bar-fill { background: var(--red-800, #b71c1c); }
.ur-discover-progress.is-fail .ur-discover-label { color: var(--red-800, #b71c1c); white-space: normal; }

/* Inline two-step delete confirm: an "armed" Delete/Remove button reuses the
   required-asterisk red so the destructive intent reads clearly, and the
   consequence warning is shown inline next to it (never in a popup). */
.ur-armed-delete { color: var(--red-800, #b71c1c); border-color: var(--red-800, #b71c1c); font-weight: bold; }
.ur-conn-card-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
.ur-conn-card-actions button { margin: 0; }
.ur-hostkey-fps { list-style: none; margin: 4px 0; padding: 0; }
.ur-hostkey-fps code { word-break: break-all; }
.ur-hostkey-actions { display: flex; align-items: center; gap: 12px; margin: 4px 0; }
.ur-hostkey-actions button { margin: 0; }
</style>
<div class="title">
  <span class="left">
    <i class="fa fa-plug title"></i>&nbsp;<?=_('Connections')?>
  </span>
</div>

<?php if ($loadError !== ''): ?>
<div class="ur-result ur-err">
  <?=_('The saved credentials could not be read, so defaults are shown below. Saving is blocked until this is resolved')?>:
  <?=htmlspecialchars($loadError, ENT_QUOTES, 'UTF-8')?>
</div>
<?php endif; ?>

<p>
  <?=_('Reusable connections, either over SSH or straight to an rsync daemon (rsyncd). Jobs reference a connection by its id (shown here by name); define a connection once and point any number of jobs at it. To authenticate with a plugin-managed key, generate or import it first on the Credentials tab')?>.
</p>

<blockquote class="inline_help">
  <p>
    <strong><?=_('Most common setup')?>:</strong>
    <?=_('if you already have an SSH key on this server (e.g. /root/.ssh/id_ed25519) and have copied its public key to the '
        . 'remote\'s authorized_keys, you do NOT need the managed keychain on the Credentials tab. Just add a connection here and choose '
        . '"Key file on disk" — the plugin runs ssh -i with your key, nothing is uploaded or stored')?>.
  </p>
</blockquote>

<blockquote class="inline_help">
  <p>
    <strong><?=_('Storage note')?>:</strong>
    <?=_('Credentials are stored on the USB flash (FAT32, world-readable). Private keys are materialised to RAM with restrictive permissions only at run time, and are never shown again after they are saved. Passwords are obfuscated (reversible), not encrypted — prefer key auth and a dedicated low-privilege remote account')?>.
  </p>
</blockquote>

<table class="tablesorter ur-conn-list">
  <thead>
    <tr>
      <th><?=_('Name')?></th>
      <th><?=_('Transport')?></th>
      <th><?=_('Host')?></th>
      <th><?=_('User')?></th>
      <th><?=_('Auth')?></th>
    </tr>
  </thead>
  <tbody>
    <?php if (empty($connections)): ?>
      <tr><td colspan="5"><?=_('No connections yet')?>.</td></tr>
    <?php else: foreach ($connections as $c):
        $cc = Credentials::mergeConnection($c);
    ?>
      <tr>
        <td><?=htmlspecialchars((string)$cc['name'], ENT_QUOTES, 'UTF-8')?></td>
        <td><?=ur_h(ur_t_text(PageHelpers::TRANSPORT_LABELS[(string) $cc['transport']] ?? (string) $cc['transport']))?></td>
        <td><?=htmlspecialchars((string)$cc['host'] . ':' . (string)$cc['port'], ENT_QUOTES, 'UTF-8')?></td>
        <td><?=htmlspecialchars((string)$cc['username'], ENT_QUOTES, 'UTF-8')?></td>
        <td><?=ur_h(ur_t_text(PageHelpers::authLabel($cc)))?></td>
      </tr>
    <?php endforeach; endif; ?>
  </tbody>
</table>

<?php
/* Re-enable the plugin's own submit buttons once a form is edited. Unraid's
 * settings framework disables them on load and does NOT re-enable our custom
 * (non-markdown) Connection form, which would otherwise leave Apply permanently
 * greyed out and a connection impossible to save through the UI. */
ur_emit_form_enable_assets();
/* The shared front-end helpers (window.urAjax: postForm/postFormElement/show/
 * errText + the two-step delete confirm) this page's script below uses. */
ur_emit_ajax_helpers();
ur_emit_page_assets();
?>

<form method="POST" action="<?=htmlspecialchars($handlerUrl, ENT_QUOTES, 'UTF-8')?>" id="ur-conns-form" data-ur-action="saveCredentials">
  <input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8')?>">
  <input type="hidden" name="connections_present" value="1">

  <div id="ur-conns-container">
    <?php foreach ($connections as $i => $c) {
        ur_render_connection_card($c, (int) $i, $keys);
    } ?>
  </div>

  <div class="ur-actions">
    <button type="button" id="ur-add-conn" data-ur-edit><?=_('Add connection')?></button>
    <input type="submit" value="<?=_('Apply')?>">
  </div>
</form>

<div id="ur-conns-result" class="ur-result"></div>

<!-- Hidden connection-card template for client-side cloning. -->
<script type="text/html" id="ur-conn-template">
<?php ur_render_connection_card(Credentials::defaultConnection(), '__CIDX__', $keys); ?>
</script>

<script type="text/javascript">
(function () {
  'use strict';

  var HANDLER = <?=ur_js($handlerUrl)?>;
  var CSRF = <?=ur_js($csrf)?>;

  /* All the fetch/response plumbing (postForm with its optional client-side
   * timeout, show, errText) and the two-step inline delete confirm live in
   * window.urAjax - ur_emit_ajax_helpers() in _options_form.php. This page used
   * to carry its own copies; the Credentials tab carried near-identical ones. */

  /* ---- delete connection / discover / test (delegated) ---- */
  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!t || !t.classList) { return; }

    if (t.classList.contains('ur-conn-del')) {
      var card = t.closest ? t.closest('.ur-conn-card') : null;
      if (!card) { return; }
      var savedId = card.getAttribute('data-conn-id') || '';
      if (savedId) {
        // Two-step inline confirm (no popup).
        var connsResult = document.getElementById('ur-conns-result');
        window.urAjax.armOrConfirmDelete(t, {
          warning: urI18n('conn.deleteWarn', 'Delete this saved connection? Jobs that use it will be DISABLED.'),
          resultEl: connsResult,
          run: function () {
            window.urAjax.postForm(HANDLER, { action: 'deleteConnection', id: savedId }, CSRF).then(function (res) {
              if (res.ok && res.body && res.body.ok) {
                window.urAjax.show(connsResult, true, res.body.message || urI18n('deleted', 'Deleted.'));
                window.urUtil.reloadSoon(false);
              } else {
                window.urAjax.show(connsResult, false, window.urAjax.errText(res, urI18n('deleteFailed', 'Delete failed.')));
              }
            }).catch(function (e) { window.urAjax.show(connsResult, false, urI18n('unexpected', 'Unexpected error: %s', e && e.message ? e.message : e)); });
          }
        });
      } else if (card.parentNode) {
        card.parentNode.removeChild(card); // unsaved card: just remove from DOM
      }
    } else if (t.classList.contains('ur-discover-hostkey')) {
      discoverHostKey(t);
    } else if (t.classList.contains('ur-hostkey-replace')) {
      var hk = document.getElementById(t.getAttribute('data-idb') + '_hostkey');
      if (hk) { hk.hidden = false; hk.focus(); hk.select(); }
    } else if (t.classList.contains('ur-test-conn')) {
      testConnection(t);
    }
  });

  /* ---- auth-method conditional fields ----
   * Show/hide AND toggle `required` so the client `required` matches the chosen
   * auth method and the server rules (Credentials::validateConnection):
   *   KEYFILE  -> key file path required;
   *   KEY      -> managed-key select required;
   *   PASSWORD -> password required UNLESS one is already stored (a blank field
   *               then keeps it).
   * A hidden field must NEVER be `required` (the browser would block submit on
   * an invisible field), so we always clear `required` on the inactive branches. */
  function syncAuthRequired(authSel) {
    if (!authSel || !authSel.getAttribute) { return; }
    var idb = authSel.getAttribute('data-idb');
    if (!idb) { return; }
    var mode = authSel.value; // 'KEYFILE' | 'KEY' | 'PASSWORD'
    var isKeyFile = (mode === 'KEYFILE');
    var isKey     = (mode === 'KEY');
    var isPass    = (mode === 'PASSWORD');

    function setDisplay(suffixes, shown) {
      suffixes.forEach(function (s) {
        var el = document.getElementById(idb + s);
        if (el) { el.style.display = shown ? '' : 'none'; }
      });
    }
    setDisplay(['_keyfilerow_dt', '_keyfilerow_dd'], isKeyFile);
    setDisplay(['_keyrow_dt', '_keyrow_dd'], isKey);
    setDisplay(['_passrow_dt', '_passrow_dd'], isPass);

    /* key file path: required only on KEYFILE auth. */
    var keyFileInput = document.getElementById(idb + '_keyfile');
    if (keyFileInput) { keyFileInput.required = isKeyFile; }

    /* managed-key select: required only on KEY auth. */
    var keySel = document.getElementById(idb + '_key');
    if (keySel) { keySel.required = isKey; }

    /* password field: required only on PASSWORD auth AND when none is stored. */
    var passInput = document.getElementById(idb + '_pass');
    var passMark  = document.getElementById(idb + '_passrow_dt');
    passMark = passMark ? passMark.querySelector('.ur-pass-required') : null;
    if (passInput) {
      var hasStored = passInput.getAttribute('data-haspass') === '1';
      var passRequired = isPass && !hasStored;
      passInput.required = passRequired;
      if (passMark) { passMark.style.display = passRequired ? '' : 'none'; }
    }
  }

  /* ---- transport conditional fields ----
   * SSH builds an `ssh` command line; DAEMON speaks the rsyncd wire protocol
   * straight to a TCP port, so auth method, key file, managed key, strict host
   * key and pinned host key have no meaning there. Three classes, toggled by
   * setting style.display directly (there is deliberately NO CSS rule for any of
   * them - a rule would fight the page's own Help toggle on the .inline_help
   * boxes that carry ur-ssh-only / ur-daemon-only):
   *   .ur-ssh-only     shown on SSH, hidden on DAEMON;
   *   .ur-daemon-only  the reverse;
   *   .ur-daemon-warn  forced to display:block on DAEMON, because the base
   *                    stylesheet ships `.inline_help {display:none}` until the
   *                    page Help toggle is on and the unencrypted-protocol
   *                    warning must not be behind that toggle.
   * This runs BEFORE syncAuthRequired (it calls it on the SSH branch), so an SSH
   * card's auth-specific hiding is applied last and wins. */
  function syncConnTransport(sel) {
    if (!sel || !sel.getAttribute) { return; }
    var idb = sel.getAttribute('data-idb'); if (!idb) { return; }
    var card = sel.closest ? sel.closest('.ur-conn-card') : null; if (!card) { return; }
    var isDaemon = (sel.value === 'DAEMON');

    Array.prototype.forEach.call(card.querySelectorAll('.ur-ssh-only'),    function (el) { el.style.display = isDaemon ? 'none'  : '';      });
    Array.prototype.forEach.call(card.querySelectorAll('.ur-daemon-only'), function (el) { el.style.display = isDaemon ? ''      : 'none';  });
    Array.prototype.forEach.call(card.querySelectorAll('.ur-daemon-warn'), function (el) { el.style.display = isDaemon ? 'block' : 'none';  });

    if (isDaemon) {
      /* A hidden `required` field is "not focusable" and would block Apply. */
      ['_keyfile', '_key'].forEach(function (s) {
        var el = document.getElementById(idb + s); if (el) { el.required = false; }
      });
      /* One password input per card - the SAME one, relabelled. Always visible on
         a daemon card (its authMethod is irrelevant) and never required (an
         anonymous module needs no secret). */
      ['_passrow_dt', '_passrow_dd'].forEach(function (s) {
        var el = document.getElementById(idb + s); if (el) { el.style.display = ''; }
      });
      var passInput = document.getElementById(idb + '_pass');
      if (passInput) { passInput.required = false; }
      var passDt   = document.getElementById(idb + '_passrow_dt');
      var passMark = passDt ? passDt.querySelector('.ur-pass-required') : null;
      if (passMark) { passMark.style.display = 'none'; }
    } else {
      var authSel = document.getElementById(idb + '_auth');
      if (authSel) { syncAuthRequired(authSel); }   /* re-apply the auth-specific hiding */
    }
    syncConnPortDefault(sel, idb);
  }

  function syncConnPortDefault(sel, idb) {
    var port = document.getElementById(idb + '_port'); if (!port) { return; }
    var v = (port.value || '').trim();
    var isDaemon = (sel.value === 'DAEMON');
    port.placeholder = isDaemon ? '873' : '22';
    /* Rewrite the VALUE only when the transport actually changed under the user's
       hands, and then only while the field still holds the OTHER transport's
       default - so a port someone deliberately chose is never clobbered. The
       seeding pass on page load must touch NO stored port: an SSH connection left
       on 873 is exactly the misconfiguration the plugin warns about, and silently
       rewriting it to 22 on mere page view (so the next Apply persists a value
       nobody typed) is worse than the warning. */
    var prev = sel._urLastTransport;
    sel._urLastTransport = sel.value;
    if (prev === undefined || prev === sel.value) { return; }
    if (isDaemon) { if (v === '' || v === '22')  { port.value = '873'; } }
    else          { if (v === '' || v === '873') { port.value = '22';  } }
  }

  function syncAllConnTransport() {
    Array.prototype.forEach.call(document.querySelectorAll('.ur-conn-transport'), syncConnTransport);
  }

  document.addEventListener('change', function (ev) {
    var t = ev.target;
    if (t && t.classList && t.classList.contains('ur-conn-auth')) {
      syncAuthRequired(t);
    } else if (t && t.classList && t.classList.contains('ur-conn-transport')) {
      syncConnTransport(t);
    }
  });

  /* Seed the required state for every connection card on load (the server set
   * the initial values, but a JS-cloned card defaults to KEYFILE auth and must
   * reflect that). Re-run after adding a card. */
  function syncAllAuthRequired() {
    var sels = document.querySelectorAll('.ur-conn-auth');
    Array.prototype.forEach.call(sels, syncAuthRequired);
  }

  /* ---- discover host key (fills the textarea) ----
   * Time-bounded to the server's hard cap (30s): the button is disabled and a
   * progress bar + countdown advance toward 30s so the user knows it is working
   * and roughly how long it can take. The fetch is itself aborted client-side at
   * 35s via AbortController, so a stalled backend can never leave the UI spinning
   * forever. The progress widget always VISIBLY RESOLVES to a success (green,
   * 100%) or fail (red, with the concrete reason) terminal state — never a
   * blocking popup — then auto-clears. The abort budget sits ABOVE the server's
   * worst-case response time (DISCOVER_TIMEOUT_MAX 30s + DISCOVER_TIMEOUT_GRACE 2s
   * + up to ~1s for SIGKILL ≈ 33s) so that, whenever possible, the user gets the
   * server's structured timeout (504) message rather than a generic client-side
   * abort. */
  var DISCOVER_MAX_SECONDS = <?=ur_js(KeyTools::DISCOVER_TIMEOUT_MAX)?>;
  var DISCOVER_CLIENT_ABORT_MS = 35000;   // > server worst-case (~33s) so the 504 wins
  var DISCOVER_SUCCESS_HIDE_MS = 2000;    // keep the green "done" state briefly, then hide
  var DISCOVER_FAIL_HIDE_MS = 6000;       // keep the red fail+reason longer to read

  function discoverHostKey(btn) {
    var idb = btn.getAttribute('data-idb');
    var host = (document.getElementById(idb + '_host').value || '').trim();
    var port = (document.getElementById(idb + '_port').value || '22').trim();
    var ta = document.getElementById(idb + '_hostkey');

    /* Locate (or build) the progress UI that lives next to this button. */
    var wrap = btn.parentNode;
    var prog = wrap ? wrap.querySelector('.ur-discover-progress') : null;
    if (!prog && wrap) {
      prog = document.createElement('div');
      prog.className = 'ur-discover-progress';
      prog.innerHTML =
        '<div class="ur-discover-bar"><div class="ur-discover-bar-fill"></div></div>'
        + '<span class="ur-discover-label"></span>';
      wrap.appendChild(prog);
    }
    var fill  = prog ? prog.querySelector('.ur-discover-bar-fill') : null;
    var label = prog ? prog.querySelector('.ur-discover-label') : null;

    /* Reset any prior terminal state and cancel its pending auto-hide. */
    if (prog) {
      prog.classList.remove('is-success', 'is-fail');
      if (prog._urHideTimer) { clearTimeout(prog._urHideTimer); prog._urHideTimer = null; }
    }

    /* Missing host: show an inline error in the label area (red), do NOT start
       the request, do NOT alert. */
    if (!host) {
      if (prog) {
        prog.style.display = 'flex';
        prog.classList.add('is-fail');
        if (fill) { fill.style.width = '100%'; }
        if (label) { label.textContent = urI18n('conn.enterHost', 'Enter a host first.'); }
        prog._urHideTimer = setTimeout(function () {
          prog.style.display = 'none';
          prog.classList.remove('is-fail');
          if (fill) { fill.style.width = '0%'; }
        }, DISCOVER_FAIL_HIDE_MS);
      }
      return;
    }

    var old = btn.textContent;
    btn.disabled = true; btn.textContent = urI18n('conn.discovering', 'Discovering…');
    if (prog) { prog.style.display = 'flex'; }

    /* A 100ms ticker advances the bar/countdown toward the 30s cap. It does NOT
       cancel the request (the AbortController does that at 35s); it only conveys
       progress, so it caps the fill at 100% and keeps showing the max. */
    var started = Date.now();
    var ticker = setInterval(function () {
      var elapsed = (Date.now() - started) / 1000;
      var pct = Math.min(100, (elapsed / DISCOVER_MAX_SECONDS) * 100);
      var remaining = Math.max(0, Math.ceil(DISCOVER_MAX_SECONDS - elapsed));
      if (fill)  { fill.style.width = pct.toFixed(1) + '%'; }
      if (label) {
        label.textContent = remaining > 0
          ? urI18n('conn.discoveringFor', 'Discovering host key… (up to %ss)', remaining)
          : urI18n('conn.finishing', 'Finishing up…');
      }
    }, 100);

    /* Stop the ticker and re-enable the button, but LEAVE the progress widget in
       place so a terminal (success/fail) state can be shown on it. */
    function stopTicker() {
      clearInterval(ticker);
      btn.disabled = false; btn.textContent = old;
    }

    function finishSuccess() {
      stopTicker();
      if (prog) {
        prog.classList.remove('is-fail');
        prog.classList.add('is-success');
        if (fill) { fill.style.width = '100%'; }
        if (label) { label.textContent = urI18n('conn.discovered', 'Host key discovered ✓'); }
        prog._urHideTimer = setTimeout(function () {
          prog.style.display = 'none';
          prog.classList.remove('is-success');
          if (fill) { fill.style.width = '0%'; }
        }, DISCOVER_SUCCESS_HIDE_MS);
      }
    }

    /* Show a red fail terminal state with the concrete reason. The bar reads as
       complete-but-failed (100%, red); it auto-clears after a while OR when the
       user clicks Discover again (handled by the reset at the top of this fn). */
    function finishFail(msg) {
      stopTicker();
      if (prog) {
        prog.classList.remove('is-success');
        prog.classList.add('is-fail');
        if (fill) { fill.style.width = '100%'; }
        if (label) { label.textContent = msg; }
        prog.style.display = 'flex';
        prog._urHideTimer = setTimeout(function () {
          prog.style.display = 'none';
          prog.classList.remove('is-fail');
          if (fill) { fill.style.width = '0%'; }
        }, DISCOVER_FAIL_HIDE_MS);
      }
    }

    window.urAjax.postForm(
      HANDLER,
      { action: 'discoverHostKey', host: host, port: port, timeout: DISCOVER_MAX_SECONDS },
      CSRF,
      { timeoutMs: DISCOVER_CLIENT_ABORT_MS }
    ).then(function (res) {
      if (res.ok && res.body && res.body.ok) {
        if (ta) { ta.value = res.body.hostKey || ''; ta.hidden = false; }
        var clr = ta && ta.closest ? ta.closest('dd').querySelector('.ur-hostkey-clear') : null;
        if (clr) { clr.checked = false; }
        finishSuccess();
      } else {
        finishFail(window.urAjax.errText(res, urI18n('conn.discoverFailed', 'Host key discovery failed.')));
      }
    }).catch(function (e) {
      finishFail(urI18n('unexpected', 'Unexpected error: %s', e && e.message ? e.message : e));
    });
  }

  /* ---- test connection (uses last SAVED settings) ---- */
  function testConnection(btn) {
    var connId = btn.getAttribute('data-conn-id');
    var card = btn.closest ? btn.closest('.ur-conn-card') : null;
    var resultEl = card ? card.querySelector('.ur-test-result') : null;
    if (resultEl) { resultEl.className = 'ur-test-result'; resultEl.textContent = urI18n('conn.testing', 'Testing…'); }
    window.urAjax.postForm(HANDLER, { action: 'testConnection', id: connId }, CSRF).then(function (res) {
      if (!resultEl) { return; }
      var b = res.body || {};
      var ok = res.ok && b.ok;
      resultEl.className = 'ur-test-result ' + (ok ? 'ur-ok' : 'ur-err');
      if (ok) {
        resultEl.textContent = b.message || urI18n('ok', 'OK');
      } else if (b.message) {
        // App-level failure with a structured message (auth/hostkey/etc).
        resultEl.textContent = b.message + (b.reason ? ' [' + b.reason + ']' : '');
      } else {
        // Transport-level failure (non-JSON / non-2xx / network) - surface the
        // status so the user isn't left guessing.
        resultEl.textContent = window.urAjax.errText(res, urI18n('conn.testFailed', 'Connection test failed.'));
      }
    }).catch(function (e) {
      if (resultEl) {
        resultEl.className = 'ur-test-result ur-err';
        resultEl.textContent = urI18n('unexpected', 'Unexpected error: %s', e && e.message ? e.message : e);
      }
    });
  }

  /* ---- add connection card from template ---- */
  function nextConnIndex() {
    var cards = document.querySelectorAll('#ur-conns-container .ur-conn-card');
    var max = -1;
    cards.forEach(function (c) {
      var n = parseInt(c.getAttribute('data-index'), 10);
      if (!isNaN(n) && n > max) { max = n; }
    });
    return max + 1;
  }
  var addConnBtn = document.getElementById('ur-add-conn');
  if (addConnBtn) {
    addConnBtn.addEventListener('click', function () {
      var tpl = document.getElementById('ur-conn-template').innerHTML;
      var idx = nextConnIndex();
      var html = tpl.split('__CIDX__').join(String(idx));
      var wrap = document.createElement('div');
      wrap.innerHTML = html.trim();
      var card = wrap.firstElementChild;
      document.getElementById('ur-conns-container').appendChild(card);
      window.urUtil.setCardOpen(card, true);
      /* A new card defaults to SSH transport + KEYFILE auth (the template
       * defaults); seed its required/visibility state to match. Transport LAST:
       * it re-applies the auth-specific hiding on its SSH branch. */
      syncAllAuthRequired();
      syncAllConnTransport();
    });
  }

  /* ---- connections form submit ----
   * window.urAjax.postFormElement posts the form urlencoded (never multipart -
   * that stalls php-fpm on the live box) with the same robust text->JSON parse,
   * so a non-JSON 403/500 becomes a VISIBLE error WITH its HTTP status and a
   * success always renders a clear "Saved" line. */
  var connsForm = document.getElementById('ur-conns-form');
  if (connsForm) {
    connsForm.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var result = document.getElementById('ur-conns-result');
      window.urAjax.show(result, true, urI18n('saving', 'Saving…'));
      window.urAjax.postFormElement(connsForm).then(function (res) {
        if (res.ok && res.body && res.body.ok) {
          var hasWarnings = res.body.warnings && res.body.warnings.length;
          var msg = res.body.message || urI18n('saved', 'Saved.');
          if (hasWarnings) {
            msg += ' (' + window.urAjax.joinMessages(res.body.warnings) + ')';
          }
          window.urAjax.show(result, true, msg);
          window.urUtil.reloadSoon(!!hasWarnings);
        } else {
          window.urAjax.show(result, false, window.urAjax.errText(res, urI18n('saveFailed', 'Save failed.')));
        }
      });
    });
  }

  /* Seed the conditional-required state for all initially-rendered cards.
   * Transport LAST: it re-applies the auth-specific hiding on its SSH branch. */
  syncAllAuthRequired();
  syncAllConnTransport();
})();
</script>
