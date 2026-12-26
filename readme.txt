=== Fernwood Action Center ===
Contributors: steventrotter
Tags: nonprofit, advocacy, call to action, petition, activism
Requires at least: 6.0
Tested up to: 7.2
Stable tag: 1.9.3
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Publish Calls to Action: a filterable Action Center page, detail pages, an embeddable block, a public JSON feed, and AI-assisted creation.

== Description ==

Fernwood Action Center helps nonprofits and advocacy groups publish Calls to Action (CTAs): petitions, public comment windows, letter-writing campaigns, volunteer asks - anything you want visitors to act on.

Each CTA has a "Why this Matters" summary, an optional deadline (or an Ongoing flag), ordered Steps to Take, copy-paste Sample Texts, Related Links, Files, and YouTube videos, plus Organization and CTA Type tags.

Features:

* Two action formats: Simple (the classic display) and Guided, an interactive comment builder that helps supporters assemble and edit a comment from selectable talking points and their own words, then copy it and hand off to the submission form.
* An "I Did It" button on every action: supporters mark that they took action, see progress toward an optional goal ("37 people have taken this action. Help us reach 100."), and share the action with friends through their phone's share sheet or a copied link. No sign-in and no personal data.
* An Engagement report with completions, shares, visits from shared links, and comment form opens per action for any date range, plus a CSV download of daily totals for grant reports.
* Action Center listing page via the [cta_list] shortcode: urgent deadline actions first, then ongoing actions, with type and organization filters.
* Per-CTA detail pages with automatic expired notices once a deadline passes.
* Upcoming CTAs block for featuring current actions on any page.
* Automatic Find Your Legislators section for CTAs tagged with the "Contact Your Legislator" type.
* Public JSON feed at /wp-json/action-center/v1/actions so other websites and apps can display your current actions, including a full-content mode for native apps.
* AI-assisted CTA creation through the WordPress MCP plugin: an assistant like Claude can draft complete CTAs from a link, always as drafts for your review.
* JSON import and export of CTAs.
* Automatic updates: the plugin checks its GitHub repository for new releases and updates through the normal WordPress update flow.

Full documentation lives inside the plugin at CTAs > Settings > Documentation.

== Installation ==

1. Upload the plugin zip via Plugins > Add New > Upload Plugin, then activate it.
2. Create a page for your Action Center and add the [cta_list] shortcode.
3. Select that page under CTAs > Settings.
4. Add your first CTA under the CTAs menu and publish.

== Frequently Asked Questions ==

= Does deleting the plugin remove my CTAs? =

Yes. Uninstalling (deleting) the plugin removes all CTAs, their tags, and the plugin settings. Deactivating does not remove anything. Export your CTAs from CTAs > Settings first if you want a backup.

= Does the "I Did It" button collect personal data? =

No. The plugin stores daily totals per action and nothing about any visitor. To limit repeat presses, the visitor's browser remembers which actions it marked done, and the server keeps a salted one-way hash of the IP address and browser in a temporary record that expires within a day. No cookies are set. Completions are self-reported and counted per browser, so treat them as an indication of engagement rather than a verified count of people.

= Does the plugin send any data to you? =

Only if you say yes. After you install it, the plugin asks once whether you'd like to share anonymous usage data. Fernwood Action Center is free, and we build it for small nonprofits, so this shows us which features nonprofits actually use and where to put our time next. Nothing is sent unless you agree.

If you agree, your site sends a short report to steventrotter.com once a week: a random ID made for this purpose, the plugin, WordPress and PHP versions, your language setting, and a few totals, such as how many actions you've published, whether the action bar is on, and how many times visitors marked an action done in the last four weeks. It never sends your site's address, action titles or text, names, email addresses, or anything your visitors type. You can see the exact report, and stop at any time, under CTAs > Settings. Stopping deletes what we hold for your site. To turn the request off for good, add define( 'FERNWOOD_USAGE_DISABLE', true ); to wp-config.php.

= Is the feed private? =

No. The feed intentionally exposes your published, active CTAs so partner sites can amplify them. Drafts, expired, and ended CTAs are never included.

== Changelog ==

= 1.9.3 =
* Changed: the sample AI prompt on the help screen no longer has a colored bar down its left side.

= 1.9.2 =
* Fixed: when an administrator stops the usage report, the request to delete what we hold now waits for an answer. If it fails, the plugin tries again daily until the server confirms it, with one last try if the plugin is deleted.

= 1.9.1 =
* Fixed: a site running this plugin next to another Fernwood plugin could show "There has been a critical error" on every page, because both carry the usage report code. Each copy now steps aside if another has loaded.

= 1.9.0 =
* New: an optional, anonymous usage report, off unless an administrator agrees. The plugin asks once; your choice, the exact report, and a way to stop (which deletes what we hold) are under CTAs > Settings. See the FAQ for what is sent.

= 1.8.0 =
* New: an optional action bar. A slim strip at the top of the site rotates through open actions (soonest deadline first, then ongoing ones). Clicking it opens a drawer of action cards, and a link at the right goes to the Action Center. Off by default; turn it on under Settings > Fernwood Action Center > Action bar.
* Settings for seconds per action, number of cards, and bar, text, highlight, and button colors, with a contrast check. The rotation control is a small pause/play icon. Themes can also override the colors with CSS variables.
* The plugin settings now live under CTAs > Settings, next to the Engagement report. The old Settings menu link redirects there.
* Feature an action in the bar: a checkbox in each action's Action bar box puts it first in the bar and drawer while it is open.
* Accessible by design: rotation pauses on hover and focus, while the drawer is open, and for visitors who prefer reduced motion; a Pause button is always available; Escape closes the drawer.

= 1.7.4 =
* Changed: on a guided action, the "Your Comment Is Copied" step no longer repeats the whole comment in a box. It shows a "Copy my comment again" button instead, which makes the step shorter, especially on phones.

= 1.7.3 =
* Fixed: on a guided action, copying the comment scrolled the page to the very top, away from the buttons below. It now scrolls to the "copied" notice at the start of the next step, and keeps still for readers who prefer reduced motion.

= 1.7.2 =
* Fixed: goal progress and the public count could stay hidden on hosts that cache REST API responses at the server. The page now asks for the current count in a way those caches skip.

= 1.7.1 =
* New: choose where the "I Did It" button sits on an action page: at the top, after Steps to Take, or at the end. Set a site default under Settings and override it per action in the Engagement box. The default is now after Steps to Take; on actions without steps it takes the same spot, above Related Links and Sample Text.
* New: when an action has a goal, its progress bar shows at the top of the page with a link down to the button, wherever the button sits.
* Changed: goal progress now names the goal, "37 people have taken this action. Help us reach 100.", so it no longer reads as 37 out of 100 visitors. Once the goal is met it says so.
* Guided actions keep the button after the copied comment unless it is placed at the top.

= 1.6.1 =
* Fixed: action fields (deadline, format, goal, and the rest) are now readable and writable through the WordPress REST API on every theme. Some themes added this support and others did not.
* Fixed: the Engagement box and report now say "1 share" rather than "1 shares".

= 1.6.0 =
* New: an "I Did It" button at the end of every open action (Simple and Guided). Pressing it records an anonymous completion, thanks the supporter, and offers a Share button that opens the device's share sheet or copies the link.
* New: visits that arrive through a shared link are counted.
* New: an optional goal on any action, shown as "37 of 100 people did this" with a progress bar. The public count stays hidden until 3 people have pressed the button.
* New: CTAs > Engagement report with a date range, per-action totals, and a CSV download of daily totals. A Completions column on the CTA list.
* New: Settings for the button, its text, and the public count, each with a per-action override in a new Engagement box.
* Changed: Guided comment form opens are now an admin-only number in the report rather than a public "comments written" counter. Counts from before this version are kept and listed as undated.
* Changed: engagement is stored as daily totals in its own table, so reports can cover any period. Repeat presses are limited per browser and per day without storing personal data.
* Changed: the public feed gains an engagement object per item (button on or off, public count, goal).
* Fixed: uninstall now also removes the comment character limit and supporter identity settings.

= 1.5.2 =
* Fixed: exporting CTAs now produces a clean JSON file. The export ran while the settings page was already rendering, so the download was wrapped in the admin page's HTML; it now runs on admin_init, before any page output.

= 1.5.1 =
* Changed: the front-end sample-text copy script and the admin deadline and comment-builder scripts are now enqueued from files instead of printed inline, for performance and compatibility.
* Fixed: the Plugin URI now points at a working page.
* Hardening: output escaping, input unslashing, nonce handling, and internationalization brought fully in line with the WordPress.org Plugin Check ruleset. No functional changes.

= 1.5.0 =
* New: the Guided builder now counts characters the way the government form does (regulations.gov allows 5000) instead of counting words. It shows a live "N / 5000 characters" count and will not hand off a comment that is over the limit. The limit is a site default under Settings and can be overridden per action next to the submission URL; set 0 for no limit.
* New: asking supporters for their name, city, and state is now optional. Set the default under Settings and override it per action. When it is off, those details stay out of the public comment - supporters still enter their contact information on the submission form itself. This is useful for federal comments (regulations.gov), which become public record, while a local action can keep it on.
* Changed: the plugin is now named Fernwood Action Center, part of the Fernwood suite of free tools for small nonprofits.
* Changed: Tested up to WordPress 7.1.

= 1.4.2 =
* Changed: in the Upcoming CTAs block, each card's action is now a text link with an arrow rather than a filled button, so a block of cards no longer reads as a wall of buttons. "View More Actions" stays the single button.
* Fixed: the Upcoming CTAs block's "View More Actions" button now aligns to the right as intended. The previous rule relied on auto margins that have no effect on an inline link, so the button sat on the left.

= 1.4.1 =
* Changed: the Guided comment builder now asks for a full name and separate city and state fields, and notes that the comment becomes part of the public record, since a comment signed by a real person from a real place carries more weight than an anonymous form letter.
* Fixed: the "Build Your Comment" and "Your Comment Is Copied" headings are now title case to match the rest of the page.

= 1.4.0 =
* Changed: Guided actions now use a two-part flow. The first screen shows the "Why this Matters" summary, an optional collapsed "learn more" section (videos, files, and links tucked away so they never crowd out the ask), and the comment builder. After the supporter copies their comment, a second screen shows the copied comment, a button that opens the real submission form, and follow-up actions under "More Ways to Help."
* Changed: removed the "I submitted" confirmation checkbox. The submission happens on another site and cannot be verified, so the only tracked event is now the click that opens the submission form, reported honestly as "comments written" rather than as confirmed submissions.
* Changed: the public counter is now off by default and enabled per action (Guided Comment Builder > "Show a public counter of comments written").
* Admin: the Steps box relabels with the Action Format. For a Simple action the steps are the action; for a Guided action they become the follow-up actions shown after a supporter submits their comment.
* Fixed: the listing filter's Apply button now bottom-aligns with the select controls on themes that do not stretch the button group (for example Astra).

= 1.3.0 =
* New: Guided action format, an interactive comment builder. Editors choose Simple or Guided per action; Guided actions offer selectable talking points and personal prompt fields that assemble into an editable draft, a copy button, a submission hand-off, and an "I submitted" confirmation.
* New: soft engagement counters (comments written and confirmed submitted) with an optional goal meter, updated live and served through the public feed. A new public route, action-center/v1/track, records these; it stores only two integers and nothing about the visitor.
* Feed: each item now reports its `format`, and `?full=1` includes a `guided` block (talking points, prompts, framing, submission URL, goal, and counts) for guided actions.
* Security: the AI creation tool no longer lets a user without publish rights push a CTA live; a requested publish is downgraded to draft unless the user can actually publish.
* Fixed: import and export now round-trip every field correctly (the sample-text key mismatch and a nonexistent taxonomy reference are resolved), imported CTAs arrive as drafts for review, and uploads are validated and size-capped.
* Fixed: the listing filters now work without JavaScript and no longer change context on select (WCAG 2.2 3.2.2); they submit with a button.
* Fixed: listing pagination now works when the shortcode is on a static Page.
* Fixed: the Ongoing Actions query is now bounded instead of loading every ongoing action at once.
* Fixed: the sample-text copy control is now a real button using the modern clipboard API with a screen-reader announcement.
* Fixed: the import confirmation notice now displays, and export is sent before page output.
* Hardening: URL fields are stored with esc_url_raw; the block ships with a stylesheet and a consistent text domain; editor assets load only on the CTA screen.

= 1.2.0 =
* Feed: new `?full=1` parameter adds a `content` object to each item with the full body (summary_html, steps, sample_texts, links, videos, button_text), so apps and partner sites can show a complete action without an authenticated request.
* Feed: every item now carries a `modified` timestamp in UTC, so a service watching the feed can tell a new action from an edited one.
* Feed: `image` is now the 768px size instead of 300px, which looks far better on a phone. The old size is still available as `image_small`.

= 1.1.1 =
* Fixed: feed titles and summaries now fully decode HTML entities (curly apostrophes etc. arrive as plain text).

= 1.1.0 =
* Automatic updates via GitHub releases (bundled Plugin Update Checker library, MIT).

= 1.0.0 =
* First public release.
