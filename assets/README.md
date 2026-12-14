# Plugin Assets for WordPress.org

This folder contains assets for the WordPress.org plugin directory.

## Required Files

### Screenshots (for readme.txt)
Screenshots should be named `screenshot-N.png` where N is the screenshot number.

- `screenshot-1.png` - Store dashboard (Live Preview blueprint, sample WooCommerce orders)
- `screenshot-2.png` - Content & SEO dashboard (Live Preview blueprint, demo data)
- `screenshot-3.png` - Pin to dashboard from an AI answer (simulated demo reply)
- `screenshot-4.png` - Dashboard overview with connected platforms
- `screenshot-5.png` - MCP Abilities Catalog
- `screenshot-6.png` - Google Analytics 4 connection setup
- `screenshot-7.png` - Settings page with API configuration
- `screenshot-8.png` - Weekly email summary (demo data, rendered from the plugin's email template)
- `screenshot-9.png` - Dashboard widget (Live Preview demo data)
- `screenshot-10.png` - Posts list Analytics (28d) column (Live Preview demo data)

Screenshots 1-3 come from the Live Preview blueprint in `blueprints/blueprint.json`, which builds a Store dashboard from sample WooCommerce orders, fills the Google-sourced tiles from saved demo answers and blocks outbound API calls.

Recommended size: 1200x900 pixels (or similar 4:3 ratio)

### Plugin Banner
- `banner-772x250.png` - Low resolution banner (required)
- `banner-1544x500.png` - High resolution banner (recommended)

### Plugin Icon
- `icon-128x128.png` - Low resolution icon (required)
- `icon-256x256.png` - High resolution icon (recommended)

## Notes

- All images should be PNG format
- Use descriptive alt text in readme.txt for screenshots
- Keep file sizes optimized (compress PNGs)
- Banner should represent the plugin's purpose clearly
- Icon should be recognizable at small sizes

## WordPress Playground Blueprint

`blueprints/blueprint.json` powers the WordPress.org "Live Preview" button (opt-in
under the plugin's Advanced settings). WordPress.org reads this exact path from the
plugin's SVN `assets/` directory, so it must stay at `assets/blueprints/blueprint.json`.

It logs in as `admin`, installs and activates this plugin from the WordPress.org
repository, and lands on the plugin's dashboard page. Schema:
https://playground.wordpress.net/blueprint-schema.json
