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
 * Short summary of what a saved version changed compared to the layout stored before it, e.g.
 * "3 renamed, 1 added, 2 hidden" – counted when the version is saved and stored with it (column
 * "summary" of the versions, see LayoutRepository::save()), shown next to the choice of the versions.
 *
 * Counted by kind, as "Compare" lists them (editor.js compareLayouts()): sections and entries added
 * and removed (only own ones: GLPI adds and removes its own entries itself), moved into another
 * section, sections whose order changed (the sections themselves, or the entries in one), renamed,
 * hidden, shown, otherwise changed (icon, address, limits, …), and whether the appearance changed.
 * The main menu, the user menu, the header and the footer are compared; ids identify the nodes.
 * Works on plain arrays only.
 *
 * @phpstan-import-type LayoutData from Layout
 */
final class Changes
{
    /** The kinds in the order they are named. */
    public const KINDS = ['added', 'removed', 'moved', 'order', 'renamed', 'hidden', 'shown', 'changed', 'appearance'];

    /** Keys of a node that are no setting of its own (see otherSettings()). */
    private const NOT_SETTINGS = ['label', 'labels', 'hidden', 'entries', 'title', 'nicon', 'npage', 'available', 'isnew', 'linkonly'];

    /**
     * The numbers of changes by kind (only kinds with changes), ['first' => 1] when there was no
     * layout before, ['none' => 1] when nothing changed.
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>      $after
     *
     * @return array<string, int>
     */
    public static function summary(?array $before, array $after): array
    {
        if ($before === null) {
            return ['first' => 1];
        }
        $old = self::index($before);
        $new = self::index($after);
        $counts = array_fill_keys(self::KINDS, 0);

        foreach (['sectors', 'entries'] as $kind) {
            foreach ($new[$kind] as $id => $item) {
                $previous = $old[$kind][$id] ?? null;
                if ($previous === null) {
                    $counts['added'] += ($item['node']['custom'] ?? false) === true ? 1 : 0;
                    continue;
                }
                if ($kind === 'entries' && ($previous['list'] ?? '') !== ($item['list'] ?? '')) {
                    $counts['moved']++;
                }
                self::compareNode($counts, $previous['node'], $item['node']);
            }
            foreach ($old[$kind] as $id => $item) {
                if (!isset($new[$kind][$id]) && ($item['node']['custom'] ?? false) === true) {
                    $counts['removed']++;
                }
            }
        }
        // Order of the sections (those in both, in their order), then of the entries in each section
        $common = static fn(array $ids, array $other): array => array_values(array_filter($ids, static fn(mixed $id): bool => isset($other[Cast::string($id)])));
        if ($common(array_keys($old['sectors']), $new['sectors']) !== $common(array_keys($new['sectors']), $old['sectors'])) {
            $counts['order']++;
        }
        foreach ($new['lists'] as $list => $ids) {
            $before_ids = $old['lists'][$list] ?? null;
            if ($before_ids === null) {
                continue;
            }
            // The entries that are in this list before and after
            $kept_before = array_values(array_filter($before_ids, static fn(string $id): bool => in_array($id, $ids, true)));
            $kept_after  = array_values(array_filter($ids, static fn(string $id): bool => in_array($id, $before_ids, true)));
            if ($kept_before !== $kept_after) {
                $counts['order']++;
            }
        }
        if (($before['appearance'] ?? null) != ($after['appearance'] ?? null)) {
            $counts['appearance'] = 1;
        }

        $changed = array_filter($counts);

        // ("none": saved without a change, e.g. "Save" after an import of the same layout)
        return $changed !== [] ? $changed : ['none' => 1];
    }

    /**
     * The summary as text in the language of the user, e.g. "3 renamed, 1 added, 2 hidden"; '' for
     * an empty one (no summary stored: versions saved before it was recorded).
     *
     * @param array<string, int> $summary
     */
    public static function text(array $summary): string
    {
        if ($summary === []) {
            return '';
        }
        if (isset($summary['first'])) {
            return __('First saved state', 'menumanager');
        }
        if (isset($summary['none'])) {
            return __('No changes', 'menumanager');
        }
        $parts = [];
        foreach (self::KINDS as $kind) {
            $count = $summary[$kind] ?? 0;
            if ($count <= 0) {
                continue;
            }
            $parts[] = match ($kind) {
                'added'      => sprintf(_n('%d added', '%d added', $count, 'menumanager'), $count),
                'removed'    => sprintf(_n('%d removed', '%d removed', $count, 'menumanager'), $count),
                'moved'      => sprintf(_n('%d moved', '%d moved', $count, 'menumanager'), $count),
                'order'      => sprintf(_n('order changed in %d place', 'order changed in %d places', $count, 'menumanager'), $count),
                'renamed'    => sprintf(_n('%d renamed', '%d renamed', $count, 'menumanager'), $count),
                'hidden'     => sprintf(_n('%d hidden', '%d hidden', $count, 'menumanager'), $count),
                'shown'      => sprintf(_n('%d shown again', '%d shown again', $count, 'menumanager'), $count),
                'changed'    => sprintf(_n('%d otherwise changed', '%d otherwise changed', $count, 'menumanager'), $count),
                default      => __('appearance changed', 'menumanager'),
            };
        }

        return implode(', ', $parts);
    }

    /**
     * Cleans a stored summary (JSON of summary()): known kinds with positive numbers only.
     *
     * @return array<string, int>
     */
    public static function sanitize(mixed $value): array
    {
        $clean = [];
        foreach (is_array($value) ? $value : [] as $kind => $count) {
            if (in_array($kind, [...self::KINDS, 'first', 'none'], true) && is_int($count) && $count > 0) {
                $clean[$kind] = min($count, 9999);
            }
        }

        return $clean;
    }

    /**
     * Renamed, hidden, shown, otherwise changed.
     *
     * @param array<string, int>   $counts
     * @param array<mixed> $old
     * @param array<mixed> $new
     */
    private static function compareNode(array &$counts, array $old, array $new): void
    {
        if (($old['label'] ?? '') !== ($new['label'] ?? '') || ($old['labels'] ?? []) != ($new['labels'] ?? [])) {
            $counts['renamed']++;
        }
        $was_hidden = ($old['hidden'] ?? false) === true;
        $is_hidden  = ($new['hidden'] ?? false) === true;
        if (!$was_hidden && $is_hidden) {
            $counts['hidden']++;
        } elseif ($was_hidden && !$is_hidden) {
            $counts['shown']++;
        }
        if (self::otherSettings($old) !== self::otherSettings($new)) {
            $counts['changed']++;
        }
    }

    /**
     * The settings of a node apart from its name, visibility, entries and what the editor adds,
     * sorted by key (as editor.js otherSettings()).
     *
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private static function otherSettings(array $node): array
    {
        $settings = array_diff_key($node, array_flip(self::NOT_SETTINGS));
        ksort($settings);

        return $settings;
    }

    /**
     * The sections and entries of a layout by their ids (with the list an entry is in) and the ids of
     * the entries of each list in their order: the sections of the main menu, the user menu, the
     * header and the footer.
     *
     * @param array<string, mixed> $layout
     *
     * @return array{sectors: array<string, array{node: array<mixed>}>, entries: array<string, array{node: array<mixed>, list: string}>, lists: array<string, list<string>>}
     */
    private static function index(array $layout): array
    {
        $index = ['sectors' => [], 'entries' => [], 'lists' => []];
        $lists = [];
        foreach (Cast::array($layout['sectors'] ?? null) as $sector) {
            if (is_array($sector) && is_string($sector['id'] ?? null)) {
                $index['sectors'][$sector['id']] = ['node' => $sector];
                $lists[$sector['id']] = Cast::array($sector['entries'] ?? null);
            }
        }
        $lists['usermenu'] = Cast::array($layout['usermenu'] ?? null);
        foreach (['header', 'footer'] as $bar) {
            $lists[$bar] = Cast::array(Cast::array($layout[$bar] ?? null)['entries'] ?? null);
        }
        foreach ($lists as $list => $entries) {
            $ids = [];
            foreach ($entries as $entry) {
                if (!is_array($entry) || !is_string($entry['id'] ?? null) || isset($index['entries'][$entry['id']])) {
                    continue;
                }
                $index['entries'][$entry['id']] = ['node' => $entry, 'list' => (string) $list];
                $ids[] = $entry['id'];
            }
            $index['lists'][(string) $list] = $ids;
        }

        return $index;
    }
}
