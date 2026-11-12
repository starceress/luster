<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The spam checks every public form shares.

  - A hidden trap field whose name is different on every Luster site, so a bot
    made for Luster can't know to leave it empty. A filled-in trap gets a fake
    success. The old shared name, website_confirm, is still caught.
  - A time check. Every form shown gets its own entry in the session (open()),
    and a form sent less than 3 seconds after it was shown is turned away
    (check()). The entry is good for one send, so a bot can't fetch one form
    and reuse it, and two tabs never share one. It also keeps the answer to
    the form's question (Captcha).

 Member forms (Update, Reset and the like) only get the trap: a password or an
 emailed link already gates them, and password managers can send them in under
 3 seconds.

 Admin previews run inside preview(). The embeds they run see none of what
 public forms keep in the session and keep nothing there, and afterwards it's
 all as it was: a fan's form open in another tab keeps its entry, its pending
 message, what they typed and where they go back to.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Database;
use Luster\Core\Request;
use Luster\Core\View;
use Luster\Repositories\SiteSettingsRepo;

final class FormGuard
{
    /** Where the entries live in the session: id => form, scope, at (and answer). */
    public const SESSION_KEY = 'lstr_forms';

    /** The hidden field holding a form's id. */
    public const ID_FIELD = '_luster_form_id';

    /** The trap's name before it was different on every site. Still caught. */
    public const OLD_TRAP = 'website_confirm';

    /** lstr_site_settings key of the random secret the trap's name comes from. */
    public const SECRET_KEY = 'form_secret';

    /** A form sent sooner than this after it was shown is turned away. */
    public const MIN_SECONDS = 3;

    /** A form older than this needs refreshing (the session usually ends sooner). */
    public const MAX_SECONDS = 86400;

    /** The most forms one visitor keeps open; the oldest goes first. */
    public const MAX_FORMS = 30;

    /** The id previews get. No entry ever has it. */
    public const PREVIEW_ID = 'preview';

    public const QUICK_MESSAGE   = 'That was quick! Please wait a moment, then send it again.';
    public const REFRESH_MESSAGE = 'This form needs refreshing. Your details have been kept, so please send it again.';

    /**
     * The trap's name is one of these plus a number from 10 to 99, picked by the
     * site's secret. Spam bots go for website fields. Each has a hyphen, which an
     * additional field's name can't (FieldController allows letters, digits and
     * underscores only), so the trap can never take a real field's name.
     */
    private const TRAP_WORDS = [
        'homepage-link', 'blog-url', 'your-site', 'site-address',
        'web-page', 'home-url', 'personal-site', 'website-link',
    ];

    /**
     * What public forms keep in the session, by key prefix: their messages and
     * what the fan typed, where to send the fan back, the form entries, a
     * member's sign-in, the rules a fan agreed to, the old math question. A
     * preview runs without them (preview()). The admin's own keys, like its
     * flash messages (no colon) and the updater's lstr_update_* steps, aren't
     * among them.
     */
    private const PUBLIC_KEYS = [
        'lstr_flash_error:', 'lstr_flash_old:', 'lstr_flash_old_email:', 'lstr_flash_success_html:',
        'lstr_embed_return_to', self::SESSION_KEY, 'captcha_', 'lstr_rules_agreed_',
        'lstr_update_authed_', 'lstr_update_formtoken_', 'lstr_kim_update_authed', 'lstr_kim_update_entries',
    ];

    /** How many preview() calls are running (one inside another counts twice). */
    private static int $previewDepth = 0;

    private ?string $secret = null;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /** @param (\Closure(): int)|null $clock The time now, in seconds; time() unless a test says otherwise. */
    public function __construct(private readonly Database $db, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn(): int => time();
    }

    // -----------------------------------------------------------------
    // The trap
    // -----------------------------------------------------------------

    /** This site's trap name, like "blog-url-47". The same on every request. */
    public function trapName(): string
    {
        $hash   = hash_hmac('sha256', 'trap', $this->secret());
        $word   = self::TRAP_WORDS[hexdec(substr($hash, 0, 8)) % count(self::TRAP_WORDS)];
        $number = 10 + hexdec(substr($hash, 8, 8)) % 90;
        return $word . '-' . $number;
    }

    /** The hidden trap, alone: what member forms get. */
    public function trapField(): string
    {
        return '<div style="display:none" aria-hidden="true"><input type="text" name="'
            . View::e($this->trapName()) . '" tabindex="-1" autocomplete="off"></div>';
    }

    /** Whether the trap, under this site's name or the old one, has anything in it. */
    public function isTrapped(Request $request): bool
    {
        return self::filled($request->post($this->trapName()))
            || self::filled($request->post(self::OLD_TRAP));
    }

    // -----------------------------------------------------------------
    // The form's entry and the time check
    // -----------------------------------------------------------------

    /**
     * Gives a form about to be shown its own entry and returns its id. $scope is
     * the listing, or 0 for a collective form. Entries over a day old go, and so
     * do the oldest past MAX_FORMS, and the math question's old session slots.
     * In preview mode it keeps nothing and returns PREVIEW_ID.
     */
    public function open(string $formKey, int $scope): string
    {
        if (self::previewing()) {
            return self::PREVIEW_ID;
        }

        $now   = ($this->clock)();
        $forms = [];
        foreach ((array) ($_SESSION[self::SESSION_KEY] ?? []) as $id => $entry) {
            if (is_string($id) && is_array($entry) && is_int($entry['at'] ?? null) && $now - $entry['at'] <= self::MAX_SECONDS) {
                $forms[$id] = $entry;
            }
        }
        uasort($forms, static fn(array $a, array $b): int => $a['at'] <=> $b['at']);
        while (count($forms) >= self::MAX_FORMS) {
            array_shift($forms);
        }

        $id         = bin2hex(random_bytes(16));
        $forms[$id] = ['form' => $formKey, 'scope' => $scope, 'at' => $now];
        $_SESSION[self::SESSION_KEY] = $forms;

        // Before this, the math question kept its answer in a slot per form type.
        foreach (array_keys($_SESSION) as $key) {
            if (is_string($key) && preg_match('/^captcha_.+_(answer|question)$/', $key) === 1) {
                unset($_SESSION[$key]);
            }
        }

        return $id;
    }

    /** The hidden fields a new-submission form carries: the trap and its id. */
    public function fields(string $formId): string
    {
        return $this->trapField()
            . '<input type="hidden" name="' . self::ID_FIELD . '" value="' . View::e($formId) . '">';
    }

    /**
     * Takes the entry the form was shown with out of the session (one send per
     * form shown) and checks it: there, for this form and scope, at least
     * MIN_SECONDS old and no more than MAX_SECONDS.
     */
    public function check(Request $request, string $formKey, int $scope): FormCheck
    {
        $id    = $request->post(self::ID_FIELD);
        $id    = is_string($id) ? $id : '';
        $entry = null;
        if ($id !== '' && is_array($_SESSION[self::SESSION_KEY] ?? null) && is_array($_SESSION[self::SESSION_KEY][$id] ?? null)) {
            $entry = $_SESSION[self::SESSION_KEY][$id];
            unset($_SESSION[self::SESSION_KEY][$id]);
        }

        if ($entry === null || ($entry['form'] ?? null) !== $formKey || ($entry['scope'] ?? null) !== $scope || !is_int($entry['at'] ?? null)) {
            return FormCheck::refused(self::REFRESH_MESSAGE);
        }
        $age = ($this->clock)() - $entry['at'];
        if ($age > self::MAX_SECONDS) {
            return FormCheck::refused(self::REFRESH_MESSAGE);
        }
        if ($age < self::MIN_SECONDS) {
            return FormCheck::refused(self::QUICK_MESSAGE);
        }
        return FormCheck::passed($entry);
    }

    /**
     * Keeps the answer to a form's question in its entry. Nothing is kept in
     * preview mode, or for an id with no entry (PREVIEW_ID, or one already sent).
     */
    public static function keepAnswer(string $formId, mixed $answer): void
    {
        if (self::previewing() || !is_array($_SESSION[self::SESSION_KEY][$formId] ?? null)) {
            return;
        }
        $_SESSION[self::SESSION_KEY][$formId]['answer'] = $answer;
    }

    // -----------------------------------------------------------------
    // Preview mode
    // -----------------------------------------------------------------

    /**
     * Runs $render in preview mode and returns what it returns.
     *
     * The real embeds a preview runs read and use up what public forms keep in
     * the session (PUBLIC_KEYS): a fan's pending message and what they typed,
     * where to send them back. So the outermost preview takes all of that out
     * first, letting the preview see none of it, and afterwards drops whatever
     * the preview left there and puts the fan's back, even when $render throws.
     * While it runs, open() keeps no entry. A preview inside a preview stays
     * one until the outer one ends.
     *
     * @template T
     * @param callable(): T $render
     * @return T
     */
    public static function preview(callable $render): mixed
    {
        $outer = self::$previewDepth === 0;
        $kept  = $outer ? self::takePublicState() : [];
        self::$previewDepth++;
        try {
            return $render();
        } finally {
            self::$previewDepth--;
            if ($outer) {
                self::putBackPublicState($kept);
            }
        }
    }

    public static function previewing(): bool
    {
        return self::$previewDepth > 0;
    }

    /** @return array<string, mixed> The public forms' keys, taken out of the session. */
    private static function takePublicState(): array
    {
        $kept = [];
        foreach (array_keys($_SESSION ?? []) as $key) {
            if (self::isPublicKey((string) $key)) {
                $kept[$key] = $_SESSION[$key];
                unset($_SESSION[$key]);
            }
        }
        return $kept;
    }

    /** @param array<string, mixed> $kept What takePublicState() took out. */
    private static function putBackPublicState(array $kept): void
    {
        if ($kept === [] && !isset($_SESSION)) {
            return;
        }
        foreach (array_keys($_SESSION ?? []) as $key) {
            if (self::isPublicKey((string) $key)) {
                unset($_SESSION[$key]);
            }
        }
        foreach ($kept as $key => $value) {
            $_SESSION[$key] = $value;
        }
    }

    private static function isPublicKey(string $key): bool
    {
        foreach (self::PUBLIC_KEYS as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }
        return false;
    }

    // -----------------------------------------------------------------

    /**
     * The site's secret, made the first time it's needed. Inserted without
     * overwriting, then read back, so two first requests at once agree on
     * whichever landed. Anything but 64 hex characters, or a failed read, throws.
     */
    private function secret(): string
    {
        if ($this->secret !== null) {
            return $this->secret;
        }

        $settings = new SiteSettingsRepo($this->db);
        $stored   = $settings->getStrict(self::SECRET_KEY);
        if ($stored === null) {
            $insert = ($this->db->isSqlite() ? 'INSERT OR IGNORE' : 'INSERT IGNORE')
                . ' INTO lstr_site_settings (setting_key, setting_value) VALUES (:key, :value)';
            $this->db->prepare($insert)->execute(['key' => self::SECRET_KEY, 'value' => bin2hex(random_bytes(32))]);
            $stored = $settings->getStrict(self::SECRET_KEY);
        }
        if ($stored === null || preg_match('/^[0-9a-f]{64}$/', $stored) !== 1) {
            throw new \RuntimeException("Luster couldn't read its form secret (" . self::SECRET_KEY . ' in lstr_site_settings).');
        }

        return $this->secret = $stored;
    }

    private static function filled(mixed $value): bool
    {
        return is_array($value) ? $value !== [] : $value !== null && (string) $value !== '';
    }
}
