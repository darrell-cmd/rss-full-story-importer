# RSS Full Story Importer

WordPress plugin by Jordan Web Solutions.

- **Story feeds:** follows each new RSS entry to the original page and imports the full story and its main image as a post (plain text or formatted), into one or more categories per feed.
- **Event calendar feeds:** imports calendar (.ics) feeds into The Events Calendar (free version) and keeps events updated as times, locations and results change.
- **Poll shortcode:** `[fcs_poll]` shows the AFCA FCS Coaches Poll from NCAA.com with chosen teams highlighted; `[ncaa_poll url="…"]` for other NCAA.com polls.

See `readme.txt` for setup details.

## Installing

Download `rss-full-story-importer.zip` from the latest [release](../../releases/latest) and upload it under **Plugins → Add New → Upload Plugin**.

## Updates

The plugin checks this repository's releases. To publish a new version:

1. Raise `Version:` in `rss-full-story-importer.php` (and `RFSI_VERSION`).
2. Create a release tagged with that version (e.g. `v1.6.1`) and attach `rss-full-story-importer.zip`, whose top folder must be `rss-full-story-importer/`.

Sites running the plugin then see the update under **Plugins** within about 6 hours.
