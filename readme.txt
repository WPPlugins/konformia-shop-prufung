=== Konformia Shop-Prüfung ===
Contributors: immsch
Tags: dsgvo, impressum, datenschutz, barrierefreiheit, dark-patterns
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Checks Impressum, Rechtstexte, tracking, prices, payment, accessibility and dark patterns, free.

== Description ==

This plugin sends this shop's address to konformia.at on request and then
shows the numbers from the free check: possible gaps, notes, matching
points, and points that could not be checked, plus a link to the report
in a new tab. The report preview shows the first three possible gaps in
full.

With an account at konformia.at you get more than the plugin shows: all
findings with location and reasoning, a check every week with an e-mail
when something changes, a dashboard for your shops and the report as PDF.
The account starts as a 14-day free trial (no card, ends by itself) from
the report page. With a Watchdog or Agentur subscription you also get the
"Laufend geprüft" seal for your site.

Checked topics:

* Impressum: mandatory disclosures for Austria/Germany, plus VAT ID and e-mail
* Datenschutzerklärung, AGB and Widerrufsrecht/Rücktrittsrecht (the FAGG/BGB
  right of withdrawal), compared against what the shop actually loads
* Trackers that fire before the cookie-banner is confirmed, and whether the
  "reject" button actually works
* Server location of loaded services, and tracker subdomains cloaked behind
  the shop's own hostname (CNAME cloaking)
* Grundpreis, shipping cost and delivery time on product pages
* Payment providers shown only in the cart or checkout
* Wording of the order button and, where it applies, the withdrawal button
* Pre-ticked consent checkboxes, and outdated legal references still cited
  in the texts (for example an expired framework)
* Whether the legal texts read like a template copied from the other
  country's law
* Accessibility (WCAG 2.1 AA under BaFG/BFSG) and dark patterns (countdowns,
  pre-ticked add-ons, costs added late) on homepage, product page and
  checkout: the finding, count and legal basis are free; the page-by-page
  detail needs a Watchdog or Agentur subscription at konformia.at

The plugin does not label anything a violation, and it is not legal
advice. It writes nothing to the shop, does not suggest wording, and does
not store credentials. Ownership is proven only through a randomly
generated secret that is served over a publicly readable route of this
shop and matched by konformia.at itself.

Which of the above actually run depends on the chosen country: a few checks
apply only in Austria or only in Germany, since the underlying law differs.

Usage: under Tools -> Shop prüfen, choose the country and click "Shop
jetzt prüfen". The plugin then polls konformia.at for progress and shows
the numbers plus the link to the report.

The plugin's own screens are in German, since the service is built for
shop owners in Austria and Germany.

== Installation ==

1. Upload the plugin folder to wp-content/plugins/, or install it as a ZIP file.
2. Activate the plugin under "Plugins".
3. In wp-admin, go to "Tools -> Shop prüfen", choose the country, and
   click "Shop jetzt prüfen".

== Frequently Asked Questions ==

= Does the check cost anything? =

The check is free, one per shop every 30 days. The report preview shows
the totals, the checked areas and the first three possible gaps in full.
All findings, weekly checks and the account dashboard come with the free
14-day trial, started with your e-mail address on the report page. After
that, Watchdog and Agentur are paid subscriptions at konformia.at; the
trial ends by itself and is never converted automatically.

= What is the dashboard? =

Your account at konformia.at. It lists your shops with their open points,
the history of every check, the report as PDF, and settings such as the
country. You log in with the link from our e-mail or under
https://konformia.at/anmelden. The plugin itself stores no account data.

= How does konformia.at know this shop belongs to me? =

On activation, the plugin creates a random secret and serves it at
/wp-json/konformia/v1/verify. When a check starts, the plugin sends the
same secret along, and konformia.at fetches the route itself and
compares the two values. Ownership only counts as proven on a match.

= Does the plugin change anything in my shop? =

No. It does not read content from the shop and does not write anything
to it. It only triggers the scan at konformia.at and shows its numbers
and report link in wp-admin.

= Where does the report live? =

It sits at a separate, non-discoverable address at konformia.at and is
not copied into the shop. The link stays saved in wp-admin even after
the underlying check has long since finished.

= The plugin reports an error even though the shop is online. Why? =

The most common reason: the shop is not publicly reachable, for example
because of a password on the front page, a maintenance page, a firewall,
or a staging environment without a public address. In that case,
ownership proof fails because konformia.at cannot reach this shop's
/wp-json/konformia/v1/verify route from outside, and an error message
appears instead of a result. The plugin itself is not broken in this
case.

= How often can I check a shop before it costs anything? =

One check per shop is free for 30 days. Clicking "Shop jetzt prüfen"
again within that time shows the existing report at konformia.at
instead of creating a new one.

== Screenshots ==

1. The "Shop prüfen" tools page with the country selector
   (Austria/Germany) and the "Shop jetzt prüfen" button.
2. The result view after a completed check, showing the numbers for
   possible gaps, notes, matching points, points that could not be
   checked, and the link to the report.

== External services ==

This plugin connects to the external service konformia.at to check this
shop for possible gaps in legally required texts.

What is sent: this shop's hostname, the chosen country (Austria or
Germany), and a randomly generated secret that only proves this plugin
is running on this shop. No customer data, orders, or shop content is
transmitted.

When: only when "Shop jetzt prüfen" is actively clicked in wp-admin, and
afterward while the result is being polled.

What for: konformia.at then checks the shop's publicly visible legal
texts (for example imprint, right of withdrawal, privacy policy) and
returns numbers plus a link to the report.

Provider: konformia.at. Privacy policy:
https://konformia.at/datenschutz

== Changelog ==

= 1.3.0 =
* New switch "Google Fonts lokal laden": copies the Google Fonts your theme loads to your own server once and serves them from there, so visitors' IP addresses no longer go to Google. Covers fonts enqueued through WordPress; switching it off removes the copies.

= 1.2.0 =
* Explains what the konformia.at account adds (all findings, weekly checks, dashboard, PDF, seal) and links to the login. The report link now reads "Bericht öffnen", since without an account it opens the preview.

= 1.1.0 =
* Lists the legal pages (imprint, privacy policy, terms, withdrawal) with open points and links each one to the WordPress editor ("Seite bearbeiten"). The plugin still writes nothing to your site.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.0.0 =
Initial release.
