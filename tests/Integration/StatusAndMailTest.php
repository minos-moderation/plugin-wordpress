<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Integration;

use Minos\WordPress\Admin\CommentsScreen;
use Minos\WordPress\Meta;
use Minos\WordPress\Outcome;
use Minos\WordPress\Settings;
use Minos\WordPress\Sweeper;

/**
 * WordPress's own status changes and e-mails around a verdict: `wp_set_comment_status`
 * (approving mails the post's author from core, inside the webhook's request),
 * `transition_comment_status`, `wp_update_comment` with `edit_comment`, and the moderator's
 * e-mail the plugin holds back for WP-Cron.
 */
final class StatusAndMailTest extends IntegrationTestCase
{
    public function testASafeVerdictPublishesAndCoreMailsThePostsAuthorInsideTheWebhookRequest(): void
    {
        $this->startGateway();
        $id = $this->post('Uprzejmy komentarz pod wpisem.');
        self::assertSame([], self::mails(), 'no "awaiting moderation" e-mail while it waits for the verdict');

        $this->runMockWorker();
        $deliveries = $this->deliveries();
        self::assertCount(1, $deliveries);
        self::assertSame(200, $this->serveDelivery($deliveries[0]));

        self::assertSame('1', self::row($id)['comment_approved']);
        $mails = self::mails();
        self::assertCount(1, $mails, 'one e-mail, sent while the webhook request ran');
        self::assertSame(self::AUTHOR_EMAIL, $mails[0][0]);
        self::assertSame([], self::events(Outcome::HOOK_NOTIFY), 'nothing for the moderator');
    }

    public function testAHeldVerdictMailsTheModeratorFromWpCronNotFromTheRequest(): void
    {
        $this->startGateway();
        $id = $this->post('Komentarz testowy [minos:blokuj] [minos:kategoria=nekanie]');

        $this->runMockWorker();
        foreach ($this->deliveries() as $delivery) {
            self::assertSame(200, $this->serveDelivery($delivery));
        }
        self::assertSame(['0', 'zablokowane'], [self::row($id)['comment_approved'], self::stored($id, Meta::STATUS)]);
        self::assertSame([], self::mails(), 'the webhook answers without sending e-mail');
        $events = self::events(Outcome::HOOK_NOTIFY);
        self::assertSame([[$id]], array_column($events, 'args'));

        do_action(Outcome::HOOK_NOTIFY, $id);

        $recipients = array_column(self::mails(), 0);
        self::assertContains(get_option('admin_email'), $recipients, 'the moderator is told now');
    }

    /**
     * Shared rule A7 on the real WordPress: under "mark as spam" a blocked comment with the
     * support cue stays held for a person, and the moderator's e-mail WordPress composes
     * names the cue; the comment's author gets nothing. Without the cue the setting applies.
     */
    public function testABlockedCommentWithTheSupportCueStaysHeldAndTheModeratorsEmailNamesIt(): void
    {
        $this->startGateway(['blocked_mode' => Settings::BLOCKED_SPAM]);
        $support = $this->post('Komentarz testowy z sygnałem wsparcia.');
        $plain = $this->post('Komentarz testowy bez sygnału.');

        self::assertSame(200, $this->serveSigned(self::verdict($support, 'zablokowane',
            ['kategorie' => ['samookaleczenie'], 'wsparcie' => true])));
        self::assertSame(200, $this->serveSigned(self::verdict($plain, 'zablokowane', ['kategorie' => ['nekanie']])));

        self::assertSame(['0', 'zablokowane', '1'], [self::row($support)['comment_approved'],
            self::stored($support, Meta::STATUS), self::stored($support, Meta::SUPPORT)]);
        self::assertSame('spam', self::row($plain)['comment_approved'], 'without the cue the setting applies');
        self::assertSame([[$support]], array_column(self::events(Outcome::HOOK_NOTIFY), 'args'));
        self::assertSame([], self::mails(), 'the webhook answers without sending e-mail');

        do_action(Outcome::HOOK_NOTIFY, $support);

        $mails = self::mails();
        self::assertNotSame([], $mails, 'the moderator is told');
        foreach ($mails as [$to, , $text]) {
            self::assertStringNotContainsString(self::row($support)['comment_author_email'], $to, 'never its author');
            self::assertStringContainsString(CommentsScreen::supportAdvice(), $text);
        }
        self::assertContains(get_option('admin_email'), array_column($mails, 0));

        // The post's author (an Author: may edit the comments on their post, may not
        // moderate) comments on their own post, which WordPress mails them about.
        add_filter('comment_flood_filter', '__return_false');
        wp_set_current_user($this->authorId);
        $own = $this->post('Komentarz testowy autora pod własnym wpisem.');
        $control = $this->post('Drugi komentarz testowy autora, bez sygnału.');
        wp_set_current_user(0);
        self::assertSame([self::AUTHOR_EMAIL, self::AUTHOR_EMAIL],
            [self::row($own)['comment_author_email'], self::row($control)['comment_author_email']]);
        self::assertSame(200, $this->serveSigned(self::verdict($own, 'zablokowane',
            ['kategorie' => ['samookaleczenie'], 'wsparcie' => true])));
        // Held without the cue: an `ocenzurowane` with no masked text.
        self::assertSame(200, $this->serveSigned(self::verdict($control, 'ocenzurowane')));
        self::assertSame(['0', '0'], [self::row($own)['comment_approved'], self::row($control)['comment_approved']]);

        reset_phpmailer_instance();
        do_action(Outcome::HOOK_NOTIFY, $control);
        self::assertContains(self::AUTHOR_EMAIL, array_column(self::mails(), 0),
            'the guard: WordPress mails the post\'s author about a held comment on their post');

        // Their account's address changed since the comment: WordPress mails the new one.
        // In other letter case than WordPress compares it in: the address is the same one.
        $changed = wp_update_user(['ID' => $this->authorId, 'user_email' => 'Nowy.Adres.Autora@example.invalid']);
        self::assertSame($this->authorId, $changed);
        self::assertSame('Nowy.Adres.Autora@example.invalid', get_userdata($this->authorId)->user_email, 'stored as written');
        reset_phpmailer_instance();
        do_action(Outcome::HOOK_NOTIFY, $own);
        $mails = self::mails();
        self::assertSame([get_option('admin_email')], array_column($mails, 0), 'never its author, who wrote the post');
        self::assertStringContainsString(CommentsScreen::supportAdvice(), $mails[0][2]);
    }

    /**
     * Shared rule A7, the case where nobody is left: a guest who types the site's address
     * (in other letter case) as their own, under a post by the administrator, whom
     * WordPress mails at that address only. The address leaves the recipients, so no
     * e-mail goes out; the comment stays held with the cue for the comments screen.
     */
    public function testAGuestTypingTheSitesAddressTakesItOffTheModeratorsEmail(): void
    {
        $this->startGateway();
        $site = (string)get_option('admin_email');
        $typed = strtoupper($site);
        self::assertNotSame($site, $typed, 'the guard: another letter case');
        self::assertSame(0, strcasecmp(get_userdata(1)->user_email, $site), 'the guard: the administrator\'s own address');
        $post = self::factory()->post->create(['post_author' => 1, 'comment_status' => 'open']);
        add_filter('comment_flood_filter', '__return_false');
        $support = $this->post('Komentarz testowy gościa z adresem strony.', ['comment_post_ID' => $post, 'email' => $typed]);
        $control = $this->post('Drugi komentarz testowy gościa, bez sygnału.', ['comment_post_ID' => $post, 'email' => $typed]);
        self::assertSame($typed, self::row($support)['comment_author_email'], 'stored as typed');

        self::assertSame(200, $this->serveSigned(self::verdict($support, 'zablokowane',
            ['kategorie' => ['samookaleczenie'], 'wsparcie' => true])));
        // Held without the cue: an `ocenzurowane` with no masked text.
        self::assertSame(200, $this->serveSigned(self::verdict($control, 'ocenzurowane')));

        reset_phpmailer_instance();
        do_action(Outcome::HOOK_NOTIFY, $control);
        self::assertSame([$site], array_column(self::mails(), 0), 'the guard: WordPress mails the site\'s address');

        reset_phpmailer_instance();
        do_action(Outcome::HOOK_NOTIFY, $support);
        self::assertSame([], self::mails(), 'nobody is left, so nobody is mailed');
        self::assertSame(['0', 'zablokowane', '1'], [self::row($support)['comment_approved'],
            self::stored($support, Meta::STATUS), self::stored($support, Meta::SUPPORT)], 'held, with the cue');
    }

    /**
     * Shared rule A7: a late `zablokowane` with the support cue leaves a fail-open
     * publication published until a person decides.
     */
    public function testALateBlockedVerdictWithTheSupportCueLeavesAFailOpenPublicationPublished(): void
    {
        $this->startGateway(['failure_mode' => Settings::FAIL_OPEN, 'blocked_mode' => Settings::BLOCKED_SPAM]);
        $id = $this->post('Komentarz testowy opublikowany bez werdyktu.');
        self::age($id, 21 * 60);
        do_action(Sweeper::HOOK);
        self::assertSame('1', self::row($id)['comment_approved']);

        self::assertSame(200, $this->serveSigned(self::verdict($id, 'zablokowane',
            ['kategorie' => ['samookaleczenie'], 'wsparcie' => true])));

        self::assertSame(['1', 'zablokowane', '1', null], [self::row($id)['comment_approved'],
            self::stored($id, Meta::STATUS), self::stored($id, Meta::SUPPORT), self::stored($id, Meta::AUTO_PUBLISHED)]);
    }

    /**
     * Shared rule A7 on the real WordPress, with the mock's own deliveries: after the
     * timeout held three comments, a moderator approves two of them, and approves and holds
     * the third; then the gateway's late verdicts come, one of them with `wsparcie` and delivered twice. The approved
     * comment with the cue stays published and carries the cue once, with its note; the
     * one without the cue gets nothing; the held one with the cue stays held, and its
     * moderator's e-mail names the cue and the note.
     */
    public function testALateSupportCueAfterAModeratorsApprovalIsASignalOnceAndChangesNoStatus(): void
    {
        $this->startGateway(['failure_mode' => Settings::FAIL_CLOSED, 'blocked_mode' => Settings::BLOCKED_SPAM]);
        $approved = $this->post('Komentarz testowy [minos:blokuj] [minos:kategoria=samookaleczenie] [minos:dwa-razy]');
        $plain = $this->post('Komentarz testowy [minos:blokuj] [minos:kategoria=nekanie]');
        $held = $this->post('Komentarz testowy [minos:kategoria=samookaleczenie]');
        foreach ([$approved, $plain, $held] as $id) {
            self::age($id, 21 * 60);
        }
        do_action(Sweeper::HOOK);
        foreach ([$approved, $plain, $held] as $id) {
            self::assertSame(['0', Meta::UNASSESSED], [self::row($id)['comment_approved'], self::stored($id, Meta::STATUS)]);
        }
        self::assertTrue(wp_set_comment_status($approved, 'approve'));
        self::assertTrue(wp_set_comment_status($plain, 'approve'));
        self::assertTrue(wp_set_comment_status($held, 'approve'));
        self::assertTrue(wp_set_comment_status($held, 'hold'));
        wp_unschedule_hook(Outcome::HOOK_NOTIFY); // WP-Cron sent the timeout's e-mails
        reset_phpmailer_instance();

        $this->runMockWorker();
        $this->runMockWorker();
        $deliveries = $this->deliveries();
        self::assertCount(4, $deliveries, 'the mock delivers the first verdict twice');
        foreach ($deliveries as $delivery) {
            self::assertSame(200, $this->serveDelivery($delivery));
        }

        self::assertSame(['1', Meta::UNASSESSED, null, '1', '1'], [self::row($approved)['comment_approved'],
            self::stored($approved, Meta::STATUS), self::stored($approved, Meta::CATEGORIES),
            self::stored($approved, Meta::SUPPORT), self::stored($approved, Meta::SUPPORT_AFTER_DECISION)],
            'published as the moderator decided; only the cue is recorded');
        self::assertCount(1, get_comment_meta($approved, Meta::SUPPORT), 'once, though delivered twice');
        self::assertSame(['1', null, null], [self::row($plain)['comment_approved'], self::stored($plain, Meta::SUPPORT),
            self::stored($plain, Meta::SUPPORT_AFTER_DECISION)], 'without wsparcie no signal');
        self::assertSame(['0', Meta::UNASSESSED, '1'], [self::row($held)['comment_approved'], self::stored($held, Meta::STATUS),
            self::stored($held, Meta::SUPPORT)], 'the moderator\'s own hold stands');
        self::assertSame([[$held]], array_column(self::events(Outcome::HOOK_NOTIFY), 'args'),
            'an e-mail only about the comment that is held');
        self::assertSame([], self::mails(), 'the webhook answers without sending e-mail');

        do_action(Outcome::HOOK_NOTIFY, $held);

        $mails = self::mails();
        self::assertNotSame([], $mails);
        foreach ($mails as [$to, , $text]) {
            self::assertStringNotContainsString(self::row($held)['comment_author_email'], $to, 'never its author');
            self::assertStringContainsString(CommentsScreen::supportAdvice(), $text);
            self::assertStringContainsString(CommentsScreen::supportAfterDecisionNote(), $text);
        }
    }

    public function testAPersonsDecisionAfterAFailOpenPublicationStandsAgainstALateVerdict(): void
    {
        $this->startGateway(['failure_mode' => Settings::FAIL_OPEN]);
        $id = $this->post('Komentarz bez werdyktu na czas.');
        self::age($id, 21 * 60);
        do_action(Sweeper::HOOK);
        self::assertSame(['1', '1'], [self::row($id)['comment_approved'], self::stored($id, Meta::AUTO_PUBLISHED)]);

        // A moderator looks at it, holds it, then approves it again.
        self::assertTrue(wp_set_comment_status($id, 'hold'));
        self::assertTrue(wp_set_comment_status($id, 'approve'));
        self::assertNull(self::stored($id, Meta::AUTO_PUBLISHED), 'transition_comment_status cleared the flag');

        self::assertSame(200, $this->serveSigned(self::verdict($id, 'zablokowane')));
        self::assertSame('1', self::row($id)['comment_approved'], 'the moderator\'s approval stands');
    }

    public function testALateVerdictHoldsAFailOpenPublicationNobodyTouched(): void
    {
        $this->startGateway(['failure_mode' => Settings::FAIL_OPEN]);
        $id = $this->post('Komentarz opublikowany bez werdyktu.');
        self::age($id, 21 * 60);
        do_action(Sweeper::HOOK);
        self::assertSame('1', self::row($id)['comment_approved']);

        self::assertSame(200, $this->serveSigned(self::verdict($id, 'zablokowane')));
        self::assertSame(['0', 'zablokowane'], [self::row($id)['comment_approved'], self::stored($id, Meta::STATUS)]);
    }

    /**
     * Shared rule A6: a late verdict applies to the comments the failure mode held, but not to
     * one a moderator trashed and restored, nor to one they approved and held again.
     */
    public function testALateVerdictPublishesACommentTheFailureModeHeldAndNobodyTouched(): void
    {
        $this->startGateway(['failure_mode' => Settings::FAIL_CLOSED]);
        $ids = [];
        foreach (['Komentarz, którego nikt nie ruszał.', 'Komentarz przywrócony z kosza.', 'Komentarz zatwierdzony i wstrzymany.'] as $text) {
            $ids[] = $id = $this->post($text);
            self::age($id, 21 * 60);
        }
        do_action(Sweeper::HOOK);
        foreach ($ids as $id) {
            self::assertSame(['0', Meta::UNASSESSED], [self::row($id)['comment_approved'], self::stored($id, Meta::STATUS)], 'the scenario');
        }
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        wp_trash_comment($ids[1]);
        wp_untrash_comment($ids[1]);
        wp_set_comment_status($ids[2], 'approve');
        wp_set_comment_status($ids[2], 'hold');
        wp_set_current_user(0);

        foreach ($ids as $id) {
            self::assertSame(200, $this->serveSigned(self::verdict($id, 'bezpieczne')));
        }

        self::assertSame([['1', 'bezpieczne'], ['0', Meta::UNASSESSED], ['0', Meta::UNASSESSED]], array_map(static function (int $id): array {
            return [self::row($id)['comment_approved'], self::stored($id, Meta::STATUS)];
        }, $ids));
    }

    /** An edit after a fail-open publication waits for its own verdict: core tells its status change twice. */
    /**
     * How a moderator's REST request finds the comment, and whether it changes the text.
     *
     * @return array<string,array{0:string,1:bool,2:bool}>
     */
    public static function holdsOverRest(): array
    {
        return [
            'it still waits'                     => [Settings::FAIL_CLOSED, false, false],
            'the timeout held it'                => [Settings::FAIL_CLOSED, true, false],
            'the timeout held it, with an edit'  => [Settings::FAIL_CLOSED, true, true],
            'the timeout published it, with an edit' => [Settings::FAIL_OPEN, true, true],
        ];
    }

    /**
     * `status: hold` over the REST API stands against a verdict that comes later, also where
     * WordPress changes no row and announces nothing.
     *
     * @dataProvider holdsOverRest
     */
    public function testAModeratorsHoldOverTheRestApiStands(string $mode, bool $timedOut, bool $edit): void
    {
        $this->startGateway(['failure_mode' => $mode]);
        $id = $this->post('Komentarz testowy, który ktoś wstrzyma.');
        if ($timedOut) {
            self::age($id, 21 * 60);
            do_action(Sweeper::HOOK);
        }
        self::assertSame($mode === Settings::FAIL_OPEN ? '1' : '0', self::row($id)['comment_approved'], 'the scenario');
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $request = new \WP_REST_Request('PUT', '/wp/v2/comments/' . $id);
        $request->set_body_params(['status' => 'hold'] + ($edit ? ['content' => 'Tekst zmieniony przez moderatora.'] : []));

        $response = rest_get_server()->dispatch($request);

        self::assertSame(200, $response->get_status(), (string)wp_json_encode($response->get_data()));
        $revision = (int)self::stored($id, Meta::REVISION);
        self::assertSame($edit ? 1 : 0, $revision, 'the scenario: a changed text is the next revision');
        self::assertSame(200, $this->serveSigned(['id' => 'wp:' . $id . ($revision > 0 ? '.' . $revision : '')]
            + self::verdict($id, 'bezpieczne')));
        self::assertSame(['0', Meta::UNASSESSED], [self::row($id)['comment_approved'], self::stored($id, Meta::STATUS)]);
    }

    public function testAnEditAfterAFailOpenPublicationIsHeldUntilItsOwnVerdict(): void
    {
        $this->startGateway(['failure_mode' => Settings::FAIL_OPEN]);
        $id = $this->post('Komentarz opublikowany bez werdyktu, potem zmieniony.');
        self::age($id, 21 * 60);
        do_action(Sweeper::HOOK);
        self::assertSame('1', self::row($id)['comment_approved'], 'the scenario');

        wp_update_comment(['comment_ID' => $id, 'comment_content' => 'Nowa treść komentarza.']);

        self::assertSame(['0', Meta::PENDING], [self::row($id)['comment_approved'], self::stored($id, Meta::STATUS)]);
        self::assertSame(200, $this->serveSigned(['id' => 'wp:' . $id . '.1'] + self::verdict($id, 'bezpieczne')));
        self::assertSame('1', self::row($id)['comment_approved']);
    }

    public function testAnEditWithWpUpdateCommentSendsTheNextRevisionAndTheOldVerdictChangesNothing(): void
    {
        $this->startGateway();
        $id = $this->post('Pierwsza wersja [minos:blokuj]');

        $result = wp_update_comment(['comment_ID' => $id, 'comment_content' => 'Druga, poprawiona wersja.']);

        self::assertSame(1, $result);
        self::assertSame(['wp:' . $id, 'wp:' . $id . '.1'], array_map(static function (array $body): string {
            return $body['elementy'][0]['id'];
        }, $this->sent), 'edit_comment sent the next revision');
        self::assertSame('Druga, poprawiona wersja.', $this->sent[1]['elementy'][0]['tekst']);

        $this->runMockWorker();
        $byItem = [];
        foreach ($this->deliveries() as $delivery) {
            $byItem[json_decode($delivery['body'], true)['id']] = $delivery;
        }
        $items = array_keys($byItem);
        sort($items, SORT_STRING);
        self::assertSame(['wp:' . $id, 'wp:' . $id . '.1'], $items);

        // The verdict on the first text comes first: it changes nothing.
        self::assertSame(200, $this->serveDelivery($byItem['wp:' . $id]));
        self::assertSame(['0', Meta::PENDING, '1', null],
            [self::row($id)['comment_approved'], self::stored($id, Meta::STATUS), self::stored($id, Meta::REVISION),
                self::stored($id, Meta::RETRY_AT)], 'the stale verdict is not applied and sends nothing again');

        self::assertSame(200, $this->serveDelivery($byItem['wp:' . $id . '.1']));
        self::assertSame(['1', 'bezpieczne', '1'],
            [self::row($id)['comment_approved'], self::stored($id, Meta::STATUS), self::stored($id, Meta::REVISION)],
            'the verdict on the first text blocked nothing; the one on the edited text applied');
    }
}
