# Lupofy: Branded Short Links and QR Codes

WordPress plugin for Lupofy that creates branded short links on luf.to or your own domain for every post, shows clicks in wp-admin, and generates QR codes. Built by Nexiby LLC.

## Features

* One-click OAuth connection with PKCE. No API keys to paste.
* Auto-create a short link in the background when a post is published.
* Block editor panel and classic editor meta box: copy the short link, see 7-day and total clicks, edit the alias, and download PNG or SVG QR codes.
* Clicks column on Posts, Pages, and other selected public post types.
* Dashboard widget showing top links from the last 7 days.
* `[lupofy_link]` shortcode with optional copy button and QR code.
* Optional share buttons for X, Facebook, LinkedIn, WhatsApp, and Copy link. These are plain links with no third-party scripts.

## Requirements

* WordPress 6.0+
* PHP 7.4+
* A free Lupofy account

## Installation

1. Install the plugin from WordPress.org once it is approved, or upload `lupofy.zip`.
2. Activate the plugin through the Plugins menu in WordPress.
3. Open Lupofy in the WordPress admin sidebar and click Connect to Lupofy.

## Development

```
npm install
npm run build
npm run zip
```

## Links

* https://lupofy.com
* https://docs.lupofy.com
* support@lupofy.com

## License

GPLv2 or later
