<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Unit;

use Minos\WordPress\Log;
use Minos\WordPress\Meta;
use Minos\WordPress\Settings;
use Minos\WordPress\Sweeper;
use WpStub;

/**
 * Shared rules R1, R2, R3 (what is kept) and R5: which decisions of which people become a
 * report, what it carries, and that each does once.
 */
final class ReportDecisionTest extends ReportTestCase
{
    public function testAModeratorRestoringABlockedCommentIsReportedWithTheVerdictsLabels(): void
    {
        $this->configure(['profile' => 'forum_teen']);
        $id = $this->assessed('zablokowane', 'Komentarz testowy.', ['kategorie' => ['spam', 'nekanie']]);
        // The administrator changes the profile after the verdict was given.
        $this->save(['profile' => 'forum_adult']);

        wp_set_comment_status($id, 'approve');

        self::assertCount(1, $this->waiting());
        $report = $this->waiting()[0];
        self::assertSame(['wp:' . $id, '3f0c9a41d2b7e8c5', 'zablokowane', 'nekanie', 'bezpieczne', 'forum_teen', ''],
            [$report['item'], $report['wersja'], $report['from'], $report['category'], $report['to'],
                $report['profile'], $report['text']]);
        self::assertSame([], WpStub::$requests, 'nothing is sent in the moderator\'s request');
    }

    /**
     * @return array<string,array{0:string,1:string}> A verdict that lets a comment through, and
     *     how a moderator takes it away.
     */
    public static function hidings(): array
    {
        return [
            'taken off the page'       => ['bezpieczne', 'hold'],
            'marked as spam'           => ['bezpieczne', 'spam'],
            'moved to trash'           => ['bezpieczne', 'trash'],
            'a masked one, to trash'   => ['ocenzurowane', 'trash'],
            'deleted without the trash' => ['bezpieczne', 'delete'],
        ];
    }

    /**
     * @dataProvider hidings
     */
    public function testAModeratorHidingACommentTheGatewayLetThroughIsReported(string $verdict, string $how): void
    {
        $this->configure();
        $id = $this->assessed($verdict, 'zwykły komentarz', $verdict === 'ocenzurowane'
            ? ['ocenzurowany' => '██████ komentarz', 'kategorie' => ['wulgaryzmy']] : []);
        self::assertSame('1', $this->field($id, 'comment_approved'));

        $how === 'delete' ? wp_delete_comment($id, true) : wp_set_comment_status($id, $how);

        self::assertSame([[$verdict, 'zablokowane']], array_map(static function (array $report): array {
            return [$report['from'], $report['to']];
        }, $this->waiting()));
    }

    /**
     * @return array<string,array{0:callable}> What gives the plugin no verdict.
     */
    public static function noVerdicts(): array
    {
        return [
            'nieocenione'       => [static function (self $test, int $id): void {
                $test->deliver(['id' => 'wp:' . $id, 'status' => 'nieocenione']);
            }],
            'a time-out'        => [static function (self $test, int $id): void {
                $test->now += Settings::DEFAULT_TIMEOUT_MIN * 60;
                do_action(Sweeper::HOOK);
            }],
            'still waiting'     => [static function (): void {
            }],
        ];
    }

    /**
     * @dataProvider noVerdicts
     */
    public function testACommentWithoutAVerdictIsNeverReported(callable $outcome): void
    {
        $this->configure();
        $id = $this->post('Komentarz bez werdyktu.');
        $outcome($this, $id);
        WpStub::$currentUser = self::MODERATOR;

        wp_set_comment_status($id, 'approve');
        wp_set_comment_status($id, 'trash');

        self::assertSame([], $this->waiting());
    }

    public function testThePluginsOwnDecisionsAreNeverReportedEvenInAModeratorsRequest(): void
    {
        $this->configure(['failure_mode' => Settings::FAIL_OPEN, 'blocked_mode' => Settings::BLOCKED_SPAM]);
        $late = $this->post('Komentarz opublikowany bez werdyktu.');
        $spam = $this->post('Komentarz, który wtyczka oznaczy jako spam.');
        $this->now += Settings::DEFAULT_TIMEOUT_MIN * 60;
        WpStub::$currentUser = self::MODERATOR;
        $this->deliver(self::verdict($spam, 'zablokowane'));
        do_action(Sweeper::HOOK);
        $this->deliver(self::verdict($late, 'zablokowane'));

        self::assertSame(['0', 'spam'], [$this->field($late, 'comment_approved'), $this->field($spam, 'comment_approved')],
            'the scenario: the plugin held one and marked the other');
        self::assertSame([], $this->waiting());
    }

    /**
     * The plugin's own status change on a comment that already has a verdict, in a moderator's
     * request: a status another plugin puts back while the verdict is being applied.
     */
    public function testThePluginsOwnChangeOfACommentWithAVerdictIsNotReported(): void
    {
        $this->configure(['blocked_mode' => Settings::BLOCKED_SPAM]);
        $id = $this->post('Komentarz testowy.');
        WpStub::$currentUser = self::MODERATOR;
        $seen = [];
        // Before the plugin hears of the change: another plugin's hook settles the comment.
        array_unshift(WpStub::$hooks['transition_comment_status'], [function ($new) use ($id, &$seen): void {
            WpStub::$meta[$id][Meta::STATUS] = 'bezpieczne';
            $seen[] = [$new, $this->plugin->outcome->writing()];
        }, 1, 1]);

        $this->deliver(self::verdict($id, 'zablokowane'));

        self::assertSame([['spam', true]], $seen, 'the scenario: the plugin itself changed the status');
        self::assertSame([], $this->waiting());
    }

    /** Shared rule R5: the decision queued again changes nothing about a report on its way. */
    public function testADecisionQueuedAgainLeavesItsReportAsItIs(): void
    {
        $this->configure();
        $id = $this->restored();
        $name = array_keys($this->plugin->reports->reports())[0];
        WpStub::$options[$name]['started'] = $this->now;
        unset(WpStub::$meta[$id][Meta::REPORTED], WpStub::$meta[$id][Meta::MODERATOR_LABEL]);
        WpStub::$comments[$id]['comment_approved'] = '0';

        wp_set_comment_status($id, 'approve');

        self::assertCount(1, $this->waiting());
        self::assertSame($this->now, $this->waiting()[0]['started']);
    }

    /**
     * @return array<string,array{0:int,1:array<int,string>,2:bool}> A user, their capabilities,
     *     and whether the request is a WP-Cron run.
     */
    public static function notModerators(): array
    {
        return [
            'a visitor (another plugin, WP-CLI)'   => [0, [], false],
            'a post\'s author'                     => [9, ['edit_posts'], false],
            'the comment\'s own author'            => [8, ['moderate_comments'], false],
            'WP-Cron with a moderator\'s cookies'  => [self::MODERATOR, ['moderate_comments'], true],
        ];
    }

    /**
     * @dataProvider notModerators
     */
    public function testNobodyButAModeratorReports(int $user, array $capabilities, bool $cron): void
    {
        $this->configure();
        $id = $this->assessed('bezpieczne');
        WpStub::$comments[$id]['user_id'] = '8';
        WpStub::$userCaps[$user] = $capabilities;
        WpStub::$currentUser = $user;
        WpStub::$doingCron = $cron;

        wp_set_comment_status($id, 'trash');

        self::assertSame([], $this->waiting());
    }

    public function testADecisionThatAgreesWithTheGatewayOrIsNoneYetIsNotReported(): void
    {
        $this->configure(['blocked_mode' => Settings::BLOCKED_SPAM]);
        $blocked = $this->assessed('zablokowane');
        wp_set_comment_status($blocked, 'hold');
        self::assertSame([], $this->waiting(), 'back from spam to the queue: not decided yet');
        wp_set_comment_status($blocked, 'trash');

        $this->configure(['censored_mode' => Settings::HOLD]);
        $censored = $this->assessed('ocenzurowane', 'brzydki komentarz', ['ocenzurowany' => '███████ komentarz']);
        wp_set_comment_status($censored, 'approve');

        self::assertSame([], $this->waiting());
    }

    public function testCommentsThatGoWithTheirPostAreNoDecisions(): void
    {
        $this->configure();
        $this->assessed('bezpieczne');

        wp_delete_post(1, true);

        self::assertSame([], WpStub::$comments, 'the scenario: the comment went with its post');
        self::assertSame([], $this->waiting());
    }

    public function testEmptyingSpamOrTrashReportsNothingMore(): void
    {
        $this->configure();
        $id = $this->assessed('bezpieczne');
        // Another plugin's spam filter moved it, not a person.
        WpStub::$currentUser = 0;
        wp_set_comment_status($id, 'spam');
        WpStub::$currentUser = self::MODERATOR;

        wp_delete_comment($id, true);

        self::assertSame([], $this->waiting());
    }

    public function testAVerdictOnTheBeginningOfALongCommentIsReportedOnlyWhenItBlocked(): void
    {
        $this->configure(['failure_mode' => Settings::FAIL_OPEN]);
        $long = str_repeat('Długi komentarz testowy. ', 150);
        $safe = $this->assessed('bezpieczne', $long);
        wp_set_comment_status($safe, 'trash');
        self::assertSame([], $this->waiting(), 'the rest was never assessed');

        $blocked = $this->assessed('zablokowane', $long);
        wp_set_comment_status($blocked, 'approve');
        self::assertCount(1, $this->waiting());
    }

    /** Shared rule R5. */
    public function testOneReportPerDecisionAndAReversalIsANewOne(): void
    {
        $this->configure();
        $id = $this->assessed('bezpieczne');

        wp_set_comment_status($id, 'hold');
        wp_set_comment_status($id, 'spam');
        wp_set_comment_status($id, 'trash');
        self::assertCount(1, $this->waiting(), 'one decision, however far the comment goes');

        // Going back to the gateway's own label is no wrong verdict.
        wp_set_comment_status($id, 'approve');
        self::assertCount(1, $this->waiting());

        wp_set_comment_status($id, 'trash');
        self::assertCount(2, $this->waiting(), 'decided against the verdict again');
    }

    /** Shared rule R5: the decision queued twice (its mark was not stored) is one report. */
    public function testADecisionWhoseMarkWasNotStoredIsStillOneReport(): void
    {
        $this->configure();
        $id = $this->assessed('bezpieczne');
        $refuse = true;
        add_filter('update_comment_metadata', static function ($check, $comment, $key) use (&$refuse) {
            return $refuse && $key === Meta::REPORTED ? false : $check;
        }, 10, 3);

        wp_set_comment_status($id, 'spam');
        $refuse = false;
        wp_set_comment_status($id, 'trash');

        self::assertCount(1, $this->waiting());
        self::assertSame(Log::failureCode(Log::STEP_REPORT), $this->plugin->log->entries()[0]['code']);
    }

    public function testTheReportNamesTheRevisionTheVerdictWasFor(): void
    {
        $this->configure();
        $id = $this->post('Komentarz przed edycją.');
        wp_update_comment(['comment_ID' => $id, 'comment_content' => 'Komentarz po edycji.']);
        $this->deliver(self::verdict($id, 'zablokowane', ['id' => 'wp:' . $id . '.1', 'wersja' => null]));
        WpStub::$currentUser = self::MODERATOR;

        wp_set_comment_status($id, 'approve');

        self::assertSame(['wp:' . $id . '.1', '', ''],
            [$this->waiting()[0]['item'], $this->waiting()[0]['wersja'], $this->waiting()[0]['category']]);
    }

    /** Shared rule F3. */
    public function testSwitchedOffNoDecisionIsReported(): void
    {
        $this->configure();
        $id = $this->assessed('zablokowane');
        $this->save(['enabled' => false]);

        wp_set_comment_status($id, 'approve');

        self::assertSame([], $this->waiting());
    }

    /** Shared rule R3: without the consent the text is not even kept for the report. */
    public function testTheTextIsKeptOnlyWithTheConsentAndOnlyAsItWasAssessed(): void
    {
        $this->configure();
        $this->restored('Komentarz bez zgody.');
        self::assertSame([''], array_column($this->waiting(), 'text'));

        $this->save(['report_consent' => true]);
        $this->restored('Komentarz <b>ze zgodą</b>.');
        $edited = $this->assessed('zablokowane', 'Komentarz przed poprawką moderatora.');
        wp_update_comment(['comment_ID' => $edited, 'comment_content' => 'Komentarz po poprawce.']);
        wp_set_comment_status($edited, 'approve');
        $masked = $this->assessed('ocenzurowane', 'brzydki komentarz', ['ocenzurowany' => '███████ komentarz']);
        wp_set_comment_status($masked, 'trash');

        self::assertSame(['', 'Komentarz ze zgodą.', '', 'brzydki komentarz'], array_column($this->waiting(), 'text'),
            'an edited comment has the assessed text no more; a masked one has its original');
    }

    public function testAReportHoldsNothingAboutThePeople(): void
    {
        $this->configure(['report_consent' => true]);
        $id = $this->post('Komentarz testowy.', 1, ['comment_author' => 'Kasia Testowa',
            'comment_author_email' => 'kasia@example.invalid', 'comment_author_IP' => '192.0.2.77', 'user_id' => '4321']);
        $this->deliver(self::verdict($id, 'zablokowane'));
        WpStub::$currentUser = self::MODERATOR;
        wp_set_comment_status($id, 'approve');

        self::assertSame(['attempts', 'category', 'claim', 'code', 'comment', 'created', 'from', 'item', 'profile', 'retry_at',
            'rev', 'started', 'text', 'text_out', 'to', 'wersja'], self::sorted(array_keys($this->waiting()[0])));
        $stored = (string)json_encode($this->waiting(), JSON_UNESCAPED_UNICODE);
        foreach (['Kasia', 'kasia@', '192.0.2.77', '4321', self::KEY] as $private) {
            self::assertStringNotContainsString($private, $stored);
        }
    }

    /** Shared rule F6: the moderator's action goes on when a write of the report's step fails. */
    public function testAFailureNeverBreaksTheModeratorsAction(): void
    {
        $this->configure();
        $id = $this->assessed('zablokowane');
        add_filter('update_comment_metadata', static function ($check, $comment, $key) {
            if ($key === Meta::MODERATOR_LABEL || $key === Meta::REPORTED) {
                throw new \RuntimeException('treść komentarza w wyjątku');
            }
            return $check;
        }, 10, 3);

        self::assertTrue(wp_set_comment_status($id, 'approve'));

        self::assertSame('1', $this->field($id, 'comment_approved'));
        self::assertSame([[Log::failureCode(Log::STEP_REPORT), $id]], array_map(static function (array $entry): array {
            return [$entry['code'], $entry['comment']];
        }, $this->plugin->log->entries()));
    }

    /**
     * @param array<int,string> $values
     * @return array<int,string>
     */
    private static function sorted(array $values): array
    {
        sort($values);
        return $values;
    }
}
