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

use Config;
use DBmysql;
use Glpi\DBAL\QueryExpression;
use JsonException;
use Psr\SimpleCache\CacheInterface;
use Safe\Exceptions\SafeExceptionInterface;
use Throwable;

use function Safe\base64_decode;
use function Safe\filemtime;
use function Safe\gzcompress;
use function Safe\gzuncompress;
use function Safe\json_decode;
use function Safe\json_encode;

/**
 * Stores the layouts in the table glpi_plugin_menumanager_layouts.
 *
 * A layout belongs to an interface ("central" = standard interface, "helpdesk" = simplified
 * interface) and is
 * - the one for all profiles of the interface (profiles_id = 0, users_id = 0),
 * - the one of a profile, which replaces it (profiles_id > 0, users_id = 0), or
 * - the personal menu of a user (profiles_id = 0, users_id > 0), which replaces both for this user
 *   while the user has the right "Own menu" (see Rights).
 *
 * Every save also stores a version (glpi_plugin_menumanager_versions, users_id_owner = users_id of the
 * layout).
 *
 * @phpstan-import-type LayoutData from Layout
 */
final class LayoutRepository
{
    public const TABLE = 'glpi_plugin_menumanager_layouts';

    /**
     * Largest layout stored (bytes of its JSON, as cleaned). A real layout of a large installation
     * takes a few hundred KB; 50 sections of 300 entries with long formatted texts would take tens
     * of MB, which every page of GLPI and every save (versions, images in use) would have to read.
     */
    public const MAX_LAYOUT_BYTES = 4 * 1024 * 1024;

    /** Saved states of the layouts, see getVersions(). */
    public const VERSIONS_TABLE = 'glpi_plugin_menumanager_versions';

    /**
     * Default number of unnamed saved states kept per layout (named ones are kept for good) – the
     * same as without the Pro functions (MAX_VERSIONS_FREE). It can be set from 1 to
     * MAX_VERSIONS_LIMIT in the settings of the editor (see maxVersions()).
     */
    public const MAX_VERSIONS = 5;

    /**
     * The default before it was 5: installations updated from then that never stored a number keep
     * it (stored on the update, see hook.php), so their versions 6–10 are not removed by the update.
     */
    public const MAX_VERSIONS_OLD_DEFAULT = 10;

    /** Highest number of unnamed versions per layout that can be set. */
    public const MAX_VERSIONS_LIMIT = 30;

    /**
     * Highest number of unnamed versions per layout kept while the Pro functions are switched off
     * (see Pro::usable()): more than this is the Pro function "versions". The setting stays as it is
     * and applies again once they are unlocked.
     */
    public const MAX_VERSIONS_FREE = 5;

    /**
     * Versions are stored compressed (a full layout of about 20 KB takes about 4 KB): this prefix,
     * then the JSON compressed with zlib and encoded as base64 (the column holds text). Versions
     * stored before start with "{" and are read as they are.
     */
    public const COMPRESSED_PREFIX = 'gz:';

    /** Context of the plugin's settings in GLPI's configuration (table glpi_configs). */
    public const CONFIG_CONTEXT = 'plugin:menumanager';

    /** Maximum length of the name of a version. */
    public const MAX_VERSION_NAME = 100;

    /**
     * Most named versions of one layout. Named versions are kept for good (not removed like the
     * unnamed ones beyond maxVersions()), so without a limit they could grow without end; a name
     * for one more is refused until another one is deleted or loses its name.
     */
    public const MAX_NAMED_VERSIONS = 50;

    public const INTERFACES = ['central', 'helpdesk'];

    /** How long a cleaned layout stays in GLPI's cache (seconds; see decode()). */
    private const CACHE_SECONDS = 86400;

    /** Files of the cleaning code (in src/), see cleaningVersion(). */
    private const CLEANING_FILES = ['Layout.php', 'Footer.php', 'Header.php', 'UserMenu.php', 'Appearance.php', 'HtmlText.php', 'LinkTargets.php', 'Audience.php'];

    /** See cleaningVersion(). */
    private static ?string $cleaning_version = null;

    /** @var array<string, LayoutData|null> layouts already read in this request ("interface:profile:user") */
    private static array $cache = [];

    /** Whether the owner columns exist (they were added after the first test builds). */
    private static ?bool $has_owner = null;

    /** Whether the column "summary" of the versions exists (see hasSummary()). */
    private static ?bool $has_summary = null;

    /**
     * The layout stored for exactly this interface, profile (0 = all profiles) and owner
     * (0 = not personal), or null.
     *
     * @return LayoutData|null
     */
    public static function find(string $interface, int $profiles_id, int $users_id = 0): ?array
    {
        /** @var DBmysql $DB */
        global $DB;

        $cache_key = $interface . ':' . $profiles_id . ':' . $users_id;
        if (array_key_exists($cache_key, self::$cache)) {
            return self::$cache[$cache_key];
        }

        $layout = null;
        if (in_array($interface, self::INTERFACES, true) && $DB->tableExists(self::TABLE) && ($users_id === 0 || self::hasOwner())) {
            $rows = $DB->request([
                'SELECT' => ['layout'],
                'FROM'   => self::TABLE,
                'WHERE'  => self::where(self::TABLE, $interface, $profiles_id, $users_id),
                'LIMIT'  => 1,
            ]);
            foreach ($rows as $row) {
                $layout = self::decode(Cast::array($row)['layout'] ?? '');
            }
        }

        return self::$cache[$cache_key] = $layout;
    }

    /**
     * The layout that applies to a user with this profile: the personal one ($users_id > 0, only
     * passed while the user may have an own menu), else the one of the profile, else the one for
     * all profiles of the interface, else null (GLPI's menu unchanged).
     *
     * @return LayoutData|null
     */
    public static function findEffective(string $interface, int $profiles_id, int $users_id = 0): ?array
    {
        if ($users_id > 0) {
            $layout = self::find($interface, 0, $users_id);
            if ($layout !== null) {
                return $layout;
            }
        }
        if ($profiles_id > 0) {
            $layout = self::find($interface, $profiles_id);
            if ($layout !== null) {
                return $layout;
            }
        }

        return self::find($interface, 0);
    }

    /**
     * The appearance that applies to a layout (see Appearance, variant "own, else inherited"): the
     * own one of the user's menu ($users_id > 0), else the one of the profile's layout, else the one
     * of the layout for all profiles; null if none of them has one (GLPI's appearance). Each part of
     * an appearance (Appearance::PARTS) may also be inherited on its own ("inherit"): it then comes
     * from the next level that has it as its own, else from GLPI. "from" says where the appearance
     * comes from: "personal", "profile", "all" (or '' for none) – the nearest level with an own
     * appearance; "parts" says it for each part (part => level, '' = GLPI's).
     *
     * @return array{settings: array<string, mixed>|null, from: string, parts: array<string, string>}
     */
    public static function findAppearance(string $interface, int $profiles_id, int $users_id = 0): array
    {
        $levels = [];
        if ($users_id > 0) {
            $levels['personal'] = [0, $users_id];
        }
        if ($profiles_id > 0) {
            $levels['profile'] = [$profiles_id, 0];
        }
        $levels['all'] = [0, 0];
        // The own appearances of the levels, the nearest first
        $found = [];
        foreach ($levels as $from => [$profile, $user]) {
            $appearance = self::find($interface, $profile, $user)['appearance'] ?? null;
            if (is_array($appearance)) {
                $found[$from] = $appearance;
            }
        }
        $parts = array_fill_keys(Appearance::PARTS, '');
        if ($found === []) {
            return ['settings' => null, 'from' => '', 'parts' => $parts];
        }
        // Put together from the farthest level to the nearest: each level takes the parts it
        // inherits from the levels behind it (already put together), the others are its own
        $settings = null;
        foreach (array_reverse($found, true) as $from => $appearance) {
            foreach (Appearance::PARTS as $part) {
                if (!in_array($part, Cast::array($appearance['inherit'] ?? null), true)) {
                    $parts[$part] = $from;
                }
            }
            $settings = Appearance::withInherited($appearance, $settings);
        }

        return ['settings' => $settings, 'from' => (string) array_key_first($found), 'parts' => $parts];
    }

    /**
     * Names of the image files (see Appearance) any layout or saved version refers to – by its
     * appearance or by an image in a formatted text of an own link (see HtmlText) – the ones the
     * image store must keep.
     *
     * @return list<string>
     */
    public static function appearanceFiles(): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $names = [];
        foreach ([self::TABLE, self::VERSIONS_TABLE] as $table) {
            if (!$DB->tableExists($table)) {
                continue;
            }
            foreach ($DB->request(['SELECT' => ['layout'], 'FROM' => $table]) as $row) {
                // Read as stored (not cleaned: only the names are needed; versions are compressed)
                try {
                    $layout = json_decode(self::uncompress(Cast::string(Cast::array($row)['layout'] ?? '')), true);
                } catch (JsonException) {
                    continue;
                }
                if (is_array($layout)) {
                    array_push($names, ...Appearance::layoutFileNames($layout));
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Stores a layout (cleaned again here) and, unless $version is false, a version of it. Returns
     * false if nothing was stored: unknown interface, own menus not possible, or larger than
     * MAX_LAYOUT_BYTES.
     *
     * @param LayoutData $layout
     * @param bool       $version false = no saved state for this change (e.g. a page added with the
     *                            star, which would otherwise push the user's versions out)
     */
    public static function save(string $interface, int $profiles_id, array $layout, int $users_id = 0, bool $version = true): bool
    {
        /** @var DBmysql $DB */
        global $DB;

        if (!in_array($interface, self::INTERFACES, true) || ($users_id > 0 && !self::hasOwner())) {
            return false;
        }
        $clean = Layout::sanitize($layout);
        $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // Larger than any real layout (see MAX_LAYOUT_BYTES): not stored. Every page of GLPI reads
        // the layouts, and every save reads all layouts and versions (images in use)
        if (strlen($json) > self::MAX_LAYOUT_BYTES) {
            return false;
        }
        // What this version changes compared to the layout stored so far (read before it is replaced;
        // see Changes), shown next to the choice of the versions
        $summary = $version ? Changes::summary(self::find($interface, $profiles_id, $users_id), $clean) : [];
        $DB->updateOrInsert(
            self::TABLE,
            [
                'layout'   => $json,
                'date_mod' => date('Y-m-d H:i:s'),
            ],
            self::where(self::TABLE, $interface, $profiles_id, $users_id),
        );
        if ($version) {
            self::addVersion($interface, $profiles_id, $users_id, $json, $summary);
        }
        self::reset();
        // Images of the appearance no layout or version uses any more (e.g. replaced, or of a
        // version pushed out)
        Appearance::collectGarbage();

        return true;
    }

    public static function delete(string $interface, int $profiles_id, int $users_id = 0): void
    {
        /** @var DBmysql $DB */
        global $DB;

        $DB->delete(self::TABLE, self::where(self::TABLE, $interface, $profiles_id, $users_id));
        self::reset();
        Appearance::collectGarbage();
    }

    /**
     * Stores a saved state of a layout and removes unnamed ones beyond the newest maxVersions().
     */
    /**
     * @param array<string, int> $summary what it changes (see Changes::summary())
     */
    private static function addVersion(string $interface, int $profiles_id, int $users_id, string $json, array $summary = []): void
    {
        /** @var DBmysql $DB */
        global $DB;

        if (!$DB->tableExists(self::VERSIONS_TABLE)) {
            return;
        }
        $DB->insert(self::VERSIONS_TABLE, [
            'layout'        => self::compress($json),
            'users_id'      => Cast::int(\Session::getLoginUserID()),
            'date_creation' => date('Y-m-d H:i:s'),
        ] + (self::hasSummary() ? ['summary' => json_encode($summary !== [] ? $summary : (object) [])] : [])
            + self::where(self::VERSIONS_TABLE, $interface, $profiles_id, $users_id));

        self::pruneLayoutVersions($interface, $profiles_id, $users_id);
    }

    /**
     * Removes the unnamed versions of one layout beyond the newest maxVersions() (named ones stay).
     * Returns the number of versions removed.
     */
    private static function pruneLayoutVersions(string $interface, int $profiles_id, int $users_id): int
    {
        /** @var DBmysql $DB */
        global $DB;

        // getVersions() lists the newest maxVersions() unnamed ones: all other unnamed ones go
        $keep = array_keys(array_filter(self::getVersions($interface, $profiles_id, $users_id), static fn(array $version): bool => $version['name'] === ''));
        if ($keep === []) {
            return 0;
        }
        $where = self::where(self::VERSIONS_TABLE, $interface, $profiles_id, $users_id) + [
            'NOT' => ['id' => $keep],
            ['OR' => [['name' => null], ['name' => '']]],
        ];
        $count = Cast::int(Cast::array($DB->request(['COUNT' => 'count', 'FROM' => self::VERSIONS_TABLE, 'WHERE' => $where])->current())['count'] ?? 0);
        if ($count > 0) {
            $DB->delete(self::VERSIONS_TABLE, $where);
        }

        return $count;
    }

    /**
     * Removes the unnamed versions beyond the newest maxVersions() of every layout (also of deleted
     * layouts and own menus; named ones stay). Saving a layout only trims that one layout, so without
     * this, versions kept during the trial or with a higher setting would stay stored after the limit
     * went down (trial over, setting lowered) – up to MAX_VERSIONS_LIMIT instead of MAX_VERSIONS_FREE.
     * Called when the setting is stored and when the editor opens without the Pro functions.
     * Returns the number of versions removed.
     */
    public static function pruneVersions(): int
    {
        /** @var DBmysql $DB */
        global $DB;

        if (!$DB->tableExists(self::VERSIONS_TABLE)) {
            return 0;
        }
        $owner = self::hasOwner();
        $max   = self::maxVersions();
        // Only the layouts with more unnamed versions than kept (one grouped query, so opening the
        // editor stays cheap when there is nothing to remove)
        $group = $owner ? ['interface', 'profiles_id', 'users_id_owner'] : ['interface', 'profiles_id'];
        $rows  = $DB->request([
            'SELECT'  => array_merge($group, [new QueryExpression('COUNT(*) AS ' . $DB->quoteName('count'))]),
            'FROM'    => self::VERSIONS_TABLE,
            'WHERE'   => ['OR' => [['name' => null], ['name' => '']]],
            'GROUPBY' => $group,
            'HAVING'  => ['count' => ['>', $max]],
        ]);
        $removed = 0;
        foreach ($rows as $row) {
            $row = Cast::array($row);
            $removed += self::pruneLayoutVersions(Cast::string($row['interface'] ?? ''), Cast::int($row['profiles_id'] ?? 0), $owner ? Cast::int($row['users_id_owner'] ?? 0) : 0);
        }
        if ($removed > 0) {
            // Images of the appearance only these versions used
            Appearance::collectGarbage();
        }

        return $removed;
    }

    /**
     * Saved states of a layout, newest first: all named ones and the newest maxVersions() unnamed
     * ones, id => [date, users_id (who saved it), name, summary (what it changed, see Changes; empty
     * for versions saved before it was recorded)].
     *
     * @return array<int, array{date: string, users_id: int, name: string, summary: array<string, int>}>
     */
    public static function getVersions(string $interface, int $profiles_id, int $users_id = 0): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $versions = [];
        if (!$DB->tableExists(self::VERSIONS_TABLE) || ($users_id > 0 && !self::hasOwner())) {
            return $versions;
        }
        $has_name = $DB->fieldExists(self::VERSIONS_TABLE, 'name');
        $fields = $has_name ? ['id', 'date_creation', 'users_id', 'name'] : ['id', 'date_creation', 'users_id'];
        if (self::hasSummary()) {
            $fields[] = 'summary';
        }
        $rows = $DB->request([
            'SELECT' => $fields,
            'FROM'   => self::VERSIONS_TABLE,
            'WHERE'  => self::where(self::VERSIONS_TABLE, $interface, $profiles_id, $users_id),
            'ORDER'  => ['date_creation DESC', 'id DESC'],
        ]);
        $unnamed = 0;
        $max     = self::maxVersions();
        foreach ($rows as $row) {
            $row  = Cast::array($row);
            $name = Cast::string($row['name'] ?? '');
            if ($name === '' && ++$unnamed > $max) {
                continue;
            }
            $versions[Cast::int($row['id'] ?? 0)] = [
                'date'     => Cast::string($row['date_creation'] ?? ''),
                'users_id' => Cast::int($row['users_id'] ?? 0),
                'name'     => $name,
                'summary'  => self::decodeSummary($row['summary'] ?? null),
            ];
        }

        return $versions;
    }

    /**
     * A saved state of this layout (the id must belong to it), or null.
     *
     * @return LayoutData|null
     */
    public static function getVersion(string $interface, int $profiles_id, int $id, int $users_id = 0): ?array
    {
        /** @var DBmysql $DB */
        global $DB;

        if (!$DB->tableExists(self::VERSIONS_TABLE) || ($users_id > 0 && !self::hasOwner())) {
            return null;
        }
        $rows = $DB->request([
            'SELECT' => ['layout'],
            'FROM'   => self::VERSIONS_TABLE,
            'WHERE'  => ['id' => $id] + self::where(self::VERSIONS_TABLE, $interface, $profiles_id, $users_id),
        ]);
        foreach ($rows as $row) {
            return self::decode(Cast::array($row)['layout'] ?? '');
        }

        return null;
    }

    /**
     * Gives a version of this layout a name ('' = no name, the version may be removed again when
     * newer ones are saved). Returns false if the version does not belong to the layout, or if it
     * would be one more named version than MAX_NAMED_VERSIONS.
     */
    public static function renameVersion(string $interface, int $profiles_id, int $id, string $name, int $users_id = 0): bool
    {
        /** @var DBmysql $DB */
        global $DB;

        if (!$DB->tableExists(self::VERSIONS_TABLE) || ($users_id > 0 && !self::hasOwner())) {
            return false;
        }
        // Its current name (the id must belong to this layout)
        $row = $DB->request([
            'SELECT' => ['name'],
            'FROM'   => self::VERSIONS_TABLE,
            'WHERE'  => ['id' => $id] + self::where(self::VERSIONS_TABLE, $interface, $profiles_id, $users_id),
        ])->current();
        if (!is_array($row)) {
            return false;
        }
        $name = mb_substr(Layout::sanitizeLabel($name), 0, self::MAX_VERSION_NAME);
        // One more named version (an unnamed one gets a name): only below MAX_NAMED_VERSIONS
        if ($name !== '' && Cast::string($row['name'] ?? '') === '' && self::countNamedVersions($interface, $profiles_id, $users_id) >= self::MAX_NAMED_VERSIONS) {
            return false;
        }

        return $DB->update(self::VERSIONS_TABLE, ['name' => $name !== '' ? $name : null], ['id' => $id]) !== false;
    }

    /** Number of named versions of a layout (see MAX_NAMED_VERSIONS). */
    public static function countNamedVersions(string $interface, int $profiles_id, int $users_id = 0): int
    {
        /** @var DBmysql $DB */
        global $DB;

        if (!$DB->tableExists(self::VERSIONS_TABLE)) {
            return 0;
        }
        $row = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => self::VERSIONS_TABLE,
            'WHERE' => self::where(self::VERSIONS_TABLE, $interface, $profiles_id, $users_id) + ['NOT' => ['name' => null], ['name' => ['<>', '']]],
        ])->current();

        return Cast::int(Cast::array($row)['cpt'] ?? 0);
    }

    /**
     * Deletes a version of this layout. Returns false if it does not belong to the layout.
     */
    public static function deleteVersion(string $interface, int $profiles_id, int $id, int $users_id = 0): bool
    {
        /** @var DBmysql $DB */
        global $DB;

        if (self::getVersion($interface, $profiles_id, $id, $users_id) === null) {
            return false;
        }

        return $DB->delete(self::VERSIONS_TABLE, ['id' => $id]) !== false;
    }

    /**
     * Deletes all versions of a layout at once (also those beyond maxVersions() not listed any
     * more), or only the unnamed ones ($keep_named). Returns the number of versions deleted.
     */
    public static function deleteVersions(string $interface, int $profiles_id, int $users_id = 0, bool $keep_named = false): int
    {
        /** @var DBmysql $DB */
        global $DB;

        if (!$DB->tableExists(self::VERSIONS_TABLE) || ($users_id > 0 && !self::hasOwner())) {
            return 0;
        }
        $where = self::where(self::VERSIONS_TABLE, $interface, $profiles_id, $users_id);
        if ($keep_named) {
            $where[] = ['OR' => [['name' => null], ['name' => '']]];
        }
        $count = Cast::int(Cast::array($DB->request(['COUNT' => 'count', 'FROM' => self::VERSIONS_TABLE, 'WHERE' => $where])->current())['count'] ?? 0);
        if ($count > 0) {
            $DB->delete(self::VERSIONS_TABLE, $where);
        }

        return $count;
    }

    /**
     * "Reset everything": removes all layouts (also the own menus of all users) and all versions.
     */
    public static function deleteAll(): void
    {
        /** @var DBmysql $DB */
        global $DB;

        foreach ([self::TABLE, self::VERSIONS_TABLE] as $table) {
            if ($DB->tableExists($table)) {
                $DB->delete($table, ['id' => ['>', 0]]);
            }
        }
        self::reset();
    }

    /**
     * Removes the layouts and versions of a deleted profile, and the profile from the limits of the
     * other layouts.
     */
    public static function deleteForProfile(int $profiles_id): void
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($profiles_id <= 0 || !$DB->tableExists(self::TABLE)) {
            return;
        }
        $DB->delete(self::TABLE, ['profiles_id' => $profiles_id]);
        if ($DB->tableExists(self::VERSIONS_TABLE)) {
            $DB->delete(self::VERSIONS_TABLE, ['profiles_id' => $profiles_id]);
        }
        // The other layouts may limit sections and entries to this profile: the id is removed from
        // their lists (a new profile could get the same id one day). No new version: nobody changed
        // the layout. The versions keep the id (restoring one is checked by the user anyway).
        foreach ($DB->request(['SELECT' => ['id', 'layout'], 'FROM' => self::TABLE]) as $row) {
            $row = Cast::array($row);
            try {
                $decoded = json_decode(self::uncompress(Cast::string($row['layout'] ?? '')), true);
            } catch (JsonException) {
                continue;
            }
            if (!is_array($decoded)) {
                continue;
            }
            $changed = false;
            $layout  = self::withoutProfile($decoded, $profiles_id, $changed);
            if ($changed) {
                $DB->update(self::TABLE, ['layout' => json_encode(Layout::sanitize($layout), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], ['id' => Cast::int($row['id'] ?? 0)]);
            }
        }
        self::reset();
        // Images only the deleted layouts used
        Appearance::collectGarbage();
    }

    /**
     * A (raw) layout without the profile $profiles_id in the lists "profiles" of its sections and
     * entries (also user menu, footer and header: every "profiles" list at any depth). A list that
     * held only this profile would become empty, which means "all profiles": the node is hidden
     * instead, so it stays invisible as before. $changed is set to true if anything changed.
     */
    private static function withoutProfile(mixed $value, int $profiles_id, bool &$changed): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (is_array($value['profiles'] ?? null) && in_array($profiles_id, array_map(Cast::int(...), $value['profiles']), true)) {
            $left = array_values(array_filter($value['profiles'], static fn(mixed $id): bool => Cast::int($id) !== $profiles_id));
            $value['profiles'] = $left;
            if ($left === []) {
                $value['hidden'] = true;
            }
            $changed = true;
        }
        foreach ($value as $key => $item) {
            if ($key !== 'profiles' && is_array($item)) {
                $value[$key] = self::withoutProfile($item, $profiles_id, $changed);
            }
        }

        return $value;
    }

    /**
     * Removes the personal menus and their versions of a deleted user.
     */
    public static function deleteForUser(int $users_id): void
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($users_id <= 0 || !$DB->tableExists(self::TABLE) || !self::hasOwner()) {
            return;
        }
        $DB->delete(self::TABLE, ['users_id' => $users_id]);
        $DB->delete(self::VERSIONS_TABLE, ['users_id_owner' => $users_id]);
        self::reset();
    }

    /**
     * Profiles that have an own layout: profile id => interface of the layout.
     *
     * @return array<int, string>
     */
    public static function getProfileLayouts(): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $where = ['profiles_id' => ['>', 0]] + (self::hasOwner() ? ['users_id' => 0] : []);
        $profiles = [];
        foreach ($DB->request(['SELECT' => ['profiles_id', 'interface'], 'FROM' => self::TABLE, 'WHERE' => $where]) as $row) {
            $row = Cast::array($row);
            $profiles[Cast::int($row['profiles_id'] ?? 0)] = Cast::string($row['interface'] ?? '');
        }

        return $profiles;
    }

    /**
     * All own menus: interface, profile and owner of each.
     *
     * @return list<array{interface: string, profiles_id: int, users_id: int}>
     */
    public static function getOwnLayouts(): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $layouts = [];
        if (self::hasOwner()) {
            foreach ($DB->request(['SELECT' => ['interface', 'profiles_id', 'users_id'], 'FROM' => self::TABLE, 'WHERE' => ['users_id' => ['>', 0]]]) as $row) {
                $row = Cast::array($row);
                $layouts[] = ['interface' => Cast::string($row['interface'] ?? ''), 'profiles_id' => Cast::int($row['profiles_id'] ?? 0), 'users_id' => Cast::int($row['users_id'] ?? 0)];
            }
        }

        return $layouts;
    }

    /**
     * Number of unnamed versions kept per layout now: the setting (see storedMaxVersions()), at most
     * MAX_VERSIONS_FREE while the Pro functions are switched off (see effectiveMaxVersions()).
     */
    public static function maxVersions(): int
    {
        return self::effectiveMaxVersions(self::storedMaxVersions(), Pro::usable());
    }

    /**
     * The setting of the plugin "max_versions" (for all layouts and users), else MAX_VERSIONS – as set,
     * also while the Pro functions are switched off (for exporting it, and for the time they are
     * unlocked again).
     */
    public static function storedMaxVersions(): int
    {
        $value = Config::getConfigurationValue(self::CONFIG_CONTEXT, 'max_versions');

        return is_numeric($value) ? self::limitVersions((int) $value) : self::MAX_VERSIONS;
    }

    /**
     * The number of unnamed versions kept for the setting $setting: the setting itself with the Pro
     * functions ($pro: trial or licence), at most MAX_VERSIONS_FREE without them (no database: tested
     * on its own).
     */
    public static function effectiveMaxVersions(int $setting, bool $pro): int
    {
        $setting = self::limitVersions($setting);

        return $pro ? $setting : min($setting, self::MAX_VERSIONS_FREE);
    }

    /**
     * Sets the number of unnamed versions kept per layout (limited to 1 … MAX_VERSIONS_LIMIT).
     * Versions beyond it are removed at once in all layouts (see pruneVersions()).
     *
     * @return int the number set
     */
    public static function setMaxVersions(int $value): int
    {
        $value = self::limitVersions($value);
        Config::setConfigurationValues(self::CONFIG_CONTEXT, ['max_versions' => $value]);
        // A lower number applies to all layouts at once, not only to each one when it is saved next
        self::pruneVersions();

        return $value;
    }

    private static function limitVersions(int $value): int
    {
        return max(1, min(self::MAX_VERSIONS_LIMIT, $value));
    }

    public static function reset(): void
    {
        self::$cache = [];
        self::$has_owner = null;
        self::$has_summary = null;
    }

    /**
     * Condition identifying a layout (or its versions): interface, profile and – where the column
     * exists – owner.
     *
     * @return array<string, int|string>
     */
    private static function where(string $table, string $interface, int $profiles_id, int $users_id): array
    {
        $where = ['interface' => $interface, 'profiles_id' => $profiles_id];
        if (self::hasOwner()) {
            $where[$table === self::VERSIONS_TABLE ? 'users_id_owner' : 'users_id'] = $users_id;
        }

        return $where;
    }

    /**
     * Whether the versions have the column "summary" (added with the change summaries; an
     * installation not updated yet works without it).
     */
    private static function hasSummary(): bool
    {
        /** @var DBmysql $DB */
        global $DB;

        return self::$has_summary ??= $DB->tableExists(self::VERSIONS_TABLE) && $DB->fieldExists(self::VERSIONS_TABLE, 'summary', false);
    }

    /**
     * The stored summary of a version (JSON, see Changes::summary()), cleaned; [] without one.
     *
     * @return array<string, int>
     */
    private static function decodeSummary(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }
        try {
            return Changes::sanitize(json_decode($value, true));
        } catch (JsonException) {
            return [];
        }
    }

    private static function hasOwner(): bool
    {
        /** @var DBmysql $DB */
        global $DB;

        return self::$has_owner ??= $DB->tableExists(self::TABLE) && $DB->fieldExists(self::TABLE, 'users_id')
            && $DB->tableExists(self::VERSIONS_TABLE) && $DB->fieldExists(self::VERSIONS_TABLE, 'users_id_owner');
    }

    /**
     * A layout (JSON) as stored in the versions: COMPRESSED_PREFIX and the compressed JSON.
     */
    public static function compress(string $json): string
    {
        return self::COMPRESSED_PREFIX . base64_encode(gzcompress($json, 6));
    }

    /**
     * The JSON of a stored layout: compressed versions are unpacked, others returned as they are.
     * '' if a compressed one cannot be read.
     */
    public static function uncompress(string $stored): string
    {
        if (!str_starts_with($stored, self::COMPRESSED_PREFIX)) {
            return $stored;
        }
        // "@": broken data gives '' without a warning in GLPI's log. Unpacked at most to twice the
        // largest layout (a version is never larger; a row from elsewhere, e.g. a restored backup,
        // cannot unpack to gigabytes)
        try {
            return @gzuncompress(base64_decode(substr($stored, strlen(self::COMPRESSED_PREFIX)), true), 2 * self::MAX_LAYOUT_BYTES);
        } catch (SafeExceptionInterface) {
            return '';
        }
    }

    /**
     * What the Menu Manager takes in the database, for the settings: number of layouts (shared and
     * own menus) and versions, size of the versions as stored (bytes), and the size of all its
     * tables as the database reports it (data and indexes; null if it does not tell).
     *
     * @param list<string> $tables all tables of the plugin (see Backup::tables())
     *
     * @return array{layouts: int, versions: int, versions_bytes: int, total_bytes: int|null}
     */
    public static function storage(array $tables): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $info = ['layouts' => 0, 'versions' => 0, 'versions_bytes' => 0, 'total_bytes' => null];
        if ($DB->tableExists(self::TABLE)) {
            $info['layouts'] = Cast::int(Cast::array($DB->request(['COUNT' => 'count', 'FROM' => self::TABLE])->current())['count'] ?? 0);
        }
        if ($DB->tableExists(self::VERSIONS_TABLE)) {
            $row = Cast::array($DB->request([
                'SELECT' => [new QueryExpression('COUNT(*) AS ' . $DB->quoteName('count')), new QueryExpression('SUM(LENGTH(' . $DB->quoteName('layout') . ')) AS ' . $DB->quoteName('bytes'))],
                'FROM'   => self::VERSIONS_TABLE,
            ])->current());
            $info['versions']       = Cast::int($row['count'] ?? 0);
            $info['versions_bytes'] = Cast::int($row['bytes'] ?? 0);
        }
        try {
            $row = Cast::array($DB->request([
                'SELECT' => [new QueryExpression('SUM(' . $DB->quoteName('DATA_LENGTH') . ' + ' . $DB->quoteName('INDEX_LENGTH') . ') AS ' . $DB->quoteName('bytes'))],
                'FROM'   => 'information_schema.TABLES',
                'WHERE'  => ['TABLE_SCHEMA' => $DB->dbdefault, 'TABLE_NAME' => $tables],
            ])->current());
            $info['total_bytes'] = isset($row['bytes']) ? Cast::int($row['bytes']) : null;
        } catch (Throwable) {
            // Not allowed to read the information of the database: only the numbers above
        }

        return $info;
    }

    /**
     * Installation: compresses the versions stored before they were compressed (one by one).
     */
    public static function compressVersions(): void
    {
        /** @var DBmysql $DB */
        global $DB;

        if (!$DB->tableExists(self::VERSIONS_TABLE, false)) {
            return;
        }
        $rows = $DB->request(['SELECT' => ['id', 'layout'], 'FROM' => self::VERSIONS_TABLE, 'WHERE' => ['NOT' => ['layout' => ['LIKE', self::COMPRESSED_PREFIX . '%']]]]);
        foreach ($rows as $row) {
            $row  = Cast::array($row);
            $json = Cast::string($row['layout'] ?? '');
            if ($json !== '') {
                $DB->update(self::VERSIONS_TABLE, ['layout' => self::compress($json)], ['id' => Cast::int($row['id'] ?? 0)]);
            }
        }
    }

    /**
     * @return LayoutData|null
     */
    private static function decode(mixed $json): ?array
    {
        $json = Cast::string($json);
        // The cleaned layout of the same stored text is taken from GLPI's cache (cleaning a large
        // layout runs many patterns, on every page). The key is made of the text itself, the
        // plugin version and the date of the cleaning code: a changed layout or an update of the
        // plugin gets another key, so nothing has to be removed from the cache.
        // GLPI's cache (not there while GLPI is not booted, e.g. in some tests)
        $cache = ($GLOBALS['GLPI_CACHE'] ?? null) instanceof CacheInterface ? $GLOBALS['GLPI_CACHE'] : null;
        $key   = 'menumanager_layout_' . md5($json . '|' . PLUGIN_MENUMANAGER_VERSION . '|' . self::cleaningVersion());
        try {
            $cached = $cache?->get($key);
        } catch (Throwable) {
            $cached = null;
        }
        if (is_array($cached)) {
            /** @var LayoutData $cached (written below, cleaned) */
            return $cached;
        }

        try {
            $decoded = json_decode(self::uncompress($json), true);
        } catch (JsonException) {
            return null;
        }

        // Sanitized again: the table could have been changed by hand.
        $layout = is_array($decoded) ? Layout::sanitize($decoded) : null;
        if ($layout !== null) {
            try {
                $cache?->set($key, $layout, self::CACHE_SECONDS);
            } catch (Throwable) {
                // Without the cache it is only slower
            }
        }

        return $layout;
    }

    /**
     * Modification times of the cleaning code, part of the cache key (see decode()): Layout::sanitize()
     * and the classes it uses to clean the parts of a layout. A change to any of them (e.g. a copied
     * file during development, or a hotfix without a new version number) gives another key.
     * Computed once per request.
     */
    private static function cleaningVersion(): string
    {
        if (self::$cleaning_version === null) {
            $times = [];
            foreach (self::CLEANING_FILES as $file) {
                try {
                    $times[] = (string) filemtime(__DIR__ . '/' . $file);
                } catch (SafeExceptionInterface) {
                    $times[] = '';
                }
            }
            self::$cleaning_version = implode('-', $times);
        }

        return self::$cleaning_version;
    }
}
