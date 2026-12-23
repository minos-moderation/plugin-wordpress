<?php

/*
 * Hand-written stand-ins for the WordPress functions and classes the plugin calls.
 *
 * They keep WordPress's observable behaviour where the plugin depends on it — options and
 * comment meta unslash what they are given, `wp_set_comment_status` maps its words to
 * `comment_approved`, `WP_REST_Request::get_header` canonicalises the name — and record
 * every side effect (HTTP requests, scheduled events, status changes, e-mails) in
 * `WpStub`, so a test asserts on what the plugin did. `wp_remote_post` answers from a
 * queue, or sends for real in end-to-end tests.
 *
 * The integration suite (tests/Integration) runs the same plugin on a real WordPress 6.0
 * and the latest one; what it showed these stubs got wrong is fixed here, marked "As core".
 * Not stubbed: kses. A visitor's comment reaches the plugin as kses left it (tags outside
 * the allowed list removed, a bare `&` encoded); a test posts its content as stored.
 *
 * Global namespace, no PHP 8 syntax: CI runs the suite on PHP 7.4.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}
if (!defined('OBJECT')) {
    define('OBJECT', 'OBJECT');
}
if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

/**
 * The state of the stubbed WordPress.
 */
final class WpStub
{
    /** @var array<string,mixed> */
    public static $options = [];

    /** @var array<string,bool> Whether each option was created autoloaded. */
    public static $autoload = [];

    /**
     * @var array<string,mixed> What this request read of an option before another request
     *     changed it: `get_option` answers it until `wp_cache_delete` drops it, as core's cache.
     */
    public static $staleOptions = [];

    /** @var string What `$wpdb->last_error` holds after the next reads (a database that fails). */
    public static $dbError = '';

    /**
     * @var array<int,array{network:int,url:string,data:array<string,mixed>}> The sites of a
     *     multisite installation by id, with what each stores while it is not the current one;
     *     empty without multisite.
     */
    public static $sites = [];

    /** @var int The current site's id. */
    public static $site = 1;

    /** @var array<int,int> The sites `switch_to_blog` left, for `restore_current_blog`. */
    public static $switched = [];

    /** @var array<string,mixed> The network's options (`get_site_option`). */
    public static $networkOptions = [];

    /** @var bool What `wp_doing_cron()` answers. */
    public static $doingCron = false;

    /** @var array<int,array{0:string,1:string,2:string}> Every `wp_mail`: to, subject, text. */
    public static $mails = [];

    /** @var array<int,array<string,string>> Comment id → the `wp_comments` row. */
    public static $comments = [];

    /** @var array<int,array<string,string>> Comment id → meta key → value. */
    public static $meta = [];

    /** @var array<int,array{url:string,args:array}> Every `wp_remote_post`. */
    public static $requests = [];

    /** @var array<int,array<string,mixed>> The arguments of every `get_comments`. */
    public static $queries = [];

    /** @var array<int,string> The name of every option `update_option` was asked to write. */
    public static $optionWrites = [];

    /** @var array<int,array|WP_Error> Answers for the next `wp_remote_post` calls. */
    public static $responses = [];

    /** @var bool Whether `wp_remote_post` sends over the network (end-to-end tests). */
    public static $network = false;

    /** @var array<int,array{at:int,hook:string,args:array,recurrence:string|null}> */
    public static $events = [];

    /** @var array<int,array{0:int,1:string}> Every `wp_set_comment_status`: id, status. */
    public static $statusChanges = [];

    /** @var array<int,array{0:string,1:int}> E-mails WordPress would send: kind, comment id. */
    public static $emails = [];

    /**
     * @var array<int,array{0:int,1:string}> The text of each moderator's e-mail, after the
     *     `comment_moderation_text` filter: comment id, text.
     */
    public static $moderationTexts = [];

    /**
     * @var array<int,array{0:int,1:array<int,string>}> The recipients of each moderator's
     *     e-mail, after the `comment_moderation_recipients` filter: comment id, addresses.
     */
    public static $moderationRecipients = [];

    /** @var array<int,string> Post id → the e-mail of its author, who may edit its comments. */
    public static $postAuthorEmails = [];

    /** @var array<int,string> User id → e-mail address (`get_userdata`). */
    public static $userEmails = [];

    /** @var array<string,array<int,array{0:callable,1:int,2:int}>> Hook → callbacks. */
    public static $hooks = [];

    /** @var array<int,array{namespace:string,route:string,args:array}> */
    public static $routes = [];

    /** @var array<int,array{setting:string,code:string,message:string}> */
    public static $settingsErrors = [];

    /** @var array<int,array<int,string>> User id → capabilities. */
    public static $userCaps = [];

    /** @var int The current user's id (0: a visitor). */
    public static $currentUser = 0;

    /** @var bool What `is_admin()` answers. */
    public static $admin = false;

    /** @var object|null What `get_current_screen()` answers. */
    public static $screen = null;

    /** @var array<string,callable> Activation and deactivation callbacks by kind. */
    public static $lifecycle = [];

    /** @var array<string,array<int,array{id:string,callback:callable,args:array}>> Page → fields. */
    public static $fields = [];

    /** @var array<string,array> Registered settings: option → args. */
    public static $registeredSettings = [];

    /**
     * @var callable():int The site's current time, which WP-Cron measures its duplicate window
     *     from (`time()` in core); unit tests give it their fixed clock.
     */
    public static $clock = 'time';

    /**
     * Forgets everything.
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$options = [];
        self::$autoload = [];
        self::$staleOptions = [];
        self::$dbError = '';
        self::$sites = [];
        self::$site = 1;
        self::$switched = [];
        self::$networkOptions = [];
        self::$doingCron = false;
        self::$mails = [];
        self::$comments = [];
        self::$meta = [];
        self::$requests = [];
        self::$queries = [];
        self::$optionWrites = [];
        self::$responses = [];
        self::$network = false;
        self::$events = [];
        self::$statusChanges = [];
        self::$emails = [];
        self::$moderationTexts = [];
        self::$moderationRecipients = [];
        self::$postAuthorEmails = [];
        self::$userEmails = [];
        self::$hooks = [];
        self::$routes = [];
        self::$settingsErrors = [];
        self::$userCaps = [];
        self::$currentUser = 0;
        self::$admin = false;
        self::$screen = null;
        self::$lifecycle = [];
        self::$fields = [];
        self::$registeredSettings = [];
        self::$clock = 'time';
    }

    /**
     * Makes this a multisite installation with these sites; the current state is site 1's.
     *
     * @param array<int,int> $networks Site id → its network's id.
     * @return void
     */
    public static function network(array $networks): void
    {
        foreach ($networks as $id => $network) {
            self::$sites[$id] = ['network' => $network, 'url' => "https://site{$id}.example/",
                'data' => ['options' => [], 'autoload' => [], 'comments' => [], 'meta' => [], 'events' => []]];
        }
    }

    /**
     * Makes another site the current one, as `switch_to_blog` does to the tables' names.
     *
     * @param int $id The site.
     * @return void
     */
    public static function enter(int $id): void
    {
        foreach (['options', 'autoload', 'comments', 'meta', 'events'] as $table) {
            self::$sites[self::$site]['data'][$table] = self::$$table;
        }
        self::$site = $id;
        self::$staleOptions = [];
        foreach (['options', 'autoload', 'comments', 'meta', 'events'] as $table) {
            self::$$table = self::$sites[$id]['data'][$table];
        }
    }

    /**
     * Inserts a comment row directly (what `wp_insert_comment` would store).
     *
     * @param array<string,mixed> $fields Columns over the defaults.
     * @return int The new id.
     */
    public static function insertComment(array $fields): int
    {
        $id = self::$comments === [] ? 1 : max(array_keys(self::$comments)) + 1;
        $row = $fields + [
            'comment_post_ID'      => '1',
            'comment_author'       => 'Gość testowy',
            'comment_author_email' => 'gosc@example.invalid',
            'comment_author_IP'    => '192.0.2.10',
            'comment_content'      => 'Treść testowa.',
            'comment_approved'     => '0',
            'comment_type'         => 'comment',
            'comment_date_gmt'     => gmdate('Y-m-d H:i:s'),
            'user_id'              => '0',
        ];
        $row['comment_ID'] = (string)$id;
        foreach ($row as $name => $value) {
            $row[$name] = (string)$value;
        }
        self::$comments[$id] = $row;
        return $id;
    }

    /**
     * Posts a comment the way `wp_new_comment` does in WordPress 6.7 and later:
     * `pre_comment_approved` on WordPress's own decision, the content filters
     * (`wp_filter_comment`), the filter again on WordPress's own decision unless the first
     * run said spam or trash (6.0 to 6.6 run it once), the insert, then `comment_post`.
     *
     * @param array<string,mixed> $data     The comment's fields.
     * @param int|string          $decision What WordPress's own rules decided.
     * @return int The comment id.
     */
    public static function postComment(array $data, $decision = 1): int
    {
        $data += ['comment_type' => 'comment', 'user_id' => 0];
        $approved = apply_filters('pre_comment_approved', $decision, $data);
        $data['comment_content'] = apply_filters('pre_comment_content', (string)($data['comment_content'] ?? ''));
        if (!in_array($approved, ['spam', 'trash'], true)) {
            $approved = apply_filters('pre_comment_approved', $decision, $data);
        }
        $id = self::insertComment(['comment_approved' => (string)$approved] + $data);
        do_action('comment_post', $id, $approved, $data);
        return $id;
    }

    /**
     * The answer `wp_remote_post` gives next.
     *
     * @param int                 $status The HTTP status.
     * @param array<string,mixed> $body   The JSON body.
     * @return void
     */
    public static function answer(int $status, array $body = []): void
    {
        self::$responses[] = ['response' => ['code' => $status], 'body' => (string)json_encode($body)];
    }

    /**
     * The gateway's `202` taking every item of a request, as it answers by default.
     *
     * @param array<string,mixed> $args The `wp_remote_post` arguments of the request.
     * @return array{response:array{code:int},body:string} The answer.
     */
    public static function accepted(array $args): array
    {
        $body = json_decode((string)($args['body'] ?? ''), true);
        $ids = is_array($body) && is_array($body['elementy'] ?? null) ? array_column($body['elementy'], 'id') : [];
        return ['response' => ['code' => 202], 'body' => (string)json_encode(['przyjete' => $ids])];
    }

    /**
     * Makes the next `wp_remote_post` fail without an answer.
     *
     * @return void
     */
    public static function networkFailure(): void
    {
        self::$responses[] = new WP_Error('http_request_failed', 'cURL error 28: timeout');
    }

    /**
     * Writes the data part of the state to a file, for another process (end-to-end).
     *
     * @param string $path The file.
     * @return void
     */
    public static function save(string $path): void
    {
        file_put_contents($path, json_encode([
            'options'       => self::$options,
            'comments'      => self::$comments,
            'meta'          => self::$meta,
            'events'        => self::$events,
            'statusChanges' => self::$statusChanges,
        ], JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    /**
     * Reads the data part of the state from a file.
     *
     * @param string $path The file.
     * @return void
     */
    public static function load(string $path): void
    {
        $data = json_decode((string)file_get_contents($path), true);
        self::$options = $data['options'] ?? [];
        self::$comments = [];
        foreach ($data['comments'] ?? [] as $id => $row) {
            self::$comments[(int)$id] = $row;
        }
        self::$meta = [];
        foreach ($data['meta'] ?? [] as $id => $values) {
            self::$meta[(int)$id] = $values;
        }
        self::$events = $data['events'] ?? [];
        self::$statusChanges = $data['statusChanges'] ?? [];
    }

    /**
     * A comment row as an object, like `WP_Comment`.
     *
     * @param int $id The comment id.
     * @return object|null The comment.
     */
    public static function commentObject(int $id): ?object
    {
        return isset(self::$comments[$id]) ? (object)self::$comments[$id] : null;
    }
}

/** A `WP_Error`. */
class WP_Error
{
    /** @var string */
    public $code;

    /** @var string */
    public $message;

    public function __construct(string $code = '', string $message = '')
    {
        $this->code = $code;
        $this->message = $message;
    }

    public function get_error_message(): string
    {
        return $this->message;
    }
}

/** A `WP_REST_Request`, as the REST server builds it: the body is the raw input. */
class WP_REST_Request
{
    /** @var string */
    private $body = '';

    /** @var array<string,string> Canonical name → value. */
    private $headers = [];

    /** @var array<string,mixed> */
    private $params = [];

    public function __construct(string $method = 'GET', string $route = '')
    {
    }

    /** @param mixed $value */
    public function set_param(string $key, $value): void
    {
        $this->params[$key] = $value;
    }

    /** @return mixed */
    public function get_param(string $key)
    {
        return $this->params[$key] ?? null;
    }

    public function set_body(string $body): void
    {
        $this->body = $body;
    }

    public function get_body(): string
    {
        return $this->body;
    }

    public function set_header(string $name, string $value): void
    {
        $this->headers[strtolower(str_replace('-', '_', $name))] = $value;
    }

    /** @return string|null */
    public function get_header(string $name)
    {
        return $this->headers[strtolower(str_replace('-', '_', $name))] ?? null;
    }
}

/** A `WP_REST_Response`. */
class WP_REST_Response
{
    /** @var mixed */
    public $data;

    /** @var int */
    public $status;

    /** @param mixed $data */
    public function __construct($data = null, int $status = 200)
    {
        $this->data = $data;
        $this->status = $status;
    }

    public function get_status(): int
    {
        return $this->status;
    }
}

// --- Options -------------------------------------------------------------------------

function get_option($name, $default = false)
{
    if (array_key_exists($name, WpStub::$staleOptions)) {
        return WpStub::$staleOptions[$name];
    }
    // As core: `option_{$name}` sees a stored value.
    return array_key_exists($name, WpStub::$options) ? apply_filters('option_' . $name, WpStub::$options[$name]) : $default;
}

/** Core's object cache, as far as the options go: `alloptions` holds the autoloaded ones. */
function wp_cache_delete($key, $group = '')
{
    if ($group === 'options') {
        foreach (array_keys(WpStub::$staleOptions) as $name) {
            if ($name === $key || ($key === 'alloptions' && (WpStub::$autoload[$name] ?? true))) {
                unset(WpStub::$staleOptions[$name]);
            }
        }
    }
    return true;
}

/**
 * As core, as far as the plugin asks `$wpdb` itself: the options table read and written past
 * the caches, and the comment meta (one row a comment and key; orphans included), a write answering how many rows it changed. Values are compared and stored
 * serialized, as in the table. Every statement passes the `query` filter first, as in core: a
 * test changes the table there, between two statements of the plugin, as another process
 * would, or throws.
 */
final class WpStubDb
{
    /** @var string */
    public $options = 'wp_options';

    /** @var string */
    public $commentmeta = 'wp_commentmeta';

    /** @var string */
    public $last_error = '';

    /** @var array<int,mixed> The arguments of the last {@see prepare}. */
    private $args = [];

    public function esc_like($text)
    {
        return addcslashes($text, '_%\\');
    }

    public function prepare($query, ...$args)
    {
        $this->args = $args;
        return $query;
    }

    /** @return string|null */
    public function get_var($query)
    {
        $this->expect($query, 'SELECT option_value FROM wp_options WHERE option_name = %s LIMIT 1');
        [$name] = $this->args;
        $this->statement('SELECT ' . $name);
        if ($this->last_error !== '' || !array_key_exists($name, WpStub::$options)) {
            return null;
        }
        return (string)maybe_serialize(WpStub::$options[$name]);
    }

    /** @return array<int,array<string,string>> */
    public function get_results($query, $output = OBJECT)
    {
        if (strpos($query, $this->commentmeta) !== false) {
            return $this->marks($query);
        }
        $this->expect($query, 'SELECT option_name, option_value FROM wp_options WHERE option_name LIKE %s ORDER BY option_id');
        [$like] = $this->args;
        $this->statement('SELECT ' . $like);
        $start = stripslashes(substr($like, 0, -1));
        $rows = [];
        foreach ($this->last_error === '' ? WpStub::$options : [] as $name => $value) {
            if (strpos((string)$name, $start) === 0) {
                $rows[] = ['option_name' => (string)$name, 'option_value' => (string)maybe_serialize($value)];
            }
        }
        return $rows;
    }

    /** @return array<int,array<string,string>> */
    private function marks($query): array
    {
        $this->expect($query, 'SELECT comment_id, meta_value FROM wp_commentmeta WHERE meta_key = %s'
            . ' AND (meta_value NOT REGEXP %s OR CAST(meta_value AS SIGNED) < %d OR CAST(meta_value AS SIGNED) > %d)'
            . ' ORDER BY meta_id LIMIT %d');
        [$key, $pattern, $before, $after, $limit] = $this->args;
        $this->statement('SELECT ' . $key);
        $rows = [];
        foreach ($this->last_error === '' ? WpStub::$meta : [] as $id => $values) {
            $value = $values[$key] ?? null;
            if ($value !== null && (preg_match('/' . $pattern . '/', $value) !== 1 || (int)$value < $before || (int)$value > $after)) {
                $rows[] = ['comment_id' => (string)$id, 'meta_value' => $value];
            }
        }
        return array_slice($rows, 0, $limit);
    }

    /**
     * An `UPDATE` (a new value) or a `DELETE` (null) of one comment's meta.
     *
     * @return int|false
     */
    private function writeMeta(string $what, array $where, ?string $value)
    {
        ['comment_id' => $id, 'meta_key' => $key, 'meta_value' => $old] = $where;
        $this->statement($what . ' ' . $key);
        if ($this->last_error !== '') {
            return false;
        }
        if ((WpStub::$meta[$id][$key] ?? null) !== $old || $value === $old) {
            return 0;
        }
        unset(WpStub::$meta[$id][$key]);
        if ($value !== null) {
            WpStub::$meta[$id][$key] = $value;
        }
        return 1;
    }

    /** @return int|false */
    public function query($query)
    {
        $this->expect($query, "INSERT IGNORE INTO wp_options (option_name, option_value, autoload) VALUES (%s, %s, 'no')");
        [$name, $value] = $this->args;
        $this->statement('INSERT ' . $name);
        if (array_key_exists($name, WpStub::$options)) {
            return 0;
        }
        WpStub::$options[$name] = maybe_unserialize($value);
        WpStub::$autoload[$name] = false;
        return 1;
    }

    /** @return int|false */
    public function update($table, $data, $where)
    {
        if ($table === $this->commentmeta) {
            return $this->writeMeta('UPDATE', $where, $data['meta_value']);
        }
        $name = $where['option_name'];
        $this->statement('UPDATE ' . $name);
        if (!$this->holds($where) || $data['option_value'] === (string)maybe_serialize(WpStub::$options[$name])) {
            return 0;
        }
        WpStub::$options[$name] = maybe_unserialize($data['option_value']);
        return 1;
    }

    /** @return int|false */
    public function delete($table, $where)
    {
        if ($table === $this->commentmeta) {
            return $this->writeMeta('DELETE', $where, null);
        }
        $this->statement('DELETE ' . $where['option_name']);
        if (!$this->holds($where)) {
            return 0;
        }
        unset(WpStub::$options[$where['option_name']], WpStub::$autoload[$where['option_name']]);
        return 1;
    }

    private function holds(array $where): bool
    {
        return array_key_exists($where['option_name'], WpStub::$options)
            && (!isset($where['option_value'])
                || (string)maybe_serialize(WpStub::$options[$where['option_name']]) === $where['option_value']);
    }

    private function expect($query, string $known): void
    {
        if (preg_replace('/\s+/', ' ', $query) !== $known) {
            throw new LogicException('not a query the stub knows: ' . $query);
        }
    }

    /** The hook, whose callback may run statements of its own. */
    private function statement(string $what): void
    {
        $args = $this->args;
        apply_filters('query', $what);
        $this->args = $args;
        $this->last_error = WpStub::$dbError;
    }
}
$GLOBALS['wpdb'] = new WpStubDb();

/**
 * As core: `pre_update_option_{$name}` sees the value and the old one; an unchanged value
 * writes nothing; a change fires `update_option_{$name}`.
 */
function update_option($name, $value, $autoload = null)
{
    WpStub::$optionWrites[] = $name;
    $value = apply_filters('sanitize_option_' . $name, $value, $name, $value);
    $value = apply_filters('pre_update_option_' . $name, $value, get_option($name), $name);
    if (!array_key_exists($name, WpStub::$options)) {
        WpStub::$autoload[$name] = $autoload === null ? true : (bool)$autoload;
        WpStub::$options[$name] = $value;
        do_action('add_option_' . $name, $name, $value);
        return true;
    }
    $old = WpStub::$options[$name];
    if ($old === $value) {
        return false;
    }
    WpStub::$options[$name] = $value;
    do_action('update_option_' . $name, $old, $value, $name);
    return true;
}

function maybe_serialize($data)
{
    return is_array($data) || is_object($data) ? serialize($data) : $data;
}

function maybe_unserialize($data)
{
    $value = is_string($data) ? @unserialize(trim($data)) : false;
    return $value === false ? $data : $value;
}

function get_site_option($name, $default = false)
{
    return WpStub::$networkOptions[$name] ?? $default;
}

// --- Multisite -----------------------------------------------------------------------

function is_multisite()
{
    return WpStub::$sites !== [];
}

function get_current_network_id()
{
    return WpStub::$sites[WpStub::$site]['network'];
}

/** The subset of `WP_Site_Query` the plugin uses: ids in order, a page, one network. */
function get_sites($args = [])
{
    $ids = array_keys(array_filter(WpStub::$sites, static function (array $site) use ($args): bool {
        return !isset($args['network_id']) || $site['network'] === $args['network_id'];
    }));
    sort($ids);
    return array_slice($ids, $args['offset'] ?? 0, $args['number'] ?? 100);
}

function switch_to_blog($id)
{
    WpStub::$switched[] = WpStub::$site;
    WpStub::enter((int)$id);
    return true;
}

function restore_current_blog()
{
    WpStub::enter((int)array_pop(WpStub::$switched));
    return true;
}

function home_url($path = '')
{
    return rtrim(WpStub::$sites[WpStub::$site]['url'] ?? 'https://forum.example', '/') . '/' . ltrim($path, '/');
}

function add_option($name, $value = '', $deprecated = '', $autoload = null)
{
    if (array_key_exists($name, WpStub::$options)) {
        return false;
    }
    WpStub::$options[$name] = $value;
    WpStub::$autoload[$name] = !($autoload === false || $autoload === 'no');
    return true;
}

function delete_option($name)
{
    unset(WpStub::$options[$name], WpStub::$autoload[$name]);
    return true;
}

// --- Comments and their meta ---------------------------------------------------------

/** As core: the `get_comment` filter sees the comment (and may throw). */
function get_comment($comment = null, $output = OBJECT)
{
    $found = WpStub::commentObject((int)$comment);
    return $found === null ? null : apply_filters('get_comment', $found);
}

/**
 * The subset of `WP_Comment_Query` the plugin uses: status, one meta pair (`=`, `<`, `>=`),
 * user or e-mail, a `comment_date_gmt` lower bound, ids, objects or a count, a limit, the
 * order by id (descending unless `ASC`, as in core).
 */
function get_comments($args = [])
{
    WpStub::$queries[] = $args;
    $statuses = ['approve' => ['1'], 'hold' => ['0'], 'all' => ['0', '1'], 'spam' => ['spam'], 'trash' => ['trash']];
    $status = $args['status'] ?? 'all';
    $found = [];
    foreach (WpStub::$comments as $id => $row) {
        if ($status !== 'any' && !in_array($row['comment_approved'], $statuses[$status] ?? [], true)) {
            continue;
        }
        if (isset($args['meta_key'])) {
            $meta = WpStub::$meta[$id][$args['meta_key']] ?? null;
            if ($meta === null) {
                continue;
            }
            if (isset($args['meta_value'])) {
                $compare = $args['meta_compare'] ?? '=';
                $numeric = ($args['meta_type'] ?? '') === 'NUMERIC';
                $left = $numeric ? (int)$meta : $meta;
                $right = $numeric ? (int)$args['meta_value'] : (string)$args['meta_value'];
                if (($compare === '=' && $left !== $right) || ($compare === '<' && !($left < $right))
                    || ($compare === '>=' && !($left >= $right))) {
                    continue;
                }
            }
        }
        if (isset($args['user_id']) && (int)$row['user_id'] !== (int)$args['user_id']) {
            continue;
        }
        if (isset($args['author_email']) && $row['comment_author_email'] !== $args['author_email']) {
            continue;
        }
        foreach ($args['date_query'] ?? [] as $clause) {
            if (isset($clause['after']) && $row['comment_date_gmt'] <= $clause['after']) {
                continue 2;
            }
        }
        $found[] = $id;
    }
    // Core's default order is descending.
    if (strtoupper((string)($args['order'] ?? 'DESC')) === 'ASC') {
        sort($found);
    } else {
        rsort($found);
    }
    if (!empty($args['count'])) {
        return count($found);
    }
    if (!empty($args['number'])) {
        $found = array_slice($found, 0, (int)$args['number']);
    }
    if (($args['fields'] ?? '') === 'ids') {
        return $found;
    }
    return array_map([WpStub::class, 'commentObject'], $found);
}

function get_comment_meta($id, $key = '', $single = false)
{
    $value = WpStub::$meta[(int)$id][$key] ?? null;
    if ($single) {
        return $value ?? '';
    }
    return $value === null ? [] : [$value];
}

/**
 * As core's `update_metadata`: the `update_comment_metadata` short-circuit (a test returns
 * `false` there for a write the database refuses), then `false` also when the stored value
 * already is the new one, since nothing was written.
 */
function update_comment_meta($id, $key, $value, $prev = '')
{
    $key = wp_unslash($key);
    $value = (string)wp_unslash($value);
    $check = apply_filters('update_comment_metadata', null, $id, $key, $value, $prev);
    if ($check !== null) {
        return (bool)$check;
    }
    if ((WpStub::$meta[(int)$id][$key] ?? null) === $value) {
        return false;
    }
    WpStub::$meta[(int)$id][$key] = $value;
    return true;
}

function delete_comment_meta($id, $key, $value = '')
{
    unset(WpStub::$meta[(int)$id][$key]);
    return true;
}

function delete_metadata($type, $objectId, $key, $value = '', $deleteAll = false)
{
    foreach (WpStub::$meta as $id => $values) {
        if ($deleteAll || (int)$id === (int)$objectId) {
            unset(WpStub::$meta[$id][$key]);
        }
    }
    return true;
}

/**
 * As core: false when the status does not change (wpdb reports no row updated); approving
 * mails the post's author (core hooks `wp_new_comment_notify_postauthor` onto
 * `wp_set_comment_status`); then `transition_comment_status`.
 */
function wp_set_comment_status($id, $status, $wpError = false)
{
    $map = ['approve' => '1', '1' => '1', 'hold' => '0', '0' => '0', 'spam' => 'spam', 'trash' => 'trash'];
    $id = (int)$id;
    if (!isset($map[$status], WpStub::$comments[$id])) {
        return false;
    }
    $old = WpStub::$comments[$id]['comment_approved'];
    if ($old === $map[$status]) {
        return $wpError ? new WP_Error('db_update_error', 'Could not update comment status.') : false;
    }
    WpStub::$comments[$id]['comment_approved'] = $map[$status];
    WpStub::$statusChanges[] = [$id, (string)$status];
    if ($map[$status] === '1') {
        wp_new_comment_notify_postauthor($id);
    }
    wpstub_transition_comment_status($map[$status], $old, $id);
    return true;
}

/**
 * As core: the content filters run on the way in (`pre_comment_content` on slashed data,
 * `comment_save_pre` on unslashed), `wp_update_comment_data` may refuse with a `WP_Error`,
 * wpdb refuses a `comment_content` over the `text` column's 65,535 bytes (false, or the
 * error `db_update_error`), and a done update fires `edit_comment` and answers the rows
 * it changed: `1`, or `0` when the comment already read so.
 */
function wp_update_comment($commentarr, $wpError = false)
{
    $id = (int)($commentarr['comment_ID'] ?? 0);
    if (!isset(WpStub::$comments[$id])) {
        return $wpError ? new WP_Error('invalid_comment_id', 'Invalid comment ID.') : false;
    }
    $old = WpStub::$comments[$id];
    $merged = array_merge(wp_slash($old), $commentarr);
    $merged['comment_content'] = apply_filters('pre_comment_content', $merged['comment_content']);
    $data = wp_unslash($merged);
    $data['comment_content'] = apply_filters('comment_save_pre', $data['comment_content']);
    $data = apply_filters('wp_update_comment_data', $data, $old, $commentarr);
    if (is_wp_error($data)) {
        return $wpError ? $data : false;
    }
    if (strlen((string)$data['comment_content']) > 65535) {
        return $wpError ? new WP_Error('db_update_error', 'Could not update comment in the database.') : false;
    }
    foreach ($data as $name => $value) {
        WpStub::$comments[$id][$name] = (string)$value;
    }
    do_action('edit_comment', $id, $data);
    if (WpStub::$comments[$id]['comment_approved'] !== $old['comment_approved']) {
        wpstub_transition_comment_status(WpStub::$comments[$id]['comment_approved'], $old['comment_approved'], $id);
    }
    return WpStub::$comments[$id] === $old ? 0 : 1;
}

/** Core's `wp_transition_comment_status`, as far as `transition_comment_status` goes. */
function wpstub_transition_comment_status(string $new, string $old, int $id, ?object $comment = null): void
{
    $names = ['0' => 'unapproved', '1' => 'approved'];
    $new = $names[$new] ?? $new;
    $old = $names[$old] ?? $old;
    if ($new !== $old) {
        do_action('transition_comment_status', $new, $old, $comment ?? get_comment($id));
    }
}

/**
 * As core: only for a held comment (`notify_moderator` on that), then what
 * `wp_notify_moderator` does: `notify_moderator` again on the `moderation_notify` option;
 * the recipients (the `admin_email` option, and the post's author when they may edit the
 * comment and have another address) through `comment_moderation_recipients`; the text
 * through `comment_moderation_text`; one e-mail per recipient, none when nobody is left.
 * Recorded once per comment that went to anyone, in `$emails`, `$moderationRecipients`
 * and `$moderationTexts`.
 */
function wp_new_comment_notify_moderator($id)
{
    $comment = get_comment($id);
    if ($comment === null || !apply_filters('notify_moderator', $comment->comment_approved === '0', $id)) {
        return false;
    }
    if (!apply_filters('notify_moderator', get_option('moderation_notify', '1'), $id)) {
        return true;
    }
    $emails = [(string)get_option('admin_email', 'admin@example.invalid')];
    $postAuthor = WpStub::$postAuthorEmails[(int)$comment->comment_post_ID] ?? '';
    if ($postAuthor !== '' && strcasecmp($postAuthor, $emails[0]) !== 0) {
        $emails[] = $postAuthor;
    }
    $emails = apply_filters('comment_moderation_recipients', $emails, (int)$id);
    $text = apply_filters('comment_moderation_text', "A new comment is waiting for your approval\r\n", (int)$id);
    if (is_array($emails) && $emails !== []) {
        WpStub::$emails[] = ['moderator', (int)$id];
        WpStub::$moderationRecipients[] = [(int)$id, array_values($emails)];
        WpStub::$moderationTexts[] = [(int)$id, (string)$text];
    }
    return true;
}

/** As core, with the trash on: a comment not in trash or spam goes to the trash unless forced. */
function wp_delete_comment($id, $force = false)
{
    $id = (int)$id;
    $comment = get_comment($id);
    if ($comment === null) {
        return false;
    }
    if (!$force && !in_array($comment->comment_approved, ['trash', 'spam'], true)) {
        return wp_set_comment_status($id, 'trash');
    }
    do_action('delete_comment', (string)$id, $comment);
    unset(WpStub::$meta[$id], WpStub::$comments[$id]);
    do_action('deleted_comment', (string)$id, $comment);
    wpstub_transition_comment_status('delete', $comment->comment_approved, $id, $comment);
    return true;
}

/** As core, for a post deleted for good: its comments are deleted one by one, then the post. */
function wp_delete_post($postId, $force = false)
{
    do_action('before_delete_post', (int)$postId, (object)['ID' => (int)$postId]);
    foreach (WpStub::$comments as $id => $row) {
        if ((int)$row['comment_post_ID'] === (int)$postId) {
            wp_delete_comment($id, true);
        }
    }
    return true;
}

function wp_new_comment_notify_postauthor($id)
{
    $comment = get_comment($id);
    if ($comment !== null && $comment->comment_approved === '1') {
        WpStub::$emails[] = ['postauthor', (int)$id];
    }
    return true;
}

function wp_slash($value)
{
    return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value);
}

function wp_unslash($value)
{
    return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value);
}

// --- Users ---------------------------------------------------------------------------

function user_can($user, $capability, ...$args)
{
    return in_array($capability, WpStub::$userCaps[(int)$user] ?? [], true);
}

/** A user with an address in `WpStub::$userEmails`, or false as core answers for no user. */
function get_userdata($userId)
{
    $id = (int)$userId;
    if (!isset(WpStub::$userEmails[$id])) {
        return false;
    }
    return (object)['ID' => $id, 'user_email' => WpStub::$userEmails[$id]];
}

function current_user_can($capability, ...$args)
{
    return user_can(WpStub::$currentUser, $capability);
}

function get_current_user_id()
{
    return WpStub::$currentUser;
}

function wp_mail($to, $subject, $message, $headers = '', $attachments = [])
{
    // As core: the `wp_mail` filter first (another plugin's may throw).
    apply_filters('wp_mail', compact('to', 'subject', 'message', 'headers', 'attachments'));
    WpStub::$mails[] = [(string)$to, (string)$subject, (string)$message];
    return true;
}

// --- HTTP ----------------------------------------------------------------------------

/** As `WP_Http::request`: `pre_http_request` may answer (or throw) before anything is sent. */
function wp_remote_post($url, $args = [])
{
    // As core's `WP_Http::request`: the arguments are filtered before anything else.
    $args = apply_filters('http_request_args', $args, $url);
    $pre = apply_filters('pre_http_request', false, $args, $url);
    if ($pre !== false) {
        return $pre;
    }
    WpStub::$requests[] = ['url' => $url, 'args' => $args];
    if (WpStub::$network) {
        $headers = [];
        foreach ($args['headers'] ?? [] as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $args['body'] ?? '',
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY          => '',
            CURLOPT_TIMEOUT        => (int)($args['timeout'] ?? 5),
        ]);
        $body = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($body === false || $status === 0) {
            return new WP_Error('http_request_failed', 'no answer');
        }
        return apply_filters('http_response', ['response' => ['code' => $status], 'body' => (string)$body], $args, $url);
    }
    if (WpStub::$responses === []) {
        return WpStub::accepted($args);
    }
    return array_shift(WpStub::$responses);
}

function wp_remote_retrieve_response_code($response)
{
    return is_array($response) ? $response['response']['code'] : '';
}

function wp_remote_retrieve_body($response)
{
    return is_array($response) ? $response['body'] : '';
}

function is_wp_error($thing)
{
    return $thing instanceof WP_Error;
}

// --- WP-Cron -------------------------------------------------------------------------

/**
 * As core: an event is refused when one with the same action and arguments is due within
 * ten minutes of it (for an event due within ten minutes from now, or past, the window
 * reaches from any earlier one to ten minutes from now); then the `schedule_event` filter
 * sees it and may drop it (or throw).
 */
function wp_schedule_single_event($timestamp, $hook, $args = [], $wpError = false)
{
    $timestamp = (int)$timestamp;
    $now = (int)call_user_func(WpStub::$clock);
    $min = $timestamp < $now + 600 ? 0 : $timestamp - 600;
    $max = $timestamp < $now ? $now + 600 : $timestamp + 600;
    foreach (WpStub::$events as $existing) {
        if ($existing['hook'] === $hook && $existing['args'] === $args
            && $existing['at'] >= $min && $existing['at'] <= $max) {
            return $wpError ? new WP_Error('duplicate_event', 'A duplicate event already exists.') : false;
        }
    }
    $event = apply_filters('schedule_event', (object)['hook' => $hook, 'timestamp' => $timestamp,
        'schedule' => false, 'args' => $args]);
    if (!$event) {
        return false;
    }
    WpStub::$events[] = ['at' => $timestamp, 'hook' => $hook, 'args' => $args, 'recurrence' => null];
    return true;
}

function wp_schedule_event($timestamp, $recurrence, $hook, $args = [], $wpError = false)
{
    WpStub::$events[] = ['at' => (int)$timestamp, 'hook' => $hook, 'args' => $args, 'recurrence' => $recurrence];
    return true;
}

function wp_next_scheduled($hook, $args = [])
{
    foreach (WpStub::$events as $event) {
        if ($event['hook'] === $hook && $event['args'] === $args) {
            return $event['at'];
        }
    }
    return false;
}

function wp_doing_cron()
{
    return WpStub::$doingCron;
}

function wp_unschedule_hook($hook, $wpError = false)
{
    $before = count(WpStub::$events);
    WpStub::$events = array_values(array_filter(WpStub::$events, static function (array $event) use ($hook): bool {
        return $event['hook'] !== $hook;
    }));
    return $before - count(WpStub::$events);
}

// --- Hooks ---------------------------------------------------------------------------

function add_filter($hook, $callback, $priority = 10, $acceptedArgs = 1)
{
    WpStub::$hooks[$hook][] = [$callback, (int)$priority, (int)$acceptedArgs];
    return true;
}

function add_action($hook, $callback, $priority = 10, $acceptedArgs = 1)
{
    return add_filter($hook, $callback, $priority, $acceptedArgs);
}

/** @return array<int,array{0:callable,1:int,2:int}> The callbacks of a hook by priority. */
function wpstub_callbacks(string $hook): array
{
    $callbacks = WpStub::$hooks[$hook] ?? [];
    usort($callbacks, static function (array $a, array $b): int {
        return $a[1] <=> $b[1];
    });
    return $callbacks;
}

function apply_filters($hook, $value, ...$args)
{
    foreach (wpstub_callbacks($hook) as [$callback, , $accepted]) {
        $value = call_user_func_array($callback, array_slice(array_merge([$value], $args), 0, $accepted));
    }
    return $value;
}

function do_action($hook, ...$args)
{
    foreach (wpstub_callbacks($hook) as [$callback, , $accepted]) {
        call_user_func_array($callback, array_slice($args, 0, $accepted));
    }
}

function register_activation_hook($file, $callback)
{
    WpStub::$lifecycle['activate'] = $callback;
}

function register_deactivation_hook($file, $callback)
{
    WpStub::$lifecycle['deactivate'] = $callback;
}

function register_rest_route($namespace, $route, $args = [], $override = false)
{
    WpStub::$routes[] = ['namespace' => $namespace, 'route' => $route, 'args' => $args];
    return true;
}

function rest_url($path = '', $scheme = 'rest')
{
    return 'https://forum.example/wp-json/' . ltrim($path, '/');
}

function is_admin()
{
    return WpStub::$admin;
}

function load_plugin_textdomain($domain, $deprecated = false, $path = false)
{
    return true;
}

function plugin_basename($file)
{
    return basename(dirname($file)) . '/' . basename($file);
}

function __return_true()
{
    return true;
}

function __return_false()
{
    return false;
}

// --- Translation and escaping --------------------------------------------------------

function __($text, $domain = 'default')
{
    return $text;
}

function esc_html__($text, $domain = 'default')
{
    return esc_html($text);
}

function esc_html($text)
{
    return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
}

function esc_attr($text)
{
    return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
}

function esc_textarea($text)
{
    return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
}

function sanitize_textarea_field($text)
{
    return trim(strip_tags((string)$text));
}

function checked($checked, $current = true, $display = true)
{
    return (string)$checked === (string)$current ? " checked='checked'" : '';
}

function selected($selected, $current = true, $display = true)
{
    return (string)$selected === (string)$current ? " selected='selected'" : '';
}

function wp_date($format, $timestamp = null, $timezone = null)
{
    return gmdate($format, (int)$timestamp);
}

// --- Admin: the Settings API ---------------------------------------------------------

function add_options_page($pageTitle, $menuTitle, $capability, $slug, $callback = '', $position = null)
{
    return 'settings_page_' . $slug;
}

function register_setting($group, $option, $args = [])
{
    WpStub::$registeredSettings[$option] = $args;
    if (isset($args['sanitize_callback'])) {
        add_filter('sanitize_option_' . $option, $args['sanitize_callback']);
    }
}

function add_settings_section($id, $title, $callback, $page, $args = [])
{
}

function add_settings_field($id, $title, $callback, $page, $section = 'default', $args = [])
{
    WpStub::$fields[$page][] = ['id' => $id, 'callback' => $callback, 'args' => $args];
}

function add_settings_error($setting, $code, $message, $type = 'error')
{
    WpStub::$settingsErrors[] = ['setting' => $setting, 'code' => $code, 'message' => $message];
}

function settings_fields($group)
{
    echo '<input type="hidden" name="option_page" value="' . esc_attr($group) . '" />';
}

function do_settings_sections($page)
{
    foreach (WpStub::$fields[$page] ?? [] as $field) {
        call_user_func($field['callback'], $field['args']);
    }
}

function submit_button($text = '', $type = 'primary', $name = 'submit', $wrap = true, $other = '')
{
    echo '<input type="submit" />';
}

function admin_url($path = '')
{
    return 'https://forum.example/wp-admin/' . ltrim($path, '/');
}

function esc_url($url)
{
    return str_replace(['&', "'"], ['&#038;', '&#039;'], (string)$url);
}

function wp_nonce_url($url, $action = -1, $name = '_wpnonce')
{
    return $url . '&' . $name . '=' . wpstub_nonce($action);
}

/** A stand-in nonce: bound to its action and the current user. */
function wpstub_nonce($action): string
{
    return substr(md5($action . '|' . WpStub::$currentUser), 0, 10);
}

/** As core, which dies on a bad nonce: here an exception a test can expect. */
function check_admin_referer($action = -1, $name = '_wpnonce')
{
    if (($_REQUEST[$name] ?? '') !== wpstub_nonce($action)) {
        throw new RuntimeException('check_admin_referer');
    }
    return 1;
}

function wp_die($message = '', $title = '', $args = [])
{
    throw new RuntimeException('wp_die');
}

/** As core: the `wp_redirect` filter sees the location first (a test throws there). */
function wp_safe_redirect($location, $status = 302, $by = 'WordPress')
{
    return (bool)apply_filters('wp_redirect', $location, $status);
}

function get_current_screen()
{
    return WpStub::$screen;
}
