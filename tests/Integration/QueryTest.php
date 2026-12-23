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

    /** The mark of a handed over text: the moment first, compared as a number, then the rest. */
    public function testRetentionFindsTheMarksPastTheirEndAndTheOnesWithoutADate(): void
    {
        $wp = new Platform();
        $now = time();
        $month = Retention::DAYS * 86400;
        $key = hash('sha256', 'klucz testowy');
        $digits = str_repeat('1234567890', 6) . '1234';
        $marks = [
            'over'          => RelayedMark::of($now - $month - 60, $key, 'wp:1'),
            'young'         => RelayedMark::of($now - $month + 3600, $key, 'wp:2'),
            'no date'       => $key . ' wp:3',
            'only digits'   => $digits . ' wp:4',
            'ten digits'    => '9999999999' . substr($key, 10) . ' wp:5',
        ];
        $ids = [];
        foreach ($marks as $name => $mark) {
            $ids[$name] = self::factory()->comment->create(['comment_post_ID' => $this->postId, 'comment_approved' => 'spam']);
            update_comment_meta($ids[$name], Meta::RELAYED, $mark);
        }
        self::assertSame([$ids['no date'], $ids['only digits']], array_slice($wp->commentIdsRelayedWithoutADate(2), 0, 2));
        self::assertSame([$ids['no date'], $ids['only digits'], $ids['ten digits']], $wp->commentIdsRelayedWithoutADate(200));

        do_action(Retention::HOOK);

        self::assertSame([], self::pluginMeta($ids['over']));
        self::assertSame($marks['young'], self::pluginMeta($ids['young'])[Meta::RELAYED] ?? null);
        foreach (['no date', 'only digits', 'ten digits'] as $name) {
            $mark = self::pluginMeta($ids[$name])[Meta::RELAYED] ?? '';
            self::assertEqualsWithDelta($now, RelayedMark::handedOverAt($mark), 60, $name);
            self::assertStringEndsWith(' ' . $marks[$name], $mark);
        }
        self::assertSame([], $wp->commentIdsRelayedWithoutADate(200));
    }

    /** What the cleaning writes or removes, it does only over the mark it read. */
    public function testAMarkIsWrittenAndRemovedOnlyOverTheOneThatWasRead(): void
    {
        $wp = new Platform();
        $id = self::factory()->comment->create(['comment_post_ID' => $this->postId]);
        $new = RelayedMark::of(time(), hash('sha256', 'klucz testowy'), 'wp:' . $id);
        update_comment_meta($id, Meta::RELAYED, $new);

        $wp->deleteMeta($id, Meta::RELAYED, 'inny znacznik');
        try {
            $wp->setMeta($id, Meta::RELAYED, 'inny znacznik z datą', 'inny znacznik');
            self::fail('not stored, so it throws');
        } catch (\RuntimeException $e) {
            self::assertSame([Meta::RELAYED => $new], self::pluginMeta($id));
        }

        $wp->setMeta($id, Meta::RELAYED, 'dalej', $new);
        self::assertSame([Meta::RELAYED => 'dalej'], self::pluginMeta($id));
        $wp->deleteMeta($id, Meta::RELAYED, 'dalej');
        self::assertSame([], self::pluginMeta($id));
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
