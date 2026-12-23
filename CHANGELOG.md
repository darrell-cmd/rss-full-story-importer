# Release notes

All notable changes to RSS Full Story Importer.

## 1.6.2 — December 23, 2026

### Security
- Calendar feeds: text in event titles, locations and descriptions is now decoded before web code is removed. Previously, code written in encoded form in a feed (e.g. `&lt;script&gt;`) could survive the cleanup and be saved in an event title when an administrator ran **Check the feed now**.
- Calendar feeds: the event's web link from the feed is now sanitized before it's saved.
- **Test a story** now requires a security token. Previously, a link sent to a logged-in administrator could make the site fetch any web address.
- Poll shortcode: only the address of an NCAA.com rankings page is used, without any query string. Previously, varying the address in a shortcode could create an unlimited number of stored poll copies.

### Fixed
- A story page with an unrecognized character encoding no longer stops the import with an error on PHP 8.
- Poll text containing an encoded `&` symbol is no longer decoded twice.

### Changed
- Deleting the plugin from the Plugins screen now removes its settings, log and stored polls. Imported posts, events, venues and images are kept.
- The release automation refuses version numbers that aren't in the form 1.2.3.
- Code cleanup: removed leftover test hooks, migration code for versions older than 1.4, an unused parameter, a duplicated list of post statuses, and filler comments.

## 1.6.1 — December 23, 2026

### Improved
- **Dashboard → Updates → Check again** now checks GitHub for a new version immediately, instead of using the result saved for up to 6 hours.
- New **Check for updates** link under the plugin on the Plugins screen, which does the same thing.

## 1.6.0 — December 23, 2026

### New: poll shortcode
- `[fcs_poll]` shows the AFCA FCS Coaches Poll from NCAA.com as a table: rank, school, record, points and previous rank.
- Shows first-place votes next to each school, e.g. "Tarleton State (24)".
- Movement indicators: green ▲ for teams moving up, red ▼ for teams moving down, and **NEW** for newly ranked teams.
- Shows the poll date plus the "Others receiving votes" and "Dropped out" lines below the table.
- Highlights chosen teams (default: Eastern Kentucky, matched as "Eastern Kentucky", "EKU" or "Eastern Ky."). A ranked team's row gets a colored bar, a tinted background and bold text, and a team that is only receiving votes is shown in bold. The highlight color can be changed.
- Checks for a new poll every 6 hours by default (adjustable). If NCAA.com can't be reached, the last good copy keeps showing.
- `[ncaa_poll url="…"]` shows any other NCAA.com poll, such as the FBS AP Top 25.
- Shortcode options: `title`, `limit`, `show_others`, `show_dropped`, `show_movement`, `show_source`, `highlight`, `highlight_color`.
- New **Poll shortcode** section on the settings page with a live preview.

### New: updates from GitHub
- The plugin now checks this repository's releases for new versions. Updates appear under **Plugins** with the usual **Update now** button, and auto-updates can be turned on.
- "View details" on the Plugins screen shows the release notes.

### Other changes
- Plugin author set to Jordan Web Solutions; plugin home page set to the GitHub repository.

## 1.5.1 — December 7, 2026

### Fixed
- Schedule printout links such as `ekusports.com/services/schedule_txt.ashx?schedule=351` are now converted automatically to the matching calendar feed. Previously they caused a "not a calendar (.ics) feed" error.
- Web formatting code inside event titles, locations and descriptions is removed. For example, "…Morehead State - &lt;strong&gt;EXHIBITION GAME&lt;/strong&gt;…" now reads "…Morehead State - EXHIBITION GAME…". Events imported with 1.5.0 are corrected on the next check.

## 1.5.0 — December 7, 2026

### New: event calendar feeds for The Events Calendar
- Imports calendar (.ics) feeds into The Events Calendar. The free version is enough; Event Aggregator is not needed.
- Each event is matched to its entry in the feed. When a time, location or result changes on the source site, the existing event is updated instead of duplicated.
- Each calendar can go into one or more event categories.
- Option to remove the win/loss tag from titles ("[W] Baseball at Bellarmine" becomes "Baseball at Bellarmine"). The score appears in the event description as "Result: W 9-4", along with TV and streaming links.
- Option to create a venue from each event's location (e.g. "Louisville, Ky."); later events at the same place reuse it.
- Option to skip events that ended more than a set number of days ago (default: import the whole season).
- Choice of status for new events: Published, Draft, Pending review or Private.
- Events you delete are not brought back. Canceled events are marked "Canceled:" in the title.
- Converts times to your site's time zone, and handles all-day events and feeds that use other time zones.
- "Check the feed now" and the activity log now report events added and updated.

## 1.4.0 — December 7, 2026

### New
- Each story feed can post into **multiple categories**. The category dropdown is replaced with a checklist; sub-categories appear indented under their parent.
- If no categories are ticked for a feed, the Default category is used.

### Changed
- Feeds set to a single category in 1.3.0 keep that category, now shown ticked.

## 1.3.0 — December 7, 2026

### New
- **A category for each feed.** The feed box is now a list: each row holds a feed URL and its category, with **+ Add another feed** and **Remove** buttons.
- The old category setting becomes **Default category**, used by feeds set to "Use default".

### Changed
- Feeds saved in the earlier one-per-line format carry over automatically.

## 1.2.0 — December 7, 2026

### New
- **Plain-text import** (on by default). Stories are saved as plain paragraphs with no HTML, links or in-story images; the featured image is still attached. Turn it off under **Options** to keep formatting.
- In plain-text mode, lines that were only link labels on the original page ("Box Score", "Print Friendly Version", "Share", "Print") are dropped.
- The credit line becomes plain text showing the original story's web address.
- The "Test a story" preview shows the plain-text result.
- Developer filter `rfsi_plain_text_drop_lines` to change the list of dropped lines.

## 1.1.0 — December 7, 2026

### New
- Built-in support for **Sidearm Sports** sites (ekusports.com and most college athletics sites): the story is found automatically with no selector needed.

### Improved
- Removes the "Next Game" box and the "Print Friendly Version" button from imported stories.
- Stories that separate paragraphs with line breaks instead of paragraph tags are converted into real paragraphs.
- Images served through resizing services (such as `images.sidearmdev.com/fit?url=…`) are saved under their real file names, e.g. `Yvens_Paul-01.jpg` instead of `fit.jpg`, and different photos are no longer mistaken for the same one.

## 1.0.0 — December 7, 2026

First release.

- Watches one or more RSS feeds on a schedule (every 15 or 30 minutes, hourly, every 12 hours or daily).
- For each new entry, follows the link to the original page and imports the full story, for feeds that only publish summaries.
- Finds the story automatically, or with a CSS selector you set. Removes scripts, share buttons, related-post blocks, ads and similar clutter, and fixes relative links and lazy-loaded images.
- Downloads the story's main image into the Media Library and sets it as the featured image. It tries the page's sharing image first, then the feed's image, then the first image in the story, and works with image URLs that have no file extension.
- Option to download images inside the story too, so nothing is loaded from the other site.
- Removes the lead image from the story text when it matches the featured image, so it doesn't show twice.
- New posts can be drafts, pending review, published or private, with a chosen post type, category and author, and optionally the original publish date.
- Optional credit line linking to the original story, and an option to point the canonical URL at the original.
- Falls back to the feed's own text if the full story can't be fetched.
- Never imports the same story twice, even after a post is deleted. Entries that fail three times are skipped.
- Settings page with a **Test a story** preview, a **Check the feed now** button and a log of recent activity.
- Developer hooks: the `rfsi_imported_post` action and the `rfsi_max_inline_images` filter.
