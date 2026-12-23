<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Integration;

use Minos\WordPress\Meta;
use Minos\WordPress\Platform;
use Minos\WordPress\RelayedMark;
use Minos\WordPress\Retention;
use Minos\WordPress\Sweeper;

/**
 * The plugin's comment queries on the real `WP_Comment_Query`: by a meta key alone in any
 * status (the sweep), by a meta value compared as a number (the 30-day retention, the
 * settings page's last 7 days), with a date bound (the support notice), and the count of an
 * author's approved comments.
 */
final class QueryTest extends IntegrationTestCase
{
    public function testTheSweepFindsWaitingCommentsByTheirKeyWhateverTheirStatus(): void
    {
        $this->startGateway();
        // Assessed long ago: no longer waiting, whatever its other meta.
        $settled = $this->post('Oceniony dawno temu.');
        $this->runMockWorker();
        foreach ($this->deliveries() as $delivery) {
            self::assertSame(200, $this->serveDelivery($delivery));
        }
        self::age($settled, 21 * 60);
        $late = $this->post('Werdykt nie nadszedł na czas.');
        $recent = $this->post('Werdykt jeszcze może nadejść.');
        $spammed = $this->post('Oznaczony przez moderatora jako spam.');
        self::age($late, 21 * 60);
        self::age($spammed, 21 * 60);
        self::assertTrue(wp_spam_comment($spammed));

        do_action(Sweeper::HOOK);

        self::assertSame([Meta::UNASSESSED, '1', '0'],
            [self::stored($late, Meta::STATUS), self::stored($late, Meta::TIMED_OUT), self::row($late)['comment_approved']]);
        self::assertNull(self::stored($late, Meta::WAITING));
        self::assertSame([Meta::PENDING, '1'], [self::stored($recent, Meta::STATUS), self::stored($recent, Meta::WAITING)]);
        self::assertSame([Meta::UNASSESSED, 'spam'],
            [self::stored($spammed, Meta::STATUS), self::row($spammed)['comment_approved']], 'found in spam too, left there');
        self::assertSame(['bezpieczne', null], [self::stored($settled, Meta::STATUS), self::stored($settled, Meta::TIMED_OUT)],
            'the sweep looks only at comments marked as waiting');
    }

    public function testRetentionComparesTheSettlementMomentAsANumber(): void
    {
        $this->startGateway();
        $old = $this->post('Rozstrzygnięty ponad 30 dni temu.');
        $young = $this->post('Rozstrzygnięty 29 dni temu.');
        $this->runMockWorker();
        foreach ($this->deliveries() as $delivery) {
            self::assertSame(200, $this->serveDelivery($delivery));
        }
        self::age($old, 31 * 86400);
        self::age($young, 29 * 86400);
        // Settled in 2001: nine digits, so a comparison as text would call it the newest.
        $ancient = self::factory()->comment->create(['comment_post_ID' => $this->postId, 'comment_approved' => '1']);
        update_comment_meta($ancient, Meta::STATUS, 'bezpieczne');
        update_comment_meta($ancient, Meta::DECIDED_AT, '999999999');

        do_action(Retention::HOOK);

        foreach ([$old, $ancient] as $id) {
            self::assertSame([], self::pluginMeta($id), "comment {$id}: its data is gone");
            self::assertNotNull(get_comment($id), 'the comment itself stays');
        }
        self::assertSame('bezpieczne', self::pluginMeta($young)[Meta::STATUS] ?? null);
    }

    /** The marks of handed over texts: the moment first, compared as a number, then the rest. */
    public function testRetentionFindsTheMarksPastTheirEndAndTheOnesItHasToDate(): void
    {
        $now = time();
        $month = Retention::DAYS * 86400;
        $key = hash('sha256', 'klucz testowy');
        $marks = [
            'over'        => RelayedMark::of($now - $month - 60, $key, 'wp:1'),
            'young'       => RelayedMark::of($now - $month + 3600, $key, 'wp:2'),
            'no date'     => $key . ' wp:3',
            'only digits' => str_repeat('1234567890', 6) . '1234 wp:4',
            'ten digits'  => '9999999999' . substr($key, 10) . ' wp:5',
            'far ahead'   => RelayedMark::of($now + 400 * 86400, $key, 'wp:6'),
            'empty'       => '',
            'serialized'  => 'a:1:{i:0;i:1;}',
            'no text'     => "żółć \\' 12",
        ];
        $ids = [];
        foreach ($marks as $name => $mark) {
            $ids[$name] = self::factory()->comment->create(['comment_post_ID' => $this->postId, 'comment_approved' => 'spam']);
            self::insertMark($ids[$name], $mark);
        }
        self::insertMark(987654321, $marks['over']);
        $wp = new Platform();
        self::assertCount(9, $wp->relayedMarks($now - $month, $now + 86400, 200), 'every one but the young');
        self::assertSame([['id' => $ids['over'], 'mark' => $marks['over']], ['id' => $ids['no date'], 'mark' => $marks['no date']]],
            $wp->relayedMarks($now - $month, $now + 86400, 2));

        do_action(Retention::HOOK);

        foreach (['over', 'empty', 'serialized', 'no text'] as $name) {
            self::assertSame([], self::pluginMeta($ids[$name]), $name);
        }
        self::assertSame([], self::pluginMeta(987654321), 'also without its comment');
        self::assertSame($marks['young'], self::pluginMeta($ids['young'])[Meta::RELAYED] ?? null);
        foreach (['no date' => $marks['no date'], 'only digits' => $marks['only digits'], 'ten digits' => $marks['ten digits'],
            'far ahead' => $key . ' wp:6'] as $name => $rest) {
            $mark = self::pluginMeta($ids[$name])[Meta::RELAYED] ?? '';
            self::assertEqualsWithDelta($now, RelayedMark::handedOverAt($mark), 60, $name);
            self::assertStringEndsWith(' ' . $rest, $mark);
        }
        self::assertSame([], $wp->relayedMarks($now - $month, $now + 86400, 200));
    }

    /** One conditional statement: never over another value, and never a new row. */
    public function testAMarkIsReplacedAndRemovedOnlyWhileItIsTheOneThatWasRead(): void
    {
        $wp = new Platform();
        $id = self::factory()->comment->create(['comment_post_ID' => $this->postId]);
        self::assertFalse($wp->replaceMeta($id, Meta::RELAYED, 'nowy', 'stary'));
        self::assertSame([], self::pluginMeta($id), 'no row is added');
        update_comment_meta($id, Meta::RELAYED, 'stary');
        self::assertFalse($wp->replaceMeta($id, Meta::RELAYED, 'nowy', 'inny'));
        self::assertFalse($wp->removeMeta($id, Meta::RELAYED, 'inny'));
        self::assertSame('stary', $wp->meta($id, Meta::RELAYED));

        self::assertTrue($wp->replaceMeta($id, Meta::RELAYED, 'nowy', 'stary'));
        self::assertSame(['nowy', [Meta::RELAYED => 'nowy']], [$wp->meta($id, Meta::RELAYED), self::pluginMeta($id)]);
        self::assertTrue($wp->removeMeta($id, Meta::RELAYED, 'nowy'));
        self::assertSame(['', []], [$wp->meta($id, Meta::RELAYED), self::pluginMeta($id)]);
    }

    /**
     * Stores a mark as it is, whatever WordPress would make of it.
     *
     * @param int    $id   The comment.
     * @param string $mark The value.
     */
    private static function insertMark(int $id, string $mark): void
    {
        global $wpdb;
        self::assertSame(1, $wpdb->insert($wpdb->commentmeta, ['comment_id' => $id, 'meta_key' => Meta::RELAYED, 'meta_value' => $mark]));
        wp_cache_delete($id, 'comment_meta');
    }

    public function testTheLastWeeksNumbersAndTheSupportNoticeFindTheRightComments(): void
    {
        $wp = new Platform();
        $now = time();
        $week = $now - 7 * 86400;
        $inside = self::factory()->comment->create(['comment_post_ID' => $this->postId,
            'comment_date_gmt' => gmdate('Y-m-d H:i:s', $now - 3600)]);
        $outside = self::factory()->comment->create(['comment_post_ID' => $this->postId,
            'comment_date_gmt' => gmdate('Y-m-d H:i:s', $now - 8 * 86400)]);
        update_comment_meta($inside, Meta::STATUS, 'zablokowane');
        update_comment_meta($inside, Meta::DECIDED_AT, (string)($now - 3600));
        update_comment_meta($inside, Meta::SUBMITTED_AT, (string)($now - 3700));
        update_comment_meta($outside, Meta::STATUS, 'bezpieczne');
        update_comment_meta($outside, Meta::DECIDED_AT, (string)($now - 8 * 86400));
        $alsoInside = self::factory()->comment->create(['comment_post_ID' => $this->postId,
            'comment_date_gmt' => gmdate('Y-m-d H:i:s', $now - 2 * 86400)]);
        update_comment_meta($inside, Meta::SUPPORT, '1');
        update_comment_meta($alsoInside, Meta::SUPPORT, '1');
        update_comment_meta($outside, Meta::SUPPORT, '1');

        $settled = $wp->settledSince($week, 2000);
        self::assertSame([['status' => 'zablokowane', 'submitted_at' => $now - 3700, 'decided_at' => $now - 3600,
            'timed_out' => false]], $settled);
        self::assertSame(2, $wp->supportFlagsSince($week), 'the two of this week, not the older one');
    }

    public function testTheFirstCommentSignalCountsTheAuthorsApprovedComments(): void
    {
        $this->startGateway();
        self::factory()->comment->create(['comment_post_ID' => $this->postId, 'comment_approved' => '1',
            'comment_author_email' => 'staly.bywalec@example.invalid',
            'comment_date_gmt' => gmdate('Y-m-d H:i:s', time() - 7200)]);
        self::factory()->comment->create(['comment_post_ID' => $this->postId, 'comment_approved' => '0',
            'comment_author_email' => 'czekajacy@example.invalid',
            'comment_date_gmt' => gmdate('Y-m-d H:i:s', time() - 7200)]);

        $this->post('Kolejny komentarz stałego bywalca.', ['email' => 'staly.bywalec@example.invalid']);
        $this->post('Drugi komentarz, pierwszy wciąż czeka.', ['email' => 'czekajacy@example.invalid']);

        self::assertSame([false, true], array_map(static function (array $body): bool {
            return $body['elementy'][0]['meta']['author_first_post'];
        }, $this->sent));
    }

    /**
     * The plugin's meta of a comment, read from the database.
     *
     * @param int $id The comment.
     * @return array<string,string> Key → value.
     */
    private static function pluginMeta(int $id): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT meta_key, meta_value FROM {$wpdb->commentmeta} WHERE comment_id = %d AND meta_key LIKE %s",
            $id, $wpdb->esc_like('_minos_') . '%'), ARRAY_A);
        return array_column($rows, 'meta_value', 'meta_key');
    }
}
