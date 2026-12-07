<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Public-facing controller for adoption applications. Renders the per-listing
 and collective adoption forms, validates submissions with captcha and rate
 limiting, checks the blacklist and duplicate guard, inserts the application
 into the database, and sends an admin notification email.
*/

declare(strict_types=1);

namespace Luster\Addons\Adoption\Controllers;

use Luster\Addons\Adoption\AdoptionRepo;
use Luster\Core\Application;
use Luster\Core\Captcha;
use Luster\Core\RateLimit;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Core\Validator;
use Luster\Repositories\BlacklistRepo;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\CollectiveFormUrlResolver;
use Luster\Support\CollectiveSuccessMessage;
use Luster\Support\FormGuard;
use Luster\Support\FormTextRules;
use Luster\Support\ListingSuccessMessage;
use Luster\Support\OwnerNotice;

/**
 * Public adoption application form.
 *
 * Routes (registered by AdoptionAddon::registerRoutes()):
 *   POST /adopt/{id}          — validates input, inserts application, redirects to host page.
 *   POST /adopt-collective    — validates input for collective form, inserts, redirects.
 *
 * Only available when the listing has for_adoption=1 in lstr_fanlisting_settings
 * and the listing is not inactive, and never while the Adoption add-on is switched
 * off: public/embed/adopt.php calls these methods itself, not through the routes,
 * so both check (see switchedOff()).
 */
final class AdoptPublicController
{
    private const NOT_ACCEPTING = 'This listing is not accepting adoption applications.';

    public function __construct(private readonly Application $app) {}

    /**
     * True while Disable on the Add-ons page has the add-on switched off. The routes
     * are gone then, but the adoption snippet calls this controller directly, so
     * each submit checks too: nothing is saved, emailed or counted.
     */
    private function switchedOff(): bool
    {
        return !$this->app->isAddonInstalled('Adoption');
    }

    // -----------------------------------------------------------------------
    // POST /adopt/{id}
    // -----------------------------------------------------------------------

    /**
     * Processes a per-listing adoption application.
     *
     * Applies rate limiting, honeypot, captcha, Validator, blacklist, and
     * duplicate checks. On success inserts the application, sends an admin
     * notification email, and redirects with a flash success message.
     */
    public function submit(Request $request, array $params): Response
    {
        if ($this->switchedOff()) {
            return Response::notFound(self::NOT_ACCEPTING);
        }

        $listingId     = (int) ($params['id'] ?? 0);
        $baseUrl       = $this->app->getBaseUrl();
        $session       = $this->app->getSession();
        $ip            = $request->ip();
        $embedReturnTo = (string) $session->get('lstr_embed_return_to', '');
        $marker        = (string) $request->post('_luster_embed_form', '');
        $listing = $this->requireAdoptableListing($listingId);
        if ($listing instanceof Response) {
            return $listing;
        }
        $fallbackUrl = $listing->url;

        // Rate limiting
        $rateLimit = $this->app->getRateLimit();
        if ($rateLimit->isBlocked($ip, RateLimit::ACTION_PUBLIC_ADOPT)) {
            $session->set('lstr_flash_error:' . $marker, 'Too many requests. Please try again later.');
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        // Honeypot — silent reject; fake success so bots see no difference
        $guard = new FormGuard($this->app->getDatabase());
        if ($guard->isTrapped($request)) {
            $session->remove('lstr_embed_return_to');
            $session->set('lstr_flash_success_html:' . $marker, $this->successMessage()->render($listing, 'adopt-submitted'));
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        // Count every real submission against the rate limit, not just invalid
        // ones - one call here covers every branch below (captcha,
        // validation, blacklist, duplicate application, and success) instead
        // of scattering per-branch hits that both missed some rejection
        // paths and double-counted others.
        $rateLimit->hitDefault($ip, RateLimit::ACTION_PUBLIC_ADOPT);

        // The time check (FormGuard), then the question. Either way the fan gets
        // the form back with what they typed, and a new question.
        // What the fan typed: handed back if the form is refused, and the boxes checked for blocked words.
        $old = [
            'name'    => trim((string) $request->post('name',    '')),
            'email'   => trim((string) $request->post('email',   '')),
            'url'     => trim((string) $request->post('url',     '')),
            'message' => trim((string) $request->post('message', '')),
        ];
        $form = $guard->check($request, 'adopt', $listingId);
        if (!$form->ok() || !Captcha::validate((string) $request->post('captcha_answer', ''), $form)) {
            $session->set('lstr_flash_error:' . $marker, $form->message ?? 'Incorrect answer — please try again.');
            $session->set('lstr_flash_old:' . $marker, $old);
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        $name    = trim((string) $request->post('name',    ''));
        $email   = trim((string) $request->post('email',   ''));
        $url     = trim((string) $request->post('url',     ''));
        $message = trim((string) $request->post('message', ''));

        $v = new Validator(['name' => $name, 'email' => $email, 'url' => $url, 'message' => $message]);
        $v->field('name')->required()->maxLength(100);
        $v->field('email')->required()->email()->maxLength(255);
        $v->field('url')->httpUrl()->maxLength(500);
        $v->field('message')->maxLength(2000);

        if ($v->fails()) {
            $session->set('lstr_flash_error:' . $marker, implode(' ', $v->allErrors()));
            $session->set('lstr_flash_old:' . $marker, ['name' => $name, 'email' => $email, 'url' => $url, 'message' => $message]);
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        // Blocked words in every box the fan typed in, and too many links in the message
        // (FormTextRules), now the lengths are known to be right. Already counted against
        // the rate limit above.
        $textProblem = FormTextRules::problem($old, [$old['message']], new SiteSettingsRepo($this->app->getDatabase()));
        if ($textProblem !== null) {
            $session->set('lstr_flash_error:' . $marker, $textProblem);
            $session->set('lstr_flash_old:' . $marker, $old);
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        $db           = $this->app->getDatabase();
        $adoptionRepo = new AdoptionRepo($db);

        // Blacklist check
        if ((new BlacklistRepo($db))->isBlocked($email)) {
            $session->set('lstr_flash_error:' . $marker, 'That email address cannot be used to submit an application.');
            $session->set('lstr_flash_old:' . $marker, ['name' => $name, 'email' => $email, 'url' => $url, 'message' => $message]);
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        // Duplicate check — one active application per email per listing
        if ($adoptionRepo->hasPendingApplication($listingId, $email)) {
            $session->set('lstr_flash_error:' . $marker, 'An application for this listing from that email address is already pending review.');
            $session->set('lstr_flash_old:' . $marker, ['name' => $name, 'email' => $email, 'url' => $url, 'message' => $message]);
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        $adoptionRepo->insert($listingId, [
            'name'    => $name,
            'email'   => $email,
            'url'     => $url,
            'message' => $message !== '' ? $message : null,
        ]);

        // Admin notification email. Failures are non-fatal.
        $notice = OwnerNotice::for($this->app);
        try {
            $config = $this->app->getConfig();
            $tokens = EmailTemplateRepo::buildAdoptionTokens(
                listingName      : $listing->title,
                listingUrl       : $listing->url,
                siteName         : (string) $config->get('site_name',   ''),
                ownerName        : (string) $config->get('owner_name',  ''),
                ownerEmail       : (string) $config->get('owner_email', ''),
                applicantName    : $name,
                applicantEmail   : $email,
                applicantUrl     : $url,
                applicantMessage : $message,
                listingSubject   : $listing->subject,
                listingType      : (new ListingSettingsRepo($this->app->getDatabase()))->getPublicListingType($listing),
            );
            $notice->send(
                $listingId,
                EmailTemplateRepo::TYPE_ADOPTION_APPLIED,
                $tokens,
                $notice->addressFor($listing),
                (string) $config->get('owner_name', ''),
                "adoption application notice for {$listing->title}",
            );
        } catch (\Throwable $e) {
            $notice->reportFailure("adoption application notice for {$listing->title}", $e);
        }

        $session->remove('lstr_embed_return_to');
        $session->set('lstr_flash_success_html:' . $marker, $this->successMessage()->render($listing, 'adopt-submitted'));
        return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
    }

    /**
     * The listing's Success Message, for a real application and the trap's fake one
     * alike. The collective's form (collectiveSubmit()) keeps Luster's own message.
     */
    private function successMessage(): ListingSuccessMessage
    {
        $db = $this->app->getDatabase();

        return new ListingSuccessMessage(new ListingSettingsRepo($db), new SiteSettingsRepo($db));
    }

    // -----------------------------------------------------------------------
    // POST /adopt-collective
    // -----------------------------------------------------------------------

    /**
     * Processes a collective adoption application.
     *
     * Validates the submitted listing_id against the adoptable-listing set
     * (IDOR guard), then applies the same rate limit, honeypot, captcha,
     * blacklist, and duplicate guards as the per-listing form before inserting.
     */
    public function collectiveSubmit(Request $request, array $params): Response
    {
        if ($this->switchedOff()) {
            return Response::notFound(self::NOT_ACCEPTING);
        }

        $baseUrl       = $this->app->getBaseUrl();
        $config        = $this->app->getConfig();
        $session       = $this->app->getSession();
        $ip            = $request->ip();
        $embedReturnTo = (string) $session->get('lstr_embed_return_to', '');
        $marker        = 'adopt_collective';
        $siteUrl       = (string) ($config->get('site_url', '') ?: $baseUrl);
        $adoptOverride = (new SiteSettingsRepo($this->app->getDatabase()))->get('collective_form_url_adopt');
        // A blank Host page URL means adopt.php, the filename its box shows.
        $fallbackUrl   = CollectiveFormUrlResolver::resolve(trim((string) $adoptOverride) !== '' ? $adoptOverride : 'adopt.php', $siteUrl, $siteUrl);

        // Rate limiting
        $rateLimit = $this->app->getRateLimit();
        if ($rateLimit->isBlocked($ip, RateLimit::ACTION_PUBLIC_ADOPT)) {
            $session->set('lstr_flash_error:' . $marker, 'Too many requests. Please try again later.');
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        // Honeypot — silent reject; fake success so bots see no difference
        $guard = new FormGuard($this->app->getDatabase());
        if ($guard->isTrapped($request)) {
            $session->remove('lstr_embed_return_to');
            $session->set('lstr_flash_success_html:' . $marker, $this->collectiveSubmitted((int) $request->post('listing_id', 0)));
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        // Count every real submission against the rate limit, not just invalid
        // ones - one call here covers every branch below (captcha,
        // validation, invalid listing, blacklist, duplicate application, and
        // success) instead of scattering per-branch hits that both missed
        // some rejection paths and double-counted others.
        $rateLimit->hitDefault($ip, RateLimit::ACTION_PUBLIC_ADOPT);

        // The time check (FormGuard), then the question. Either way the fan gets
        // the form back with what they typed, and a new question.
        // What the fan typed (and picked): handed back if the form is refused, and the boxes
        // checked for blocked words.
        $old = [
            'listing_id' => trim((string) $request->post('listing_id', '')),
            'name'       => trim((string) $request->post('name',       '')),
            'email'      => trim((string) $request->post('email',      '')),
            'url'        => trim((string) $request->post('url',        '')),
            'message'    => trim((string) $request->post('message',    '')),
        ];
        $form = $guard->check($request, 'adopt', 0);
        if (!$form->ok() || !Captcha::validate((string) $request->post('captcha_answer', ''), $form)) {
            $session->set('lstr_flash_error:' . $marker, $form->message ?? 'Incorrect answer — please try again.');
            $session->set('lstr_flash_old:' . $marker, $old);
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        $listingId = (int) $request->post('listing_id', 0);
        $name      = trim((string) $request->post('name',    ''));
        $email     = trim((string) $request->post('email',   ''));
        $url       = trim((string) $request->post('url',     ''));
        $message   = trim((string) $request->post('message', ''));

        $v = new Validator(['listing_id' => (string) $listingId, 'name' => $name, 'email' => $email, 'url' => $url, 'message' => $message]);
        $v->field('listing_id')->required();
        $v->field('name')->required()->maxLength(100);
        $v->field('email')->required()->email()->maxLength(255);
        $v->field('url')->httpUrl()->maxLength(500);
        $v->field('message')->maxLength(2000);

        if ($v->fails()) {
            $session->set('lstr_flash_error:' . $marker, implode(' ', $v->allErrors()));
            $session->set('lstr_flash_old:' . $marker, ['listing_id' => (string) $listingId, 'name' => $name, 'email' => $email, 'url' => $url, 'message' => $message]);
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        // Blocked words in every box the fan typed in, and too many links in the message
        // (FormTextRules), now the lengths are known to be right. Already counted against
        // the rate limit above.
        $textProblem = FormTextRules::problem($old, [$old['message']], new SiteSettingsRepo($this->app->getDatabase()));
        if ($textProblem !== null) {
            $session->set('lstr_flash_error:' . $marker, $textProblem);
            $session->set('lstr_flash_old:' . $marker, $old);
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        $db           = $this->app->getDatabase();
        $settingsRepo = new ListingSettingsRepo($db);
        $listingRepo  = new ListingRepo($db, $this->app->getConfig());

        // Verify the listing is actually adoptable (prevents IDOR for non-adoptable listings)
        $adoptable = $settingsRepo->getAdoptableListings($listingRepo);
        $validIds  = array_column($adoptable, 'id');
        if (!in_array($listingId, $validIds, true)) {
            $session->set('lstr_flash_error:' . $marker, 'The selected listing is not available for adoption.');
            $session->set('lstr_flash_old:' . $marker, ['listing_id' => (string) $listingId, 'name' => $name, 'email' => $email, 'url' => $url, 'message' => $message]);
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        $adoptionRepo = new AdoptionRepo($db);

        // Blacklist check
        if ((new BlacklistRepo($db))->isBlocked($email)) {
            $session->set('lstr_flash_error:' . $marker, 'That email address cannot be used to submit an application.');
            $session->set('lstr_flash_old:' . $marker, ['listing_id' => (string) $listingId, 'name' => $name, 'email' => $email, 'url' => $url, 'message' => $message]);
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        // Duplicate check — one active application per email per listing
        if ($adoptionRepo->hasPendingApplication($listingId, $email)) {
            $session->set('lstr_flash_error:' . $marker, 'An application for this listing from that email address is already pending review.');
            $session->set('lstr_flash_old:' . $marker, ['listing_id' => (string) $listingId, 'name' => $name, 'email' => $email, 'url' => $url, 'message' => $message]);
            return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
        }

        $adoptionRepo->insert($listingId, [
            'name'    => $name,
            'email'   => $email,
            'url'     => $url,
            'message' => $message !== '' ? $message : null,
        ]);

        // Admin notification email. Failures are non-fatal.
        $listing = null;
        $notice  = OwnerNotice::for($this->app);
        try {
            $config  = $this->app->getConfig();
            $listing = $listingRepo->getById($listingId);
            $tokens  = EmailTemplateRepo::buildAdoptionTokens(
                listingName      : $listing?->title ?? '',
                listingUrl       : $listing?->url   ?? '',
                siteName         : (string) $config->get('site_name',   ''),
                ownerName        : (string) $config->get('owner_name',  ''),
                ownerEmail       : (string) $config->get('owner_email', ''),
                applicantName    : $name,
                applicantEmail   : $email,
                applicantUrl     : $url,
                applicantMessage : $message,
                listingSubject   : $listing?->subject ?? '',
                listingType      : $listing !== null
                    ? (new ListingSettingsRepo($this->app->getDatabase()))->getPublicListingType($listing)
                    : 'listing',
            );
            $notice->send(
                $listingId,
                EmailTemplateRepo::TYPE_ADOPTION_APPLIED,
                $tokens,
                $notice->addressFor($listing),
                (string) $config->get('owner_name', ''),
                'adoption application notice for ' . ($listing?->title ?? 'a listing'),
            );
        } catch (\Throwable $e) {
            $notice->reportFailure('adoption application notice for ' . ($listing?->title ?? 'a listing'), $e);
        }

        $session->remove('lstr_embed_return_to');
        $session->set('lstr_flash_success_html:' . $marker, $this->collectiveSubmitted($listingId));
        return Response::redirect($embedReturnTo !== '' ? $embedReturnTo : $fallbackUrl);
    }

    /**
     * The collective form's "application received" words: the Collective Success
     * Message's adoption moment, naming the chosen listing when it's one open for
     * adoption (a real application only gets here with one). The real application and
     * the spam trap both use this, so they read the same.
     */
    private function collectiveSubmitted(int $listingId): string
    {
        $db          = $this->app->getDatabase();
        $listingRepo = new ListingRepo($db, $this->app->getConfig());
        $adoptable   = array_column((new ListingSettingsRepo($db))->getAdoptableListings($listingRepo), 'id');
        $listing     = in_array($listingId, $adoptable, true) ? $listingRepo->getById($listingId) : null;

        return (new CollectiveSuccessMessage(new SiteSettingsRepo($db)))->render('adopt-submitted', [
            'listing_title' => $listing?->title ?? '',
            'listing_url'   => $listing?->url ?? '',
        ]);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * Returns the listing if it exists, is not inactive, and has for_adoption=true.
     * Returns a 404 Response otherwise. Both failure modes return the same generic
     * message so the public route does not leak internal listing state.
     *
     * @return \Luster\Models\Listing|Response
     */
    private function requireAdoptableListing(int $listingId): mixed
    {
        $db          = $this->app->getDatabase();
        $listingRepo = new ListingRepo($db, $this->app->getConfig());
        $listing     = $listingRepo->getById($listingId);

        if ($listing === null || $listing->trouble) {
            return Response::notFound(self::NOT_ACCEPTING);
        }

        $settingsRepo = new ListingSettingsRepo($db);
        if (!$settingsRepo->getForAdoption($listingId)) {
            return Response::notFound(self::NOT_ACCEPTING);
        }

        return $listing;
    }

}
