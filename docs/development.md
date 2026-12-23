# Developing Minos for WordPress

The administrator's manual is `README.md` (Polish). This page is for developers.

## Layout

| Path | What |
|---|---|
| `minos-moderation.php` | The plugin header and bootstrap: loads `vendor/autoload.php`, calls `Plugin::boot()`. |
| `uninstall.php` | Runs `Uninstaller` when the plugin is deleted: in every site of the installation the consent is withdrawn, then the data goes. |
| `src/Plugin.php` | Builds the objects and hooks them into WordPress (priorities live here). |
| `src/Platform.php` | The one adapter: every WordPress function the logic calls. |
| `src/Settings.php` | The settings, normalised to known values; the key and secret options. |
| `src/Submission.php` | `pre_comment_approved` → hold; `comment_post` / `rest_insert_comment` → `POST /api/v1/b2b/oceny`; the answers, the shared pause and the retries in batches of up to 20. |
| `src/Receiver.php` | The REST webhook `minos/v1/webhook`: `404` while switched off; raw body, `Signature::verify`, `WebhookPayload::parse`, dedupe. |
| `src/Outcome.php` | Applies a verdict (on time or late) or the failure mode; verified masked writes; the held-back moderator e-mail. |
| `src/Sweeper.php` | WP-Cron every 5 minutes: the receive timeout and due retries (at most 5 requests a run). |
| `src/Retention.php` | WP-Cron hourly: the `_minos_*` meta of a comment settled 30 days ago goes, and the mark of a text handed over 30 days ago (shared rule A8). |
| `src/RelayedMark.php` | The value of `_minos_przekazany`: when a comment's text was handed to the review, under which key and item id. |
| `src/Text.php` | Plain text for the gateway (strip, keep `title`/`alt` text, block tags as line breaks, decode, trim, cut at 3000), link domains, whether a masked text fits, and back to safe HTML. |
| `src/Upgrade.php` | Brings data an earlier version stored up to date, once per site (`minos_moderation_schema`). |
| `src/Log.php` | The administrator's error log: codes and statuses, never content or secrets; the shared pause. |
| `src/Decisions.php` | A moderator's decision against a verdict becomes a report, once (R1, R2, R5). |
| `src/ReportQueue.php` | What waits for the report routes: reports, withdrawals, and the keys a text left under; one non-autoloaded option a row. |
| `src/ReportSender.php` | WP-Cron every 5 minutes: `POST /api/v1/b2b/zgloszenia/wycofanie` (whatever the switch), then `POST /api/v1/b2b/zgloszenia`, and what each answer means (R3, R4, R6). |
| `src/Consent.php` | Takes the consent back: the setting switched off, one comment, deactivation, uninstall (R6, R7). |
| `src/Stats.php` | The last 7 days on the settings page: comments per outcome, P50/P95 of the time from `202` to the verdict, from the meta the plugin keeps. |
| `src/Notice.php` | The privacy (RODO) notice under the comment form. |
| `src/Admin/` | Settings → Minos, the "Minos" comments column, the admin notices, and what they say about reports and the consent (`ReportsScreen`). |
| `src/Meta.php` | Every `_minos_*` comment meta key (all removed on uninstall). |
| `tests/stubs/wordpress.php` | Hand-written stubs of the WordPress functions the plugin calls. |
| `tests/Support/BuiltInServer.php` | PHP's built-in server for the tests over HTTP: it counts as started only when it says so itself, never because its port answers. |
| `tests/Unit/` | The real handlers on the stubs. |
| `tests/EndToEnd/` | The plugin against the mock gateway over real HTTP. |
| `tests/Integration/` | The plugin on a real WordPress and its test library (`phpunit-integration.xml.dist`, installed by `bin/install-wp-tests.sh`), against the mock gateway. |
| `tests/Repo/` | The Claude Code rules (their checker also runs on `fixtures/agents/`, agents it must reject) and the PHP 7.4 syntax guard. |
| `bin/build-zip.sh` | Builds `build/minos-moderation.zip` with `vendor/` inside. |
| `.github/workflows/release.yml` | On a `v*` tag: builds the zip, proves it with `.github/scripts/check-release-archive.sh` and attaches it to the GitHub Release. |

## How a comment travels

1. `pre_comment_approved` (priority 999, after the site's rules and spam filters) holds a
   comment the plugin moderates (`0`) and remembers WordPress's own decision (`1` or `0`).
   Not moderated: users with `moderate_comments`, anything WordPress or another plugin set
   to `spam`/`trash` or refused with a `WP_Error`, comment types other than `comment`, and
   everything while the plugin is off or lacks the key or the secret. WordPress 6.7+ runs
   the filter twice per comment; the last run wins.
2. `comment_post` (priority 5, before WordPress's own notifications at 10) or, for the REST
   API which does not fire `comment_post`, `rest_insert_comment` marks it `oczekuje` and
   sends it synchronously (`wp_remote_post`, 10 s, no redirects), unless the shared pause
   runs (step 3). The body in the author's request is one item:
   `{"id":"wp:<ID>","tekst":…,"profil":…,"meta":{"links":…,"link_domains":[…],"author_first_post":…}}`
   (`wp:<ID>.<n>` for the n-th revision, see below)
   (`link_domains` only when the content has links: at most 10 registrable domains, found
   with a short list of second-level suffixes instead of the Public Suffix List). A link is
   a link's `href` or an address in the text (also in `title`/`alt` text, which is sent);
   an image's `src` or `srcset` and a quote's `cite` are not (shared rules F7, S2). A plain
   text over 3000 characters is marked `_minos_cut`.
3. The answer (shared rules F5a, F5b), for every comment of the request:
   - `202` → a comment whose item id is in `przyjete` is accepted; any other is retried
     after its own backoff, and the others are not held up.
   - `429` (any code), `408` (as no answer), `5xx`, a `2xx` other than `202` (something on
     the way answered for the gateway, which took nothing; shared rule F5a), even one with
     every item in `przyjete`, or no answer → the shared pause
     (`Log::pause`, option `minos_moderation_paused`): nothing is sent until the gateway's
     `ponow_za_s` or, without it, a doubling backoff from 60 s (at most an hour, counted
     from the most failed attempts in the request) ends, and never more than a day
     (`Log::MAX_PAUSE_S`): while nothing is sent no `202` can end it. Each comment of the
     request is retried then (a one-off WP-Cron event, plus the sweep as a fallback:
     WordPress refuses a second event for the same comment within ten minutes of one it
     still holds, so a retry moved later than its event is sent by the sweep), but
     gets the failure mode at once when `ponow_za_s` as given (clamped at a year only to
     stay an integer) ends at or after its receive timeout (shared rule F5c). A pause
     running longer is never shortened by the answer to an earlier request; it ends with
     the first `202` that takes a comment, or when the administrator changes the key, the
     secret, the gateway's address or the switch (`Submission::onSettingsSaved`,
     `onCredentialsSaved`).
   - a refusal of one item (`blad.element` with `brak_tekstu`, `limit_dlugosci`,
     `bledny_identyfikator` or `powtorzony_identyfikator`) → that comment gets the failure
     mode, and the others are sent again at once (the gateway took none of them, and such
     a refusal costs the key nothing).
   - anything else (a `3xx`, a `4xx` other than `408` and `429`) → a configuration error for
     every comment of the request: the failure mode, a log entry and an admin notice.

   While the pause runs, a new or edited comment is not sent in the author's or editor's
   request: it stays held with its retry due when the pause ends, or gets the failure mode
   at once when the gateway's own `ponow_za_s` ends at or after its timeout (the plugin's
   backoff never does that). A retry event sends its comment first, with the other due
   ones, up to 20 items a request (`Submission::MAX_ITEMS`); the sweep sends due retries
   in at most `Sweeper::MAX_REQUESTS` (5) HTTP requests, a request sent again after a
   refused item counted too (a retry event: one). Both stop at the first answer that asks
   to wait, and both find the due retries by the meta key `_minos_retry_at` alone (set
   until the `202` or the settlement), so comments that only wait for their verdict never
   crowd them out. Every pause is shown until T on every admin screen and the settings
   page: a daily limit (`limit_dobowy_klucza`) and an overload (`limit_globalny_b2b`,
   `kolejka_pelna`) with their own words, any other with its code.
4. The webhook applies the verdict to a comment still marked `oczekuje`, or to one the
   failure mode published or held after the timeout and nobody touched since
   (`_minos_auto_published`, `_minos_auto_held`), when the verdict is for the
   comment's current revision (`_minos_revision`) and the comment still reads as the text
   that was sent (`_minos_sent_hash`); anything else gets `200` and nothing else, and a
   comment whose text changed is reopened as its next revision, which WP-Cron sends (the
   webhook never calls the gateway before it answers). The moderator's e-mail
   WordPress held back goes out from WP-Cron.
5. The sweep gives the failure mode to a comment that waited past the timeout (at least
   20 minutes), counted from the gateway's `202`, or from the hold while it was never
   accepted. It finds waiting comments by the meta key `_minos_waiting` alone, set while a
   comment waits and removed when it is settled, never by a meta value (`_minos_status`
   stays, and grows with every comment ever assessed), and the due retries by
   `_minos_retry_at` alone (step 3). Each window is the oldest `Sweeper::BATCH` (200), so
   the timeout is checked in both: under a larger backlog the oldest waiting comments may
   all be ones the gateway accepted late and still in time, while newer ones it never
   accepted are past their timeout; those get the failure mode from the retry window, in
   the same pass.

A delivery the webhook refuses for its signature gets `401` and no reason; the administrator
reads the reason in Settings → Minos (`Log::rejected`, option `minos_moderation_rejected`):
the answer of `Signature::check`, how many (at least) and when, never the body, the header or
the secret. "The clock differs by N s" is said only when the MAC is right at another moment, so
the gateway signed it; N is the smallest tolerance `Signature::check` accepts, because only the
client reads the header. Any other refusal may be anybody's: the count is written at most once
a minute for each reason (`Log::REJECTED_EVERY_S`) and stays out of the log, whose 50 entries a
stranger could otherwise push out. The next accepted delivery or a new secret ends it, as do 7
days.

With `enabled` off the plugin does nothing: no hold, no submission, no retry, no sweep, and
the webhook answers `404`. Waiting comments stay in WordPress's queue for a person. Only the
moderator's e-mail of an outcome applied before, the 30-day retention and a withdrawal of
the consent (R6) still run.
Switched on without a usable key or secret (`Settings::usable`: what the settings form
accepts), the plugin holds every new comment and gives it the failure mode at once
(`brak_konfiguracji` in `_minos_error`), with an error notice on every admin screen (shared
rule F8; a fresh install starts switched off). Switching it on again
(`update_option_minos_moderation_settings`, `Submission::onSettingsSaved`) reopens every
waiting comment as its next revision with a fresh timeout and schedules its retry at once,
so WP-Cron sends them (shared rule F9; at most `RESUME_BATCH`); one a person decided
meanwhile is settled as `nieocenione` and left alone.

Decisions worth knowing before changing anything:

- **The plugin never publishes what WordPress itself would hold.** `_minos_wp_approved`
  records WordPress's decision; publishing (a verdict or fail-open) approves only when it
  is `1`. It is `0` as well for a comment created over the REST API with `status: hold` for
  somebody else (`Submission::onRestInsertComment`; the plugin moderates by the comment's
  author, and core lets only a moderator name a status): sent and annotated, published by a
  person alone.
- **A person's decision stands.** A comment that is no longer held when the verdict comes
  keeps its status; only the verdict is recorded, and its `wsparcie` as the support cue
  noted as one after the decision (below). A comment a person puts back on hold while it
  waits (approved and held, or restored from the trash or from spam) reads like an untouched
  one, so `Outcome::heldByPerson` settles it as `nieocenione` at once. The plugin's own hold
  after an edit is told apart by `Outcome::holdAgain`: `wp_update_comment` fires the
  transition once more after `edit_comment`; any other status change ends that mark. A hold
  asked for while the comment is held already changes no row, so WordPress fires no
  transition: over the REST API `rest_insert_comment` still shows it
  (`Submission::onRestInsertComment`), while the list's bulk action tells nobody, which the
  README says.
- **Late verdicts.** Under fail-open the timeout publishes and sets
  `_minos_auto_published`; a verdict arriving later is applied (`zablokowane` → hold,
  `ocenzurowane` → per setting), except that a comment with `wsparcie` stays published
  (shared rule A7, below). A comment the timeout held gets `_minos_auto_held`, written last,
  and a later verdict applies to it as if it had come in time (shared rule A6), without a
  second moderator's e-mail unless it brings the cue, and without a second failure mode. A
  person's status change clears either mark, so it stands; so does an edit, which sends the
  next revision. A comment held before the update that added the mark waits for a person.
- **The support cue (shared rule A7).** `wsparcie` is recorded as `_minos_wsparcie` = `1`
  whatever the verdict, and a comment that carries it is never marked as spam nor taken
  off the page by the plugin: `zablokowane` holds it whatever `blocked_mode` says
  (`Outcome::action`), and a late verdict leaves a fail-open publication published
  (`Outcome::applyLate`; a fitting mask still replaces its content, one that does not
  waits in `_minos_masked`). The moderators see it in the "Minos" column, in the
  comments screen's notice (comments of the last 7 days) and, for a held comment, in the
  "awaiting moderation" e-mail (`comment_moderation_text`, `Outcome::filterModerationText`).
  Nothing about it goes to the comment's author. WordPress mails that e-mail to the post's
  author too when they may edit the comment, so `comment_moderation_recipients`
  (`Outcome::filterModerationRecipients`, at `PHP_INT_MAX` so no later filter puts the
  author back) takes the comment's address and its account's current one
  (`get_userdata`) off the recipients, compared without case. A guest who types the
  site's address (`admin_email`, in any letter case) as their own takes it off the
  recipients themselves; when nobody is left (such a comment under a post by the
  administrator, whom WordPress mails at that address only), no e-mail goes out, and the
  comment stays held with the cue in the column (`StatusAndMailTest`). The cue goes
  only into an e-mail whose recipients that filter checked in the same request, so a
  replaced `wp_notify_moderator` that skips the filter sends WordPress's text alone.
  The cue is a signal whatever happened to the comment (the owner's decision of
  2026-11-01): a verdict the plugin no longer applies — a person decided (approved, held,
  spammed, trashed or edited the comment) or its text changed since it was sent (an older
  revision, a write without `edit_comment`) — still records its `wsparcie` (`Outcome::supportAfterDecision`, from
  `Receiver::handle`): `_minos_wsparcie` and `_minos_wsparcie_po_decyzji` = `1`, the note
  "after the moderator's decision" in the column and the e-mail, and for a comment that is
  held and no longer waits the moderator's e-mail from WP-Cron. Nothing else of that
  verdict applies (status, content, categories). Once only: a comment that already carries
  the cue gets nothing more, so a repeated delivery adds no second e-mail; the cue is
  written last, so a hook that throws first answers `500` and the redelivery records it.
  A comment that carries the cue from an earlier revision's verdict is treated as one with
  the cue by every later verdict (never spam, never unpublished).
- **Revisions.** A verdict is about the text that was sent. `Submission::onEdit`
  (`edit_comment`) sends a comment again as `wp:<ID>.<n>` (`_minos_revision`, absent = 0,
  fresh `_minos_held_at`) when its text changed while it waited for its verdict, or after
  the timeout left it unassessed (`_minos_timed_out`; a fail-open publication goes back to
  hold, as in the phpBB plugin). An edit of an assessed comment is the editor's decision
  and is not sent (reassessing those is a separate, postponed item). Before every verdict
  the receiver compares `_minos_sent_hash` with the current text; a mismatch (a write
  without `edit_comment`) reopens the next revision instead of applying the verdict, and a
  retry due at once sends it from WP-Cron (`Submission::reassessLater`). The
  plugin's own masked write is not an edit (`Outcome::writing`).
- **Block boundaries.** `Text::plain` turns block tags (`blockquote`, `p`, `div`, `li`,
  `ul`, `ol`, `pre`, `h1`–`h6`, `br`) into line breaks after the `title`/`alt` text is
  taken out, and drops inline tags without a trace: `<blockquote>Zgoda</blockquote>zakazane`
  is sent as two words, `zak<b>a</b>zane` as one. The changed text changes the hash of
  comments in flight during an update; their verdicts then send the next revision instead.
- **No text to assess is the failure mode** (shared rule F7). A comment whose plain
  text is empty (a link with a blank text, an image without `alt`), or whose own text is
  (`Text::ownText`: no text but that of `title` and `alt` attributes, as an image with its
  `alt` or a blank link with a `title`; the gateway assesses no image, and a verdict on its
  `alt` would stand for the image), or holds nothing a reader sees (`Text::hasOwnText`:
  whitespace, separators, format characters such as a zero-width space, a soft hyphen, a
  word joiner or a byte order mark, marks with nothing to combine with such as a lone
  U+034F or U+FE0F (a letter keeps its accent: `e` + U+0301 is text), controls, the blank
  fillers; when that check cannot run, the comment is sent), is held and gets the failure
  mode at once, without a request, with `_minos_error` `brak_tekstu_do_oceny` (the plugin's
  own code, not the gateway's `brak_tekstu`) shown in the "Minos" column; under fail-open
  the publication is marked as one without an assessment.
- **A text read in part is never sent** (shared rules F7, S1). `Text::extract` answers
  null when the content is not valid UTF-8 or one of its regexes gives up (a PCRE limit
  returns null): the comment is held and gets the failure mode at once, without a request,
  with `_minos_error` `tekst_nieodczytany` shown in the "Minos" column, because a step
  skipped would send what a reader never sees (a `script`'s content) or less than they see
  (attribute text dropped, two words joined at a block boundary). Trimming is a byte scan
  over the 26 characters PCRE calls whitespace, not a regex (`\s+$` is quadratic over
  interior runs), so a long run of spaces never makes a text unreadable. What is asked
  only after the text was read whole still reads more when its regex gives up, never
  less: `Text::ownText` and `hasOwnText` count the comment as having text, and the link
  count and domains (`Text::links`) read the whole markup.
- **A cut comment is never published by a verdict.** The gateway assessed only its first
  3000 characters: `bezpieczne` gets the failure mode, `ocenzurowane` is held.
- **The masked text is plain text, and verified.** `Outcome` escapes `&`, `<`
  and `>` (`Text::asHtml`; quotes and apostrophes stay literal, because WordPress's content
  filters rewrite their numeric references, differently in 7.2) and writes it only when the comment still reads exactly as the text
  that was sent (`_minos_sent_chars` and `_minos_sent_hash`), the stored content is plain
  text (`Text::isPlain`: its plain text is what a reader sees, so no markup, link or
  attribute text is lost), the masked text fits the sent one (`Text::maskFits`: the same
  number of characters, each the sent one or `█`), and WordPress itself would publish the
  comment (`_minos_wp_approved` is `1`). Every other `ocenzurowane` is held with the
  gateway's masked text in `_minos_masked`, shown in the "Minos" column. It counts only when
  `wp_update_comment` reports success AND a re-read finds exactly the masked HTML: wpdb
  refuses a value over the `text` column's 65,535 bytes (escaping can multiply the length
  by five, though a fitting mask of 3000 characters stays far below) and filters may change
  it. On a failure the original is put back if needed,
  `_minos_original` goes once the content is the original again, the comment stays held
  and `zapis_zamaskowanej_nieudany` is recorded (meta and log).
- **Row isolation.** Every step for one comment runs in `try { … } catch (\Throwable $e)`:
  the sweep (per comment), the retry event, the moderator's e-mail event, the webhook's
  verdict and the submission in the author's or editor's request. A failure (another
  plugin's hook throwing) is recorded by `Outcome::failed` as the step and the comment id
  (`wyjatek_<step>` in the log and in `_minos_error`), never the exception's message or
  trace. The final status is written after the action and `_minos_retry_at` is removed
  only after a `202`, so the comment keeps waiting: the next sweep repeats a time-out or a
  submission, and the webhook answers `500`, so the gateway's next delivery of the verdict
  is applied rather than dropped as a repeat. A masked text written before a hook threw is
  recognised on that redelivery (`_minos_original` is the text that was sent). In a
  request that carries several comments, one that fails while its item is built is left
  out of it; a request that fails on the way (another plugin's HTTP hook) leaves every
  comment it carried due, recorded once under its first comment
  (`Outcome::failedTogether`), and the next request of the pass goes on. The stubbed
  `get_comment` runs core's `get_comment` filter, so a test can make one comment fail.
  A meta write the database refuses is such a failure too: `Platform::setMeta` throws when
  `update_comment_meta` stored nothing (wpdb answers `false` and throws nothing; the same
  `false` means an unchanged value, so the value is read back first). Where no step
  isolates it, in a person's request (the author's `comment_post`, an `edit_comment`, a
  `transition_comment_status`) and in `Upgrade` on `init`, it is caught there: the comment
  stays held, and an upgrade runs again on the next request. A comment whose marks could not
  all be written in the author's request loses them (`Submission::forget`): left with
  `oczekuje` but without `_minos_waiting`, the sweep would never find it, and WordPress's
  e-mail to the moderator would stay held back; without them a person decides on it. A
  person's hold whose settlement the database refuses (`Outcome::onStatusChange`) drops
  `_minos_status`, `_minos_waiting` and `_minos_retry_at` instead, so neither a redelivery
  nor the sweep's timeout under fail-open publishes the comment over that hold. The stubbed
  `update_comment_meta` runs core's `update_comment_metadata` short-circuit, so a test can
  refuse one write.
- **Slashes.** `wp_update_comment` and `update_comment_meta` unslash their input, so
  `Platform` slashes it; the stubs unslash too, and a test holds a backslash.
- **Notifications.** A `notify_moderator` filter suppresses the "awaiting moderation" e-mail
  while a comment is `oczekuje`; when the outcome holds it, `wp_new_comment_notify_moderator`
  runs from WP-Cron, and its text carries the support cue when the comment has one. The
  post's author is mailed by core itself on approval (`wp_set_comment_status` hooks
  `wp_new_comment_notify_postauthor`), so the plugin never sends that one.
- **Retention (shared rule A8).** `Outcome::settle` records `_minos_decided_at`;
  `Retention` (hourly, `Retention::BATCH` a run, also while switched off, but not while the
  plugin is deactivated: deactivation unschedules its hook, activation schedules it again,
  and the README says so for the forum's privacy notice) removes every
  `_minos_*` key of a comment settled more than 30 days ago — the original of a masked
  comment, the held mask, the verdict, the categories. Its query compares
  `_minos_decided_at` by value (`meta_compare` `<`), once an hour, over the comments of the
  last 30 days; a reopened revision loses the key until its own verdict. `Upgrade` step 3
  dates comments settled before the update from `_minos_held_at`.
- **The mark of a relayed text (`_minos_przekazany`, `RelayedMark`)** is the one key with an
  end of its own: 30 days after the handover, whatever became of the report, the consent, the
  key or a withdrawal (a queued one names its key and item itself, and the key's record,
  `minos_moderation_relayed_…`, has no age). A report may go up to 30 days after the decision,
  so the mark may be written after the comment's other data went, and it stays when they go.
  Its value is `<unix seconds> <key's fingerprint> <item id>`, written before the request: one
  row, so the mark and its date are stored, put back (a later request the gateway refused) and
  removed together. Another handover starts the 30 days again. Each run takes back only the
  mark it wrote itself (`ReportSender::recordText`; two handovers within a second get different
  moments, `RelayedMark::after`), so a refusal does not undo what another run, a moderator or a
  deletion did meanwhile. `Retention` reads the meta table itself (`Platform::relayedMarks`,
  oldest first, `Retention::BATCH` a run), past the comment queries, which know neither a mark
  whose comment is gone nor a value that is not a string: marks past their end (`CAST(… AS
  SIGNED)` reads the leading digits), without a date (`NOT REGEXP`) or dated more than a day
  ahead. Every row it reads it removes or gives the moment of the run, so the next run reads
  others, and a mark without a date stays at least 30 days after any handover and never for
  good. These writes are one conditional statement each (`Platform::replaceMeta`,
  `removeMeta`): only over the value that was read, and never a new row, which
  `update_comment_meta` with a previous value would add.
- **Queries by meta value.** Only `Retention` (hourly), `Upgrade` (once per site) and the
  settings page's 7-day numbers (`Stats`, each time an administrator opens Settings → Minos;
  `_minos_decided_at` ≥ a week ago, at most 2000 comments, their meta primed in one query)
  ask by a meta value. What runs often asks by the meta key alone, which WordPress indexes:
  the sweep and the retry events (`_minos_waiting`, `_minos_retry_at`) and the support
  notice on the comments screen (every view, `_minos_wsparcie`, written only as `1`, with
  the comment date for the 7 days).
- **Not done:** translation files (the source strings are Polish, in `__()` with the
  `minos-moderation` domain, and `languages/` is loaded when present). Shared rule F5d
  (sending again a comment the failure mode published because the gateway refused it,
  once the limit renews): not implemented, an optional rule (off by default where a
  plugin has it), so not a deviation.

## Reports of wrong verdicts and the consent (R1-R7)

- **What a decision means.** `Decisions` hears `transition_comment_status`: `approved` is
  `bezpieczne`; `spam`, `trash` and `approved` → `unapproved` are `zablokowane`; spam or
  trash → `unapproved` is no decision yet. A comment deleted for good loses its meta before
  its transition fires, so `delete_comment` is heard for one that was approved or held. A
  comment that goes with its post (`before_delete_post`, `delete_attachment`) is no decision.
- **Whose.** The signed-in user's, with `moderate_comments`, not the comment's author, not in
  WP-Cron, not while `Outcome::writing()`. A post's author may hide comments under their own
  post (`edit_comment`) but is no moderator here, as everywhere in the plugin.
- **The queue** (`ReportQueue`) is options, one a row, never autoloaded: the comment's meta
  would go with a comment deleted for good, and one option for the whole queue would lose a
  row when two requests write it. A report's name carries the comment, the revision and the
  decision's number. No table, so no migration: an update from an earlier version adds
  nothing and leaves the consent off. A verdict stored before the update has no `wersja`
  (sent as `null`) and no profile (the one set now is sent).
- **Two processes at once.** A run may take minutes, and WP-Cron's lock lasts one, so another
  run, a withdrawal, a changed key or a deactivation may come in the middle. Rows are read
  straight from the options table (`Platform::storedOption`, past every cache) and written with
  one conditional `UPDATE`, only while they still read as they were read
  (`ReportQueue::change`, `Platform::swapOption`): a write never brings back a text or a row
  another process deleted. Taking a row to send it is such a write
  (`ReportQueue::claimReport`), so of two runs one gets it; an answer goes only onto the row
  its own run took. Every version of a row carries a random token (`rev`), so the comparison
  does not depend on the column's collation. Rows are created with `INSERT IGNORE`
  (`option_name` is a unique key), as core's own `WP_Upgrader::create_lock` does. The moderation
  switch, the deactivation, the key and the consent are read again once the row is taken, before
  every request. A run is for the key it began with: when that one is replaced it gives the row
  back and stops, and the next run is for the new key. A request's age counts from the moment
  its row was taken. A withdrawal just asked for has no moment of its own (`retry_at` is `0`):
  the run that has to send it may read a clock behind the one of the process that asked, and
  after a deactivation no later run comes
  (`OverlappingRunsTest::testARunWithdrawsItsTextAfterADeactivationWithAnotherClock`).
- **The order that guards the consent** (`ReportSender::sendReport`): the report is marked as
  on its way with a text; then the consent and the text are read, from the database
  (`Settings::consentNow`); then the text is recorded as relayed and the key is read once more,
  because from that record on the settings form keeps the key, with the switch and the
  deactivation (`mustStop`); then the request goes. A withdrawal waits while such a mark is
  fresh (`ReportQueue::STALE_S`), and one sent since the mark is asked for again however the
  report's request ended (`ReportQueue::askAgainSince`). Switching the consent off stores the withdrawal first
  (`pre_update_option_…`; a failure leaves the consent on) and once more after the
  switch, for a report that read the consent in between.
- **Answers.** Only `{"wycofano": true}` in a `200` ends a withdrawal, so a page some proxy
  serves in the gateway's place does not; a report's `200` is final whatever it says (R4).
  Reports keep retry times of their own and neither start nor keep the assessments' pause:
  the gateway gives them a pool of their own. A reason is logged when it changes, not at every
  try. The `Retry-After` header is not read: the body carries the same number.
- **Keys.** A key withdraws only what it relayed, so a withdrawal carries the key's SHA-256
  fingerprint and goes only under that key, and `minos_moderation_relayed_…` keeps the key
  from being replaced in the settings form until a withdrawal of everything is confirmed, never
  one of a single text; no age ends that record. The gateway's first `401 brak_klucza` to that
  withdrawal releases the key, whatever it answers later. A text counts as relayed from
  before its request until the gateway itself says that it is not at the review (its own `4xx`,
  or `odrzucone`, `wylaczone`, `bez_tresci`), so also when no answer came
  (`ReportSender::recordText`). An open withdrawal of a key that is no longer set and relayed
  nothing is dropped: it covers nothing.
- **The two unconfirmed ends** (`ReportSender::endUnconfirmed`: the log's `wycofanie_porzucone`
  and an admin notice with the code). Under the forum's own key: a `brak_klucza` received 30
  days or more after the first one, so a last answer such as a `502` or a key store's `503`
  never ends it. Under a key that was replaced (`withoutItsKey`): 30 days after the plugin
  found that (`replaced_at`; the safe default until the owner decides), or after the first
  `brak_klucza` when that was the last answer; the wait is logged once
  (`wycofanie_czeka_na_klucz`), and the old key set again ends the count and sends it.
- **What is left without the form** (a restored backup, an import, a key changed in the
  database): every run queues a withdrawal for each key with a relayed text and none open, while
  the consent is off, and with the consent on for each key but the forum's; while the consent is
  off it also deletes the texts that wait (`ReportSender::withdrawWhatIsLeft`).
- **Leaving.** The deactivation hook stops WP-Cron first, then records
  `minos_moderation_leaving` in every site it is for (`Settings::leaving`: no text is stored
  or sent, no report goes), and only then asks the gateway: WordPress keeps the plugin active
  meanwhile, and a run that had started goes on afterwards. The activation hook removes the
  record; it also ends by itself after an hour, because a restored backup may bring it back.
  `uninstall.php` unschedules the runs and records it in every site too (WordPress deletes a
  plugin that is still active in single sites of a network), then withdraws in every site, then deletes. A
  deactivation sends nothing for a site that has the consent off and no relayed text on
  record. The removal sends for every site with a key, because a restored backup may have
  lost the record: the sites with the consent or a record first, the others in the time that
  is left (`Consent::withdrawIn`). Both send one request a site, of everything, at most 10 s
  each and `Consent::TOTAL_S` (30 s) together, even while a text is on its way; a
  confirmation does not cover that text, so the withdrawal then stays open and the run that
  sent the text sends it again. When texts may be left (for the removal: whenever the gateway
  did not confirm) the administrator gets an e-mail, and there is an entry in the plugin's
  log (deactivation) or PHP's error log (uninstall). An update of the plugin does neither
  (WordPress deactivates it silently).

## The shared rules

The rules every Minos plugin shares are client-php's `docs/plugin-behaviour.md`; the
entries above say how this plugin carries them out. This table maps every identifier to
this plugin's mechanism and the tests that prove it, to `odstępstwo: …` with the issue
that closes it, or, for the optional F5d, to `nie wdrożono, reguła opcjonalna` (D1). It
follows the rules as client-php's tag `v0.3.0` states them, F10, F11, R1-R7 and the
2026-11-05 wording included; the lock is at that tag. The rows marked "0.3.0" are the rules
that tag added (minos-moderation/client-php#16, #17).

| Id | In short | WordPress: mechanism, or deviation |
|---|---|---|
| `F1` | fail-closed by default | `Settings::defaults` (`failure_mode` fail-closed); `nieocenione`, the receive timeout and a verdict the plugin cannot apply go to `Outcome::withoutVerdict` / `failureMode`, never a guess (`SettingsTest::testTheDefaults`, `ReceiverTest::testAnUnassessedCommentFollowsTheFailureMode`, `testAnUnknownQualificationIsNeverReadAsAVerdict`, `SweeperTest::testFailClosedLeavesATimedOutCommentHeld`) |
| `F2` | a time-out of at least 20 minutes | `Settings::normalise` keeps `timeout_min` within `MIN_TIMEOUT_MIN` (20) and `MAX_TIMEOUT_MIN` (1440), counted from the gateway's `202` (`SettingsTest::testTheTimeoutIsNeverShorterThanTheGatewaysDeliveryWindowWithGrace`, `SweeperTest::testTheTimeoutCountsFromTheGatewaysAcceptance`) |
| `F3` | switched off: 404, and nothing happens | `Receiver::handle` answers `404` before reading anything; `holdForAssessment`, `submit`, `sendDue` and `Sweeper::run` do nothing; waiting comments stay in WordPress's queue (`SwitchedOffTest::testTheWebhookAnswers404AndChangesNothing`, `testNoRetryAndNoSweepRun`, `testNewCommentsAreLeftAsWordPressDecidedAndTheModeratorIsNotSilenced`, `WebhookRouteTest::testTheRouteTakesOnlyPostAndAnswers404WhileSwitchedOff`). Only the 30-day retention (A8), an e-mail of an outcome applied before and a withdrawal of the consent (R6; `WithdrawalTest::testAWithdrawalIsKeptUntilTheGatewayConfirmsAlsoSwitchedOff`) still run |
| `F4` | 401 without a usable secret | `Receiver::handle` checks the stored secret with `Settings::validSecret` (16–256 visible ASCII characters, as the form) before `Signature::check` (`ReceiverTest::testWithoutAConfiguredSecretEveryDeliveryIs401`, `testASecretWrittenStraightIntoTheOptionIsCheckedAsTheSettingsCheckIt`) |
| `F5a` | retry 429, 5xx, 408, network failures and a 2xx that accepts nothing; only `202` accepts | `Submission::handleAnswer` / `waitForGateway` and the shared pause (`Log::pause`); an item missing from `przyjete` is retried alone (`PauseAndBatchTest::testEveryAnswerThatAsksToWaitHoldsTheNextCommentsForWpCron`, `testA408IsRetriedLikeNoAnswer`, `testAnother2xxIsRetriedAndOnlyThe202AfterItAccepts`, `testACommentTheGatewayDidNotTakeIsRetriedAndTheOthersWait`) |
| `F5b` | any other 4xx is a configuration error | `Submission::handleAnswer`: the failure mode, a log entry with the code only and an admin notice (`SubmissionTest::testAConfigurationErrorAppliesTheFailureModeAndTellsTheAdministrator`, `testNeitherTheKeyNorTheSecretNorTheContentReachesTheLog`, `PauseAndBatchTest::testARefusalOfTheKeysSetupGivesEveryCommentTheFailureModeAtOnce`) |
| `F5c` | a `ponow_za_s` past the time-out: the failure mode at once | `Submission::wait` compares the gateway's `ponow_za_s` as given with the comment's deadline (`SubmissionTest::testADailyLimitTellsTheAdministratorUntilWhenAndAppliesTheFailureModeAtOnce`, `testTheGatewaysPauseIsComparedAsGivenNotAsTheRetryIsCapped`, `PauseAndBatchTest::testThePluginsOwnBackoffNeverGivesTheFailureModeAtOnce`) |
| `F5d` | optional: re-send what fail-open published unassessed once the limit renews | nie wdrożono, reguła opcjonalna |
| `F6` | a failing row never stops a loop | every step for one comment in `try`, recorded by `Outcome::failed` as the step and the comment id, never the message ("Row isolation" above; `FailureIsolationTest::testATimeoutThatFailsLeavesTheOtherTimeoutsToTheSamePassAndRunsAgain`, `testACommentThatFailsWhileItsRequestIsBuiltIsLeftOutAndTheOthersGo`, `testAModeratorEmailThatFailsDoesNotStopTheOthers`, `testNoExceptionMessageOrTraceIsReadInThePluginsCode`) |
| `F7` | no text to assess, or a failed extraction: the failure mode; a bare URL the reader sees, and visible punctuation, are text | `Submission::assessable`: a text `Text::extract` cannot read whole gets `tekst_nieodczytany`, an empty plain text or one with no own text (`Text::hasOwnText`: an image with or without `alt`, a blank link, invisible characters) `brak_tekstu_do_oceny`; the failure mode at once, no request (`SubmissionTest::testACommentWithNoTextToAssessGetsTheFailureModeAtOnceAndSaysWhy`, `TextTest::testATextReadOnlyInPartGetsTheFailureModeAndNothingIsSent`, `testVisiblePunctuationAndABareAddressAloneAreText`, `ContentTest::testAnInvisibleCharacterBesideAttributeTextIsNoTextToAssess`). A comment has no title of its own, so the title clause does not apply |
| `F8` | switched on without a usable configuration: the failure mode; a fresh install is off | `Settings::defaults` (`enabled` off), `Settings::usable`; `Submission::assessable` gives `brak_konfiguracji`, and every admin screen says why; an unusable gateway address reads as the default, so it never blocks (`SubmissionTest::testSwitchedOnWithoutAUsableKeyOrSecretEveryNewCommentGetsTheFailureMode`, `SettingsTest::testASwitchedOnPluginWithoutAUsableSecretSaysWhyOnEveryAdminScreen`) |
| `F9` | switched on again: what waited is re-sent with a fresh time-out | `Submission::onSettingsSaved` reopens every waiting comment as its next revision with a fresh `_minos_held_at` and sends it from WP-Cron (`SwitchedOffTest::testSwitchingOnAgainSendsWhatWasWaitingWithAFreshTimeout`) |
| `F10` | the receiver answers `2xx` only for a stored verdict; a platform page in its place must be a non-`2xx` | `Receiver::handle` answers `200` only once the verdict is applied and stored, or once there is nothing to store. Applying it (`Receiver::apply`) and recording a late support cue (`Receiver::supportOnly` → `Outcome::supportAfterDecision`) run in `try`: an exception (another plugin's hook) and a meta write the database refused (`Platform::setMeta` throws when `update_comment_meta` stored nothing, an unchanged value excepted) answer `500`, and the gateway's next delivery stores the verdict (`FailureIsolationTest::testAWebhookThatFailsAnswers500AndTheRedeliveryIsApplied`, `testAVerdictWhoseStatusIsNotStoredAnswers500AndTheRedeliveryStoresIt`, `testALateSupportCueThatIsNotStoredAnswers500AndTheRedeliveryStoresIt`, `testALateSupportCueThatFailsAnswers500AndTheRedeliveryRecordsIt`; on the real WordPress `WebhookRouteTest::testAVerdictWhoseStatusIsNotStoredAnswers500AndTheRedeliveryStoresIt`). A repeat, another revision or an unknown comment answers `200` with nothing to store (`ReceiverTest::testARepeatedDeliveryIs200AndChangesNothing`, `testAnUnknownIdIs200AndChangesNothing`, `RevisionTest::testAVerdictForAnotherRevisionIs200AndChangesNothing`). The platform's page: WordPress's maintenance mode answers before any plugin loads, with `503` (`tests/Integration/MaintenanceTest.php`); a site's own `wp-content/maintenance.php` sends its own code, and the README tells the administrator it must answer `503` |
| `F11` | 0.3.0: a `503` never invalidates the key; the key store's three (`klucz_odtwarzany`, `magazyn_kluczy_nieuzgodniony`, `magazyn_niedostepny`) are transient | no new behaviour: every `503` takes F5a's path (`Submission::handleAnswer` → `waitForGateway`, the shared pause): the comment stays pending and is sent again after the body's `ponow_za_s` with the same stored key, or gets the failure mode at once when the wait ends after its time-out (F5c). No `503` records a configuration error (that is for an answer other than a `2xx`, a `5xx`, `408` and `429` that does not refuse one item alone, a `3xx` included, F5b), and nothing writes the key option but the settings form. The administrator sees the `kod` and that the plugin waits (`CommentsScreen::pauseMessage`, the error log). The `Retry-After` header is not read: the body carries the same number (`KeyStoreTest`, unit and on the real WordPress; `EndToEndTest::testAKeyStore503OfTheMockIsWaitedOutAndTheSameKeyIsAccepted`) |
| `S1` | `tekst` is what the reader sees, `title`/`alt` included; nothing hidden (an `href`, an image's address) is added | `Text::extract`: tags and `script`/`style` content removed, `title`/`alt` text in its place, block tags as line breaks, entities decoded; a link's `href` is never added (`SubmissionTest::testTheTextOfTitleAndAltAttributesIsAssessed`, `TextTest::testABlockBoundarySeparatesWordsAndAnInlineTagJoinsNone`, `testAnAttributeRightAfterAQuotedValueIsStillRead`, `ContentTest::testWhatIsSentIsTheTextOfTheContentKsesLeft`). A quote is a `blockquote` whose text is sent like any other |
| `S2` | links, domains, first post; never account data; an image's address is not a link | `Submission::item`: `links`, `link_domains` (`Text::linkDomains`, at most 10), `author_first_post`; the e-mail serves only the local first-comment query (`SubmissionTest::testNothingAboutTheAuthorTravels`, `testLinkDomainsAreRegistrableDomainsFromTheContentOnly`, `testAnImagesAddressIsNotALink`, `ContentTest::testAnImagesAddressIsNotSentAsALink`, `QueryTest::testTheFirstCommentSignalCountsTheAuthorsApprovedComments`) |
| `S3` | an edit of a waiting post is `<id>.<n>`; an older revision's verdict is ignored | `Submission::onEdit` / `reassess` (`wp:<ID>.<n>`, `_minos_revision`), also after a time-out; `Outcome::awaitsVerdict` answers `200` without applying another revision's verdict (`RevisionTest::testAnEditWhileWaitingIsSentAsTheNextRevisionAndTheOldVerdictChangesNothing`, `testAnEditAfterAFailClosedTimeoutIsSentAgain`, `testAnEditAfterAFailOpenPublicationHoldsItWhileTheNewTextIsAssessed`, `testAVerdictForAnotherRevisionIs200AndChangesNothing`, `StatusAndMailTest::testAnEditWithWpUpdateCommentSendsTheNextRevisionAndTheOldVerdictChangesNothing`) |
| `S4a` | above 3000 characters: the beginning is assessed, the decision is `nieocenione` | `Text::cut`, `_minos_cut`; `Outcome::action` turns `bezpieczne` on a cut comment into the failure mode (`SubmissionTest::testALongCommentIsMarkedAsCut`, `ReceiverTest::testASafeCutCommentGetsTheFailureMode`, `testABlockedCutCommentIsBlocked`) |
| `S4b` | the note about a cut post | the "Minos" column says "wpis dłuższy niż 3000 znaków — oceniono początek"; under fail-open the publication is marked (`ReceiverTest::testASafeCutCommentGetsTheFailureMode`) |
| `S4c` | `ocenzurowane` on a cut post is never applied automatically | `Outcome::action` holds it (`ReceiverTest::testACensoredCutCommentIsHeldWithItsOriginal`) |
| `S5` | a topic's title (a visible reply subject, a poll) is part of `tekst`; a title is never changed | does not apply: a WordPress comment has no title, subject or poll of its own (the post's title is not part of it and is never sent), and the plugin changes no title |
| `S6` | an edit of a published post is reassessed (after the capacity decision) | waits for the gateway's capacity decision, as the rule says: an edit of an assessed comment is not sent (`RevisionTest::testAnEditOfAnAssessedCommentIsTheEditorsDecision`); only one that was never assessed is (S3) |
| `S7` | a post the platform holds is sent and annotated (after the capacity decision) | a comment WordPress itself holds is sent (`_minos_wp_approved` = `0`), its verdict shown in the "Minos" column and never publishing it; `zablokowane` may mark it as spam per `blocked_mode` (`SubmissionTest::testACommentWordPressItselfHeldIsRecordedAsSuch`, `ReceiverTest::testNoVerdictPublishesACommentWordPressItselfHeld`, `testAMaskForACommentWordPressItselfHoldsLeavesItsContent`, `CommentHoldTest::testManualApprovalKeepsACommentHeldAfterASafeVerdict`); so is one created on hold over the REST API (`CommentHoldTest::testAHoldAskedForWithANewCommentStands`, `SubmissionTest::testAHoldAskedForWithANewCommentStands`) |
| `A1` | the digest of the sent text is checked before applying | `_minos_sent_hash` of `Text::cut(Text::plain(...))`, the same normalisation at sending and before every verdict (`Outcome::readsAsSent`); a mismatch reopens the next revision (`RevisionTest::testAVerdictForATextTheCommentNoLongerHasIsNeverApplied`, `LateVerdictTest::testTheSupportCueOfATextChangedOnTheQuietIsRecorded`) |
| `A2a` | a mask has the sent length and differs only in `█` | `Text::maskFits` (`TextTest::testAMaskFitsOnlyAsTheSentTextWithCharactersTurnedIntoBlocks`, `ReceiverTest::testAMaskThatDoesNotFitTheSentTextIsHeldWithTheMaskKept`) |
| `A2b` | what was sent is what is stored | `Outcome::replaceWithMasked` checks `_minos_sent_chars`, `_minos_sent_hash` and `Text::isPlain` (`ReceiverTest::testAMaskedTextForAnEditedCommentIsNotPublished`, `testACensoredCommentWithMarkupIsHeldWithTheMaskInTheColumn`) |
| `A2c` | the write is checked and read back | `wp_update_comment`'s answer and a re-read of exactly the masked HTML (`ReceiverTest::testAnUpdateAFilterRefusesKeepsTheCommentHeld`, `testAMaskedTextStoredDifferentlyIsNotPublishedAndTheOriginalComesBack`, `ContentTest::testAMaskedWriteTheDatabaseRefusesLeavesTheOriginalHeld`) |
| `A2d` | the mask is shown to the moderator | `Outcome::keepMask` (`_minos_masked`) in the "Minos" column (`ReceiverTest::testAHeldCensoredCommentKeepsItsMaskForTheModerator`) |
| `A2e` | never the original instead of a failed mask | a failed mask holds the comment; the original goes back only in place of the mask (`ReceiverTest::testElevenThousandApostrophesAreNeverPublishedInTheOriginal`, `testAMaskTooLongToStoreIsNeverWritten`, `testTheOriginalIsKeptWhenItCannotBePutBack`); a published comment with `wsparcie` stays as it is (A7) |
| `A3` | fail-open is marked; a late verdict applies | `_minos_auto_published`, `Outcome::applyLate`; a person's status change clears the mark (`Outcome::onStatusChange`) (`LateVerdictTest::testALateBlockedVerdictHoldsTheComment`, `testALateCensoredVerdictFollowsTheSetting`, `testAPersonsDecisionAfterThePublicationStands`, `StatusAndMailTest::testALateVerdictHoldsAFailOpenPublicationNobodyTouched`) |
| `A4` | notifications once, sent by the plugin where approval sends none | `notify_moderator` holds WordPress's e-mail back while a comment waits; a hold sends it from WP-Cron; an approval mails the post's author from core, once (`ReceiverTest::testEachEmailGoesOutOnce`, `testAHeldCommentApprovedBeforeTheCronRunsMailsTheAuthorOnce`, `SubmissionTest::testTheModeratorsEmailWaitsForTheVerdict`, `StatusAndMailTest::testASafeVerdictPublishesAndCoreMailsThePostsAuthorInsideTheWebhookRequest`) |
| `A5` | a hold is the platform's own state | `pre_comment_approved` → `0`, WordPress's moderation queue; no copy of the comment (`CommentHoldTest::testTheDecisionOfTheLastRunIsWordPressesOwnAndAVerdictNeverPublishesPastIt`, `SubmissionTest::testANewCommentIsHeldAndSentToTheGatewayOnce`) |
| `A6` | a late verdict also applies to a post the failure mode held | `Outcome::timedOut` marks a comment it held (`_minos_auto_held`), `Outcome::awaitsVerdict` accepts it, and `Outcome::verdict` takes the on-time path, with one e-mail to the moderator (`Outcome::hold`) and no second failure mode; a person's status change (`Outcome::onStatusChange`), an edit (`Submission::reopen`) and a verdict end the mark (`LateVerdictTest::testALateVerdictAppliesToACommentTheFailureModeHeld`, `testALateSafeVerdictPublishesNothingWordPressItselfHeld`, `testALateVerdictThatDecidesNothingAppliesNoSecondFailureMode`, `testAModeratorsHoldStandsAgainstALateVerdict`, `testAModeratorsDecisionAfterAFailClosedTimeoutStands`, `testALateVerdictForATextEditedAfterTheTimeoutChangesNothing`, `FailureIsolationTest::testALateVerdictOnAHeldCommentThatFailsIsFinishedByTheRedelivery`, `StatusAndMailTest::testALateVerdictPublishesACommentTheFailureModeHeldAndNobodyTouched`) |
| `A7` | `wsparcie` is an active signal for moderators, also after a person's decision, never an automatic removal; a mask is still published | "The support cue" above: the "Minos" column and the comments screen's notice, the moderator's e-mail for a held comment, never spam or unpublished by the plugin, recorded after a decision too (`ReceiverTest::testABlockedCommentWithTheSupportCueIsHeldNeverMarkedAsSpam`, `testTheModeratorsEmailWithTheSupportCueNeverGoesToTheCommentsAuthor`, `LateVerdictTest::testALateVerdictWithTheSupportCueLeavesThePublicationInPlace`, `testALateSupportCueAfterAModeratorsApprovalIsASignalAndNothingElse`, `testTheSupportCueOfAnEarlierRevisionKeepsALaterFailOpenPublicationPublished`, `EndToEndTest::testALateSupportCueAfterAModeratorsApprovalIsRecordedOnceOverHttp`) |
| `A8` | the plugin's own data (the original, the verdicts) is kept 30 days; the platform's records follow the forum's rules | `Retention`, hourly, also while switched off, 30 days after `_minos_decided_at`; the README names what stays (the comment, its masked version) and that deactivation pauses it (`RetentionTest::testTheDataOfASettledCommentGoesThirtyDaysAfterItWasSettled`, `testItRunsWhileModerationIsOffAndAtMostABatchARun`, `QueryTest::testRetentionComparesTheSettlementMomentAsANumber`). The mark that a text was relayed goes 30 days after the handover (`RelayedMarkTest`, `QueryTest::testRetentionFindsTheMarksPastTheirEndAndTheOnesItHasToDate`). A waiting report goes 30 days after the decision whatever its state, unless its request is on the way (`ReportSender::forgetOld`, `ReportSenderTest::testAReportOnItsWayIsNotForgottenForItsAge`) |
| `R1` | 0.3.0: a moderator's decision against a verdict is reported; nothing else is | `Decisions` (`transition_comment_status`, `delete_comment`), as "Reports of wrong verdicts and the consent" says (`ReportDecisionTest::testAModeratorRestoringABlockedCommentIsReportedWithTheVerdictsLabels`, `testAModeratorHidingACommentTheGatewayLetThroughIsReported`, `testACommentWithoutAVerdictIsNeverReported`, `testThePluginsOwnDecisionsAreNeverReportedEvenInAModeratorsRequest`, `testThePluginsOwnChangeOfACommentWithAVerdictIsNotReported`, `testNobodyButAModeratorReports`, `testADecisionThatAgreesWithTheGatewayOrIsNoneYetIsNotReported`, `testCommentsThatGoWithTheirPostAreNoDecisions`, `testEmptyingSpamOrTrashReportsNothingMore`, `testAVerdictOnTheBeginningOfALongCommentIsReportedOnlyWhenItBlocked`, `testSwitchedOffNoDecisionIsReported`; on the real WordPress `Integration\ReportTest::testEveryWayToHideACommentIsOneReport`, `testUndoingATrashReportsNothingAndDeletingThePostNeither`, `testThePostsAuthorIsNoModerator`). What WordPress cannot tell, as in phpBB: why a moderator removed a comment, and another plugin's status change in a moderator's request; a held `ocenzurowane` a moderator approves is no report (R1 names only the block and the hide) |
| `R2` | 0.3.0: what a report carries: the item id, `wersja`, the two labels, the profile | `Outcome::verdict` keeps `_minos_wersja` and this verdict's categories, `Submission::entry` `_minos_profil`; `Decisions::report`, `ReportSender::body` (`ReportSenderTest::testWithoutTheConsentTheRequestCarriesLabelsOnly`, `ReportDecisionTest::testTheReportNamesTheRevisionTheVerdictWasFor`, `testAReportHoldsNothingAboutThePeople`) |
| `R3` | 0.3.0: the text only behind a consent that is off by default, read when the report is sent | `report_consent` in `Settings::defaults` (off; only `true` counts); `Decisions::assessedText` (the digest of A1); `ReportSender::sendReport` reads the consent from the database after it marked the report as on its way; the texts of the settings page (`WithdrawalTest::testTheConsentIsOffOnAFreshInstallAfterAnUpdateAndForAnythingButTrue`, `testTheSettingsPageSaysWhatIsSentAndTheBoxIsUnchecked`, `ReportDecisionTest::testTheTextIsKeptOnlyWithTheConsentAndOnlyAsItWasAssessed`, `ReportSenderTest::testWithTheConsentTheAssessedTextGoes`, `testTheConsentIsReadWhenTheReportIsSentPastWhatThisRequestReadBefore`, `testAConsentWithdrawnAtTheLastMomentStopsTheText`, `testAFilterMayRefuseTheConsentNeverGiveIt`, `testAFailedReadIsNoWithdrawalAndSendsNothing`, `OverlappingRunsTest::testATextTheWithdrawalDeletedStaysDeletedWhenTheConsentIsBack`, `testATextWithdrawnAfterItsReportWasTakenDoesNotLeave`, `testWhatChangesOnceAReportIsTakenStopsItsRequest`, `Integration\ReportTest::testTheConsentIsReadFromTheDatabaseWhenTheReportGoes`, `testWithoutTheConsentNoTextIsStoredOrSent`, `EndToEndTest::testTheTextReachesTheReviewOnlyWithTheConsentAndLeavesItWithTheConsent`) |
| `R4` | 0.3.0: `200` is final; `wylaczone` is no error; `odrzucone` is told; `502`, `429`, `503` are sent again | `ReportSender::sendReport`, `Log::textLost`, `Log::reportError`, `ReportsScreen` (`ReportSenderTest::testA200IsFinalAndOnlyARefusedTextIsTold`, `testAnAnswerThatDidNotCountKeepsTheSameReport`, `testThePauseDoublesUpToAnHourAndTheReportIsForgottenAfterThirtyDays`, `testARunStopsAtTheFirstAnswerThatAsksToWait`, `testAnyOtherRefusalIsToldToTheAdministratorAndNeverResent`, `testSwitchedOffAReportWaitsAndIsForgottenAfterThirtyDays`, `testAFailingRequestKeepsTheReportAndIsLoggedByStepOnly`, `EndToEndTest::testAReportTheMockDidNotCountIsSentAgain`) |
| `R5` | 0.3.0: one report per moderator decision; a retry is not a second report | `_minos_decyzja` (the label last decided) and `_minos_zgloszenia` (how many were reported), which numbers the report's option, so the same decision queued twice is one row (`ReportDecisionTest::testOneReportPerDecisionAndAReversalIsANewOne`, `testADecisionWhoseMarkWasNotStoredIsStillOneReport`, `testADecisionQueuedAgainLeavesItsReportAsItIs`, `ReportSenderTest::testAReportLeftOnItsWayIsSentAgain`); of two runs one takes a report, in one conditional write (`ReportQueue::claimReport`; `OverlappingRunsTest::testTwoRunsAtOnceSendEachReportOnce`, `testAReportTakenBetweenTheReadAndTheWriteIsNotSentAgain`, `testASlowRunKeepsItsReportsFromTheNextOne`, `testAnAnswerCreatesNoRowThatIsGone`), and a replaced key stops the run (`testAKeyReplacedDuringARunEndsItAndTheNextOneSendsUnderTheNewKey`, `testAKeyReplacedOnceAWithdrawalIsTakenStopsItsRequest`, `testAKeyReplacedDuringAWithdrawalLeavesTheNewKeysOwnToTheNextRun`; `Integration\ReportTest::testARowIsWrittenOnlyAsItWasRead`, `testWhatHappensDuringARunCounts`) |
| `R6` | 0.3.0: a withdrawal is kept and sent again until a `200`, also with the plugin off | `Consent` (the setting switched off, a moderator's action for one comment: `id`), `ReportQueue::withdraw`, `ReportSender::sendWithdrawals`, before the switch is read (`WithdrawalTest`, every test but R7's; `EndToEndTest::testAWithdrawalTheMockRefusesIsKeptUntilItConfirms`; `Integration\ReportTest::testTheRowActionWithdrawsOneCommentsText`), and `ReportSender::withdrawWhatIsLeft` for a consent that went off, or a key that was replaced, without the form (`testAConsentThatIsOffWithoutTheFormIsWithdrawnByTheNextRun`; `testAKeyReplacedOutsideTheFormIsALeavingForTheOldOne`; `Integration\ReportTest::testAConsentOffInTheDatabaseOnlyIsWithdrawn`). Every failure is told with its code (`testAWithdrawalThatFailsIsToldOnEveryAdminScreen`), and one sent while a text was on its way is sent again (`OverlappingRunsTest::testAWithdrawalIsSentAgainHoweverTheReportEnded`). One that covers nothing ends with its key (`testAWithdrawalThatCoversNothingEndsWithItsKey`, `testAWithdrawalThatCoversATextOutlivesItsKey`). odstępstwo: a withdrawal refused as an unknown key (`401` `brak_klucza`) ends, with a log entry and a notice, when it is refused so 30 days or more after the first time, and one whose key was replaced 30 days after that (`testAWithdrawalOfAKeyTheGatewayDoesNotKnowEndsLoudlyAfterThirtyDays`, `testTheThirtyDaysOfAnUnknownKeyCountFromItsFirstRefusal`, `testAWithdrawalOfARefusedKeyThatWasReplacedKeepsItsEnd`); minos-moderation/plugin-wordpress#18. `v0.3.0` does not state it; the wording of minos-moderation/client-php#26 does, so this stops being a deviation once a tag with it is pinned. Every other one stays (`testARefusedWithdrawalIsToldLoggedOnceAndOutlivesTheThirtyDays`) |
| `R7` | 0.3.0: everything is withdrawn before the key is revoked or the plugin uninstalled; a gateway that keeps refusing does not block the uninstall | `Uninstaller::run` → `Consent::beforeUninstall` (whenever a key is set, also with the consent off and no text on record; every site of the installation stops its runs and its texts first, then each sends one request of at most 10 s, 30 s together, those with the consent or a record first, before any option goes; an e-mail and a line in PHP's error log when it is not confirmed), `Consent::beforeDeactivation` (every site of the network when it is network-wide; an e-mail and a log entry), `SettingsPage::sanitizeKey` (`ReportQueue::keyIsLocked`); the README names the bound and what is left (`WithdrawalTest::testDeletingThePluginWithdrawsEverythingFirst`, `testDeletingThePluginWithdrawsAlsoWithTheConsentOffAndNoRecord`, `testADeletionWithoutARecordThatIsNotConfirmedIsTold`, `testAGatewayThatDoesNotConfirmNeverStopsTheDeletionAndTheAdministratorIsTold`, `testDeactivationWithdrawsWhatWasRelayedAndKeepsWhatIsNotConfirmed`, `testTheKeyIsNotReplacedUntilItsTextsAreWithdrawn`, `testAKeyTheGatewayDoesNotKnowMayBeReplaced`, `testAKeyRefusedOnceMayBeReplacedAlsoAfterAnotherAnswer`, `testATextThatLeftAfterTheKeyWasRefusedLocksTheKeyAgain`, `testOnlyATextThatMayBeAtTheReviewLocksTheKey`, `testAWithdrawalNeverGoesUnderAnotherKey`, `testADeactivationThatIsNotConfirmedIsLoggedAndMailed`, `OverlappingRunsTest::testADeactivationDuringARunStopsTheTextsThatWait`, `testARunThatStartsDuringTheDeactivationSendsNoTextAndSchedulesNothing`, `testATextOnItsWayDuringADeactivationIsWithdrawnByTheRunThatSentIt`, `testAKeyReplacedAfterTheReportWasTakenStopsTheRun`, `NetworkTest` (the order: `testASiteWithoutTheConsentOrARecordWithdrawsTooAfterTheOthers`, `testNoSiteHasARunScheduledWhileARemovalAsksTheGateway`; the removal of a plugin that is still active in a site: `testADecisionInAnotherSiteDuringTheRemovalSendsNoText`), `Integration\NetworkTest`, `EndToEndTest::testDeletingThePluginEmptiesTheReview`, `Integration\ReportTest::testUninstallWithdrawsEverythingFirstAndTellsWhenItCouldNot`) |
| `P1` | the archive carries no lock file, tests or mock, and pins the client | `bin/build-zip.sh` and `.github/scripts/check-release-archive.sh`, run by the `release-archive` job of `tests.yml` on every pull request and by `release.yml`; `composer.lock` pins the client's tag `v0.3.0` ("The client dependency") |
| `D1` | this file is the one source; `CLAUDE.md` points at it, `docs/development.md` maps it | `CLAUDE.md` (one line), this table, which names every rule of the bundled file (`tests/Repo/ComplianceTableTest.php`); `tests/Repo/ClaudeRulesTest.php` |
| `D2` | shared compliance scenarios in `scenarios/` | odstępstwo: client-php has no scenarios yet (`v0.3.0` ships none, nor does `main`), so the harness has none to run; minos-moderation/minos#44, step 5 |

## WordPress APIs

Checked against the WordPress sources at the `6.0` and `7.1.2` tags
(`github.com/WordPress/WordPress`; `developer.wordpress.org` was not reachable from the
build environment), and run on a real WordPress 6.0 and the latest by the integration suite
(see Tests): `pre_comment_approved` (in `wp_allow_comment` / `wp_check_comment_data`,
`$commentdata` as the second argument), `comment_post`
(`$comment_id, $comment_approved, $commentdata`), `rest_insert_comment`
(`$comment, $request, $creating`), the REST server setting the request body from
`php://input`, `WP_REST_Request::get_body()` and `get_header()` (canonicalised names),
`register_rest_route` on `rest_api_init`, `WP_REST_Response`, `rest_url`, `wp_remote_post` /
`wp_remote_retrieve_*` / `is_wp_error`, `wp_schedule_single_event`, `wp_schedule_event`,
`wp_next_scheduled`, `wp_unschedule_hook`, the `cron_schedules` filter, `get_comment`,
`get_comments` (`status => any`, meta, `count`, `user_id`, `author_email`, `date_query`,
`update_comment_meta_cache`), `get_comment_meta` / `update_comment_meta` /
`delete_comment_meta` / `delete_metadata` (`update_comment_meta` answers `false` both for a
refused write and for an unchanged value, after its `update_comment_metadata`
short-circuit), `wp_set_comment_status` (false when nothing changed; approval mails the
post's author), `transition_comment_status`, `wp_update_comment` (unslashes; returns
`1`/`0`, or `false`/`WP_Error`; runs `pre_comment_content`, `comment_save_pre` and
`wp_update_comment_data`, then `edit_comment`), wpdb refusing a value longer than its column
(`text`: 65,535 bytes), `wp_slash`, `user_can`, `current_user_can`, `get_userdata` (false
for no user), `get_option` / `update_option` / `add_option` (autoload `false`) /
`delete_option`, `register_setting` (`type`, `sanitize_callback`, `default`),
`add_options_page`, `add_settings_section`, `add_settings_field`, `add_settings_error`,
`settings_fields`, `do_settings_sections`, `submit_button`, `checked`, `selected`, `esc_*`,
`wp_date`, `sanitize_textarea_field`, `manage_edit-comments_columns`,
`manage_comments_custom_column`, `admin_notices`, `get_current_screen`, `comment_form`,
`notify_moderator`, `update_option_{$option}` (old and new value, only on a change),
`pre_http_request` and the `schedule_event` filter (run inside `wp_remote_post` /
`wp_schedule_single_event`; another plugin's callback may throw there), `get_comments` with
`meta_compare` / `meta_type`, `wp_new_comment_notify_moderator`,
`comment_moderation_recipients` (the list and the comment id, in `wp_notify_moderator`:
`admin_email`, and the post's author when they may `edit_comment` and have another address;
before the text), `comment_moderation_text` (the text and the comment id, in
`wp_notify_moderator`; once per e-mail on 6.0, once per recipient on 7.1),
`wp_new_comment_notify_postauthor`, `load_plugin_textdomain`, `register_activation_hook`,
`register_deactivation_hook`, `WP_UNINSTALL_PLUGIN`.

For the reports (R1-R7), checked against the 6.0 and 7.2 sources, and run on both by
`tests/Integration/ReportTest.php` except `delete_attachment` and the dispatch of
`admin-post.php`:
`transition_comment_status` from `wp_set_comment_status`, `wp_spam_comment`,
`wp_trash_comment`, `wp_unspam_comment` and `wp_update_comment`; `delete_comment` (before
the comment's meta goes, in `wp_delete_comment`), `before_delete_post`, `delete_attachment`,
`pre_update_option_{$option}` (after the sanitising, before the write), `wp_cache_delete` on
the `options` group (`alloptions`, `notoptions` and one name), `$wpdb->get_var` and
`get_results` with `esc_like` and `last_error`, `$wpdb->query` (`INSERT IGNORE`), `update` and
`delete` (the number of rows changed, or `false`), `maybe_serialize` / `maybe_unserialize`, `get_current_user_id`, `wp_doing_cron`, `wp_mail` in `uninstall.php`,
`comment_row_actions`, `admin_post_{$action}`, `wp_nonce_url`, `check_admin_referer`,
`wp_safe_redirect`. For a network, by `tests/Integration/NetworkTest.php`: `is_multisite`,
`get_sites` (`fields`, `number`, `offset`, `orderby`, `network_id`), `get_current_network_id`,
`switch_to_blog` / `restore_current_blog`, `get_site_option`, `home_url`, and the network-wide
argument of the activation and deactivation hooks.

## Tests

```bash
composer install
vendor/bin/phpunit
```

CI (`.github/workflows/tests.yml`) runs `php -l` over the plugin, the suite and the zip
build on PHP 7.4 and 8.3, and the integration suite in its own job, "WordPress integration",
on WordPress 6.0 with PHP 7.4 and the latest WordPress with PHP 8.3, each on a single site and
on a multisite network. Every `uses:` in the
workflows is pinned to a full commit SHA with its version in a trailing comment
(`owner/action@<40-hex sha>  # v5.0.0`); to move a pin, resolve the new release tag to its
commit (`git ls-remote https://github.com/<owner>/<action> refs/tags/<tag>^{}` for an
annotated tag, the tag itself otherwise), check that the commit belongs to that release, and
change the SHA and the comment together in every workflow. The suite needs `ext-curl` and
`ext-mbstring` and starts PHP's built-in server for the end-to-end test.

- **Unit** (`tests/Unit/`): `PluginTestCase` hooks the real `Plugin` into the stubs with a
  fixed clock. `WpStub::postComment()` runs the filter (twice, as WordPress 6.7+), the
  content filters, the insert and `comment_post` as `wp_new_comment` does; `deliver()` signs
  a payload with `Signature::sign` and calls the real receiver; `WpStub::answer()` queues
  the gateway's answers (by default a `202` naming every item of the request in `przyjete`);
  every HTTP request, status change, cron event and e-mail is recorded in `WpStub`.
- **End to end** (`tests/EndToEnd/`): the mock gateway from
  `vendor/minos-moderation/client-php/mock-gateway` on one built-in server, a stand-in site
  (`fixtures/site.php`) running the real receiver on another, the comments posted through
  the plugin's hooks with `wp_remote_post` sending for real, the mock's worker delivering.
  Servers start through array-form `proc_open`, and `tearDown` asserts every port closed.
- **Stubs**: a new WordPress call goes through `Platform` and gets a stub that keeps
  WordPress's observable behaviour (slashing, status words, header names), and a test in
  `tests/Integration/` that runs it on the real WordPress. What the real WordPress showed
  the stubs got wrong is fixed there: `pre_comment_approved` runs twice from 6.7 on (once
  before 6.7), `wp_schedule_single_event` refuses an event with the same action and
  arguments within ten minutes of one it holds, `wp_update_comment` answers `0` when the
  comment already read so. kses is not stubbed: a test posts content as WordPress would
  store it.
- **Integration** (`tests/Integration/`, `phpunit-integration.xml.dist`): the plugin on a
  real WordPress, loaded by its main file, with WordPress's own PHPUnit test library
  (`WP_UnitTestCase`, `yoast/phpunit-polyfills`) and a MySQL database whose changes each
  test rolls back. Comments come in through the comment form's handler
  (`wp_handle_comment_submission`) or the REST API, verdicts through WordPress's own REST
  server: the mock gateway's worker delivers to a capture server (`fixtures/capture.php`),
  and the test serves each delivery byte for byte where its database transaction is. The
  plugin's clock is the real one, so a test that needs time to pass moves the moments the
  plugin stored back. One test at least for each of: the double `pre_comment_approved`, kses
  and the stored `comment_content` with the column's limit, `wp_set_comment_status` /
  `wp_update_comment` / `transition_comment_status` and the e-mails sent in the webhook's
  request, the REST route with the raw body, the maintenance mode's `503`
  (`MaintenanceTest`), WP-Cron's duplicate refusal, `get_comments` with meta and date
  queries, uninstalling, and the reports with their queue and the consent (`ReportTest`). To run it, with a MySQL server and a user that may create the
  database:

  ```bash
  bin/install-wp-tests.sh wordpress_test <db-user> <db-password> 127.0.0.1:3306 6.0   # or: latest
  vendor/bin/phpunit -c phpunit-integration.xml.dist
  ```

  `NetworkTest` needs a multisite installation and is skipped without one. CI runs the whole
  suite a second time on a network, where a skipped test fails the job:

  ```bash
  WP_MULTISITE=1 vendor/bin/phpunit -c phpunit-integration.xml.dist --fail-on-skipped
  ```

  The script takes WordPress from the release tag of its Git mirror
  (`github.com/WordPress/WordPress`) and the test library from the release's tag of
  `github.com/WordPress/wordpress-develop`, each fetched by its full tag ref, never a
  branch: the mirror names the first release of a branch `6.0`, wordpress-develop `6.0.0`
  (its `6.0` is the moving 6.0 branch), so `6.0` here means the release 6.0 for both, unlike
  the standard script, which reads it as the 6.0 branch's newest test library. A release
  missing from either repository is refused, and the resolved tags and commits are printed.
  It installs into `WP_CORE_DIR` and `WP_TESTS_DIR` (by default `/tmp/wordpress` and
  `/tmp/wordpress-tests-lib`), each missing or empty: it removes no directory but its own
  staging ones, refuses one it did not install that holds anything, and reuses its own only
  for the same release and test configuration (another release or database needs both
  directories removed first). The plain `vendor/bin/phpunit` never needs MySQL.
- **PHP 7.4**: no `match`, `?->`, attributes, enums, `readonly`, union or `mixed` types,
  promoted constructors, named arguments, trailing commas in parameter lists,
  non-capturing `catch`, `str_contains` / `str_starts_with` / `str_ends_with`.
  `tests/Repo/Php74SyntaxTest.php` catches the token-level ones on any PHP; CI's 7.4 job
  has the final word.

## Working with the mock gateway by hand

The mock is part of the bundled client. With a local WordPress at `http://localhost:8080`
that has this plugin (run `composer install` in the plugin directory):

```bash
cd vendor/minos-moderation/client-php
export MINOS_MOCK_WEBHOOK_URL='http://localhost:8080/wp-json/minos/v1/webhook'
php -S 127.0.0.1:8100 -t mock-gateway/public   # terminal 1: the API
php mock-gateway/bin/worker.php                # terminal 2: the deliveries (same variable)
```

In Settings → Minos: gateway URL `http://127.0.0.1:8100`, key
`wgb2b_atrapa_minos_0000000000000000`, secret `atrapa-minos-sekret-webhooka-tylko-lokalnie`
(the mock's defaults), moderation on. Choose a verdict with markers in the comment:
`[minos:blokuj]`, `[minos:cenzuruj]` with `[[fragment]]`, `[minos:nieocenione]`,
`[minos:kategoria=samookaleczenie]`, `[minos:dwa-razy]`, `[minos:zly-podpis]`,
`[minos:cisza]` (the client's README lists them all). The mock keeps its queue as plain
JSON on disk: never send real comments to it.

## The client dependency

`composer.json` requires `minos-moderation/client-php` at `^0.3` from its GitHub
repository (a `vcs` repository entry: the client is not on Packagist); `composer.lock` pins
the exact tag and commit, so a build is reproducible. The lock IS the pin: the client's
tag `v0.3.0`, commit `37d6fad`. Moving to a newer client is a pull request of its own
with a reviewed `composer update minos-moderation/client-php` to a tag (widen the
constraint first when the tag is outside `^0.3`), and the lock diff shows only that
package's entry and the content hash. Never pin a commit of the client's `main`. The
plugin never forks the client's verification.

`config.platform-check` is off: WordPress's `Requires PHP: 7.4` header already refuses
older hosts, and Composer's check would stop the whole site instead.

## Building the zip

```bash
bin/build-zip.sh            # → build/minos-moderation.zip
```

It copies the entry points, `src/`, `LICENSE`, `README.md` and the composer files into a
staging directory, runs `composer install --no-dev --classmap-authoritative`, removes
`composer.json`, `composer.lock` and `vendor/composer/installed.json` (static files, readable
as text where the plugin directory is served, that list the exact versions; nothing reads
them at run time), keeps `vendor/composer/installed.php` (PHP code returning an array, which
`Composer\InstalledVersions` reads when asked for the installed versions; requested over
HTTP it prints nothing, and it names only the commit of the public, MIT-licensed client
library), strips the client library down to its `src/` and `LICENSE` (its mock
gateway has a `public/index.php` that must never be reachable on a forum's server),
refuses to package any development or composer file, lints every PHP file, and zips
`minos-moderation/`.

## Releasing

The version lives in ONE place the release workflow checks: the `Version:` header of
`minos-moderation.php`. The repository keeps no changelog; the release notes are GitHub's
generated ones. The workflow, not a person, creates the release, and only after its checks
pass.

1. Bump `Version:` in `minos-moderation.php` in a pull request, and merge it. On every pull
   request the `release-archive` job of `tests.yml` already runs the release build and
   checks against the declared version.
2. The dry run on `main`: Actions → Release → "Run workflow", branch `main`, the tag to
   be (`v0.2.0`). It builds and checks exactly as a tag push does and keeps the zip
   as the run's `release-archive` artifact (7 days); see it green.
3. The owner creates and pushes the TAG ONLY, on the commit the dry run checked, from a
   local clone: `git tag -a v0.2.0 -m v0.2.0 <commit>` and `git push origin v0.2.0`.
   Not GitHub's "Draft a new release" form: a tag created there is published together
   with its release, before any check. Tag pushes from Claude Code sessions are refused.
4. The tag's push starts `.github/workflows/release.yml`, which builds the zip with
   `bin/build-zip.sh` on PHP 7.4 and lists it, failing on any hit: `composer.lock`,
   `tests/`, `phpunit*`, the mock gateway, `.git*`, `CLAUDE.md`, `.claude/`, `.github/`,
   Composer's `installed.json`; it also fails unless `minos-moderation/LICENSE` is inside
   and not blank, and the zip's `Version:` header equals the tag without the `v` (the
   message names both). Only then the `publish` job creates the release with
   `minos-moderation.zip` attached (`--verify-tag`, generated notes, a pre-release for a tag
   with `-`). gh creates it as a draft, uploads, then publishes, so a failed upload leaves a
   draft, never a release without its asset.

When a release for the tag already exists at that point, `publish` fails and attaches
nothing: such a release was published unchecked. Delete it (keep the tag) and re-run the
failed jobs. Nothing replaces an asset (`--clobber` is never used), so a second upload
fails loudly. A failed check publishes nothing: delete the tag, fix `main`, start again
from step 1. By hand: `bin/build-zip.sh && .github/scripts/check-release-archive.sh build/minos-moderation.zip v0.1.0`.

Nothing in this repository enforces that only the owner tags (the session refusal lives
outside GitHub): the owner should add a tag ruleset on `v*` that only they may bypass, or
a `release` environment with a required reviewer on the `publish` job.
