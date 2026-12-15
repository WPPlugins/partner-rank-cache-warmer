=== Partner Rank Cache Warmer ===
Contributors: partnerrankdigital
Tags: cache, preload, litespeed, wp rocket, stackcache
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Reloads your key pages straight after a cache purge, so the first visitor or crawler never lands on a cold cache.

== Description ==

Every time you save a page, edit a menu or update a plugin, your caching plugin clears its cache. Until someone visits again, those pages are built from scratch on every request. On shared hosting that is slow, and if a crawler hits the site at that moment it can push the server to its limits.

This plugin watches for those purges. A few seconds after one, it loads the pages on your list one at a time, the same way a logged-out visitor would, so each one is cached again before real traffic arrives.

What it does:

* Warms up to 50 pages of your choice, in the order you list them.
* Starts by itself after a purge in LiteSpeed Cache, WP Rocket, 20i StackCache, W3 Total Cache, WP Super Cache, WP Fastest Cache, WP-Optimize, SiteGround Speed Optimizer, Breeze, Hummingbird, Cache Enabler or Autoptimize.
* Also starts after the WordPress events that make most caches purge: publishing or updating content, saving a menu, the Customizer, switching the theme, turning a plugin on or off, and updates.
* Works through the list in small batches with a short pause between pages, so a small server is never flooded.
* Starts straight away, even on a quiet site, without waiting for the next visitor to trigger WP-Cron.
* Shows the response code, load time and cache header for every page in the last run.
* Has a "Warm pages now" button for manual runs.

The first time you activate it, the list is filled with your home page and the links in your menus. Edit it under Settings > Cache Warmer.

= Privacy =

The plugin only requests pages on your own site. It sends no data to any other server, sets no cookies on visitors and stores nothing about them.

== Installation ==

1. Install the plugin from Plugins > Add New, or upload the zip under Plugins > Add New > Upload Plugin, then activate it.
2. Go to Settings > Cache Warmer.
3. Check the list of pages, put your busiest ones first and save.
4. Press "Warm pages now" to test it.

== Frequently Asked Questions ==

= Which caching plugins does it work with? =

It starts by itself after a purge in LiteSpeed Cache, WP Rocket, 20i StackCache, W3 Total Cache, WP Super Cache, WP Fastest Cache, WP-Optimize, SiteGround Speed Optimizer, Breeze, Hummingbird, Cache Enabler and Autoptimize. With any other cache it still starts when you publish or update content, save a menu, change the theme or switch a plugin on or off, and the "Warm pages now" button always works.

= My cache plugin isn't listed. Can I add it? =

Yes, if it fires an action after clearing the cache. Add that action's name with the `partner_rank_cw_purge_actions` filter and the warmer will start whenever it fires.

= Why does the cache header say "miss"? =

That is expected. The page was not cached, so this visit built it and stored it. The next visitor gets the cached copy.

= Will it slow my site down? =

It loads one page at a time with a pause in between, and only after a purge. A run of 20 pages usually takes one to two minutes, depending on how fast your pages build.

= Can I warm more than 50 pages? =

Yes. The limit is there to keep runs short on shared hosting. Developers can raise it with the `partner_rank_cw_max_urls` filter.

= Does it warm the mobile version? =

Not in this version. If LiteSpeed's separate mobile cache is switched on, mobile pages are cached on the first mobile visit as normal.

== Screenshots ==

1. The settings page, with the last run, the page list and the result for every page.
2. The same page on a phone.

== Changelog ==

= 1.0.2 =
* New: starts by itself after a purge in 20i StackCache (the admin bar link and the Purge button on its settings screen), W3 Total Cache, WP Super Cache, WP Fastest Cache, WP-Optimize, SiteGround Speed Optimizer, Breeze, Hummingbird, Cache Enabler and Autoptimize.
* New: starts after a plugin is turned on or off, which makes most caches purge.
* New: shows the StackCache and StackCDN cache headers in the results.
* New: `partner_rank_cw_purge_actions` filter for adding other caches.

= 1.0.1 =
* Fixed: the settings page kept reloading every few seconds, which wiped anything typed into it.
* Fixed: the starting page list could include dead links from unused menus, such as those left by a theme demo import. It now uses the menus your theme displays, skips links to missing or unpublished pages, and leaves out basket, checkout and account pages.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.2 =
Adds automatic warming for 20i StackCache, W3 Total Cache, WP Super Cache and other popular caching plugins.

= 1.0.1 =
Fixes the settings page reloading by itself and dead links in the starting page list.
