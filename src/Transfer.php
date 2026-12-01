<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-23
 */

namespace GlpiPlugin\Menumanager;

/**
 * Export and import of layouts between GLPI installations (also GLPI 11 ↔ 12).
 *
 * A layout refers to profiles (own sections, links and separators "only for these profiles") and to
 * objects of GLPI chosen as link targets (see LinkTargets) by their ids, which differ between
 * installations: saved searches, forms, articles of the knowledge base, documents and the ITIL
 * category of a new ticket. The export file therefore also lists the names of these profiles and
 * objects (searches: and their types; "references", see describe()). On import, adapt() checks every
 * reference against this installation:
 *
 * - same id with the same name: kept (always the case within the same installation),
 * - otherwise one with the same name (searches: and type) exists here: the reference is changed to it,
 * - otherwise: the section or entry is hidden, so nothing limited to some profiles (groups,
 *   entities: found by their full names the same way) becomes visible to everybody, and no link opens a wrong object. The editor reports what was changed or hidden.
 *   A section or entry hidden because none of its profiles exists here keeps their names in
 *   "lost_profiles" (the editor warns before it is shown again: it would be visible to all).
 *   A new ticket whose category is not found here keeps the link, without the category. An entry of
 *   GLPI whose other target (saved search, form, …) is not found here opens GLPI's own page again.
 * - An id the file's list of its kind does not name (e.g. a profile deleted at the source before the
 *   export) counts as not found. Only a kind the file has no list for at all (files of older
 *   versions) keeps its ids as they are.
 *
 * Profiles are only looked for among the profiles of the layout's interface (the caller passes those):
 * a profile of the same name in the other interface is not the one meant.
 *
 * Saved searches: a private search (an own menu refers to its owner's) is only found again among
 * the searches of the owner here ("mine", see SearchInfo), never under a public search of
 * somebody else with the same name.
 *
 * Works on plain arrays (the profiles and objects of this installation are passed in), so it can be
 * tested without GLPI.
 *
 * @phpstan-import-type LayoutData from Layout
 * @phpstan-import-type Entry from Layout
 * SearchInfo: name and type of a saved search; "private": a private search (export files: of the
 * owner of the own menu, or of the exporting user); "mine": here it belongs to the owner of the
 * layout imported (only searches with it can stand for a private search of the file).
 *
 * @phpstan-type SearchInfo array{name: string, itemtype: string, private?: bool, mine?: bool}
 *
 * TargetNames: kind ("form", "kb", "document", "category") => id => name.
 *
 * @phpstan-type TargetNames array<string, array<int, string>>
 * @phpstan-type References array{profiles: array<int, string>, searches: array<int, SearchInfo>, targets: TargetNames, groups?: array<int, string>, entities?: array<int, string>}
 * @phpstan-type Adapted array{layout: LayoutData, changed: list<string>, hidden: list<string>}
 */
final class Transfer
{
    /** Kinds of objects in "targets" of the references (besides profiles and saved searches). */
    public const TARGET_KINDS = ['form', 'kb', 'document', 'category'];

    /** Limits of own sections and entries besides the profiles, found again by their names. */
    public const LIMIT_KINDS = ['groups', 'entities'];

    /**
     * Ids of the profiles, saved searches and other objects (see TARGET_KINDS) a layout refers to.
     *
     * @param LayoutData $layout
     *
     * @return array{profiles: list<int>, searches: list<int>, targets: array<string, list<int>>, groups: list<int>, entities: list<int>}
     */
    public static function referencedIds(array $layout): array
    {
        $profiles = [];
        $searches = [];
        $targets  = array_fill_keys(self::TARGET_KINDS, []);
        $limits   = array_fill_keys(self::LIMIT_KINDS, []);
        foreach (self::allSectors($layout) as $sector) {
            foreach ($sector['profiles'] ?? [] as $id) {
                $profiles[$id] = $id;
            }
            foreach (self::LIMIT_KINDS as $kind) {
                foreach ($sector[$kind] ?? [] as $id) {
                    $limits[$kind][$id] = $id;
                }
            }
            foreach ($sector['entries'] as $entry) {
                foreach ($entry['profiles'] ?? [] as $id) {
                    $profiles[$id] = $id;
                }
                foreach (self::LIMIT_KINDS as $kind) {
                    foreach ($entry[$kind] ?? [] as $id) {
                        $limits[$kind][$id] = $id;
                    }
                }
                $search = Layout::savedSearchId($entry['url'] ?? '');
                if ($search !== null) {
                    $searches[$search] = $search;
                }
                [$kind, $id] = self::targetOf($entry['url'] ?? '');
                if ($kind !== null) {
                    $targets[$kind][$id] = $id;
                }
            }
        }

        return [
            'profiles' => array_values($profiles),
            'searches' => array_values($searches),
            'targets'  => array_map(static fn(array $ids): array => array_values($ids), $targets),
            'groups'   => array_values($limits['groups']),
            'entities' => array_values($limits['entities']),
        ];
    }

    /**
     * The "references" of an export file: name of each profile and name and type of each saved
     * search the layout refers to (ids unknown here are left out).
     *
     * @param LayoutData                $layout
     * @param array<int, string>        $profiles profiles of this installation: id => name
     * @param array<int, SearchInfo>    $searches saved searches of this installation: id => info
     * @param TargetNames               $targets  other objects of this installation: kind => id => name
     * @param array<int, string>|null   $groups   groups of this installation: id => full name (null:
     *                                            not named, e.g. personal exports – the file then has
     *                                            no list, and the import keeps their ids as they are)
     * @param array<int, string>|null   $entities entities of this installation: id => full name (null
     *                                            as for $groups)
     *
     * @return References
     */
    public static function describe(array $layout, array $profiles, array $searches, array $targets = [], ?array $groups = [], ?array $entities = []): array
    {
        $ids = self::referencedIds($layout);
        $described = [];
        foreach (self::TARGET_KINDS as $kind) {
            $described[$kind] = array_intersect_key($targets[$kind] ?? [], array_flip($ids['targets'][$kind] ?? []));
        }

        $references = [
            'profiles' => array_intersect_key($profiles, array_flip($ids['profiles'])),
            'searches' => array_intersect_key($searches, array_flip($ids['searches'])),
            'targets'  => $described,
        ];
        // An empty list would mean "none of them exists" to the import (see mapProfiles()): left out
        // where the export does not name them at all
        if ($groups !== null) {
            $references['groups'] = array_intersect_key($groups, array_flip($ids['groups']));
        }
        if ($entities !== null) {
            $references['entities'] = array_intersect_key($entities, array_flip($ids['entities']));
        }

        return $references;
    }

    /**
     * The "references" of an imported file, cleaned: ids as integers, names as strings.
     *
     * @return References|null null if the file has none (exported before they were added)
     */
    public static function readReferences(mixed $file): ?array
    {
        if (!is_array($file) || !is_array($file['references'] ?? null)) {
            return null;
        }
        $references = ['profiles' => [], 'searches' => [], 'targets' => []];
        foreach (Cast::array($file['references']['profiles'] ?? null) as $id => $name) {
            if (is_numeric($id) && is_string($name)) {
                $references['profiles'][(int) $id] = $name;
            }
        }
        foreach (Cast::array($file['references']['searches'] ?? null) as $id => $info) {
            if (is_numeric($id) && is_array($info)) {
                $references['searches'][(int) $id] = ['name' => Cast::string($info['name'] ?? ''), 'itemtype' => Cast::string($info['itemtype'] ?? '')]
                    // (only marked when private: files of older versions do not say it, their searches count as public)
                    + (($info['private'] ?? false) === true ? ['private' => true] : []);
            }
        }
        // Groups and entities (files of builds before them have none: these ids stay as they are, so
        // the kind is only set when the file has a list for it, even an empty one – see adapt())
        foreach (self::LIMIT_KINDS as $kind) {
            if (!is_array($file['references'][$kind] ?? null)) {
                continue;
            }
            $references[$kind] = [];
            foreach (Cast::array($file['references'][$kind]) as $id => $name) {
                if (is_numeric($id) && is_string($name)) {
                    $references[$kind][(int) $id] = $name;
                }
            }
        }
        // Files of builds before the other targets have none: then these ids stay as they are (a kind
        // is only set when the file has a list for it, like the groups above)
        $targets = Cast::array($file['references']['targets'] ?? null);
        foreach (self::TARGET_KINDS as $kind) {
            if (!is_array($targets[$kind] ?? null)) {
                continue;
            }
            $references['targets'][$kind] = [];
            foreach (Cast::array($targets[$kind]) as $id => $name) {
                if (is_numeric($id) && is_string($name)) {
                    $references['targets'][$kind][(int) $id] = $name;
                }
            }
        }

        return $references;
    }

    /**
     * Adapts the references of an imported layout to this installation (see the class comment).
     *
     * @param LayoutData             $layout
     * @param References             $references of the file
     * @param array<int, string>     $profiles   profiles of this installation: id => name
     * @param array<int, SearchInfo> $searches   saved searches usable here: id => info
     * @param TargetNames            $targets    other objects of this installation (at least those
     *                                           with the ids or names of the file): kind => id => name
     * @param array<int, string>     $groups     groups of this installation: id => full name
     * @param array<int, string>     $entities   entities of this installation: id => full name
     *
     * @return Adapted "changed" and "hidden": names of the sections and entries concerned
     */
    public static function adapt(array $layout, array $references, array $profiles, array $searches, array $targets = [], array $groups = [], array $entities = []): array
    {
        $changed = [];
        $hidden  = [];

        // Profile of the file => profile here (null = none)
        $profile_map = [];
        foreach ($references['profiles'] as $id => $name) {
            $profile_map[$id] = self::resolve($profiles, $id, $name);
        }
        // Group or entity of the file => the one here with the same full name (null = none). A kind
        // the file has no list for at all (older files) gets no map: its ids stay as they are
        $limit_maps = [];
        foreach (['groups' => $groups, 'entities' => $entities] as $kind => $here) {
            if (!isset($references[$kind])) {
                $limit_maps[$kind] = null;
                continue;
            }
            $limit_maps[$kind] = [];
            foreach ($references[$kind] as $id => $name) {
                $limit_maps[$kind][$id] = self::resolve($here, $id, $name);
            }
        }
        // Saved search of the file => saved search here (null = none)
        $search_map = [];
        foreach ($references['searches'] as $id => $info) {
            // A private search of the file: only one of the owner here can stand for it (its own
            // private or public ones, "mine"), never somebody else's public one of the same name
            $fits = static fn(array $candidate): bool => $candidate['name'] === $info['name'] && $candidate['itemtype'] === $info['itemtype']
                && (($info['private'] ?? false) !== true || ($candidate['mine'] ?? false) === true);
            $here = $searches[$id] ?? null;
            if ($here !== null && $fits($here)) {
                $search_map[$id] = $id;
                continue;
            }
            // The only one with this name and type (several: nobody can tell which one is meant)
            $same = array_keys(array_filter($searches, $fits));
            $search_map[$id] = count($same) === 1 ? $same[0] : null;
        }

        // Other object of the file => object here (null = none), per kind; as above, a kind the file
        // has no list for gets no map
        $target_map = [];
        foreach (self::TARGET_KINDS as $kind) {
            if (!isset($references['targets'][$kind])) {
                $target_map[$kind] = null;
                continue;
            }
            $target_map[$kind] = [];
            foreach ($references['targets'][$kind] as $id => $name) {
                $here = $targets[$kind] ?? [];
                $target_map[$kind][$id] = self::resolve($here, $id, $name);
            }
        }

        $maps = ['profiles' => $profile_map, 'profile_names' => $references['profiles'], 'limits' => $limit_maps, 'searches' => $search_map, 'targets' => $target_map];
        // (the sections are collected apart and put back last: changing $layout while its other
        // parts are still read below would lose their types for PHPStan)
        $sectors = [];
        foreach ($layout['sectors'] as $sector) {
            // (changed in a copy: the section as read stays for the names)
            $adapted = $sector;
            $sector_changed = false;
            $sector_hidden  = false;
            if (($sector['profiles'] ?? []) !== []) {
                [$ids, $sector_changed, $sector_hidden] = self::mapProfiles($sector['profiles'] ?? [], $profile_map);
                $adapted['profiles'] = $ids;
                // None of its profiles here: hidden below, their names kept (see lostNames())
                if ($ids === []) {
                    $adapted['lost_profiles'] = self::lostNames($sector['profiles'] ?? [], $references['profiles']);
                }
            }
            foreach (self::LIMIT_KINDS as $kind) {
                if (($sector[$kind] ?? []) !== []) {
                    [$ids, $was_changed, $none_left] = self::mapProfiles($sector[$kind] ?? [], $limit_maps[$kind] ?? null);
                    $adapted[$kind] = $ids;
                    $sector_changed = $sector_changed || $was_changed;
                    $sector_hidden  = $sector_hidden || $none_left;
                }
            }
            if ($sector_hidden) {
                $adapted['hidden'] = true;
                $hidden[] = self::nameOf($sector);
            } elseif ($sector_changed) {
                $changed[] = self::nameOf($sector);
            }
            foreach ($sector['entries'] as $e => $entry) {
                $adapted['entries'][$e] = self::adaptEntry($entry, $maps, $changed, $hidden);
            }
            $sectors[] = $adapted;
        }
        // The own links of the user menu, the footer and the header refer to profiles and objects the same way
        foreach ($layout['usermenu'] ?? [] as $e => $entry) {
            $layout['usermenu'][$e] = self::adaptEntry($entry, $maps, $changed, $hidden);
        }
        foreach ($layout['footer']['entries'] ?? [] as $e => $entry) {
            $layout['footer']['entries'][$e] = self::adaptEntry($entry, $maps, $changed, $hidden);
        }
        foreach ($layout['header']['entries'] ?? [] as $e => $entry) {
            $layout['header']['entries'][$e] = self::adaptEntry($entry, $maps, $changed, $hidden);
        }
        $layout['sectors'] = $sectors;

        return ['layout' => Layout::sanitize($layout), 'changed' => $changed, 'hidden' => $hidden];
    }

    /**
     * The sections of a layout and – as sections of their own – the user menu, the footer and the header, whose
     * own links have the same limits and targets.
     *
     * @param LayoutData $layout
     *
     * @return list<array{profiles?: list<int>, groups?: list<int>, entities?: list<int>, users?: list<string>, not_users?: list<string>, entries: list<Entry>}>
     */
    private static function allSectors(array $layout): array
    {
        $sectors = $layout['sectors'];
        if (isset($layout['usermenu'])) {
            $sectors[] = ['entries' => $layout['usermenu']];
        }
        if (isset($layout['footer'])) {
            $sectors[] = ['entries' => $layout['footer']['entries']];
        }
        if (isset($layout['header'])) {
            $sectors[] = ['entries' => $layout['header']['entries']];
        }

        return $sectors;
    }

    /**
     * One entry adapted to this installation: its profiles, groups and entities, its saved search
     * and other target found again by their names ($maps: id of the file => id here or null; a map
     * of null = the file has no list of that kind, its ids stay). An id the file's list does not
     * name counts as missing. Hidden when something it needs is missing here – except an entry of
     * GLPI (not own): its other target is removed instead, so it opens GLPI's own page again. Its
     * name added to $changed or $hidden.
     *
     * $maps "profile_names": the names of the profiles of the file (id => name), for "lost_profiles".
     *
     * @param Entry                                                                                                                                                                                                         $entry
     * @param array{profiles: array<int, int|null>, profile_names: array<int, string>, limits: array<string, array<int, int|null>|null>, searches: array<int, int|null>, targets: array<string, array<int, int|null>|null>} $maps
     * @param list<string>                                                                                                                                                  $changed
     * @param list<string>                                                                                                                                                  $hidden
     *
     * @return Entry
     */
    private static function adaptEntry(array $entry, array $maps, array &$changed, array &$hidden): array
    {
        $name = self::nameOf($entry);
        $entry_changed = false;
        $entry_hidden  = false;
        if (($entry['profiles'] ?? []) !== []) {
            [$ids, $was_changed, $none_left] = self::mapProfiles($entry['profiles'] ?? [], $maps['profiles']);
            // None of its profiles here: hidden below, their names kept (see lostNames())
            if ($none_left) {
                $entry['lost_profiles'] = self::lostNames($entry['profiles'] ?? [], $maps['profile_names']);
            }
            $entry['profiles'] = $ids;
            $entry_changed = $was_changed;
            $entry_hidden  = $none_left;
        }
        foreach (self::LIMIT_KINDS as $kind) {
            if (($entry[$kind] ?? []) !== []) {
                [$ids, $was_changed, $none_left] = self::mapProfiles($entry[$kind] ?? [], $maps['limits'][$kind] ?? null);
                $entry[$kind] = $ids;
                $entry_changed = $entry_changed || $was_changed;
                $entry_hidden  = $entry_hidden || $none_left;
            }
        }
        // An entry of GLPI with another target that does not exist here: back to GLPI's own page
        // (the entry itself is part of GLPI's menu and must not disappear)
        $own = $entry['custom'];
        $search = Layout::savedSearchId($entry['url'] ?? '');
        if ($search !== null) {
            // (a search the file does not name counts as missing: the id may be another one here)
            $here = $maps['searches'][$search] ?? null;
            if ($here === null && !$own) {
                $entry['url']   = '';
                $entry['count'] = false;
                $entry_changed  = true;
            } elseif ($here === null) {
                // No such search here: the link would open another or no search
                $entry_hidden = true;
                $entry['count'] = false;
            } elseif ($here !== $search) {
                $entry['url'] = '/front/savedsearch.php?action=load&id=' . $here;
                $entry_changed = true;
            }
        }
        [$kind, $id] = self::targetOf($entry['url'] ?? '');
        // Only kinds the file has a list for (older files: the id stays)
        if ($kind !== null && ($maps['targets'][$kind] ?? null) !== null) {
            $here = $maps['targets'][$kind][$id] ?? null;
            $url  = $entry['url'] ?? '';
            if ($here === null && $kind === 'category') {
                // New ticket: without the category the link still works
                $entry['url'] = LinkTargets::replaceId($url, 0);
                $entry_changed = true;
            } elseif ($here === null && !$own) {
                $entry['url']   = '';
                $entry['count'] = false;
                $entry_changed  = true;
            } elseif ($here === null) {
                // No such object here: the link would open another one or fail
                $entry_hidden = true;
            } elseif ($here !== $id) {
                $entry['url'] = LinkTargets::replaceId($url, $here);
                $entry_changed = true;
            }
        }
        if ($entry_hidden) {
            $entry['hidden'] = true;
            $hidden[] = $name;
        } elseif ($entry_changed) {
            $changed[] = $name;
        }

        return $entry;
    }

    /**
     * The names of profiles of the file for the marker "lost_profiles": the name the file gives
     * each id, else "#<id>" (an id its list does not name).
     *
     * @param list<int>          $ids
     * @param array<int, string> $names id => name, of the file
     *
     * @return list<string>
     */
    private static function lostNames(array $ids, array $names): array
    {
        return array_map(static fn(int $id): string => ($names[$id] ?? '') !== '' ? $names[$id] : '#' . $id, $ids);
    }

    /**
     * A layout of a file without "references" (exported by an older version, or written by hand),
     * imported with "Import all layouts" or the synchronisation: its ids of profiles, groups and
     * entities cannot be checked here, so the own sections and entries limited to some of them are
     * hidden (they may be other ones here, or not exist). Their limits stay as they are.
     *
     * @param LayoutData $layout
     *
     * @return array{layout: LayoutData, hidden: list<string>} the names of the ones hidden
     */
    public static function hideLimited(array $layout): array
    {
        $hidden  = [];
        // (collected apart and put back last, as in adapt())
        $sectors = [];
        foreach ($layout['sectors'] as $sector) {
            if ($sector['custom'] && self::isLimited($sector)) {
                $sector['hidden'] = true;
                $hidden[] = self::nameOf($sector);
            }
            $sector['entries'] = self::hideLimitedEntries($sector['entries'], $hidden);
            $sectors[] = $sector;
        }
        if (isset($layout['usermenu'])) {
            $layout['usermenu'] = self::hideLimitedEntries($layout['usermenu'], $hidden);
        }
        if (isset($layout['footer'])) {
            $layout['footer']['entries'] = self::hideLimitedEntries($layout['footer']['entries'], $hidden);
        }
        if (isset($layout['header'])) {
            $layout['header']['entries'] = self::hideLimitedEntries($layout['header']['entries'], $hidden);
        }
        $layout['sectors'] = $sectors;

        return ['layout' => $layout, 'hidden' => $hidden];
    }

    /**
     * Whether a section or entry is limited to some profiles, groups or entities (not the other
     * limits: dates, logins and rights mean the same in every installation).
     *
     * @param array{profiles?: list<int>, groups?: list<int>, entities?: list<int>} $node
     */
    private static function isLimited(array $node): bool
    {
        return ($node['profiles'] ?? []) !== [] || ($node['groups'] ?? []) !== [] || ($node['entities'] ?? []) !== [];
    }

    /**
     * Own entries limited to profiles, groups or entities hidden (see hideLimited()); their names
     * added to $hidden.
     *
     * @param list<Entry>  $entries
     * @param list<string> $hidden
     *
     * @return list<Entry>
     */
    private static function hideLimitedEntries(array $entries, array &$hidden): array
    {
        foreach ($entries as $e => $entry) {
            if ($entry['custom'] && self::isLimited($entry)) {
                $entries[$e]['hidden'] = true;
                $hidden[] = self::nameOf($entry);
            }
        }

        return $entries;
    }

    /**
     * The logins of the limits "only for these users" and "not for these users" in a layout (unique,
     * sorted), to tell which ones do not exist in this installation after an import.
     *
     * @param LayoutData $layout
     *
     * @return list<string>
     */
    public static function referencedLogins(array $layout): array
    {
        $logins = [];
        foreach (self::allSectors($layout) as $sector) {
            foreach (array_merge([$sector], $sector['entries']) as $node) {
                foreach (array_merge($node['users'] ?? [], $node['not_users'] ?? []) as $login) {
                    $logins[$login] = $login;
                }
            }
        }
        ksort($logins, SORT_STRING);

        return array_values($logins);
    }

    /**
     * Kind (see TARGET_KINDS) and id of the object an address refers to, or [null, 0]. For a new
     * ticket: its ITIL category ("category"), if it has one.
     *
     * @return array{0: string|null, 1: int}
     */
    private static function targetOf(string $url): array
    {
        $target = LinkTargets::parse($url);
        if ($target === null) {
            return [null, 0];
        }
        if ($target['kind'] === 'ticket') {
            $category = $target['category'] ?? 0;

            return $category > 0 ? ['category', $category] : [null, 0];
        }

        return in_array($target['kind'], LinkTargets::OBJECT_KINDS, true) ? [$target['kind'], $target['id']] : [null, 0];
    }

    /**
     * Profiles (or groups, entities) of a node mapped to this installation.
     *
     * @param list<int>                 $ids
     * @param array<int, int|null>|null $profile_map null: the file has no list of this kind (older
     *                                               files), the ids stay as they are
     *
     * @return array{0: list<int>, 1: bool, 2: bool} new ids, whether they changed, whether none is left
     */
    private static function mapProfiles(array $ids, ?array $profile_map): array
    {
        $mapped = [];
        foreach ($ids as $id) {
            // With a list: an id it does not name is unknown (it may be another one here) and left
            // out like one not found here; without a list the id stays
            $here = $profile_map === null ? $id : ($profile_map[$id] ?? null);
            if ($here !== null) {
                $mapped[$here] = $here;
            }
        }
        ksort($mapped);
        $mapped = array_values($mapped);
        $sorted = $ids;
        sort($sorted);

        return [$mapped, $mapped !== $sorted, $mapped === []];
    }

    /**
     * What an id of the file stands for here: the same id if it has the same name here (a hit), else
     * the only one with this name. Null if there is none, or several (nobody can tell which one is
     * meant, see candidates()).
     *
     * @param array<int, string> $here id => name
     */
    public static function resolve(array $here, int $id, string $name): ?int
    {
        if (($here[$id] ?? null) === $name) {
            return $id;
        }
        $candidates = self::candidates($here, $name);

        return count($candidates) === 1 ? $candidates[0] : null;
    }

    /**
     * Ids with this name.
     *
     * @param array<int, string> $here id => name
     *
     * @return list<int>
     */
    public static function candidates(array $here, string $name): array
    {
        return array_keys($here, $name, true);
    }

    /**
     * Name of a section or entry for the messages of the editor.
     *
     * @param array<mixed> $node
     */
    private static function nameOf(array $node): string
    {
        foreach (['label', 'title', 'url', 'id'] as $key) {
            if (is_string($node[$key] ?? null) && $node[$key] !== '') {
                return $node[$key];
            }
        }

        return '?';
    }
}
