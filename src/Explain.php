<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-11-04
 */

namespace GlpiPlugin\Menumanager;

/**
 * "Who sees it?" (Pro function "whynot"): whether a user sees a section or entry of the main menu,
 * and every reason why not.
 *
 * The answer comes from the menu itself: the layout is completed and rendered exactly as the menu of
 * the user is (Layout::complete(), MenuRenderer::render() with his profile, groups, entity, login,
 * rights and targets), and the section or entry is looked up in the result. The reasons are taken
 * from the same rules (Layout::hiddenReasons(), the one copy of the limits) and from what the
 * renderer leaves out (hidden, not in GLPI's menu of the profile, a target the user may not open).
 * Works on plain arrays and callbacks only, so it can be tested without GLPI; the controller puts
 * the session of the user in place first (see UserContext).
 *
 * Reasons ("why not", each: code, scope "section" when it is about the section holding an entry,
 * value): not_in_layout, not_in_glpi, hidden, the limits of Layout::hiddenReasons() (profiles,
 * groups, entities, users, not_users, right, from, until), target (own link to a form, article,
 * document, saved search or new ticket the user may not open), section_empty (a section without an
 * entry the user sees), unknown. Notes (shown, but …): separator, target_glpi (an entry of GLPI
 * whose other page the user may not open: GLPI's own page opens instead), page_right (an own link
 * to a page of GLPI whose objects the user may not see), elsewhere (shown in the footer, the header
 * or the user menu instead of the main menu), panel (also in the extra menu, for users who
 * switched it on).
 *
 * @phpstan-import-type LayoutData from Layout
 * @phpstan-import-type Sector from Layout
 * @phpstan-import-type Entry from Layout
 * @phpstan-type Reason array{code: string, scope: string, value: mixed}
 * @phpstan-type Answer array{found: bool, visible: bool, kind: string, name: string, section: string, reasons: list<Reason>, notes: list<Reason>}
 */
final class Explain
{
    /**
     * @param LayoutData|null              $layout   the stored layout that applies to the user (null: GLPI's menu)
     * @param array<mixed>                 $native   GLPI's menu of the user's profile
     * @param string                       $id       id of the section or entry (as in the layout)
     * @param callable(string): bool       $can_open whether the user may open a target chosen in GLPI (TargetCatalog::canOpen())
     * @param (callable(string): bool)|null $page_allowed whether the user may open a page of GLPI an own link points to (null: not checked)
     *
     * @return Answer
     */
    public static function check(?array $layout, array $native, string $id, int $profiles_id, Audience $audience, callable $can_open, string $language, ?callable $page_allowed = null): array
    {
        // GLPI's menu without a layout: completing an empty layout gives exactly GLPI's sections and entries
        $completed = Layout::complete($layout ?? ['sectors' => []], $native);
        $menu = MenuRenderer::render($completed, $native, $language, null, $profiles_id, true, $can_open, false, false, $audience, true);
        $answer = ['found' => false, 'visible' => false, 'kind' => '', 'name' => '', 'section' => '', 'reasons' => [], 'notes' => []];

        foreach ($completed['sectors'] as $sector) {
            if ($sector['id'] === $id) {
                return self::section($answer, $completed, $menu, $sector, $profiles_id, $audience, $language);
            }
            foreach ($sector['entries'] as $entry) {
                if ($entry['id'] === $id) {
                    return self::entry($answer, $menu, $sector, $entry, $profiles_id, $audience, $can_open, $language, $page_allowed);
                }
            }
        }
        // Not in the layout that applies (e.g. an own link of another layout, or of an own menu)
        $answer['reasons'][] = ['code' => 'not_in_layout', 'scope' => '', 'value' => ''];

        return $answer;
    }

    /**
     * @param Answer       $answer
     * @param LayoutData   $completed
     * @param array<mixed> $menu
     * @param Sector       $sector
     *
     * @return Answer
     */
    private static function section(array $answer, array $completed, array $menu, array $sector, int $profiles_id, Audience $audience, string $language): array
    {
        $answer['found']   = true;
        $answer['kind']    = 'section';
        $answer['name']    = Layout::labelFor($sector, $language, $sector['title'] !== '' ? $sector['title'] : $sector['id']);
        $answer['visible'] = self::sectionShown($menu, $sector);
        // (a section of GLPI the profile does not have is still shown when entries were moved into it)
        $answer['reasons'] = $answer['visible'] ? [] : self::sectionReasons($sector, $profiles_id, $audience, '');
        if (!$answer['visible'] && $answer['reasons'] === [] && !($sector['linkonly'] ?? false)) {
            // Nothing against the section itself: none of its entries is shown to the user
            $answer['reasons'][] = ['code' => 'section_empty', 'scope' => '', 'value' => ''];
        }
        $answer['notes'] = self::placeNotes($completed, $sector);

        return $answer;
    }

    /**
     * @param Answer                          $answer
     * @param array<mixed>                    $menu
     * @param Sector                          $sector
     * @param Entry                           $entry
     * @param callable(string): bool          $can_open
     * @param (callable(string): bool)|null   $page_allowed
     *
     * @return Answer
     */
    private static function entry(array $answer, array $menu, array $sector, array $entry, int $profiles_id, Audience $audience, callable $can_open, string $language, ?callable $page_allowed): array
    {
        $answer['found']   = true;
        $answer['kind']    = 'entry';
        $answer['name']    = Layout::labelFor($entry, $language, ($entry['title'] ?? '') !== '' ? ($entry['title'] ?? '') : ($entry['url'] ?? $entry['id']));
        $answer['section'] = Layout::labelFor($sector, $language, $sector['title'] !== '' ? $sector['title'] : $sector['id']);
        $answer['visible'] = self::sectionShown($menu, $sector) && self::entryShown($menu, $sector, $entry);

        // The section first: what hides it hides the entry too
        // (a section of GLPI the profile does not have is still shown when entries were moved into it:
        // then that is no reason)
        $reasons = array_values(array_filter(self::sectionReasons($sector, $profiles_id, $audience, 'section'), static fn(array $reason): bool => !$answer['visible'] || $reason['code'] !== 'not_in_glpi'));
        $notes   = [];
        // (said once when the section of GLPI holding the entry is not in GLPI's menu either)
        $section_missing = !$sector['custom'] && ($sector['available'] ?? true) === false && ($entry['sector'] ?? '') === $sector['id'];
        if (!$entry['custom'] && ($entry['available'] ?? true) === false && !$section_missing) {
            $reasons[] = ['code' => 'not_in_glpi', 'scope' => '', 'value' => ''];
        }
        if ($entry['hidden']) {
            $reasons[] = ['code' => 'hidden', 'scope' => '', 'value' => ''];
        }
        if ($entry['custom']) {
            foreach (Layout::hiddenReasons($entry, $profiles_id, $audience) as $reason) {
                $reasons[] = $reason + ['scope' => ''];
            }
            $url = $entry['url'] ?? '';
            if (($entry['kind'] ?? 'link') === 'separator') {
                $notes[] = ['code' => 'separator', 'scope' => '', 'value' => ''];
            } elseif ($url !== '' && !$can_open($url)) {
                $reasons[] = ['code' => 'target', 'scope' => '', 'value' => $url];
            } elseif ($url !== '' && $page_allowed !== null && str_starts_with($url, '/') && LinkTargets::parse($url) === null && !$page_allowed($url)) {
                $notes[] = ['code' => 'page_right', 'scope' => '', 'value' => $url];
            }
        } elseif (($entry['url'] ?? '') !== '' && !$can_open($entry['url'] ?? '')) {
            // Still shown, with GLPI's own page (see MenuRenderer::render())
            $notes[] = ['code' => 'target_glpi', 'scope' => '', 'value' => $entry['url'] ?? ''];
        }
        if (!$answer['visible'] && $reasons === []) {
            $reasons[] = ['code' => 'unknown', 'scope' => '', 'value' => ''];
        }
        $answer['reasons'] = $reasons;
        $answer['notes']   = $notes;

        return $answer;
    }

    /**
     * Why a section is not shown (scope "section" when it is asked for an entry in it).
     *
     * @param Sector $sector
     *
     * @return list<Reason>
     */
    private static function sectionReasons(array $sector, int $profiles_id, Audience $audience, string $scope): array
    {
        $reasons = [];
        if (!$sector['custom'] && ($sector['available'] ?? true) === false) {
            $reasons[] = ['code' => 'not_in_glpi', 'scope' => $scope, 'value' => ''];
        }
        if ($sector['hidden']) {
            $reasons[] = ['code' => 'hidden', 'scope' => $scope, 'value' => ''];
        }
        if ($sector['custom']) {
            foreach (Layout::hiddenReasons($sector, $profiles_id, $audience) as $reason) {
                $reasons[] = $reason + ['scope' => $scope];
            }
        }

        return $reasons;
    }

    /**
     * Where else a section is shown: the footer, the header, the user menu (instead of the main
     * menu), the extra menu.
     *
     * @param LayoutData $layout
     * @param Sector     $sector
     *
     * @return list<Reason>
     */
    private static function placeNotes(array $layout, array $sector): array
    {
        $places = array_values(array_filter([
            in_array($sector['id'], Footer::sectors($layout['footer'] ?? null), true) ? 'footer' : '',
            in_array($sector['id'], Header::sectors($layout['header'] ?? null), true) ? 'header' : '',
            ($sector['in_usermenu'] ?? false) ? 'usermenu' : '',
        ]));
        $notes = $places !== [] ? [['code' => 'elsewhere', 'scope' => '', 'value' => $places]] : [];
        if ($sector['panel'] ?? false) {
            $notes[] = ['code' => 'panel', 'scope' => '', 'value' => ''];
        }

        return $notes;
    }

    /**
     * Whether the rendered menu shows the section (it is there and not only kept hidden for the
     * breadcrumbs).
     *
     * @param array<mixed> $menu
     * @param Sector       $sector
     */
    private static function sectionShown(array $menu, array $sector): bool
    {
        $rendered = $menu[$sector['custom'] ? 'mm-' . $sector['id'] : $sector['id']] ?? null;

        return is_array($rendered) && Layout::isDisplayedSector($rendered) && !self::hasClass($rendered, MenuRenderer::HIDDEN_CLASS);
    }

    /**
     * Whether the rendered section holds the entry: own links and separators by their key
     * ("mm-<id>"), entries of GLPI by their mark for the statistics (MenuRenderer::clickKey()), which
     * stays the same wherever the entry was moved to.
     *
     * @param array<mixed> $menu
     * @param Sector       $sector
     * @param Entry        $entry
     */
    private static function entryShown(array $menu, array $sector, array $entry): bool
    {
        $content = Cast::array(Cast::array($menu[$sector['custom'] ? 'mm-' . $sector['id'] : $sector['id']] ?? null)['content'] ?? null);
        if ($entry['custom']) {
            return isset($content['mm-' . $entry['id']]);
        }
        $key = MenuRenderer::clickKey($entry['id']);
        foreach ($content as $item) {
            if (is_array($item) && self::hasClass($item, $key) && !self::hasClass($item, MenuRenderer::HIDDEN_CLASS)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the icon classes of a rendered section or entry hold a class.
     *
     * @param array<mixed> $item
     */
    private static function hasClass(array $item, string $class): bool
    {
        return in_array($class, explode(' ', Cast::string($item['icon'] ?? '')), true);
    }
}
