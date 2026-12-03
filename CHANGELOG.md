# Changelog

## 0.9.2

- Japanese: full-width brackets （…） instead of half-width ones with spaces, as usual in Japanese texts.
- Editor: "Undo" and "Redo" stay side by side when the row of tools wraps (longer labels, e.g. in Russian).

## 0.9.1

- Translations: French (`fr_FR`, `fr_BE`, `fr_CA`), Spanish (`es_ES` and the Latin American variants `es_419`,
  `es_MX`, `es_AR`, `es_CO`, `es_CL`, `es_EC`, `es_VE`, one neutral text), Portuguese (`pt_BR`, `pt_PT`), Italian,
  Polish, Russian and Japanese – the languages of the plugin PDF2Text.
- Hardening found by code scanning: the quick search skips links with the schemes `javascript:`, `data:` and
  `vbscript:`; the text editor inserts only images of the plugin's own image store.
- `menumanager.xml` declares the git source (`<gitupdate>`) for the plugin Git Plugin Installer.
- UI test: the editor page is rendered in English whatever language the test user has set.

## 0.9.0

- First version: editor for the main menu of GLPI (standard and simplified interface) in
  Setup > Menu Manager.
- Reorder sections and entries by drag and drop or with arrow buttons, move entries into other
  sections, rename them (for all languages and per language), change icons, hide them.
- Links can be dragged from GLPI's menu (or another tab, the bookmarks) onto a section of the
  editor: entries of the menu are moved there, other links become own links.
- Entries of GLPI moved into another section can be taken out of it again (back to their section).
- Settings of the editor per user: Enter in the dialog only applies (default) or applies and saves; number
  of versions kept per layout (for all layouts, with the right "Update"). Where a new section goes
  is chosen in its dialog (at the top, after a section, at the end; the last choice remembered).
- The editor opens the layout that applies to the user (marked "applies to you" in the choice).
- Hint in the editor when the edited layout does not apply to oneself (own menu, or own layout
  of the profile).
- Own sections and own links (pages of GLPI or other websites), opened in the same tab, in a new tab
  or embedded in GLPI (iframe, other websites only, with a hint if the website forbids it; the help
  has a checklist for embedded websites that stay empty).
- Entries of GLPI can open another page of GLPI (e.g. a saved search or a filtered list) and open
  in a new tab; they stay highlighted, with their breadcrumbs and buttons.
- Saved searches of GLPI to choose as the target of links and entries (public ones, in the own
  menu also the private ones of the user).
- Number of results of a saved search next to its menu entry (per user, loaded after the page,
  cached for a minute).
- Star "Add to my favorites" next to the breadcrumbs: adds the current page with its filters and
  the icon of its menu entry to the favorites of the user, or removes it. The favorites are stored
  apart from the menus and shown at the top of the menu that applies (no copy of it); they are
  edited in the editor under "My favorites".
- Preview in the editor: the menu as a profile sees it, with unsaved changes (also own sections
  without entries yet, marked as empty); sections of the extra menu in a second column on its side; both menus with their appearance (logo, colours,
  background image, font size, "Find menu", "Collapse menu").
- German name: "Menü-Manager".
- Placeholders for the data of the user in links to other websites ({login}, {email}, {entity}, …),
  replaced when the link is opened.
- Page options "collapse the menu" and "hide the navigation" for entries opening a page of GLPI
  (only for that call; the user's menu setting is not changed).
- Icons chosen from GLPI's catalog of the Tabler icons, by category, without typing.
- Edit dialog: "Apply" or "Apply and save" (takes effect immediately), "Reset to GLPI default" for
  entries and sections of GLPI.
- Separators and headings inside sections; own sections, links and separators limited to profiles.
- Export and import between installations and GLPI versions: profiles and saved searches are checked
  by their names on import (changed to the ones found, else the entries are hidden).
- Versions with restore, rename and delete, also all at once (the newest 10 unnamed ones per
  layout, adjustable, named ones for good); export and import as a JSON file; take over the
  layout of another profile.
- Editor: search, collapsible sections, "New" for entries added since the last save.
- GLPI's menu search shows the menu as arranged by the layout.
- Embedded websites use the whole space next to the menu; links "Open in a new tab" and "Edit menu
  entry" (back to the website after saving) in a line above, which can be switched off per link.
- One layout for all profiles of an interface, optionally replaced by an own layout per profile.
- Targets chosen in GLPI for links: besides saved searches also forms, a new ticket with type and
  ITIL category, articles of the knowledge base and documents (download); hidden for users who may
  not open them; mapped by name on export and import.
- E-mail (`mailto:`) and phone (`tel:`) links, with placeholders in the subject and text of e-mails.
- Buttons at the address field: paste (adds `https://`, `mailto:` or `tel:` where missing), put
  `tel:` or `mailto:` in front, clear.
- Extra menu per user: sections marked "Show in the extra menu" in an own menu opposite GLPI's
  menu (wide screens); in narrow windows opened from the bottom by a button left of the user menu
  that looks like GLPI's menu button. Marking a section switches it on for the user. "Collapse
  menu" at the bottom folds it like GLPI's menu (remembered per user, animated like GLPI's menu);
  "Find menu" at its top. In narrow windows above the page (GLPI's top bar scrolls with the page).
  Personal setting to collapse and expand GLPI's menu and the
  extra menu together.
- The message that the Menu Manager entry cannot be hidden is shown as an error.
  With GLPI's menu on the right, the narrow header is mirrored (menu button right, user menu left,
  which then opens and slides in from the left, its submenus to the right).
- Settings in four tabs: Personal (only for the user), General (position of GLPI's menu, versions,
  reset; for all users), GLPI menu and Extra menu; the tab chosen last is opened again. The extra
  menu has its own logo, background colour and font size. On an own background colour, GLPI's logo is shown in the variant that fits it.
- "Find menu" can be hidden, separately in GLPI's menu and in the extra menu (for all users; the
  shortcut Ctrl+Alt+G still opens the menu search).
- "Collapse menu" can be hidden, separately in GLPI's menu and in the extra menu (for all users);
  with "Collapse and expand the menus together" the remaining button folds both.
- Background image for GLPI's menu and for the extra menu (PNG or JPEG, for all users), with an
  adjustable veil of the menu colour over it.
- The logo, background colour and background image of the extra menu can be "Like GLPI's menu"
  (the default, also for the font size); the image comes with the veil and text colour of GLPI's
  menu.
- Own sections, links and separators can also be limited to groups, to entities (with their
  sub-entities) and to a period ("Visible from … until …", with GLPI's date picker, in the date
  format and language chosen in GLPI); export and import find groups and entities again by their
  names.
- "Recently viewed": the last objects the user opened, as a section below the favorites (can be
  switched off per user).
- "Frequently visited": below the favorites a small grey group with up to 5 pages of the menu the
  user opens most, found automatically, each with a star that takes it into the favorites. Clicks counted per user only for this (column
  `frequent` of the preferences, halved every week, never in the usage statistics, seen by nobody
  else); personal setting (tab Personal, on by default) with "Forget". Free, for users with the
  right "Own menu".
- Usage statistics: clicks per menu entry for all users together, shown in the editor; can be
  switched off and reset.
- Versions are stored compressed (a full layout: about 21 KB → 4 KB); at most 30 unnamed versions
  per layout can be set. The settings show the space the Menu Manager takes in the database.
- Dialog: "Add translation" right behind the name, the names per language below it; two tabs,
  "General" and "More options" (with the number of its options in use).
- Extra menu folded: its logo is shown smaller, as in GLPI's folded menu (GLPI's logo as its "G",
  an own logo scaled down).
- The entry of the Menu Manager can be hidden; a symbol next to "Collapse menu" (GLPI's menu and
  extra menu) opens the editor, for users who may open it (also with only the right "Own menu").
- "Save" without changes saves nothing (no new version); the hint about unsaved changes at the
  top has its own button "Save".
- German: "angepasstes Layout" instead of "eigenes Layout" for the layout of a profile.
- The editor shows the layout chosen there in the menu (saved changes visible at once). If another
  layout applies to the user (own menu, layout of the own profile), it stays in the menu on all
  pages to try it out, with a hint at the top ("Back to my menu", "Menu Manager" linking to the editor; in the editor a
  warning that saved changes apply to all users of the layout at once); it ends
  with "Back to my menu", with opening the layout that applies, by itself when that layout
  applies anyway (e.g. after switching to that profile), or with the next login. The hint names
  the active menu ("The menu of the profile "Observer" is active").
- "Recently viewed" can be cleared in the settings (tab Personal); articles of the knowledge base
  (no main tab in GLPI) are recorded too.
- Help: FAQ about the right for normal users (only "Own menu").
- Extra menu folded: the sections open next to it in the colours of GLPI's flyouts.
- A link dropped on the editor (e.g. from the user menu) keeps its icon.
- Edit dialog: opens with the tab chosen last (for all sections and entries); "Reset to GLPI
  default" says what it did.
- Entries GLPI's menu does not have for the profile: marked "Not in GLPI's menu" with the reason,
  removable from the layout.
- Preview: the user's own profile first, with their favorites and recently viewed objects, the
  user menu and the symbol of the editor; it fits the window (only the entries of the menus
  scroll, the background image stays), the hint about the extra menu in its footer.
- "Reset to GLPI default" for a whole section of GLPI (and the user menu), in its header.
- User menu (top right) arranged like a section of the menu: section "User menu" at the top of the
  editor (new right "Change user menu"); part of the layout.
- Appearance of the user menu (settings, tab "User menu", before "Extra menu"): background colour,
  background image with veil and font size, each also "like GLPI's menu" and – with the extra menu
  switched on – "like the extra menu", for all users or only for oneself; shown in the preview. The
  settings dialog is wider, so its five tabs fit in one row; while the extra menu is off, its tab
  offers "Switch it on now" instead of its settings.
- Settings: the values of the space taken in bold, sizes with the decimal separator of the
  language; "Menu colour over the image" is now "Overlay on the image", with a clearer hint; the
  preview of a background image shows where it is stored (tooltip), a click on it chooses another.
- Help: an opened chapter scrolls gently to the top of the panel instead of jumping.
- Background images stored with their extension (bg-image.png / bg-image.jpg); older files without
  one are renamed when first used.
- Logos and background images with more than 50 million pixels (or more than PHP's memory allows)
  are refused with the reason before they are decoded: a small file with a huge image could end the
  request with a "memory exhausted" error.
- Names with invalid UTF-8 (e.g. of a favorite sent by a script) are cleaned instead of causing a
  server error; names cut at the length limit no longer end with a space. Favorites only accept
  pages of GLPI (no e-mail or phone links).
- Faster pages: cleaned layouts and the checks of link targets kept in GLPI's cache.
- Compare a saved version with the layout in the editor.
- Badges on coloured sections of the editor in colours that stand out from the background; the
  settings dialog wider (all tabs in one row), its row of tabs stays at the top while scrolling.
- Every link can get an own text colour (also sections and the user menu); the sections of the editor
  show the colours and background image of their menu; the dialog has a tab "Rights" between
  "General" and "More options".
- Required entries: own sections, links and separators of shared layouts that own menus always get.
- Keyboard shortcut per entry (Alt+Shift+key), start page per layout (opened after the login), button
  "Create" in the header, the star asks for the heading (group) of a new favorite.
- Quick search with Ctrl+K: menu entries, a ticket by its number, actions such as "Create ticket".
- Editor: badge "Plugin: <name>" at entries and sections of plugins, filter by plugin next to the
  search.
- Editor: filter by properties (button "Filter" next to the search): only the entries with all
  properties of "With these properties" and none of "Without these properties" (own link, hidden,
  start page, in the header, limited to profiles, Pro function, …, the same tests as the badges of
  the rows); combines with the search and the filter by plugin, kept in the browser.
- Editor: tidier toolbar of the menu on narrow screens (even gaps between the rows, the search over
  the whole width, controls of one height).
- Sub-pages of entries (buttons on their pages, e.g. "Setup" of a plugin) added as own links with one
  click; the quick search finds them too.
- Footer: a bar at the end of every page with own links, separators, headings and whole sections of
  the main menu (opening upwards); hidden, fixed at the bottom of the window (never covering GLPI),
  links aligned left, middle, right or spread; colour, background image, font size and height in the
  settings (tab "Footer").
- Uploaded logos, background images and imported layouts are checked for malicious code (PHP,
  JavaScript, HTML, PHAR, code in compressed PNG chunks, appended archives; ClamAV if installed).
- Support request in the settings (tab "Info"): problem, name and e-mail, the collected data shown
  read-only and sent only with consent; the support ID within 5 seconds.
- Help: question "Which versions of GLPI does the Menu Manager support?".
- Own links with a text instead of an address, shown in a dialog over the page.
- Dialog of sections and entries in four tabs: "General" (name, translations, icon, colour),
  "Target", "Display" and "Rights" (also the period and "required").
- Preview shows the footer; export and import adapt the links of the user menu and the footer too.
- Texts of own links formatted (bold, headings, lists, links – also to other texts: an own help).
- Sections shown in the user menu or the footer with switches in their dialog (tab "Display", also
  the period now); the button "Add a section of the menu" of the footer is gone.
- Sections of other plugins: button to deactivate the plugin (after a question).
- Editor: waiting message until the menu is drawn, error with "Reload the page" after 20 seconds.
- Settings dialog wide enough for all its tabs in one row.
- Text editor of own links: button "HTML" to edit the HTML code directly (cleaned when switching back).
- Rows of tabs (settings, dialog of an entry) with arrows left and right in narrow windows.
- Entries of the main menu can be dragged into the footer (entries of GLPI become own links there);
  dragging large open sections works again (the header is the picture under the pointer).
- A user menu longer than the window scrolls itself (its end was out of reach).
- Settings: tab "Footer" after "Extra menu".
- Narrow windows: the symbol of the editor at the bottom of the extra menu centred, as in GLPI's menu.
- Editor: entries of deactivated plugins are marked "Deactivated" instead of "Not in GLPI's menu".
- Firefox: sections can be dragged again (Firefox sends some drag events with the position in the
  page; they moved the section to the end and back).
- Editor: button "Back to the top"; entries of other plugins can deactivate their plugin too.
- A user menu or footer section stays open when a text opened from it is closed; texts of hidden
  own links open from other texts.
- Appearance of the menus per layout (all profiles, a profile, own menu) with "Own appearance for
  this layout"; without one a layout takes the appearance of the next level. Saved with the layout
  (versions, export with its images, take over, copy). Logos and images in an image store,
  uploaded when chosen. Position of GLPI's menu in the tab "GLPI menu".
- Rights reduced to "Read", "Update" and "Own menu": "Change design" and "Change user menu" are
  gone (the user menu and the appearance belong to the layout).
- Editor: settings next to the choice of the layout, "Select several" left of the title "Menu".
- Phones: the editor page no longer is wider than the screen (its toolbar went past the edge, so the
  page could be moved sideways); the gear stays next to the choice of the layout.
- Narrow windows: opening the extra menu closes GLPI's menu and the other way round (with the fixed
  top bar the open GLPI menu hid the extra menu).
- Edit dialog: the row of tabs stays at the top while its content scrolls; messages below it.
- Help "Appearance and settings" divided by the tabs of the settings; the "?" of a tab and messages
  open its section, which is put at the top (with room below near the end of the help).
- Footer: background colour, background image and font size also "like the user menu".
- Settings: with "Own appearance for this layout" off, the settings of the appearance are hidden.
- Edit dialog: a click on the icon opens the choice of icons (the button "Choose icon" is gone).
- Settings: switching the extra menu off while sections are marked for it asks first (names them;
  "Switch off" or "Cancel").
- Footer: a link dragged from GLPI's menu onto it becomes an own link there; the entry of GLPI stays
  in its section (it was moved out of it before). Hint of the empty footer says where to drag from.
- Header: a bar above GLPI's top bar, arranged like the footer (section "Header" above the user menu
  in the editor; own links, separators, sections of the menu opening downwards, fixed, alignment)
  that can also hold the breadcrumbs, the search and the user menu of GLPI's top bar (moved into
  it) and hide GLPI's top bar below (only with the user menu in it). Its appearance in the settings
  (tab "Header": colour, background image, font size, height); "Show in the header" in the dialog of
  a section; shown in the preview.
- Header and footer: links spread by default; the header stands between GLPI's menu and the extra
  menu, an option puts it over the whole width (both menus then start below it); the footer has
  the same option (both menus then end above it).
- Header: GLPI's top bar goes by itself once all its parts are in the header; the links of the page
  ("Add", "Templates", the star of the favorites) move along and stay reachable. With a header it is
  never shown empty, at any width of the window.
- Header: the button "Create" (+) stays right of the search when that is moved; the search field and
  the user menu are lower and fit a low header; option: the search field opens with a click on the
  magnifier.
- Height of the header and the footer: at most 64 px; a value out of range is adjusted in the field,
  with a message (it was changed silently by the server before).
- "Copy to …": tick boxes choose what is copied (main menu, user menu, header, footer, appearance);
  the rest stays as it is in the target.
- Versions, export and import of the layout chosen moved to the top, below the sentence about the
  layout; the list of versions names the profile.
- One menu "Export / Import" at the top for all files, in two groups with a heading each ("Only the
  layout chosen above", "All layouts and settings"), every entry with a line saying what it does;
  "with own menus" is an entry of its own instead of a checkbox (before: export and import of one
  layout at the top, of all layouts next to "Save").
- Top of the editor tidied: "Templates …", "Export / Import" and "Help" in the row of "Layout for",
  after "Reset", the row below holds only the versions; in windows narrower than 768 px the buttons
  stand below the choice of the layout, from 992 px on with their names.
- Edit dialog: the name of the section or entry edited follows the title in brackets, not bold
  ("Edit entry (Computers)").
- "Add section" always opens its dialog on the tab "General" with the cursor in the name field,
  not on the tab chosen last (editing keeps the tab chosen last).
- The button "Help" of the editor's tools is framed like "Add section" and follows it at the end
  of the row.
- "Export all layouts" / "Import all layouts" (menu "Export / Import"): all layouts in one file, to carry them
  to another installation, with the settings of the plugin and on request the own menus, personal
  settings and favorites of the users; profiles and users found by id and name, with several of the
  same name the user decides (nothing is guessed); the
  question before the import names what is replaced and left out.
- Header and footer are not printed; the header stays one row in narrow windows; the date comes first
  in the list of versions; a hint in the editor when the window is too narrow for the extra menu.
- "Copy to": the note about the versions only with versions, the word opens their chapter of the help.
- Button "Copy to …" at the top, between the settings and the button that resets the layout.
- Resetting the user menu also takes the sections shown in it back to the main menu (the preview kept
  showing them). The button that deletes or resets the layout moved next to the choice of the layout.
- Preview: the footer is in view again (the menus pushed it out of the dialog).
- The questions before an import ask for a backup of the database and the image folder.
- Names of the buttons of plugins: "&lt;" no longer comes back as "<" (found by the fuzz test).
- Synchronisation between installations: one source, the others fetch its layouts and settings with
  a shared key, automatically or with "Fetch now" (which, like saving the settings, also saves what
  is in its fields); option for self-signed certificates.
- Preview: the captions of the header and the footer name their height.
- Hint about hiding at the top of the editor: "Do not show again" (per user).
- Menus hiding at the edge: GLPI's menu, the extra menu, header and footer show only a thin strip and
  slide out with the mouse (personal setting; over the page or pushing it aside; 2, 4 or 8 px), gliding
  in; a menu on the right also opens from the scrollbar of the page.
- Extra menu: the width of the window from which it is a column is a personal setting (default 1400 px).
- Synchronisation: option to delete layouts deleted at the source. Editor: warning about stored logos
  with a coloured background on a background image.
- An own logo in a menu with a background image must have a transparent background, also if the image
  is chosen after the logo.
- Messages about a field stand right below it, not at the top of the dialog; a click on the preview of
  an own logo chooses another file, like the background image.
- Pencil at the user menu, the header and the footer: opens the settings on the tab of their
  appearance. "Light (GLPI)" as the name of the default colour of the user menu and the header.
- Header: option "Icon only" for own links with an icon and sections of the menu (button in their
  row): the name is hidden, shown as tooltip and still read by screen readers.
- Export, import and synchronisation with different rights and profiles: other users' own menus,
  favorites and settings only with the right to reset everything; profiles matched only within the
  same interface; users in the trash or apparently different persons skipped; private searches
  matched with their owner; unknown logins of user limits named; files without names: limited entries
  hidden; entries hidden for missing profiles marked, showing them again asks first; single import of
  the other interface refused; a new own menu and its export only show what the user sees; the
  synchronisation imports again after profiles change here.
- Multiple selection: "Set properties…" sets how the chosen entries open, their profiles, groups
  and period (Pro), mark and text colour, or removes their keyboard shortcuts – each only where the
  dialog of the entry allows it; a message counts changed and skipped entries (with the reason).
- Editor: "Multiple selection" is a tick box with its name; the red button that deletes or resets the
  layout carries its name in wide windows; "Help" in the toolbar of the menu opens "Arranging the
  menu"; a button "Help" after "Import" (as large as it) opens the chapter about versions, export and import; the headings of the
  sections of the help are larger; "Default icon" turns into "Undo" (back to the icon before).
- Help: an expired entry disappears from the menu but stays in the editor.
- "Compare": versions are completed like the layout in the editor (the user menu showed 11 changes
  after every save).
- Header: the user menu in its left half opens to the right of its button, slides in from the left,
  with its little arrow on the left; its submenus (profile, entity) open to the right.
- Settings: new tab "Expert" (before "Info", always the last tab) with "Own CSS" for 35 parts of the menus (what it changes first,
  the class in brackets): the rules of GLPI and of the Menu Manager that apply now, read-only, and
  own declarations that show on the page at once and are saved with the appearance of the layout;
  only for administrators (layouts and GLPI's configuration), cleaned strictly on the server.
  Edited in GLPI's coloured code editor (Monaco), the plain text field on touch screens. Help: "Tips for
  own CSS" (finding properties, GLPI's colour variables, "!important", rem, images, trying safely). "Remove all own CSS"
  empties all parts at once. The last chosen part and view are remembered in the browser (also after
  reloading the page). Declarations of the shown rules with a CSS variable that is not usable in own CSS
  (not defined for that part, or an image with a relative address such as GLPI's logo) are taken as a
  comment, so they cannot break the part.
- Phones: a header longer than the window made the page wider than the screen (its list could not
  shrink, and the hidden name of a link with "icon only" was placed on the page as a whole) – the page
  could be moved sideways, dialogs and the extra menu opened out of view. The header now scrolls in itself.
- "Only for / Not for these users": the field and its hint say plainly that the whole login is needed
  (a part matches nobody) and that typing a part suggests users.
- Image store: uploaded images get readable names, `<kind>-<file name>.png|jpg` (kind `logo`,
  `background` or `text`), instead of the SHA-1 of their content; the same content keeps one file,
  another image with a taken name is numbered. Older names stay valid. Images imported under a name
  taken here are renamed, and their references in the layout are changed with them.
- Help: stars "Was this helpful?" also below every section (in chapters with sections those of the
  chapter rate its introduction). The feedback receiver of developer-labs.com sends a comment to the
  support address if the mail server refuses it for the feedback address; the plugin says whether
  the comment was sent.
- Feedback of a rating: points to tick (several at once, e.g. "Hard to understand", "Too long",
  "Does not work"), the comment optional – one of both is needed. The e-mail names the part of the
  help by its title and key.
- Parts of the editor and its dialogs that appear or go away (the bar of "Multiple selection",
  options that depend on others, messages, previews of images, …) glide in and out gently instead
  of popping up (at once where the system asks for less motion).
- "Compare": a spinner on the button while the version loads.
- Own links to other websites, e-mail and phone links: option "Show QR code" (tab "Target", with a
  preview). On desktop computers a small QR code button next to the link shows the code of the
  address with "Copy" and "Open here", so the link can be opened on a phone; the link itself opens
  as before.
- "Hide the navigation" (page option) hides the own header too, not only GLPI's top bar.
- New page option "Hide the menus": GLPI's menu and the extra menu are hidden on the page opened
  from the entry and slide out when the mouse reaches the edge of the window – like the personal
  setting "Hide menus at the edge of the window", but only for this page (also for embedded
  websites). Badge "Menus hidden" in the editor. Either "Collapse the menus" (renamed) or "Hide the
  menus", not both; "Hide the navigation" first. While a menu is out, frames on the page (an embedded
  website) take no mouse, so the menu slides back when the mouse moves on into the website.
- Menus hiding at the edge: GLPI's thin line next to a menu is no longer shown, neither in its strip
  nor beside the menu that slid out (it showed as a light line; the shadow sets the menu off); tooltips of a menu's entries go with the menu (one stayed over an embedded
  website); a footer hiding at the edge left a light band of its full height above its strip (a rule
  of menumanager.css won) – fixed.
- Links to other websites, e-mail and phone links show their real address on hover (e.g. "tel:…")
  instead of the redirect of the plugin; only links with placeholders keep the redirect.
- Links added by the plugin are no longer underlined on hover, as GLPI's links.
- The first day of the trial of the Pro functions is kept in GLPI's configuration and in a file in
  GLPI's data folder of the plugin (hidden file .trial.json); the earlier day counts.
- Background images and stylesheets of the menus are kept by the browser again: PHP's session sent
  "no-store" along with their "keep for a year" (the background image was fetched again on every
  page and showed late); readable image names carry their file's version in the address, and the
  background images of GLPI's menu and the extra menu are preloaded at the start of the page.
- Pro functions (part of the plugin, unlocked by a licence key): synchronisation, usage statistics
  and "Hide unused entries", limits by groups, entities, a right and single users, "Visible from …
  until …", "Required in own menus", "Copy to …", comparing and naming versions, the own header
  (as a whole: its links, sections, parts of GLPI's top bar, options and appearance), the extra menu
  (marking sections for it, its appearance), more than 5 versions per layout (up to 30), embedded
  websites, QR codes, own logos, background images, own CSS, the start page after the login, the
  number of results of saved searches, support requests. They are marked with a badge "PRO"
  with a crown after the "?" – red during the 30-day trial and after it, green once unlocked; the
  same badge follows the heading of each section of the help about a Pro function – and
  Pro buttons with a small crown at their corner; a click shows a note on the state, a few other Pro
  functions, "See all Pro functions" and "Enter licence key" (not in notes inside dialogs: it opened
  the settings behind the open dialogs, which then could not be closed). New button "Pro" between "Import" and
  "Help" with the note for all Pro functions; the days left at the top of the editor. After the trial
  without a licence nothing is deleted: the Pro settings are kept and shown locked, what was made
  with them keeps working in the menu; the server keeps them as stored when layouts are saved,
  imported or restored (a link newly set to embedded opens in a new tab, an own logo, start page or
  number of results stays as stored and no new one is taken), refuses "Copy to …", "Compare" and
  naming versions, stops the synchronisation and the counting of clicks. An existing header and the
  sections marked for the extra menu stay as stored and keep working, but cannot be changed (in the
  editor the header is read-only and refuses dragging, "Show in the header", "Show in the extra
  menu" and the tabs Header and Extra menu of the settings are locked). At most 5 unnamed versions
  are kept per layout (the setting stays and applies again once unlocked; a higher one cannot be
  saved). There is no free licence (also not for small installations); the Pro functions can be
  tried for 30 days.
- Licence key of the Pro functions (settings, tab Info, block "Pro functions", for administrators):
  state, fields "Licensee" and "Licence key" with "Unlock" and "Remove licence". A key is bound to
  the name of the licensee ("name + key"; case and extra spaces in the name do not matter, a wrong
  name has its own message) and is not bound to the installation. Keys look like product keys (five
  blocks of five characters without 0, 1, I and O, e.g. K7Q2M-9XH4T-…), hold the last valid day, the
  number of users and a reserve for a later use (not checked) with checksums over these and the name
  (format 5: no serial number, a checksum of the key of 62 bits; keys of earlier formats are refused), and are checked offline; input of the key ignores case, spaces and hyphens. Keys are made only by Developer Labs
  (on its website after an order): the plugin only checks them (src/LicenceKey.php, plain PHP
  without dependencies) and has no generator. The tab Info shows the licensee, the users set up and
  the users of the licence – in red, with a hint at the top of the editor, when the licence needs an
  upgrade; support requests carry the licensee and both numbers.
- A bought licence is taken over automatically: "See all Pro functions" of an administrator who may enter licences
  passes the address of this GLPI and a one-time token (valid for 30 days) to the website of Developer Labs; after the
  payment the browser comes back to the new page /plugins/menumanager/licence/return, which asks before taking over
  the licence ("Take over") – the GLPI server need not be reachable from the internet. If it cannot take it over, the
  page shows licensee and key for entering them by hand.
- Support requests (tab Info) only with a paid unlocking of the Pro functions, also not during the trial; without it the button
  says so and links the issues on GitHub for real bugs. GLPI's instance ID is sent with the request
  (and shown in the tab Info as information).
- Help: "Nothing happens with "Open here" or a click on an e-mail or phone link" – such links need
  an e-mail program or a phone app set up in the operating system.
- Help: chapter "Pro functions" with which functions are Pro, the trial, what happens after it, how
  to enter the licence key, support.
- Crowns at Pro buttons in a group of buttons (versions: "Compare", "Rename") lie above the borders
  of the neighbouring buttons (they were drawn across them).
- Embedded websites: the frame is named with aria-label instead of title (a title showed as a tooltip
  that stayed over the website after a menu at the edge slid back).
- Tab "Info": the logo at the top; after the version of the Menu Manager "(the original by Developer
  Labs LLC)" with a link to its website; the languages after the license, with a free request for
  another language on the contact page of Developer Labs, with the GLPI data of the user (name,
  e-mail address, language) or without. New file NOTICE with
  additional terms under section 7 of the GPLv3 (keep this attribution, mark modified versions,
  no rights to the names and logos of Developer Labs).
- Settings (narrow windows): the arrows beside the row of tabs move the row by one tab instead of
  choosing the next tab, so the last tabs are reached quickly.
- Embedded websites fill the window without the page scrolling (a footer below them is counted, the
  part of a footer hiding at the edge moved out of the window is cut off).
- "Edit menu entry" above an embedded website opens the dialog of the entry also when the link is in
  the header, the footer or the user menu (before: only in a section), and returns there after saving.
- Settings, tab "Info": the languages the plugin is translated into and a link to the license (GPL v3;
  for German users also the unofficial translation); the button "Send a support request" filled, as
  the outlined one in a light main colour (e.g. yellow) was hard to read.
- Dialogs: hints below a row of choices ("Choose in GLPI"), colour and date fields, the text editor
  or another hint keep the same gap as below an address field.
- The "?" of a switch stands on the line of its label (e.g. "Count clicks on the menu entries").
- Text links: option "Without title" for the dialog (follows "icon only" until it is set); hint
  "select the text or the image"; a click selects an image in the text editor.
- Help: a "?" next to every option that needs explaining (edit dialog, settings, header, footer,
  smaller dialogs), each opening its own new section of the help; messages link to these sections.
- Formatted texts of own links can contain images (button, paste or drop; stored in the plugin's
  image store, exported, synchronised and kept by versions and backups).
- The buttons "Settings", "Copy to …", "Collapse all", "Hide unused entries …" and "Help" carry
  their name in wide windows (from 992 px), not only an icon.
- Settings: the widths of the extra menu listed widest first (1600 px at the top; 1400 px stays the default).
- "Icon only" also for the breadcrumbs and the user menu in the header (only the picture or
  initials stay, profile and entity as tooltip) and for own links and sections in the footer.
- Review fixes: "Reset everything" stops if the backup cannot be written (the one before kept as
  backup-previous.json); restoring rolls back tables, configuration and rights together; names from
  imported files escaped in messages; layouts with words like "Betriebssystem(e)" no longer refused;
  synchronisation follows no redirect, needs keys of 32 characters, uses GLPI's proxy login, never
  takes over own menus or personal data, mirrors an empty source and imports again after a reset or
  restore (whose automatic action comes back); unknown ids in imported files count as not found;
  required sections no longer double entries; imported images checked like uploads; a purged profile
  is removed from the limits of other layouts; "Copy to" drops header/footer links to missing
  sections; the cleaned-layout cache notices changes of all cleaning code.
- Review fixes on the pages: GLPI's horizontal layout keeps its menu; hidden entries no longer show
  in the quick search, in copies of sections or in the data sent with the page; the editor lists only
  articles, documents and forms the user may open; the start page is checked like the menu; menus
  hiding at the edge and the folded extra menu work right-to-left; focus and Tab order fixed in the
  extra menu and the closed search; only clicks on entries shown to the user are counted, not on the
  breadcrumbs.
- Review fixes in the editor: undo after more than 100 steps no longer marks unsaved changes as
  saved; a dialog refused for its period changes nothing; dialogs give the focus back and keep the
  settings dialog working below them; Enter in a filter field no longer saves the page; older answers
  of uploads and comparisons no longer win; the bar of "Select several" and "Reset counts" are
  updated completely; "Reset everything" and the synchronisation show the reason of a failure at
  the right place.
- Editor: warning naming plugins whose menu hook still runs after the Menu Manager (they register
  it late), as their changes can override the layout.
- Preview: uses the whole width of the dialog – the menus at its edges, the user menu between them,
  header and footer from edge to edge.
- Editor: sections glide open and shut (like the menus hiding at the edge).
- Synchronisation: "New key" asks first when there is a key already (it would replace it).
- Restoring the backup says why it failed (no backup any more, unreadable file, error of the
  database with its message) instead of a general message.
- "Do not show again" at the hint about hiding: the hint came back on every reload (the template
  took the stored "hidden" for "not set"); now it stays hidden until "Reset everything" or a new
  installation.
- Extra menu: a section marked for it is always shown there, also if it is in the user menu, the
  header or the footer as well (it silently disappeared from the extra menu before, which stayed
  away altogether if that was its only section).
- Messages with a link "More in the help" to the chapter that explains them (toasts, errors in the
  dialogs and the settings, messages of the server after importing or restoring).
- Help: a chapter opened ends up exactly at the top (measured again after scrolling, while the
  chapter closed above may still be shrinking).
- Editor: select several entries (hide, show, move, delete at once), Alt+arrows move entries also
  into the next or previous section, dragging with a finger on touch screens, larger buttons there,
  page options of an entry as one badge.
- Undo and redo in the editor (buttons, Ctrl+Z / Ctrl+Y).
- Own sections, links and separators can be limited to users (only for / not for, by login) and to
  a right of GLPI with its level.
- Description (tooltip) and mark ("New", "Beta", … optionally until a day) of entries.
- Click statistics per profile, with the day of the last click; "Hide unused entries" hides every
  entry nobody clicked since a day.
- Editor: duplicate own links and separators, Ctrl+S saves, message when the search finds
  nothing (Escape clears it), focus kept on the same button after every change, moves announced for
  screen readers, icon grid with arrow keys, questions that delete focus "Cancel", a cancelled drag
  puts the item back, the bottom button names what it deletes; the preview ignores late answers of
  a profile chosen before. German wording: "Layout laden von", "Menüeintrag", "Darstellung ändern".
- Export of own menus names only what the user may see (no private saved searches of others, no
  forms/articles/documents the user may not open, no groups or entities).
- Links to deleted or not visible saved searches are no longer shown; "Recently viewed" checks the
  object itself and shows its current name.
- Appearance: versions never repeat (also after "Reset everything"), so browsers never show an old
  cached logo, image or stylesheet; personal files have the user in their address.
- Click statistics: no server error on two first clicks at once, at most 2,000 entries.
- Restoring the backup runs in a transaction (all or nothing).
- Faster pages: the row of the user's preferences is read once per request; AJAX requests skip the
  header work; the editor reads the choices of the layouts once.
- Own text colour for entries, own links and headings (dialog, tab "General").
- The title "Menu" of the editor stays on the line of the search field when the tools wrap on
  narrow screens.
- Settings: tab "Info" with the versions of the Menu Manager and of GLPI and the developer.
- Help: "Was this helpful?" with 1 to 5 stars below every chapter and every question of the FAQ.
  Below 5 stars a short comment (name and e-mail address optional) goes to developer-labs.com; every
  rating is stored per user and shown below the chapter.
- Tests: fuzz tests of the input cleaning and of every address of the plugin, code coverage of
  lines and branches in every test run.
- "Help" of the user menu opens in the same tab (default, as GLPI), a new tab, embedded in GLPI
  (iframe), in a dialog over the page or in a pop-up window.
- Questions that reset or remove (section, user menu, click counts, entries GLPI does not have)
  have the button "Reset" or "Remove" instead of "Delete"; the user menu has its own question.
- User menu: changes now show on wide screens too (GLPI puts the menu into the page twice, only the
  copy for narrow screens was arranged), and "About" is found in GLPI 11 as well.
- Settings: the space taken by logos and background images on the server.
- Own appearance per user (new right "Change design"): logo, colours, background image, font size,
  buttons – "Applies to: Only me" in the settings; its files are in the backup too.
- Menus shown next to the folded menu (GLPI's and the extra menu): in the colour of the menu by
  default, like GLPI or in an own colour.
- Sections of GLPI with neither entries nor a page of their own (e.g. "Plugins" without entries)
  are no longer listed as a single link.
- Extra menu folded: no section stays open (also when the page is loaded); unfolded, exactly the
  sections open before folding open again. The sections stay as the user left them when a page is
  loaded (remembered in the browser): the one opened last open, all closed if the user closed it. Period fields: "from"/"until" stay next to
  their fields in narrow windows; only an end: today is taken as the beginning. Messages of the
  dialog are scrolled into view; the field concerned is marked red, its tab shown, the cursor put
  in it – also in the settings (e.g. a refused logo or background image).
- Narrow windows: the buttons below the layout in tidy rows (Save over the whole width, the others
  side by side in equal widths, versions and Reset over the whole width).
- The button removing a layout is called just "Reset" (its tooltip and question say what it does).
- The help slides in also the first time it is opened.
- The arrow of "Collapse menu" in the extra menu stands after the text when the extra menu is on
  the right, as the mirror image of GLPI's button.
- Help: questions and answers marked with own symbols.
- Favorites: the name of the object of the page (e.g. the title of a ticket) is proposed as name.
- Help in the editor: side panel with chapters, translated; "?" in the dialogs opens the matching
  chapter.
- Position of the menu: left (GLPI) or right, for all users (wide windows, left-to-right languages).
- Automatic backup before uninstalling and before "Reset everything" (tables, settings, appearance
  with logo, rights of the profiles); after a new installation the editor offers to restore or
  discard it.
- "Copy to …": the saved layout replaces the layouts of other profiles of the same interface
  (several at once, their former state stays in their versions).
- Appearance of the menu for all users: GLPI's logo, no logo or an own PNG logo (checked: its edges
  must be transparent or have the background colour of the menu), own background colour (the text
  colour follows) and font size of the menu entries.
- "Reset everything" without uninstalling: all layouts, versions, own menus, favorites, settings
  and the appearance are removed after typing a confirmation word (rights to change the layouts
  and GLPI's configuration).
- Rights per profile (Administration > Profiles > Menu Manager): Read, Update and "Own menu".
  With "Own menu", users arrange a personal menu for themselves (My settings > My menu), which
  replaces the layout of their profile; profiles that may change the configuration get all
  rights on installation.
- New entries of GLPI and plugins appear automatically at the end of their section.
- Breadcrumbs and page buttons keep working for moved and hidden entries.
- The entry of the editor and the section holding it can never be hidden (the editor stays
  reachable).
- Own dialogs in the style of GLPI for questions, inputs and messages (no browser dialogs).
- Compatible with GLPI 11 and 12 (CSRF token only sent where GLPI 11 needs it).
- Translations: English (GB and US), German.
- Plugin logo (logo.png), catalog description `menumanager.xml` (English, German, French) and
  release script `tools/release.sh`.
- Tests (`tests/run.sh`), code style and static analysis (PHPStan level max) as in Teclib's plugin
  template.
- "Who sees it?" (Pro function) in the dialog of a section or entry of the main menu: whether a user
  sees it and every reason why not – hidden (also its section), limited to other profiles, groups,
  entities, users or a right, a period not begun or over, a target the user may not open, not in
  GLPI's menu of the profile, a section without a visible entry – with notes (e.g. shown in the
  footer, a page whose objects the user may not see) and the layout that applies to the user (as
  saved; own menu, profile, all profiles or GLPI's menu). For oneself, or – with GLPI's right to see
  the users – for another user, one of his profiles and entities. Checked on the server with the
  session of that user for a moment and the same functions as the menu (the limits now have one
  copy, `Layout::hiddenReasons()`).
  The users suggested while typing are an own list below the field (name and login, ↑ / ↓, Enter,
  Escape): a chosen user shows as "Name (login)", the login is sent, and the list does not open
  again until something is typed.
- "Clean up …" (Pro function, toolbar of the list): unused entries, periods that are over, limits to
  groups, entities, profiles or users that do not exist, targets that do not exist, own links to pages
  of GLPI that do not exist, the same page twice, empty own sections – each with direct actions
  (hide, remove the period or the values, edit, show in the list, delete) and "…: all" per kind; every
  fix is a change of the editor (undo, "Save").
- Versions: below the choice, who saved the chosen version and what it changed compared to the layout
  before it ("3 renamed, 1 added, 2 hidden"), counted when it is saved (new column `summary` of the
  versions; older versions show "–").
- Templates for typical menus (free): "Templates …" next to "Export" and "Start from a template"
  while nothing is saved – Service desk, Asset management, Tickets only, Administration and, for the
  simplified interface, Simple self-service. Built against GLPI's menu of the layout (unknown keys are
  left out), loaded into the editor without saving; sections and entries a template does not name are
  hidden, not deleted.
- Extra menu steadier when changing pages: its column is shown from the first paint of a page in
  its colour, width (folded too) and side – a stand-in drawn by panel.css until panel.js has built
  it – instead of an empty strip it blinked into on every page. panel.js builds it as soon as it
  runs (GLPI loads plugin scripts at the end of the page) instead of waiting for DOMContentLoaded,
  and the panel keeps its scroll position from page to page (browser tab).
- Pages no longer jump while they load: the symbol of the editor next to "Collapse menu" (GLPI's
  menu and the extra menu) has its room from the first paint, so the button stays where it is
  (it now stays centred, the symbol beside it); the page keeps the room of its scrollbar
  (`scrollbar-gutter: stable`), so it does not move sideways when it becomes long enough to
  scroll (dialogs and side panels of Bootstrap no longer add the scrollbar's width); and GLPI's
  top bar gets the height the header took on the last visit of the page (or of the last page)
  until the header is built, so the page does not move down or up when the header replaces the
  top bar or is put above it (vertical layout; a cookie keeps the heights of the last 16 pages,
  for wide and narrow windows).
- Menus no longer blink when changing pages (Chrome, Edge and other Chromium browsers from version
  126): GLPI's menu with its logo, the extra menu, the header and a fixed footer stay as they were
  on the last page until the new page has built its own (at most 2 s), instead of the entries of the
  extra menu, the header and the footer popping in a moment after the page – and GLPI's menu with
  its logo sometimes missing for a moment. The page itself loads as before, clicks work at once;
  off with reduced motion wished in the system; no change in Firefox.
- The extra menu no longer moves sideways by the width of the scrollbar between long and short
  pages (e.g. tickets and the home page): the scrollbar is always shown while the column is.
- Tab "Info": no offer of plugins made to order any more, and no licence number in the state of the
  Pro functions; support requests carry the stored licence key instead (none without a key).
- Settings, tab "Expert": "Hide Pro hints" (for all users; only with a valid bought licence for
  enough users – locked during the trial, after the end and with too many users, a click names the
  reason, and the hints show again then) and the switch "Show hidden hints again" (for the user: on
  while no hint is closed with "Do not show again"; saved with "Save").
- Dialogs opened above another dialog (e.g. "Remove licence" in the settings) are no longer covered
  by the backdrop of the dialog below.
- "Enter key in the edit dialog": "Apply only" is the default now (first in the list).
- The option "Extra menu in narrow windows" is gone: the extra menu always lies above the page there,
  GLPI's top bar scrolls with the page (a stored value is ignored).
- Help: clearly larger headings of chapters and sections (GLPI's "h4"/"h5" are only 14 and 12 px).
- Footer and header take their colour, background image and font size again: the stylesheet of the
  appearance came before menumanager.css, whose grey default won with the same specificity.
- Fixed footer: GLPI's bars that stick to the bottom (buttons of tickets, changes and problems, pager
  and actions of lists) stick above it and are no longer covered.
- Favorites and pages besides the menu (personal settings: the favorites and a list of pages –
  "Frequently visited" or "Recently viewed" – each group off, in the footer bar – favorites at its
  left end, the pages at its right end – or as an expandable entry in the user menu, remembered open
  or closed), with a tiny caption and mark per group and a tooltip naming the Menu Manager. "In the
  footer bar" only while the layout has a footer (else the user menu). They replace the separate
  favorites bar of narrow windows, which covered the opened menus of the footer (a stored "on" puts
  both groups into the footer).
- Settings: changing where the favorites or pages are shown, "Recently viewed" or
  "Frequently visited" loads the page
  again, so the change shows at once.
- Preview: the dialog is as wide as the window allows at every width (at most 1600 px).
- Header in narrow windows: its links wrap into further rows instead of being cut off on the right.
- Help: "Enter key in the edit dialog" says that changes only applied can be looked at in the
  preview before saving.
- Help ratings: "Your rating: 4 of 5 was sent to the developer (date)" – in green, readable in light
  and dark palettes; "… was not sent (date)" otherwise.
- Extra menu after the trial without an unlocking: its state is frozen also per user – "Extra menu"
  and "Extra menu as a column from" (tab Personal) are locked and kept by the server; the help no
  longer says that users still decide it.
- Help: a "?" of an option with its own paragraph (e.g. "Extra menu as a column from", key and
  options of the synchronisation, the line above an embedded website, "Copy to …", "Reset
  everything") scrolls exactly to that paragraph, and the part reached is tinted for a moment.
- Help: clearly larger headings of chapters and sections; the sections about one field bold and as
  large as the sections were before.
- Help: references to other parts of the help are links that open their chapter and scroll there
  gently (without motion when the system asks for reduced motion).
- Collapsing and expanding GLPI's menu is immediate, also both menus together ("Collapse and expand
  the menus together"): GLPI changed the page only after the server had stored the state, which
  waited for the other requests of the page (up to 1.8 s measured right after loading). The menus
  also move smoothly now: the header and the footer no longer made the browser lay out the whole
  page again in every frame of the animation.
- Edit dialog and settings: besides the tab chosen last, the place each tab was scrolled to is shown
  again (for the session of the browser tab).
- Personal settings: "Favorites" – GLPI menu (default), extra menu, footer bar or user menu, with
  "Frequently visited" as a part of them – and "Recently viewed" – none, like the favorites
  (default), GLPI menu, extra menu, footer bar or user menu – replace "Favorites besides the menu",
  "Pages besides the menu" and "Which pages". Only places the user has are offered (the extra menu
  while the layout has sections for it, the footer bar while the layout has one); a stored place the
  user no longer has is the user menu. Former choices of the footer bar or the user menu are taken
  over. The links in the footer bar and the user menu keep their keyboard shortcuts and tooltips.
  The recording of "Recently viewed" is its own setting ("Record recently viewed objects"); while it
  is off, the place is locked with a hint.
- "Hide menus at the edge of the window": "The menu lies over the content" / "The menu pushes the
  content aside"; a hint that the footer bar only hides at the edge of the window while it is fixed.
- Menus hiding at the edge: they also slide out when the mouse leaves the window over their edge
  (with a strip of 2 px the mouse easily goes past it, e.g. onto a taskbar below the window) and stay
  out until the mouse is back and moves away – for GLPI's menu, the extra menu, the header and the
  footer.
- "Versions kept per layout": the hint about the Pro functions ends with a full stop.
- Links of the favorites and pages in the footer bar are no longer underlined under the mouse.
- Settings, switching the extra menu off: the warning also names the favorites ("Frequently
  visited" with them) and "Recently viewed" when their place is the extra menu, and that they then
  go to the user menu.
- Without the Pro functions every layout keeps at most 5 unnamed versions also in the database:
  versions kept beyond that during the trial (or with a higher setting) are removed when the editor
  is opened, and a lower setting applies to all layouts at once – before, they stayed stored until
  each layout was saved again.
- Usage statistics: clicks on the own links of the header bar, the footer bar and the user menu and
  on GLPI's entries of the user menu are counted too (shown in the editor next to them); before,
  only entries of GLPI's menu and the extra menu (also their sections shown in the bars) were.
- Synchronisation: a layout the synchronisation brought and that was reset (deleted) at the source
  since – also all of them with "Reset everything" – is deleted on the other installations too, also
  without "Also delete layouts deleted at the source" (which still decides about layouts that never
  came from the source). A source without layouts no longer leaves its settings out. Before, the
  other installation kept the old layouts and reported "No changes at the source". The first
  synchronisation after the update imports once more.
- Settings, tab General: more room above the options of the synchronisation, its buttons, "Reset
  counts" and the space stored.
- Trial of the Pro functions: its first day is stored on installation and, where none is stored, on
  the first page a logged-in user opens (both places: GLPI's configuration and the hidden file).
  Before, only opening the editor with the right "Update" stored it, and every other check counted a
  missing day as "starts today" – an installation whose editor nobody opened had a trial without end.
- Synchronisation: the note in the editor of a fetching installation says when it fetched last (and,
  if that brought no changes, when changes were last taken over, or that the last attempt failed).
  "Fetch now" loads the page again whenever changes were taken over – also when layouts were only
  deleted (before, only imported layouts did) – and asks first when the editor has unsaved changes.
- Synchronisation: the note at the top of the editor of a fetching installation has a button
  "Synchronise now" (for users who may set up the synchronisation): fetches at once like "Fetch now",
  with a spinner, loads the page again when something changed and otherwise updates the time of the
  last synchronisation in the note.
- "Versions kept per layout": 5 by default (installations updated from before that never set a
  number keep 10). Without the Pro functions the field cannot go above 5: arrow up, the spin button
  or typing a larger number keep 5 and show the note of the Pro function; a higher stored number is
  shown as 5, and the server limits it too.
- "Synchronise now" while the Pro functions are switched off: shows the note of the Pro function
  (like other Pro buttons) instead of a general error; a refusal of the server names its reason.
- Help: a search at its top (stays while the help scrolls): finds chapters, sections and questions
  by their title and text as you type (case, umlauts – "ae" finds "ä" – and accents do not count),
  lists them with a short piece of text and the words marked; a result opens its part and marks the
  words there. Keyboard: ↓ / ↑ / Enter, Escape empties the field. New question "How can I reset
  everything?" (one layout or everything), with a section "Reset a layout".
- Help: the search could not be used while the help was opened from a dialog (e.g. "More in the help"
  in the edit dialog of a new link) – the dialog took the cursor back at once. Fixed for every dialog.
- Help: pin button in its header (wide windows): the help stays open as a side panel on the right,
  the editor and its dialogs move left and stay usable, a "?" only scrolls it; width adjustable at
  its left edge; pinned state, open state and width remembered in the browser. New section "Using
  this help" (search and pin) in "Getting started".
- Pinned help: the page ends exactly at the help (the room kept for the extra menu no longer stays
  empty next to it – the extra menu column, GLPI's menu on the right, toasts and "Back to the top"
  move left of the help), and opening or closing a dialog no longer makes the page jump behind it.
- Pinned help: the extra menu is a column only while the room left of the help is at least the
  width set for it ("Extra menu as a column from"); below, its sections are in GLPI's menu, as in a
  narrower window. It switches at once when the help is pinned, unpinned, closed or made wider or
  narrower, and the hint above the editor names the room beside the help.
- Drag and drop: own links and separators can be dragged out of the user menu into GLPI's menu, the
  header and the footer and back; an entry of GLPI's menu dropped into the user menu becomes an own
  link there (as in the header and the footer). Entries of GLPI's user menu and sections stay out
  of other places, with a message instead of nothing happening.
- Help search: an X in the field empties it at once; a "?" clicked after a search ends it (field,
  results and marked words) and shows the part asked for.
- Preview: GLPI's menu "on the right" is shown on the right also without an extra menu; entries show
  their description (tooltip), mark, keyboard shortcut and QR code symbol (links of the header and
  footer too); the header's search "opens with a click" shows only its magnifier; hidden sections
  are no longer listed in the header and the footer; for the own profile "Frequently visited" and the
  place chosen for the favorites and "Recently viewed" (also "nowhere") are taken into account.
- Help: new question "I switched the extra menu on, but nothing appears." and a note in the
  settings section of the extra menu: sections must be marked "Show in the extra menu" too.
- Edit dialog: the browser suggests names, addresses, tooltips and marks typed before (its own form
  history, as in other forms) – the dialog's fields now have names and are recorded when the dialog
  is applied, without the page being sent.
- Help: every "?" lands on a heading – paragraphs a "?" pointed to have their own sub-heading now
  (e.g. "Key of the synchronisation", "Options of the synchronisation"); `tools/check_help_keys.py`
  checks all "?" keys.
- Appearance: the hint of "Own appearance for this layout" names what applies when it is switched
  off (GLPI, the layout for all profiles, the layout of your profile or your own menu) instead of
  "the next level".
- Edit dialog of an own link, "The link opens": the third choice "A target in GLPI" shows "Choose in
  GLPI" (hidden otherwise); a stored link to such a target opens with it. The PRO badge of
  "Embedded in GLPI (iframe)" stays on the line of its label.
- Icon choice: the search says that it only knows English terms (placeholder and hint).
- Preview: own text colours of entries, headings and sections also in the header, the footer and the
  user menu (also unsaved changes); before, only the main menu showed them.
- Appearance: "Own appearance for this layout" is a switch of its own in each tab (GLPI menu, user
  menu, extra menu, header, footer, own CSS in "Expert"). Switching it off in one tab (e.g. the extra
  menu) only lets that part take the appearance of the next level; before, the switch was shared and
  switching it off reset the settings of all tabs, also those of GLPI's menu. The parts switched off
  are stored in the appearance (`inherit`) and put together level by level; layouts saved before keep
  all parts as their own.
- Appearance: a part switched off keeps its own settings – stored with the layout but not applied –
  and switching it on again brings them back (before, all values of the part were lost), also after
  saving and reloading. Layouts saved before start from the inherited appearance as until now.
- User menu with an own colour: the language choice (field, opened list with its search, chosen and
  highlighted option), other fields, the menus opened from it (profiles, entities) and the hover and
  focus states take its colours instead of staying white. Its colour, image and own CSS also apply
  while it opens to the right in the left half of the header (it lost them there).
- "Help" of the user menu embedded in GLPI: like embedded own links, the line with "Open in a new
  tab" above the website can be switched off and the page options (hide the navigation, collapse or
  hide the menus) apply to the page that shows it.
- Page option "Hide the footer" (`?mm_view=nofooter`) for entries opening a page of GLPI, embedded
  own links and the embedded "Help": the footer bar of the plugin is left out of that page, without
  keeping room for it.
- Settings: the tab "Info" is split into "Support" (versions, languages, support request) and
  "Licence" (Pro functions, licensee, licence key; only for administrators who may enter licences).
  The settings remember the tab and its scroll position; "Enter licence key", a refused key and the
  page after buying a licence open the tab "Licence" directly.
- Licence: the fields "Licensee" and "Licence key" have an X inside that empties them, the key also
  a button that pastes it from the clipboard (where the browser allows it; else a short message to
  use Ctrl+V). Bootstrap's red X of a wrong entry, which did nothing, is gone (red border and message
  stay).
- Licence: the licensee entered is kept – also when the key is refused, when a bought licence comes
  back and when the licence is removed – and filled in again, so it never has to be typed twice. The
  licensee of an active licence only changes with an accepted key.
- "See all Pro functions" also carries the number of users set up (`&users=`, only a number, next to
  the version), so the website can suggest the licence that fits.
- Appearance: the PRO badge of the logo is only shown after "Own logo" (the only choice that needs
  Pro), no longer after the heading "Logo"; in the help it follows the paragraph "Own logo".
- Synchronised installations: the note "This installation fetches its layouts from …" has a "?" right
  after its first sentence, leading to the synchronisation in the help.
- Synchronisation: the help and the settings no longer say "every 15 minutes": the sync runs in the
  interval set for GLPI's automatic action "sync" (Setup > Automatic actions; default 15 minutes);
  the settings show the interval set now and link the action and the list.
- Help: places in GLPI it names (Setup > General, Automatic actions and the action "sync", Plugins,
  Profiles, users, groups, entities, saved searches, My settings) are links that open in a new tab –
  only for users who may open them.
- Header with GLPI's user menu: the global search in GLPI's top bar below no longer sticks to the
  right edge (against the extra menu); it ends where the content below ends.
- Synchronisation: on an installation that fetches, the layouts that came from the source are
  read-only in the editor (they are edited at the source; the note at the top links to its editor and
  to stopping the synchronisation). Saving, importing, resetting and restoring them are refused, also
  by the server; layouts made here, own menus and all settings of this installation stay editable.
  Switching the synchronisation off makes them editable again.
- Appearance: scrollbars per part (GLPI's menu, extra menu, user menu, menus of the header and the
  footer): "Automatic" by default – a faded text colour of the part on a transparent track –, own
  colours for bar and track, and narrow scrollbars. Also in the preview; free.
- "Hide unused entries" (eye above the list) is merged into "Clean up …": the group of unused entries
  has a day "Not clicked since" (from the start of the counting to today) and lists the entries again
  at once when it changes; "Hide" and "Hide: all" as before. The separate button is gone.
- Editor: the trial note links "unlocking" to the prices on the website (new tab); the help links
  "paid unlocking" there too. After loading a template, "preview" in the message opens the preview.
  The choice of the layout is narrower (a long name ends with "…" and shows in full as tooltip).
  The button "Pro" is gone: buttons that lead to Pro functions carry the crown (also "Settings"), the
  badge at the top of the editor shows all Pro functions, the licence is in the settings (tab
  Licence). "Multiple selection" sits right above the list. Help: "Take over the layout of" explains
  when the field is shown.
- Numbers with singular and plural everywhere ("1 layout", "2 layouts"): the backup note, the licence
  for 1 user, days left of the trial or licence, hits of the search, the actions on chosen entries.
- Editor: an arrow at the end of the row of "Save" leads back to the start of the editor (the row
  "Find entries"), shown once it is scrolled out of view.
- Formatted texts: an image uploaded in the editor stays in the text when it is saved. Its address
  carries the version of the file (`?v=…`), which the cleaning refused, so the image was dropped; the
  same for an address of the image store with its version in own CSS (`url(…)`). The version is
  accepted and not stored. Images of own CSS are now served with their version too (like logos and
  background images), so a file replaced under the same name is loaded again.
- Page after buying a licence: with nothing brought back, only "There is no licence to take over",
  without the fields licensee and key (the licensee entered last was shown with an empty key).
- Security review of the whole plugin (in the way of the review of the GLPI plugin catalogue):
  - Import and synchronisation: at most 500 images of together 48 MB per file, counted while they
    are read (a file of thousands of tiny images kept a request busy for minutes); the image store
    is searched by size once per request instead of once per image.
  - Synchronisation: the answer of the source is read piece by piece up to 32 MB unpacked (a small
    compressed answer could unpack to gigabytes and stop the automatic action); an error answer is
    named by its HTTP status only, not with the start of the page.
  - Limits: a stored layout up to 4 MB, requests of the editor up to 8 MB, imported files up to
    64 MB (refused before they are read); the image store up to 50 MB (unused images are removed
    first); at most 50 named versions per layout.
  - Backup: written piece by piece, so it needs little memory however large the installation (a
    large image store made uninstalling and "Reset everything" fail for lack of memory); the editor
    reads what it holds from a small file of its own instead of the whole backup.
  - Saving the favorites with a request that cannot be read changes nothing (it deleted all of them).
  - Numbers of results of saved searches follow GLPI's rule for "Count: Auto" (slow searches are not
    counted on every page).
  - ClamAV: started without a shell, stopped after 60 seconds, its error output no longer read (a
    scanner writing much there made the upload hang), its answer read up to 64 KB.
  - Logos: the size is checked before the file is read for malicious code.
  - Embedded websites and the help in a dialog: iframe with `sandbox` (no navigation of GLPI's page,
    no writing to the clipboard).
  - Addresses of pages of GLPI with "." or ".." parts (also "%2e") are refused; the formatted-text
    editor keeps pasted links only with an address the server accepts.
  - "Who sees it?" for another user only if GLPI lets the caller see that user (entities); the
    search of users lists users of the caller's entities only.
  - The click counter of the statistics uses GLPI's query builder (no SQL text); patterns checking
    whole values end with "D" (no line break allowed after the value).
  - The page after buying a licence stores the licensee's name only when the page is sent (POST),
    not when it is opened.
- Automatic renewal of a bought licence (sold as a yearly subscription): from 30 days before its end
  until 60 days after it, GLPI's automatic action "licencerenew" asks developer-labs.com once a day
  for the renewed key (only the licensee and the current key are sent); if the server cannot reach
  it for two days, the browser of an administrator asks instead and hands the answer to GLPI. A new
  key is taken only if it is valid for the stored licensee and ends later. Tab Licence: switch
  "Renew automatically" (on by default), the last check and "Check now"; the reminder before the
  end says that a running subscription renews it by itself. New address constant
  `PLUGIN_MENUMANAGER_RENEW_URL`.
- More users than the licence is for: the Pro functions keep working for 10 days (the top of the
  editor, the tab Licence and the notes of the badges say how many days are left), then they are
  switched off like after the trial (state "exceeded") until the licence is extended or the number of
  users fits again. New button "Extend licence" (tab Licence, top of the editor, notes of the badges):
  to the prices with the number of users. The users are counted once a day.
- The button "Settings" carries no crown any more: most settings are free (it looked as if the
  settings needed the Pro functions); the Pro settings inside keep their badges.
