# Menu Manager – GLPI plugin

Adapts the **main menu** of GLPI to the way your users work: reorder, rename, hide and move
sections and entries, change their icons, and add own sections and links – for all profiles of an
interface, per profile, or (if allowed by the profile) as a personal menu of each user. GLPI and
other plugins are not changed.

Works with **GLPI 11 and 12**, in the standard and the simplified interface.

**Free version and paid Pro functions:** arranging, renaming and hiding, own sections and links, profiles, own
menus, favorites and much more are **free and without limits**. Functions mostly larger organisations need are
**Pro functions and subject to a fee** – among them the header and the extra menu, usage statistics, synchronisation
of several installations, limits by groups and entities, background images and own logos, more versions and support
(the full list: [Pro functions](#pro-functions)). They can be **tried free of charge for 30 days**; after that they
need a licence per number of users and year, bought on
[developer-labs.com](https://developer-labs.com/en/glpi-menu-manager/). Without a licence the free functions keep
working.

## Screenshots

![Multiple selection – move, hide or edit several entries at once](pics/screenshots/01-multi.png)

![Edit an entry with names per language and the choice of the icon](pics/screenshots/02-icons.png)

![“Who sees it?” checks whether a user sees an entry in the menu](pics/screenshots/03-whynot.png)

![Preview of the menu as a profile sees it](pics/screenshots/04-preview.png)

![Copy a layout to other profiles](pics/screenshots/05-copy.png)

![Clean up – find the entries nobody clicks](pics/screenshots/06-cleanup.png)

![Filter – show only entries with certain properties, here the own links](pics/screenshots/07-filter.png)

![Export and import of layouts, also for other GLPI installations](pics/screenshots/08-transfer.png)

![The built-in help of the editor with its search](pics/screenshots/09-help.png)

![Settings – versions, counting clicks, synchronising several installations](pics/screenshots/10-general.png)

The same screenshots with the German user interface are in [pics/screenshots/de/](pics/screenshots/de/).

## Features

- **Order**: sections and entries by drag and drop (grip on the left) or with the arrow buttons.
  Entries can be moved into other sections (drag them, or choose the section in the edit dialog).
  Own links and separators can also be dragged between GLPI's menu, the **user menu**, the header
  and the footer; an entry of GLPI's main menu dropped into the user menu, the header or the footer
  becomes an own link there (the entry stays in its section). The entries of GLPI's user menu stay
  in it, sections cannot go into it ("Show in the user menu" in their dialog) – a message says so.
  (Alt+arrow keys still keep entries of the user menu in it.)
- **Rename**: a name for all languages and, optionally, names per language
  (e.g. "Wissensdatenbank" for German, "Knowledge base" for English). Empty = name of GLPI.
- **Icons**: chosen from GLPI's catalog of the [Tabler icons](https://tabler.io/icons) (about
  5,000, by category, with an optional name filter – English names only, as its placeholder and hint
  say) – nothing to type. "Default icon" goes back to
  the icon of GLPI; right after it the button turns into **Undo**, back to the icon chosen before.
- **Text colour** of every link: sections, entries, own links and headings, also of the user menu
  (dialog, tab "General": "Own text colour" with a colour picker; off = the colour of the menu).
  The editor shows the names in their colour, also the preview. Stored as `color` ("#rrggbb") in
  the layout; the icon of the entry or section gets the class `mm-fg-<rrggbb>` and `menumanager.js`
  gives its link that colour (also in the extra menu and the menus next to the folded menu); the
  user menu gets it with its other data.
- **The editor in the colours of the menus**: every section of the editor has the background colour,
  background image (with its veil) and text colour of its menu as set in the settings – GLPI's menu,
  the extra menu for sections shown there, the user menu – so own text colours look as in the menu.
  The badges ("Own link", "Embedded", …) are shown in solid colours there; one too close to the
  background (contrast ratio below 2 and a distance in RGB below 150, e.g. a blue badge on a blue
  menu) gets the next colour of the list that stands out (`adaptBadges()` in `editor.js`).
- **Dialog of a section or entry** (its row of tabs stays at the top while the content below it scrolls) in four tabs: **General** (only name, names per language, icon
  and text colour; for a new section its position), **Target** (an address or a text, "Choose in
  GLPI", how it opens, page options, number of results, section; for "Help" of the user menu how it
  opens), **Display** (sections: "Show in the user menu" at the top; description as tooltip,
  keyboard shortcut, mark, start page, extra menu, the period it is visible in; sections: "Show in
  the header" and "Show in the footer" at the bottom) and **Rights** (who sees it: profiles, groups, entities, a right of
  GLPI, single users, required in own menus). A tab is left out when none of its options applies (e.g. "Target" for
  sections); the number on "Display" and "Rights" says how many of their options are in use. The
  dialog always shows all its options. In
  narrow windows the rows of tabs (also of the settings) scroll sideways, with **arrows left and
  right** that move the row by one tab each (the chosen tab stays chosen; a chosen tab is brought into
  view; `addTabArrows()` in `editor.js`).
- **Own links with a text** instead of an address (tab "Target", "The link opens: a text in a
  dialog"): **formatted text** – bold, italic, underlined, struck through, headings, paragraphs,
  lists, quotes, **links** and **images** (button **Insert image**, or paste or drop an image file:
  PNG, JPEG, GIF or WebP up to 5 MB, scaled to at most 1200 px wide – GIF and WebP become PNG, an
  animated GIF keeps its first frame – stored in the image store of the plugin, `Appearance::storeTextImage()`;
  an alternative text is asked for; only images of that store, no other addresses or `data:` images,
  so nothing is loaded from elsewhere; they travel with export, import, synchronisation, versions and
  backups and are deleted a day after nothing uses them any more) (buttons above the text; pasted text keeps its formatting; for
  professionals the button **HTML** shows the HTML code to edit directly – cleaned the same way when
  switching back or applying) – e.g.
  support hours, phone numbers of the support or instructions. A link can also lead to the **text of
  another own link** (chosen below the address when a link is set), so an administrator can build
  an **own help**: such links open in the same dialog. **Without title** (next to "A text in a dialog")
  shows the dialog without its heading; while the option is not set it follows "icon only" of the link
  (a link whose name is hidden in the header or footer opens its text without a title too) – once set,
  the choice counts. A selected image can become a link as well (a click selects it). The server keeps only these elements and the
  checked address of links (`HtmlText`: scripts, styles, frames, forms and event attributes are
  removed; other websites open in a new tab; at most 20,000 characters of HTML); texts of earlier
  versions stay plain text (up to 5000 characters) until they are edited. A click shows it in a dialog over the page (`menumanager.js`, at once with
  a spinner, then the text from `/plugins/menumanager/text/<id>` as JSON); opened in a new tab (or
  without JavaScript) the same address shows a page of GLPI with the text. Only the links of the
  layout that applies to the user and not limited to others (also in the user menu, the footer and
  the quick search) – also **hidden** ones (or in a hidden section), so pages of an own help can be
  reached from other texts without being in the menu. A menu the text was opened from (user menu,
  section of the footer) **stays open** when the dialog is closed.
- **Hide** sections and entries (eye button).
- **Own sections** (e.g. "Daily work") holding entries of GLPI and own links.
- **Own links** to a page of this GLPI starting with `/` (e.g. a saved search
  `/front/ticket.php?…`), to another website (`https://…`), or **e-mail and phone links**
  (`mailto:it@example.com?subject=Help`, `tel:+41 44 123 45 67` – spaces are removed; they always
  open in the same tab, i.e. in the user's mail or phone program), opened in the same tab, in a new
  tab, or **embedded in GLPI** (other websites only): a page of GLPI with header and menu shows the
  website in an iframe, filling the window (`view.js`: the footer below it counted, the page itself
  does not scroll). This only works if the website allows it – many do not (headers
  `X-Frame-Options` or `Content-Security-Policy: frame-ancestors`, e.g. most login pages); then
  the website can be opened in a new tab. Whoever manages the other website can allow embedding
  with the header `Content-Security-Policy: frame-ancestors` – the dialog links to its
  documentation on MDN (in the user's language where available). Applications on the own server
  (office, file sharing, …) that only allow embedding on their own address (`SAMEORIGIN`) work if
  they run under the same address as GLPI (e.g. `https://server/office/` next to
  `https://server/glpi/`); GLPI and the website must use the same protocol (no http website in an
  https GLPI), and a login of the website only holds in the frame on the same domain or a subdomain
  (browsers block cookies of other sites there). The help (Questions and problems) lists these
  points. The page
  uses the whole space next to the menu; a compact line above the website (can be switched off per
  link in its dialog) links to "Open in a new tab" and, for users who may change this menu (see
  Rights), to "Edit menu entry" (opens the editor
  with this entry and returns to the website after "Apply and save").
- **Show QR code** (switch in the tab "Target" of own links to other websites, e-mail and phone
  links; not for pages of GLPI or texts): on **desktop computers** a small QR code button (symbol
  `ti-qrcode`, "Show QR code") follows the link in GLPI's menu (at the end of the entry's line, also
  in the flyouts of the folded menu), the extra menu, the user menu, the header and the footer. The
  **link itself opens as always** (e.g. an e-mail written here); the button – a separate element,
  reachable with Tab – shows a dialog with the QR code of the address (about 240 px), the address as
  selectable text with **Copy** (e-mail and phone links without `mailto:` / `tel:`), the hint "Scan
  the code with your phone" and the buttons **Close** and **Open here** (clicks the link: same tab,
  new tab or embedded). So an address can be taken to the phone, a number called from it or an
  e-mail written there. Placeholders are replaced before (the code holds the address the user would
  open). **Phones and tablets** show no button (CSS `(hover: hover) and (pointer: fine)`), nor do
  links of the header or footer showing only their icon (no room), the quick search (Ctrl+K) and the
  favorites and "Frequently visited" in the footer or user menu. The dialog of the link shows a live preview of the code below the switch.
- **Other page for entries of GLPI**: an entry of GLPI can open another page of this GLPI instead
  of its own one, e.g. "Tickets" opens the saved search "My open tickets", or a list already
  filtered – and open in a new tab. Unlike hiding the entry and adding an own link, the entry stays
  highlighted on its pages, and the breadcrumbs and buttons (Add, Search) stay as they are. Only
  pages of this GLPI are allowed here, no other websites.
- **Choose in GLPI** instead of copying an address (for entries of GLPI; for own links with the
  choice **A target in GLPI** of "The link opens" – next to "An address" and "A text in a dialog" –
  which shows it, hidden otherwise; a stored link whose address is such a target opens with it,
  `parseTarget()` in editor.js, nothing stored for it):
  - **saved searches** (grouped by type; the layouts of the profiles offer the public ones, the own
    menu also the user's private ones),
  - **forms** of GLPI (grouped by category; inactive ones are marked),
  - **new ticket** (standard interface) with an optional type (incident or request) and ITIL
    category, which GLPI's ticket form then has selected – e.g. "Order hardware",
  - **articles of the knowledge base** (in the simplified interface the FAQ articles),
  - **documents** with a file (the link downloads the file; grouped by document category).

  The link refers to the object, so changes of it (name, questions, text, file) apply to the menu
  too. Users who may not open the object do not see such an own link: forms only if active and
  allowed for the user by the form's access policies, articles and documents only if the user may
  see them, "new ticket" only with the right to create tickets. An entry of GLPI with such a target
  then simply opens its own page. The editor's lists of these targets show only what the editing
  user may open (articles by GLPI's visibility, documents and forms by rights and entities); users
  who may change the shared layouts see all articles, as they arrange menus for other profiles.
- **Number of results** next to entries that open a saved search, e.g. "My open tickets 7"
  (option in the dialog). Counted for each user with their rights and active entities, loaded
  after the page (the menu is not slowed down) and kept for a minute. Not shown if counting is
  switched off for the saved search ("Count: No"). A Pro function (key `count`, see Pro functions).
- **Add to my favorites**: users with the right "Own menu" get a star next to the breadcrumbs. It adds
  the current page – with its filters and sorting, and with the icon of its menu entry – to their
  **favorites**, or removes it. The name proposed for it is the name of the object of the page
  (e.g. the title of a ticket or the name of a computer), else the current entry of the
  breadcrumbs. The favorites are stored apart from the menus and shown in the
  section "Favorites" at the top of the menu that applies to the user (for all profiles, of the
  profile, or the own menu): that menu is not copied, so its later changes show as before. They
  are edited (renamed, sorted, deleted, links added) in the editor under **My favorites**.
- **Places of the favorites and "Recently viewed"** (personal settings `favorites_place` and
  `recent_place`, tab Personal; `MenuHook::personalPlaces()`, `MenuHook::placePersonalSections()`,
  meta `menumanager-quick`, `favorites.js`): **Favorites** (right "Own menu") – **GLPI menu**
  (default, at its top), **Extra menu** (at its top), **Footer** (at the left end of the footer bar)
  or **User menu** (an expandable entry); "Frequently visited" is a part of the favorites and goes
  with them (in the footer right after them, in the user menu below its heading in their list).
  **Recently viewed** (any user) – **None (not shown)**, **Like the favorites** (default; below them
  in a menu), or a place of its own: GLPI menu or extra menu (at the top), footer (at its right
  end), user menu. Only places the user has are offered: the extra menu while the layout has
  sections marked for it (`MenuHook::hasPanelSections()`; locked in the settings while the extra
  menu is switched off there), the footer while the layout has one (`MenuHook::hasFooter()`: not
  hidden, not empty); a stored place the user does not have (any more) is the user menu. The place
  of "Recently viewed" is locked while "Record recently viewed objects" is off (nothing is recorded
  then). In the extra menu the section is marked for it like a section of the layout
  (`MenuRenderer::PANEL_CLASS`); for the footer and the user menu it stays in GLPI's menu, hidden
  there (`MenuHook::QUICK_CLASS` `mm-quick-only` + `mm-quick-favorites` / `mm-quick-recent`), and
  `favorites.js` copies its links – so keyboard shortcuts, tooltips and the counting of clicks stay.
  In the footer, where the names do not fit into one row they show only their icons
  (`mm-quick-compact`, the name as tooltip), as in narrow windows; on phones the footer wraps; the
  links of the footer stand between the groups in their alignment. In the user menu each group is an
  expandable entry (chevron; open or closed is remembered in the browser, `localStorage`
  `menumanager-usermenu-<group>`; the click does not close the user menu); named separators of the
  favorites are headings there. Each group has a tiny caption with its mark (star / flame / clock);
  its tooltip says it is shown by the Menu Manager. Former settings are taken over
  (`Preferences::sanitize()`): `quick_favorites` (the first 5 favorites besides the menu) set to the
  footer or the user menu puts the favorites there, `quick_pages` with `quick_pages_list` =
  "recent" puts "Recently viewed" there ("frequent" goes with the favorites now), an old `favbar` =
  `on` puts the favorites into the footer. The own CSS part `favbar` styles the groups in the
  footer (`.mm-footer-quick`).
- **Groups of favorites**: headings in "My favorites" group them (e.g. "Servers", "Projects"); with
  headings, the star asks below which one a new page goes (at the end of its group).
- **Recently viewed**: a section below the favorites (or where the user puts it, see above) with the last 8 objects the user opened
  (tickets, computers, …; any type with a form in GLPI), newest first – without adding them. Only
  objects the user may still see now (the object itself is checked, e.g. after a change of profile
  or entity), with their current name.
  Recorded when GLPI shows the main tab of an object (hook `post_show_item`) – for types without a
  main tab, such as articles of the knowledge base, a tab of the object's own class (hook
  `post_show_tab`) –, kept per user (15,
  column `recent` of the preferences table); objects deleted in the meantime and types the user may
  no longer see are left out. Each user can switch the recording off in the settings (tab Personal,
  **Record recently viewed objects**) and empty the list there (**Clear the list**). Not counted in
  the usage statistics.
- **Frequently visited** (class `Frequent`; free): below the user's own favorites a small grey group
  with up to 5 pages of the menu the user opens most – found automatically, each with a star that
  takes it into the favorites (`favorites.js`; it then leaves the group). The clicks on entries of
  GLPI's menu and the extra menu are counted **per user and only for this**: in the user's own row
  of the preferences table (column `frequent`, JSON: click key => score and day), never in the usage
  statistics, not exported or synchronised, and no administrator sees them. The scores are halved
  every 7 days (exponentially, day by day), so the group follows what the user does now; a page is
  shown from 2 points (e.g. opened twice today), one below 0.1 is forgotten, at most 40 are kept.
  Only pages of GLPI that can be favorites (not other websites, embedded websites or texts), not the
  ones that are favorites already. Part of the section "Favorites" (which then exists also without
  favorites), so it goes where the favorites go: GLPI's menu (also folded), the extra menu, the
  footer bar or the user menu (see above). Only for users with the right "Own menu" (the star
  adds to the favorites). Personal setting **Frequently visited** (tab Personal, on by default; off:
  nothing is counted or shown, the counts so far stay) with the button **Forget** (deletes the
  counts).
- **Preview** in the editor: the menu as users of a profile see it, with the changes not saved
  yet – entries the profile has no right to are left out. In the layout for all profiles, any
  profile of the interface can be chosen (the user's current profile first); the own menu is
  shown with the user's current profile. For the user's own profile the whole menu as they see it,
  with their favorites and recently viewed objects at the top. The **user menu** (in its
  appearance: colour, background image, font size; else light, like GLPI's dropdown) stands between GLPI's menu and the extra menu (without the extra menu on the
  right) – with its unsaved changes (or GLPI's own one). The dialog is as wide as the window allows at every width, also in narrow windows and on phones
  (a margin of 0.5 rem all round, at most 1600 px). The preview fits the window: the menus have the width of the menu and fill the dialog
  down to just above its footer, so a background image stays in place; only their entries scroll,
  logo and "Collapse menu" (with the symbol of the editor for profiles that may open it) stay. The
  hint about the extra menu is in the footer of the dialog, always in view.
  Own sections without entries yet (e.g. just added) are listed too, dimmed, with the hint that
  they show in the menu once they have entries (GLPI shows no empty sections).
  Sections marked for the extra menu are shown as a second column (on the side of the extra menu),
  with a hint that only users who switched it on see it that way. All menus look as set in the
  appearance of the layout – also changes not saved yet; without an own one the inherited one:
  logo, background colour and image, font size, "Find menu" and "Collapse menu". GLPI's menu stands
  on its side of the window ("Position of the menu": on the right, the user menu and the extra menu
  come first). Entries show their **description** as tooltip, their **mark** (while its period
  lasts), their **keyboard shortcut** and a QR code symbol (also links of the header and the footer;
  the user menu shows descriptions); the header's search with "opens with a click" shows only its
  magnifier; hidden sections, or sections limited to other profiles or periods, are left out of the
  header and the footer, as on the pages. For the user's own profile, "Frequently visited" is part
  of the favorites and the favorites and "Recently viewed" stand where the user placed them
  (GLPI's menu, extra menu, user menu, footer – at its start –, "Recently viewed" also nowhere).
  Not previewed on purpose: the menus next to the folded menu (the preview shows the menus
  unfolded), own CSS (it styles GLPI's page, not the preview), page options and how a link opens
  apart from "new tab" (they take effect on the page opened), the limits to groups, entities and
  single users (the preview is per profile, not per user), the personal settings of other users
  (the extra menu is shown as for users who switched it on; edges that hide the menus, the width
  for the extra menu as a column) and the counts of saved searches ("#" only).
- **Placeholders** in links to other websites: `{login}`, `{user_id}`, `{email}`, `{firstname}`,
  `{lastname}`, `{entity_id}`, `{entity}` (name of the active entity) and `{language}` (e.g.
  `de_DE`) are replaced with the data of the logged-in user when the link is opened, e.g.
  `https://wiki.example.com/people/{login}`. The values are URL-encoded and only replaced after
  the host, so the link always leads to the website entered. Note that these data are sent to the
  other website. The menu itself never contains them (the links go through the plugin).
- **Page options** for entries that open a page of GLPI (entries of GLPI, own links to GLPI pages,
  embedded websites): **hide the navigation** (GLPI's top bar with breadcrumbs, search and user
  menu, and the own header), and either **collapse the menus** or **hide the menus** – not both
  (switching one on switches the other off; layouts with both keep "hide") – (GLPI's menu and
  the extra menu shrink to a strip at the edge of the window and slide out when the mouse reaches
  it, like the personal setting "Hide menus at the edge of the window"; only with a mouse, on touch
  screens the menus stay as they are; together with "collapse the menu" the hidden menu wins) when
  the page is opened from the menu – e.g. a dashboard or an embedded website using the whole
  window. **Hide the footer** (`nofooter`) leaves the plugin's footer out of that page: `setup.php`
  gives it no meta tag "menumanager-footer", so `menumanager.js` builds nothing and the page keeps
  no room at the bottom (the room of a fixed footer only exists once it is built). Stored only when
  set (`Layout::sanitizeEntry()`; layouts saved before stay unchanged). Only for that call: the user's own menu setting is not changed, and the page opened
  otherwise looks as usual.
- **Scope**: one layout for all profiles of the standard interface, one for the simplified
  interface, and optionally an own layout per profile, which replaces the one for all profiles.
- **Own menu per user**: with the right "Own menu", every user of a profile can arrange the menu
  for themselves (**My settings > My menu**). It replaces the layout of the profile for this user
  only; deleting it brings back the menu of the profile.
- **New entries** that GLPI or newly installed plugins add later appear automatically at the end of
  their section (new sections at the end of the menu); the layout needs no update. The editor marks
  them **"New"** until the layout is saved again.
- **Entries of plugins**: entries and sections a plugin adds carry the badge "Plugin: <name>" in
  the editor (`PluginMenu::origins()`: by the folder of their page `/plugins/<key>/` or
  `/marketplace/<key>/`, or by their class `GlpiPlugin\<Key>\…` / `Plugin<Key>…`; a section counts
  as the plugin's when all its entries come from it). The field next to the search shows only the
  entries of all plugins or of one plugin – handy when many plugins put their entry under "Tools".
  "Clear the search" also ends this filter.
- **Filter by properties**: the button "Filter" next to the search opens a small panel with two
  fields of chips – "With these properties" and "Without these properties" (typing or clicking
  suggests them). Shown are the entries with all properties of the first field and none of the
  second: own link or section, separator, heading, text in a dialog, renamed, moved, other page,
  hidden, embedded website, new tab, QR code, start page, extra menu, header, footer, user menu,
  fixed (bars), part of GLPI's top bar, icon only, tooltip, keyboard shortcut, mark, own text
  colour, number of results, page options, the limits (profiles, groups, entities, right, users,
  period, period over), required, Pro function, plugin, not in GLPI's menu, deactivated plugin,
  new. The badges of the rows and the filter use the same tests (`PROPERTIES` in `editor.js`). What
  applies to a section applies to its entries; sections stay visible while they match or hold
  matching entries. It combines with the search and the filter by plugin; the number on the button
  and a line above the list show it is on; "Reset", Escape on the button or "Clear the search" end
  it. The browser keeps it (localStorage).
- **Sub-pages as links**: entries whose pages show more buttons (GLPI's "Templates", "Summary",
  "Global Kanban", "Setup", … and own pages of plugins, e.g. "Overview" of TimeTamer or "Excluded
  paths" of samlSSO; the "links" of GLPI's menu without "Search", "Lists" and "Add") get a button
  with these sub-pages in the editor. One click adds the page as an own link right below the entry,
  named "<entry> – <sub-page>"; pages already in the menu are marked. The quick search (Ctrl+K)
  finds the sub-pages too, under the name of their entry.
- **Separators and headings** inside a section: a thin line, or a small heading if it has a name
  (e.g. "Hardware" and "Software" within Assets).
- **Profiles for own sections, links and separators**: in the layout for all profiles, they can be
  limited to some profiles. For the other profiles, an own section is hidden together with the
  entries in it.
- **Groups, entities and a period** for own sections, links and separators (in the shared layouts;
  the period also in own menus): **only for these groups** (members of a chosen group of GLPI, as
  GLPI counts the user's groups), **only for these entities** (while the user works in a chosen
  entity or one of its sub-entities – e.g. links for one customer in a service provider's GLPI,
  all in one layout), **visible from … until …** (GLPI's date picker, in the date format and
  language chosen in GLPI; only "from": from that day on; only "until": today is taken as the
  beginning; both days included, e.g. a survey or the
  inventory of the year). The limits combine: every one that is set must match. An expired entry
  disappears from the menu but stays in the editor, marked "Expired", to be deleted or given a new period. The preview checks the period; groups and
  entities depend on the user, not the profile, so it shows such entries.
- **Required in own menus** (own sections, links and separators of the shared layouts, dialog "More
  options"): users with an own menu get them too – a required section at the end of their menu, a
  required entry at the end of the same section (or of a copy of that section) – and cannot remove
  them, e.g. a link to report an incident. The limits apply as everywhere
  (`Layout::withRequired()`, when the menu is built; the own menu itself is not changed).
- **Users and a right of GLPI** for own sections, links and separators (shared layouts, dialog
  "Rights"): **only for these users** and **not for these users** (by the whole login – the
  name a user logs in with, e.g. "jdoe"; a part of it matches nobody – typed, or chosen from the
  users suggested while typing a part of the login or name, for users who may see the users of GLPI;
  stored lowercase, compared without regard to case, so exports and imports work between installations), and **only with the right** – a right of GLPI and its level,
  e.g. "Changes" – "Create" (stored as `change:4`; checked with GLPI's `Session::haveRight()`). They
  combine with the other limits; the preview shows such entries (they depend on the user).
- **Keyboard shortcut** of own links and entries of GLPI (dialog, tab "General"): a letter or digit;
  **Alt+Shift** and that key opens the entry on every page (the first entry with it; not while
  typing in a field). Also for favorites (edited in "My favorites"). Shown in the tooltip of the entry.
- **Start page**: "Open after the login (start page)" on one entry per layout (tab "Display"):
  the first time after the login that the user opens GLPI's home page (dashboard, or "/Helpdesk" in the
  simplified interface), that entry's page opens instead – only once per login, "Home" shows GLPI's
  home page afterwards; a login that leads to another page (e.g. a link from an e-mail) is not
  redirected. Done with a `<meta http-equiv="refresh">` in the head of the home page
  (`MenuHook::homeAfterLogin()`; a redirect of the server is not possible while GLPI starts the
  plugins). Works in the layouts of the profiles and in own menus. A Pro function (key `home`, see
  Pro functions).
- **Button "Create"** (+) in the header of the standard interface: create a ticket, problem, change,
  computer, project or article – the ones the user may create (also in the quick search).
- **Description and mark** of own links and entries of GLPI: a **description** shown as tooltip
  in the menu (dialog, tab "Display"), and a **mark** next to the name – "New", "Beta", … – optionally
  **until** a day, after which it disappears by itself (tab "Display"). The editor shows the mark
  as a badge (grey once expired) and the description in the tooltip of the name. In the menu the
  icon gets the class `mm-x-<CRC32 of the id>`; the texts come with the meta tag
  `menumanager-extras` (`MenuHook::extras()`) and `menumanager.js` adds them.
- **Versions**: every save keeps a version (date, user), which can be restored, renamed or
  deleted, or **compared** with the layout in the editor (also with unsaved changes): what is new
  since then, gone, moved to another section, in another order, renamed, hidden or shown, or has
  other settings (`GET /plugins/menumanager/version`, completed with GLPI's menu, user menu, header
  and footer like the layout in the editor; the comparison in the browser). The newest version is the
  saved state itself (marked "saved state"): the one before it is chosen when the editor opens, so
  "Compare" shows the last change (a spinner on the button while the version loads) and "Restore" goes one step back. The newest 5 unnamed versions per layout are kept by default (adjustable in the settings; more
  than 5 is a Pro function, key `versions`: without the Pro functions at most 5); **named versions are kept for
  good**. Deleting a layout keeps its versions, so it can be undone. Versions are stored
  compressed in the database (zlib, prefix `gz:`; a full layout of about 21 KB takes about 4 KB), at
  most 30 unnamed ones per layout can be set. Saving a layout removes its unnamed versions beyond the
  number; a lower setting is applied to all layouts at once, and while the Pro functions are switched
  off opening the editor removes the versions beyond 5 of all layouts (`LayoutRepository::pruneVersions()`),
  so versions kept during the trial do not stay stored.
- **Export and import** of a layout as a JSON file, e.g. from a test system to production, also
  between GLPI 11 and 12. Profiles ("only for these profiles"), groups and entities (by their full
  names), saved searches, forms, articles,
  documents and the categories of new tickets are stored by their ids, which differ between
  installations: the file also names them, and the import checks them. Same id with the same name:
  kept; found here under another id with the same name (searches: and type): changed to it; not
  found: the section or entry is **hidden** (so nothing limited to some profiles becomes visible
  to everybody, and no link opens a wrong object; a new ticket only loses its category), and the
  editor lists what was changed or hidden. An id the file does not name (e.g. of a profile deleted at
  the source) counts as not found. An entry of GLPI whose other page is missing keeps its place and
  opens GLPI's own page instead (reported as changed). Imported images are checked like uploads
  (size, pixels, hidden code). Names are only refused for real markup or code in them, not for
  words like "Betriebssystem(e)".
  Entries of GLPI or plugins that do not exist in the other installation stay in the layout and
  are shown as "Not available for this profile".
  The export of an own menu names only what the user may see: no private saved searches of other
  users, no forms, articles or documents the user may not open, no groups and entities (the editor
  does not offer them in an own menu either).
- Next to the choice **Layout for** (below it in windows narrower than 768 px): **Settings**,
  **Copy to …**, **Reset**/**Delete**, **Templates …**, the menu **Export / Import** and **Help**
  (with their names from 992 px on, the icon alone in narrower windows). The **Versions** stand
  in the row below, after the sentence about the layout; their list names the date, then the
  profile (or "All profiles"). The menu
  **Export / Import** has two groups with a heading each, and every entry says in a second line
  what it does: **Only the layout chosen above** (**Export this layout**, **Import into this
  layout …**) and **All layouts and settings** (**Export all layouts**, **Export all layouts with
  own menus**, **Import all layouts …**; not in the own menu).
- **Export all layouts** / **Import all layouts** (menu **Export / Import**): all layouts for all profiles and
  of the profiles, of all interfaces, in one file with their images and the settings of the plugin
  (number of versions, usage statistics), to carry them to another installation; right "Read" for
  the export, "Update" for the import. **Export all layouts with own menus** (a separate entry, as they belong to users)
  adds the own menus, personal settings and favorites of the users – of **other** users only with the
  right to reset everything ("Update" here and GLPI's configuration "Update"), else only the own ones;
  an import without that right leaves other users' data out and says so. A profile is found only
  among the profiles of the **same interface** (standard or simplified; a name only known in the other
  one counts as not found and is named), like the objects of an import (`Transfer::resolve()`): the
  same id if its name matches, else the only one with the same name. A **user** is found by login;
  users in GLPI's trash count as missing, and if the file and this installation both know first name,
  last name or e-mail address and none of them matches, it is taken for a different person and left
  out. Private saved searches in own menus are only found again among the searches of their owner.
  Logins of the limits "Only for / Not for these users" that do not exist here are kept and named.
  Files of older versions without the names of profiles, groups and entities: entries limited by them
  are hidden and named (an id could mean another profile here). An entry hidden because none of its
  profiles exists here is marked **"Limited to profiles not found here"**; showing it again asks first,
  as it would then be visible to all profiles. The import of one layout refuses a file of the other
  interface. The editor of a new own menu starts from what the user sees of the shared layout (entries
  limited to others and the login lists are left out), and its export too; an export with only "Read"
  names only the forms, articles and documents the user may open. With **several of the same name** a dialog right
  after choosing the file asks for the profile of each such layout (by its id, or "Leave out"); without a
  choice nothing is guessed, the message names the ids. Without any match the layout is left out and
  named. The same holds for what a layout refers to (profiles, groups, saved searches, …): several of
  the same name count as not found, the entry is hidden and named. Other layouts stay, the former state stays in the versions. Not in the file: recently viewed
  objects and the click statistics. The questions before both imports ask for a backup first (database and
  `files/_plugins/menumanager/images`: personal settings and favorites have no versions). The
  question before the import
  names the layouts replaced and those left out.
- **Synchronise with other installations** (settings, tab General, for users who may reset
  everything): in one direction. One installation is the **source**; the others **fetch** its layouts
  and the settings of the plugin with a shared key from `/plugins/menumanager/sync` – automatically
  (GLPI's automatic action `sync`, by default every 15 minutes – administrators may change its
  frequency under Setup > Automatic actions; the settings show the interval set now,
  `Sync::intervalText()` from `glpi_crontasks`, and link the action, `Sync::cronTask()`; GLPI's cron
  must run there) or with
  **Fetch now** – and overwrite their own, only when something changed (hash of the file; the former
  state stays in the versions). Fetching instead of sending: an installation that was off catches
  up by itself. Profiles are found as in "Import all layouts" (only in the same interface; the next
  fetch imports again when profiles are added or renamed here); with several of the same name the
  layout is left out and shown in the last result, as nobody can decide. Not synchronised: own menus,
  favorites and personal settings. A layout the synchronisation brought and that was **reset**
  (deleted) at the source since – one by one or with "Reset everything" there – is deleted on the
  others too, in any case (`Sync::deleteReset()`: the layouts brought by the last import are kept in
  GLPI's configuration `sync_imported`, as "interface:profile id"; another address of the source
  forgets them). Layouts that never came from the source stay, unless **Also delete layouts deleted
  at the source** is on (off by default; own menus are never touched, the versions stay, and with an
  unclear profile nothing is deleted). A source without layouts is a valid answer: its settings are
  taken over all the same. The editor of a
  fetching installation warns that changes there are overwritten and says when it fetched last
  (`Sync::lastText()`, in the user's date format: the last check, and if that brought no changes
  also the last one that did – `last_change` in `sync_last` – or that the last attempt failed).
  While the Pro functions are switched off the button shows the note of the Pro function `sync`
  (`data-mm-pro-button`), and a refusal of the server names its reason instead of a general error.
  The note has the button **Synchronise now** on its right (below the text in narrow windows; only
  for users who may reset everything, like the settings of the synchronisation): the same as
  **Fetch now** without saving the fields of the settings, with a spinner; when nothing changed it
  updates the sentence about the last synchronisation (`last_text` of the answer).
  **Fetch now** loads the page again when changes were taken over (result `changed`: layouts
  imported or deleted, settings), so the editor and the menus show them; with unsaved changes in
  the editor it asks first (own dialog, "Load again" / "Cancel" – then a hint), without changes it
  stays. The key is stored encrypted with
  GLPI's key; use https between installations. Self-signed certificates are refused unless
  **Allow self-signed certificates** is on (off by default: the source is not verified then, so only
  for the own network). The source has a button to copy the key and one for a new key; with a key
  there already, it asks first (the new key replaces it once saved, and the other installations
  cannot fetch until it is entered there). New keys need at least 32 characters (a shorter key stored before can be saved again unchanged). Redirects are not
  followed (the key would go along to another address): enter the final address of the source.
  GLPI's proxy is used with its login. Own menus, favorites and personal settings are never taken
  over, even if a source sends them; an empty source deletes the layouts brought from it, with
  **Also delete …** all shared layouts. The hash of the file includes a format number
  (`Sync::HASH_FORMAT`), so an update that imports more than before imports once again although the
  source did not change.
  Uninstalling removes the settings of the synchronisation (they are in the backup); restoring the
  backup brings back GLPI's automatic action and makes the next fetch import again, as does "Reset
  everything".
  **Layouts from the source are read-only** on a target (`Sync::isLocked()`: role `target` and the
  shared layout listed in `sync_imported`, also with "Fetch now" only): the editor treats them like a
  read-only layout (`data.sync_locked` = the reason; no tools, no dragging, no edit dialog) and locks
  the buttons that would change them – save, import, templates, reset, restoring a version, adding,
  cleaning up, choosing several, undo/redo – clickable with the reason (`lockSyncedLayout()`); the
  tabs of the appearance get the reason at their top with their fields locked. The note at the top
  names the source with a link to its editor (new tab) and "Stop the synchronisation" (settings, tab
  General). The server refuses `save`, `import`, `restore` and `reset` of such a layout, skips it as a
  target of "Copy to" and in "Import all" (`synced`); the synchronisation itself stores it directly.
  Switching the synchronisation off (role not `target`) makes them local and editable again.
- **Logo on a background image**: the editor warns if the appearance that applies has an own logo
  with a coloured background on a background image (`Appearance::logosOnImages()`; also an inherited
  one, and one stored before this was refused).
- **Menus hiding at the edge** (settings, tab Personal, each user for themselves): GLPI's menu, the
  extra menu, the header and the footer can each show only a strip of 2, 4 or 8 px; with the mouse
  on it the menu slides out (after a short pause, so passing by does not open it), lying over the
  content or pushing it aside, and hides again when the mouse leaves (also kept open by the keyboard
  focus or an open dropdown in it). It also slides out when the mouse leaves the window over its
  edge – with a strip of 2 px the mouse easily goes past it, e.g. onto a taskbar right below the
  window – and stays out until the mouse is back and moves away from it (`watchAutoHideEdges()`:
  the edge is found from the last movement of the mouse before it left, within 120 px of it). The
  footer only at the bottom edge of the window while it is fixed there (otherwise its strip is at
  the end of the page); the header likewise at the top while its strip is there. It glides in (a short pause, then 0.35 s braking towards the end). A menu
  on the right also opens when the mouse is on the scrollbar of the page, which covers its strip
  (`watchAutoHideEdges()` in `menumanager.js`: the browser reports the mouse there too), so 2 px work
  on every side. The strip shows the menu itself (GLPI's thin line beside the menu is left out, also
  while it is out – its shadow sets it off).
  While a menu is out, frames on the page (an embedded website) take no mouse – the browser reports no
  mouse events from inside a frame, so the menu would stay out –, and the tooltips of its entries
  are hidden with it. More room on small screens. Only with a mouse (`hover: hover`): on touch
  screens the menus stay as they are; GLPI's menu only where it is a column (from 992 px). The rules
  are in `public/css/autohide.css`; `AutoHide` builds the stylesheet of a user from the blocks of the
  menus chosen (`/plugins/menumanager/autohide.css`).
- The **hint about hiding** at the top of the editor ("Hiding only changes the menu …") has a button
  **Do not show again**, for the user who clicks it (personal setting `hiding_hint`). It stays hidden
  (saving the settings keeps it) until "Reset everything" or a new installation deletes the settings.
- **Title of the edit dialog**: when an existing section or entry is edited, its name follows the
  title in brackets and in normal weight, e.g. "Edit entry (Computers)"; new ones show only the title.
- **Messages** about a field stand right below it (`fieldError()` in `editor.js`), in the dialogs and
  the settings, e.g. a refused logo; only messages that concern no field stand at the top. A click on
  the preview of an own logo or background image chooses another file.
- **Take over the layout of** another profile (or of all profiles) of the same interface as a
  starting point.
- **Templates** for typical menus (free): *Service desk*, *Asset management*, *Tickets only*,
  *Administration* and, for the simplified interface, *Simple self-service* – loaded into the editor
  as a starting point (not saved, undo possible), built against GLPI's menu of the layout.
- **Who sees it?** (Pro): in the dialog of a section or entry, whether a user (oneself, or another
  user with one of their profiles and entities) sees it, and every reason why not. Another user
  only with GLPI's right to see users, and only users GLPI shows the caller (their entities); the
  choice of users lists only users with a profile in the caller's entities.
- **Clean up …** (Pro): unused, expired and broken entries of the layout with direct fixes.
- **What a version changed**: below the versions, who saved the chosen one and a short summary of its
  changes ("3 renamed, 1 added, 2 hidden").
- **Copy to …** (button at the top, between the settings and the reset button): the saved layout shown in the editor replaces the layouts of other profiles (or of
  all profiles) of the same interface, several at once; their former state stays in their versions.
  Tick boxes choose **what is copied** – main menu, user menu, header, footer, appearance, all by
  default –, so e.g. only the appearance goes to another profile; the rest stays as it is there
  (`Layout::withParts()`; own links get a new id if the target already uses theirs). A profile
  without an own layout starts from the layout that applies to it.
- **Appearance of the menus, part of the layout** (settings of the editor, tabs "GLPI menu", "User
  menu", "Extra menu", "Header" and "Footer"; saved with the layout by "Save", so it comes with its versions,
  export, "Take over" and "Copy to"): like the layout it is set **for all profiles, for a profile
  or for the own menu** – the layout chosen in the editor. Each tab has its own switch **Own appearance
  for this layout** (parts `Appearance::PARTS`: GLPI menu, user menu, extra menu, header, footer and
  the own CSS of the tab "Expert"; the parts switched off are stored in `inherit`): off, that part
  takes the appearance of the next level (own menu → layout of the profile → layout for all profiles
  → GLPI; `LayoutRepository::findAppearance()` puts the parts together level by level) and the tab
  hides its settings, with only a line saying where it comes from; the other parts stay as they
  are. A part switched off keeps its own values: `editor.js` keeps them while the dialog is open
  (`keptAppearance`, `keptValuesOf()`) and sends them with the layout, `Appearance::sanitize()` stores
  them, `withInherited()` never applies them (rendering, `appearance.css`, `versionKey()`, preview);
  switching the part on again fills its tab with them, also after saving and reloading. A layout
  with every part switched off stores no appearance, so nothing is kept then. Switched on without
  kept values (layouts saved before: their inherited parts hold GLPI's values,
  `appearance_defaults`), the
  inherited one is the start of its own, and its hint names what applies when it is switched off
  (`appearance_own_<level>`: GLPI, the layout for all profiles, of the profile or the own menu). An own menu started from the layout of the profile does not
  copy its appearance, so later changes of the profile's appearance reach it. The preview shows
  the appearance at once, GLPI after saving. Its settings: GLPI's logo, no logo or an **own logo** (a Pro function, key `logo`; PNG only,
  at most 2 MB and 50 million pixels, scaled down to 400 × 200 px). **Scrollbars** per part (`Appearance::SCROLL_PARTS`:
  GLPI's menu, the extra menu, the opened user menu, the menus opened from the header and the footer;
  one setting `<prefix>scroll` each: '' = automatic, else "<bar>,<track>,<narrow>";
  free): "Automatic" for everybody from `menumanager.css` (bar in the faded text colour of the part,
  `color-mix(in srgb, currentColor 35%, transparent)`, transparent track), own colours and narrow ones
  from the stylesheet of the appearance (`scrollbarCss()`: `scrollbar-color` / `scrollbar-width` plus
  `::-webkit-scrollbar` for Safari and older Chromium), part of the switch "Own appearance" of its tab
  (kept when switched off), shown in the preview of GLPI's menu and the extra menu. The logo must fit the menu: its edges must be
  transparent or have the background colour of the menu (a small difference is tolerated; with a
  background image in the menu, also one chosen later, it must be transparent),
  otherwise it is refused with the reason – a logo on a white rectangle would look wrong on a
  coloured menu. An own **background colour** of the menu (instead of the colour of each user's
  palette; the text colour follows, dark or light, and so do the colours of the current entry), a
  **background image** (PNG or JPEG, at most 5 MB and 50 million pixels, scaled down to 800 × 2400 px and stored again;
  it covers the menu, with an **overlay on the image**: a semi-transparent layer in the colour of
  the menu – usually dark – at 0, 25, 50 or 75 %, so the text stays readable, e.g. light text on a
  light image; the preview of the image in the settings shows where it is stored on the server
  as its tooltip, and a click on it chooses another file), the
  **font size** of the menu entries (12–18 px), and whether GLPI's button **Find menu** is shown
  (hidden, the menu search still opens with Ctrl+Alt+G) and whether its button **Collapse menu** is
  shown (only the button is hidden: the menu keeps its state, and with "Collapse and expand the
  menus together" the button of the other menu folds and unfolds both). The **extra menu** has the
  same settings of its own; its logo, background colour, background image and font size are
  **"Like GLPI's menu"** by default – it then shows what GLPI's menu shows (its logo, colour, image
  with its veil, font size) and follows later changes there; the image "like GLPI's menu" comes
  with the veil and text colour of GLPI's menu, also when the extra menu has an own colour (which
  then only shows where the image is transparent) – and both buttons are shown; "Logo of GLPI" there
  is GLPI's logo of the palette – or, on an own colour, GLPI's white or black logo that fits it,
  as for GLPI's menu on an own colour. The **position of GLPI's menu**: left (GLPI) or right
  (tab General). The right side applies where GLPI shows the menu as a column (windows from 992 px,
  left-to-right languages); users who chose the menu at the top keep it there.
- **Preview** with the header and the footer: above and below the menus, in their look, with their
  links and sections (the sections of the bars are not in the menus of the preview; the header
  names the parts of GLPI's top bar it holds; their captions name their height in px); limits of their links are checked for the profile shown.
- **Export and import** also adapt the own links of the user menu, the header and the footer: profiles,
  groups, entities, saved searches, forms, articles, documents and ticket categories are found again
  by their names, as for the sections.
- **Sections in the user menu**: "Show in the user menu" (dialog of a section, tab "Display") shows
  the section at the end of the user menu (top right) – a line, its name as a heading and its
  entries – instead of the main menu; like the sections of the footer it stays hidden in GLPI's
  menu (`MenuRenderer::USERMENU_CLASS`), so its pages keep their breadcrumbs. The preview shows it
  in the user menu. A user menu longer than the window scrolls itself (up to the bottom of the
  window; the sub-menus of profiles and entities then open inside it – `fitUserMenu()` in
  `menumanager.js`).
- **Entries of deactivated plugins**: an entry of a plugin that is installed but deactivated stays
  in the layout and is marked **Deactivated** (with the name of the plugin as tooltip) instead of
  "Not in GLPI's menu"; when the plugin is activated again, it is back at its place
  (`PluginMenu::inactiveEntries()`).
- **Deactivate a plugin** from the editor: a section or an entry added by another plugin (badge
  "Plugin: …") has a button that deactivates that plugin after a question pointing out that it applies at once,
  for all users (`SettingsController::deactivatePlugin()`, GLPI's own deactivation). Only for users
  with GLPI's right to change the configuration; never the Menu Manager itself. The page is loaded
  again afterwards (unsaved changes of the menu are lost – the question says so).
- **Back to the top**: once the editor page is scrolled down, a round button at the bottom right
  (above a fixed footer) scrolls back to the top and puts the cursor into the search.
- **To the start of the editor**: an arrow at the end of the row of **Save** (`#mm-editor-top`,
  `editorTop()`), faded in once the row "Find entries" is scrolled out of view (its room is always kept,
  so the row does not move); it scrolls back to that row – not to the top of the page – below GLPI's
  sticky top bar and a fixed header (smoothly, at once with reduced motion) and puts the cursor into
  the search.
- **Waiting message**: until the editor has drawn the menu, its place shows "The menu is being
  loaded …"; if that does not happen within 20 seconds (e.g. a script could not be loaded), an
  error with a link to reload the page instead.
- **Footer**: the section **Footer** at the bottom of the editor (like the user menu: not moved or
  deleted) arranges a bar at the end of every page of GLPI with its links **next to each other**:
  own links (also with limits to profiles, groups, entities and a period), separators (a thin line;
  with a name a small heading) and **whole sections of the main menu** – with "Show in the footer"
  in the dialog of the section (tab "Display") or by dragging a section onto the footer; **entries**
  of the main menu can be dragged into the footer too (an entry of GLPI becomes an own link to its
  page and stays in its section; an own link moves). Such a section is shown in the footer instead
  of the main menu; its button opens its entries **upwards** (a copy of the section as arranged in
  the editor; in the main menu it stays hidden, so the breadcrumbs and buttons of its pages keep
  working, see `MenuRenderer::FOOTER_CLASS`). Buttons in its header: **hide** (eye; its sections are
  in the main menu again), **fix** (pin: always at the bottom of the window – `position: sticky`
  at the end of GLPI's page area, so it keeps its own room; GLPI's bars that stick to the bottom
  themselves – the buttons of tickets, changes and problems, the pager and the actions of lists –
  stick above it instead of below it, and tickets get the height of the window less the footer, as
  GLPI does for its debug bar; with the footer hiding at the edge only its strip is kept free; not
  fixed: at the end of the page), and the **alignment** of the links (left, middle, right, spread –
  spread by default). The arrows button puts it **over the whole width of the page** for many links
  (`full`, default: between the menus): GLPI's menu and the extra menu then end above it
  (`--mm-footer-side`, following the bar while it comes into view).
  Part of the layout (`footer`, see `Footer`), so it applies like the layout (all profiles, a
  profile, own menu); an empty footer is not stored and not shown. Its **appearance** (settings, tab
  **Footer**): background colour (grey by default, like GLPI's menu, like the extra menu, like the user menu or an own
  one; the text colour follows), background image with a veil, font size and **height** (24 to
  64 px, default 40; other values are adjusted in the field, with a message) – like the user menu. The colour, image and font size of footer and header are
  set by `appearance.css` with `body .mm-footer` / `body .mm-header`: that stylesheet is linked in
  the head before `menumanager.css`, whose grey default would otherwise win.
- In **narrow windows** the links of the header wrap into further rows (also the breadcrumbs inside
  their entry), so all of them stay visible down to phones; the room GLPI's top bar keeps until the
  header is built is its height on the last visit (cookie, `MenuHook::headerReserve()`), so the
  extra rows cause no jump. Header and footer are not printed.
- **Header** (a Pro function as a whole, key `header`, see Pro functions): the section **Header** at the very top of the editor (above the user menu; not moved or
  deleted) arranges a bar **above GLPI's top bar** (the bar with the breadcrumbs, GLPI's search and
  the user menu) – the sister of the footer, with the same links, separators, sections of the main
  menu (with "Show in the header" in the dialog of the section or by dragging; they open
  **downwards** there, in the main menu they stay hidden – `MenuRenderer::HEADER_CLASS`) and the
  same buttons for eye, pin (fixed at the top of the window; GLPI's sticky top bar then sticks
  below it) and alignment (spread by default, as in the footer). It stands **between GLPI's menu and
  the extra menu**, never over them (also folded, or with GLPI's menu on the right); the arrows
  button puts it **over the whole width of the page** for many links (`full`): both menus then start
  below it (`--mm-header-side`, following the header when it scrolls away). The **pencil** of the
  header, the footer and the user menu opens the settings on the tab of their appearance. Its header also has a button for each **part of
  GLPI's top bar** – **breadcrumbs**, **search**, **user menu** –: added, `menumanager.js` moves
  that part (not a copy, so all its functions keep working) from GLPI's top bar into the header,
  where it can be arranged among the links (the user menu in the left half of the header opens to the
  right of its button, slides in from the left with its little arrow on the left, and its submenus
  open to the right – it would reach over GLPI's menu otherwise); the button "Create" of the quick search stands right
  of the search as in GLPI, without the search in the header before the user menu. The search field
  stays low (at most 36 px, less in a lower header), the user menu has a smaller picture and tighter
  lines there, so a slim header is possible. A button at the search in the editor (`search_expand`)
  shows only its **magnifier**; a click opens the field, left empty or with Escape it closes again –
  off by default, and GLPI's own top bar is not touched. Own links with an icon, sections of the
  menu, the breadcrumbs and the user menu in the header – and own links and sections in the footer – have a button
  **Icon only** (`icon_only`, see `Footer::canBeIconOnly()`): only their icon shows, the name becomes
  the tooltip (with the description of a link after it) and stays in the page for screen readers.
  Breadcrumbs keep the text of a part without an icon (e.g. the name of an object); the user menu
  keeps the picture or initials of the user, profile and entity go into its tooltip. Not for the
  search (it opens with a click anyway). Like in GLPI these parts show only in wide windows (in narrow ones GLPI has the
  user menu in its sidebar). In GLPI's horizontal layout the header takes only the user menu (the
  wide copy); breadcrumbs, search and "Hide GLPI's top bar below" have no effect there, and GLPI's
  main menu is never hidden or moved. The closed search field ("opens with a click") is out of the
  Tab order until it is opened. The button **Hide GLPI's top bar below** leaves only the header – only
  once the user menu is in it (else a message says so: without GLPI's top bar it is the only way to
  change the profile or the entity and to log out); taking the user menu out shows GLPI's top bar
  again (`Header::hidesGlpi()`; `menumanager.js` hides it only after the user menu really got into the
  header). With **all three parts** in the header GLPI's top bar goes by itself, as nothing is left in
  it. The links of the page after the breadcrumbs ("Add", "Templates", the star of the favorites) move
  with the breadcrumbs; with GLPI's top bar hidden and the breadcrumbs not in the header they
  stand at the end of the header. In any case GLPI's top bar is shown only while something can be seen
  in it, at every width of the window (`watchGlpiBar()`), never empty. It applies where GLPI shows its menu as a column; with the menu at
  the top GLPI's bar holds the menu itself and stays. Part of the layout (`header`, see `Header`);
  an empty header is not stored and not shown. Its **appearance** (settings, tab **Header**):
  background colour (**Light (GLPI)** by default, like the user menu; also like GLPI's menu, like the extra
  menu, like the user menu or an own one), background image with a veil, font size and **height**
  (32 to 64 px, default 48; adjusted like the footer's).
- **User menu** (top right: profile and entity, debug mode, language, help, about, my settings,
  logout; changed with the layout – right "Update", or "Own menu" for the own one): the section **User menu** at the top of the editor – grey,
  while the sections of the main menu are blue –, which cannot be moved; collapsed by default
  (it is changed less often), opened with its arrow like the other sections (remembered; the
  lists of the sections glide open and shut with the duration and curve of the menus hiding at the
  edge, `foldAnimated()` in `editor.js`, not with "reduce motion" of the system). Its entries of GLPI can be moved, renamed (not "Profile / Entity"
  and "Language": they are choices), given other icons and hidden; own links (also with limits
  to profiles, groups, entities and a period) and separators or headings can be added. **Help**
  opens GLPI's help page (GLPI: Setup > General, "Standard interface help link" / "Simplified
  interface help link") **in the same tab** (default, as GLPI), **in a new tab**, **embedded in
  GLPI** (iframe on a page of GLPI, `/plugins/menumanager/help`; like an embedded own link with the
  page options "Hide the navigation", "Collapse the menus", "Hide the menus" and "Hide the footer" – `?mm_view=…` –
  and the switch for the line "Open in a new tab" above it, `bar`; `UserMenu::sanitize()` keeps
  them only while it is embedded),
  **in a dialog** over the page (Bootstrap modal almost as high as the window, the help in an
  iframe, "Open in a new tab" in its header) – both only if that website allows it; GLPI's own
  documentation, the default address, does not – or **in a pop-up window** (two thirds of the
  screen; a new tab if the browser blocks pop-ups). Entries
  stay in their menu (none between the user menu and the main menu). Part of the layout, so it
  applies like it (all profiles, a profile, own menu); GLPI's own user menu is not stored. GLPI
  builds this menu without a hook: menumanager.js arranges GLPI's elements as set (meta
  "menumanager-usermenu") – in every copy of it, since GLPI puts the menu into the page twice (sidebar
  for narrow windows, header for wide ones); entries of a newer GLPI it does not know stay at the end. Its
  **appearance** (settings, tab **User menu**, part of the appearance of the layout): the **background
  colour** – **Light (GLPI)**, the default, **like GLPI's menu**, **like the extra menu** or an own one
  (the text colour follows, dark or light) –, a **background image** – none (default), like GLPI's
  menu or like the extra menu (with the veil and colours of that menu) or an own one (as for the
  menus, with an overlay in its colour at 0, 25, 50 or 75 %) – and the **font size** of its entries
  (GLPI's, like GLPI's menu, like the extra menu, or 12–18 px) – no logo and no settings for
  flyout menus or buttons. "Like the extra menu" is offered (right after "like GLPI's menu") only
  while the extra menu is switched on in the personal settings; a choice stored before stays.
  With an own colour, what is inside the user menu follows it (`Appearance::userMenuControlsCss()`):
  GLPI's language choice (select2 field, its opened list and search, chosen and highlighted
  option), other fields, the menus opened from it (profiles, entities) and hover and focus, in
  shades mixed from its colour and text colour. The rules aim at the list of the user menu by its
  place (`.user-menu > .dropdown > .dropdown-menu`), so they also apply while it opens to the right
  in the left half of the header (menumanager.js takes `dropdown-menu-end` away there).
- **Menus shown next to the folded menu** (the entries of a section while GLPI's menu or the
  extra menu is folded), per menu: in the **colour of the menu** (default, also for GLPI's own
  menu – GLPI shows them light), **like GLPI** (light, the colours of the menu swapped) or an
  **own colour** (the text colour follows).
- **Image store**: own logos and background images are uploaded as soon as they are chosen in
  the settings (checked there: type, size, pixels, malicious code, a logo against the colour of its
  menu; `POST /plugins/menumanager/appearance/upload`) and kept in
  `files/_plugins/menumanager/images/`, named readably after their kind and the name of the uploaded
  file: `<kind>-<name>.png|.jpg` with the kind `logo`, `background` or `text` (image in a formatted
  text) and the file name in lower case ASCII (umlauts as ae/oe/ue/ss, other characters as "-", at most
  60 characters, `image` if nothing is left), e.g. `logo-firma-gmbh.png`; served by
  `/plugins/menumanager/image/<name>` (the plugin adds the version of the file, `?v=<hex>`, so a
  replaced file is loaded again; texts and own CSS accept the address with it and store it without).
  An image with the same content as a stored one takes the name of
  that file (stored once, also when used by several layouts or versions); another image with a name
  already taken is numbered (`logo-firma-2.png`). Images stored by earlier versions keep their names
  (the SHA-1 of their content, `<40 hex>.png|.jpg`) and stay valid. The appearance refers to them by
  their name. Images no layout or version uses any
  more are removed when a layout is saved or deleted (after a day: an upload may still wait for
  "Save"). The export of a layout carries its images (base64); the import checks them like uploads
  (old SHA-1 names also against their content). An imported image whose name is taken here by another
  image is stored under a free name (or the name of a file with the same content), and the references
  in the appearance, the own CSS and the formatted texts are changed to it – without its image a layout
  shows none.
- **Usage statistics** (settings, tab General; on by default): how often each menu entry was
  clicked, as a sum per entry for all users together – nothing about who clicked or when. The
  editor shows the number next to each entry of the shared layouts ("12×"; dimmed for 0), so
  admins see what nobody uses and could be hidden, and what belongs at the top. **Reset counts**
  starts a new period (the hint says since when). Clicks in GLPI's menu and in the extra menu
  count (also on their sections shown in the header, the footer or the user menu), also with the
  middle button, and on the own links of the header bar and the footer bar and the entries of the
  user menu (own links and GLPI's, not the choices of profile and language; the editor shows their
  number too; they carry their key as `data-mm-k`, see `Footer::render()`, `UserMenu::render()`,
  kept for the page by `Stats::rememberBarKeys()` – they do not count for "Frequently visited",
  which shows pages of the menu); favorites and recently viewed objects do not, wherever they are
  placed (they are the user's own, not entries of a layout; "Frequently visited" counts its pages
  there too). Clicks are
  counted per profile (the profile the user works with): the layout of a profile shows the clicks
  of that profile, the layout for all profiles those of all together; the tooltip of the number
  says which and the day of the last click. The unused entries are a group of
  **Clean up …** (while counting): "Not clicked since" (a date from the start of the counting to
  today, `editor.js` `cleanupSinceField()`) – at the start of the counting the list of the server
  (`Cleanup`: never clicked), for a later day found in the editor from the days of the last clicks
  (`unusedSince()`, not separators, not the entry of the Menu Manager, not in hidden sections); "Hide"
  per entry or "Hide: all" – "Undo" takes it back, "Save" keeps it. (The former eye button "Hide
  unused entries" above the list is gone.) At most 2,000
  entries are counted; only clicks on entries of the menu the user was shown count (`Stats::rememberKeys()`
  keeps their keys in the session, made-up keys are ignored), not those on GLPI's breadcrumbs; two first
  clicks at the same time are both counted (one statement, `INSERT … ON DUPLICATE KEY UPDATE`).
- **Help search** (field at the top of the help, sticky; an X inside the field – "Clear the search",
  shown only while something is typed – empties it at once and keeps the cursor there; a "?" or a
  reference in the help ends a search first: field emptied, results and marked words gone, the part
  asked for shown and scrolled to; `editor.js` `helpSearch()`, set up once the
  page is read, as the help comes after the script): chapters (their introduction), sections,
  sub-headings and questions, found by title and text as typed (200 ms pause; all words must occur;
  lower case, "ä/ö/ü/ß" as "ae/oe/ue/ss", accents left out – `helpFold()`), titles first, at most 40,
  each with a piece of text around the first word, the words in `<mark>`; a result opens its part
  (`openHelp()`, the scroll leaves room for the field) and marks the words there; "No results";
  ↓ / ↑ / Enter, Escape empties the field (a second one closes the help); the number of results for
  screen readers (`aria-live`). The search also works while the help lies next to a dialog: a `focusin` inside the
  help does not reach the document (Bootstrap's focus trap of the open dialog listens there and put
  the cursor back into the dialog, so nothing could be typed in the help). Every "?" of the plugin lands on a heading (chapter, section,
  sub-heading of a paragraph with `title`, or a question): `tools/check_help_keys.py [plugin]
  [rendered editor page]` lists the keys and fails if one does not.
- **Suggestions of the browser in the edit dialog**: the free-text fields (name and its translations,
  address, tooltip, mark, link in the text) have a `name` (`menumanager_label`, `menumanager_url`, …) and
  `autocomplete="on"` and lie in an own form `#mm-f-form` (inside the dialog, outside `#mm-form`, so
  nothing is nested or sent). Browsers only remember typed values when a form is submitted:
  `editor.js` `rememberDialogInput()` submits it when the dialog is applied (button or Enter) and a
  `submit` listener cancels it, so the page stays. Firefox records each submission, Chrome only the
  first one of a form element per page – so the fields are first moved into a new, identical form
  element (the same fields, so what the user typed counts as typed). Search and filter fields, the
  shortcut, the user search and the source of the text have `autocomplete="off"`. Checked with
  Chromium ("Web Data", table `autofill`) and Firefox 151 (`formhistory.sqlite`).
- **Pinned help** (pin button in the header of the help, `editor.js` `helpPin()`; only in windows of at
  least 992 px, the button is hidden below): the help stays open as a side panel on the right –
  `<body>` gets `mm-help-docked`: a `margin-right` of `.page` (not a padding of `<body>`, which
  Bootstrap rewrites while a dialog is open – the page jumped behind the help), the parts fixed at the
  right edge moved left by the width of the help (extra menu column and its stand-in, GLPI's menu on
  the right, toasts, "Back to the top") and the width of Bootstrap's `.modal` boxes end the page and
  every dialog left of the help (both usable, the help without backdrop above them; opening or
  closing a dialog moves nothing);
  a "?" only scrolls it to its part, a click outside and Escape outside the help no longer close it
  (Escape in the help and its close button do). The left edge changes the width (dragged, or ← / →
  on it; 320 px to 60 % of the window, default 26rem). Pinned, open and width are kept in the
  browser (`localStorage` "menumanager.help-pin"); a pinned help that was open comes back with the
  page, without sliding in. In narrower windows the help lies over the page as before.
  The extra menu decides by the room left of the docked help whether it is a column: below its width
  ("Extra menu as a column from", e.g. 1400 px) it is no column there and its sections are in GLPI's
  menu again, as in a window of that width (with the hint above the editor). Media queries cannot
  use classes or variables, so `editor.js` (`fitPanelColumn()`) adds the width of the help to the
  number of the column's media rules in the browser's copy of `panel.css`, `appearance.css` and
  `autohide.css` (CSSOM `media.mediaText`, e.g. `(min-width: 1400px)` → `(min-width: 1816px)`) –
  live while the help is docked, undocked, closed or made wider or narrower, and put back when it is
  not docked. Rules with the same number that place GLPI's menu itself (width 992 px) stay as they
  are. On a page load the restored help is docked and the column decided in the same step, before
  Bootstrap slides the panel in; as the help itself, this happens only once the plugin's scripts run
  at the end of the page, so a page painted before shows the column (or its stand-in) for that moment.
- **Reset everything** without uninstalling: deletes all layouts with their versions, the own menus,
  favorites and recently viewed objects of all users, the settings of the editor, the usage
  statistics and the appearance with the own logos and background images –
  GLPI shows its own menu again, as after a new installation. The rights of the profiles stay.
- **Extra menu** (per user; German "Zusatzmenü", internally "side panel"; a Pro function, key `panel`, see Pro functions): sections with "Show in
  the extra menu" (switch in the dialog of a section, in any layout) are shown in an own menu
  instead of GLPI's menu, for users who switched it on in their settings (tab Personal, always
  shown). Saving a layout with a newly marked section switches it on in the settings of the user
  who saves it. A marked section is always shown there, also if it is in the user menu, the header
  or the footer as well. In windows
  from 1400 px (setting of each user, tab Personal: 992, 1200, 1400 or 1600 px; `panel_width`, the
  stylesheets then come from the plugin with this number) it is a column on the other side of GLPI's menu – on the right, or on the left when
  GLPI's menu is on the right; from 992 px below that width the sections stay in GLPI's menu (a hint in the
  editor says so); below 992 px
  (GLPI's menu behind its button) a button left of the user menu, in the style of GLPI's menu
  button, opens it from the bottom (its room is kept free from the start, so nothing moves when the
  page has loaded). Opening a section lets its entries slide in from the left, as in GLPI's menu.
  Its sections stay as the user left them when a page is loaded (remembered in the browser): the
  section opened last is open (the section of the current page wins, as in GLPI's menu); if the
  user closed it, all stay closed – also when the menu is folded and unfolded. At the bottom of the column, **Collapse menu** folds it like GLPI's menu (70 px, only the icons, the logo smaller – GLPI's
  logo as its "G", an own logo scaled down;
  the entries of a section open next to it, in the colours of the flyouts of GLPI's folded menu;
  animated like GLPI's menu); this is remembered for
  the user. Personal setting **Collapse and expand the menus together**: "Collapse menu" in GLPI's
  menu or in the extra menu folds or unfolds both, and the extra menu follows the state GLPI keeps
  for its menu (GLPI's own preference). Folding is immediate: GLPI's own "Collapse menu" changed the
  page only after the server had stored the new state – right after a page was loaded, with other
  requests of the page still running, often a second or more later (PHP works on the requests of
  a session one after the other); `instantFold()` in `menumanager.js` changes the page first and
  stores it afterwards (back if that fails). While the menus move, the header and the footer set
  their measured heights on the page only when they change (`setBodyVariable()`), so the animation
  runs smoothly. The extra menu is a Pro function: after the trial without an unlocking its state is
  frozen also per user – "Extra menu" and "Extra menu as a column from" in the settings are locked
  and the server keeps the stored values. At its top, GLPI's **Find menu** opens the menu search as in GLPI's menu. In narrow
  windows the extra menu lies above the page (dimmed behind it; GLPI's top bar scrolls with the
  page – no setting any more). GLPI's
  menu and the extra menu are never open together there: opening one closes the other (else the
  open GLPI menu would fill the fixed top bar and hide the extra menu). With GLPI's menu on the right, its button is
  right of the user menu. With GLPI's menu on the right, the narrow header is mirrored too: GLPI's menu button on
  the right, the user menu on the left – which then opens to the right of its button and slides in
  from the left, and whose profile and entity choices open to the right.
- **Automatic backup**: before the plugin is uninstalled (GLPI then drops its tables) and before
  "Reset everything", everything it stores is saved to `files/_plugins/menumanager/backup.json`:
  layouts, versions, own menus, favorites, settings, appearance with the own logos and background
  images (also the personal ones of the users, restored for users who still exist) and the rights
  of the profiles for the Menu Manager. GLPI's installation cannot ask anything, so nothing is
  restored by itself: after a new installation the editor shows a hint with **Restore** (replaces
  what is stored then) and **Discard**. If restoring fails, the message says why: the backup is gone
  (restored or deleted meanwhile, e.g. in another tab), the file cannot be read, or the database
  refused a row (its message and the part that failed; tables, configuration and rights are rolled
  back together and the file is kept). The backup before is kept as `backup-previous.json` (only
  that one; **Discard** deletes it too). An empty state (nothing stored) never replaces a backup. "Reset everything" stops without deleting anything if the backup cannot be written;
  uninstalling cannot be stopped, so it writes the failure to `files/_log/menumanager.log` and shows
  an error. Only the newest backup is kept. To remove the plugin
  completely, discard the backup before uninstalling, or delete the file afterwards.
- **Help** in the editor: a **"?"** next to every option that needs explaining – in the edit dialog,
  the settings, the header and the footer and the smaller dialogs (`help_button.html.twig`) – opens
  the help right at the section about it. The button **Help** with the question mark (framed, at the end of
  the row of tools, after **Add section**) opens a side panel with chapters
  (getting started, arranging, links, layouts, favorites, versions, appearance, rights, questions;
  "Appearance and settings" divided by the tabs of the settings, each with its own anchor
  `mm-help-appearance-<tab>`, which the "?" of each tab opens),
  linked from the messages it explains ("More in the help" after a hint or an error: toasts,
  errors in the dialogs and the settings, messages of the server – there as
  `/plugins/menumanager/config?help=<chapter>`, which opens the editor with that chapter),
  translated like the rest of the plugin; the "?" in the dialog of a link and in the settings opens
  the matching chapter next to the dialog. A click outside the panel or **Escape** closes it (not
  while it is pinned, see "Pinned help") – with
  a dialog open, Escape closes the help first and the dialog only with a second Escape. The button
  opens the chapter the user opened last (remembered in the browser); a "?" of a dialog always opens
  its own chapter, which is not remembered. An opened chapter scrolls gently to the top of the
  panel (without motion when the system asks for reduced motion). A "?" of an option that has its
  own paragraph in a section (e.g. "Extra menu as a column from", the key of the synchronisation,
  the line above an embedded website) scrolls exactly to that paragraph (`{key, text}` in
  `help.html.twig`, anchor `mm-help-<key>`), and the part reached is tinted for a moment. Wherever a
  text refers to another part of the help, the words are a link to it (`[[<key>|<words>]]` in the
  texts and their translations, made links by `linkHelpReferences()` in `editor.js`; a part the user
  does not see stays plain text), which opens its chapter and scrolls there gently. Chapters and
  sections have clearly larger headings (22 / 21 px), the sections about one field bold at 18 px.
  Places in GLPI the help names are links too (`[[glpi:<key>|<words>]]`): they open in a **new tab**
  (the editor may have unsaved changes), marked by a small symbol, bold and not underlined. Their
  addresses come from the server (`ConfigController::glpiLinks()`, editor data `glpi_links`, built
  with GLPI's helpers such as `CronTask::getFormURLWithID()` or `Profile::getSearchURL()`, so they fit
  GLPI 11 and 12 and sub-folders), only where the user may open the place (`::canView()`); else the
  words stay plain text. Linked: Setup > General (`config`, help link of "Help"), the saved searches
  (`savedsearches`, number of results), My settings / GLPI's preferences (`preferences`, own menu,
  side of the menu), groups and entities (`groups`, `entities`, limits), the automatic action of the
  synchronisation and the list Setup > Automatic actions (`synccron`, `crontasks`; also in the
  settings, tab General), Administration > Profiles (`profiles`, rights), the users (`users`, users
  set up of a licence) and Setup > Plugins (`plugins`, the editor when its entry is hidden).
- **Rating of the help**: below every chapter, every section (each with its own key; in a chapter
  with sections the stars of the chapter stand below its introduction) and every question of the
  FAQ, "Was this helpful?"
  with **1 to 5 stars**. 5 stars are only stored. With fewer, a dialog asks what was missing,
  unclear or wrong: points to tick, several at once (hard to understand, too long, too short, contains
  mistakes, does not match the plugin (any more), cannot be carried out, does not work) and a comment –
  at least one point or the comment is needed – and offers name and e-mail address (optional, only for
  an answer); **Send** sends the points ticked and the comment with the rating to **developer-labs.com**,
  the developer of the plugin, together with the versions of the plugin and of GLPI, the language and
  the part of the help (its title and key, e.g. "Arranging the menu (arrange)") – directly from
  the browser, without cookies or other data of GLPI. Cancel stores and sends nothing. Every rating is
  stored per user and shown below the chapter ("Your rating: 3 of 5 was sent to the developer
  (date)", in green so it stands out, readable in light and dark palettes; "… was not sent (date)";
  5 stars only "Your rating: 5 of 5 (date)"); a click on the stars rates again. The receiver answers only when the e-mail went out
  (if the mail server refuses it, it goes to the support address of the developer instead): then a
  message thanks for the feedback. If the comment cannot be sent (no connection to the internet, or
  the mail server refused it), an error message says so and the rating is stored as "not sent".
- **Gentle showing**: parts of the editor and its dialogs that appear or go away (the bar of
  multiple selection, options that depend on others, messages, previews) glide in and out within a
  quarter of a second (`smoothToggle()` in editor.js: height, spacing and opacity; inline parts fade)
  instead of popping up – at once where the system asks for less motion (`prefers-reduced-motion`),
  while they cannot be seen anyway (e.g. a dialog filled before it opens) and in the UI tests (class
  `mm-no-motion`).
- **Multiple selection** (a tick box with its name at the start of the toolbar of the menu, in place of
  its title): a box in front of every entry; the bar
  above the list then **hides**, **shows**, **moves** into a section or **deletes** (own links and
  separators only) all chosen ones at once ("All" / "None", "Done" ends it). Undo works for it too.
  **Set properties…** opens a dialog with a few common properties for all chosen entries, each
  "Leave as is" until it is chosen: how they open (same tab, new tab, embedded – Pro), the profiles
  (add, remove or replace the chosen ones), "Only for these groups" (Pro, the same three ways), the
  period "Visible from … until …" (Pro: set or remove), the mark with its last day (set or remove),
  the text colour (set or remove) and removing the keyboard shortcuts. Each is applied only where the
  edit dialog would allow it (the same functions: `nodeRules()`, `targetChoices()`,
  `pageOptionsApply()`, `checkPeriod()` in `editor.js`) – e.g. profiles, groups and the period only
  for own links and separators (the profiles only in the layout for all profiles), "Embedded" only
  for own links to other websites, e-mail and phone links only in the same tab, the mark only for
  entries in sections. A message counts the result ("Changed entries: 7, skipped: 2 (not possible
  for entries of GLPI)"). One change for undo and saving; the Pro parts carry their badge and are
  locked while the Pro functions are switched off. The parts of GLPI's
  top bar in the header (breadcrumbs, search, user menu) have no box: none of these actions applies to
  them – they cannot be hidden, moved into a section or deleted, only taken out of the header.
- **Keyboard and touch**: **Alt+↑ / Alt+↓** on an entry moves it one place, at the start or end of its
  section on into the section before or after; **Alt+Shift+↑ / ↓** straight into the section before
  or after; on a section the section moves. On touch screens the grip is dragged with a finger
  (Pointer Events), and the buttons are larger. More than one option of the page an entry opens is
  shown as one badge "Options (2)" with the options in its tooltip.
- **Undo and redo** (arrow buttons above the list, **Ctrl+Z** / **Ctrl+Y** or Ctrl+Shift+Z, not
  in text fields and not while a dialog is open): every change since the editor was opened, up to
  100 steps, kept in the browser until the page is left.
- **Comfort in the editor**: **Duplicate** (copy icon) puts a copy of an own link or separator
  right below it ("(copy)" behind its names); **Ctrl+S** saves (as "Save"; not while a dialog is
  open); the **search** above the list says when nothing matches, with **Clear the search** (also
  Escape in the field). Keyboard: after ↑, ↓, the eye, "Apply" etc. the focus stays on the same
  button of the same entry (the editor is drawn anew after every change); moves are announced for
  screen readers ("Tickets: position 3 of 8"); the icon grid has one tab stop and is moved in
  with the arrow keys (Home/End); questions that delete or reset put the cursor on **Cancel**; a
  drag that is cancelled (Escape, dropped outside the editor) puts the item back. The button at the
  top, next to the choice of the layout and the gear, says in its tooltip what it does ("Delete own
  layout", "Delete my own menu", "Reset to the menu of GLPI").
- **Quick search (Ctrl+K)** on every page of GLPI (`palette.js`): one field that finds the entries of
  the menu as arranged – also favorites, recently viewed objects and the extra menu – by their name
  (best match first; also the letters in order, e.g. "tkt"), opens a ticket by its number ("#1234" or
  "1234", with the right to see tickets) and offers actions the user may do in the standard
  interface ("Create ticket", "Create problem", "Create change"). It also finds the sub-pages of the
  entries (e.g. "Computers – Templates", "Escalade – Setup"; see "Sub-pages as links"). ↑ / ↓ choose,
  Enter opens, Escape closes. Its texts and actions come with the meta tag `menumanager-palette`
  (`MenuHook::paletteSettings()`).
- **Menu search**: GLPI's "Find menu" (Ctrl+Alt+G) shows the menu as arranged – renamed, without
  hidden entries, with own links.

- **Uploaded files checked for malicious code** (`UploadScan`): own logos, background images and
  imported layouts are refused when they contain PHP code (also `__halt_compiler`, PHAR archives),
  JavaScript or HTML (an image can at the same time be a valid PHP or HTML file, a "polyglot"),
  calls such as `eval(` or `base64_decode(`, code in the compressed text chunks of a PNG
  (zTXt, iTXt) or an archive appended after the end of a PNG. Only signs of at least five characters
  are searched in images, so compressed image data does not match by chance (checked against
  31,676 real images: no false alarm). With **ClamAV** on the server (`clamdscan` or `clamscan` in
  `/usr/bin` or `/usr/local/bin`, or the path in the constant `PLUGIN_MENUMANAGER_CLAMSCAN` in
  GLPI's `config/local_define.php`) every upload is scanned by it too. Refused uploads are noted in
  GLPI's log `files/_log/menumanager.log` (with the user's id). Images are stored again by GD
  anyway, which keeps only the pixels. ClamAV is started directly (no shell), may take at most
  60 seconds (then it is stopped and the file counts as not scanned) and its answer is read up
  to 64 KB.
- **Limits against overload** (each checked while the data is read, not afterwards):
  - a layout is stored up to **4 MB** (its JSON, `LayoutRepository::MAX_LAYOUT_BYTES`); a request
    of the editor with one layout is read up to 8 MB, a file of **Import** / **Import all
    layouts** up to 64 MB (`ConfigController::MAX_*_REQUEST_BYTES`) – larger ones are refused
    before they are read;
  - an imported or synchronised file brings at most **500 images** of together **48 MB**
    (`Appearance::MAX_IMPORT_IMAGES`, `MAX_IMPORT_IMAGE_BYTES`); the images beyond are left out;
  - the **image store** holds at most **50 MB** (`Appearance::MAX_STORE_BYTES`): beyond it, images
    no layout uses any more are removed and, if it is still full, no new image is taken (upload,
    import, synchronisation) with a message saying so;
  - at most **50 named versions** per layout (`LayoutRepository::MAX_NAMED_VERSIONS`; unnamed ones
    are limited by the setting "Versions kept");
  - the answer of the **synchronisation** source is read up to **32 MB** unpacked
    (`Sync::MAX_ANSWER_BYTES`), so a small compressed answer cannot unpack to gigabytes; an error
    answer of the source is named only by its HTTP status (not with the start of the page);
  - the **backup** is written piece by piece (each row and image on its own), so it needs little
    memory however large the installation; what it holds is kept in a small file
    (`backup-info.json`) that the editor reads instead of the backup;
  - numbers of results of saved searches follow GLPI's rule for "Count: Auto": a search slower
    than GLPI's `max_time_for_count` is not counted (one run to measure a search not measured yet).
- **Embedded websites** (and the help in a dialog) run in an iframe with `sandbox`: scripts,
  forms, pop-ups and downloads work, but the website cannot navigate GLPI's page (e.g. replace it
  with a fake login page) and cannot write to the clipboard. Pages of this GLPI as link targets
  may not contain `.` or `..` parts (also written `%2e`), which would lead out of GLPI's folder.
- **Support request** (settings, tab **Info**; users with the right **Update**, as the data names
  the plugins and the server; only with a paid unlocking of the Pro functions, see Pro functions –
  without it the button says so and links the issues on GitHub for real bugs): a dialog asks for the problem, name and e-mail address (required) and
  shows the data sent with it, read-only: versions of the Menu Manager and GLPI, GLPI's instance ID
  (`Telemetry::getInstanceUuid()`, to tell requests of the same installation apart), PHP and its limits and
  extensions, operating system, web server, database, time zone, interface and language, all plugins
  of GLPI with their versions and states, the main settings of the Menu Manager (`SupportInfo`) and
  of the browser (user agent, languages, screen and window, time zone, the path of the page). The
  user must agree that this data is sent. The browser sends it to developer-labs.com
  (`https://developer-labs.com/php/support.php`, without cookies; another address in
  `config/local_define.php`: `define('PLUGIN_MENUMANAGER_SUPPORT_URL', '…');`) and waits **5
  seconds** for the answer: the support ID, and – when the receiver reports it – that an automatic
  confirmation of receipt was sent by e-mail. Without an answer in time (or with an error) the user
  can send it again, with what was entered.

### Good to know

- **Hiding is not a permission.** It only changes the menu; the pages stay reachable through their
  address and other links. To deny access, change the rights of the profile.
- A section of GLPI without entries and without a page of its own (e.g. "Plugins" while no plugin
  adds anything to it) is not shown by GLPI and therefore not listed in the editor either – unless
  entries were moved into it. Sections with a page of their own but no entries (e.g. "Home" in the
  simplified interface) are single links.
- Pages of moved or hidden entries keep working as before: the **breadcrumbs** show the section the
  entry is in now, and the **buttons** next to them (Add, Search, templates, …) stay.
- The editor itself is listed in **Setup > Menu Manager**; it can be moved, renamed and **hidden**
  like any entry (also with its section) and always opens the editor (no other page; applied
  whenever a layout is saved, also on import or restore). For users who may open the editor (right
  "Read", or only "Own menu" – then for the own menu, also in the simplified interface), its
  **symbol next to "Collapse menu"** at the bottom of GLPI's menu (after the text; in the extra
  menu before it, mirrored with GLPI's menu on the right; folded above the arrow, so the arrow
  stays where it was clicked) opens it too, so it stays reachable when
  the entry is hidden. Hiding "Collapse menu" in the appearance hides only the button, the symbol
  stays. It is also reachable through **Setup > Plugins > Menu Manager**.
- Changes of a layout apply immediately after saving, without logging in again – but only where
  no other layout replaces it: a user with an own menu (e.g. created with the star) keeps seeing
  it. **The editor shows the layout chosen there in the menu** (as saved; own entries limited to
  profiles as for the chosen profile, the entries of GLPI with the user's own rights – the Preview
  shows exactly what a profile sees), so saved changes show at once. If another layout applies to
  the user (own menu, layout of the own profile), the chosen one then stays in the menu on all
  pages, so it can be tried out (menu search, numbers of results, breadcrumbs included); a hint at
  the top of each page – also in the editor – says whose menu is active ("The menu of the profile
  "Observer" is active (chosen in the Menu Manager)", "Menu Manager" linking to the editor; in the
  editor without the part in brackets, but with the warning in red, in the same line, that changes
  saved in a shared layout apply to all its users at once – it is no private preview) –, with
  **Back to my menu** (in the editor: **Edit my menu**, the layout that applies to the user). It ends with
  "Back to my menu", when the layout that applies is opened in the editor, by itself when the
  layout applies to the user anyway (e.g. after switching to that profile), and with the next
  login (it is kept in the session only). Changed **rights**
  of a profile only apply after the users log in again (GLPI reads the rights at login).
- Firefox and links: in CLM, a link replaced by an iframe while the mouse was on it left its
  address in Firefox's status bar (bottom left). This cannot happen here: embedded websites come
  with a newly loaded page, no script replaces a link.
- Other plugins that change the menu (hook `redefine_menus`) are applied first; the layout comes
  last (the plugin moves its hook to the end in `post_init`, when all plugins have registered
  theirs). A plugin that registers its menu hook only in its own `post_init`, after this one, would
  still run later – GLPI offers no later moment before the menu is built. The editor then names it
  in a warning (`MenuHook::laterMenuPlugins()`): its changes can override the layout.

### Pro functions

The Pro functions are functions mostly larger organisations need – part of the same plugin, unlocked
by a licence key, not a separate plugin. Everything else stays free and without limits (arranging,
renaming and hiding, own sections and links, profiles, own menus, favorites, the user menu, the
footer, GLPI's logo or none, colours and font sizes, versions with restoring and deleting – up to 5
per layout –, export and import). The Pro functions (`Pro::features()`):

| Key | Pro function | Marked at |
| --- | --- | --- |
| `sync` | Synchronise with other installations | settings, tab General |
| `stats` | Usage statistics (and the unused entries in **Clean up …**) | settings, tab General (switch) |
| `limits` | Limits by groups, entities, a right of GLPI, single users ("only for" / "not for"); profiles stay free | dialog of an entry, tab Rights |
| `period` | **Visible from … until …** | dialog, tab Display |
| `required` | **Required in own menus** | dialog, tab Rights |
| `copy` | **Copy to …** other layouts | button next to Settings (crown) |
| `compare` | **Compare** versions and naming them (restoring and deleting stay free) | buttons in the row of the versions (crown) |
| `whynot` | **Who sees it?** – whether a user sees a section or entry, and why not | dialog of a section or entry of the main menu (button with a crown), its dialog (badge) |
| `cleanup` | **Clean up …** – unused, expired and broken entries with direct fixes | button in the toolbar of the list (crown), its dialog (badge) |
| `header` | The own header as a whole: creating one, its links, sections and parts of GLPI's top bar (breadcrumbs, search, user menu), its options (fixed, whole width, hide GLPI's top bar, search as a magnifier) and its appearance | section "Header" in the editor, "Show in the header" (dialog, tab Display), settings, tab Header |
| `panel` | The extra menu: marking sections "Show in the extra menu" and its appearance (each user's switch on or off stays free) | "Show in the extra menu" (dialog, tab Display), settings, tab Extra menu |
| `versions` | Versions kept per layout: conditional – 5 free, up to 30 with Pro (`LayoutRepository::MAX_VERSIONS_FREE`, `MAX_VERSIONS_LIMIT`) | settings, tab General |
| `embed` | Embedded websites ("Embedded in GLPI (iframe)") with their page options and the line above them | dialog, tab Target |
| `qr` | **Show QR code** | dialog, tab Target |
| `appearance` | Background images of the menus (colours and fonts stay free) | settings, tabs of the menus |
| `logo` | Own logos of GLPI's menu and the extra menu (GLPI's logo, none and "Like GLPI's menu" stay free) | settings, tabs GLPI menu and Extra menu |
| `home` | An entry as the **start page** after the login | dialog, tab Display |
| `count` | The **number of results** of a saved search next to the entry | dialog, tab Target |
| `own_css` | Own CSS | settings, tab Expert |
| `support` | Support requests to Developer Labs | settings, tab Info |

**Marks.** Each Pro option carries a small badge **PRO** with a crown after the "?" of the help
(`templates/pro_badge.html.twig`, `badge()`; only for users with the right **Update**, who would buy
it) – **red** during the trial and after it, **green** once unlocked; it stays green, so users see
what they would lose without Pro. Pro buttons get a small round crown at their top right corner
(`mark()`, label "… (Pro function)"). The help shows the badge after the heading of each section (and
FAQ question) about a Pro function (`pro: '<key>'` in `templates/help.html.twig`, macro `help_badge()`;
for users without the state the same look, red and without a note), so its texts need not say it. A click on a badge shows a note on the state, a handful of
other Pro functions in grey (`PRO_SHOWN` in `editor.js`), **See all Pro functions** while not
unlocked (the product page of the Menu Manager on the website of Developer Labs – `/en/glpi-menu-manager/`,
German `/de/glpi-menue-manager/` – with the Pro functions, the licences, the prices and the order form, which
suggests the licence for the number of users; with `?version=` and
`&users=` – the number of users the licence must cover, `Pro::countUsers()`, counted once per request;
only a number, no names; every such link is built by `ConfigController::pricesUrl()`) and
**Enter licence key** (settings, tab Info, the field of the licensee focused, or of the key once a name is entered – only while no dialog is open: a note on
a badge inside a dialog, e.g. "Who sees it?", has no such button, as the settings would open as a
further dialog behind the open ones). The badge at the top of the editor shows this note for all
Pro functions (the former button **Pro** between **Import** and **Help** is gone: the buttons that
lead to Pro functions carry the crown instead – Copy to, Compare, naming a version, Clean up; not
Settings, whose settings are mostly free – the Pro ones inside carry their own badges; the licence is
in the settings, tab **Licence**). The top of the editor also shows when the Pro functions are
switched off without unlocking ("… in 30 days") and, in the last 30 days of a licence, a reminder to
renew it (with the automatic renewal on and the key sold as a subscription: that a running
subscription renews it by itself); "?" opens the chapter **Pro functions** of the help.

**Taking over a bought licence automatically** (`LicenceReturn`, `LicenceController::licenceReturn()`,
`templates/licence_return.html.twig`). The GLPI server need not be reachable from the internet – the browser of the
administrator carries the licence back:

1. **See all Pro functions** (note of a badge, tab Info; links marked `data-mm-pro-buy`) of a user who may enter
   licences (`pro.can_licence`, i.e. `SettingsController::canReset()`) asks the server first (`POST licence`,
   operation `buy_link` with `origin` = `window.location.origin`, GLPI's CSRF header like every request of the editor).
   It answers with the address of the website plus `return` (the address of this GLPI: the origin the browser reports –
   behind a reverse proxy the server may see another host or plain HTTP –, else scheme and host of the request, plus
   GLPI's path) and `token` (16 random bytes as 32 hexadecimal characters). The new tab is opened right in the click
   (popup blockers) and gets the address once the server answered; without an answer, the plain address (`?version=`
   only). Users without the right keep the plain link.
2. The tokens are kept in GLPI's configuration (`pro_return`, JSON list of `{token, created, users_id, used}`; the
   newest 10, entries older than 60 days dropped) – like the licence kept when a backup is restored and on uninstalling
   (`Pro::CONFIG_KEYS`). A token is valid for **30 days** and **once**.
3. The website passes `return` and `token` through the order to the payment service; after the payment its page
   `php/licence-return.php` sends the browser to `<return>/plugins/menumanager/licence/return?token=…&name=…&key=…`
   (`key`: the signed key; an optional `short`: the short licence key). The page shows the short key, not the long
   signed one – if `short` is missing, it is asked for once briefly (`LicenceRenewal::shortFor()`, only with "Renew
   automatically" on) – and taking over stores it with the licence.
4. That page (logged in; if GLPI asks for the login first, it leads back to it with the address) keeps the values in the
   session and shows itself again without them (303: the key does not stay in the address bar or the history), checks
   the token (known, not used, not older than 30 days), the right to enter licences and the key with the licensee
   (`Licence::verify()`), and asks: "Take over the licence for … until … (… users)?" – nothing is stored without the
   click on **Take over** (a form with POST and GLPI's CSRF check: `Licence::store()`, the token used up, then the
   editor with "The Pro functions are unlocked until …"). **Cancel** leads back to the editor.
5. Errors (unknown, used or outdated link, invalid key or other licensee, no right, nothing brought back) show the
   reason with the licensee and the key to copy and enter by hand (settings, tab Info; with nothing brought back
   only the reason). The key is never written to a
   log of the plugin (it is in the address of the first request, as with any GET).

**States** (`Pro::status()`, `Pro::compute()`):

- **trial** – the Pro functions may be tried for free for 30 days, from the installation, or – where no
  day is stored (e.g. installed before this rule) – from the first page a logged-in user opens
  (`Pro::ensureTrialStarted()`, called on installation and on every page by setup.php, and by
  `Pro::usable()`/`status()`: a missing day is stored at once, never counted as "starts today"
  again) (`pro_trial_start` in GLPI's configuration and in
  `files/_plugins/menumanager/.trial.json` (a hidden file) – the earlier day of both counts and a missing or later one
  is written again, so deleting one of them starts no new trial; not synchronised, kept on
  uninstalling and when a backup is restored),
- **expired** – the trial is over and there is no valid licence,
- **licensed** – unlocked by a licence key with its licensee until its last day (for trying it out also
  `define('PLUGIN_MENUMANAGER_PRO_UNTIL', 'YYYY-MM-DD');` in `config/local_define.php`),
- **exceeded** – a valid licence, but this GLPI has had more users than it is for for longer than
  **10 days** (`Pro::OVER_GRACE_DAYS`): switched off like after the trial (frozen, see below) until the
  licence is extended or the number of users fits again. The users are counted once a day on any page
  (`Pro::trackUsers()`, setting `pro_users_checked`) and whenever the editor opens; the first day over
  the licence is kept in `pro_over_since` (also on uninstalling and when a backup is restored, so a new
  installation does not restart the days). Storing a new key (also by the automatic renewal) counts
  again on the next page.

There is no free licence: the Pro functions can be tried for 30 days, after that they need a paid
unlocking (the prices also suit small installations). Support requests need a paid unlocking; bugs
can be reported on GitHub. The active users with a profile of the standard interface are still
counted (`Pro::countUsers()`): for licences with a number of users ("Users set up" next to "Licence
valid for" in the tab Info).

**After the trial (state "expired")** nothing is deleted. Settings are kept, the state of the Pro
functions is frozen: what was made with them stays and keeps working in the menus (limits, embedded
websites, QR codes, start pages, numbers of results, the header, the extra menu, own logos,
background images, own CSS), but its Pro settings cannot be changed.
Only the synchronisation and the counting of clicks stop, and each layout keeps at most 5 unnamed
versions (`LayoutRepository::maxVersions()` = `effectiveMaxVersions()`: the setting, at most
`MAX_VERSIONS_FREE`; the setting itself stays – `storedMaxVersions()`, also in the export – and
applies again once unlocked; named versions are kept as before). The versions beyond 5 kept during
the trial are removed from the database when the editor is opened (`LayoutRepository::pruneVersions()`),
not only when each layout is saved again.

- *Editor* (`editor.js`, `data.pro_frozen`): the Pro settings are shown but locked
  (`lockProParts()`, parts marked `data-mm-pro-part`; hint "Pro function – the trial has ended: shown
  as it is, but cannot be changed"); an embedded website stays one with its address, the line above
  it and its page options, no other link can be set to embedded (`lockProDialog()`); "Open after
  the login (start page)" and "Show the number of results" are locked; of the logo only the choice
  **Own logo** and the file are locked – the whole logo while an own one is shown (`lockProLogo()`,
  again whenever another layout is shown); the header
  is read-only (`lockedHeader()`: no tools, its entries without grips and not opened in the dialog,
  nothing dragged or links dropped into it or out of it, Alt+arrows refused – each with the message
  "The header is a Pro function …"; no section moves from it into the footer), "Show in the header"
  and "Show in the extra menu" are locked (the marks stay; resetting a section keeps its mark), the
  tabs **Header** and **Extra menu** of the settings are locked as a whole (`data-mm-pro-whole`; the
  hint below their title); the number of versions can be set from 1 to 5 (the field shows the number
  kept now and is only sent when changed; the personal switch of the extra menu stays free); own CSS
  is read-only (also the code editor); the switch of the statistics and the
  synchronisation are locked. Pro buttons (`data-mm-pro-button`: Copy to, Compare, naming a version,
  Clean up) show the note instead of acting.
- *Server* (authoritative, a changed request cannot get round it): every place that stores a layout
  of the editor – save, import of one layout, **Import all layouts**, restoring a version, the
  favorites – takes the Pro settings from the stored layout (`ConfigController::keepPro()`,
  `Pro::freeze()`; without a stored one from the layout it starts from: an own menu the layout of the
  user's profile, a profile the layout for all profiles, with the appearance it inherits). Own
  sections, links and separators are matched by their id: they keep the stored groups, entities,
  right, users, not_users, from, until and required (`Pro::LIMIT_KEYS`), "Show QR code" and, if
  embedded, how they open with address, line and page options (`Pro::EMBED_KEYS`); new ones get none
  of these, and a link newly set to embedded opens in a **new tab** instead. All entries (also the
  ones of GLPI) keep "start page" (`home`) and "number of results" (`count`) as stored; new ones get
  neither. Every section (also of GLPI) keeps its mark for the extra menu (`panel`) as stored, new
  ones get none. The header stays as stored (none if none was stored), with its appearance
  (`Pro::HEADER_APPEARANCE_KEYS`), and so does the appearance of the extra menu
  (`Pro::PANEL_APPEARANCE_KEYS`); an own appearance whose header (with a stored header) or extra
  menu (with marked sections) differs from GLPI's look stays even if it is switched off. Saving a
  number of versions above 5 in the settings is limited to 5 (`SettingsController`, the answer has
  `max_versions_limited` with the message). The background images
  (`Pro::BG_IMAGE_KEYS`) and the own CSS stay as stored; an own logo (`Pro::LOGO_KEYS`: mode and
  file of GLPI's menu and the extra menu) stays as stored, and where neither the stored nor the
  inherited appearance has one, "Own logo" is not taken (the stored mode applies); GLPI's logo, no
  logo and "Like GLPI's menu" can be chosen freely. An own appearance with background images, an
  own logo or own CSS stays even if it is switched off. A warning names it when
  something was kept. **Copy to …**, naming a version (removing a name is free) and **Compare**
  (`/version`, 403), **Who sees it?** (`/whynot`, 403) and **Clean up** (`/cleanup`, 403) are refused with a message; switching the statistics on or off is refused (403),
  `Stats::add()` counts nothing, **Import all layouts** keeps the switch of the statistics. The
  synchronisation: the automatic action does nothing, `Sync::pull()` and `Sync::apply()` refuse, a
  source answers 403 `{"error":"pro"}` (the target names the reason), and its settings cannot be
  changed. Restoring a **backup** (uninstall / Reset everything) is not limited – it brings back the
  state of the same installation.

The menus shown to the users are not affected: limits, embedded websites, QR codes, start pages,
numbers of results, the header, the extra menu and the appearance apply as stored.

**Automatic renewal and extension** (`LicenceRenewal`): the unlocking is sold as a yearly
subscription (Paddle); every renewal makes a new key on developer-labs.com that runs one year further
(same format), and an **extension** during the year ("Extend licence", see below) a new key with the
**same last day and more users**. The plugin fetches it by itself, so no key has to be typed again:

- **When:** only for a licence unlocked with a key (not the trial, not `PLUGIN_MENUMANAGER_PRO_UNTIL`),
  from **30 days before** its last day until **60 days after** it (`reason` "renew"), and also while
  this GLPI has **more users than the licence** is for (`pro_over_since`, counted once a day by
  `Pro::trackUsers()`; `reason` "extend"), at most **once a day**.
- **Server:** GLPI's automatic action **licencerenew** (daily, registered on installation and when a
  key is stored) sends `POST` with JSON `{"name": licensee, "key": key}` to
  `https://developer-labs.com/php/licence-renew.php` (another address in `config/local_define.php`:
  `define('PLUGIN_MENUMANAGER_RENEW_URL', '…');`) through GLPI's proxy, waits at most 8 seconds,
  follows no redirect and reads at most 16 KB. Answers: `renewed` (with `key`, `name`, `until`,
  `users`; also an extended key: same `until`, more `users`), `current` (no newer key yet: asked
  again the next day), `unknown` (no subscription with
  this key, e.g. a key made by hand: not asked again for this key). An optional boolean `subscription` in the
  answers says whether the licence is a subscription (see "Renew licence (20 % loyalty discount)" below).
- **Browser instead:** when the server got no answer for more than **2 days** (counted from the start
  of the period: the renewal period or the first day over the licence; no internet, or GLPI's
  automatic actions do not run), pages of GLPI carry the meta tag `menumanager-renew` (licensee, key,
  both addresses) for users who may enter licences; `menumanager.js` asks developer-labs.com
  (`fetch`, CORS, without cookies) at most once a day per browser (`localStorage`
  `menumanager.renewAsked`) and posts the answer (with GLPI's CSRF token) to
  `/plugins/menumanager/licence/renew`. Licensee and key are only in request bodies, never in an address.
- **Checked here:** a new key is taken only if the name sent back is the stored licensee (case and
  extra spaces do not matter) and the key is valid for it and an update of the stored one
  (`LicenceRenewal::apply()`, `isUpdate()`): it ends later, or it ends the same day and is for more
  users (0 = any number counts as more; a licence for any number cannot be extended). The licensee
  stays as stored. A renewal, an extension or a refused key is noted in GLPI's event log (system,
  setup); an extended key taken over by hand or after buying too (`LicenceRenewal::noteTaken()`).
- **Shown:** the tab Licence has the switch **Renew automatically** (on by default; for the whole
  installation, setting `licence_renew`), the last check with its result (after an extension
  "licence extended to N users (valid until …)") and **Check now**. The
  state is kept in GLPI's configuration (`licence_renew_state`, kept like the licence when a backup
  is restored).
- **Data sent:** only the licensee and the current key, only with a key and only in the periods
  above; switched off, nothing is sent (then a new key is entered by hand, as before).

**Renew licence (20 % loyalty discount)**: from the second year a renewal costs 20 % less (in addition to the
volume discount). A subscription gets the discount from Paddle with every renewal by itself. A licence for 12 months
is renewed with it on developer-labs.com from **30 days before until 30 days after** its last day
(`LicenceRenewal::discount()`, `DISCOUNT_DAYS_BEFORE` / `DISCOUNT_DAYS_AFTER`): in that period the tab Licence has the
button **Renew licence (20 % loyalty discount)** and the note at the top of the editor the same link (also after the
end, until the 30 days are over; independent of "Renew automatically"). It opens
`https://developer-labs.com/<lang>/…/?version=…&users=…&return=<GLPI>&token=<one-time token>#renewal?name=<licensee>&key=<key>&users=<users>`
(operation `buy_link` with `renewal=1`, `LicenceReturn::upgradeUrl(…, 'renewal')`); the page ticks "Renew an existing
licence", fills in licensee, key and users and removes them from the address. Licensee and key only in the fragment,
as for "Extend licence". The new key continues from the end of the current one and comes back like a bought licence or
through the automatic renewal (a later end is an update anyway). A licence developer-labs.com reports as a subscription
(field `subscription` of `php/licence-renew.php`, kept in `licence_renew_state`) gets no button; as long as the
website sends no such field, every bought licence gets it (the website tells subscribers that their subscription
renews by itself).

**Extend licence** (more users during the year): the button in the tab Licence (with a stored key;
green and filled with more users than the licence) and the link at the top of the editor (with more
users) open
`https://developer-labs.com/<lang>/…/?version=…&users=…&return=<GLPI>&token=<one-time token>#upgrade?name=<licensee>&key=<key>&users=<users>`
(`LicenceController`, operation `buy_link` with `upgrade=1`, `LicenceReturn::upgradeUrl()`; without a
stored key the plain prices). **Licensee and key are only in the fragment** after `#`: the browser
sends it to no server, so they land in no log; the page fills in its form "Extend licence" and
removes them from the address. `users` (in the query and the fragment) = active users of the standard interface (as
for buying) – or the users of the stored licence if it is for more than are active: an extension never starts below
the licence. The
website credits the part already paid for the rest of the year and makes a key with the same last
day and more users; it comes back like a bought licence (`LicenceReturn`) or is fetched by the
automatic renewal above. After taking it over the message and the tab Licence say "extended to N
users".

**Short licence key and offline key** (since 2026-11-29): customers get a **short licence key** – 20
characters of the alphabet below in 4 blocks of five, e.g. `K7Q2M-9XH4T-PB3WD-6NZRA` (100 random bits; since
2026-12-01 without the former prefix `MM-`, which is no longer accepted – it existed only in the test phase;
`Licence::isShort()`, `formatShort()`), the same for a licence with all its renewals and extensions; it holds nothing
itself. "Unlock" with it fetches the signed key (below) once from developer-labs.com (`LicenceRenewal::activate()`:
POST `name` + `key` to `php/licence-renew.php`, as for the renewal – from the server first, else from the browser,
operation `activate_answer`); the answer `renewed` carries the signed key (checked here offline, with the licensee as
developer-labs.com has it), `short`, `until`, `users`, `subscription`; `unknown`: "Licence key or licensee not found".
**Sent:** only the licensee and the short key, only when "Unlock" is clicked. Stored are the signed key (`pro_code`,
the only one that unlocks) and the short key (`pro_short`, `Licence::SHORT_KEY`, kept like the licence). The signed key
is called **offline key** for customers (end of the licence e-mail): entered directly it works without internet, as
before; then the short key is fetched once briefly (`LicenceRenewal::fetchShort()`, 3 s, only with "Renew
automatically" on; also after a licence came back from buying) and otherwise with the next renewal check (field
`short` of its answers). The links "Extend licence" / "Renew licence" and support requests carry the short key when
known (`Licence::shownKey()`).

**Licence key** (`Licence`): checked offline, without asking a server, **bound to the name of the
licensee** ("name + key", as with many programs) and **not bound to the installation** (a GLPI
installed anew keeps working with the same name and key). **Keys are made only by Developer Labs**
(on its website after an order, e.g. by its licence API, which the payment service calls): the
plugin can only check keys and has no generator. 125 characters in 25 blocks of five, e.g.
`K7Q2M-9XH4T-…`, from an alphabet of 32 characters that cannot be mistaken for each other
(`Licence::ALPHABET` = `23456789ABCDEFGHJKLMNPQRSTUVWXYZ`: no 0, 1, I or O), 5 bits each (the
highest first), 625 bits in all (format 6):

| Bits | Content |
| --- | --- |
| 0–3 | version of the format (`Licence::VERSION` = 6) |
| 4–19 | last valid day as days since 2026-01-01 (`Licence::EPOCH`; up to 2205-06-07) |
| 20–26 | reserve for a later use (e.g. a mark of a reseller): 0 in all keys made now; not checked, only returned (`"reserve"` of `Licence::verify()`) |
| 27–38 | users the licence is for (active users of the standard interface, 1–4095; 0 = any number) |
| 39–70 | serial: 32 random bits without meaning (`"serial"`), so two keys of the same licence differ |
| 71–94 | check of the name: the first 24 bits of SHA-256(`"name:"` + bits 0–70 + `":"` + normalized licensee) |
| 95–606 | signature: Ed25519 (64 bytes) of `"menumanager-licence-6:"` + bits 0–94 + `":"` + normalized licensee |
| 607–624 | check against typing errors: the first 18 bits of SHA-256(`"key:"` + bits 0–606) |

(Bits in these texts are written as a text of `0` and `1`; hashes become bits the same way, byte by
byte, and are cut after the bits needed.)

**Security:** keys are signed with Ed25519. The secret signing key exists only at Developer Labs;
the plugin has only the public key (`LicenceKey::PUBLIC_KEY`), which checks signatures but cannot
make them, so nobody can make a valid key from the (public) source code. The signature covers the
licensee, so a key works only with its name. Nothing may rely on "the same key = the same licence":
every key has its own random serial. Checking needs PHP's extension sodium (part of PHP since 7.2,
required by GLPI); without it every key is refused.

The two checks without a secret tell a mistyped key from a wrong name: a mistyped key fails the check
against typing errors (`checksum`), another licensee the check of the name (`licensee`; by chance it
passes only once in 16.7 million names, and then the signature fails). A key with right checks but a
signature not made by Developer Labs is refused as `checksum`. The licensee is compared normalized
(`LicenceKey::normalizeName()`): invisible format characters (zero-width space, soft hyphen) left
out, every run of spaces, tabs or line breaks one space, no spaces at the ends, lower case (UTF-8,
also umlauts); not empty, at most 100 characters (`Licence::MAX_NAME`). Unicode NFC is *not*
applied: the class `Normalizer` (extension intl) is missing in some PHP installations, and website
and plugin must normalize exactly alike. The reserve is signed like every other bit, so it cannot
change; this version of the plugin accepts any value in it, so keys made later with a reserve still
unlock it. Keys of the earlier formats (25 characters, checksums with a secret that was part of the
plugin) are no longer valid: they are refused as `format`; `version` is a key of 125 characters with
another version number (a later format). Order of the checks: form, characters, version, check
against typing errors, licensee (empty or too long), check of the name, signature, last day.

Input of the key
is tolerant (`Licence::normalize()`): case does not matter, and everything that is not a letter or a
digit (spaces, line breaks, missing or extra hyphens) is left out. The characters 0, 1, I and O are
not mapped to others (it is not clear which one was meant): such a key is refused with its own
message. The reasons of a refusal (`Licence::verify()`, `Licence::ERRORS`): `format` (not 125
characters), `chars`, `checksum`, `version` (another format), `name` (no licensee or a too long
one), `licensee` (the name does not match the key), `expired`. The key is stored in its normal form
(`pro_code` in GLPI's configuration), the licensee as entered without extra spaces (`pro_name`);
both are checked again each time the state is needed, so a changed value in the database unlocks
nothing, and both are kept like the start of the trial (`Pro::CONFIG_KEYS`: restoring a backup,
uninstalling). The licensee entered last is also kept on its own (`pro_name_entered`,
`Licence::rememberName()`): with every "Unlock" that has a name – also when the key is refused –,
when a bought licence comes back (`LicenceReturn`) and when a licence is removed; the field
**Licensee** (tab Licence, page after buying without a name) is filled in with it
(`Licence::enteredName()`, else `pro_name`). `pro_name` itself, the licensee of the active licence,
only changes when a key is accepted.

Settings, tab **Licence** (`mm-settings-tab-licence`, after the tab **Support** – formerly "Info", still
`mm-settings-tab-info` – which keeps the versions and the support request; the settings remember the
tab and its scroll position as for every tab; "Enter licence key", `?licence=1` in the address of the
editor – the page after buying links there – and every refusal open this tab), block **Pro functions** (users who may also change GLPI's configuration,
`LicenceController`, POST `/licence`, operation `store` with `code` and `name`, `remove`, or
`buy_link` with `origin` for the automatic taking over, see above; a refusal names the field to
correct, `field`: `code` or `name`): the state (trial: days left and
until when; expired; licensed: until when and for whom – no licence number), the **users set up**
(active users with a profile of the standard interface, `Pro::countUsers()`) and – with a licence –
the users it is **valid for**; with more users set up than that, both in red with the date after which
the Pro functions are switched off (10 days after the first day over the licence; then that they are
switched off), the button **Extend licence** (see above; also shown, not filled, for every licence
with a key for a number of users – not for one for any number), and the same hint with the days left and
the link **Extend licence** at the top of the editor next to "Menu Manager" (the badge there red); the
notes of the badges say it too. Support requests carry the users set up, the licence (licensee, last
day, users, "EXCEEDED") and – if one is stored – the **licence key** (`Licence::stored()`, also an
expired or wrong one; without a stored key no such line; only when the user may enter licences – the same right as
the tab Licence –, as the text of the request is shown before it is sent). Then the fields **Licensee** (the name exactly as in the licence or on the
invoice; filled in with the one entered last) and **Licence key** (one line, placeholder `XXXXX-XXXXX-XXXXX-XXXXX`; shows the stored key – the short one if known,
else the signed one; `pro.stored_key`, only for users who may enter licences, not in the data of editor.js –, e.g. to
copy it; a licence applies to one installation only; overwritten or emptied with the X for a new key; formatted while
typing: capitals, blocks of five joined by "-", for the short key and the offline key alike; Enter unlocks). With a
short key, **Show offline key** (folded, `#mm-pro-offline`) holds the signed key for moving to a GLPI without internet. Both fields have buttons inside at their end (`.mm-input-tools`, room kept by
`padding-right`): an X that empties the field (visible while it has text, the focus stays, a mark of a
wrong entry goes) and – key only – **Paste from the clipboard** (`navigator.clipboard.readText()`,
removed outside a secure context or without the API; a refusal gives the plugin's message "Pasting not
allowed, please use Ctrl+V"; the pasted key is formatted as if typed). Bootstrap's red X of
`is-invalid` is left out there (red border and message stay). Then **Unlock** and – with a stored key – **Remove licence** (removes key and licensee).
Below it GLPI's **instance ID**, only as information: it is sent with support requests
(`SupportInfo`), not with the link **See all Pro functions** (which only carries `?version=` and `&users=`).

Checking keys is `src/LicenceKey.php`: one class in plain PHP (8.1+, mbstring, sodium) **without any
dependency** – nothing of GLPI, no libraries – and **without a way to make keys** and without any
secret (a test checks it). The website of Developer Labs has the same format and constants plus the
part that makes keys with the secret signing key (`inc/licence-key.php` there, with a test that the plugin accepts its keys). `Licence` is the
part inside GLPI (storing key and licensee, messages). The tests use fixed keys made once by the
website (`tests/php/licence_keys.php`, with the licensee, day, serial and users of each; also keys of
another version, of format 5, with a reserve and one signed with another key).

**Support** requests (tab Info) need a paid unlocking – support is always paid, also during the trial (the note of its PRO badge says so instead of the days left): without one the button only says so
(`aria-disabled`, clickable with a message), with the hint that real bugs can be reported as an
issue on GitHub (`Pro::ISSUES_URL`, https://github.com/developer-labs-lcc/glpi-menumanager/issues).

## Requirements

- GLPI 11.0 or later (tested with 11.0.9 and 12.0.0)
- PHP 8.2 or later
- A current browser (the editor uses the HTML5 drag and drop events; hidden entries of the current
  page are hidden with the CSS selector `:has()`)

## Installation

Download a release archive from the
[releases](https://github.com/developer-labs-lcc/glpi-menumanager/releases):

- `menumanager.zip`: copy it into your GLPI `plugins` directory and unpack it there by double-click
  (or `unzip menumanager.zip -d menumanager`). The files are directly in the ZIP, so the new
  directory is named after the file: `plugins/menumanager`.
- `glpi-menumanager-<version>.tar.bz2`: contains the directory `menumanager`; unpack it in the
  `plugins` directory (`tar -xjf glpi-menumanager-<version>.tar.bz2`).

From the source code:

```sh
cd /var/www/glpi/plugins            # your GLPI plugins directory
git clone https://github.com/developer-labs-lcc/glpi-menumanager.git menumanager
```

The directory must be named `menumanager` (the technical key of the plugin). There are no Composer
dependencies. Then enable the plugin in **Setup > Plugins** (install, then enable).

## Usage

**Setup > Menu Manager** (requires the right "Menu Manager: Read", see Rights below; users who
only have "Own menu" open **My settings > My menu > Arrange my menu**, which shows the same editor
for their own menu):

1. Choose the **layout** to edit at the top. The editor opens with the one that applies to you
   (marked "– applies to you"): your own menu if you have one, else the layout of your profile,
   else the one for all profiles – changes to another one do not show in your own menu:
   - *Standard interface – all profiles* / *Simplified interface – all profiles*: applies to every
     profile of that interface without an own layout.
   - *Single profile*: an own layout for one profile. Until it is saved, the editor shows the
     layout for all profiles (or GLPI's menu) as a starting point. Profiles with an own layout are
     marked "(own layout)".
2. Change the menu:
   - drag sections and entries by their grip (near the top or bottom edge of the window the page
     scrolls along; an empty section shows a drop zone), or use the arrow buttons;
   - drag a link from GLPI's menu on the left onto a section of the editor: an entry of the menu
     is moved there (where it is dropped); a page of GLPI that is not in the menu, or a link from
     another tab or the bookmarks, becomes an own link named after the link text, with the icon of
     the link if it has one (e.g. from the user menu or the breadcrumbs); the dialog of an
     entry can also move it into another section ("Section"),
   - pencil: four tabs, **General** – name (all languages), names per language ("Add translation"
     right behind the name), icon, text colour –, **Target** – address or text, "Choose in GLPI",
     how it opens, page options, number of results, section –, **Display** – user menu, tooltip,
     shortcut, mark, start page, extra menu, period, header, footer – and **Rights** – limits to profiles,
     groups, entities, a right and users, required in own menus; the number on "Display" and "Rights" says how many
     of their options are in use (tooltip: which); a tab is left out when none applies; the dialog
     opens with the tab chosen last (for all sections and entries, remembered in the browser) – except
     **Add section**, which always starts on "General" with the cursor in the name field –, scrolled
     to where that tab was scrolled last (per tab, for the session of the browser tab, `sessionStorage`
     `menumanager.scroll.mm-dialog`; `rememberDialogScroll()`); icon (a click on the icon opens the choice of icons: category, click);
     for entries also the section and the page options; for own links the address and how it
     opens (same tab, new tab, embedded), for entries of GLPI optionally another page of GLPI and
     "new tab"; the buttons at the end of the address field **paste** from the clipboard (a web
     address gets `https://`, an e-mail address `mailto:`, a phone number `tel:` if missing; the
     browser may ask for permission, else paste with Ctrl+V), put **`tel:`** or **`mailto:`** in
     front (own links only) and **clear** the field; **Choose in GLPI** fills in the address of a saved search, a form, a new ticket
     (with type and category), an article or a document,
     **Apply** takes the change into the editor, **Apply and save** also saves the menu at once;
     **Enter** in a text field of the dialog does the same as "Apply" (by default) or "Apply and
     save" (see the settings),
   - eye: hide / show; bin: delete an own link, or take an entry of GLPI out of the section it was
     moved into (it goes back to its section of GLPI – entries of GLPI cannot be deleted, GLPI
     would add them again; hide them instead),
   - **Add section** (top right; below the name, **Position** chooses where it goes: at the top,
     after one of the sections, at the end – the choice made last is preselected, remembered in
     the browser), **+** (in a section) for own links and the line icon for separators and headings,
   - in the dialog of an entry or section of GLPI, **Reset to GLPI default** brings back its name,
     icon, page and options (the position stays; a short message says it was done – applied with
     "Apply" – or that all is GLPI's already),
   - entries and sections GLPI's menu does not have for the edited profile are marked **Not in
     GLPI's menu** (tooltip: a problem with rights or the database, or an incompatibility with
     another plugin);
     such entries can be removed from the layout with their trash button – if GLPI offers them
     again, they are added again at the end of their section. Example: GLPI shows "Ticket
     templates" as an own entry only to profiles that may not see tickets (e.g. "Read-Only"), so it
     is in the layout for all profiles, but not in the menu of "Super-Admin",
   - the restore icon in the header of a section of GLPI (and of the user menu): **Reset to GLPI
     default** for the whole section, after a question – its name and icon, its entries of GLPI in
     GLPI's order with GLPI's settings (also those moved into other sections); entries of other
     sections go back to theirs, own links and separators in it are deleted; the user menu becomes
     GLPI's again, sections shown in it go back to the main menu (with its own question). Own sections have no such button. The question's red
     button says **Reset** (removing an entry GLPI does not have: **Remove**). It applies when the
     menu is saved; if the section is as in GLPI already, only a short message says so,
   - the gear right of the choice of the layout (**Settings**, a wide dialog whose row of tabs stays at the top while its content
     scrolls; in up to nine tabs: **Personal** – only for you –, **General** – for all users,
     right "Update" –, **GLPI menu**, **User menu**, **Extra menu**, **Header** and **Footer** – the appearance of
     the layout chosen, put into it and saved with it – and **Info**, for
     everybody: at the top the logo of Developer Labs (stored in the plugin, `public/img`, not loaded
     from the internet), then the version of the Menu Manager with the attribution "(the original by
     Developer Labs LLC)" (to be kept, see NOTICE), the version of GLPI, the license with a link to the
     GPL v3 at gnu.org (for German users also to the unofficial German translation at gnu.de), the
     languages it is translated into (one per `locales/*.mo`, named as in GLPI's list of languages) with
     a free request for another language on the contact page of Developer Labs – two outlined
     buttons **With your GLPI login data** (full name, e-mail address and GLPI's language of the user in the address, `topic=translation`,
     `plugin`, `version`, `lang`, `name`, `email`) or **Without GLPI login data** (only the language); the links keep the
     referrer (`rel="noopener"`, no `noreferrer`) so the contact page can check that the request comes
     from a GLPI –, the block **Pro functions** (administrators: state, licensee and licence key, the instance ID as
     information, see Pro functions), the support request (a filled button in the main colour of the
     palette; Pro); the tab chosen last is opened
     again, scrolled to where it was scrolled last (per tab, `sessionStorage`
     `menumanager.scroll.mm-settings`); while the extra menu is switched off in the tab Personal, the tab **Extra menu** only
     says so ("The extra menu (tab Personal) is switched off.", "Personal" linked to that tab), with the button **Switch it on now** – it switches it on in the tab Personal, saved
     with the settings, and shows the settings of the extra menu at once): personal: what Enter brings about in the dialog (default "Apply only"), "Frequently visited" (on or off, **Forget**; right "Own menu"), the extra menu
     (switched off while sections of the layout are marked for it or the favorites or "Recently
     viewed" are placed in it, a warning names them – the sections go back into GLPI's menu for you,
     the favorites ("Frequently visited" with them) and "Recently viewed" into the user menu – with
     **Switch off** and **Cancel**; unanswered, nothing is saved); with the right "Update" also how many
     unnamed versions are kept per layout (1–30, default 5 – an installation updated from a version with the default 10 that never stored a number keeps 10, stored by the update in `hook.php` –, for all layouts and users; PRO badge and
     the hint "Up to 5 without Pro functions, up to 30 with them" – without them 1–5: a higher stored number is shown as 5, and arrow up, Page up, the spin button at 5 or typing more keep 5 and show the note of the Pro function `versions` at the field; below it the
     space taken: number of layouts and versions, size of the versions, all tables of the plugin, and the files of the image store on the server) and the
     **appearance** of the layout (GLPI's menu and the extra menu: logo, background colour, background image, font size, "Find menu" and "Collapse menu" shown or
     hidden, GLPI's menu also its position; the user menu, the header and the footer: background colour, background image, font size, the header and the footer their height; the preview
     shows the chosen logo on the colour of the menu; it takes effect in GLPI when the layout is
     saved); with the rights "Update" and to change
     GLPI's configuration also **Reset everything …**, which asks to type a word (RESET, in German
     ZURÜCKSETZEN) before it deletes anything, and the tab **Expert** (before **Info**, which is always the last one) with **Hints** – **Hide
     Pro hints** (for all users, `glpi_configs` `hide_pro_hints`, `Pro::setHintsHidden()`: no badges
     "PRO", crowns, button "Pro functions" or Pro hints in the editor; only with a valid bought licence
     for at least as many users as GLPI has, `Pro::hintsLock()` – during the trial, after the end and
     with too many users the switch is locked, a click names the reason, and hints hidden before show
     again while the stored value stays; the warnings before a
     licence runs out or about too many users and the block "Pro functions" of the tab Info stay) and
     **Show hidden hints again** (a switch, only for the user, setting `hiding_hint`: on while no
     hint is closed for good, off once one is closed with "Do not show again"; saved with **Save**
     like the other settings – on shows the closed hints again, the page then loads again unless the
     menu has unsaved changes; off closes them all) – and **Own CSS**: a choice
     of 35 parts of the menus (GLPI's menu, extra menu, header, footer, user menu – first what a part
     changes, its CSS class in brackets, a dot for parts with own CSS; `Appearance::CSS_PARTS`), and
     three views of its CSS: **GLPI default** and **Menu Manager** (read-only: the rules of GLPI's or
     the plugin's stylesheets that apply to that part on the page now, read in the browser) and
     **Own CSS** – typing in a read-only view switches to it, with the text shown as the start
     (declarations with `var(--x)` that is not defined for that part or holds an image with a relative
     address, e.g. GLPI's logo, are turned into a comment there; the last chosen part and view are kept
     in `localStorage` under `menumanager.ownCssChoice`); the
     text is edited in GLPI's code editor (Monaco: colours of the syntax, line numbers, names of
     properties offered while typing; loaded only for this tab, sector "config"/item "menumanager"
     in `$CFG_GLPI['javascript']`; the plain text field on touch screens or without it). Own
     CSS shows on the page at once (before saving); **Remove all own CSS** empties all parts at
     once (after a question, taken with "Save"), belongs to the appearance of the layout (saved,
     versioned, exported, synchronised and copied with it, inherited like the rest) and is applied
     after the plugin's styles as `html body:not(.mm-own-css-live) <class> { … }`, without an
     automatic `!important`. Only declarations are kept (no selectors, braces, @rules, backslashes,
     scripts or external addresses; `url()` only for images of the image store; at most 2000
     characters per part). Users without these rights keep the own CSS of a layout when they save,
     import, restore or copy it (the own CSS is a part of the appearance with its own switch in this
     tab, so switching off another part never removes it); own menus get it only from users with
     these rights,
   - **Find entries** filters the list; the arrows collapse or expand sections (remembered in the
     browser); **Preview** shows the menu as a profile sees it,
   - **Clean up …** (magic wand next to Preview, its name from 1200 px on; Pro) lists the problems of the layout in
     the editor (also unsaved) by kind, each with direct actions: entries never clicked since the usage statistics
     were started (*Hide*), own entries whose period is over (*Hide*, *Remove the period*), limits to groups,
     entities, profiles or users that do not exist (*Remove them* – asked first when that ends the limit and more
     users would see the entry –, *Hide*), links to saved searches, forms, articles, documents or ITIL categories that
     do not exist and own links to pages of this GLPI that do not exist (*Hide*, *Edit*), the same page twice in the
     main menu (*Show in the list*: scrolls to it and marks both), own sections without a link (*Delete*, *Hide*);
     *…: all* per kind (removing values hides the entries whose limit would end), *Check again*. Every fix is a change
     of the editor (undo, redo, *Save*),
   - **Who sees it?** (dialog of a section or entry of the main menu, bottom left; Pro): whether a user sees it and
     every reason why not (see *Who sees it?* under How it works) – first for oneself; another login with GLPI's right
     to see the users (a list below the field suggests users with name and login; a chosen one shows as "Name (login)",
     its login is checked); then one of the user's profiles and entities (locked when the user has only one). A green tick
     or a red cross, each reason with a red cross, notes with an *i*, and which layout applies to the user (as
     saved; a hint when the editor has unsaved changes),
3. **Save** (also in the hint about unsaved changes at the top; without changes nothing is saved and
   no new version is made). **Reset** removes the layout again (its tooltip and question say what that means:
   the menu of GLPI, for a profile the layout for all profiles, for an own menu the menu of the
   profile, in "My favorites" all favorites).
4. Below the list: **Export** downloads the layout as a file, **Import** loads such a file (and saves
   it), **Restore** brings back a saved version; the pencil names a version (to keep it), the
   bin opens a menu: delete the chosen version, all unnamed versions of the layout, or all of them
   (also the named ones and older ones not listed any more) – each after a confirmation. Below the row: who saved the
   chosen version and what it changed compared to the layout before it ("Saved by … · Changes: 3 renamed, 1 added,
   2 hidden"; "–" for versions saved before this was recorded; see *Change summary* under How it works). **Templates …**
   (before **Export**; also **Start from a template** below the choice of the layout while nothing is saved) loads a
   ready layout of the main menu into the editor – *Service desk*, *Asset management*, *Tickets only*,
   *Administration*, for the simplified interface *Simple self-service* (free; see *Templates* under How it works). **Take over the layout of** (at the top) loads
   another stored layout of the same interface into the editor without saving it. **Copy to …**
   copies the saved layout to the chosen profiles (or "all profiles") of the same interface and
   saves it there at once, after a confirmation (unsaved changes are not copied; not for the own
   menu).

## Rights

**Administration > Profiles > (profile) > Menu Manager** has three rights:

| Right | Allows |
|---|---|
| Read | open the editor, see the layouts of all profiles and export them |
| Update | change these layouts with all they hold – main menu, user menu, header, footer and the appearance of the menus: save, import, versions, take over, copy to other profiles, reset; the number of versions and the statistics; with the right to change GLPI's configuration also "Reset everything" and deactivating plugins |
| Own menu | arrange an own menu, only for oneself (My settings > My menu, or the star "Add to my favorites" next to the breadcrumbs), also with an own user menu, header, footer and appearance; it replaces the layout of the profile for this user |

Read without Update shows the editor read-only. A user who only has "Own menu" sees just the own menu
in the editor (starting from the menu of the profile) and cannot change the layouts of the profiles.
"Own menu" is harmless to give to everybody, also to profiles of the simplified interface: it only
changes the user's own menu, never rights or the menus of others. Normal users should get only
"Own menu": "Read" shows them the layouts of all profiles, which they cannot change – that only
confuses. With "Own menu" alone, the symbol next to "Collapse menu" opens the editor with the own
menu too.

When the plugin is installed (or updated from a version without rights), profiles that may change
the GLPI configuration get all three rights, all other profiles none. An update from a version
with the rights "Change design" and "Change user menu" removes them (the appearance and the user
menu belong to the layouts now). Changed rights apply when the
users log in again. The personal menus of a deleted user are removed with the user.

Hints in the editor:

| Mark | Meaning |
|---|---|
| *GLPI: …* | original name of a renamed section or entry |
| *← …* | entry moved here from this section of GLPI |
| *Not available for this profile* | the profile cannot see this section or entry in GLPI (no right, plugin disabled); it is kept in the layout and shown again when available |
| *Single link without entries* | section of GLPI that is a single link (e.g. "Home" in the simplified interface); it can be moved, renamed and hidden, but holds no entries |
| *New* | added by GLPI or a plugin since the layout was saved |
| *Only for: …* | own section, link or separator limited to these profiles |
| *Groups: …*, *Entities: …* | limited to these groups or entities |
| *From …*, *Until …*, *… – …* | visible only in this period (orange: not begun yet; *Expired*: over); dates in the date format chosen in GLPI |
| *12×* | clicks on the entry since the statistics were started or reset |

For the layout of all profiles, the editor shows every section and entry that at least one profile
of the interface can see.

## How it works

GLPI builds the menu from the rights of the user and passes it through the plugin hook
`redefine_menus` before rendering. The plugin applies the stored layout there:

- **Caches**: a stored layout is cleaned again when it is read (the table could have been changed
  by hand); the cleaned layout is kept in GLPI's cache (a day) under a key made of the stored text,
  the plugin version and the date of the cleaning code – a changed layout or an update gets another
  key, nothing has to be removed. Whether the user may open the target of a link (form, article,
  document, saved search) is kept for a minute per user, profile and active entities. The row of the
  user's preferences is read once per request (`Preferences::stored()`).
- Sections and entries are reordered, renamed and moved in the menu array; own links are added.
  Links to other websites point to `/plugins/menumanager/go/<id>`, which redirects (GLPI prefixes
  every menu link with its own path), embedded ones to `/plugins/menumanager/view/<id>`. Only
  links of the layout of the logged-in user are redirected or shown; there the placeholders are
  replaced (class `Placeholders`). Without placeholders, `menumanager.js` puts the real address into
  the link (`MenuRenderer::directAddress()`: key `u` of the meta "menumanager-extras" for GLPI's menu
  and the extra menu, the item address in the footer, header and user menu), so the browser shows
  e.g. `tel:+41 44 …` on the link instead of the redirect; with placeholders the redirect stays, so
  the page never holds the data of the user.
- QR codes ("Show QR code", entry key `qr`, only stored when set and only for other websites,
  e-mail and phone links): `GET /plugins/menumanager/qr?data=<address>` (`Controller\QrController`,
  class `QrCode`) draws the code as SVG with `bacon/bacon-qr-code` from GLPI's vendor directory
  (3.0 in GLPI 11, 3.1 in GLPI 12; no GD or Imagick needed): black on white with a quiet zone of 4
  modules, error correction level M. Logged-in users only; the address must be one
  `Layout::sanitizeUrl()` accepts and starting with `http://`, `https://`, `mailto:` or `tel:`, at
  most 1000 characters – anything else (pages of GLPI, `javascript:`, `data:`, empty, too long) gets
  400. Headers: `Content-Type: image/svg+xml`, `X-Content-Type-Options: nosniff`,
  `Cache-Control: private, max-age=86400`, `Content-Security-Policy: default-src 'none'; style-src
  'unsafe-inline'`. The links carry their address (placeholders replaced) in `data-mm-qr`: from the
  meta `menumanager-extras` (`q`, main menu, extra menu and their copies) or the items of the footer,
  header and user menu (`qr`); the meta `menumanager-qr` (address of the codes, texts of the dialog)
  is only added to pages with such a link. `menumanager.js` adds a `button.mm-qr-button` after each
  such link (in lists link and button share a `div.mm-qr-row`); `menumanager.css` shows it only
  under `@media (hover: hover) and (pointer: fine)` and not in `.mm-icon-only` items. Its click does
  not reach the document, so a menu it is in stays open.
- **Who sees it?** (`Explain`, `UserContext`, `Controller\ToolsController::whynot()`, POST `/plugins/menumanager/whynot`
  with `scope`, `node`, `login`, optionally `profiles_id` and `entities_id`; right "Update", for another user than
  oneself also GLPI's right to see the users; in the own menu only oneself; Pro, else 403): the session of the user
  is put in place for the time of the check (`UserContext::run()`: user id and login, the profile with its rights,
  the entity with its sub-entities if the profile is given recursively, the groups loaded as at the login) and given
  back afterwards, also after a fatal error (shutdown function). The layout that applies to the user
  (`MenuHook::layoutFor()`: own menu with the required entries, the profile, all profiles, GLPI's menu – the same
  function the menu uses) is completed and rendered exactly as the menu (`MenuRenderer::render()` with
  `TargetCatalog::canOpen()` and `Audience::current()`), and the section or entry is looked up in the result: own ones
  by their key, entries of GLPI by their click key. The reasons come from the same rules: `Layout::hiddenReasons()`
  (the one copy of the limits; `isVisibleFor()` asks it for the first reason only), hidden, not in GLPI's menu,
  targets. Notes: separators, an other page the user may not open (GLPI's own page opens), own links to a page of
  GLPI whose type the user may not see (`canView()` of the type, found as GLPI finds the type of a page without a
  file), shown in the footer, header or user menu, the extra menu, an own menu, another interface.
- **Clean up** (`Cleanup`, `Controller\ToolsController::cleanup()`, POST `/plugins/menumanager/cleanup` with `scope`
  and the `layout` of the editor; rights as for changing that layout; Pro, else 403): the layout is cleaned
  (`Layout::sanitize()`), what the editor knows of GLPI's menu ("npage", "available") is taken from the request, and
  the server adds what only the database knows: the groups, entities and profiles that exist (not for own menus),
  the logins that do not, the targets whose object is gone (saved search, form, article, document, ITIL category of
  a new ticket) and the own links to pages that do not exist (`Cleanup::isBadPage()`: a page `/front/<name>.php`
  that is neither a file nor a type of GLPI – GLPI 11 and 12 show lists and forms of types without a file –, a file
  below `/ajax/`, a page of a plugin that is not active; no request to any address), and the clicks per entry
  (`Stats::forLayout()`, while the statistics are on). `Cleanup::find()` returns the problems by kind with the id
  of the node and the list it is in; the editor applies the fixes by these ids.
- **Change summary** (`Changes`): `LayoutRepository::save()` compares the cleaned layout with the one stored before
  it (by the ids of sections and entries in the main menu, the user menu, the header and the footer) and stores the
  numbers by kind as JSON in the column `summary` of `glpi_plugin_menumanager_versions` (added by the installation
  with GLPI's `Migration`; `{"first":1}` without a layout before, `{"none":1}` without a change): added and removed
  (own ones only: GLPI adds and removes its own entries itself), moved, order (of the sections, or of the entries in
  a section), renamed, hidden, shown, otherwise changed, appearance. `Changes::text()` makes the text of the editor
  (translated, plural forms); versions without the column or the value show "–".
- **Templates** (`Templates`, GET `/plugins/menumanager/template` with `scope` and `key`; rights as for changing
  that layout; free): a template names sections and entries of GLPI by their keys (the same in GLPI 11 and 12) and
  own sections holding entries of GLPI (e.g. "My work": the planning, notes and saved searches). `Templates::build()`
  builds it against GLPI's menu of the layout (as the editor completes it): what this GLPI does not have is left out,
  so no unknown key gets into the layout; sections and entries of GLPI it does not name are added at the end of the
  layout or of their section, hidden (or shown, "Administration"), and the result is completed with
  `Layout::complete()`. The editor replaces its sections with it – also the own sections and links of the menu (footer and header entries standing for an own section
  that is gone are dropped) – not saved, undo possible. Templates are free: they help to start, which matters most to
  new installations; the Pro functions are about running many menus.
- Frequently visited (`Frequent`): while it is on for the user (right "Own menu", setting
  `frequent`), `MenuHook::redefineMenus()` marks the entries with their click keys (as for the usage
  statistics, also without a layout: GLPI's menu is then built by the plugin as it is) and, after
  `MenuRenderer::render()`, `Frequent::withGroup()` adds a heading (`mm-frequent-heading`) and copies
  of the highest-ranked entries the menu shows (icon class `mm-frequent`) to the end of the section
  `mm-cfavorites` (made at the top if the user has no favorites). `menumanager.js` reports a click on
  a marked entry to `/plugins/menumanager/click` (`k` = key; `p=1` for the copies: counted for the
  user only, not in the statistics); `Frequent::count()` takes only keys of the menu the user was
  shown (`Stats::isKnownKey()`). `favorites.js` adds the stars (`mm-frequent-star`, POST to
  `/plugins/menumanager/favorite`) and fills the group "Frequently visited" of the footer bar or the user menu from these links.
- Numbers of results: the icon of such an entry gets the classes `mm-count mm-count-<id>`;
  `menumanager.js` loads all numbers of the page with one request to
  `/plugins/menumanager/counts` (only saved searches of the user's menu, counted with GLPI's
  `SavedSearch::execute()`, cached for 60 seconds per user, profile and entities in GLPI's cache;
  the session is released first, so other pages do not wait). The name stays unchanged, because
  GLPI recognizes the current entry by its name.
- Questions, inputs and messages of the plugin use its own dialogs in the style of GLPI
  (`dialogs.js`: Bootstrap modal, red button for deleting; messages as GLPI's toasts), not the
  browser's `alert()`, `confirm()` and `prompt()` – those look out of place, and browsers offer to
  suppress them, after which nothing would happen any more. Only the browser's own question when
  leaving the page with unsaved changes remains (it cannot be replaced).
- The star (`favorites.js`, only loaded with the right "Own menu") asks
  `/plugins/menumanager/favorite` whether the page is a favorite and adds or removes it
  (POST, protected like GLPI's own AJAX requests). The preview posts the layout of the editor to
  `/plugins/menumanager/preview` and gets the rendered menu back.
- Targets chosen in GLPI are stored as their address (class `LinkTargets`): `/Form/Render/<id>`,
  `/front/ticket.form.php?type=<1|2>&itilcategories_id=<id>` (GLPI's form takes them as preset
  values), `/front/knowbaseitem.form.php?id=<id>` (simplified interface:
  `/front/helpdesk.faq.php?id=<id>`), `/front/document.send.php?docid=<id>`. When the menu is
  built, `TargetCatalog::canOpen()` checks them for the user (once per address and request);
  export and import map them by their names like saved searches. E-mail and phone links go through
  `/plugins/menumanager/go/<id>` like other websites; placeholders are replaced only in the
  subject and text of an e-mail link (after the `?`), never in its recipients.
- An entry of GLPI with another page only gets another `page` in the menu array; its key, its
  section and its buttons stay, so GLPI still highlights it on its pages (GLPI marks the current
  entry by the section and entry passed to `Html::header()`, not by the address). Saved searches
  are linked as `/front/savedsearch.php?action=load&id=<id>`, GLPI's own link to load one.
- Page options are added to the link as `?mm_view=collapse,noheader,hidemenus` (GLPI's pages ignore unknown
  parameters). "noheader" loads a stylesheet in the `<head>` of that page (GLPI's top bar) and leaves
  out the meta "menumanager-header" (the own header is not built); "collapse" sets the
  user preference "fold_menu" for that request only, so GLPI renders the menu folded right away,
  and restores it before the session is stored (as a fallback at the start of the next request).
  "hidemenus" loads the stylesheet of the menus hiding at the edge (`autohide.css?m=glpi,panel,…`)
  as if the user had ticked GLPI's menu and the extra menu (`AutoHide::query()` with `$force`); the
  user's own choices for the header and the footer, the mode and the width of the strip stay. Where
  that stylesheet does not apply (GLPI's horizontal layout, windows below 992 px, touch screens) the
  menus stay as they are. It also wins over "collapse": the folded menu is hidden as well.
- GLPI also uses the menu array for the breadcrumbs and the buttons of the current page. Hidden
  entries are therefore left out, except the one of the current page, which is kept and hidden
  with CSS. If the entry of the current page was moved, the section that holds it now takes over
  the key GLPI looks up, so it is highlighted and named in the breadcrumbs.
- Separators are menu entries too (GLPI shows only entries with a link): `menumanager.css` draws
  them as a line or heading by a class on their icon, `menumanager.js` removes their link.
- GLPI's menu search lists `$_SESSION['glpimenu']`, its menu without the hook. For the request of
  the search list (`ajax/fuzzysearch.php`) only, the session holds the menu of the layout instead;
  it is removed at the end of the request (and GLPI builds its own one again on the next page).
- Layouts are stored as JSON in the table `glpi_plugin_menumanager_layouts` (one row per interface,
  profile and user; profile 0 = all profiles, user 0 = not a personal menu), their versions in
  `glpi_plugin_menumanager_versions` (`users_id_owner` = user of a personal menu). The menu applied is
  the personal one (if the user has the right "Own menu"), else the one of the profile, else the
  one for all profiles, else GLPI's. The layouts and versions of a deleted profile or user are
  removed with it. The right is `plugin_menumanager` (READ = 1, UPDATE = 2, own menu = 256).
  The settings of the editor and the favorites are stored per user in
  `glpi_plugin_menumanager_preferences` (JSON: column `settings`, class `Preferences`, and column
  `favorites`, one list per interface, class `Favorites`, column `frequent`, the scores of "Frequently
  visited", class `Frequent`, and column `help_ratings`, the ratings of
  the help, class `HelpRatings`), removed with the user. Comments on ratings below 5 stars are sent
  by the browser (`fetch`, JSON, `credentials: "omit"`) to `https://developer-labs.com/php/feedback.php`
  (fields `subject`, `message`, `rating`, `name`, `email`, `lang`); another receiver, e.g. a copy for
  tests, can be set in GLPI's `config/local_define.php` with
  `define('PLUGIN_MENUMANAGER_FEEDBACK_URL', 'https://…/feedback.php');`. The plugin stores the rating
  afterwards with `POST /plugins/menumanager/helprating` (`key`, `rating`, `sent`). When the menu is
  built, the favorites are put at the top of the layout that applies (`MenuHook::getEffectiveLayout()`).
  Favorites stored as a section of own menus by earlier builds are moved there on installation.
  The number of versions per layout is in GLPI's configuration (context `plugin:menumanager`,
  value `max_versions`). The appearance of the menus is part of the layouts (key `appearance` of
  the layout JSON, class `Appearance`; earlier builds kept it in GLPI's configuration as
  `appearance_*` and per user in the preferences – an update removes these, their files and the
  rights "Change design" and "Change user menu"). Uninstalling
  the plugin first writes the backup (class `Backup`, with the files of the image store), then drops the three tables, these values,
  the image store and the right; "Reset everything" (`/plugins/menumanager/reset`) also writes the
  backup first, then empties the tables, the values and the image store, but keeps the plugin
  and the rights. `/plugins/menumanager/backup` (POST `operation=restore|discard`, same rights as
  resetting) restores or deletes the backup; restoring leaves out rows of profiles and users
  deleted in the meantime and columns this version does not have.
- Extra menu ("side panel" in the code): for users with the setting "panel" on, the sections marked "panel" get the class
  `mm-panel` on their icon (`MenuRenderer::PANEL_CLASS`); `setup.php` then loads `panel.css` and
  `panel.js` (before `menumanager.js`). The sections stay in GLPI's menu array (breadcrumbs,
  buttons and the menu search keep working); `panel.js` shows copies of them in its panel – without
  GLPI's event handlers of its menu, with an own open/close – and `panel.css` decides by the width
  of the window which one is visible (`:has()` hides the originals and keeps room for the panel
  before the script has run). GLPI loads the scripts of plugins at the end of `<body>`, so browsers
  may paint a page before `panel.js` has run: until then `panel.css` draws a stand-in of the column
  (`.page::after`, its colour, width and line; `Appearance::PANEL_PLACEHOLDER` gives it the own
  colour, background image and side, `autohide.css` leaves it out), and `panel.js` builds the panel
  as soon as it runs (not on DOMContentLoaded) and restores its scroll position from
  `sessionStorage` (`menumanager.panelScroll`). The entries themselves can only appear once the
  script has run: GLPI offers plugins no way to put markup or a script before its page content
  (header tags are rendered as empty elements). To take the extra menu out again, remove its lines in `setup.php`
  (layouts keep their "panel" flags, which then do nothing); a copy of the plugin before the panel
  is kept outside the plugin.
- No jumps while a page loads (layout shifts): what the scripts add later has its room from the
  first paint. The symbol of the editor next to "Collapse menu": `menumanager.css` and
  `panel.css` lay the row out as a grid (`1fr auto 1fr`, the button in the middle) for users who
  get the symbol – recognised by the meta `menumanager-editor` in the `<head>`
  (`html:has(meta[name="menumanager-editor"])`), which is parsed before the menu. The scrollbar:
  `html { scrollbar-gutter: stable }` (GLPI's root scroller is `<html>`); the `padding-right`
  that Bootstrap gives `<body>` for dialogs and offcanvas is taken back, as the gutter stays. The
  header: `menumanager.js` (`rememberHeaderRoom()`) saves how much room the header and GLPI's top
  bar take together in the cookie `menumanager_header` (per page path, the last 16 pages, plus
  the last value "*"; wide and narrow windows apart); `setup.php` (`MenuHook::headerReserve()`)
  gives GLPI's top bar that height until the body has the class `mm-header-built`, with a
  stylesheet as a `data:` address in a header tag (no extra request before the first paint; an
  animation gives the height back after 10 s should the script never run). Only in the vertical
  layout.
  The extra menu is fixed at the right edge of the window, which the browser puts left of a shown
  scrollbar but at the very edge on pages too short to scroll (`scrollbar-gutter` keeps the room
  for the page only), so `panel.css` gives `<html>` `overflow-y: scroll` while the column is shown
  (wide windows, vertical layout) – `hidden` while `<body>` has Bootstrap's `modal-open` or
  `overflow: hidden` – and the column and its stand-in sit at the same place on every page.
  Changing pages (Chromium 126+): cross-document view transitions (`@view-transition { navigation:
  auto }` in `menumanager.css`, only with `prefers-reduced-motion: no-preference`). On `pageswap`
  the old page gives GLPI's menu (`mm-sidebar`), the extra menu (`mm-panel`), the header
  (`mm-header`) and a fixed footer (`mm-footer`) a `view-transition-name` – only if visible, and
  only for that moment (a name makes the element a stacking context); `pageshow` from the
  back/forward cache removes them again. The new page has no names and `:root` has
  `view-transition-name: none`, so the page content is not part of the transition and appears as
  usual, while the snapshots of these parts are held over it (`::view-transition-old(…)`,
  animation `mm-hold-snapshot`, 2 s at most) until `menumanager.js` has built everything
  (`init()` adds `mm-page-ready` to `<html>`, the snapshots fade out in 0.12 s). Without this
  the extra menu's entries, the header and the footer appeared 0.2–1 s after the first paint, and
  GLPI's streamed pages were sometimes painted once without GLPI's menu (its logo "blinked").
  `::view-transition { pointer-events: none }` lets clicks through to the new page during the
  transition. Firefox and older browsers ignore it (no `pageswap` with a transition).
- Menu on the right: GLPI places the vertical menu with `position: fixed; left: 0` and moves the
  page aside with `margin-inline-start`; the stylesheet fixes it on the right, puts the margin on
  the other side, lets the flyouts of the folded menu open to the left and mirrors the folding
  arrow – only `@media (min-width: 992px)` and for `html:not([dir="rtl"]) body.vertical-layout`.
  No template or script of GLPI is changed.
- Appearance: while something differs from GLPI, `setup.php` adds the stylesheet
  `/plugins/menumanager/appearance.css?v=<key>` to the `<head>` of every page of logged-in
  users (hook `add_header_tag`; the key is made of the appearance that applies to the user – of
  their own menu, their profile or all profiles –, so browsers may cache it).
  It overrides GLPI's CSS variables of the menu (`--glpi-mainmenu-bg`, `--glpi-mainmenu-fg`, …);
  an own logo is set on GLPI's logo element only (`.navbar-brand .glpi-logo`), so GLPI's variable
  `--glpi-logo` keeps the logo of the palette for the extra menu; inside the main menu the accent
  colour (`--tblr-primary`, used for the current entry) becomes the text colour, so it stays
  readable. The extra menu reads `--mm-panel-bg` / `--mm-panel-fg` (falling back to GLPI's menu
  colours); its logo element has GLPI's class `glpi-logo`, so GLPI shows its palette logo in it.
  An own logo is checked (type PNG by its content, the corners and middles of the edges
  transparent or within a distance of 40 in RGB of the colour of its menu – the own one, for the
  extra menu else the one of GLPI's menu, else the one the browser shows), stored again by GD (only
  the image, no other data of the uploaded file) as `files/_plugins/menumanager/logo.png` or
  `panel-logo.png` and served by `/plugins/menumanager/logo.png` or `/panel-logo.png`.
  A background image (PNG or JPEG by its content, at most 5 MB) is scaled down to 800 × 2400 px,
  stored again by GD (PNG stays PNG, JPEG becomes a JPEG of quality 85) as
  `files/_plugins/menumanager/bg-image`, `panel-bg-image` or `user-bg-image` (user menu) with the
  extension of its type, `.png` or `.jpg` (a new image of the other type replaces it; files of older
  versions without extension are renamed when first used; the backup restores them by their content)
  and served by `/plugins/menumanager/bg-image`,
  `/panel-bg-image` or `/user-bg-image`; the stylesheet puts a layer of the menu colour
  (`color-mix()` with `transparent`) above it. The user menu is styled by the selector
  `.user-menu .dropdown-menu-end` (GLPI's dropdown in the header and in the sidebar).
  Before GD decodes an uploaded logo or background image, its size in pixels is read from the file
  header: more than 50 million pixels, or more than 80 % of PHP's free memory allows (GD needs
  about 5 bytes per pixel), is refused with the reason. A small file can hold a huge image (a PNG of
  140 KB with 12000 × 12000 pixels needs 576 MB in GD), which would otherwise end the request with a
  fatal "memory exhausted" error.

## Development

Tests (in the plugin directory of an installed and active plugin):

```sh
tests/run.sh                             # all tests
MENUMANAGER_CONTAINER=webserver-web-1 tests/run.sh   # inside the Docker container of GLPI
php tests/php/RendererTest.php           # menu logic only, also runs without a database
```

`LayoutTest` and `RendererTest` need no database. `GlpiTest` boots GLPI and uses the database of the
instance: it saves the state of the plugin (its tables, its settings, the own logos and background images, the backup file
and the rights of the profiles) before and restores it exactly afterwards (also after "Reset
everything"), and purges the test objects it creates. The state is also written to
`var/test-state.json` before anything changes: if a run dies (e.g. killed), the next run restores
that state first and purges the objects of the interrupted run (names containing `MMTEST-`).
Every step of the cleanup runs even if an earlier one fails.

Fuzz tests: `FuzzUnitTest` (no database) feeds random and hostile values to the code that cleans
input – wrong types, empty and huge values, broken UTF-8, HTML, dangerous addresses, random changes of
layouts – and checks what the result promises (limits kept, no HTML, only allowed addresses, storable
as JSON, unchanged when cleaned again; the address of a QR code: only websites, e-mail and phone links
up to 1000 characters, always a valid SVG). `FuzzGlpiTest` sends random requests to every address of the
plugin (methods, parameters of every type, broken JSON, random and hostile uploads, a "decompression
bomb"): a request may be refused (4xx), but must never end in a server error or a PHP warning, and
afterwards the stored data must still be clean and GLPI's menu still be built. It restores the state
like `GlpiTest`, also the files of the appearance. The random input comes from one seed, printed at
the start: `MENUMANAGER_FUZZ_SEED=<seed>` repeats a run exactly, `MENUMANAGER_FUZZ_RUNS` sets the
number of inputs per target (default 400; `FuzzGlpiTest` uses a quarter of it per address).

Code coverage: `tests/run.sh` measures it with Xdebug (PHP is started with
`-d xdebug.mode=coverage`; `MENUMANAGER_COVERAGE=0` switches it off). At the end it prints per file
the share of the lines and branches that ran in at least one test, and lists the lines no test ran
in `var/coverage/uncovered.txt` – the place to look for missing tests. The fuzz tests record only
the lines, not the branches (`tests/php/coverage.php`): Xdebug's branch check follows every path
through a function and made each of thousands of random inputs slower than the one before (a full
`FuzzUnitTest` took more than 40 minutes with it, about 20 seconds without coverage); the branches
come from the other tests.

`MENUMANAGER_UNINSTALL_TEST=1 tests/run.sh` also really uninstalls and installs the plugin (drops and
recreates its tables) to test the backup; use it only in an instance made for automated tests,
never in one somebody works with. Without it, the test checks the same with the tables kept. It renders GLPI's real page header to check menu, breadcrumbs and buttons.

Browser test of the editor (clicks, dialog, drag and drop, saving) in headless Chromium, without a
login – GLPI's styles and scripts are loaded from `GLPI_URL`. The same run also opens
`tests/ui/usermenu-test.html`: GLPI's user menu (both copies GLPI puts into the page, the "About"
entry of GLPI 11 and 12) arranged by menumanager.js, with the QR code button of an own link (a click
on the link opens it as before, the button opens the QR code dialog with "Open here"), and
`tests/ui/frequent-test.html`: "Frequently visited" in GLPI's menu (the stars of `favorites.js`,
clicks reported with `p=1`):

```sh
CHROMIUM=/path/to/chromium GLPI_URL=https://glpi.localhost tests/ui/run.sh
SCREENSHOT=/tmp/editor.png tests/ui/run.sh      # also saves a screenshot
# A page from which Chromium returns nothing (it crashed) is opened again, up to three times.
# GLPI in a container: MENUMANAGER_CONTAINER_PATH is required – a pure test instance only, since the
# run replaces its layouts, settings and backup while it lasts
MENUMANAGER_CONTAINER=web MENUMANAGER_CONTAINER_PATH=/var/www/html/glpi-auto/plugins/menumanager tests/ui/run.sh
```

With Chromium as an AppImage, set `CHROMIUM` to an extracted copy (`Chromium.AppImage --appimage-extract`,
then `squashfs-root/AppRun`), not to the AppImage itself: its FUSE mount is removed as soon as Chromium
exits, while helper processes such as `chrome_crashpad_handler` still run and then crash (SIGBUS).

Translations: `tools/update_locales.py` extracts the texts (domain `menumanager`), updates
`locales/*.po` and compiles the `.mo` files (`--check` only reports missing translations). Then
`bin/console cache:clear` in GLPI.

Languages: English (`en_GB`, `en_US`; filled automatically from the source texts), German (`de_DE`; the plugin is
called "Menü-Manager" there), French (`fr_FR`, `fr_CA`, `fr_BE`), Portuguese (`pt_BR`, `pt_PT`, each translated on its
own), Spanish (`es_ES`, `es_419`, `es_MX`, `es_AR`, `es_CO`, `es_CL`, `es_EC`, `es_VE`, one neutral text), Russian
(`ru_RU`), Polish (`pl_PL`), Italian (`it_IT`) and Japanese (`ja_JP`) – the same languages as the plugin PDF2Text.
Outside German the product name stays "Menu Manager". GLPI's own words are used for GLPI's terms (from GLPI's
translations, e.g. French "suivi", Brazilian "acompanhamento", Japanese "フォロー"); Japanese keeps the half-width
spaces between Japanese and Latin text as GLPI's Japanese translation does. The languages other than English and
German were translated with AI assistance (checked automatically: placeholders, help links, tags) – corrections by
native speakers are welcome as issues on GitHub. A file for every regional variant GLPI offers is needed: for a
language without a file, GLPI loads the plugin texts in the default language of the system (e.g. German), while its
own texts follow the user's language; the Spanish and French variants are copies of `es_ES` and `fr_FR`.

Code style and static analysis follow Teclib's plugin template. They need the plugin in the
`plugins/menumanager` directory of a GLPI development checkout (`composer install` in GLPI):

```sh
../../vendor/bin/php-cs-fixer fix --dry-run --diff
../../vendor/bin/phpstan analyse
```

### Release

1. Raise the version in `setup.php` (`PLUGIN_MENUMANAGER_VERSION`), add it to `menumanager.xml`
   (`<version>` with `<download_url>` and `<compatibility>`) and describe it in `CHANGELOG.md`.
2. `tools/release.sh` builds `dist/glpi-menumanager-<version>.tar.bz2` and, with the same content
   but without the parent directory, `dist/menumanager.zip` (without the tests, tools and screenshots).
3. Create a GitHub release with the tag `<version>` and attach both archives.

The plugin catalog reads `menumanager.xml` from the `main` branch, also its screenshots (`<screenshots>`:
`pics/screenshots/*.png` on GitHub, English; the German ones are in `pics/screenshots/de/`). The screenshots are
the ones of the product page on developer-labs.com (taken from its `img/projects/glpi/menu-manager/<lang>/*.webp`),
which also shows the demo video.

`menumanager.xml` also declares the git source in a `<gitupdate>` block (repository, branch `main`).
GLPI and the catalog ignore it; the plugin [Git Plugin Installer](https://github.com/FathiBenNasr/gitplugins)
(`gitplugins`) reads it to offer installs and updates straight from GitHub.

## Need a plugin for your company?

Menu Manager is developed by **[Developer Labs LLC](https://developer-labs.com/en/)**. If your
company needs a GLPI plugin of its own – an extension, an import from other systems, reports,
license or cost management, or an adaptation of an existing plugin – we are happy to help:

- [GLPI development](https://developer-labs.com/en/glpi-development/) – services and finished
  projects ([auf Deutsch](https://developer-labs.com/de/glpi-entwicklung/))
- [Contact](https://developer-labs.com/en/contact/)
  ([Kontakt](https://developer-labs.com/de/kontakt/))

### File headers

Every file starts with a header (comment) naming the plugin, the address of the developer,
copyright, license, the version of the file and its dates:

```php
/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-23
 * @changed   2026-10-26
 */
```

`@created` is the day the file was created. Until the first published release of the plugin (0.9.0), every
file stays at version 0.9.0 without `@changed`, however often it is edited or committed. After that, a changed
file gets `@changed` with the day of the last change and a higher `@version` (each file has its
own version, starting with 0.9.0):

- last digit + 1 (0.9.0 → 0.9.1): bug fixes and small changes,
- middle digit + 1 (0.9.1 → 0.10.0): larger changes,
- first digit + 1 (0.10.0 → 1.0.0): the file was extended a lot or rewritten.

## License

Author: Developer Labs LLC & AI

GPL-3.0-or-later, see [LICENSE](LICENSE). © Developer Labs LLC

Additional terms under section 7 of the GPLv3 (see [NOTICE](NOTICE)): the attribution "the original by
Developer Labs LLC" next to the version in the tab "Info" of the settings and the copyright notices must be kept in all
copies and modified versions; modified versions must be marked as such and must not be presented as
the original of Developer Labs LLC; the names and logos of Developer Labs are not licensed.
