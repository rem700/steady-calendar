=== Calmora Calendar ===
Contributors: dmitryzar
Tags: google calendar, ical, calendar, events, booking
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.6.9
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Show Google Calendar or any iCal link on your site, or just your free time for bookings. Stays connected and e-mails you if it doesn't.

== Description ==

Calmora Calendar displays events from Google Calendar and from any iCal / ICS / webcal link (Outlook, Apple iCloud, Airbnb, Booking.com, Teamup, holidays…) on your WordPress site.

* Calendar links (iCal) work without any Google setup; recurring events, exceptions and time zones (including Outlook's) are handled.
* Per calendar: show events, show only "Busy", or hide it (it then only blocks free slots).
* Free slots: visitors see when you are free — never your events — and send a request by e-mail, WhatsApp, Telegram, Instagram or your own booking link, with the date and time filled in.
* E-mail alert when the calendar stops updating (connection lost, a link failing, scheduled tasks stopped), and another when it works again.
* Schema.org Event markup so upcoming events can appear in search results.
* Scripts load only when a calendar scrolls into view.

* Public and private calendars, read-only access.
* Clear connection status in the admin: connected, last problem, what to do about it.
* Plain-language explanations of Google errors instead of codes.
* Secrets and tokens are encrypted at rest.
* No bundled Google SDK, so no conflicts with other plugins that ship one.

Show it with the **Calmora Calendar** block or the `[calmora_calendar]` shortcode:

* Month, week and list views with a view switcher; list view on phones.
* Looks like your theme out of the box: fonts and colours are taken from the theme (block themes: theme.json palette; classic themes: the page's link colour).
* Extensive styling: accent, event, button, today, grid, background and title colours; title font and size; event text size; corner radius; event style (filled, soft, outline, dot); button style; grid style; spacing; shadow; toolbar layout and content — site-wide in the settings, per block in the editor sidebar, or as shortcode attributes.
* Private events show only as "Busy". Calendar addresses never appear in the page.
* Event details dialog with "Add to my Google Calendar" (works with any language).

== External services ==

This plugin connects to Google to read the calendars you choose (only if you connect a Google account), and downloads the calendar links (iCal) you add from the servers they point to.

* accounts.google.com — the consent screen where you approve access.
* oauth2.googleapis.com — exchanges and refreshes access tokens; revokes access when you disconnect or delete the plugin.
* www.googleapis.com/calendar/v3 — reads your calendar list and the events of the calendars you select, and opens/closes change-notification channels.

With instant updates on, Google sends short notifications (no event content, only "something changed") to this site's REST endpoint /wp-json/calmora-calendar/v1/push.

FullCalendar (MIT licence, bundled in assets/vendor/fullcalendar) draws the calendar. No external scripts or fonts are loaded.

Requests are made when an administrator connects, refreshes or syncs, and automatically every 15 minutes to check selected calendars for changes. Google Terms of Service: https://policies.google.com/terms — Privacy Policy: https://policies.google.com/privacy

== Changelog ==

= 0.6.9 =
* The block editor's calendar list (REST route calendars) now requires the manage_options capability.

= 0.6.8 =
* Renamed to Calmora Calendar (slug calmora-calendar).
* Removed the custom CSS setting; use the styling options or the theme's Additional CSS instead.
* Translation files are no longer bundled; translations come from translate.wordpress.org.

= 0.6.7 =
* Prepared for the WordPress.org plugin directory: database queries use identifier placeholders, admin input is sanitized on arrival.

= 0.6.6 =
* Time-grid rows of an hour or more are labelled as ranges (10:00–12:00), so the end of the day is visible.

= 0.6.5 =
* Taller rows in the time grid for 1- and 2-hour steps.

= 0.6.4 =
* Day view; time grid hours and row length (e.g. 10:00–24:00 in 2-hour rows); clicking a date in the month opens that day.

= 0.6.3 =
* Legend with on/off toggles when one calendar combines several calendars in their own colours; colour picker for calendar links.

= 0.6.2 =
* Rename events per calendar ("shown on the site as"), e.g. to translate a holiday calendar for one language version.

= 0.6.1 =
* Settings page starts with the two ways to connect side by side: by iCal link or with a Google account.

= 0.6.0 =
* Calendar links (iCal / ICS / webcal) as a second source, no Google account needed.
* Per-calendar privacy: show events, only "Busy", or hidden.
* Free-slots view with one-click booking requests (e-mail, WhatsApp, Telegram, Instagram, own link).
* E-mail alerts when updates stop, and when they work again.
* Schema.org Event markup for search engines.
* Calendar scripts are loaded only when a calendar comes into view.

= 0.5.3 =
* Fix: the calendar could keep re-measuring itself while idle (list view); it now reacts only to width changes. Narrow week view shows titles only.

= 0.5.2 =
* Narrow week view: weekday letter above the date, slimmer time axis; list times stay on one line.

= 0.5.1 =
* Fits any container: layout adapts to the calendar's own width (sidebar, column, full width), not the screen. Shorter weekday headers, one-line titles and dots in tight month grids, wrapping toolbar; never wider than its parent.

= 0.5.0 =
* Languages: interface translated into Russian, Ukrainian, Hungarian and German (admin, block editor, front end); .pot included for other languages.
* Dates, times and the first day of the week follow the visitor-facing page language automatically (or the site settings, if you prefer).
* Private-event and untitled-event labels are shown in the page language, also on multilingual sites (Polylang, WPML).

= 0.4.0 =
* Stage 4: front-end calendar (block + shortcode), theme-matched styling with extensive appearance options, privacy-safe public events endpoint, server-rendered fallback list.

= 0.3.0 =
* Stage 3: instant updates. Google notifies the site about changes (push channels, renewed automatically, closed on deselect/disconnect/deactivation/uninstall); the 15-minute check stays as a safety net.

= 0.2.0 =
* Stage 2: events from selected calendars are copied to a local table and kept in sync (change check every 15 minutes, full refresh every 6 hours), "Sync now" button, per-calendar status, upcoming-events preview.

= 0.1.1 =
* Works on PHP 7.4 and newer.

= 0.1.0 =
* Stage 1: Google connection, status panel, calendar selection.
