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

use DBmysql;
use Document;
use Glpi\Form\AccessControl\FormAccessControlManager;
use Glpi\Form\AccessControl\FormAccessParameters;
use Glpi\Form\Form;
use KnowbaseItem;
use Psr\SimpleCache\CacheInterface;
use SavedSearch;
use Session;
use Throwable;
use Ticket;

/**
 * Targets of GLPI for links (see LinkTargets for their addresses): the choices of the editor, the
 * names of the objects for export and import, and whether the logged-in user may open a target
 * (the menu leaves out own links to forms, articles and documents the user cannot open, see
 * MenuRenderer::render()).
 *
 * Tables are named directly (they are the same in GLPI 11 and 12); lists are limited to
 * MAX_ITEMS entries per kind.
 *
 * @phpstan-type Choice array{url: string, name: string, group: string}
 * @phpstan-type Category array{id: int, name: string, request: bool, incident: bool}
 */
final class TargetCatalog
{
    /** How long the answer of canOpen() stays in GLPI's cache (seconds). */
    private const CACHE_SECONDS = 60;

    /** Part of the cache key of canOpen(), changed by reset(). */
    private static string $generation = '';

    public const MAX_ITEMS = 1000;

    /** Tables of the objects a target refers to ("category": ITIL category of a new ticket). */
    public const TABLES = [
        'form'     => 'glpi_forms_forms',
        'kb'       => 'glpi_knowbaseitems',
        'document' => 'glpi_documents',
        'category' => 'glpi_itilcategories',
    ];

    /** @var array<string, bool> result of canOpen() per address, for this request */
    private static array $can_open = [];

    /**
     * Choices of the editor for a layout of this interface: forms, articles of the knowledge base
     * (simplified interface: only those of the FAQ, the only ones it shows), documents with a file
     * and – standard interface only – the types and ITIL categories of a new ticket.
     *
     * @return array{form: list<Choice>, kb: list<Choice>, document: list<Choice>, ticket: array{types: list<array{value: int, name: string}>, categories: list<Category>}}
     */
    public static function choices(string $interface): array
    {
        return [
            'form'     => self::forms(),
            'kb'       => self::articles($interface === 'helpdesk'),
            'document' => self::documents(),
            'ticket'   => $interface === 'helpdesk' ? ['types' => [], 'categories' => []] : [
                'types' => [
                    ['value' => 1, 'name' => __('Incident')],
                    ['value' => 2, 'name' => __('Request')],
                ],
                'categories' => self::categories(),
            ],
        ];
    }

    /**
     * Names of objects of a kind ("form", "kb", "document", "category"): id => name (categories:
     * their complete name, e.g. "Hardware > Printer"). With $names, also the objects with one of
     * these names (import: an object of the other installation found here by its name).
     *
     * @param list<int>    $ids
     * @param list<string> $names
     *
     * @return array<int, string>
     */
    public static function names(string $kind, array $ids, array $names = []): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $table = self::TABLES[$kind] ?? null;
        if ($table === null || ($ids === [] && $names === []) || !$DB->tableExists($table)) {
            return [];
        }
        $field = $kind === 'category' ? 'completename' : 'name';
        $where = [];
        if ($ids !== []) {
            $where[] = ['id' => $ids];
        }
        if ($names !== []) {
            $where[] = [$field => $names];
        }
        $result = [];
        foreach ($DB->request(['SELECT' => ['id', $field], 'FROM' => $table, 'WHERE' => ['OR' => $where], 'ORDER' => 'id']) as $row) {
            $row = Cast::array($row);
            $result[Cast::int($row['id'] ?? 0)] = Cast::string($row[$field] ?? '');
        }

        return $result;
    }

    /**
     * Whether the logged-in user may open the address of an own link (or the other page of an
     * entry of GLPI): saved searches only if they exist and the user may see them (public, or the
     * user's own private one), forms only if active and allowed for the user (GLPI's access policies),
     * articles and documents only if the user may see them, a new ticket only with the right to
     * create tickets. Any other address: true (pages of GLPI check their rights themselves).
     */
    public static function canOpen(string $url): bool
    {
        $target = LinkTargets::parse($url);
        if ($target === null) {
            return true;
        }

        if (array_key_exists($url, self::$can_open)) {
            return self::$can_open[$url];
        }
        // Also kept for a minute in GLPI's cache: the links are checked on every page. The key holds
        // the user, the profile and the active entities, so the answer fits the session; a change of
        // the rights or of the object shows after at most a minute.
        $cache = ($GLOBALS['GLPI_CACHE'] ?? null) instanceof CacheInterface ? $GLOBALS['GLPI_CACHE'] : null;
        $key = 'menumanager_canopen_' . md5(implode('|', [
            Cast::string(Session::getLoginUserID()),
            Cast::string(Cast::array($_SESSION['glpiactiveprofile'] ?? null)['id'] ?? ''),
            implode(',', array_map(Cast::string(...), Cast::array($_SESSION['glpiactiveentities'] ?? null))),
            $url,
            self::$generation,
        ]));
        try {
            $cached = $cache?->get($key);
        } catch (Throwable) {
            $cached = null;
        }
        if (is_bool($cached)) {
            return self::$can_open[$url] = $cached;
        }
        $result = self::check($target);
        try {
            $cache?->set($key, $result, self::CACHE_SECONDS);
        } catch (Throwable) {
            // Without the cache it is only slower
        }

        return self::$can_open[$url] = $result;
    }

    /** Forgets the results of canOpen() (tests, change of the session). */
    public static function reset(): void
    {
        self::$can_open = [];
        // Answers kept in GLPI's cache are not used either (another part of their key)
        self::$generation = bin2hex(random_bytes(4));
    }

    /**
     * @param array{kind: string, id: int, type?: int, category?: int} $target
     */
    private static function check(array $target): bool
    {
        try {
            switch ($target['kind']) {
                case 'form':
                    $form = Form::getById($target['id']);
                    if (!$form instanceof Form || $form->isDeleted() || !$form->isActive()) {
                        return false;
                    }
                    if (Session::haveRight(Form::$rightname, READ)) {
                        return true;
                    }

                    return FormAccessControlManager::getInstance()->canAnswerForm(
                        $form,
                        new FormAccessParameters(session_info: Session::getCurrentSessionInfo()),
                    );
                case 'kb':
                    $article = new KnowbaseItem();

                    return $article->getFromDB($target['id']) && $article->canViewItem();
                case 'document':
                    $document = new Document();

                    return $document->getFromDB($target['id'])
                        && !$document->isDeleted()
                        && Cast::string($document->fields['filename'] ?? '') !== ''
                        && $document->canViewFile();
                case 'ticket':
                    return Session::haveRight(Ticket::$rightname, CREATE) == true;
                case 'search':
                    // Deleted, or private to another user: GLPI would only show an error page
                    $search = new SavedSearch();

                    return $search->getFromDB($target['id']) && $search->canViewItem();
            }
        } catch (Throwable) {
            // E.g. a class missing in this GLPI: rather no menu entry than a broken page
            return false;
        }

        return true;
    }

    /**
     * Forms (not deleted, no drafts), grouped by category; inactive ones marked. With the right to
     * read forms, all forms of the active entities; without it only the active forms the user may
     * answer (GLPI's access policies, as in check()).
     *
     * @return list<Choice>
     */
    private static function forms(): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $table = self::TABLES['form'];
        if (!$DB->tableExists($table)) {
            return [];
        }
        // Without the right to read forms, each form is checked against its access policies
        $check_access = !Session::haveRight(Form::$rightname, READ);
        $choices = [];
        $rows = $DB->request([
            'SELECT'    => [$table . '.id', $table . '.name', $table . '.is_active', 'glpi_forms_categories.completename AS category'],
            'FROM'      => $table,
            'LEFT JOIN' => ['glpi_forms_categories' => ['ON' => [$table => 'forms_categories_id', 'glpi_forms_categories' => 'id']]],
            'WHERE'     => [$table . '.is_deleted' => 0, $table . '.is_draft' => 0] + getEntitiesRestrictCriteria($table, '', '', true),
            'LIMIT'     => self::MAX_ITEMS,
        ]);
        foreach ($rows as $row) {
            $row  = Cast::array($row);
            $name = Cast::string($row['name'] ?? '');
            if ($check_access && !self::check(['kind' => 'form', 'id' => Cast::int($row['id'] ?? 0)])) {
                continue;
            }
            $choices[] = [
                'url'   => LinkTargets::url('form', Cast::int($row['id'] ?? 0)),
                'name'  => Cast::bool($row['is_active'] ?? false) ? $name : sprintf(__('%s (inactive)', 'menumanager'), $name),
                'group' => Cast::string($row['category'] ?? ''),
            ];
        }

        return self::sorted($choices);
    }

    /**
     * Articles of the knowledge base (simplified interface: only FAQ articles), grouped into FAQ
     * and other articles. Only the articles the logged-in user may see: GLPI's own visibility rules
     * of the knowledge base (author, users, groups, profiles and entities the article is published
     * for; users without the right to read the knowledge base: FAQ articles only). Users who may
     * change the shared layouts get all of them: they arrange menus for other profiles, whose
     * articles (e.g. FAQ articles published only for the simplified interface) they must be able to
     * choose; the menu shows such a link only to users who may open the article (see canOpen()).
     *
     * @return list<Choice>
     */
    private static function articles(bool $faq_only): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $table = self::TABLES['kb'];
        // GLPI's criteria: joins of the tables saying for whom an article is published, and the
        // conditions matching the logged-in user
        $visibility = Rights::canUpdate() ? [] : KnowbaseItem::getVisibilityCriteria();
        $where = [];
        if (Cast::array($visibility['WHERE'] ?? null) !== []) {
            $where[] = Cast::array($visibility['WHERE']);
        }
        if ($faq_only) {
            $where[] = [$table . '.is_faq' => 1];
        }
        $request = [
            'SELECT'    => [$table . '.id', $table . '.name', $table . '.is_faq'],
            // An article published for several of the user's groups or profiles is joined more than once
            'DISTINCT'  => true,
            'FROM'      => $table,
            'LIMIT'     => self::MAX_ITEMS,
        ];
        // (joins and conditions only where there are any: empty ones would give invalid SQL)
        if (Cast::array($visibility['LEFT JOIN'] ?? null) !== []) {
            $request['LEFT JOIN'] = Cast::array($visibility['LEFT JOIN']);
        }
        if ($where !== []) {
            $request['WHERE'] = $where;
        }
        $choices = [];
        $rows = $DB->request($request);
        foreach ($rows as $row) {
            $row = Cast::array($row);
            $choices[] = [
                'url'   => LinkTargets::url('kb', Cast::int($row['id'] ?? 0), $faq_only ? 'helpdesk' : 'central'),
                'name'  => Cast::string($row['name'] ?? ''),
                'group' => Cast::bool($row['is_faq'] ?? false) ? __('FAQ') : __('Knowledge base'),
            ];
        }

        return self::sorted($choices);
    }

    /**
     * Documents with a file (not deleted, not only a link), grouped by their category. Only those the
     * logged-in user may open as such (see Document::canViewFile()): with the right to read
     * documents, those of the active entities; always the user's own documents (added by the user).
     *
     * @return list<Choice>
     */
    private static function documents(): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $table = self::TABLES['document'];
        // Who may open which document: the own ones always, the others of the active entities only
        // with the right to read documents
        $allowed = [[$table . '.users_id' => Cast::int(Session::getLoginUserID())]];
        if (Session::haveRight(Document::$rightname, READ)) {
            $allowed[] = getEntitiesRestrictCriteria($table, '', '', true);
        }
        $choices = [];
        $rows = $DB->request([
            'SELECT'    => [$table . '.id', $table . '.name', $table . '.filename', 'glpi_documentcategories.completename AS category'],
            'FROM'      => $table,
            'LEFT JOIN' => ['glpi_documentcategories' => ['ON' => [$table => 'documentcategories_id', 'glpi_documentcategories' => 'id']]],
            'WHERE'     => [$table . '.is_deleted' => 0, ['NOT' => [$table . '.filename' => '']], ['OR' => $allowed]],
            'LIMIT'     => self::MAX_ITEMS,
        ]);
        foreach ($rows as $row) {
            $row  = Cast::array($row);
            $name = Cast::string($row['name'] ?? '');
            $file = Cast::string($row['filename'] ?? '');
            $choices[] = [
                'url'   => LinkTargets::url('document', Cast::int($row['id'] ?? 0)),
                // The file name helps to tell documents with the same name apart
                'name'  => $file !== '' && $file !== $name ? $name . ' (' . $file . ')' : $name,
                'group' => Cast::string($row['category'] ?? ''),
            ];
        }

        return self::sorted($choices);
    }

    /**
     * ITIL categories for new tickets, with the ticket types they allow.
     *
     * @return list<Category>
     */
    private static function categories(): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $table = self::TABLES['category'];
        $categories = [];
        $rows = $DB->request([
            'SELECT' => ['id', 'completename', 'is_request', 'is_incident'],
            'FROM'   => $table,
            'WHERE'  => ['OR' => ['is_request' => 1, 'is_incident' => 1]] + getEntitiesRestrictCriteria($table, '', '', true),
            'ORDER'  => 'completename',
            'LIMIT'  => self::MAX_ITEMS,
        ]);
        foreach ($rows as $row) {
            $row = Cast::array($row);
            $categories[] = [
                'id'       => Cast::int($row['id'] ?? 0),
                'name'     => Cast::string($row['completename'] ?? ''),
                'request'  => Cast::bool($row['is_request'] ?? false),
                'incident' => Cast::bool($row['is_incident'] ?? false),
            ];
        }

        return $categories;
    }

    /**
     * Sorted by group, then name (case-insensitive).
     *
     * @param list<Choice> $choices
     *
     * @return list<Choice>
     */
    private static function sorted(array $choices): array
    {
        usort($choices, static fn(array $a, array $b): int => [mb_strtolower($a['group']), mb_strtolower($a['name'])] <=> [mb_strtolower($b['group']), mb_strtolower($b['name'])]);

        return $choices;
    }
}
