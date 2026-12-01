<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-25
 */

namespace GlpiPlugin\Menumanager;

use Config;
use DBmysql;
use JsonException;
use Profile;
use ProfileRight;
use RuntimeException;
use Safe\Exceptions\SafeExceptionInterface;
use Throwable;
use User;

use function Safe\base64_decode;
use function Safe\fclose;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\filesize;
use function Safe\fopen;
use function Safe\fwrite;
use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\mkdir;
use function Safe\preg_match;
use function Safe\rename;
use function Safe\unlink;

/**
 * Backup of everything the plugin stores, made automatically before it is deleted: when the plugin
 * is uninstalled (GLPI drops its tables) and before "Reset everything". It is a JSON file in GLPI's
 * directory for files of plugins (files/_plugins/menumanager/backup.json), which GLPI does not
 * delete on uninstall.
 *
 * GLPI's installation cannot ask anything (it runs without a dialog, also on the command line).
 * So nothing is restored automatically: after a new installation the editor shows a hint for users
 * who may reset everything, with "Restore" and "Discard" (see Controller\SettingsController).
 *
 * Content: the rows of the tables (layouts with their appearance, versions, settings, favorites
 * and recently viewed objects of the users, usage statistics), the plugin's values in GLPI's
 * configuration (number of versions, statistics), the files of the image store of the appearance
 * (logos and background images), and the
 * rights of the profiles for the Menu Manager (a new installation would give the default ones).
 * Only the newest backup is kept, and the one before it as backup-previous.json (a second "Reset
 * everything" would otherwise replace the backup of the first one); an empty state never replaces an
 * existing backup.
 */
final class Backup
{
    /** Why the backup was made. */
    public const REASONS = ['uninstall', 'reset'];

    /** Results of write(): the backup was written, there was nothing to back up, it could not be written. */
    public const WRITTEN = 'written';
    public const NOTHING = 'nothing';
    public const FAILED  = 'failed';

    /**
     * Path of the backup file.
     */
    public static function path(): string
    {
        return GLPI_PLUGIN_DOC_DIR . '/menumanager/backup.json';
    }

    /**
     * Path of the small file saying what the backup holds (see info()).
     */
    public static function infoPath(): string
    {
        return GLPI_PLUGIN_DOC_DIR . '/menumanager/backup-info.json';
    }

    /**
     * Path of the backup before the newest one (moved there when a new backup is written).
     */
    public static function previousPath(): string
    {
        return GLPI_PLUGIN_DOC_DIR . '/menumanager/backup-previous.json';
    }

    /**
     * Tables of the plugin, in the order they are restored.
     *
     * @return list<string>
     */
    public static function tables(): array
    {
        return [LayoutRepository::TABLE, LayoutRepository::VERSIONS_TABLE, Preferences::TABLE, Stats::TABLE];
    }

    /**
     * Writes the backup of the current state, see write().
     *
     * @return bool whether a backup was written
     */
    public static function create(string $reason): bool
    {
        return self::write($reason) === self::WRITTEN;
    }

    /**
     * Writes the backup of the current state. Nothing is written (and an existing backup stays) if
     * nothing is stored: no rows, no settings, no own logo. An existing backup is moved to
     * previousPath() first (replacing an older one there).
     *
     * @return string WRITTEN, NOTHING (nothing stored, nothing to back up) or FAILED (the file could
     *                not be written, e.g. no right to write in GLPI's directory for files of plugins)
     */
    public static function write(string $reason): string
    {
        /** @var DBmysql $DB */
        global $DB;

        // What will be in it, counted first (the rows and images themselves are read while the file
        // is written, one by one: see below)
        $counts = [];
        foreach (self::tables() as $table) {
            $counts[$table] = $DB->tableExists($table) ? Cast::int(Cast::array($DB->request(['COUNT' => 'cpt', 'FROM' => $table])->current())['cpt'] ?? 0) : 0;
        }
        $config = Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT);
        // Rights of the profiles for the Menu Manager: profile id => rights (bits, see Rights)
        $rights = [];
        foreach ($DB->request(['SELECT' => ['profiles_id', 'rights'], 'FROM' => ProfileRight::getTable(), 'WHERE' => ['name' => Rights::NAME]]) as $row) {
            $row = Cast::array($row);
            $rights[Cast::int($row['profiles_id'] ?? 0)] = Cast::int($row['rights'] ?? 0);
        }
        // The image store of the appearance (see Appearance::files()): name => path
        $images = Appearance::files();
        // Nothing worth keeping: no rows, no images and no setting with a value (the marks of the last
        // synchronisation do not count) – an empty state never replaces an existing backup
        $settings = array_filter(
            array_diff_key($config, array_flip(['sync_hash', 'sync_last', 'sync_imported'])),
            static fn(mixed $value): bool => $value !== '' && $value !== null,
        );
        if (array_sum($counts) === 0 && $settings === [] && $images === []) {
            return self::NOTHING;
        }
        $reason = in_array($reason, self::REASONS, true) ? $reason : 'uninstall';
        $info   = [
            'date'     => date('Y-m-d H:i:s'),
            'reason'   => $reason,
            'layouts'  => $counts[LayoutRepository::TABLE],
            'versions' => $counts[LayoutRepository::VERSIONS_TABLE],
            'users'    => $counts[Preferences::TABLE],
        ];

        $handle = null;
        try {
            $directory = dirname(self::path());
            if (!is_dir($directory)) {
                mkdir($directory, 0o755, true);
            }
            // Written to a temporary file first, so a half-written file never replaces a backup.
            // Piece by piece (each row, each image on its own): the memory needed does not grow with
            // the number of versions or the size of the image store, so the backup also works for
            // large installations (it is written before uninstalling and before "Reset everything",
            // which must not fail for lack of memory). The result is the same JSON object as before.
            $temporary = self::path() . '.tmp';
            $handle    = fopen($temporary, 'wb');
            $encode    = static fn(mixed $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            fwrite($handle, '{"plugin":"menumanager","plugin_version":' . $encode(PLUGIN_MENUMANAGER_VERSION) . ',"glpi_version":' . $encode(GLPI_VERSION)
                . ',"date":' . $encode($info['date']) . ',"reason":' . $encode($reason) . ',"tables":{');
            $first_table = true;
            foreach (self::tables() as $table) {
                fwrite($handle, ($first_table ? '' : ',') . $encode($table) . ':[');
                $first_table = false;
                if ($DB->tableExists($table)) {
                    $first_row = true;
                    foreach ($DB->request(['FROM' => $table, 'ORDER' => 'id']) as $row) {
                        fwrite($handle, ($first_row ? '' : ',') . $encode(Cast::array($row)));
                        $first_row = false;
                    }
                }
                fwrite($handle, ']');
            }
            fwrite($handle, '},"config":' . $encode((object) $config) . ',"rights":' . $encode((object) $rights) . ',"images":{');
            $first_image = true;
            foreach ($images as $name => $path) {
                fwrite($handle, ($first_image ? '' : ',') . $encode($name) . ':"' . base64_encode(file_get_contents($path)) . '"');
                $first_image = false;
            }
            fwrite($handle, '}}');
            fclose($handle);
            $handle = null;
            // The backup so far is kept as the previous one (only after the new one was written
            // completely: if writing failed, the old one stays where it is)
            $moved = false;
            if (is_file(self::path())) {
                rename(self::path(), self::previousPath());
                $moved = true;
            }
            try {
                rename($temporary, self::path());
            } catch (SafeExceptionInterface $error) {
                // The new one could not take its place: the one before back where the editor finds it
                if ($moved) {
                    rename(self::previousPath(), self::path());
                }

                throw $error;
            }
            // What it holds, in a small file of its own: the editor shows it on every visit
            // without reading the backup itself (see info())
            file_put_contents(self::infoPath(), $encode($info + ['size' => filesize(self::path())]));
        } catch (SafeExceptionInterface) {
            if ($handle !== null) {
                try {
                    fclose($handle);
                } catch (SafeExceptionInterface) {
                }
            }
            if (isset($temporary) && is_file($temporary)) {
                try {
                    unlink($temporary);
                } catch (SafeExceptionInterface) {
                }
            }

            return self::FAILED;
        }

        return self::WRITTEN;
    }

    /**
     * What the backup holds, or null if there is none: date, reason, number of layouts (shared and
     * own menus), versions and users with settings or favorites.
     *
     * @return array{date: string, reason: string, layouts: int, versions: int, users: int}|null
     */
    public static function info(): ?array
    {
        if (!is_file(self::path())) {
            return null;
        }
        // The small file written with the backup (see write()), if it belongs to this very file (same
        // size): the backup itself, which can be large, is not read
        try {
            $info = json_decode(file_get_contents(self::infoPath()), true);
            if (is_array($info) && Cast::int($info['size'] ?? -1) === filesize(self::path())) {
                return [
                    'date'     => Cast::string($info['date'] ?? ''),
                    'reason'   => in_array($info['reason'] ?? null, self::REASONS, true) ? Cast::string($info['reason']) : 'uninstall',
                    'layouts'  => Cast::int($info['layouts'] ?? 0),
                    'versions' => Cast::int($info['versions'] ?? 0),
                    'users'    => Cast::int($info['users'] ?? 0),
                ];
            }
        } catch (SafeExceptionInterface|JsonException) {
            // None (a backup of an older version) or not readable: the backup itself is read
        }
        $backup = self::read();
        if ($backup === null) {
            return null;
        }
        $tables = Cast::array($backup['tables'] ?? null);

        return [
            'date'     => Cast::string($backup['date'] ?? ''),
            'reason'   => in_array($backup['reason'] ?? null, self::REASONS, true) ? Cast::string($backup['reason']) : 'uninstall',
            'layouts'  => count(Cast::array($tables[LayoutRepository::TABLE] ?? null)),
            'versions' => count(Cast::array($tables[LayoutRepository::VERSIONS_TABLE] ?? null)),
            'users'    => count(Cast::array($tables[Preferences::TABLE] ?? null)),
        ];
    }

    /**
     * Restores the backup: the tables get exactly its rows (the current ones are replaced), GLPI's
     * configuration its values (all in one transaction), the own logo and the rights of the profiles
     * come back. Rows of profiles or users deleted in the meantime are left out (GLPI removes them
     * with the profile or user, which did not happen while the plugin was uninstalled), as are
     * columns this version does not have. The backup file is deleted afterwards. The hash of the last
     * synchronisation is not restored, so the next one imports again; an installation that fetches
     * gets GLPI's automatic action of the synchronisation again.
     *
     * @return bool false if there is no (readable) backup
     *
     * @throws RuntimeException if the database refused something (nothing was changed then); the
     *                          message names the part that failed and the reason
     */
    public static function restore(): bool
    {
        /** @var DBmysql $DB */
        global $DB;

        $backup = self::read();
        if ($backup === null) {
            return false;
        }
        $tables   = Cast::array($backup['tables'] ?? null);
        $profiles = self::ids(Profile::getTable());
        $users    = self::ids(User::getTable());
        $config   = array_filter(Cast::array($backup['config'] ?? null), static fn(mixed $value, mixed $key): bool => is_string($key) && is_scalar($value), ARRAY_FILTER_USE_BOTH);
        // The next synchronisation imports the file of the source again (see Sync): the layouts here
        // are the restored ones now, not the ones of the last import
        unset($config['sync_hash']);
        // The state of the Pro functions (start of the trial, licence key) stays as it is here: it
        // belongs to this installation, not to the data of the backup (an older backup would else
        // restart the trial or bring back a removed code)
        $current_pro = array_intersect_key(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT, Pro::CONFIG_KEYS), array_flip(Pro::CONFIG_KEYS));
        $config = array_diff_key($config, array_flip(Pro::CONFIG_KEYS)) + array_filter($current_pro, static fn(mixed $value): bool => is_scalar($value));
        // All tables, the configuration and the rights or nothing: an error in the middle (e.g. a
        // broken row) leaves the data as it was, instead of emptied tables (the backup file is kept
        // then). The error says which part failed.
        $part = '';
        $DB->beginTransaction();
        try {
            foreach (self::tables() as $table) {
                if (!$DB->tableExists($table)) {
                    continue;
                }
                $part = sprintf(__('the table %s', 'menumanager'), $table);
                $columns = array_keys(Cast::array($DB->listFields($table, false)));
                $DB->delete($table, ['id' => ['>', 0]]);
                foreach (Cast::array($tables[$table] ?? null) as $row) {
                    $row = array_intersect_key(Cast::array($row), array_flip($columns));
                    if (!self::ownersExist($row, $profiles, $users)) {
                        continue;
                    }
                    $DB->insert($table, $row);
                }
            }

            $part = __('the settings in GLPI\'s configuration', 'menumanager');
            $current = array_keys(Config::getConfigurationValues(LayoutRepository::CONFIG_CONTEXT));
            if ($current !== []) {
                Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, $current);
            }
            if ($config !== []) {
                Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, $config);
            }

            // Rights of the profiles (only existing profiles; they apply at the next login)
            $part = __('the rights of the profiles', 'menumanager');
            foreach (Cast::array($backup['rights'] ?? null) as $profile => $value) {
                if (isset($profiles[Cast::int($profile)])) {
                    $DB->update(ProfileRight::getTable(), ['rights' => Cast::int($value)], ['profiles_id' => Cast::int($profile), 'name' => Rights::NAME]);
                }
            }
            $DB->commit();
        } catch (Throwable $error) {
            $DB->rollBack();

            throw new RuntimeException(sprintf(__('Restoring %1$s failed: %2$s', 'menumanager'), $part, $error->getMessage()), 0, $error);
        } finally {
            // Rows read before in this request are outdated now
            Preferences::forget();
        }

        // An installation that fetches the layouts of a source needs GLPI's automatic action again
        // (it was removed on uninstall, see hook.php)
        if (($config['sync_role'] ?? '') === 'target') {
            Sync::registerCron();
        }

        // The image store as backed up (backups of earlier versions have no store: their logos and
        // images belonged to an appearance that is not restored)
        Appearance::reset();
        foreach (Cast::array($backup['images'] ?? null) as $name => $content) {
            if (!is_string($name) || preg_match(Appearance::FILE_PATTERN, $name) !== 1) {
                continue;
            }
            try {
                if (!is_dir(Appearance::imageDir())) {
                    mkdir(Appearance::imageDir(), 0o755, true);
                }
                file_put_contents(Appearance::imagePath($name), base64_decode(Cast::string($content), true));
            } catch (SafeExceptionInterface) {
                // Without the file the layouts show no own logo or image there
            }
        }
        LayoutRepository::reset();
        self::discard();

        return true;
    }

    /**
     * Deletes the backup file, the one before it (backup-previous.json) and the file saying what it
     * holds (backup-info.json).
     */
    public static function discard(): void
    {
        // (with the one before it: "Discard" means the data is not wanted any more)
        foreach ([self::path(), self::previousPath(), self::infoPath()] as $file) {
            if (is_file($file)) {
                try {
                    unlink($file);
                } catch (SafeExceptionInterface) {
                }
            }
        }
    }

    /**
     * The decoded backup file, or null if there is none or it is not a backup of this plugin.
     *
     * @return array<mixed>|null
     */
    private static function read(): ?array
    {
        if (!is_file(self::path())) {
            return null;
        }
        try {
            $backup = json_decode(file_get_contents(self::path()), true);
        } catch (SafeExceptionInterface|JsonException) {
            return null;
        }

        return is_array($backup) && ($backup['plugin'] ?? '') === 'menumanager' && is_array($backup['tables'] ?? null) ? $backup : null;
    }

    /**
     * Whether the profile and users a row belongs to (still) exist. 0 = none (layouts for all
     * profiles, shared layouts).
     *
     * @param array<mixed>     $row
     * @param array<int, true> $profiles
     * @param array<int, true> $users
     */
    private static function ownersExist(array $row, array $profiles, array $users): bool
    {
        $profile = Cast::int($row['profiles_id'] ?? 0);
        if ($profile > 0 && !isset($profiles[$profile])) {
            return false;
        }
        // Owner of an own menu or of settings: "users_id"; of the versions of an own menu:
        // "users_id_owner" (there "users_id" is only who saved the version, kept if deleted)
        $field = array_key_exists('users_id_owner', $row) ? 'users_id_owner' : 'users_id';
        $user  = Cast::int($row[$field] ?? 0);
        if ($user > 0 && !isset($users[$user])) {
            return false;
        }

        return true;
    }

    /**
     * Ids of all rows of a table of GLPI.
     *
     * @return array<int, true>
     */
    private static function ids(string $table): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $ids = [];
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => $table]) as $row) {
            $ids[Cast::int(Cast::array($row)['id'] ?? 0)] = true;
        }

        return $ids;
    }
}
