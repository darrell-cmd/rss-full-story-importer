=== RSS Full Story Importer ===
Requires at least: 5.8
Requires PHP: 7.4
Stable tag: 1.6.2
License: GPLv2 or later

Imports full stories from an RSS feed that only publishes summaries.

== How it works ==

1. On a schedule (WP-Cron), the plugin reads your feed(s).
2. For each entry it hasn't imported before, it follows the entry's link to the original page.
3. It finds the story on that page (automatically, or with a CSS selector you set), strips
   scripts, share buttons, related-post blocks, ads and similar clutter, and fixes relative links.
4. It downloads the main image (the page's og:image, then the feed's image, then the first image
   in the story) into your Media Library and sets it as the featured image.
5. Optionally it also downloads the images inside the story so you aren't hotlinking.
6. It creates the post (as a draft by default) and adds a credit line linking to the original.

Each imported post stores the source link in the `_rfsi_source_url` custom field, which is how
duplicates are prevented. Deleting an imported post will not cause it to be re-imported.

== Event calendar feeds ==

The plugin can also read calendar (.ics) feeds and add the events to The Events Calendar
(the free version is enough). Each event is matched to its feed entry, so when a time,
location or result changes on the source site, the event on your site is updated instead
of duplicated. Events you delete are not brought back.

EKU sports calendars: https://ekusports.com/calendar.ashx/calendar.ics?sport_id=NUMBER
  1 Men's Basketball   2 Baseball    3 Women's Basketball   6 Football
  7 Men's Golf         8 Women's Golf   10 Softball   14 Men's Tennis   15 Women's Tennis
  19 Volleyball        20 Soccer     22 Cross Country      23 Track & Field
Without a schedule number the feed always shows the current season. To import one specific
season add &schedule_id=NUMBER (e.g. 344 = 2026 baseball). Schedule printout links like
/services/schedule_txt.ashx?schedule=351 are converted to the calendar feed automatically.

Setup: create event categories under Events > Event Categories, then add each calendar URL
under "Event calendar feeds" on the plugin's settings page, tick its categories, and save.

== Poll shortcode ==

[fcs_poll] shows the AFCA FCS Coaches Poll from NCAA.com as a table, refreshed automatically
(every 6 hours by default; the last good copy is kept if NCAA.com can't be reached).
Teams listed under "Highlight" on the settings page (default: Eastern Kentucky) are
highlighted in the table and in "Others receiving votes".

Options:
  [fcs_poll title="FCS Coaches Poll" limit="10" show_others="no" show_dropped="no"
            show_movement="no" show_source="no" highlight="Eastern Kentucky" highlight_color="#861F41"]
Other NCAA.com polls:
  [ncaa_poll url="https://www.ncaa.com/rankings/football/fbs/associated-press"]

The poll is read from the NCAA.com page itself (there is no official feed), so a redesign
of that page could require a plugin update. The preview on the settings page shows any error.

== Setup ==

1. Upload the plugin zip under Plugins > Add New > Upload Plugin, then activate it.
2. Go to Settings > RSS Story Importer.
3. Add each feed URL and tick the categories its stories should go into ("+ Add another feed"
   for more). Choose an author and save.
4. Paste one story link into "Test a story" and save to preview what will be imported.
   If the preview grabs the wrong part of the page, set the "Story selector":
   in your browser, right-click the story text > Inspect, find the element that wraps the
   whole article (often something like <div class="entry-content">), and enter .entry-content
5. Click "Check the feed now" to run the first import. After that it runs on its own.

== Notes ==

* WP-Cron runs when someone visits your site. On low-traffic sites, set up a real cron job
  that calls https://yoursite.com/wp-cron.php every 15 minutes for reliable timing.
* If an entry fails three times (e.g. the page times out), it is skipped. "Clear log and retry
  failed items" resets that.
* If you use Yoast SEO or Rank Math, set the canonical URL in that plugin instead — they
  replace WordPress's built-in canonical tag.
* Plain-text mode (on by default) saves the story with no HTML. Turn it off under Options to keep
  links, formatting and in-story images.
* Developers: the `rfsi_imported_post` action fires after each import with
  ($post_id, $source_url, $feed_item). The `rfsi_max_inline_images` filter (default 15) limits
  how many in-story images are downloaded per post.

== Changelog ==

Full release notes: https://github.com/darrell-cmd/rss-full-story-importer/blob/main/CHANGELOG.md

= 1.6.2 =
* Security fixes: calendar text cleanup order, story test preview, poll links, unsupported page encodings.
* Deleting the plugin now removes its settings.
* Code cleanup.

= 1.6.1 =
* Dashboard > Updates > "Check again" now checks GitHub immediately.
* New "Check for updates" link under the plugin on the Plugins screen.

= 1.6.0 =
* New [fcs_poll] and [ncaa_poll] shortcodes: NCAA.com polls with team highlighting, movement arrows and automatic refresh.
* Plugin updates now come from GitHub releases.

= 1.5.1 =
* Schedule printout links are converted to calendar feeds automatically.
* Web formatting code is removed from event titles, locations and descriptions.

= 1.5.0 =
* Calendar (.ics) feeds import into The Events Calendar (free version) and stay updated.
* Event categories per calendar, optional venues, win/loss tag removal, skip past events.

= 1.4.0 =
* Each story feed can post into multiple categories.

= 1.3.0 =
* Each story feed can have its own category.

= 1.2.0 =
* Plain-text import option (on by default).

= 1.1.0 =
* Sidearm Sports (college athletics) sites supported out of the box.
* Line breaks converted to paragraphs; better handling of resized images.

= 1.0.0 =
* First release.
