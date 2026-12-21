=== Lupofy: Branded Short Links and QR Codes ===
Contributors: nexibyllc, atiqbd4ever
Tags: short links, url shortener, qr code, branded links, click tracking
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create branded short links on your own domain for every post, track clicks in WordPress, and share with QR codes.

== Description ==

Lupofy connects your WordPress site to your Lupofy workspace so published posts and pages can get a branded short link on luf.to or your own custom domain. You can copy the link, track clicks, edit the alias, and download a QR code without leaving wp-admin.

This plugin is for bloggers, publishers, marketers, and agencies who want short links and click counts inside WordPress.

Lupofy is built by Nexiby LLC.

The Lupofy Free plan works with all plugin features within the plan limits of your Lupofy workspace. AI link analytics are available in the Lupofy service at lupofy.com.

= Source code =

The block editor script is built from `src/` with `@wordpress/scripts`. To rebuild it, run `npm install && npm run build`.

= Key features =

* One-click OAuth connection with PKCE. No API keys to paste.
* Auto-create a short link in the background when a post is published.
* Block editor panel and classic editor meta box: copy the short link, see 7-day and total clicks, edit the alias, and download PNG or SVG QR codes.
* Clicks column on Posts, Pages, and other selected public post types.
* Dashboard widget showing top links from the last 7 days.
* `[lupofy_link]` shortcode with optional copy button and QR code.
* Optional share buttons for X, Facebook, LinkedIn, WhatsApp, and Copy link. These are plain links with no third-party scripts.

== External services ==

This plugin connects to Lupofy (https://lupofy.com) to create and manage short links. Short links resolve on luf.to or on a custom domain you configure in Lupofy.

= Connecting =

When you click Connect to Lupofy, the plugin starts an OAuth 2.0 flow with PKCE on lupofy.com. It sends your site URL and site name so Lupofy can authorize this WordPress site. This request is made only when you click Connect.

= Creating or editing links =

When a post is published, or when you create or edit a short link, the plugin sends the post URL, post title, post ID, and site URL to Lupofy.

= Click stats, usage, and domains =

When the Lupofy settings page, Posts list, editor, or dashboard widget loads, the plugin sends link IDs to Lupofy to fetch click stats, plan usage, and available domains.

= QR codes =

When you open a QR code, the plugin sends the link ID to Lupofy and displays the returned image.

No visitor data is sent. Share buttons are plain links with no third-party scripts.

* Terms of Service: https://lupofy.com/terms
* Privacy Policy: https://lupofy.com/privacy

== Installation ==

1. Upload the `lupofy` folder to `/wp-content/plugins/`, or install the plugin from the WordPress Plugins screen.
2. Activate the plugin through the Plugins menu in WordPress.
3. Open Lupofy in the WordPress admin sidebar and click Connect to Lupofy.
4. Choose a domain, post types, alias style, and optional share buttons, then click Save Changes.

== Frequently Asked Questions ==

= Is it free? =

Yes. The WordPress plugin is free, and the Lupofy Free plan works with all plugin features within your workspace plan limits.

= Can I use my own domain? =

Yes. Add and verify a custom domain in your Lupofy workspace, then select it on the Lupofy settings page in WordPress.

= Why does a short page like "blog" get a longer alias on luf.to? =

Aliases on luf.to need at least 5 characters. If a post slug is shorter than that, Lupofy appends a short slugified site name, for example `blog` becomes `blog-yoursite`. Custom domains keep the original slug, even when it is shorter than 5 characters.

= What happens to links if I uninstall? =

Your short links keep working on Lupofy if you disconnect or uninstall the plugin. Uninstalling revokes the site OAuth token and removes plugin options and cached transients. Post link metadata is kept by default so links can reconnect if you reinstall. Enable "Delete all Lupofy data on uninstall" if you also want `_lupofy_*` post meta removed.

= Does it slow down publishing or collect visitor data? =

No. Short links are created in the background after publish, and click stats are batched and cached. The plugin does not load third-party frontend scripts and does not send visitor data to Lupofy.

== Screenshots ==

1. Lupofy settings: connected workspace, plan usage, branded domain, auto-creation rules, and share buttons.
2. Editor short link panel: copy the branded short link, view 7-day and total clicks, edit the alias, and open the link in Lupofy.
3. QR code modal: preview and download PNG and SVG QR codes from the editor.
4. Clicks column: view total clicks and copy or create short links from the Posts and Pages lists.
5. Dashboard widget: Lupofy top links this week.

== Changelog ==

= 1.0.0 =
* Initial release.
* OAuth connect with PKCE.
* Auto-create short links on publish.
* Block editor panel and classic editor meta box.
* Alias editing.
* Clicks column.
* QR codes.
* Dashboard widget.
* Shortcode.
* Share buttons.
* Shows the plan reset date in the Plan Usage card.
