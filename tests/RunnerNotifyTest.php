<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for the run notifications: Runner::notifyHook / notifyImportance /
 * shouldNotify / notifyDescription driven directly, and the same decisions
 * reached through Runner::run, hardFail and the stale-state reaper.
 *
 * Dispatch is captured via an injected Notify::$runner (the fake notify binary
 * is present so available() is true). Asserts:
 *   - importance is chosen by CAUSE (exit codes per pair, reason, trigger),
 *     not by state alone, and failure-only fires on every non-normal one;
 *   - the full mode x cause matrix;
 *   - the description carries job, state, reason, exit code + meaning,
 *     duration, trigger and the dry-run flag;
 *   - hard failures notify per reason and trigger, and record scheduled ones;
 *   - a dead runner is reported exactly once;
 *   - notifyHook NEVER throws.
 */
final class RunnerNotifyTest extends TestCase
{
    /** @var string a real, executable temp file standing in for the notify binary */
    private string $fakeBin = '';

    /** @var array<int,string> captured notify command lines this test */
    private array $captured = [];

    protected function setUp(): void
    {
        $this->fakeBin = sys_get_temp_dir() . '/ur-rnotify-' . getmypid() . '-' . bin2hex(random_bytes(4));
        file_put_contents($this->fakeBin, "#!/bin/sh\nexit 0\n");
        chmod($this->fakeBin, 0755);

        Notify::$notifyPath = $this->fakeBin;
        $this->captured = [];
        Notify::$runner = function (string $command): int {
            $this->captured[] = $command;
            return 0;
        };

        Runner::$pidProvider       = fn(): int => 12345;
        Runner::$hookRunner        = fn(string $hook): int => 0;
        Rsync::$rsyncPathOverride  = PHP_BINARY;
        Rsync::$runner             = fn(array $argv, $onOutput): int => 0;
        Config::save(Config::defaults());
        // The plugin-start pass globs every in-flight record on /boot.
        array_map('unlink', glob(rtrim(UR_CONFIG_BASE, '/') . '/runs/*.inflight.json') ?: []);
    }

    protected function tearDown(): void
    {
        TestSeams::reset();
        if ($this->fakeBin !== '' && is_file($this->fakeBin)) {
            @unlink($this->fakeBin);
        }
    }

    /** A minimal job array with the given notifyMode. */
    private function job(string $notifyMode, string $name = 'music'): array
    {
        return [
            'id'         => 'j-' . $name,
            'name'       => $name,
            'notifyMode' => $notifyMode,
        ];
    }

    /** Build + persist a LOCAL job with a unique id, returning the id. */
    private function saveJob(string $notifyMode, array $overrides = []): string
    {
        $id     = 'j-n-' . bin2hex(random_bytes(4));
        $config = Config::load();
        $job    = array_merge(Config::defaultJob(), [
            'id'         => $id,
            'name'       => $id,
            'transport'  => 'LOCAL',
            'direction'  => 'PUSH',
            'pairs'      => [['local' => '/mnt/user/src/', 'remote' => '/mnt/disk1/dst/']],
            'notifyMode' => $notifyMode,
        ], $overrides);
        $config['jobs'][] = $job;
        Config::save($config);
        return $id;
    }

    /** The importance a captured command line was sent with. */
    private function importanceOf(string $cmd): string
    {
        $this->assertSame(1, preg_match("/'-i' '(\\w+)'/", $cmd, $m), $cmd);
        return $m[1];
    }

    /** All terminal states the runner can produce. */
    private function terminalStates(): array
    {
        return [
            Rsync::STATE_SUCCESS,
            Rsync::STATE_WARNING,
            Rsync::STATE_PARTIAL,
            Rsync::STATE_TIMEOUT,
            Rsync::STATE_FAILED,
            Rsync::STATE_ABORTED,
        ];
    }

    // --- dry-run notifies (with a marker), subject to the same gating --------

    public function testDryRunNotifiesUnderAlwaysWithMarker(): void
    {
        foreach ($this->terminalStates() as $state) {
            $this->captured = [];
            Runner::notifyHook($this->job('always'), ['state' => $state, 'exitCode' => 0, 'dryRun' => true]);
            $this->assertCount(1, $this->captured, "dry-run must notify under 'always' for state $state");
            $this->assertStringContainsString('[Dry-run]', $this->captured[0]);
        }
    }

    public function testDryRunStillRespectsGating(): void
    {
        $run = ['state' => Rsync::STATE_SUCCESS, 'exitCode' => 0, 'dryRun' => true];
        Runner::notifyHook($this->job('off'), $run);
        Runner::notifyHook($this->job('failure-only'), $run);
        $this->assertCount(0, $this->captured);
    }

    public function testUnknownNotifyModeNeverNotifies(): void
    {
        foreach ($this->terminalStates() as $state) {
            Runner::notifyHook($this->job('garbage-mode'), ['state' => $state, 'exitCode' => 0]);
        }
        $this->assertCount(0, $this->captured);
    }

    // --- importance by cause, and the mode x cause matrix --------------------

    /** @return array<string,array{0:array<string,mixed>,1:string,2:bool}> run, importance, in success-only */
    public static function causeProvider(): array
    {
        $S = Rsync::STATE_SUCCESS; $W = Rsync::STATE_WARNING; $P = Rsync::STATE_PARTIAL;
        $T = Rsync::STATE_TIMEOUT; $F = Rsync::STATE_FAILED;  $A = Rsync::STATE_ABORTED;
        return [
            'success'                 => [['state' => $S, 'exitCode' => 0, 'exitCodes' => [0]], 'normal', true],
            'failed (rsync 12)'       => [['state' => $F, 'exitCode' => 12, 'exitCodes' => [12]], 'alert', false],
            'partial (23)'            => [['state' => $P, 'exitCode' => 23, 'exitCodes' => [23]], 'warning', false],
            'timeout (30)'            => [['state' => $T, 'exitCode' => 30, 'exitCodes' => [30]], 'warning', false],
            'timeout (35)'            => [['state' => $T, 'exitCode' => 35, 'exitCodes' => [35]], 'warning', false],
            'vanished only (24)'      => [['state' => $W, 'exitCode' => 24, 'exitCodes' => [24]], 'normal', true],
            'vanished + clean pair'   => [['state' => $W, 'exitCode' => 24, 'exitCodes' => [0, 24]], 'normal', true],
            'max-delete (25)'         => [['state' => $W, 'exitCode' => 25, 'exitCodes' => [25]], 'warning', false],
            'vanished + max-delete'   => [['state' => $W, 'exitCode' => 24, 'exitCodes' => [24, 25]], 'warning', false],
            'post-hook failed'        => [['state' => $W, 'exitCode' => 0, 'exitCodes' => [0], 'reason' => 'posthook-failed'], 'warning', false],
            'post-hook timeout'       => [['state' => $W, 'exitCode' => 0, 'exitCodes' => [0], 'reason' => 'posthook-timeout'], 'warning', false],
            'vanished + post-hook'    => [['state' => $W, 'exitCode' => 24, 'exitCodes' => [24], 'reason' => 'posthook-failed'], 'warning', false],
            'pre-hook timeout'        => [['state' => $F, 'exitCode' => 124, 'reason' => 'prehook-timeout'], 'alert', false],
            'pre-hook failed'         => [['state' => $F, 'exitCode' => 7, 'reason' => 'prehook-failed'], 'alert', false],
            'aborted, scheduled'      => [['state' => $A, 'exitCode' => 143, 'exitCodes' => [143], 'trigger' => 'schedule'], 'warning', false],
            'aborted, manual'         => [['state' => $A, 'exitCode' => 143, 'exitCodes' => [143], 'trigger' => 'manual'], 'normal', false],
            'manual abort + post-hook timeout' => [['state' => $A, 'exitCode' => 143, 'exitCodes' => [143], 'trigger' => 'manual', 'reason' => 'posthook-timeout'], 'warning', false],
            'manual abort + post-hook failed'  => [['state' => $A, 'exitCode' => 143, 'exitCodes' => [143], 'trigger' => 'manual', 'reason' => 'posthook-failed'], 'warning', false],
            'partial + post-hook failed'       => [['state' => $P, 'exitCode' => 23, 'exitCodes' => [23], 'reason' => 'posthook-failed'], 'warning', false],
            'failed + post-hook timeout'       => [['state' => $F, 'exitCode' => 12, 'exitCodes' => [12], 'reason' => 'posthook-timeout'], 'alert', false],
            'did not start'           => [['state' => $F, 'exitCode' => 1, 'reason' => 'job-not-found'], 'alert', false],
            'scheduled run skipped'   => [['state' => Rsync::STATE_SKIPPED, 'exitCode' => 0, 'reason' => 'already-running', 'trigger' => 'schedule'], 'normal', false],
            'crashed'                 => [['state' => $F, 'exitCode' => 1, 'reason' => 'crashed'], 'alert', false],
            // Snapshot mode (§4.4): alert reasons always alert, warning reasons warn unless FAILED.
            'snapshot preflight'      => [['state' => $F, 'exitCode' => 1, 'reason' => 'snapshot-preflight'], 'alert', false],
            'snapshot clock'          => [['state' => $F, 'exitCode' => 1, 'reason' => 'snapshot-clock'], 'alert', false],
            'snapshot mkstamp'        => [['state' => $F, 'exitCode' => 1, 'reason' => 'snapshot-mkstamp-failed'], 'alert', false],
            'not committed, partial'  => [['state' => $P, 'exitCode' => 23, 'exitCodes' => [23], 'reason' => 'snapshot-not-committed'], 'alert', false],
            'not committed, timeout'  => [['state' => $T, 'exitCode' => 30, 'exitCodes' => [30], 'reason' => 'snapshot-not-committed'], 'alert', false],
            'commit failed'           => [['state' => $F, 'exitCode' => 1, 'exitCodes' => [0], 'reason' => 'snapshot-commit-failed'], 'alert', false],
            'suspect'                 => [['state' => $W, 'exitCode' => 0, 'exitCodes' => [0], 'reason' => 'snapshot-suspect'], 'alert', false],
            'prune sanity'            => [['state' => $W, 'exitCode' => 0, 'exitCodes' => [0], 'reason' => 'prune-sanity'], 'alert', false],
            'held'                    => [['state' => $W, 'exitCode' => 0, 'exitCodes' => [0], 'reason' => 'snapshot-held'], 'warning', false],
            'held, exit 24'           => [['state' => $W, 'exitCode' => 24, 'exitCodes' => [24], 'reason' => 'snapshot-held'], 'warning', false],
            'prune backlog'           => [['state' => $W, 'exitCode' => 0, 'exitCodes' => [0], 'reason' => 'prune-backlog'], 'warning', false],
            'prune failed'            => [['state' => $W, 'exitCode' => 0, 'exitCodes' => [0], 'reason' => 'prune-failed'], 'warning', false],
            'prune failed, manual abort' => [['state' => $A, 'exitCode' => 143, 'exitCodes' => [143], 'trigger' => 'manual', 'reason' => 'prune-failed'], 'warning', false],
            'warning reason on FAILED' => [['state' => $F, 'exitCode' => 12, 'exitCodes' => [12], 'reason' => 'prune-failed'], 'alert', false],
        ];
    }

    /** @param array<string,mixed> $run */
    #[DataProvider('causeProvider')]
    public function testImportanceAndModeMatrixByCause(array $run, string $importance, bool $inSuccessOnly): void
    {
        $this->assertSame($importance, Runner::notifyImportance($run));

        $expect = [
            'off'          => false,
            'always'       => true,
            'failure-only' => $importance !== 'normal',
            'success-only' => $inSuccessOnly,
        ];
        foreach ($expect as $mode => $notify) {
            $this->captured = [];
            Runner::notifyHook($this->job($mode), $run);
            $this->assertCount($notify ? 1 : 0, $this->captured, "mode=$mode");
            if ($notify) {
                $this->assertSame($importance, $this->importanceOf($this->captured[0]), "mode=$mode");
            }
        }
    }

    // --- message composition -------------------------------------------------

    public function testSubjectAndDescriptionCarryEveryField(): void
    {
        $run = [
            'state' => Rsync::STATE_WARNING, 'exitCode' => 25, 'exitCodes' => [25],
            'trigger' => 'schedule', 'dryRun' => false, 'durationSec' => 125,
        ];
        Runner::notifyHook($this->job('always', 'photos'), $run);
        $this->assertCount(1, $this->captured);
        $cmd  = $this->captured[0];
        $desc = Runner::notifyDescription($this->job('always', 'photos'), $run);

        $this->assertStringContainsString(escapeshellarg('Unraid Rsync: photos WARNING'), $cmd);
        $this->assertStringContainsString(escapeshellarg($desc), $cmd);
        $this->assertStringContainsString(escapeshellarg('/Settings/UnraidRsync'), $cmd);
        $this->assertSame(
            'Job "photos" finished. State: WARNING. '
            . 'Exit code: 25 = max-delete limit reached, deletions stopped: the destination is incomplete. '
            . 'Duration: 2m 5s. Trigger: schedule. Dry-run: no.',
            $desc
        );
    }

    public function testSkippedEntriesAreNamedAndDoNotRaiseTheImportance(): void
    {
        $run = ['state' => Rsync::STATE_SUCCESS, 'exitCode' => 0, 'exitCodes' => [0], 'durationSec' => 3, 'skipped' => 9];
        $this->assertSame(
            'Job "photos" finished. State: SUCCESS. Exit code: 0 = success. '
            . 'Skipped by rsync, not in the backup: 9 (symlinks, device or special files). '
            . 'Duration: 3s. Trigger: manual. Dry-run: no.',
            Runner::notifyDescription($this->job('always', 'photos'), $run)
        );
        $this->assertSame(Notify::IMPORTANCE_NORMAL, Runner::notifyImportance($run));
        $this->assertStringNotContainsString('Skipped', Runner::notifyDescription($this->job('always'), ['skipped' => 0] + $run));
    }

    public function testDescriptionCarriesReasonAndDryRun(): void
    {
        $desc = Runner::notifyDescription($this->job('always', 'photos'), [
            'state' => Rsync::STATE_WARNING, 'exitCode' => 0, 'exitCodes' => [0],
            'reason' => 'posthook-failed', 'dryRun' => true, 'durationSec' => 3,
        ]);
        $this->assertStringStartsWith('[Dry-run] Job "photos" finished.', $desc);
        $this->assertStringContainsString('Reason: posthook-failed.', $desc);
        $this->assertStringContainsString('Exit code: 0 = success.', $desc);
        $this->assertStringContainsString('Trigger: manual.', $desc);
        $this->assertStringContainsString('Dry-run: yes.', $desc);
    }

    public function testDescriptionListsPairsWhenTheyDisagree(): void
    {
        $desc = Runner::notifyDescription($this->job('always'), [
            'state' => Rsync::STATE_PARTIAL, 'exitCode' => 23, 'exitCodes' => [25, 23],
        ]);
        $this->assertStringContainsString(
            'Exit code: 23 = partial transfer due to error (pair #1 25 = max-delete limit reached', $desc
        );
        $this->assertStringContainsString('pair #2 23 = partial transfer due to error)', $desc);
    }

    public function testDescriptionOnlyExplainsCodesRsyncProduced(): void
    {
        // A pre-flight failure carries a placeholder 1, a pre-hook its own code:
        // rsync's table ("syntax or usage error") would mislabel both.
        $guard = Runner::notifyDescription($this->job('always'), ['state' => Rsync::STATE_FAILED, 'exitCode' => 1, 'reason' => 'guardrail']);
        $this->assertStringContainsString('Exit code: 1.', $guard);
        $pre = Runner::notifyDescription($this->job('always'), ['state' => Rsync::STATE_FAILED, 'exitCode' => 1, 'exitCodes' => [], 'reason' => 'prehook-failed']);
        $this->assertStringContainsString('Exit code: 1 (pre-run hook).', $pre);
        $this->assertStringContainsString('Duration: unknown.', $pre);
        // An internal error after a clean pair: the 1 is ours, the 0 is rsync's.
        $exc = Runner::notifyDescription($this->job('always'), ['state' => Rsync::STATE_FAILED, 'exitCode' => 1, 'exitCodes' => [0], 'reason' => 'exception']);
        $this->assertStringContainsString('Exit code: 1 (pair #1 0 = success).', $exc);
    }

    public function testRunExceptionAfterACleanPairIsNotExplainedAsAnRsyncCode(): void
    {
        $calls = 0;
        Rsync::$runner = function (array $argv, $onOutput) use (&$calls): int {
            if (++$calls === 2) {
                throw new RuntimeException('boom');
            }
            return 0;
        };
        Runner::run($this->saveJob('always', ['pairs' => [
            ['local' => '/mnt/user/a/', 'remote' => '/mnt/disk1/backup/a/'],
            ['local' => '/mnt/user/b/', 'remote' => '/mnt/disk1/backup/b/'],
        ]]), false);
        $this->assertCount(1, $this->captured);
        $this->assertStringNotContainsString('syntax or usage error', $this->captured[0]);
        $this->assertStringContainsString('Reason: exception.', $this->captured[0]);
    }

    // --- the same decisions through Runner::run ------------------------------

    public function testRunExit24IsSuccessForNotifications(): void
    {
        Rsync::$runner = fn(array $argv, $onOutput): int => 24;
        $res = Runner::run($this->saveJob('failure-only'), false);
        $this->assertSame(Rsync::STATE_WARNING, $res['state'], 'state/history keep WARNING');
        $this->assertCount(0, $this->captured, 'exit 24 is not a failure-only notification');

        Runner::run($this->saveJob('success-only'), false);
        $this->assertCount(1, $this->captured);
        $this->assertSame('normal', $this->importanceOf($this->captured[0]));
    }

    public function testRunExit25WarnsThatTheDestinationIsIncomplete(): void
    {
        Rsync::$runner = fn(array $argv, $onOutput): int => 25;
        Runner::run($this->saveJob('failure-only'), false, 'schedule');
        $this->assertCount(1, $this->captured);
        $this->assertSame('warning', $this->importanceOf($this->captured[0]));
        $this->assertStringContainsString('25 = max-delete limit reached', $this->captured[0]);
        $this->assertStringContainsString('the destination is incomplete', $this->captured[0]);
        $this->assertStringContainsString('Trigger: schedule.', $this->captured[0]);
    }

    public function testRunPostHookFailureOnAnExit24RunStillWarns(): void
    {
        Rsync::$runner      = fn(array $argv, $onOutput): int => 24;
        Runner::$hookRunner = fn(string $hook): int => $hook === 'POST' ? 3 : 0;
        $res = Runner::run($this->saveJob('failure-only', ['postHook' => 'POST']), false);
        $this->assertSame('posthook-failed', $res['reason'] ?? '');
        $this->assertCount(1, $this->captured);
        $this->assertSame('warning', $this->importanceOf($this->captured[0]));
    }

    public function testRunPostHookTimeoutWarns(): void
    {
        Runner::$hookRunner = fn(string $hook): int => $hook === 'POST' ? Runner::HOOK_TIMED_OUT : 0;
        Runner::run($this->saveJob('failure-only', ['postHook' => 'POST']), false);
        $this->assertCount(1, $this->captured);
        $this->assertSame('warning', $this->importanceOf($this->captured[0]));
    }

    public function testRunPreHookTimeoutAlerts(): void
    {
        Runner::$hookRunner = fn(string $hook): int => $hook === 'PRE' ? Runner::HOOK_TIMED_OUT : 0;
        Runner::run($this->saveJob('failure-only', ['preHook' => 'PRE']), false);
        $this->assertCount(1, $this->captured);
        $this->assertSame('alert', $this->importanceOf($this->captured[0]));
        $this->assertStringContainsString('Reason: prehook-timeout.', $this->captured[0]);
    }

    /** @return array<string,array{0:string,1:int}> trigger, failure-only notifications */
    public static function abortProvider(): array
    {
        return ['scheduled abort warns' => ['schedule', 1], 'manual abort is FYI' => ['manual', 0]];
    }

    /** @return array<string,array{0:int}> */
    public static function postHookOutcomeProvider(): array
    {
        return ['post-hook failed' => [3], 'post-hook timed out' => [Runner::HOOK_TIMED_OUT]];
    }

    #[DataProvider('postHookOutcomeProvider')]
    public function testManualAbortWithABrokenPostHookStillWarns(int $postExit): void
    {
        $id = $this->saveJob('failure-only', ['postHook' => 'POST']);
        Rsync::$runner = function (array $argv, $onOutput) use ($id): int {
            RunState::requestAbort($id);
            return 143;
        };
        Runner::$hookRunner = fn(string $hook): int => $hook === 'POST' ? $postExit : 0;
        $res = Runner::run($id, false, 'manual');
        $this->assertSame(Rsync::STATE_ABORTED, $res['state']);
        $this->assertCount(1, $this->captured);
        $this->assertSame('warning', $this->importanceOf($this->captured[0]));
    }

    #[DataProvider('abortProvider')]
    public function testRunAbortImportanceDependsOnTrigger(string $trigger, int $failureOnly): void
    {
        $id = $this->saveJob('failure-only');
        Rsync::$runner = function (array $argv, $onOutput) use ($id): int {
            RunState::requestAbort($id);
            return 143;
        };
        $res = Runner::run($id, false, $trigger);
        $this->assertSame(Rsync::STATE_ABORTED, $res['state']);
        $this->assertCount($failureOnly, $this->captured);
    }

    // --- hard failures --------------------------------------------------------

    public function testJobNotFoundAlertsEvenWithoutAJobToReadAndRecordsTheScheduledRun(): void
    {
        $id  = 'j-gone-' . bin2hex(random_bytes(3));
        $res = Runner::run($id, false, 'schedule');
        $this->assertSame('job-not-found', $res['reason']);
        $this->assertCount(1, $this->captured);
        $this->assertSame('alert', $this->importanceOf($this->captured[0]));
        $this->assertStringContainsString(escapeshellarg("Unraid Rsync: $id: run did not start"), $this->captured[0]);
        $this->assertStringContainsString("Job not found: $id", $this->captured[0]);

        $runs = History::list($id)['runs'];
        $this->assertCount(1, $runs);
        $this->assertSame(Rsync::STATE_FAILED, $runs[0]['state']);
        $this->assertSame('job-not-found', $runs[0]['reason']);
        $this->assertSame('schedule', $runs[0]['trigger']);
        $this->assertSame('', $runs[0]['logRef']);
    }

    public function testManualHardFailNotifiesButRecordsNoHistory(): void
    {
        $id = 'j-gone-' . bin2hex(random_bytes(3));
        Runner::run($id, false, 'manual');
        $this->assertCount(1, $this->captured);
        $this->assertSame(0, History::list($id)['total']);
    }

    public function testUnreadableConfigAlwaysAlerts(): void
    {
        file_put_contents(rtrim(UR_CONFIG_BASE, '/') . '/config.json', 'not json');
        try {
            $res = Runner::run('j-any', false, 'schedule');
        } finally {
            Config::save(Config::defaults());
        }
        $this->assertSame('config-unreadable', $res['reason']);
        $this->assertCount(1, $this->captured);
        $this->assertSame('alert', $this->importanceOf($this->captured[0]));
        $this->assertStringContainsString('config.json is not valid JSON', $this->captured[0]);
    }

    public function testAlreadyRunningManualIsSilent(): void
    {
        $id   = $this->saveJob('always');
        $held = RunState::acquireLock($id);
        try {
            $res = Runner::run($id, false, 'manual');
        } finally {
            RunState::releaseLock($held);
        }
        $this->assertSame('already-running', $res['reason']);
        $this->assertCount(0, $this->captured);
        $this->assertSame(0, History::list($id)['total']);
    }

    public function testAlreadyRunningScheduledIsRecordedAsSkippedNotFailed(): void
    {
        $id   = $this->saveJob('always');
        $held = RunState::acquireLock($id);
        try {
            $res = Runner::run($id, false, 'schedule');
        } finally {
            RunState::releaseLock($held);
        }
        $this->assertSame(['SKIPPED', 'already-running'], [$res['state'], $res['reason']]);
        $this->assertCount(1, $this->captured);
        $this->assertSame('normal', $this->importanceOf($this->captured[0]));
        $this->assertStringContainsString('previous run still running, scheduled run skipped', $this->captured[0]);
        $this->assertStringContainsString('State: SKIPPED.', $this->captured[0]);
        $this->assertStringNotContainsString('Exit code', $this->captured[0]);
        $runs = History::list($id)['runs'];
        $this->assertSame(['SKIPPED', 'already-running'], [$runs[0]['state'], $runs[0]['reason']]);
    }

    public function testAlreadyRunningScheduledDoesNotNotifyFailureOnly(): void
    {
        $id   = $this->saveJob('failure-only');
        $held = RunState::acquireLock($id);
        try {
            Runner::run($id, false, 'schedule');
        } finally {
            RunState::releaseLock($held);
        }
        $this->assertCount(0, $this->captured);
        $this->assertSame('SKIPPED', History::list($id)['runs'][0]['state']);
    }

    public function testHardFailHonoursNotifyModeOffWhenTheJobIsReadable(): void
    {
        $id   = $this->saveJob('off');
        $held = RunState::acquireLock($id);
        try {
            Runner::run($id, false, 'schedule');
        } finally {
            RunState::releaseLock($held);
        }
        $this->assertCount(0, $this->captured);
        $this->assertSame(1, History::list($id)['total'], 'the skipped run is still recorded');
    }

    public function testLockErrorAlerts(): void
    {
        $id   = $this->saveJob('failure-only');
        $file = sys_get_temp_dir() . '/ur-notabase-' . bin2hex(random_bytes(4));
        touch($file);
        RunState::$baseOverride = $file;
        try {
            $res = Runner::run($id, false, 'schedule');
        } finally {
            RunState::$baseOverride = null;
            @unlink($file);
        }
        $this->assertSame('lock-error', $res['reason']);
        $this->assertCount(1, $this->captured);
        $this->assertSame('alert', $this->importanceOf($this->captured[0]));
    }

    public function testUnopenableLockIsALockErrorNotAlreadyRunning(): void
    {
        $id = $this->saveJob('failure-only');
        RunState::requestAbort($id); // creates the state dir
        RunState::clearAbort($id);
        mkdir(RunState::lockPath($id));
        try {
            $res = Runner::run($id, false, 'schedule');
        } finally {
            @rmdir(RunState::lockPath($id));
        }
        $this->assertSame('lock-error', $res['reason']);
        $this->assertCount(1, $this->captured);
        $this->assertSame('alert', $this->importanceOf($this->captured[0]));
    }

    public function testStateInitFailureAlerts(): void
    {
        $id = $this->saveJob('failure-only');
        // A file where the job's log dir must go makes Logger::openRun throw.
        @mkdir(Logger::logsDir(), 0700, true);
        touch(Logger::jobLogDir($id));
        try {
            $res = Runner::run($id, false, 'manual');
        } finally {
            @unlink(Logger::jobLogDir($id));
        }
        $this->assertSame('state-init-failed', $res['reason']);
        $this->assertCount(1, $this->captured);
        $this->assertSame('alert', $this->importanceOf($this->captured[0]));
    }

    // --- a runner that died ----------------------------------------------------

    /** Leave what a runner that died mid-run leaves behind: tmpfs state, its log and the /boot in-flight record. */
    private function writeDeadRunnerState(string $id, string $trigger = 'schedule'): void
    {
        $log = Logger::openRun($id, strtotime('2026-10-20T03:00:00Z'));
        $state = [
            'pid'        => 999999,
            'running'    => true,
            'trigger'    => $trigger,
            'startedAt'  => '2026-10-20T03:00:00Z',
            'currentLog' => $log,
        ];
        RunState::write($id, $state);
        RunState::writeInflight($id, $state);
    }

    /** What survives a reboot that killed a run: only the /boot in-flight record. */
    private function writeRebootedRun(string $id): void
    {
        RunState::writeInflight($id, [
            'pid'        => 4242,
            'trigger'    => 'schedule',
            'startedAt'  => '2026-10-20T03:00:00Z',
            'currentLog' => UR_RUNTIME_BASE . '/gone-after-reboot/run-20261020T030000Z.log',
        ]);
    }

    public function testDeadRunnerIsReportedExactlyOnce(): void
    {
        $id = $this->saveJob('failure-only');
        $this->writeDeadRunnerState($id);

        $this->assertFalse(RunState::isRunning($id));
        $this->assertFalse(RunState::isRunning($id));
        $this->assertFalse(RunState::isRunning($id));

        $this->assertCount(1, $this->captured);
        $this->assertSame('alert', $this->importanceOf($this->captured[0]));
        $this->assertStringContainsString(escapeshellarg("Unraid Rsync: $id: previous run died without finishing"), $this->captured[0]);
        $this->assertStringContainsString('previous run died without finishing (pid 999999, started 2026-10-20 03:00:00+00:00)', $this->captured[0]);
        $this->assertStringContainsString('services stopped by the pre-hook may still be down', $this->captured[0]);

        $runs = History::list($id)['runs'];
        $this->assertCount(1, $runs);
        $this->assertSame(['FAILED', 'crashed', 'schedule'], [$runs[0]['state'], $runs[0]['reason'], $runs[0]['trigger']]);
        $this->assertSame('2026-10-20T03:00:00Z', $runs[0]['startedAt']);
        $this->assertSame('run-20261020T030000Z.log', $runs[0]['logRef'], 'the dead run\'s log stays reachable');
        $this->assertFileDoesNotExist(RunState::inflightPath($id));
    }

    public function testRunWritesTheInflightRecordAndRemovesItWhenItRecordsItsOutcome(): void
    {
        $id   = $this->saveJob('off');
        $seen = null;
        Rsync::$runner = function (array $argv, $onOutput) use ($id, &$seen): int {
            $seen = RunState::readInflight($id);
            return 0;
        };
        $res = Runner::run($id, true, 'schedule');

        $this->assertIsArray($seen, 'written before the transfer');
        $this->assertSame($id, $seen['jobId']);
        $this->assertSame(12345, $seen['pid']);
        $this->assertSame('schedule', $seen['trigger']);
        $this->assertTrue($seen['dryRun']);
        $this->assertSame($res['runLog'], $seen['currentLog']);
        $this->assertSame(History::list($id)['runs'][0]['startedAt'], $seen['startedAt']);
        $this->assertFileDoesNotExist(RunState::inflightPath($id));
    }

    public function testRunCutOffByARebootIsReportedOnceAndTheRecordRemoved(): void
    {
        $id = $this->saveJob('failure-only');
        $this->writeRebootedRun($id);

        $this->assertFalse(RunState::isRunning($id));
        $this->assertFalse(RunState::isRunning($id));

        $this->assertCount(1, $this->captured);
        $this->assertSame('alert', $this->importanceOf($this->captured[0]));
        $this->assertStringContainsString('previous run died without finishing (pid 4242', $this->captured[0]);
        $runs = History::list($id)['runs'];
        $this->assertCount(1, $runs);
        $this->assertSame(['crashed', '2026-10-20T03:00:00Z', ''], [$runs[0]['reason'], $runs[0]['startedAt'], $runs[0]['logRef']]);
        $this->assertFileDoesNotExist(RunState::inflightPath($id));
    }

    public function testInflightRecordIsNotReportedWhileTheLockIsHeld(): void
    {
        $id = $this->saveJob('always');
        $this->writeRebootedRun($id);
        $held = RunState::acquireLock($id);
        try {
            $this->assertFalse(RunState::isRunning($id));
            RunState::reapCrashed([$id]);
        } finally {
            RunState::releaseLock($held);
        }
        $this->assertCount(0, $this->captured);
        $this->assertFileExists(RunState::inflightPath($id));
    }

    public function testPluginStartPassReportsARunCutOffByAReboot(): void
    {
        // No tmpfs state at all, and the job id is not passed in: the record
        // on /boot is enough to find it.
        $id = $this->saveJob('always');
        $this->writeRebootedRun($id);
        $this->assertNull(RunState::read($id));

        RunState::reapCrashed([]);
        RunState::reapCrashed([$id]);

        $this->assertCount(1, $this->captured);
        $this->assertStringContainsString("Unraid Rsync: $id: previous run died without finishing", $this->captured[0]);
        $this->assertSame('crashed', History::list($id)['runs'][0]['reason']);
        $this->assertFileDoesNotExist(RunState::inflightPath($id));
    }

    public function testDeadRunnerIsNotReapedWhileTheLockIsHeld(): void
    {
        // A held lock is a runner that is starting (it reaps the state itself),
        // another detector mid-report, or a SIGKILLed runner's orphaned rsync:
        // busy either way.
        $id = $this->saveJob('always');
        $this->writeDeadRunnerState($id);
        $held = RunState::acquireLock($id);
        try {
            $this->assertTrue(RunState::isRunning($id));
            $this->assertTrue(RunState::read($id)['running'], 'left for the lock holder');
            $this->assertCount(0, $this->captured);
        } finally {
            RunState::releaseLock($held);
        }
        RunState::isRunning($id);
        $this->assertCount(1, $this->captured);
    }

    /** The runner died during a hook: the hook's own session holds the lock and Abort must reach it. */
    public function testAbortStopsAnOrphanedHookThenTheCrashIsReportedOnce(): void
    {
        $id = $this->saveJob('always');
        $this->writeDeadRunnerState($id);
        RunState::setHookPgid($id, 777);
        $held = RunState::acquireLock($id);
        $sent = [];
        RunState::$kill = static function (int $pid, int $sig) use (&$sent, &$held): bool {
            $sent[] = [$pid, $sig];
            RunState::releaseLock($held);
            return true;
        };
        RunState::$groupHoldsLock = static fn(int $pgid, string $lock): bool => $pgid === 777 && is_resource($held);
        try {
            $this->assertTrue(RunState::isRunning($id));
            $this->assertTrue(RunState::signalRun($id, 15));
            $this->assertSame([[-777, 15]], $sent, 'the hook\'s group, not the dead runner\'s');
            $this->assertCount(0, $this->captured);
        } finally {
            RunState::releaseLock($held);
        }
        $this->assertFalse(RunState::isRunning($id));
        $this->assertFalse(RunState::isRunning($id));
        $this->assertCount(1, $this->captured);
        $this->assertArrayNotHasKey('hookPgid', RunState::read($id));
    }

    public function testNextRunReportsTheDeadRunnerBeforeStarting(): void
    {
        $id = $this->saveJob('always');
        $this->writeDeadRunnerState($id, 'manual');

        $res = Runner::run($id, false, 'manual');
        $this->assertSame(Rsync::STATE_SUCCESS, $res['state']);

        $this->assertCount(2, $this->captured, 'the crash, then the run itself');
        $this->assertStringContainsString('previous run died without finishing', $this->captured[0]);
        $this->assertStringContainsString("Unraid Rsync: $id SUCCESS", $this->captured[1]);
        $this->assertSame(['SUCCESS', 'FAILED'], array_column(History::list($id)['runs'], 'state'));

        RunState::isRunning($id);
        $this->assertCount(2, $this->captured, 'nothing left to reap');
    }

    public function testDeadRunnerIsReportedUnderTheRunLock(): void
    {
        // Otherwise a replacement run could record (and prune) a newer History
        // row before the crash row lands.
        $id = $this->saveJob('always');
        $this->writeDeadRunnerState($id);
        $lockedDuringReport = null;
        Notify::$runner = function (string $command) use ($id, &$lockedDuringReport): int {
            $probe = RunState::acquireLock($id);
            $lockedDuringReport = ($probe === null);
            RunState::releaseLock($probe);
            return 0;
        };
        RunState::isRunning($id);
        $this->assertTrue($lockedDuringReport);
    }

    public function testDeadRunnerThatAlreadyRecordedItsRunIsNotReportedAgain(): void
    {
        // Died between History::append and markStopped: the run finished.
        $id = $this->saveJob('always');
        $this->writeDeadRunnerState($id);
        History::append($id, ['startedAt' => '2026-10-20T03:00:00Z', 'state' => Rsync::STATE_SUCCESS]);
        $this->assertFalse(RunState::isRunning($id));
        $this->assertCount(0, $this->captured);
        $this->assertSame(1, History::list($id)['total']);
        $this->assertFalse(RunState::read($id)['running']);
        $this->assertFileDoesNotExist(RunState::inflightPath($id));
    }

    public function testAnUnwritableLogDoesNotSwallowTheCrashReport(): void
    {
        $id = $this->saveJob('always');
        $notADir = sys_get_temp_dir() . '/ur-notalogbase-' . bin2hex(random_bytes(4));
        touch($notADir);
        Logger::$baseOverride = $notADir;
        try {
            Runner::reportCrashed(['jobId' => $id, 'pid' => 999999, 'startedAt' => '2026-10-20T03:00:00Z', 'trigger' => 'schedule']);
        } finally {
            Logger::$baseOverride = null;
            @unlink($notADir);
        }
        $this->assertCount(1, $this->captured);
        $this->assertSame('crashed', History::list($id)['runs'][0]['reason']);
    }

    /**
     * A SIGKILLed runner never reaches cleanupRuntime(), so its key, passfile
     * and known_hosts sat in tmpfs until reboot. The run state names the token;
     * reaping the dead run removes that run's files and nobody else's.
     */
    public function testReapingADeadRunRemovesItsTmpfsSecrets(): void
    {
        $id       = $this->saveJob('always');
        $prevBase = Ssh::$runtimeBase;
        Ssh::$runtimeBase = UR_RUNTIME_BASE . '/sweep-' . bin2hex(random_bytes(4));
        try {
            $creds = Credentials::defaults();
            $creds['keys'][] = ['id' => 'k-1', 'name' => 'k', 'privateKey' => "KEY\n"];
            $creds['connections'][] = ['id' => 'c-1', 'name' => 'c', 'host' => 'h', 'username' => 'u', 'authMethod' => 'KEY', 'keyId' => 'k-1'];
            $dead  = (string) Ssh::materialize($creds, 'c-1')['token'];
            $live  = (string) Ssh::materialize($creds, 'c-1')['token'];
            touch(Ssh::passFilePath($dead));
            $files = [Ssh::keyPath($dead), Ssh::knownHostsPath($dead), Ssh::passFilePath($dead)];
            foreach ($files as $f) {
                $this->assertFileExists($f);
            }
            RunState::write($id, ['pid' => 999999, 'running' => true, 'trigger' => 'schedule', 'startedAt' => '2026-10-20T03:00:00Z', 'token' => $dead]);

            $this->assertFalse(RunState::isRunning($id));

            foreach ($files as $f) {
                $this->assertFileDoesNotExist($f);
            }
            $this->assertFileExists(Ssh::keyPath($live), "another run's secrets are untouched");
            $this->assertSame('crashed', History::list($id)['runs'][0]['reason']);
        } finally {
            Ssh::cleanupRuntime($live ?? '');
            Ssh::$runtimeBase = $prevBase;
        }
    }

    public function testDeadRunnerHonoursNotifyModeOffButIsStillRecorded(): void
    {
        $id = $this->saveJob('off');
        $this->writeDeadRunnerState($id);
        RunState::isRunning($id);
        $this->assertCount(0, $this->captured);
        $this->assertSame('crashed', History::list($id)['runs'][0]['reason']);
    }

    /** @return array<string,array{0:array<string,mixed>,1:bool}> */
    public static function crashSnapshotProvider(): array
    {
        return [
            'real run with a stamp' => [['snapshot' => '2026-10-20T030000Z'], true],
            'dry run'               => [['snapshot' => '2026-10-20T030000Z', 'dryRun' => true], false],
            'no stamp (mirror)'     => [[], false],
            'not a stamp'           => [['snapshot' => '2026-10-20T03:00:00Z'], false],
        ];
    }

    /** @param array<string,mixed> $extra */
    #[DataProvider('crashSnapshotProvider')]
    public function testCrashAlertNamesTheInprogressALeftBehindRealSnapshotRun(array $extra, bool $named): void
    {
        $id = $this->saveJob('always');
        Runner::reportCrashed(['jobId' => $id, 'pid' => 999999, 'startedAt' => '2026-10-20T03:00:00Z', 'trigger' => 'schedule'] + $extra);
        $this->assertCount(1, $this->captured);
        $text = 'Snapshot 2026-10-20T030000Z may be unfinished: if 2026-10-20T030000Z.inprogress was left on the receiver, it will be reused as a link-dest by the next run.';
        $named
            ? $this->assertStringContainsString($text, $this->captured[0])
            : $this->assertStringNotContainsString('.inprogress', $this->captured[0]);
        $this->assertStringContainsString('services stopped by the pre-hook may still be down', $this->captured[0]);
    }

    public function testDeadRunnerCrashAlertTakesTheStampFromTheInflightRecord(): void
    {
        // The tmpfs state has no snapshot field; the in-flight record of the same run has.
        $id = $this->saveJob('always');
        $log = Logger::openRun($id, strtotime('2026-10-20T03:00:00Z'));
        $state = ['pid' => 999999, 'running' => true, 'trigger' => 'schedule', 'startedAt' => '2026-10-20T03:00:00Z', 'currentLog' => $log];
        RunState::write($id, $state + ['snapshot' => '2026-10-20T030000Z']);
        RunState::writeInflight($id, $state + ['snapshot' => '2026-10-20T030000Z']);
        $this->assertArrayNotHasKey('snapshot', RunState::read($id));

        $this->assertFalse(RunState::isRunning($id));
        $this->assertCount(1, $this->captured);
        $this->assertStringContainsString('if 2026-10-20T030000Z.inprogress was left on the receiver', $this->captured[0]);
    }

    public function testRebootedSnapshotRunCrashAlertNamesTheInprogress(): void
    {
        $id = $this->saveJob('always');
        RunState::writeInflight($id, ['pid' => 4242, 'trigger' => 'schedule', 'startedAt' => '2026-10-20T03:00:00Z', 'snapshot' => '2026-10-20T030000Z']);
        RunState::reapCrashed([]);
        $this->assertCount(1, $this->captured);
        $this->assertStringContainsString('if 2026-10-20T030000Z.inprogress was left on the receiver', $this->captured[0]);
    }

    // --- snapshot: "has not committed a snapshot for N runs" ------------------

    /** @param array<string,mixed> $r */
    private function snapRun(string $id, array $r): void
    {
        History::append($id, $r + ['startedAt' => '2026-10-21T03:00:00Z', 'state' => Rsync::STATE_PARTIAL, 'snapshot' => '2026-10-21T030000Z', 'committed' => false]);
    }

    public function testNotCommittedRunsCountsConsecutiveRealUncommittedRuns(): void
    {
        $id = 'j-streak-' . bin2hex(random_bytes(3));
        $this->assertSame(0, Runner::notCommittedRuns($id), 'no history');

        History::append($id, ['startedAt' => '2026-10-01T03:00:00Z', 'state' => Rsync::STATE_SUCCESS]); // mirror era
        $this->snapRun($id, []);
        $this->assertSame(1, Runner::notCommittedRuns($id), 'a mirror record ends the count');

        $this->snapRun($id, ['committed' => true, 'state' => Rsync::STATE_SUCCESS]);
        $this->assertSame(0, Runner::notCommittedRuns($id), 'a commit resets it');

        $this->snapRun($id, ['state' => Rsync::STATE_FAILED, 'snapshot' => '']);   // failed before the stamp
        $this->snapRun($id, ['dryRun' => true, 'state' => Rsync::STATE_SUCCESS, 'snapshot' => '']);
        $this->snapRun($id, ['state' => Rsync::STATE_ABORTED]);
        $this->snapRun($id, []);
        $this->assertSame(2, Runner::notCommittedRuns($id), 'dry runs and aborts neither count nor reset');
        @unlink(History::path($id));
    }

    public function testNotCommittedRunsReadsPastTheFirstHundredRecords(): void
    {
        $id = 'j-streak-' . bin2hex(random_bytes(3));
        $this->snapRun($id, []);
        for ($i = 0; $i < 150; $i++) {
            $this->snapRun($id, ['dryRun' => true, 'snapshot' => '']);
        }
        $this->snapRun($id, []);
        $this->assertSame(2, Runner::notCommittedRuns($id), 'two failures 150 dry runs apart');
        for ($i = 0; $i < 99; $i++) {
            $this->snapRun($id, []);
        }
        $this->assertSame(101, Runner::notCommittedRuns($id));
        @unlink(History::path($id));
    }

    // --- never-throws contract -----------------------------------------------

    public function testNotifyHookNeverThrowsWhenDispatchThrows(): void
    {
        Notify::$runner = function (string $command): int {
            throw new RuntimeException('boom');
        };
        Runner::notifyHook($this->job('always'), ['state' => Rsync::STATE_FAILED, 'exitCode' => 1]);
        $this->addToAssertionCount(1);
    }

    public function testNotifyHookNoOpWhenBinaryMissing(): void
    {
        Notify::$notifyPath = '/no/such/notify';
        Runner::notifyHook($this->job('always'), ['state' => Rsync::STATE_FAILED, 'exitCode' => 1]);
        $this->assertCount(0, $this->captured);
    }

    public function testFormatDuration(): void
    {
        $this->assertSame('0s', Runner::formatDuration(0));
        $this->assertSame('45s', Runner::formatDuration(45));
        $this->assertSame('2m 5s', Runner::formatDuration(125));
        $this->assertSame('1h 1m 1s', Runner::formatDuration(3661));
        $this->assertSame('0s', Runner::formatDuration(-10));
    }
}
