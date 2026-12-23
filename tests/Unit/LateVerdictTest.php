<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Unit;

use Minos\WordPress\Admin\CommentsScreen;
use Minos\WordPress\Meta;
use Minos\WordPress\Outcome;
use Minos\WordPress\Settings;
use Minos\WordPress\Submission;
use Minos\WordPress\Sweeper;
use WpStub;

/**
 * A verdict that arrives after the receive timeout, for a comment the failure mode published
 * or held meanwhile: applied, unless a person decided in between.
 */
final class LateVerdictTest extends PluginTestCase
{
    /**
     * Posts a comment and lets the timeout publish it under fail-open.
     *
     * @param string              $text     The comment.
     * @param array<string,mixed> $settings Settings over fail-open.
     * @return int The comment id.
     */
    private function autoPublished(string $text, array $settings = []): int
    {
        $this->configure($settings + ['failure_mode' => Settings::FAIL_OPEN]);
        $id = $this->post($text);
        $this->now += Settings::DEFAULT_TIMEOUT_MIN * 60;
        do_action(Sweeper::HOOK);
        self::assertSame('1', $this->field($id, 'comment_approved'));
        self::assertSame('1', $this->field($id, Meta::AUTO_PUBLISHED));
        WpStub::$events = [];
        return $id;
    }

    public function testALateBlockedVerdictHoldsTheComment(): void
    {
        // Held, not spam: the decision for a late `zablokowane`, whatever the setting.
        $id = $this->autoPublished('Komentarz, który okaże się zablokowany.', ['blocked_mode' => Settings::BLOCKED_SPAM]);

        self::assertSame(200, $this->deliver(self::verdict($id, 'zablokowane', ['kategorie' => ['nekanie']])));

        self::assertSame('0', $this->field($id, 'comment_approved'));
        self::assertSame('zablokowane', $this->field($id, Meta::STATUS));
        self::assertSame('nekanie', $this->field($id, Meta::CATEGORIES));
        self::assertNull($this->field($id, Meta::AUTO_PUBLISHED));
        self::assertSame([[$id]], array_column(self::events(Outcome::HOOK_NOTIFY), 'args'), 'the moderator is told');

        $changes = WpStub::$statusChanges;
        $this->deliver(self::verdict($id, 'bezpieczne'));
        self::assertSame($changes, WpStub::$statusChanges, 'a repeat or a second verdict changes nothing');
    }

    public function testALateCensoredVerdictFollowsTheSetting(): void
    {
        $masked = $this->autoPublished('no to jest głupi pomysł', ['censored_mode' => Settings::CENSORED_PUBLISH]);
        $this->deliver(self::verdict($masked, 'ocenzurowane', ['ocenzurowany' => 'no to jest █████ pomysł']));
        self::assertSame('1', $this->field($masked, 'comment_approved'));
        self::assertSame('no to jest █████ pomysł', $this->field($masked, 'comment_content'));
        self::assertSame('no to jest głupi pomysł', $this->field($masked, Meta::ORIGINAL));

        $held = $this->autoPublished('no to jest głupi pomysł', ['censored_mode' => Settings::HOLD]);
        $this->deliver(self::verdict($held, 'ocenzurowane', ['ocenzurowany' => 'no to jest █████ pomysł']));
        self::assertSame('0', $this->field($held, 'comment_approved'));
        self::assertSame('no to jest głupi pomysł', $this->field($held, 'comment_content'));

        $refused = $this->autoPublished('no to jest głupi pomysł', ['censored_mode' => Settings::CENSORED_PUBLISH]);
        $tooLong = str_repeat("'", 11000) . '█';
        $this->deliver(self::verdict($refused, 'ocenzurowane', ['ocenzurowany' => $tooLong]));
        self::assertSame('0', $this->field($refused, 'comment_approved'), 'a masked text that does not fit unpublishes');
        self::assertSame('no to jest głupi pomysł', $this->field($refused, 'comment_content'));
        self::assertSame($tooLong, $this->field($refused, Meta::MASKED), 'kept for the moderator');

        $short = $this->autoPublished('no to jest głupi pomysł', ['censored_mode' => Settings::CENSORED_PUBLISH]);
        $this->deliver(self::verdict($short, 'ocenzurowane', ['ocenzurowany' => 'no to jest ████ pomysł']));
        self::assertSame('0', $this->field($short, 'comment_approved'), 'a mask one character short unpublishes');
        self::assertSame('no to jest ████ pomysł', $this->field($short, Meta::MASKED));
    }

    /**
     * Shared rule A7: a fail-open publication with the support cue is never taken off the
     * page by the plugin. A late verdict that would hold it leaves it published until a
     * person decides; the verdict, the cue and an unpublished mask are recorded for the
     * moderator.
     */
    public function testALateVerdictWithTheSupportCueLeavesThePublicationInPlace(): void
    {
        $blocked = $this->autoPublished('Komentarz testowy z sygnałem wsparcia, zablokowany później.',
            ['blocked_mode' => Settings::BLOCKED_SPAM]);
        $changes = WpStub::$statusChanges;

        self::assertSame(200, $this->deliver(self::verdict($blocked, 'zablokowane',
            ['kategorie' => ['samookaleczenie'], 'wsparcie' => true])));

        self::assertSame(['1', 'zablokowane', '1'], [$this->field($blocked, 'comment_approved'),
            $this->field($blocked, Meta::STATUS), $this->field($blocked, Meta::SUPPORT)]);
        self::assertSame($changes, WpStub::$statusChanges, 'neither held nor marked as spam');
        self::assertNull($this->field($blocked, Meta::AUTO_PUBLISHED), 'settled: a repeat changes nothing');
        self::assertSame([], self::events(Outcome::HOOK_NOTIFY));

        $censored = $this->autoPublished('no to jest głupi pomysł', ['censored_mode' => Settings::HOLD]);
        $changes = WpStub::$statusChanges;
        $this->deliver(self::verdict($censored, 'ocenzurowane',
            ['ocenzurowany' => 'no to jest █████ pomysł', 'wsparcie' => true]));
        self::assertSame(['1', 'no to jest głupi pomysł', 'no to jest █████ pomysł'], [$this->field($censored, 'comment_approved'),
            $this->field($censored, 'comment_content'), $this->field($censored, Meta::MASKED)]);
        self::assertSame($changes, WpStub::$statusChanges);
    }

    public function testALateSafeOrUnassessedVerdictLeavesItPublished(): void
    {
        $safe = $this->autoPublished('Komentarz, który okaże się bezpieczny.');
        $this->deliver(self::verdict($safe, 'bezpieczne'));
        self::assertSame('1', $this->field($safe, 'comment_approved'));
        self::assertSame('bezpieczne', $this->field($safe, Meta::STATUS));
        self::assertNull($this->field($safe, Meta::AUTO_PUBLISHED));

        $unassessed = $this->autoPublished('Komentarz, którego brama nie oceni.');
        $this->deliver(['id' => 'wp:' . $unassessed, 'status' => 'nieocenione']);
        self::assertSame('1', $this->field($unassessed, 'comment_approved'));
        self::assertSame(Meta::UNASSESSED, $this->field($unassessed, Meta::STATUS));
    }

    public function testAPersonsDecisionAfterThePublicationStands(): void
    {
        $unapproved = $this->autoPublished('Moderator cofnął publikację i zatwierdził ponownie.');
        wp_set_comment_status($unapproved, 'hold');
        wp_set_comment_status($unapproved, 'approve');
        $trashed = $this->autoPublished('Moderator przeniósł do kosza.');
        wp_set_comment_status($trashed, 'trash');
        $changes = WpStub::$statusChanges;

        $this->deliver(self::verdict($unapproved, 'zablokowane'));
        $this->deliver(self::verdict($trashed, 'zablokowane'));

        self::assertSame($changes, WpStub::$statusChanges);
        self::assertSame('1', $this->field($unapproved, 'comment_approved'));
        self::assertSame('trash', $this->field($trashed, 'comment_approved'));
        // An edit is not a decision on a comment that was never assessed: RevisionTest.
    }

    /**
     * Shared rule A6: a late verdict for a comment the failure mode held applies as if it had
     * come in time, once.
     *
     * @dataProvider lateVerdicts
     *
     * @param array<string,mixed> $settings Settings over fail-closed.
     * @param array<string,mixed> $extra    Payload fields.
     */
    public function testALateVerdictAppliesToACommentTheFailureModeHeld(array $settings, string $qualification, array $extra, string $approved, string $content): void
    {
        $id = $this->timedOutHeld('no to jest głupi pomysł', $settings);
        self::assertStringContainsString('spóźniony werdykt zostanie zastosowany', $this->column($id));

        self::assertSame(200, $this->deliver(self::verdict($id, $qualification, $extra + ['kategorie' => ['nekanie']])));

        self::assertSame([$approved, $content, $qualification, 'nekanie'], [$this->field($id, 'comment_approved'),
            $this->field($id, 'comment_content'), $this->field($id, Meta::STATUS), $this->field($id, Meta::CATEGORIES)]);
        self::assertNull($this->field($id, Meta::AUTO_HELD));
        self::assertNull($this->field($id, Meta::AUTO_PUBLISHED));
        self::assertStringNotContainsString('spóźniony werdykt', $this->column($id));
        self::assertSame([], self::events(Outcome::HOOK_NOTIFY), 'the moderator was told when the failure mode held it');

        $changes = WpStub::$statusChanges;
        $this->deliver(self::verdict($id, $qualification === 'bezpieczne' ? 'zablokowane' : 'bezpieczne'));
        self::assertSame($changes, WpStub::$statusChanges, 'a repeat or a second verdict changes nothing');
        self::assertSame($qualification, $this->field($id, Meta::STATUS));
    }

    /** @return array<string,array{0:array<string,mixed>,1:string,2:array<string,mixed>,3:string,4:string}> */
    public static function lateVerdicts(): array
    {
        $text = 'no to jest głupi pomysł';
        $masked = 'no to jest █████ pomysł';
        return [
            'safe'                 => [[], 'bezpieczne', [], '1', $text],
            'blocked, held'        => [['blocked_mode' => Settings::HOLD], 'zablokowane', [], '0', $text],
            'blocked, spam'        => [['blocked_mode' => Settings::BLOCKED_SPAM], 'zablokowane', [], 'spam', $text],
            'censored, published'  => [['censored_mode' => Settings::CENSORED_PUBLISH], 'ocenzurowane', ['ocenzurowany' => $masked], '1', $masked],
            'censored, held'       => [['censored_mode' => Settings::HOLD], 'ocenzurowane', ['ocenzurowany' => $masked], '0', $text],
        ];
    }

    /** Under fail-open the failure mode holds what WordPress itself would hold, and so does a late verdict. */
    public function testALateSafeVerdictPublishesNothingWordPressItselfHeld(): void
    {
        $this->configure(['failure_mode' => Settings::FAIL_OPEN]);
        $id = $this->post('Komentarz wstrzymany przez samego WordPressa.', 0);
        $this->now += Settings::DEFAULT_TIMEOUT_MIN * 60;
        do_action(Sweeper::HOOK);
        self::assertSame('1', $this->field($id, Meta::AUTO_HELD), 'the scenario');
        WpStub::$events = [];

        self::assertSame(200, $this->deliver(self::verdict($id, 'bezpieczne')));

        self::assertSame(['0', 'bezpieczne'], [$this->field($id, 'comment_approved'), $this->field($id, Meta::STATUS)]);
        self::assertSame([], self::events(Outcome::HOOK_NOTIFY), 'told once');
    }

    /**
     * A late verdict that decides nothing leaves the comment as the failure mode left it, also
     * when the administrator switched to fail-open since: `nieocenione`, and `bezpieczne` on a
     * comment assessed on its beginning only (shared rule S4a).
     */
    public function testALateVerdictThatDecidesNothingAppliesNoSecondFailureMode(): void
    {
        $unassessed = $this->timedOutHeld('Komentarz, którego brama nie oceni.');
        $cut = $this->timedOutHeld(str_repeat('długi tekst ', 300));
        self::assertSame('1', $this->field($cut, Meta::CUT), 'the scenario');
        $this->configure(['failure_mode' => Settings::FAIL_OPEN]);
        $changes = WpStub::$statusChanges;

        self::assertSame(200, $this->deliver(['id' => 'wp:' . $unassessed, 'status' => 'nieocenione']));
        self::assertSame(200, $this->deliver(self::verdict($cut, 'bezpieczne')));

        self::assertSame($changes, WpStub::$statusChanges);
        self::assertSame([Meta::UNASSESSED, 'bezpieczne'], [$this->field($unassessed, Meta::STATUS), $this->field($cut, Meta::STATUS)]);
        self::assertSame([], self::events(Outcome::HOOK_NOTIFY));
    }

    /**
     * A moderator's decision stands against a late verdict, whichever way the comment is held
     * again: approved and held, or restored from the trash or from spam.
     *
     * @dataProvider decisionsThatEndHeld
     *
     * @param array<int,string> $changes The moderator's status changes.
     */
    public function testAModeratorsHoldStandsAgainstALateVerdict(array $changes, bool $whileWaiting): void
    {
        $this->configure(['failure_mode' => Settings::FAIL_CLOSED]);
        $id = $this->post('Komentarz, o którym zdecydował moderator.');
        $decide = static function () use ($id, $changes): void {
            foreach ($changes as $status) {
                self::assertTrue(wp_set_comment_status($id, $status));
            }
        };
        if ($whileWaiting) {
            $decide();
        }
        $this->now += Settings::DEFAULT_TIMEOUT_MIN * 60;
        do_action(Sweeper::HOOK);
        if (!$whileWaiting) {
            $decide();
        }
        self::assertSame(['0', null], [$this->field($id, 'comment_approved'), $this->field($id, Meta::AUTO_HELD)]);
        $before = WpStub::$statusChanges;

        self::assertSame(200, $this->deliver(self::verdict($id, 'bezpieczne')));

        self::assertSame($before, WpStub::$statusChanges);
        self::assertSame(['0', Meta::UNASSESSED], [$this->field($id, 'comment_approved'), $this->field($id, Meta::STATUS)]);
    }

    /** @return array<string,array{0:array<int,string>,1:bool}> */
    public static function decisionsThatEndHeld(): array
    {
        $cases = [];
        foreach (['approved and held' => 'approve', 'restored from the trash' => 'trash', 'restored from spam' => 'spam'] as $name => $first) {
            $cases[$name . ' after the timeout'] = [[$first, 'hold'], false];
            $cases[$name . ' while it waited'] = [[$first, 'hold'], true];
        }
        return $cases;
    }

    /** The same while the comment still waits: a verdict in time does not undo the hold either. */
    public function testAModeratorsHoldStandsAgainstAVerdictInTime(): void
    {
        $this->configure();
        $id = $this->post('Komentarz zatwierdzony i wstrzymany z powrotem.');
        wp_set_comment_status($id, 'approve');
        wp_set_comment_status($id, 'hold');

        self::assertSame(200, $this->deliver(self::verdict($id, 'bezpieczne')));

        self::assertSame(['0', Meta::UNASSESSED], [$this->field($id, 'comment_approved'), $this->field($id, Meta::STATUS)]);
        self::assertNull($this->field($id, Meta::WAITING));
    }

    /** Edited, approved and held in one process: the last hold is the moderator's. */
    public function testAModeratorsHoldAfterAnEditInTheSameProcessStands(): void
    {
        $id = $this->autoPublished('Komentarz opublikowany bez werdyktu.');
        wp_update_comment(['comment_ID' => $id, 'comment_content' => 'Tekst poprawiony przez moderatora.']);
        self::assertSame(['0', Meta::PENDING], [$this->field($id, 'comment_approved'), $this->field($id, Meta::STATUS)],
            'the scenario: the plugin held it for its new text');
        self::assertTrue(wp_set_comment_status($id, 'approve'));
        self::assertTrue(wp_set_comment_status($id, 'hold'));

        self::assertSame(200, $this->deliver(['id' => "wp:{$id}.1"] + self::verdict($id, 'bezpieczne')));

        self::assertSame(['0', Meta::UNASSESSED], [$this->field($id, 'comment_approved'), $this->field($id, Meta::STATUS)]);
    }

    /**
     * @return array<string,array{0:mixed,1:bool,2:string}> What a REST update asks for, whether
     *     the comment still waits, and whether a verdict publishes it.
     */
    public static function restUpdates(): array
    {
        return [
            'hold, held by the timeout' => ['hold', false, '0'],
            'hold, still waiting'       => ['hold', true, '0'],
            'its other name'            => ['0', true, '0'],
            'no status'                 => [null, true, '1'],
            'no status, after the timeout' => [null, false, '1'],
        ];
    }

    /**
     * WordPress announces no change of status for a hold of a comment that is held already;
     * the REST API's own action still carries what the moderator asked for.
     *
     * @dataProvider restUpdates
     * @param mixed $status
     */
    public function testAHoldAskedForOverTheRestApiStands($status, bool $waiting, string $approved): void
    {
        if ($waiting) {
            $this->configure();
            $id = $this->post('Komentarz, który czeka.');
        } else {
            $id = $this->timedOutHeld('Komentarz wstrzymany po czasie.');
        }
        $request = new \WP_REST_Request('PUT', '/wp/v2/comments/' . $id);
        $request->set_param('status', $status);
        do_action('rest_insert_comment', get_comment($id), $request, false);

        self::assertSame(200, $this->deliver(self::verdict($id, 'bezpieczne')));

        self::assertSame($approved, $this->field($id, 'comment_approved'));
    }

    /** One a moderator approved, trashed or marked as spam after the timeout keeps that. */
    public function testAModeratorsDecisionAfterAFailClosedTimeoutStands(): void
    {
        foreach (['approve' => '1', 'trash' => 'trash', 'spam' => 'spam'] as $status => $approved) {
            $id = $this->timedOutHeld('Komentarz rozstrzygnięty przez moderatora: ' . $status . '.');
            self::assertTrue(wp_set_comment_status($id, $status));
            $changes = WpStub::$statusChanges;

            self::assertSame(200, $this->deliver(self::verdict($id, $status === 'approve' ? 'zablokowane' : 'bezpieczne')));

            self::assertSame($changes, WpStub::$statusChanges, $status);
            self::assertSame([$approved, Meta::UNASSESSED], [$this->field($id, 'comment_approved'), $this->field($id, Meta::STATUS)]);
        }
    }

    /** Edited after the timeout: the next revision waits, and the old text's verdict changes nothing. */
    public function testALateVerdictForATextEditedAfterTheTimeoutChangesNothing(): void
    {
        $id = $this->timedOutHeld('Komentarz przed poprawką.');
        wp_update_comment(['comment_ID' => $id, 'comment_content' => 'Komentarz po poprawce.']);
        self::assertNull($this->field($id, Meta::AUTO_HELD));

        self::assertSame(200, $this->deliver(self::verdict($id, 'bezpieczne')));

        self::assertSame(['0', Meta::PENDING, '1'], [$this->field($id, 'comment_approved'), $this->field($id, Meta::STATUS),
            $this->field($id, Meta::REVISION)]);
    }

    /**
     * Posts a comment and lets the timeout give it the failure mode under fail-closed:
     * held, settled as `nieocenione`.
     *
     * @param string              $text     The comment.
     * @param array<string,mixed> $settings Settings over fail-closed.
     * @return int The comment id.
     */
    private function timedOutHeld(string $text, array $settings = []): int
    {
        $this->configure($settings + ['failure_mode' => Settings::FAIL_CLOSED]);
        $id = $this->post($text);
        $this->now += Settings::DEFAULT_TIMEOUT_MIN * 60;
        do_action(Sweeper::HOOK);
        self::assertSame(['0', Meta::UNASSESSED], [$this->field($id, 'comment_approved'), $this->field($id, Meta::STATUS)]);
        WpStub::$events = [];
        return $id;
    }

    /**
     * Shared rule A7, decided by the owner (2026-11-01): a late verdict with `wsparcie` for a
     * comment a moderator already approved is still a signal for the moderators, with the
     * note that it came after the decision; the comment's status and everything else of
     * the verdict stay as they were. A repeated delivery adds nothing; a late verdict
     * without `wsparcie` signals nothing.
     */
    public function testALateSupportCueAfterAModeratorsApprovalIsASignalAndNothingElse(): void
    {
        $cue = ['kategorie' => ['samookaleczenie'], 'wsparcie' => true];
        $support = $this->timedOutHeld('Komentarz testowy zatwierdzony przed werdyktem.', ['blocked_mode' => Settings::BLOCKED_SPAM]);
        $plain = $this->post('Drugi komentarz testowy zatwierdzony przed werdyktem.');
        $this->now += Settings::DEFAULT_TIMEOUT_MIN * 60;
        do_action(Sweeper::HOOK);
        WpStub::$events = [];
        self::assertTrue(wp_set_comment_status($support, 'approve'));
        self::assertTrue(wp_set_comment_status($plain, 'approve'));
        $changes = WpStub::$statusChanges;

        self::assertSame(200, $this->deliver(self::verdict($support, 'zablokowane', $cue)));
        self::assertSame(200, $this->deliver(self::verdict($plain, 'zablokowane', ['kategorie' => ['nekanie']])));

        self::assertSame($changes, WpStub::$statusChanges, 'neither held nor marked as spam: the approval stands');
        self::assertSame(['1', Meta::UNASSESSED, null], [$this->field($support, 'comment_approved'),
            $this->field($support, Meta::STATUS), $this->field($support, Meta::CATEGORIES)], 'the rest of the verdict is not applied');
        self::assertSame(['1', '1'], [$this->field($support, Meta::SUPPORT), $this->field($support, Meta::SUPPORT_AFTER_DECISION)]);
        $column = $this->column($support);
        self::assertStringContainsString(CommentsScreen::supportAdvice(), $column);
        self::assertStringContainsString(CommentsScreen::supportAfterDecisionNote(), $column);
        self::assertSame(1, $this->plugin->wp->supportFlagsSince($this->now - CommentsScreen::SUPPORT_WINDOW_S),
            'one comment in the comments screen\'s notice');
        self::assertSame([], self::events(Outcome::HOOK_NOTIFY), 'WordPress mails the moderators only about a held comment');

        self::assertSame([null, null], [$this->field($plain, Meta::SUPPORT), $this->field($plain, Meta::SUPPORT_AFTER_DECISION)],
            'without wsparcie no signal');
        self::assertStringNotContainsString(CommentsScreen::supportAdvice(), $this->column($plain));

        // The gateway delivers again, later in its window.
        $this->now += 11 * 60;
        self::assertSame(200, $this->deliver(self::verdict($support, 'zablokowane', $cue)));
        self::assertSame($changes, WpStub::$statusChanges);
        self::assertSame(1, $this->plugin->wp->supportFlagsSince($this->now - CommentsScreen::SUPPORT_WINDOW_S));
        self::assertSame([], self::events(Outcome::HOOK_NOTIFY));
    }

    /**
     * Shared rules A6 and A7: a late `zablokowane` with `wsparcie` for a comment the failure
     * mode held keeps it held, never spam, and the moderator gets one more e-mail, because the
     * first one did not have the cue.
     */
    public function testALateSupportCueForAHeldCommentMailsTheModeratorOnce(): void
    {
        $id = $this->timedOutHeld('Komentarz testowy wstrzymany po czasie oczekiwania.', ['blocked_mode' => Settings::BLOCKED_SPAM]);
        $changes = WpStub::$statusChanges;

        self::assertSame(200, $this->deliver(self::verdict($id, 'zablokowane', ['wsparcie' => true])));

        self::assertSame(['0', 'zablokowane', '1', null], [$this->field($id, 'comment_approved'), $this->field($id, Meta::STATUS),
            $this->field($id, Meta::SUPPORT), $this->field($id, Meta::SUPPORT_AFTER_DECISION)]);
        self::assertSame($changes, WpStub::$statusChanges);
        self::assertSame([[$id]], array_column(self::events(Outcome::HOOK_NOTIFY), 'args'), 'the moderator is told');

        // WP-Cron ran the e-mail; the gateway delivers the same verdict again.
        WpStub::$events = [];
        $this->now += 11 * 60;
        self::assertSame(200, $this->deliver(self::verdict($id, 'zablokowane', ['wsparcie' => true])));
        self::assertSame([], self::events(Outcome::HOOK_NOTIFY), 'one signal, not two');
    }

    /**
     * Shared rule A7 after the other decisions a person makes: a moderator who trashed a
     * fail-open publication, and one who approved a comment while it still waited for its
     * verdict. Each keeps its status and gets the cue with the note.
     */
    public function testALateSupportCueAfterOtherDecisionsIsASignal(): void
    {
        $cue = ['kategorie' => ['samookaleczenie'], 'wsparcie' => true];
        $trashed = $this->autoPublished('Komentarz testowy przeniesiony do kosza.', ['blocked_mode' => Settings::BLOCKED_SPAM]);
        self::assertTrue(wp_set_comment_status($trashed, 'trash'));
        $this->configure(['failure_mode' => Settings::FAIL_CLOSED]);
        $approved = $this->post('Komentarz testowy zatwierdzony, gdy czekał na werdykt.');
        self::assertTrue(wp_set_comment_status($approved, 'approve'));
        $changes = WpStub::$statusChanges;

        self::assertSame(200, $this->deliver(self::verdict($trashed, 'zablokowane', $cue)));
        self::assertSame(200, $this->deliver(self::verdict($approved, 'zablokowane', $cue)));

        self::assertSame($changes, WpStub::$statusChanges);
        self::assertSame(['trash', '1'], [$this->field($trashed, 'comment_approved'), $this->field($approved, 'comment_approved')]);
        foreach ([$trashed, $approved] as $id) {
            self::assertSame(['1', '1'], [$this->field($id, Meta::SUPPORT), $this->field($id, Meta::SUPPORT_AFTER_DECISION)]);
        }
        self::assertSame('zablokowane', $this->field($approved, Meta::STATUS), 'in time: the verdict is recorded, as before');
        self::assertSame([], self::events(Outcome::HOOK_NOTIFY));
    }

    /**
     * Shared rule A7 for a superseded text: the author edited the comment while it waited,
     * so the verdict on the first text applies nothing, but its cue is recorded. The next
     * revision's verdict then treats the comment as one with the cue: `zablokowane` holds
     * it under "mark as spam" too.
     */
    public function testTheSupportCueOfASupersededTextIsRecordedAndKeptForTheNextVerdict(): void
    {
        $this->configure(['blocked_mode' => Settings::BLOCKED_SPAM]);
        $id = $this->post('Pierwsza wersja komentarza testowego.');
        wp_update_comment(['comment_ID' => $id, 'comment_content' => 'Druga wersja komentarza testowego.']);
        self::assertSame(['1', Meta::PENDING], [$this->field($id, Meta::REVISION), $this->field($id, Meta::STATUS)]);
        $changes = WpStub::$statusChanges;
        WpStub::$events = [];

        self::assertSame(200, $this->deliver(self::verdict($id, 'zablokowane', ['wsparcie' => true])));

        self::assertSame($changes, WpStub::$statusChanges);
        self::assertSame([Meta::PENDING, '1', '1'], [$this->field($id, Meta::STATUS), $this->field($id, Meta::SUPPORT),
            $this->field($id, Meta::SUPPORT_AFTER_DECISION)]);
        self::assertSame([], self::events(Outcome::HOOK_NOTIFY), 'the e-mail follows the next verdict');

        $next = self::verdict($id, 'zablokowane');
        $next['id'] = Submission::itemId($id, 1);
        self::assertSame(200, $this->deliver($next));
        self::assertSame(['0', 'zablokowane'], [$this->field($id, 'comment_approved'), $this->field($id, Meta::STATUS)],
            'held for a person, never marked as spam');
        self::assertSame([[$id]], array_column(self::events(Outcome::HOOK_NOTIFY), 'args'));
    }

    /**
     * Shared rule A7, kept on purpose: the cue of an earlier revision is about the person,
     * so it still counts when the next revision's late verdict comes without it. Under
     * fail-open a late `zablokowane` for that revision leaves the publication in place
     * (recorded, never held nor marked as spam), and a person decides.
     */
    public function testTheSupportCueOfAnEarlierRevisionKeepsALaterFailOpenPublicationPublished(): void
    {
        $this->configure(['failure_mode' => Settings::FAIL_OPEN, 'blocked_mode' => Settings::BLOCKED_SPAM]);
        $id = $this->post('Pierwsza wersja komentarza testowego z sygnałem.');
        wp_update_comment(['comment_ID' => $id, 'comment_content' => 'Druga wersja komentarza testowego z sygnałem.']);
        self::assertSame(200, $this->deliver(self::verdict($id, 'bezpieczne', ['wsparcie' => true])));
        self::assertSame(['1', Meta::PENDING, '1'], [$this->field($id, Meta::REVISION), $this->field($id, Meta::STATUS),
            $this->field($id, Meta::SUPPORT)], 'the first text\'s cue is recorded, the second text waits');
        $this->now += Settings::DEFAULT_TIMEOUT_MIN * 60;
        do_action(Sweeper::HOOK);
        self::assertSame(['1', '1'], [$this->field($id, 'comment_approved'), $this->field($id, Meta::AUTO_PUBLISHED)]);
        $changes = WpStub::$statusChanges;
        WpStub::$events = [];

        $late = self::verdict($id, 'zablokowane', ['kategorie' => ['nekanie']]);
        $late['id'] = Submission::itemId($id, 1);
        self::assertSame(200, $this->deliver($late));

        self::assertSame(['1', 'zablokowane', 'nekanie'], [$this->field($id, 'comment_approved'),
            $this->field($id, Meta::STATUS), $this->field($id, Meta::CATEGORIES)], 'recorded, and still published');
        self::assertSame($changes, WpStub::$statusChanges, 'neither held nor marked as spam');
        self::assertNull($this->field($id, Meta::AUTO_PUBLISHED), 'settled: a repeat changes nothing');
        self::assertSame([], self::events(Outcome::HOOK_NOTIFY));
    }

    /**
     * The same for a text changed without `edit_comment` (another plugin's direct write):
     * the receiver sends the next revision instead of applying the verdict, and records
     * its cue. A comment a person approved meanwhile keeps its status too.
     */
    public function testTheSupportCueOfATextChangedOnTheQuietIsRecorded(): void
    {
        $this->configure();
        $waiting = $this->post('Komentarz testowy podmieniony przez inną wtyczkę.');
        $approved = $this->post('Komentarz testowy podmieniony i zatwierdzony.');
        WpStub::$comments[$waiting]['comment_content'] = 'Podmieniona treść testowa.';
        WpStub::$comments[$approved]['comment_content'] = 'Druga podmieniona treść testowa.';
        self::assertTrue(wp_set_comment_status($approved, 'approve'));
        $changes = WpStub::$statusChanges;

        self::assertSame(200, $this->deliver(self::verdict($waiting, 'zablokowane', ['wsparcie' => true])));
        self::assertSame(200, $this->deliver(self::verdict($approved, 'zablokowane', ['wsparcie' => true])));

        self::assertSame($changes, WpStub::$statusChanges);
        self::assertSame([Meta::PENDING, '1'], [$this->field($waiting, Meta::STATUS), $this->field($waiting, Meta::REVISION)],
            'the next revision waits');
        self::assertSame([Meta::UNASSESSED, '1'], [$this->field($approved, Meta::STATUS), $this->field($approved, 'comment_approved')]);
        foreach ([$waiting, $approved] as $id) {
            self::assertSame(['1', '1'], [$this->field($id, Meta::SUPPORT), $this->field($id, Meta::SUPPORT_AFTER_DECISION)]);
        }
    }

    /**
     * A verdict for a revision the comment never reached, and one for a comment the plugin
     * never sent, record nothing.
     */
    public function testALateSupportCueForNoRevisionOrNoCommentRecordsNothing(): void
    {
        $id = $this->timedOutHeld('Komentarz testowy bez kolejnych wersji.');
        $ahead = self::verdict($id, 'zablokowane', ['wsparcie' => true]);
        $ahead['id'] = Submission::itemId($id, 3);
        self::assertSame(200, $this->deliver($ahead));
        self::assertSame(200, $this->deliver(self::verdict($id + 1000, 'zablokowane', ['wsparcie' => true])));

        self::assertSame([null, null], [$this->field($id, Meta::SUPPORT), $this->field($id, Meta::SUPPORT_AFTER_DECISION)]);
        self::assertSame([], WpStub::$meta[$id + 1000] ?? [], 'nothing about a comment that does not exist');
        self::assertSame([], self::events(Outcome::HOOK_NOTIFY));
    }

    /**
     * What the "Minos" column shows for a comment.
     *
     * @param int $id The comment.
     * @return string The column's HTML.
     */
    private function column(int $id): string
    {
        ob_start();
        (new CommentsScreen($this->plugin->wp, $this->plugin->settings, $this->plugin->log))
            ->renderColumn(CommentsScreen::COLUMN, $id);
        return (string)ob_get_clean();
    }
}
