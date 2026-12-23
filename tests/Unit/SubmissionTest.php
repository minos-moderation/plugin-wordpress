<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Unit;

use Minos\WordPress\Admin\CommentsScreen;
use Minos\WordPress\Admin\SettingsPage;
use Minos\WordPress\Log;
use Minos\WordPress\Meta;
use Minos\WordPress\Outcome;
use Minos\WordPress\Settings;
use Minos\WordPress\Submission;
use Minos\WordPress\Text;
use WpStub;

/**
 * The submission through the real hooks: which comments are held, what the request carries
 * and what it never carries, and what each answer of the gateway does.
 */
final class SubmissionTest extends PluginTestCase
{
    public function testANewCommentIsHeldAndSentToTheGatewayOnce(): void
    {
        $this->configure();
        $id = $this->post('Pierwszy testowy komentarz.');

        self::assertSame('0', $this->field($id, 'comment_approved'));
        self::assertTrue($this->pending($id));
        self::assertSame((string)$this->now, $this->field($id, Meta::HELD_AT));
        self::assertSame((string)$this->now, $this->field($id, Meta::SUBMITTED_AT));
        self::assertSame('1', $this->field($id, Meta::WP_APPROVED));
        self::assertCount(1, WpStub::$requests);
        self::assertSame([], self::events(Submission::HOOK_RETRY));
    }

    public function testTheRequestHasTheContractsShape(): void
    {
        $this->configure(['profile' => 'forum_teen', 'gateway_url' => 'https://brama.example/']);
        $id = $this->post('Zobacz <a href="https://a.example/x">https://a.example/x</a> i https://b.example.');

        $request = WpStub::$requests[0];
        self::assertSame('https://brama.example/api/v1/b2b/oceny', $request['url']);
        self::assertSame(['Content-Type' => 'application/json', 'X-Gateway-Key' => self::KEY],
            $request['args']['headers']);
        self::assertSame(10, $request['args']['timeout']);
        self::assertSame(0, $request['args']['redirection'], 'a redirect could carry the key to another host');

        $body = $this->sentBody();
        self::assertSame(['elementy'], array_keys($body));
        self::assertCount(1, $body['elementy']);
        $item = $body['elementy'][0];
        self::assertSame(['id', 'tekst', 'profil', 'meta'], array_keys($item));
        self::assertSame('wp:' . $id, $item['id']);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9._:-]{1,64}$/', $item['id'], 'the contract\'s id rule');
        self::assertSame('Zobacz https://a.example/x i https://b.example.', $item['tekst']);
        self::assertSame('forum_teen', $item['profil']);
        self::assertSame(['links' => 2, 'link_domains' => ['a.example', 'b.example'], 'author_first_post' => true],
            $item['meta']);
    }

    public function testLinkDomainsAreRegistrableDomainsFromTheContentOnly(): void
    {
        $this->configure();
        $links = ['https://www.Sklep.Example.com.pl/oferta', 'http://forum.example.co.uk/', 'https://sub.a.example/x',
            'https://a.example/y', 'https://192.168.0.1/', 'https://[2001:db8::1]/', 'https://user:haslo@b.example/',
            'https://localhost/'];
        for ($i = 0; $i < 12; $i++) {
            $links[] = 'https://d' . $i . '.example/';
        }
        $this->post('Linki: ' . implode(' ', $links), 1, ['comment_author_url' => 'https://autorka.example']);

        $domains = $this->sentBody()['elementy'][0]['meta']['link_domains'];
        self::assertSame(['example.com.pl', 'example.co.uk', 'a.example', 'b.example', 'd0.example', 'd1.example',
            'd2.example', 'd3.example', 'd4.example', 'd5.example'], $domains);
        self::assertCount(Text::MAX_LINK_DOMAINS, $domains);
        foreach ($domains as $domain) {
            // The gateway's own rule for a bare domain.
            self::assertMatchesRegularExpression('/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain);
        }
        self::assertStringNotContainsString('autorka', WpStub::$requests[0]['args']['body'], 'never the author\'s website');

        $this->post('Bez linków.');
        self::assertArrayNotHasKey('link_domains', $this->sentBody()['elementy'][0]['meta']);
    }

    /**
     * Shared rules F7 and S2: an image's address is not a link the reader sees, nor is a
     * quote's `cite`; a link's target and a bare address are, also around an image.
     */
    public function testAnImagesAddressIsNotALink(): void
    {
        $this->configure();
        $this->post('Zobacz <img src="https://obrazek.example/a.png" srcset="https://cdn.example/a2.png 2x" alt="foto" />'
            . ' i <a href="https://sklep.example/x"><img src="https://grafika.example/b.png" alt="baner" /></a>'
            . ' oraz https://goly.example/ <blockquote cite="https://cytat.example/">Cytat testowy</blockquote>');

        $item = $this->sentBody()['elementy'][0];
        self::assertSame(['links' => 2, 'link_domains' => ['sklep.example', 'goly.example'], 'author_first_post' => true],
            $item['meta']);
        foreach (['obrazek.example', 'cdn.example', 'grafika.example', 'cytat.example'] as $hidden) {
            self::assertStringNotContainsString($hidden, $item['tekst']);
        }
        self::assertStringContainsString('https://goly.example/', $item['tekst'], 'a bare address is text');

        $this->post('<img src="https://obrazek.example/c.png" alt="opis" /> Sam obrazek i tekst.');
        $meta = $this->sentBody()['elementy'][0]['meta'];
        self::assertSame(0, $meta['links']);
        self::assertArrayNotHasKey('link_domains', $meta);
    }

    public function testTheTextOfTitleAndAltAttributesIsAssessed(): void
    {
        $this->configure();
        $this->post('<abbr title="brzydkie słowo">B.S.</abbr> i <img alt=\'obraźliwy opis\' src="x.png" />'
            . ' <a title=podpis href="https://a.example/">link</a> wul<b>gar</b>ny <b data-title="ukryte">x</b>'
            . ' <abbr title="a &lt;b&gt; c<d">t</abbr>');

        self::assertSame('brzydkie słowo B.S. i  obraźliwy opis   podpis link wulgarny x  a <b> c<d t',
            $this->sentBody()['elementy'][0]['tekst']);
    }

    public function testTextWithAnInvisibleCharacterInsideIsSentAsItIs(): void
    {
        $this->configure();
        $id = $this->post('zak&#8203;azane <img src="https://obrazek.example/a.png" alt="foto" />');

        self::assertTrue($this->pending($id));
        $text = $this->sentBody()['elementy'][0]['tekst'];
        self::assertStringContainsString("zak\u{200B}azane", $text, 'the text is not changed');
        self::assertStringContainsString('foto', $text);
    }

    /**
     * Shared rule F7: a combining mark alone is no text, but on a base character it is part
     * of text a reader sees. One letter with its accent beside an image is sent, with the
     * image's `alt`, unchanged.
     */
    public function testALetterWithACombiningMarkBesideAnImageIsSent(): void
    {
        $this->configure();
        $id = $this->post('e&#769; <img src="https://obrazek.example/a.png" alt="foto" />');

        self::assertTrue($this->pending($id));
        self::assertNull($this->field($id, Meta::ERROR));
        $text = $this->sentBody()['elementy'][0]['tekst'];
        self::assertStringContainsString("e\u{0301}", $text, 'the letter keeps its mark');
        self::assertStringContainsString('foto', $text);
    }

    /**
     * Shared rule F7: a letter with its combining mark is text a reader sees, with nothing
     * beside it too, and is sent as it is.
     */
    public function testALetterWithACombiningMarkAloneIsSent(): void
    {
        $this->configure();
        $id = $this->post("Za\u{0301}");

        self::assertTrue($this->pending($id));
        self::assertNull($this->field($id, Meta::ERROR));
        self::assertSame("Za\u{0301}", $this->sentBody()['elementy'][0]['tekst']);
    }

    public function testAnImagesAltIsSentBesideTheCommentsOwnText(): void
    {
        $this->configure();
        $id = $this->post('Zobacz <img src="https://obrazek.example/a.png" alt="foto" /> z wakacji');

        self::assertTrue($this->pending($id));
        self::assertSame(['Zobacz', 'foto', 'z', 'wakacji'],
            preg_split('/\s+/u', $this->sentBody()['elementy'][0]['tekst']), 'the alt in its place, beside the words');
    }

    public function testALongCommentIsMarkedAsCut(): void
    {
        $this->configure();
        $long = $this->post(str_repeat('x', Text::MAX_CHARS + 1));
        $exact = $this->post(str_repeat('y', Text::MAX_CHARS));
        // What counts is the plain text: markup around 3000 characters does not cut it.
        $marked = $this->post('<p><b>' . str_repeat('z', Text::MAX_CHARS) . '</b></p>');

        self::assertSame('1', $this->field($long, Meta::CUT));
        self::assertNull($this->field($exact, Meta::CUT));
        self::assertNull($this->field($marked, Meta::CUT));
    }

    public function testNothingAboutTheAuthorTravels(): void
    {
        $this->configure();
        $this->post('Komentarz bez danych autora.', 1, [
            'comment_author'       => 'Autorka Testowa',
            'comment_author_email' => 'autorka@example.invalid',
            'comment_author_IP'    => '198.51.100.23',
            'comment_author_url'   => 'https://autorka.example',
            'user_id'              => 42,
        ]);

        $raw = WpStub::$requests[0]['args']['body'];
        foreach (['Autorka Testowa', 'autorka@example.invalid', '198.51.100.23', 'autorka.example', '"42"', ':42'] as $personal) {
            self::assertStringNotContainsString($personal, $raw);
        }
        self::assertSame(['links', 'author_first_post'], array_keys($this->sentBody()['elementy'][0]['meta']));
    }

    public function testTheFirstPostSignalCountsOnlyApprovedEarlierComments(): void
    {
        $this->configure();
        WpStub::insertComment(['comment_author_email' => 'staly@example.invalid', 'comment_approved' => '1']);
        WpStub::insertComment(['comment_author_email' => 'nowy@example.invalid', 'comment_approved' => 'spam']);
        WpStub::insertComment(['user_id' => '7', 'comment_approved' => '1']);

        $this->post('Stały bywalec.', 1, ['comment_author_email' => 'staly@example.invalid']);
        $this->post('Nowy gość.', 1, ['comment_author_email' => 'nowy@example.invalid']);
        $this->post('Zalogowany z historią.', 1, ['user_id' => 7, 'comment_author_email' => 'inny@example.invalid']);

        self::assertFalse($this->sentBody(0)['elementy'][0]['meta']['author_first_post']);
        self::assertTrue($this->sentBody(1)['elementy'][0]['meta']['author_first_post']);
        self::assertFalse($this->sentBody(2)['elementy'][0]['meta']['author_first_post']);
    }

    public function testTheTextIsPlainTrimmedAndCutAtThreeThousandCharacters(): void
    {
        $this->configure();
        // Multi-byte characters: the cut counts characters, not bytes.
        $long = str_repeat('ż', 2990) . ' <b>' . str_repeat('ź', 20) . '</b>';
        $this->post("  \n <p>" . $long . "</p> &amp; koniec \n ");

        $text = $this->sentBody()['elementy'][0]['tekst'];
        self::assertSame('1', $this->field(1, Meta::CUT));
        self::assertSame(Text::MAX_CHARS, mb_strlen($text, 'UTF-8'));
        self::assertSame(str_repeat('ż', 2990) . ' ' . str_repeat('ź', 9), $text);
        self::assertStringNotContainsString('<', $text);

        $this->post('<script>alert(1)</script>Tom &amp; Jerry &lt;3&nbsp;');
        self::assertSame('Tom & Jerry <3', $this->sentBody()['elementy'][0]['tekst']);
    }

    public function testCommentsThePluginDoesNotModerateAreLeftAsWordPressDecided(): void
    {
        $this->configure();
        WpStub::$userCaps[5] = ['moderate_comments'];

        $moderator = $this->post('Odpowiedź moderatora.', 1, ['user_id' => 5]);
        $spam = $this->post('Spam wykryty przez inną wtyczkę.', 'spam');
        $trash = $this->post('Treść z czarnej listy.', 'trash');
        $pingback = $this->post('Pingback z innej strony.', 1, ['comment_type' => 'pingback']);

        self::assertSame('1', $this->field($moderator, 'comment_approved'));
        self::assertSame('spam', $this->field($spam, 'comment_approved'));
        self::assertSame('trash', $this->field($trash, 'comment_approved'));
        self::assertSame('1', $this->field($pingback, 'comment_approved'));
        self::assertSame([], WpStub::$requests);
        foreach ([$moderator, $spam, $trash, $pingback] as $id) {
            self::assertNull($this->field($id, Meta::STATUS));
        }
    }

    public function testAnErrorFromAnEarlierFilterIsPassedThrough(): void
    {
        $this->configure();
        $error = new \WP_Error('comment_flood', 'Za szybko.');
        self::assertSame($error, apply_filters('pre_comment_approved', $error, ['comment_type' => 'comment']));
    }

    public function testNothingIsHeldWhileThePluginIsOff(): void
    {
        $this->configure(['enabled' => false]);
        $off = $this->post('Wtyczka wyłączona.');

        self::assertSame('1', $this->field($off, 'comment_approved'));
        self::assertNull($this->field($off, Meta::STATUS));
        self::assertSame([], WpStub::$requests);
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function unusableConfigurations(): array
    {
        return [
            'no secret'          => [self::KEY, ''],
            'a secret too short' => [self::KEY, 'krotki'],
            'no key'             => ['', self::SECRET],
            'a malformed key'    => ['sk-nie-ten-format', self::SECRET],
        ];
    }

    /**
     * @dataProvider unusableConfigurations
     */
    public function testSwitchedOnWithoutAUsableKeyOrSecretEveryNewCommentGetsTheFailureMode(string $key, string $secret): void
    {
        foreach ([Settings::FAIL_CLOSED => '0', Settings::FAIL_OPEN => '1'] as $mode => $approved) {
            $this->configure(['failure_mode' => $mode]);
            WpStub::$options[Settings::KEY_OPTION] = $key;
            WpStub::$options[Settings::SECRET_OPTION] = $secret;

            $id = $this->post('Komentarz przy niepełnej konfiguracji.');

            self::assertSame($approved, $this->field($id, 'comment_approved'), $mode);
            self::assertSame(Meta::UNASSESSED, $this->field($id, Meta::STATUS));
            self::assertSame(Meta::ERROR_NOT_CONFIGURED, $this->field($id, Meta::ERROR));
        }
        self::assertSame([], WpStub::$requests, 'nothing leaves the site');
    }

    public function testACommentWordPressItselfHeldIsRecordedAsSuch(): void
    {
        $this->configure();
        $id = $this->post('Komentarz wstrzymany przez reguły WordPressa.', 0);

        self::assertSame('0', $this->field($id, Meta::WP_APPROVED));
        self::assertTrue($this->pending($id));
    }

    public function testWordPressesOwnDecisionIsTheLastRunOfTheFilter(): void
    {
        $this->configure();
        // A rule that holds the comment only once its data is filtered (the second run).
        $runs = 0;
        add_filter('pre_comment_approved', static function ($approved) use (&$runs) {
            $runs++;
            return $runs >= 2 ? 0 : $approved;
        }, 10);

        $id = $this->post('Komentarz sprawdzany dwa razy.');

        self::assertSame(2, $runs);
        self::assertSame('0', $this->field($id, Meta::WP_APPROVED));
        $this->deliver(self::verdict($id, 'bezpieczne'));
        self::assertSame('0', $this->field($id, 'comment_approved'), 'never published past WordPress\'s own hold');
    }

    public function testAStatusChangedByALaterFilterIsNotTheirs(): void
    {
        $this->configure();
        add_filter('pre_comment_approved', static function () {
            return 'spam';
        }, 1000);
        $id = $this->post('Inna wtyczka zmieniła zdanie po nas.');

        self::assertNull($this->field($id, Meta::STATUS));
        self::assertSame([], WpStub::$requests);
    }

    public function testACommentPostedOverTheRestApiIsSentToo(): void
    {
        $this->configure();
        $data = ['comment_content' => 'Komentarz z aplikacji.', 'comment_type' => 'comment', 'user_id' => 0];
        $approved = apply_filters('pre_comment_approved', 1, $data);
        $id = WpStub::insertComment(['comment_approved' => (string)$approved] + $data);
        do_action('rest_insert_comment', WpStub::commentObject($id), new \WP_REST_Request('POST'), true);

        self::assertTrue($this->pending($id));
        self::assertSame('wp:' . $id, $this->sentBody()['elementy'][0]['id']);
    }

    /**
     * @return array<string,array{0:mixed,1:int,2:string,3:string}> The status asked for, what
     *     WordPress decided, the verdict ('' for none in time, under fail-open) and what it leaves.
     */
    public static function createdOverRest(): array
    {
        return [
            'hold, a safe verdict'         => ['hold', 1, 'bezpieczne', '0'],
            'its other name'               => ['0', 1, 'bezpieczne', '0'],
            'hold, a masked text'          => ['hold', 1, 'ocenzurowane', '0'],
            'hold, no verdict in time'     => ['hold', 1, '', '0'],
            'no status, a safe verdict'    => [null, 1, 'bezpieczne', '1'],
            'no status, a masked text'     => [null, 1, 'ocenzurowane', '1'],
            'no status, no verdict'        => [null, 1, '', '1'],
            'another status'               => ['approved', 1, 'bezpieczne', '1'],
            'no status, held by WordPress' => [null, 0, 'bezpieczne', '0'],
        ];
    }

    /**
     * Written for somebody else over the REST API: a hold asked for stands, and the plugin's own
     * hold ends with the verdict (shared rule S7).
     *
     * @dataProvider createdOverRest
     * @param mixed $status
     */
    public function testAHoldAskedForWithANewCommentStands($status, int $wordpress, string $verdict, string $approved): void
    {
        $this->configure(['failure_mode' => Settings::FAIL_OPEN, 'censored_mode' => Settings::CENSORED_PUBLISH]);
        $data = ['comment_content' => 'Komentarz testowy za kogoś.', 'comment_type' => 'comment', 'user_id' => 9];
        $id = WpStub::insertComment(['comment_approved' => (string)apply_filters('pre_comment_approved', $wordpress, $data)] + $data);
        $request = new \WP_REST_Request('POST', '/wp/v2/comments');
        $request->set_param('status', $status);
        do_action('rest_insert_comment', WpStub::commentObject($id), $request, true);
        self::assertTrue($this->pending($id));
        self::assertSame('wp:' . $id, $this->sentBody()['elementy'][0]['id'], 'sent either way');

        if ($verdict === '') {
            $this->now += Settings::DEFAULT_TIMEOUT_MIN * 60;
            do_action('minos_moderation_sweep');
        } else {
            self::assertSame(200, $this->deliver(self::verdict($id, $verdict,
                $verdict === 'ocenzurowane' ? ['ocenzurowany' => 'Komentarz ███████ za kogoś.'] : [])));
        }

        self::assertSame([$approved, $verdict === '' ? Meta::UNASSESSED : $verdict],
            [$this->field($id, 'comment_approved'), $this->field($id, Meta::STATUS)]);
    }

    /** A hold asked for says nothing about a comment the plugin does not moderate. */
    public function testAHoldAskedForWithACommentThePluginDoesNotModerateSendsNothing(): void
    {
        $this->configure();
        WpStub::$userCaps[7] = ['moderate_comments'];
        $data = ['comment_content' => 'Komentarz moderatora.', 'comment_type' => 'comment', 'user_id' => 7];
        self::assertSame(1, apply_filters('pre_comment_approved', 1, $data), 'the scenario: not held by the plugin');
        $id = WpStub::insertComment(['comment_approved' => '0'] + $data);
        $request = new \WP_REST_Request('POST', '/wp/v2/comments');
        $request->set_param('status', 'hold');
        do_action('rest_insert_comment', WpStub::commentObject($id), $request, true);

        self::assertNull($this->field($id, Meta::STATUS));
        self::assertSame([], WpStub::$requests);
    }

    public function testAFullQueueRetriesAfterTheGatewaysPause(): void
    {
        $this->configure();
        WpStub::answer(429, ['blad' => ['kod' => 'kolejka_pelna', 'komunikat' => 'Kolejka ocen jest pełna.', 'ponow_za_s' => 45]]);
        $id = $this->post('Komentarz w czasie pełnej kolejki.');

        self::assertTrue($this->pending($id));
        self::assertSame('0', $this->field($id, 'comment_approved'));
        self::assertNull($this->field($id, Meta::SUBMITTED_AT));
        self::assertSame((string)($this->now + 45), $this->field($id, Meta::RETRY_AT));
        self::assertSame([['at' => $this->now + 45, 'hook' => Submission::HOOK_RETRY, 'args' => [$id], 'recurrence' => null]],
            self::events(Submission::HOOK_RETRY));
        self::assertSame('kolejka_pelna', $this->plugin->log->entries()[0]['code']);
        self::assertNull($this->plugin->log->lastConfigError(), 'a full queue is not a configuration error');
    }

    public function testADailyLimitTellsTheAdministratorUntilWhenAndAppliesTheFailureModeAtOnce(): void
    {
        foreach ([Settings::FAIL_CLOSED => '0', Settings::FAIL_OPEN => '1'] as $mode => $approved) {
            $this->setUp();
            $this->configure(['failure_mode' => $mode]);
            WpStub::answer(429, ['blad' => ['kod' => 'limit_dobowy_klucza',
                'komunikat' => self::KEY . ' Poufny komentarz', 'ponow_za_s' => 36000]]);

            $id = $this->post('Poufny komentarz po wyczerpaniu limitu.');

            // The gateway refuses for ten hours, the timeout is twenty minutes: no waiting.
            self::assertSame(Meta::UNASSESSED, $this->field($id, Meta::STATUS), $mode);
            self::assertSame($approved, $this->field($id, 'comment_approved'), $mode);
            self::assertSame('limit_dobowy_klucza', $this->field($id, Meta::ERROR));
            self::assertSame([], self::events(Submission::HOOK_RETRY), 'not retried after 19 minutes either');

            $hour = wp_date('H:i', $this->now + 36000);
            foreach (['notices' => $this->adminNotices(), 'settings page' => $this->settingsPage()] as $where => $html) {
                self::assertStringContainsString('dzienny limit', $html, $where);
                self::assertStringContainsString($hour, $html, $where);
                foreach ([self::KEY, substr(self::KEY, 0, 12), 'Poufny'] as $secret) {
                    self::assertStringNotContainsString($secret, $html, $where);
                }
            }
            self::assertNull($this->plugin->log->lastConfigError(), 'not a configuration error');

            // A comment written during the pause is not sent, and gets the failure mode at
            // once: the gateway said it refuses until after its timeout.
            $this->now += 3600;
            $next = $this->post('Komentarz w czasie wyczerpanego limitu.');
            self::assertCount(1, WpStub::$requests, $mode);
            self::assertSame([Meta::UNASSESSED, $approved, 'limit_dobowy_klucza'],
                [$this->field($next, Meta::STATUS), $this->field($next, 'comment_approved'), $this->field($next, Meta::ERROR)], $mode);
            self::assertStringContainsString('dzienny limit', $this->adminNotices(), 'still running');
        }
    }

    public function testAnAcceptedCommentEndsThePauseAndItsNotice(): void
    {
        $this->configure();
        // Another request's answer stores the daily limit while this comment's request is on
        // its way (two authors at once); the gateway then takes this comment.
        add_filter('pre_http_request', function ($pre, $args) {
            $this->plugin->log->pause('limit_dobowy_klucza', $this->now + 36000, true);
            return WpStub::accepted($args);
        }, 10, 2);
        $id = $this->post('Komentarz przyjęty tuż po odmowie innego.');

        self::assertSame((string)$this->now, $this->field($id, Meta::SUBMITTED_AT));
        self::assertNull($this->plugin->log->sendingPause(), 'the gateway takes comments again');
        self::assertStringNotContainsString('dzienny limit', $this->adminNotices());
        self::assertStringNotContainsString('dzienny limit', $this->settingsPage());
    }

    public function testAnOverloadShowsItsOwnShorterHourAndTheCommentWaits(): void
    {
        $this->configure();
        WpStub::answer(429, ['blad' => ['kod' => 'limit_globalny_b2b', 'ponow_za_s' => 600]]);

        $id = $this->post('Komentarz w czasie przeciążenia bramy.');

        self::assertTrue($this->pending($id), 'ten minutes end before the timeout: retried');
        self::assertSame((string)($this->now + 600), $this->field($id, Meta::RETRY_AT));
        $html = $this->adminNotices();
        self::assertStringContainsString('przeciążona', $html);
        self::assertStringContainsString(wp_date('H:i', $this->now + 600), $html);

        $this->now += 601;
        self::assertStringNotContainsString('przeciążona', $this->adminNotices(), 'gone once the moment passed');
    }

    public function testEveryOtherPauseIsShownWithItsCodeAndItsEnd(): void
    {
        $this->configure();
        WpStub::answer(429, ['blad' => ['kod' => 'limit_minutowy_klucza', 'ponow_za_s' => 30, 'komunikat' => self::KEY]]);
        $this->post('Limit minutowy.');
        foreach (['notices' => $this->adminNotices(), 'settings page' => $this->settingsPage()] as $where => $html) {
            self::assertStringContainsString('limit_minutowy_klucza', $html, $where);
            self::assertStringContainsString(wp_date('H:i', $this->now + 30), $html, $where);
            self::assertStringNotContainsString(substr(self::KEY, 0, 12), $html, $where);
        }

        $this->now += 30;
        WpStub::networkFailure();
        $this->post('Brama nie odpowiada.');
        self::assertCount(2, WpStub::$requests);
        $pause = $this->plugin->log->pausedUntil();
        self::assertIsArray($pause);
        self::assertSame([Log::PAUSE_WAIT, null], [$pause['kind'], $pause['code']], 'shown without a code');
        self::assertStringContainsString(wp_date('H:i', $this->now + Submission::FIRST_BACKOFF_S), $this->adminNotices());
    }

    public function testTheGatewaysPauseIsComparedAsGivenNotAsTheRetryIsCapped(): void
    {
        $this->configure(['timeout_min' => Settings::MAX_TIMEOUT_MIN]);
        WpStub::answer(429, ['blad' => ['kod' => 'limit_dobowy_klucza', 'ponow_za_s' => 90000]]);
        $late = $this->post('Pauza dłuższa niż doba i niż czas oczekiwania.');
        self::assertSame($this->now + Log::MAX_PAUSE_S, $this->plugin->log->pausedUntil()['until'],
            'the pause kept is at most a day; the comment was judged by the 25 hours the gateway gave');
        self::assertSame(Meta::UNASSESSED, $this->field($late, Meta::STATUS));
        // During that pause a comment with a day's timeout gets the failure mode at once too.
        $during = $this->post('Komentarz w czasie pauzy dłuższej niż doba.');
        self::assertSame(Meta::UNASSESSED, $this->field($during, Meta::STATUS));
        self::assertCount(1, WpStub::$requests);

        $this->setUp();
        $this->configure(['timeout_min' => Settings::MAX_TIMEOUT_MIN]);
        WpStub::answer(429, ['blad' => ['kod' => 'limit_dobowy_klucza', 'ponow_za_s' => 3600]]);
        $soon = $this->post('Pauza godzinna przy dobowym czasie oczekiwania.');
        $during = $this->post('Komentarz w czasie pauzy godzinnej.');

        foreach ([$soon, $during] as $id) {
            self::assertTrue($this->pending($id), 'an hour ends before a day: it waits');
            self::assertSame((string)($this->now + 3600), $this->field($id, Meta::RETRY_AT));
        }
    }

    public function testWithoutAPauseTheBackoffDoublesFromAMinute(): void
    {
        $this->configure();
        WpStub::answer(503, ['blad' => ['kod' => 'kolejka_niedostepna', 'komunikat' => 'Kolejka ocen jest chwilowo niedostępna.']]);
        $id = $this->post('Komentarz w czasie awarii kolejki.');
        self::assertSame((string)($this->now + 60), $this->field($id, Meta::RETRY_AT));

        WpStub::networkFailure();
        $this->now += 60;
        do_action(Submission::HOOK_RETRY, $id);
        self::assertSame((string)($this->now + 120), $this->field($id, Meta::RETRY_AT));
        self::assertCount(2, WpStub::$requests);

        WpStub::answer(502);
        $this->now += 120;
        do_action(Submission::HOOK_RETRY, $id);
        self::assertSame((string)($this->now + 240), $this->field($id, Meta::RETRY_AT));
        self::assertSame('3', $this->field($id, Meta::ATTEMPTS));
    }

    public function testARetryThatSucceedsEndsTheBackoff(): void
    {
        $this->configure();
        WpStub::networkFailure();
        $id = $this->post('Komentarz, który przejdzie za drugim razem.');

        $this->now += 60;
        do_action(Submission::HOOK_RETRY, $id);

        self::assertTrue($this->pending($id));
        self::assertSame((string)$this->now, $this->field($id, Meta::SUBMITTED_AT));
        self::assertNull($this->field($id, Meta::RETRY_AT));
        self::assertNull($this->field($id, Meta::ATTEMPTS));
    }

    public function testARetryThatIsNotDueOrNotPendingSendsNothing(): void
    {
        $this->configure();
        $accepted = $this->post('Komentarz już przyjęty.');
        WpStub::networkFailure();
        $id = $this->post('Komentarz czekający na ponowienie.');

        do_action(Submission::HOOK_RETRY, $id);
        self::assertCount(2, WpStub::$requests, 'not due yet');
        do_action(Submission::HOOK_RETRY, $accepted);
        self::assertCount(2, WpStub::$requests, 'accepted already');
    }

    /**
     * @return array<string,array{0:int,1:string|null,2:string}>
     */
    public static function configurationErrors(): array
    {
        return [
            'unknown key'         => [401, 'brak_klucza', 'brak_klucza'],
            'no webhook'          => [403, 'brak_webhooka', 'brak_webhooka'],
            'profile not allowed' => [403, 'profil_niedozwolony', 'profil_niedozwolony'],
            'B2B off'             => [404, 'nie_znaleziono', 'nie_znaleziono'],
        ];
    }

    /**
     * @dataProvider configurationErrors
     */
    public function testAConfigurationErrorAppliesTheFailureModeAndTellsTheAdministrator(int $status, ?string $code, string $recorded): void
    {
        $this->configure(['failure_mode' => Settings::FAIL_CLOSED]);
        WpStub::answer($status, $code === null ? [] : ['blad' => ['kod' => $code, 'komunikat' => 'Odmowa.']]);
        $id = $this->post('Komentarz odrzucony przez bramę.');

        self::assertSame(Meta::UNASSESSED, $this->field($id, Meta::STATUS));
        self::assertSame($recorded, $this->field($id, Meta::ERROR));
        self::assertSame('0', $this->field($id, 'comment_approved'));
        self::assertSame([], self::events(Submission::HOOK_RETRY), 'retrying will not help');
        self::assertSame(['time' => $this->now, 'http' => $status, 'code' => $code], $this->plugin->log->lastConfigError());
    }

    public function testAConfigurationErrorPublishesUnderFailOpen(): void
    {
        $this->configure(['failure_mode' => Settings::FAIL_OPEN]);
        WpStub::answer(401, ['blad' => ['kod' => 'brak_klucza', 'komunikat' => 'Ta trasa wymaga klucza B2B.']]);
        $id = $this->post('Komentarz przy złym kluczu.');

        self::assertSame('1', $this->field($id, 'comment_approved'));
        self::assertSame(Meta::UNASSESSED, $this->field($id, Meta::STATUS));
    }

    public function testAnAcceptedCommentClearsTheConfigurationError(): void
    {
        $this->configure();
        WpStub::answer(401, ['blad' => ['kod' => 'brak_klucza', 'komunikat' => 'Ta trasa wymaga klucza B2B.']]);
        $this->post('Przed poprawką klucza.');
        self::assertNotNull($this->plugin->log->lastConfigError());

        $this->post('Po poprawce klucza.');
        self::assertNull($this->plugin->log->lastConfigError());
    }

    public function testNeitherTheKeyNorTheSecretNorTheContentReachesTheLog(): void
    {
        $this->configure();
        WpStub::answer(403, ['blad' => ['kod' => 'brak_webhooka', 'komunikat' => self::KEY . ' Poufny komentarz']]);
        $this->post('Poufny komentarz testowy.');
        WpStub::answer(429, ['blad' => ['kod' => '<script>' . self::SECRET, 'ponow_za_s' => 5]]);
        $this->post('Drugi poufny komentarz.');

        $stored = json_encode([WpStub::$options[Log::OPTION], WpStub::$options[Log::CONFIG_ERROR_OPTION],
            WpStub::$options[Log::PAUSE_OPTION]]);
        self::assertStringContainsString('brak_webhooka', $stored, 'the log must hold the code');
        foreach ([self::KEY, self::SECRET, 'Poufny', 'script'] as $secret) {
            self::assertStringNotContainsString($secret, $stored);
        }
        self::assertFalse(WpStub::$autoload[Log::OPTION], 'the log is not loaded on every request');
    }

    public function testTheLogKeepsItsLastEntriesOnly(): void
    {
        $this->configure();
        for ($i = 0; $i < Log::MAX_ENTRIES + 5; $i++) {
            WpStub::answer(429, ['blad' => ['kod' => 'limit_minutowy_klucza', 'ponow_za_s' => 30]]);
            $this->post('Komentarz numer ' . $i . '.');
            $this->now += 30;
        }
        self::assertCount(Log::MAX_ENTRIES + 5, WpStub::$requests, 'each was sent after the pause before it');
        self::assertCount(Log::MAX_ENTRIES, $this->plugin->log->entries());
    }

    /**
     * @return array<string,array{0:string,1:string,2:string}> Content, failure mode, `comment_approved`.
     */
    public static function nothingToAssess(): array
    {
        $link = '<a href="https://kasyno.example/bonus">&nbsp;</a>';
        $image = '<img src="https://obrazek.example/a.png" />';
        // Shared rule F7: an image is not text, and its `alt` or `title` alone is no text to
        // assess; neither is the `title` of a link with a blank text.
        $described = '<img src="https://obrazek.example/a.png" alt="foto" />';
        $titled = '<p><img src="https://obrazek.example/a.png" alt="foto" title="wakacje" /></p>';
        $blankLink = '<a href="https://kasyno.example/bonus" title="kup teraz">&nbsp;</a>';
        return [
            'a link with a blank text, fail-closed' => [$link, Settings::FAIL_CLOSED, '0'],
            'a link with a blank text, fail-open'   => [$link, Settings::FAIL_OPEN, '1'],
            'an image without alt, fail-closed'     => [$image, Settings::FAIL_CLOSED, '0'],
            'an image with alt, fail-closed'        => [$described, Settings::FAIL_CLOSED, '0'],
            'an image with alt, fail-open'          => [$described, Settings::FAIL_OPEN, '1'],
            'an image with alt and title'           => [$titled, Settings::FAIL_CLOSED, '0'],
            'a blank link with a title'             => [$blankLink, Settings::FAIL_CLOSED, '0'],
            // Shared rule F7: a mark with nothing to combine with is no text, on its own too.
            'a lone combining grapheme joiner'      => ["\u{034F}", Settings::FAIL_CLOSED, '0'],
            'a lone variation selector, fail-open'  => ['&#65039;', Settings::FAIL_OPEN, '1'],
            'lone marks between spaces'             => [" \u{FE0F} \u{034F}\u{0301} ", Settings::FAIL_CLOSED, '0'],
        ] + self::invisibleOnly();
    }

    /**
     * An image with and without `alt`, and a blank link with a `title`, each beside nothing
     * but one character a reader does not see: still no text of its own.
     *
     * @return array<string,array{0:string,1:string,2:string}>
     */
    private static function invisibleOnly(): array
    {
        $cases = [];
        $invisible = ['a zero-width space' => '&#8203;', 'a soft hyphen' => '&shy;', 'a word joiner' => '&#8288;',
            'a byte order mark' => '&#65279;', 'a Hangul filler' => '&#12644;',
            'a lone combining grapheme joiner' => '&#847;', 'a lone variation selector' => "\u{FE0F}"];
        foreach ($invisible as $name => $character) {
            $cases["an image with alt and {$name}"] = ['<img src="https://obrazek.example/a.png" alt="ładny kot" />'
                . $character, Settings::FAIL_CLOSED, '0'];
            $cases["an image without alt and {$name}"] = ['<img src="https://obrazek.example/a.png" />' . $character,
                Settings::FAIL_OPEN, '1'];
            $cases["a blank link with a title and {$name}"] = ['<a href="https://kasyno.example/bonus" title="kup teraz">'
                . $character . '</a>', Settings::FAIL_CLOSED, '0'];
        }
        return $cases;
    }

    /**
     * Audit reproduction R4 the other way round: a link only a robot reads, with no text to
     * assess, was published under fail-open with nothing to tell it from an assessed one.
     * Shared rule F7: held, the failure mode at once, no request, and the reason shown.
     *
     * @dataProvider nothingToAssess
     */
    public function testACommentWithNoTextToAssessGetsTheFailureModeAtOnceAndSaysWhy(string $content, string $mode, string $approved): void
    {
        $this->configure(['failure_mode' => $mode]);
        $id = $this->post($content);

        self::assertSame([], WpStub::$requests, 'nothing to assess: no request');
        self::assertSame(Meta::UNASSESSED, $this->field($id, Meta::STATUS));
        self::assertSame($approved, $this->field($id, 'comment_approved'));
        self::assertSame(Meta::ERROR_NO_TEXT, $this->field($id, Meta::ERROR));
        self::assertNull($this->field($id, Meta::WAITING), 'settled at once');
        $column = $this->column($id);
        self::assertStringContainsString('brak tekstu do oceny', $column, 'the moderator sees why');
        if ($mode === Settings::FAIL_OPEN) {
            self::assertSame('1', $this->field($id, Meta::AUTO_PUBLISHED), 'marked as the plugin\'s fail-open publication');
            self::assertStringContainsString('opublikowano bez oceny', $column);
            self::assertStringNotContainsString('spóźniony werdykt', $column, 'nothing was sent, so no verdict is on its way');
            return;
        }
        self::assertSame([[$id]], array_column(self::events(Outcome::HOOK_NOTIFY), 'args'), 'the moderator is told');
    }

    /**
     * @param int $id A comment.
     * @return string Its "Minos" column, as a moderator sees it.
     */
    private function column(int $id): string
    {
        ob_start();
        (new CommentsScreen($this->plugin->wp, $this->plugin->settings, $this->plugin->log))->renderColumn('minos', $id);
        return (string)ob_get_clean();
    }

    /**
     * @return string The admin notices an administrator sees on any screen.
     */
    private function adminNotices(): string
    {
        WpStub::$currentUser = 1;
        WpStub::$userCaps[1] = ['manage_options'];
        ob_start();
        (new CommentsScreen($this->plugin->wp, $this->plugin->settings, $this->plugin->log))->renderNotices();
        return (string)ob_get_clean();
    }

    /**
     * @return string Settings → Minos, as an administrator sees it.
     */
    private function settingsPage(): string
    {
        WpStub::$currentUser = 1;
        WpStub::$userCaps[1] = ['manage_options'];
        ob_start();
        (new SettingsPage($this->plugin->settings, $this->plugin->log, $this->plugin->receiver, $this->plugin->stats, $this->plugin->reports))->render();
        return (string)ob_get_clean();
    }

    public function testTheModeratorsEmailWaitsForTheVerdict(): void
    {
        $this->configure();
        $id = $this->post('Komentarz czekający na ocenę.');
        wp_new_comment_notify_moderator($id);

        self::assertSame([], WpStub::$emails, 'no "awaiting moderation" e-mail while the verdict is on its way');
    }
}
