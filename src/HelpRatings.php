<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-28
 */

namespace GlpiPlugin\Menumanager;

use DBmysql;
use JsonException;

use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\preg_match;

/**
 * Ratings of the help (1 to 5 stars below each chapter, each section and each question of the FAQ), per user.
 *
 * Every rating is stored here, so the user sees later how they rated what. Ratings below 5 stars
 * also go with a comment to developer-labs.com: the browser sends them directly to FEEDBACK_URL
 * (editor.js), then stores the rating here with "sent". A rating of 5 stars is only stored.
 *
 * Stored as JSON in the column "help_ratings" of Preferences::TABLE:
 *
 *     ['links' => ['rating' => 4, 'date' => '2026-10-28', 'sent' => true], 'faq-embed' => [...]]
 *
 * @phpstan-type Rating array{rating: int, date: string, sent: bool}
 */
final class HelpRatings
{
    /**
     * Receiver of the feedback on the website of the developer (see php/feedback.php there).
     * Another address (e.g. a local copy for tests) can be set in GLPI's config/local_define.php:
     * define('PLUGIN_MENUMANAGER_FEEDBACK_URL', 'https://localhost/developer-labs.com/php/feedback.php');
     */
    public const FEEDBACK_URL = 'https://developer-labs.com/php/feedback.php';

    /** Most ratings kept per user (more than the chapters, sections and questions of the help). */
    public const MAX_RATINGS = 200;

    /**
     * Keys of chapters, sections and questions: lowercase letters, digits, "-" and "_", 1 to 40 characters
     * (e.g. "links", "limits-users", "faq-embed"; see templates/help.html.twig).
     */
    public const KEY_PATTERN = '/^[a-z0-9_-]{1,40}$/D';


    public static function feedbackUrl(): string
    {
        $url = defined('PLUGIN_MENUMANAGER_FEEDBACK_URL') ? constant('PLUGIN_MENUMANAGER_FEEDBACK_URL') : null;

        return is_string($url) && $url !== '' ? $url : self::FEEDBACK_URL;
    }

    /**
     * Stored ratings, cleaned: valid keys, ratings from 1 to 5, dates "YYYY-MM-DD".
     *
     * @return array<string, Rating>
     */
    public static function sanitize(mixed $ratings): array
    {
        $clean = [];
        foreach (is_array($ratings) ? $ratings : [] as $key => $rating) {
            if (!is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1 || !is_array($rating) || count($clean) >= self::MAX_RATINGS) {
                continue;
            }
            $stars = Cast::int($rating['rating'] ?? 0);
            if ($stars < 1 || $stars > 5) {
                continue;
            }
            $clean[$key] = [
                'rating' => $stars,
                'date'   => Layout::sanitizeDate($rating['date'] ?? ''),
                'sent'   => Cast::bool($rating['sent'] ?? false),
            ];
        }

        return $clean;
    }

    /**
     * The ratings of a user.
     *
     * @return array<string, Rating>
     */
    public static function load(int $users_id): array
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($users_id <= 0 || !self::hasColumn()) {
            return [];
        }
        foreach (Preferences::stored($users_id) as $row) {
            try {
                return self::sanitize(json_decode(Cast::string(Cast::array($row)['help_ratings'] ?? '') ?: '[]', true));
            } catch (JsonException) {
                return [];
            }
        }

        return [];
    }

    /**
     * Stores the rating of a chapter or question (a later rating replaces it). Returns all ratings
     * of the user, or null if the key or the rating is not valid.
     *
     * @return array<string, Rating>|null
     */
    public static function rate(int $users_id, string $key, int $rating, bool $sent): ?array
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($users_id <= 0 || preg_match(self::KEY_PATTERN, $key) !== 1 || $rating < 1 || $rating > 5 || !self::hasColumn()) {
            return null;
        }
        $ratings = self::load($users_id);
        // Rated again: moved to the end (the oldest go first when MAX_RATINGS is reached)
        unset($ratings[$key]);
        $ratings[$key] = ['rating' => $rating, 'date' => date('Y-m-d'), 'sent' => $sent];
        $ratings = array_slice($ratings, -self::MAX_RATINGS, null, true);
        $DB->updateOrInsert(Preferences::TABLE, [
            'help_ratings' => json_encode($ratings),
            'date_mod'     => date('Y-m-d H:i:s'),
        ], ['users_id' => $users_id]);
        Preferences::forget();

        return $ratings;
    }

    /** Whether the column "help_ratings" exists (once known per request; $fresh: ask the database). */
    public static function hasColumn(bool $fresh = false): bool
    {
        return Preferences::hasColumn('help_ratings', $fresh);
    }
}
