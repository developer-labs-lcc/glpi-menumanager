<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-11-03
 */

namespace GlpiPlugin\Menumanager\Controller;

use Glpi\Controller\AbstractController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Menumanager\Asset;
use GlpiPlugin\Menumanager\Cast;
use GlpiPlugin\Menumanager\Csrf;
use GlpiPlugin\Menumanager\Licence;
use GlpiPlugin\Menumanager\LicenceRenewal;
use GlpiPlugin\Menumanager\LicenceReturn;
use GlpiPlugin\Menumanager\Pro;
use GlpiPlugin\Menumanager\Rights;
use Html;
use Session;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The licence key of the Pro functions (settings, tab Info; see Licence): POST "operation" = "store"
 * with "code" (the key – the signed one, checked offline, or a short one of 20 characters, with which the signed key is
 * fetched from developer-labs.com; answer "fetch" when the browser has to ask, which then posts the answer with
 * "activate_answer") and "name" (the licensee, as in the licence; both checked, then stored) or
 * "remove" (both removed). Answers with "error" (the reason for the user, 422; "field": "code" or
 * "name", the field to correct) or "done". "buy_link" (with "origin", the origin of the page in the
 * browser) answers with "url": the address of "See all Pro functions" with a new token and the
 * address of this GLPI, so a bought licence comes back by itself (see LicenceReturn and
 * licenceReturn()); with "upgrade" = "1" ("Extend licence") the address of the extension instead,
 * with licensee, key and users in its fragment (LicenceReturn::upgradeUrl()); with "renewal" = "1" ("Renew licence
 * (20 % loyalty discount)") the renewal with "#renewal?…". Only for users who may
 * also reset everything: the licence concerns all users, like GLPI's configuration.
 */
final class LicenceController extends AbstractController
{
    // No method constraint: GLPI before 11.0.7 never matched plugin routes limited to POST.
    #[Route('/licence', name: 'licence')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function licence(Request $request): Response
    {
        if (!SettingsController::canReset()) {
            throw new AccessDeniedHttpException();
        }
        if ($request->getMethod() !== 'POST') {
            throw new MethodNotAllowedHttpException(['POST']);
        }
        $operation = Cast::string($request->request->all()['operation'] ?? '');
        if ($operation === 'buy_link') {
            $input = $request->request->all();

            return JsonAnswer::of(['url' => self::buyUrl($request, Cast::string($input['upgrade'] ?? '') === '1', Cast::string($input['renewal'] ?? '') === '1')]);
        }
        if ($operation === 'remove') {
            Licence::remove();
            Session::addMessageAfterRedirect(__('The licence key was removed.', 'menumanager'));

            return JsonAnswer::of(['done' => true]);
        }
        // "Check now" in the tab Info: the server asks for a renewed key at once (see LicenceRenewal)
        if ($operation === 'renew_check') {
            $status = LicenceRenewal::check(true);

            return JsonAnswer::of([
                'status'  => $status,
                'message' => $status === '' ? __('Nothing to check: the licence does not end within the next 30 days and is for enough users, or the automatic renewal is switched off.', 'menumanager') : LicenceRenewal::statusText(LicenceRenewal::state()),
                'renewed' => $status === 'renewed',
            ]);
        }
        // The answer of developer-labs.com to a short licence key, fetched by the browser (see above): checked here
        // like a key entered by hand (LicenceRenewal::takeAnswer(): the signed key is verified offline)
        if ($operation === 'activate_answer') {
            $input  = $request->request->all();
            $short  = Cast::string($input['code'] ?? '');
            $old    = self::storedLicence();
            $answer = ['status' => Cast::string($input['status'] ?? ''), 'key' => mb_substr(Cast::string($input['key'] ?? ''), 0, Licence::MAX_INPUT),
                'name' => mb_substr(Cast::string($input['name'] ?? ''), 0, 400), 'short' => mb_substr(Cast::string($input['short'] ?? ''), 0, 64)];
            $error = Licence::isShort($short) ? LicenceRenewal::takeAnswer($answer, $short) : __('Please enter the licence key.', 'menumanager');
            if ($error !== '') {
                return JsonAnswer::of(['error' => $error, 'field' => 'code'], 422);
            }
            self::thank($old, Licence::verify(Licence::stored(), Licence::storedName(), date('Y-m-d')), 'activated with the short licence key (browser)');

            return JsonAnswer::of(['done' => true]);
        }
        if ($operation !== 'store') {
            return JsonAnswer::of(['error' => __('Unknown setting.', 'menumanager')], 400);
        }
        $code = trim(Cast::string($request->request->all()['code'] ?? ''));
        $name = trim(Cast::string($request->request->all()['name'] ?? ''));
        if ($name === '') {
            return JsonAnswer::of(['error' => __('Please enter the licensee.', 'menumanager'), 'field' => 'name'], 422);
        }
        // Kept whatever happens to the key: the field shows it again (Licence::rememberName())
        Licence::rememberName($name);
        if ($code === '') {
            return JsonAnswer::of(['error' => __('Please enter the licence key.', 'menumanager'), 'field' => 'code'], 422);
        }
        // A short licence key (20 characters): the signed key is fetched from developer-labs.com (LicenceRenewal::activate());
        // not reached from the server: the browser asks and posts the answer (operation "activate_answer")
        if (Licence::isShort($code)) {
            $old    = self::storedLicence();
            $result = LicenceRenewal::activate($name, $code);
            if ($result['browser']) {
                return JsonAnswer::of(['fetch' => ['url' => LicenceRenewal::url(), 'name' => $name, 'key' => Licence::formatShort($code)], 'offline' => LicenceRenewal::offlineMessage()]);
            }
            if ($result['error'] !== '') {
                return JsonAnswer::of(['error' => $result['error'], 'field' => 'code'], 422);
            }
            self::thank($old, Licence::verify(Licence::stored(), Licence::storedName(), date('Y-m-d')), 'activated with the short licence key');

            return JsonAnswer::of(['done' => true]);
        }
        // Checked first for the field to mark: a wrong or too long name concerns the licensee, all
        // other reasons the key
        $check = Licence::verify($code, $name, date('Y-m-d'));
        if ($check['error'] !== '') {
            return JsonAnswer::of(['error' => Licence::message($check['error']), 'field' => in_array($check['error'], ['name', 'licensee'], true) ? 'name' : 'code'], 422);
        }
        $old   = self::storedLicence();
        $error = Licence::store($code, $name);
        if ($error !== '') {
            return JsonAnswer::of(['error' => $error, 'field' => 'code'], 422);
        }
        // (the short key of this licence, for the tab Licence – briefly, if developer-labs.com can be reached)
        LicenceRenewal::fetchShort();
        // (shown after the page is loaded again: the badges turn green with it)
        self::thank($old, $check, 'entered by hand');

        return JsonAnswer::of(['done' => true]);
    }

    /**
     * Last day and users of the licence stored now (also an expired one), null without a valid key:
     * to tell an extension (same last day, more users) from a new or renewed licence.
     *
     * @return array{until: string, users: int}|null
     */
    private static function storedLicence(): ?array
    {
        $check = Licence::verify(Licence::stored(), Licence::storedName(), date('Y-m-d'));

        return in_array($check['error'], ['', 'expired'], true) && $check['until'] !== '' ? ['until' => $check['until'], 'users' => $check['users']] : null;
    }

    /**
     * The message after a key was stored ($new: its values; $old: see storedLicence()): "extended to
     * N users" for an extension (also noted in the state of LicenceRenewal and GLPI's event log), else
     * "unlocked until".
     *
     * @param array{until: string, users: int}|null $old
     * @param array{until: string, users: int}      $new
     */
    private static function thank(?array $old, array $new, string $source): void
    {
        $until = Cast::string(Html::convDate($new['until']));
        if (LicenceRenewal::noteTaken($old, ['until' => $new['until'], 'users' => $new['users']], $source)) {
            $users = $new['users'] > 0 ? sprintf(_n('%d user', '%d users', $new['users'], 'menumanager'), $new['users']) : __('any number of users', 'menumanager');
            Session::addMessageAfterRedirect(sprintf(__('The licence was extended to %1$s (valid until %2$s). Thank you!', 'menumanager'), $users, $until));

            return;
        }
        Session::addMessageAfterRedirect(sprintf(__('The Pro functions are unlocked until %s. Thank you!', 'menumanager'), $until));
    }

    /**
     * The answer of developer-labs.com about a renewed key, fetched by the browser of an
     * administrator (menumanager.js, see LicenceRenewal::browserData()): POST with "status" and, for
     * "renewed", "key" and "name" – in the body, never in the address. The plugin checks a new key
     * itself (LicenceRenewal::apply()), so nothing but a valid, later key for the stored licensee is
     * ever taken. Answers with the status acted on ('' = nothing was due).
     */
    // No method constraint: GLPI before 11.0.7 never matched plugin routes limited to POST.
    #[Route('/licence/renew', name: 'licence_renew')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function renew(Request $request): Response
    {
        if (!SettingsController::canReset()) {
            throw new AccessDeniedHttpException();
        }
        if ($request->getMethod() !== 'POST') {
            throw new MethodNotAllowedHttpException(['POST']);
        }
        $input  = $request->request->all();
        $answer = [
            'status' => Cast::string($input['status'] ?? ''),
            'key'    => mb_substr(Cast::string($input['key'] ?? ''), 0, Licence::MAX_INPUT),
            'name'   => mb_substr(Cast::string($input['name'] ?? ''), 0, 400),
        ];
        $status = LicenceRenewal::handle($answer, 'browser');
        if ($status === 'renewed') {
            $state = LicenceRenewal::state();
            $users = (int) $state['users'];
            Session::addMessageAfterRedirect($state['kind'] === 'extended'
                ? sprintf(__('The licence of the Menu Manager was extended automatically to %1$s (valid until %2$s).', 'menumanager'), $users > 0 ? sprintf(_n('%d user', '%d users', $users, 'menumanager'), $users) : __('any number of users', 'menumanager'), Cast::string(Html::convDate($state['until'])))
                : sprintf(__('The licence of the Menu Manager was renewed automatically until %s.', 'menumanager'), Cast::string(Html::convDate($state['until']))));
        }

        return JsonAnswer::of(['status' => $status]);
    }

    /**
     * The address of "See all Pro functions" with "return" and a new token (see LicenceReturn); the
     * plain address if no address of this GLPI can be made. $upgrade ("Extend licence"): with the
     * stored licensee and key (also an expired one) and the users of this GLPI in the fragment
     * (LicenceReturn::upgradeUrl()) – without a stored key the same as "See all Pro functions". The users sent along
     * for "Extend licence": those of the stored licence if it is for more than are active, else the active ones. $renewal ("Renew
     * licence (20 % loyalty discount)"): the same with "#renewal?…", only while LicenceRenewal::discount() offers it.
     */
    private static function buyUrl(Request $request, bool $upgrade = false, bool $renewal = false): string
    {
        // "Extend licence": the users of the licence stored now if it is for more than are active (an extension
        // starts from the licence, never below it), else the active users; 0 (any number) counts as none
        $stored  = self::storedLicence();
        $users   = Pro::countUsers();
        $upgrade = $upgrade && $stored !== null;
        if ($upgrade && $stored['users'] > $users) {
            $users = $stored['users'];
        }
        $prices = ConfigController::pricesUrl($upgrade ? $users : null);
        $return = LicenceReturn::returnAddress(
            Cast::string($request->request->all()['origin'] ?? ''),
            $request->getSchemeAndHttpHost(),
            Asset::rootDoc(),
        );
        $url = $return === '' ? $prices : LicenceReturn::buyUrl($prices, $return, LicenceReturn::issue(Cast::int(Session::getLoginUserID())));
        if ($renewal && LicenceRenewal::discount() !== null) {
            return LicenceReturn::upgradeUrl($url, Licence::storedName(), Licence::shownKey(), Pro::countUsers(), 'renewal');
        }
        if (!$upgrade) {
            return $url;
        }

        return LicenceReturn::upgradeUrl($url, Licence::storedName(), Licence::shownKey(), $users);
    }

    /**
     * The page the browser comes back to after buying a licence (see LicenceReturn): GET with "token",
     * "name" and "key" keeps them in the session and shows the page again without them (303: the key
     * does not stay in the address bar, the history or the access log of later pages); GET without
     * them shows the licence with "Take over" – or why it cannot be taken over, with name and key to
     * enter by hand. POST "operation" = "confirm" (the form of the page, with GLPI's CSRF check)
     * checks everything again, stores the licence, uses up the token and leads to the editor.
     * Nothing is stored without that click.
     */
    // No method constraint: GLPI before 11.0.7 never matched plugin routes limited to POST.
    #[Route('/licence/return', name: 'licence_return')]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function licenceReturn(Request $request): Response
    {
        $root_doc = Asset::rootDoc();
        $page     = $root_doc . LicenceReturn::PATH;
        $query    = $request->query->all();
        if ($request->getMethod() === 'GET' && (isset($query['token']) || isset($query['name']) || isset($query['key']))) {
            $values = LicenceReturn::fromQuery($query);
            // The page shows the short licence key, not the long signed one: if the website did not send it along,
            // it is asked for once now (briefly; kept in the session with the rest) – only for a key that fits and a
            // valid, unused token of this GLPI (another website cannot make this GLPI ask developer-labs.com by
            // sending a browser here)
            if ($values['short'] === '' && LicenceReturn::state(LicenceReturn::tokens(), $values['token'], time()) === ''
                && in_array(Licence::verify($values['key'], $values['name'], date('Y-m-d'))['error'], ['', 'expired'], true)) {
                $values['short'] = LicenceRenewal::shortFor($values['name'], $values['key']);
            }
            $_SESSION[LicenceReturn::SESSION_KEY] = $values;

            return new RedirectResponse($page, 303);
        }
        $values = LicenceReturn::fromSession($_SESSION[LicenceReturn::SESSION_KEY] ?? null);
        $now    = time();
        $today  = date('Y-m-d');
        $problem = $values === null ? 'missing' : LicenceReturn::problem($values, LicenceReturn::tokens($now), SettingsController::canReset(), $today, $now);
        if ($request->getMethod() === 'POST' && $values !== null && $problem === '' && Cast::string($request->request->all()['operation'] ?? '') === 'confirm') {
            $old   = self::storedLicence();
            $error = Licence::store($values['key'], $values['name'], $today, $values['short']);
            if ($error === '') {
                LicenceReturn::markUsed($values['token'], $now);
                unset($_SESSION[LicenceReturn::SESSION_KEY]);
                // (the short key of the licence for the tab Licence: the website brings back the signed key only)
                LicenceRenewal::fetchShort();
                // (an extension – same last day, more users – says so, see thank())
                self::thank($old, Licence::verify($values['key'], $values['name'], $today), 'taken over after buying');

                return new RedirectResponse($root_doc . '/plugins/menumanager/config', 303);
            }
            // (checked just before: only if the configuration could not be written)
            $problem = 'store';
        }
        $check = $values !== null ? Licence::verify($values['key'], $values['name'], $today) : null;
        // The name brought back is remembered for the field "Licensee" of the tab Info (for users who
        // may enter licences), also if it cannot be taken over here and is entered by hand later.
        // Only on the POST of the page (with GLPI's CSRF check): a GET, which another website could
        // send in the background, changes nothing in GLPI's configuration.
        if ($values !== null && $request->getMethod() === 'POST' && SettingsController::canReset()) {
            Licence::rememberName($values['name']);
        }
        // A valid key: with its values (also on a page with another problem, e.g. a used link)
        $valid = $check !== null && $check['error'] === '';

        return $this->render('@menumanager/licence_return.html.twig', [
            'title'       => __('Take over the licence', 'menumanager'),
            'problem'     => $problem,
            'message'     => $problem === 'store' ? __('The licence could not be stored', 'menumanager') : LicenceReturn::message($problem),
            // As brought back (the key in its normal form once it is valid), for entering by hand
            // (no name brought back: the one entered last in this GLPI, see Licence::rememberName();
            // nothing brought back at all: no fields, there is nothing to enter by hand)
            'name'        => $valid ? $check['name'] : ($values === null ? '' : ($values['name'] !== '' ? $values['name'] : Licence::enteredName())),
            'key'         => $valid ? $check['key'] : ($values['key'] ?? ''),
            // the short licence key, shown instead of the long signed one when known
            'short'       => $values['short'] ?? '',
            'until'       => $valid ? Cast::string(Html::convDate($check['until'])) : '',
            'users'       => $valid ? ($check['users'] > 0 ? sprintf(_n('%d user', '%d users', $check['users'], 'menumanager'), $check['users']) : __('any number of users', 'menumanager')) : '',
            // A licence stored now is replaced: the question says so (with its licensee)
            'replaces'    => $problem === '' && Licence::stored() !== '' ? Licence::storedName() : null,
            'action'      => $page,
            'csrf_token'  => Csrf::token(),
            // Back to the editor (for users who may enter licences with "?licence=1": the settings open on
            // the tab Licence, for entering by hand, see editor.js), else to GLPI's start page
            'editor_url'  => Rights::canUpdate() ? $root_doc . '/plugins/menumanager/config' . (SettingsController::canReset() ? '?licence=1' : '') : '',
            'home_url'    => $root_doc . (Session::getCurrentInterface() === 'helpdesk' ? '/front/helpdesk.public.php' : '/front/central.php'),
            'is_helpdesk' => Session::getCurrentInterface() === 'helpdesk',
        ]);
    }
}
