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

use GlpiPlugin\Menumanager\Appearance;
use GlpiPlugin\Menumanager\Backup;
use GlpiPlugin\Menumanager\Favorites;
use GlpiPlugin\Menumanager\LayoutRepository;
use GlpiPlugin\Menumanager\LicenceRenewal;
use GlpiPlugin\Menumanager\Preferences;
use GlpiPlugin\Menumanager\Pro;
use GlpiPlugin\Menumanager\Rights;
use GlpiPlugin\Menumanager\Stats;
use GlpiPlugin\Menumanager\Sync;
use Safe\Exceptions\SafeExceptionInterface;

use function Safe\mkdir;
use function Safe\rmdir;

function plugin_menumanager_install(): bool
{
    /** @var DBmysql $DB */
    global $DB;

    // An update of an installation with versions that never stored a number of versions kept the
    // former default (10): it is stored now, so the new default (5) does not remove versions on the
    // update; new installations get the new default (see LayoutRepository::MAX_VERSIONS)
    if ($DB->tableExists(LayoutRepository::VERSIONS_TABLE, false)
        && Config::getConfigurationValue(LayoutRepository::CONFIG_CONTEXT, 'max_versions') === null
        && count($DB->request(['SELECT' => ['id'], 'FROM' => LayoutRepository::VERSIONS_TABLE, 'LIMIT' => 1])) > 0) {
        Config::setConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['max_versions' => LayoutRepository::MAX_VERSIONS_OLD_DEFAULT]);
    }

    // The table checks ask the database, not GLPI's cache of table names (a table dropped earlier
    // in the same request, e.g. uninstall and install in one go, would count as existing)
    if (!$DB->tableExists(LayoutRepository::TABLE, false)) {
        $charset   = DBConnection::getDefaultCharset();
        $collation = DBConnection::getDefaultCollation();
        $sign      = DBConnection::getDefaultPrimaryKeySignOption();

        // One row per layout: interface "central" or "helpdesk" and the profile it applies to
        // (0 = all profiles of this interface without an own layout). "layout" holds the JSON.
        $DB->doQuery(
            "CREATE TABLE `" . LayoutRepository::TABLE . "` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `interface` varchar(20) NOT NULL DEFAULT 'central',
                `profiles_id` int {$sign} NOT NULL DEFAULT '0',
                `users_id` int {$sign} NOT NULL DEFAULT '0',
                `layout` longtext,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`interface`, `profiles_id`, `users_id`),
                KEY `users_id` (`users_id`),
                KEY `profiles_id` (`profiles_id`),
                KEY `date_mod` (`date_mod`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC",
        );
    }

    if (!$DB->tableExists(LayoutRepository::VERSIONS_TABLE, false)) {
        $charset   = DBConnection::getDefaultCharset();
        $collation = DBConnection::getDefaultCollation();
        $sign      = DBConnection::getDefaultPrimaryKeySignOption();

        // Saved states of the layouts (the newest LayoutRepository::MAX_VERSIONS per layout), to
        // restore an earlier one. Kept when a layout is deleted, so the deletion can be undone.
        $DB->doQuery(
            "CREATE TABLE `" . LayoutRepository::VERSIONS_TABLE . "` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `interface` varchar(20) NOT NULL DEFAULT 'central',
                `profiles_id` int {$sign} NOT NULL DEFAULT '0',
                `users_id_owner` int {$sign} NOT NULL DEFAULT '0',
                `layout` longtext,
                `name` varchar(255) DEFAULT NULL,
                `summary` text,
                `users_id` int {$sign} NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `layout_owner` (`interface`, `profiles_id`, `users_id_owner`),
                KEY `users_id` (`users_id`),
                KEY `date_creation` (`date_creation`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC",
        );
    }

    if (!$DB->tableExists(Preferences::TABLE, false)) {
        $charset   = DBConnection::getDefaultCharset();
        $collation = DBConnection::getDefaultCollation();
        $sign      = DBConnection::getDefaultPrimaryKeySignOption();

        // Settings of the editor, one row per user (JSON, see Preferences)
        $DB->doQuery(
            "CREATE TABLE `" . Preferences::TABLE . "` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `users_id` int {$sign} NOT NULL DEFAULT '0',
                `settings` text,
                `favorites` mediumtext,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `users_id` (`users_id`),
                KEY `date_mod` (`date_mod`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC",
        );
    }

    if (!$DB->tableExists(Stats::TABLE, false)) {
        $charset   = DBConnection::getDefaultCharset();
        $collation = DBConnection::getDefaultCollation();
        $sign      = DBConnection::getDefaultPrimaryKeySignOption();

        // Usage statistics: clicks per menu entry and profile for all users of the profile together
        // (key = CRC32 of the id of the entry, see Stats; date_mod = the last click); nothing about
        // who clicked
        $DB->doQuery(
            "CREATE TABLE `" . Stats::TABLE . "` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `entry_key` char(8) NOT NULL DEFAULT '',
                `profiles_id` int {$sign} NOT NULL DEFAULT '0',
                `clicks` int unsigned NOT NULL DEFAULT '0',
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `entry_profile` (`entry_key`, `profiles_id`),
                KEY `profiles_id` (`profiles_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC",
        );
    }

    // Columns added after the first test builds (existing rows keep their values), with GLPI's
    // Migration class: it only changes what is missing, so the installation can run again.
    $migration = new Migration(PLUGIN_MENUMANAGER_VERSION);
    // Name of a version (named versions are kept for good)
    $migration->addField(LayoutRepository::VERSIONS_TABLE, 'name', 'string', ['after' => 'layout', 'null' => true]);
    // Owner of personal menus (0 = layout of an interface or profile); the unique key then
    // allows one personal layout per user next to the shared ones.
    if (!$DB->fieldExists(LayoutRepository::TABLE, 'users_id')) {
        $migration->addField(LayoutRepository::TABLE, 'users_id', 'fkey', ['after' => 'profiles_id']);
        $migration->dropKey(LayoutRepository::TABLE, 'unicity');
        // Run now: addKey() skips a key that still exists when it is called, and the old "unicity"
        // is only removed when the migration is executed
        $migration->executeMigration();
        $migration->addKey(LayoutRepository::TABLE, ['interface', 'profiles_id', 'users_id'], 'unicity', 'UNIQUE');
        $migration->addKey(LayoutRepository::TABLE, 'users_id');
    }
    // Owner of the versions of personal menus ("owner_id" in test builds: GLPI names foreign keys
    // after the table, a second key to the same table gets a suffix)
    if (!$migration->changeField(LayoutRepository::VERSIONS_TABLE, 'owner_id', 'users_id_owner', 'fkey', ['after' => 'profiles_id'])) {
        $migration->addField(LayoutRepository::VERSIONS_TABLE, 'users_id_owner', 'fkey', ['after' => 'profiles_id']);
    }
    // Clicks counted per profile (rows of builds before: profile 0, i.e. "unknown"); the unique key
    // then allows one row per entry and profile
    if ($DB->tableExists(Stats::TABLE, false) && !$DB->fieldExists(Stats::TABLE, 'profiles_id', false)) {
        $migration->addField(Stats::TABLE, 'profiles_id', 'fkey', ['after' => 'entry_key']);
        $migration->dropKey(Stats::TABLE, 'entry_key');
        // Run now: addKey() skips a key that still exists when it is called (see above)
        $migration->executeMigration();
        $migration->addKey(Stats::TABLE, ['entry_key', 'profiles_id'], 'entry_profile', 'UNIQUE');
        $migration->addKey(Stats::TABLE, 'profiles_id');
    }
    // Favorites of the user (star next to the breadcrumbs), JSON per interface (see Favorites)
    $migration->addField(Preferences::TABLE, 'favorites', 'mediumtext', ['after' => 'settings', 'null' => true]);
    // Objects the user opened last, JSON (see Recent)
    $migration->addField(Preferences::TABLE, 'recent', 'text', ['after' => 'favorites', 'null' => true]);
    // Ratings of the help by the user, JSON (see HelpRatings)
    $migration->addField(Preferences::TABLE, 'help_ratings', 'text', ['after' => 'recent', 'null' => true]);
    // Scores of the pages the user opens most, JSON (see Frequent; only for that user)
    $migration->addField(Preferences::TABLE, 'frequent', 'text', ['after' => 'help_ratings', 'null' => true]);
    // Personal appearance of earlier versions: the appearance is part of the layouts now
    $migration->dropField(Preferences::TABLE, 'appearance');
    // What a version changed compared to the layout before it, JSON (see Changes)
    $migration->addField(LayoutRepository::VERSIONS_TABLE, 'summary', 'text', ['after' => 'name', 'null' => true]);
    // Index for the versions of one layout, now including the owner (replaces "layout")
    $migration->dropKey(LayoutRepository::VERSIONS_TABLE, 'layout');
    $migration->addKey(LayoutRepository::VERSIONS_TABLE, ['interface', 'profiles_id', 'users_id_owner'], 'layout_owner');
    $migration->executeMigration();

    // Favorites stored as a section of own menus before they were stored on their own
    Favorites::moveOutOfLayouts();

    // Versions stored before they were compressed (see LayoutRepository::COMPRESSED_PREFIX)
    LayoutRepository::compressVersions();

    // Appearance of earlier versions (for all users in GLPI's configuration, personal in the
    // preferences, with their files): the appearance is part of the layouts now
    Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, Appearance::OLD_CONFIG_KEYS);
    Appearance::removeOldFiles();
    // Image store of the appearance (see Appearance), in GLPI's directory for files of plugins
    if (!is_dir(Appearance::imageDir())) {
        mkdir(Appearance::imageDir(), 0o755, true);
    }

    // GLPI's automatic action of the synchronisation, for an installation that fetches layouts (its
    // settings stay in GLPI's configuration if the backup could not be written on uninstall, or come
    // back with the backup, see Backup::restore())
    if (Sync::settings()['role'] === 'target') {
        Sync::registerCron();
    }
    // GLPI's automatic action that fetches the renewed key of a bought licence (once a day; it does
    // nothing without a key that ends soon, see LicenceRenewal)
    LicenceRenewal::registerCron();

    // The trial of the Pro functions runs from the installation (an earlier day stored already, e.g.
    // from before an uninstall, stays: the earlier day counts, see Pro::ensureTrialStarted())
    Pro::ensureTrialStarted();

    // Right "Menu Manager" of the profiles
    Rights::install();
    // Rows of the users read before in this request belong to the tables before the installation
    Preferences::forget();

    return true;
}

function plugin_menumanager_uninstall(): bool
{
    /** @var DBmysql $DB */
    global $DB;

    // Everything the plugin stores is saved to files/_plugins/menumanager/backup.json first, so a
    // new installation can restore it (the editor offers it, see Backup). GLPI's uninstallation
    // cannot ask and cannot be stopped sensibly (returning false leaves the plugin half removed):
    // if the backup cannot be written, this is noted in GLPI's log (files/_log/menumanager.log)
    // and shown to the administrator after the uninstallation, which goes on.
    $backup = Backup::write('uninstall');
    if ($backup === Backup::FAILED) {
        Toolbox::logInFile('menumanager', sprintf("Uninstall: the backup could not be written to %s\n", Backup::path()));
        Session::addMessageAfterRedirect(htmlspecialchars(sprintf(__('Menu Manager: the backup could not be written to %s before uninstalling, so the layouts and settings could not be saved.', 'menumanager'), Backup::path()), ENT_QUOTES), false, ERROR);
    }
    // GLPI's automatic action of the synchronisation (see Sync)
    CronTask::unregister('menumanager');

    $DB->dropTable(LayoutRepository::TABLE, true);
    $DB->dropTable(LayoutRepository::VERSIONS_TABLE, true);
    $DB->dropTable(Preferences::TABLE, true);
    $DB->dropTable(Stats::TABLE, true);
    // Settings in GLPI's configuration (number of versions, statistics), the image store of the
    // appearance (the backup made above keeps its files)
    Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, array_merge(['max_versions', 'stats', 'stats_since', 'design_right', 'usermenu_right'], Appearance::OLD_CONFIG_KEYS));
    // The settings of the synchronisation (with the encrypted key) are in the backup: removed, unless
    // it could not be written (then they stay, a new installation fetches on with them)
    // (the mark of the last import goes in any case: the tables are dropped, so a new installation
    // must import again even if the source did not change)
    Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_hash', 'sync_last', 'sync_imported']);
    if ($backup !== Backup::FAILED) {
        Config::deleteConfigurationValues(LayoutRepository::CONFIG_CONTEXT, ['sync_role', 'sync_url', 'sync_key', 'sync_insecure', 'sync_delete']);
    }
    Appearance::reset();
    foreach ([Appearance::imageDir(), dirname(Appearance::imageDir())] as $directory) {
        if (is_dir($directory)) {
            try {
                // Removed only if empty: the backup and other files stay ("@": no warning in GLPI's log then)
                @rmdir($directory);
            } catch (SafeExceptionInterface) {
            }
        }
    }
    Rights::uninstall();
    Preferences::forget();

    return true;
}
