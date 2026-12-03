<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Public controller for the KIM update flow. Fans sign in with their email
 and password to reach a dashboard showing the KIM entries that use that
 password, across every fanlisting. From there they can update their details, change their
 password, or remove individual entries. Session-based authentication
 persists across requests until the fan signs out.
*/

declare(strict_types=1);

namespace Luster\Addons\Kim\Controllers;

use Luster\Addons\Kim\KimMemberRepo;
use Luster\Addons\Kim\KimPasswordResetRepo;
use Luster\Addons\Kim\KimSignIn;
use Luster\Core\Application;
use Luster\Core\Mailer;
use Luster\Core\PasswordPolicy;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Core\Validator;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\CollectiveSuccessMessage;
use Luster\Support\FormGuard;
use Luster\Support\MemberChangeList;
use Luster\Support\OwnerNotice;

/**
 * Public KIM update flow — sign in then manage all entries.
 *
 * POST /kim/update/sign-in      — authenticate; store session; redirect to dashboard
 * POST /kim/update/save         — apply bulk changes / removals to selected entries
 *
 * Never while the KIM add-on is switched off: public/embed/kim-update.php calls
 * these methods itself, not through the routes, so both check (see switchedOff()).
 */
final class KimUpdateController
{
    private const CHANGED_MESSAGE = 'Something about these entries changed, so nothing was saved. Please check them and try again.';
    private const SWITCHED_OFF    = 'The KIM list is not taking changes.';

    public function __construct(private readonly Application $app) {}

    /**
     * True while Disable on the Add-ons page has KIM switched off. The routes are gone
     * then, but the update snippet calls this controller directly, so each submit
     * checks too: nobody is signed in, and nothing is saved, emailed or counted.
     */
    private function switchedOff(): bool
    {
        return !$this->app->isAddonInstalled('Kim');
    }

    // -----------------------------------------------------------------------
    // POST /kim/update/sign-in
    // -----------------------------------------------------------------------

    /**
     * Authenticates a KIM fan by checking their email and password against
     * every entry at that address. It needs an approved match, as it always has,
     * and the sign-in only reaches the entries the password matched (KimSignIn).
     */
    public function submitSignIn(Request $request, array $params): Response
    {
        if ($this->switchedOff()) {
            return Response::notFound(self::SWITCHED_OFF);
        }

        $baseUrl       = $this->app->getBaseUrl();
        $session       = $this->app->getSession();
        $rateLimit     = $this->app->getRateLimit();
        $ip            = $request->ip();
        $embedReturnTo = (string) $session->get('lstr_embed_return_to', '');
        $siteUrl       = (string) $this->app->getConfig()->get('site_url', '');
        $fallbackUrl   = \Luster\Addons\Kim\KimPageLink::address(
            (new SiteSettingsRepo($this->app->getDatabase()))->get('kim_url_update') ?: 'kim-update.php',
            $siteUrl !== '' ? $siteUrl : $baseUrl,
        );

        if ($rateLimit->isBlocked($ip, 'kim_update')) {
            $session->set('lstr_flash_error:kim_update', 'Too many attempts. Please try again later.');
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        // Honeypot. A real sign-in shows no message either: the dashboard (or, for a
        // trapped one, the sign-in form again) is all there is to see.
        $guard = new FormGuard($this->app->getDatabase());
        if ($guard->isTrapped($request)) {
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        $email    = trim((string) $request->post('email',    ''));
        $password = (string)      $request->post('password', '');

        $v = new Validator(['email' => $email, 'password' => $password]);
        $v->field('email')->required()->email()->maxLength(255);
        $v->field('password')->required();

        if ($v->fails()) {
            $rateLimit->hit($ip, 'kim_update', 5, 3600);
            $session->set('lstr_flash_error:kim_update', implode(' ', $v->allErrors()));
            $session->set('lstr_flash_old_email:kim_update', $email);
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        $kimRepo = new KimMemberRepo($this->app->getDatabase());
        $members = $kimRepo->findAllByEmail($email);

        // Entries sharing one hash are only checked once.
        $matched       = [];
        $checked       = [];
        $authenticated = false;
        foreach ($members as $member) {
            $checked[$member->password] ??= password_verify($password, $member->password);
            if ($checked[$member->password]) {
                $matched[]     = $member;
                $authenticated = $authenticated || !$member->pending;
            }
        }

        if (!$authenticated) {
            $rateLimit->hit($ip, 'kim_update', 5, 3600);
            $session->set('lstr_flash_error:kim_update', 'No matching entry found, or incorrect password.');
            $session->set('lstr_flash_old_email:kim_update', $email);
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        $rateLimit->clear($ip, 'kim_update');
        KimSignIn::remember($session, $email, $matched);

        return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
    }

    // -----------------------------------------------------------------------
    // POST /kim/update/save
    // -----------------------------------------------------------------------

    /**
     * Applies bulk updates and removals submitted from the dashboard.
     *
     * Every submitted id has to be an entry this sign-in can reach, and if any isn't,
     * nothing is saved. The entries being written are locked and checked again before
     * the writes and stay locked through them, because an entry's id staying the same
     * doesn't stop it changing hands mid-save. Mail goes after the commit. When the
     * email address changes, the auth session is cleared to force re-authentication.
     */
    public function submitSave(Request $request, array $params): Response
    {
        if ($this->switchedOff()) {
            return Response::notFound(self::SWITCHED_OFF);
        }

        $baseUrl       = $this->app->getBaseUrl();
        $session       = $this->app->getSession();
        $authedEmail   = KimSignIn::email($session);
        $embedReturnTo = (string) $session->get('lstr_embed_return_to', '');
        $siteUrl       = (string) $this->app->getConfig()->get('site_url', '');
        $kimUpdateUrl  = \Luster\Addons\Kim\KimPageLink::address(
            (new SiteSettingsRepo($this->app->getDatabase()))->get('kim_url_update') ?: 'kim-update.php',
            $siteUrl !== '' ? $siteUrl : $baseUrl,
        );
        $dashboardUrl  = $embedReturnTo !== '' ? $embedReturnTo : $kimUpdateUrl;

        if ($authedEmail === '') {
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $kimUpdateUrl);
        }

        // Honeypot. A trapped save goes through every check a real one does and ends with
        // the message the real one would give, but writes and sends nothing (below).
        $trapped = (new FormGuard($this->app->getDatabase()))->isTrapped($request);

        $db          = $this->app->getDatabase();
        $kimRepo     = new KimMemberRepo($db);
        $listingRepo = new ListingRepo($db, $this->app->getConfig());

        // The entries this sign-in can still reach (security guard)
        $reachable = KimSignIn::currentEntries($kimRepo, $session);
        if ($reachable === []) {
            $session->set('lstr_flash_error:kim_update', KimSignIn::SIGN_IN_AGAIN);
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $kimUpdateUrl);
        }
        $reachableIds = array_map(static fn($m) => $m->id, $reachable);

        // Removals (Remove? column in the merged form)
        $deleteIds = array_values(array_unique(array_map('intval', (array) $request->post('remove_ids', []))));

        // Updates — exclude entries that are also marked for removal
        $submittedIds = array_values(array_unique(array_map('intval', (array) $request->post('entry_ids', []))));
        $targetIds    = array_values(array_diff($submittedIds, $deleteIds));

        $newName            = trim((string) $request->post('new_name',             ''));
        $newUrl             = trim((string) $request->post('new_url',              ''));
        $newEmail           = trim((string) $request->post('new_email',            ''));
        $newPassword        = (string)      $request->post('new_password',         '');
        $newPasswordConfirm = (string)      $request->post('new_password_confirm', '');

        $hasFieldChanges = $newName !== '' || $newUrl !== '' || $newEmail !== '' || $newPassword !== '';

        // What the fan typed and which entries they picked, so a form sent back with an
        // error shows them again instead of blank boxes and every entry ticked. Never
        // the passwords, and never the Remove? ticks. The kept entries are the ones being
        // updated ($targetIds): one ticked for removal too isn't ticked for an update
        // again, since its Remove? tick comes back blank. Taken back out once it's saved.
        $session->set('lstr_flash_old:kim_update', [
            'new_name'  => $newName,
            'new_url'   => $newUrl,
            'new_email' => $newEmail,
            'entry_ids' => $targetIds,
        ]);

        // The ids as submitted. One that can't be reached refuses the whole save,
        // rather than quietly saving the rest.
        if (array_diff(array_merge($deleteIds, $submittedIds), $reachableIds) !== []) {
            $session->set('lstr_flash_error:kim_update', self::CHANGED_MESSAGE);
            return Response::redirect($dashboardUrl);
        }

        if ($deleteIds === [] && ($targetIds === [] || !$hasFieldChanges)) {
            $session->set('lstr_flash_error:kim_update', ($targetIds === [] && $deleteIds === []) ? 'No entries selected.' : 'No changes were submitted.');
            return Response::redirect($dashboardUrl);
        }

        // Validate update fields (only when there are entries to update)
        if ($targetIds !== [] && $hasFieldChanges) {
            if ($newUrl !== '') {
                $vUrl = new Validator(['new_url' => $newUrl]);
                $vUrl->field('new_url')->httpUrl()->maxLength(500);
                if ($vUrl->fails()) {
                    $session->set('lstr_flash_error:kim_update', implode(' ', $vUrl->allErrors()));
                    return Response::redirect($dashboardUrl);
                }
            }

            if ($newEmail !== '') {
                $vEmail = new Validator(['new_email' => $newEmail]);
                $vEmail->field('new_email')->email()->maxLength(255);
                if ($vEmail->fails()) {
                    $session->set('lstr_flash_error:kim_update', implode(' ', $vEmail->allErrors()));
                    return Response::redirect($dashboardUrl);
                }
            }

            if ($newPassword !== '') {
                $vPw = new Validator(['new_password' => $newPassword]);
                PasswordPolicy::apply($vPw->field('new_password'));
                if ($vPw->fails()) {
                    $session->set('lstr_flash_error:kim_update', implode(' ', $vPw->allErrors()));
                    return Response::redirect($dashboardUrl);
                }
                if ($newPassword !== $newPasswordConfirm) {
                    $session->set('lstr_flash_error:kim_update', 'New passwords do not match.');
                    return Response::redirect($dashboardUrl);
                }
            }
        }

        $updateTargets = $hasFieldChanges ? $targetIds : [];

        if ($trapped) {
            // The same "address taken" check as the real save (read only), so the same
            // message and the same email outcome.
            if ($newEmail !== '' && $newEmail !== $authedEmail) {
                $byId = [];
                foreach ($reachable as $entry) {
                    $byId[$entry->id] = $entry;
                }
                foreach ($updateTargets as $tid) {
                    $holder = $kimRepo->findByEmailAndFanlisting($newEmail, $byId[$tid]->fanlistingId);
                    if ($holder !== null && $holder->id !== $tid) {
                        $session->set('lstr_flash_error:kim_update', 'That email address is already registered for one or more of the selected fanlistings. Email not changed.');
                        $newEmail = '';
                        break;
                    }
                }
            }

            // The real save takes the typed values back out once it's saved; so does this.
            $session->remove('lstr_flash_old:kim_update');

            return $this->afterSave(
                self::successAction($updateTargets !== [], $authedEmail, $newEmail, KimSignIn::wouldStillReach($session, $deleteIds)),
                $embedReturnTo,
                $kimUpdateUrl,
                $dashboardUrl,
            );
        }

        $newHash       = ($updateTargets !== [] && $newPassword !== '') ? password_hash($newPassword, PASSWORD_ARGON2ID) : null;
        $locked        = [];

        $db->beginTransaction();
        try {
            $locked = $kimRepo->lockByIds(array_merge($deleteIds, $updateTargets));

            foreach (array_merge($deleteIds, $updateTargets) as $id) {
                if (!isset($locked[$id]) || !KimSignIn::canReach($locked[$id], $session)) {
                    $db->rollBack();
                    KimSignIn::currentEntries($kimRepo, $session);
                    $session->set('lstr_flash_error:kim_update', self::CHANGED_MESSAGE);
                    return Response::redirect($dashboardUrl);
                }
            }

            // For email changes: check for conflicts across all target entries
            if ($newEmail !== '' && $newEmail !== $authedEmail) {
                foreach ($updateTargets as $tid) {
                    $holder = $kimRepo->findByEmailAndFanlisting($newEmail, $locked[$tid]->fanlistingId);
                    if ($holder !== null && $holder->id !== $tid) {
                        $session->set('lstr_flash_error:kim_update', 'That email address is already registered for one or more of the selected fanlistings. Email not changed.');
                        // Clear newEmail so the rest of the update still proceeds
                        $newEmail = '';
                        break;
                    }
                }
            }

            // Delete entries marked for removal first
            $kimRepo->deleteByIds($deleteIds);

            // Apply updates
            $resetRepo = new KimPasswordResetRepo($db);
            foreach ($updateTargets as $tid) {
                $fields = [];
                if ($newName !== '')    $fields['name']     = $newName;
                if ($newUrl !== '')     $fields['url']       = $newUrl;
                if ($newEmail !== '')   $fields['email']     = $newEmail;
                if ($newHash !== null)  $fields['password'] = $newHash;

                if ($fields !== []) {
                    $kimRepo->update($tid, $fields);
                }

                // A link for the old address, or from before a new password, mustn't work now.
                if ($newHash !== null || ($newEmail !== '' && mb_strtolower($newEmail, 'UTF-8') !== mb_strtolower($locked[$tid]->email, 'UTF-8'))) {
                    $resetRepo->deleteByMember($tid);
                }
            }

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->pdo()->inTransaction()) {
                $db->rollBack();
            }
            error_log('[KIM] Saving a fan\'s entries failed: ' . $e->getMessage());
            $session->set('lstr_flash_error:kim_update', "Couldn't save your changes because of a database error. Nothing was changed.");
            return Response::redirect($dashboardUrl);
        }

        $session->remove('lstr_flash_old:kim_update');
        $stillReaches = KimSignIn::afterSave($session, $deleteIds, $updateTargets, $newHash);

        // Send the confirmation emails now the changes are saved
        $config    = $this->app->getConfig();
        $siteName  = (string) $config->get('site_name', '');
        $ownerName  = (string) $config->get('owner_name',  '');
        $ownerEmail = (string) $config->get('owner_email', '');
        $emailRepo  = new EmailTemplateRepo($db);

        foreach ($updateTargets as $tid) {
            $member = $locked[$tid];

            // Send update confirmation email
            try {
                $listing     = $listingRepo->getById($member->fanlistingId);
                $listingName = $listing !== null ? ($listing->subject ?: $listing->title) : $siteName;
                $listingUrl  = $listing !== null ? $listing->url : (string) $this->app->getConfig()->get('site_url', '');
                $recipientEmail = $newEmail !== '' ? $newEmail : $member->email;
                $recipientName  = $newName  !== '' ? $newName  : $member->name;

                $tokens = EmailTemplateRepo::buildKimTokens(
                    listingName:    $listingName,
                    listingUrl:     $listingUrl,
                    siteName:       $siteName,
                    ownerName:      $ownerName,
                    ownerEmail:     $ownerEmail,
                    kimName:        $recipientName,
                    kimEmail:       $recipientEmail,
                    kimUrl:         $newUrl !== '' ? $newUrl : ($member->url ?? ''),
                    listingSubject: $listing->subject ?? '',
                    listingType:    $listing !== null
                        ? (new ListingSettingsRepo($this->app->getDatabase()))->getListingType((int) $listing->id)
                        : 'listing',
                    kimUpdateUrl:   \Luster\Addons\Kim\KimPageLink::address(
                        (new \Luster\Repositories\SiteSettingsRepo($this->app->getDatabase()))->get('kim_url_update') ?: 'kim-update.php',
                        ((string) $config->get('site_url', '')) ?: (string) $config->get('app_url', ''),
                    ),
                );
                [$subject, $body] = $emailRepo->resolveForListing(null, EmailTemplateRepo::TYPE_KIM_UPDATE, $tokens);
                if ($subject !== '') {
                    (new Mailer($config))->send($recipientEmail, $recipientName, $subject, $body);
                }
            } catch (\Throwable $e) {
                error_log('[KIM] Update confirmation email failed: ' . $e->getMessage());
            }
        }

        $this->notifyOwner($locked, $deleteIds, $updateTargets, $newName, $newUrl, $newEmail, $newHash !== null, $listingRepo);

        return $this->afterSave(
            self::successAction($updateTargets !== [], $authedEmail, $newEmail, $stillReaches),
            $embedReturnTo,
            $kimUpdateUrl,
            $dashboardUrl,
        );
    }

    /**
     * Which message a save ends with, from what it really did: the email it really
     * changed ('' when it was refused because the address is taken) and whether the
     * sign-in still reaches an entry afterwards. The real save and a trapped one both
     * decide here, so they can't drift apart.
     *
     *  - kim-email-changed  entries were updated with a new address: sign in again with it
     *  - kim-removed        nothing this sign-in reached is left
     *  - kim-updated        everything else
     */
    public static function successAction(bool $updated, string $authedEmail, string $newEmail, bool $stillReaches): string
    {
        if ($updated && $newEmail !== '' && $newEmail !== $authedEmail) {
            return 'kim-email-changed';
        }

        return $stillReaches ? 'kim-updated' : 'kim-removed';
    }

    /**
     * The end of a save, real or trapped: its message, and where it goes. A new address
     * or no entries left means the sign-in is over.
     */
    private function afterSave(string $action, string $embedReturnTo, string $kimUpdateUrl, string $dashboardUrl): Response
    {
        $session = $this->app->getSession();
        $session->set('lstr_flash_success_html:kim_update', (new CollectiveSuccessMessage(new SiteSettingsRepo($this->app->getDatabase())))->render($action));

        if ($action === 'kim-updated') {
            return Response::redirect($dashboardUrl);
        }

        KimSignIn::forget($session);
        if ($action === 'kim-removed') {
            $session->remove('lstr_embed_return_to');
        }

        return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $kimUpdateUrl);
    }

    /**
     * Tells the owner what this save did (best-effort: it's already committed). One save
     * can touch entries on many listings, so each address gets one email about its entries.
     *
     * @param array<int, object> $locked        The entries as they were before the save, by id.
     * @param list<int>          $deleteIds
     * @param list<int>          $updateTargets
     */
    private function notifyOwner(
        array $locked,
        array $deleteIds,
        array $updateTargets,
        string $newName,
        string $newUrl,
        string $newEmail,
        bool $passwordChanged,
        ListingRepo $listingRepo,
    ): void {
        $notice = OwnerNotice::for($this->app);
        $what   = 'KIM update notice';

        try {
            $entries = [];
            foreach ($deleteIds as $id) {
                $entries[] = $this->ownerEntry($locked[$id], [MemberChangeList::REMOVED_KIM_ENTRY], $listingRepo);
            }
            foreach ($updateTargets as $id) {
                $member  = $locked[$id];
                $changes = array_filter(
                    ['name' => $newName, 'url' => $newUrl, 'email' => $newEmail],
                    static fn(string $value, string $column): bool => $value !== '' && $value !== (string) ($member->{$column} ?? ''),
                    ARRAY_FILTER_USE_BOTH,
                );
                $entries[] = $this->ownerEntry(
                    $member,
                    MemberChangeList::lines($changes, ['name' => $member->name, 'url' => $member->url ?? '', 'email' => $member->email], [], $passwordChanged),
                    $listingRepo,
                );
            }

            $config   = $this->app->getConfig();
            $siteName = (string) $config->get('site_name', '');
            $tokens   = EmailTemplateRepo::buildKimTokens(
                siteName:   $siteName,
                ownerName:  (string) $config->get('owner_name', ''),
                ownerEmail: (string) $config->get('owner_email', ''),
                siteUrl:    (string) $config->get('site_url', ''),
            );

            $notice->sendForEachAddress(EmailTemplateRepo::TYPE_NOTIFY_KIM_UPDATE, $tokens, $entries, $siteName, $what);
        } catch (\Throwable $e) {
            $notice->reportFailure($what, $e);
        }
    }

    /**
     * One entry's part of the owner's notice. $member is as it was before this save,
     * so the owner sees the details they know this entry by.
     *
     * @param list<string> $lines
     * @return array{listing: ?\Luster\Models\Listing, heading: string, lines: list<string>, identity: array<string, string>}
     */
    private function ownerEntry(object $member, array $lines, ListingRepo $listingRepo): array
    {
        $listing = $listingRepo->getById($member->fanlistingId);

        return [
            'listing'  => $listing,
            'heading'  => $listing !== null ? ($listing->subject ?: $listing->title) : 'A listing that no longer exists',
            'lines'    => $lines,
            'identity' => [
                '{kim_name}'  => (string) $member->name,
                '{kim_email}' => (string) $member->email,
                '{kim_url}'   => (string) ($member->url ?? ''),
            ],
        ];
    }
}
