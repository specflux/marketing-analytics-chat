=== Specflux Marketing Analytics Chat ===
Contributors: specflux, stephen1204paul
Donate link: https://www.specflux.com/
Tags: analytics dashboard, google analytics, search console, seo, ai chat
Requires at least: 7.0
Tested up to: 7.0
Stable tag: 0.5.0
Requires PHP: 8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Build analytics dashboards and ask AI about Google Analytics, Search Console, Bing and your SEO plugin data. Pin answers as tiles.

== Description ==

Specflux Marketing Analytics Chat lets you ask questions about your marketing data in plain English, right inside WordPress. Connect Google Analytics 4, Google Search Console, and Microsoft Clarity, then chat with an AI assistant — or any MCP-compatible client — to get instant insights and recommendations.

Connecting Google Analytics 4 and Search Console takes one click: sign in with Google through Specflux's hosted OAuth service and there's no need to create your own Google Cloud project or OAuth client. Already have your own OAuth client? It keeps working — the hosted sign-in is just the default. See External Services below for exactly what that involves.

= Dashboards =

* **Dashboard builder** - Create as many analytics dashboards as you like and fill them with figures, trend lines, bar charts, funnels and tables from every connected source. Start from a template (Overview, Store, Leads, Donations, Content & SEO and more) or a blank dashboard
* **Pin to dashboard** - Every tool the AI Assistant used to answer you has a Pin button, so a good answer becomes a tile that stays up to date
* **Ask about this tile** - Every tile has an Ask button that opens the AI Assistant with a short question already typed in. Nothing is sent until you press Send
* **Targets and formulas** - Give a figure a target, or work out one figure from other tiles, such as revenue divided by orders

= Google Analytics 4, Search Console & Microsoft Clarity =

* **Google Analytics 4** - Traffic metrics, user behavior, conversions, real-time data
* **Google Search Console** - Search performance, queries, indexing status
* **Microsoft Clarity** - Session recordings, heatmaps, user behavior insights
* **Matomo** - Visits, top pages, traffic sources and goals from your self-hosted Matomo or Matomo Cloud, as an alternative to Google Analytics
* **Google Business Profile (Beta)** - How people find and contact your business on Google Search and Maps: views by Search or Maps and mobile or desktop, website clicks, calls, direction requests, the searches that showed your business, and your review count and rating. Beta: it needs your own Google Cloud OAuth client and Google's approval for the Business Profile APIs, and has not yet been checked against a live Business Profile (see the FAQ for the steps)

= Bing, Page Speed & Your SEO Plugin =

* **Bing Webmaster Tools** - Clicks, impressions, top queries and pages from Bing and Microsoft Copilot search, next to your Google numbers
* **PageSpeed Insights** - Speed scores, real-visitor Core Web Vitals and the biggest fixes for any page on your site, or a speed check of your most-visited pages
* **Your content and SEO plugin** - The chat reads your published posts and the titles, meta descriptions, focus keywords and noindex settings from Yoast SEO, Rank Math, All in One SEO or SEOPress, joins them with your traffic and search data, and finds what to fix: pages with many impressions but few clicks, missing or duplicate meta descriptions, traffic pages set to noindex, focus keywords nobody searches for, and posts that haven't been updated in a year
* **Form entries** - Which pages and traffic sources bring you leads? The chat counts submissions from Contact Form 7 (with Flamingo), Fluent Forms, Gravity Forms, Formidable Forms, Ninja Forms and WPForms straight from your own database, then joins them with your Google Analytics views to show lead conversion rate per page and UTM source. Names, emails and messages are never read
* **WooCommerce sales** - Where did your sales come from? The chat groups your paid WooCommerce orders by channel (organic search, paid search, social, email, referral, direct), source, campaign, device or landing page, shows revenue and the change versus the previous period, and walks through your store funnel from Google Analytics shop events or sessions to orders. It uses the last-click order attribution WooCommerce records at checkout. Only totals are read, never customer names, emails, addresses or order numbers
* **Privacy-first analytics plugins** - No GA4? If Burst Statistics, Independent Analytics or Koko Analytics is already recording visits on your site, the chat reads its visitors, pageviews, top pages and referrers straight from your own database and tells you which plugin the numbers come from. No personal data is read and nothing leaves your site

= Weekly Email Summary & Per-Post Stats =

* **Weekly Email Summary** - Every Monday morning, a short email compares last week with the week before: sessions, users, and page views, top pages and traffic sources, Search Console clicks, impressions, CTR, and position with your top queries, plus Clarity engagement. On for new installs (sent to the site admin); sites updating from an earlier version can turn it on under Settings > Email, where you can also change recipients
* **Views and Clicks on Every Post** - An "Analytics (28d)" column in your Posts and Pages lists shows each post's Google Analytics views and Search Console clicks and average position. Click a number to ask the AI how that post can do better. The same numbers appear in an "Analytics (28 days)" panel in the block editor

= AI Chat & MCP Features =

* **Built-in AI Chat** - Chat with your analytics data through the WordPress AI Client built into core. You pick your AI provider once under Settings > Connectors; this plugin stores no AI keys of its own
* **Answers grounded in your numbers** - The assistant knows today's date, your site and which sources are connected, pulls from several sources in one answer, states the exact dates its numbers cover, compares with the previous period, and ends with what to do next. It is told never to make up a number
* **MCP-Native Architecture** - Exposes analytics as MCP abilities for any compatible AI assistant
* **Interactive Onboarding Wizard** - Step-by-step setup with guided configuration
* **Analytics at a Glance Dashboard** - Dashboard widget with sparkline trends and an "SEO: N issues to fix" row with a button that asks the AI what to fix first
* **Weekly Email Summary** - Last week against the week before for each connected platform, including Bing search and the top SEO issues to fix
* **Admin Bar Pulse Indicator** - Quick analytics status in the WordPress admin bar
* **Smart Prompt Templates** - Auto-installed prompts for common analytics questions
* **MCP Abilities Catalog** - Browse all available analytics abilities in one place
* **Connection Depth Prompts** - Contextual prompts that adapt to your connected platforms
* **Multi-Platform Support** - Connect all your marketing data sources
* **Secure Credentials** - OAuth 2.0 and encrypted API key storage
* **Smart Caching** - Reduce API calls with intelligent caching
* **Cross-Platform Analysis** - Compare data across all connected platforms

= More With the Pro Add-on =

* **YouTube Analytics (Beta)**: views, watch time, subscribers, top videos, traffic sources and countries, using your own Google Cloud client (Pro)
* **HubSpot CRM (Beta)**: open, won and lost deal value by pipeline, stage and source, using your own HubSpot Service Key (Pro)
* **Ad platforms and SEO data (Pro)**: Google Ads, Microsoft Advertising, Meta Ads, TikTok Ads (Beta), Pinterest Ads (Beta), LinkedIn Ads (Beta), DataForSEO and Ahrefs. See Free and Pro below

= How It Works =

1. Connect your analytics platforms via OAuth or API keys
2. Use the built-in AI chat right inside WordPress (works out of the box on WordPress 7.0)
3. Ask questions like "How did my traffic change this week?"
4. Get AI-powered insights and recommendations

Prefer to use an external AI client (Claude Desktop, ChatGPT, Cursor)? Install the optional MCP Adapter plugin (see Requirements) to expose these tools over the Model Context Protocol.

= Free and Pro =

Everything described above is free, with no trial period, usage limit or locked screen. A separate add-on, Specflux Marketing Analytics Chat Pro, connects more tools. It is a second plugin that you install next to this one. This plugin works fully without it.

**Free (this plugin)**

* Dashboard builder with templates, pin-from-chat tiles and "Ask about this tile"
* Google Analytics 4, Search Console, Microsoft Clarity, Matomo, Bing Webmaster Tools and PageSpeed Insights
* Google Business Profile (Beta), through your own Google Cloud client
* Your SEO plugin, form entries, WooCommerce, Easy Digital Downloads, SureCart (Beta), GiveWP and Jetpack Stats data
* Built-in AI chat, MCP abilities for other AI assistants, dashboard widget, weekly email summary and per-post stats

**Specflux Marketing Analytics Chat Pro adds**

* Google Ads, Microsoft Advertising and Meta Ads performance, with return on ad spend
* TikTok Ads (Beta), Pinterest Ads (Beta) and LinkedIn Ads (Beta) spend, clicks, conversions and campaigns, through your own developer app. Beta: not yet checked against a live ad account
* YouTube Analytics (Beta): views, watch time, subscribers, top videos, traffic sources and countries, using your own Google Cloud client
* HubSpot CRM (Beta): open, won and lost deal value by pipeline, stage and source, using your own HubSpot Service Key
* Facebook and Instagram insights
* DataForSEO keyword, backlink, ranking and competitor data, and Ahrefs backlink and keyword data
* Email platforms (Mailchimp, Klaviyo, Brevo, MailerLite, ActiveCampaign), Stripe, AffiliateWP, subscription revenue, and call tracking (CallRail, WhatConverts)
* WooCommerce revenue by landing page and keyword
* Traffic and revenue forecasts, alerts for unusual changes, AI insight cards and SEO quick wins on the dashboard, with extra sections in the weekly email
* Export to Google Sheets
* On the Agency plan: Slack and WhatsApp alerts, white-label reports, shareable report links and a "Client sites" rollup that reads the saved totals of the sites you manage through their agency link

Plans and prices are on https://specflux.com/pro/pricing/. The Connections screen in this plugin shows one short card about the add-on, and hides it when the add-on is licensed.

= Requirements =

* WordPress 7.0 or higher (includes Abilities API and AI Client in core)
* MCP Adapter plugin (optional; only needed to connect external AI clients such as Claude Desktop or Cursor). It is available from GitHub at https://github.com/WordPress/mcp-adapter and is not required for the built-in chat.
* PHP 8.1 or higher
* SSL certificate (HTTPS) for OAuth connections
* PHP extensions: json, curl, openssl (sodium via ext-sodium or the polyfill bundled with WordPress)

= External Services =

This plugin sends data to the external services listed below. Each service is
contacted only after you connect the corresponding platform on the plugin's
Connections screen. A site with no connections configured makes no external
requests.

**Google Analytics 4 and Google Search Console** (provided by Google LLC)

What it is used for: reading your own analytics and search-performance data so
it can be shown in the plugin dashboard, exposed as MCP abilities, and used to
answer questions in chat.

What is sent and when: connecting an account sends your authorisation request to
accounts.google.com, and access and refresh tokens are exchanged against
oauth2.googleapis.com. Once connected, report requests go to
analyticsdata.googleapis.com (GA4 traffic, behaviour, and conversion metrics),
analyticsadmin.googleapis.com (the list of your GA4 properties, requested during
connection setup), and searchconsole.googleapis.com (search queries, clicks,
impressions, and indexing status). Each request carries your OAuth access token,
the GA4 property ID or Search Console site URL being queried, and the date range
and metrics requested. Requests are made when you open a plugin screen whose
cached data has expired, when you refresh the dashboard widget, when an
ability is run from the built-in chat or an external MCP client, when the
weekly summary email is prepared (once a week, if enabled), and when the
Posts or Pages list needs fresh per-post numbers (at most every 12 hours). No post
content, visitor records, or other personal data from your WordPress site is
sent. When you disconnect, the token is revoked at oauth2.googleapis.com.

Terms of service: https://developers.google.com/terms
Privacy policy: https://policies.google.com/privacy

**Google Business Profile** (provided by Google LLC) (Beta)

What it is used for: reading the performance of your own Business Profile
(views on Google Search and Maps, website clicks, calls, direction requests, the
searches that showed your business, and your review count and average rating).

What is sent and when: only after you add your own Google OAuth client under
Settings > Google API and click "Connect with Google" on the Google Business
Profile panel. This sign-in never goes through the Specflux Google sign-in
service. Your authorisation request goes to accounts.google.com and tokens are
exchanged against oauth2.googleapis.com. Once connected, requests go to
mybusinessaccountmanagement.googleapis.com (your Business Profile accounts),
mybusinessbusinessinformation.googleapis.com (the names of your locations),
businessprofileperformance.googleapis.com (daily metrics and search keywords)
and mybusiness.googleapis.com (review count and average rating). Each request
carries your OAuth access token and the location being read, plus a date range
for metrics. Requests are made when you load or test the connection and when a
Business Profile ability or dashboard tile is run and the cached result (six
hours) has expired. Review text and reviewer names are not read or stored; only
the count and average rating are kept. No data from your WordPress site is sent.

Terms of service: https://developers.google.com/terms
Privacy policy: https://policies.google.com/privacy

**Specflux Google sign-in service** (provided by Specflux Group, api.specflux.com)

What it is used for: letting you connect Google Analytics 4 and Search Console
with one click, without creating your own Google Cloud project. It holds the
Google OAuth client credentials so this plugin does not have to ship them. It is
not used if you enter your own Google OAuth client ID and secret under Settings
> Google API.

What is sent and when: when you click "Connect with Google", the plugin sends the
service being connected (GA4 or Search Console), the URL of your Connections
screen to return to, and a random one-time nonce, and receives the Google
sign-in link. After you approve access, Google redirects through the service,
which exchanges the authorisation code with Google, holds the resulting tokens
for at most five minutes, and hands them to your site once over HTTPS, after
which they are deleted from the service. Thereafter, whenever your access token
expires (about once an hour while the connection is in use), your site sends its
refresh token to the service, which obtains a fresh access token from Google and
returns it. The service does not receive, proxy, or store any analytics data,
and does not retain tokens beyond the handoff described above.

Terms of service: https://www.specflux.com/terms-conditions/
Privacy policy: https://www.specflux.com/marketing-analytics-chat/privacy-policy/

**Microsoft Clarity** (provided by Microsoft Corporation)

What it is used for: reading your own Clarity project's behavioural metrics,
including session counts, engagement and scroll data, and the insights Clarity
derives from session recordings and heatmaps.

What is sent and when: the plugin calls the Clarity Data Export API at
www.clarity.ms. Each request carries your Clarity API token and project ID,
together with the number of days and the dimensions requested. Requests are made
when cached Clarity data has expired and a plugin screen, a dashboard widget
refresh, an MCP ability, or the weekly summary email asks for it. Clarity permits ten export requests per
project per day, so responses are cached for one hour.

Terms of use: https://clarity.microsoft.com/terms
Privacy statement: https://privacy.microsoft.com/privacystatement

**Bing Webmaster Tools** (provided by Microsoft Corporation)

What it is used for: reading your own site's Bing search performance (clicks,
impressions, queries, pages) and crawl statistics.

What is sent and when: after you save a Bing Webmaster API key and site URL on
the Connections screen, the plugin calls the Bing Webmaster API at
ssl.bing.com. Each request carries your API key and your site URL. Requests are
made when you save or test the connection and when a Bing ability is run from
the built-in chat or an external MCP client and the cached result (six hours)
has expired.

Terms of use: https://www.microsoft.com/servicesagreement
Privacy statement: https://privacy.microsoft.com/privacystatement

**Matomo** (your own Matomo server, or Matomo Cloud provided by InnoCraft Ltd)

What it is used for: reading your own site's Matomo analytics (visits, top
pages, traffic sources, goals).

What is sent and when: after you save a Matomo URL, Site ID and Auth token on
the Connections screen, the plugin calls the Matomo Reporting API at the Matomo
URL you entered, and nowhere else. Each request is an HTTPS POST that carries
your Auth token (in the request body, not the address), the Site ID and the
date range, plus the report being read. Requests are made when you save or test
the connection and when a Matomo ability is run from the built-in chat or an
external MCP client and the cached result (one hour) has expired.

Matomo Cloud terms of use: https://matomo.org/terms/
Matomo privacy policy: https://matomo.org/privacy-policy/

**Google PageSpeed Insights** (provided by Google LLC)

What it is used for: measuring the speed and Core Web Vitals of pages on your
own site.

What is sent and when: after you save a PageSpeed Insights API key on the
Connections screen, the plugin calls www.googleapis.com/pagespeedonline. Each
request carries your API key, the address of one page on your own site (other
sites are refused) and the device type. Google loads that public page to
measure it. Requests are made when you save or test the connection and when a
PageSpeed ability is run from the chat or an MCP client; results are cached for
a day.

Terms of service: https://developers.google.com/terms
Privacy policy: https://policies.google.com/privacy

**WordPress Content & SEO**

This source reads your own WordPress database (published posts and pages, and
the post settings stored by Yoast SEO, Rank Math, All in One SEO or SEOPress).
It contacts no external service.

**Agency link (off until you make one)**

Under Settings > Agency link you can let an agency read the saved totals of
dashboards you choose. This is an inbound link only: your site never contacts the
agency or any other site for it, and it adds no outside host to this list. The
agency's own site asks your site's read-only REST address
(/wp-json/specflux-mac/v1/rollup), over HTTPS and with the secret you gave it,
and your site answers
with single figures from the chosen dashboards (tile name, value, previous
value, unit, period and when it was saved). It never returns customer details,
tables, passwords or API keys, and it runs no report to answer: it reads what is
already saved. Data goes only to the site whose secret you made, and you can
revoke the link at any time. The secret is shown once and only a fingerprint of
it is kept.

**AI chat responses**

This plugin does not contact any AI provider directly and stores no AI provider
credentials. The built-in chat calls the AI Client included in WordPress 7.0,
which sends your chat messages and the analytics results described above
(including, when you ask about your content, the titles, addresses and SEO
settings of the published posts involved) to whichever provider you have configured for your site under Settings >
Connectors. That provider's own terms of service and privacy policy govern that
transfer, and WordPress stores its credentials.

== Installation ==

= Prerequisites =

1. Ensure you are running WordPress 7.0 or higher (includes Abilities API and AI Client)
2. Optional, for external AI clients only: install and activate the "MCP Adapter" plugin from GitHub (https://github.com/WordPress/mcp-adapter). The built-in chat works without it.

= Plugin Installation =

1. Upload the `specflux-marketing-analytics-chat` folder to `/wp-content/plugins/`
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Open Marketing Analytics > Connections and click "Connect with Google" for Google Analytics 4 and Search Console (no Google Cloud project needed), or paste your Microsoft Clarity API token
4. Pick your AI provider once under Settings > Connectors to use the built-in chat
5. Optional: configure an external MCP client (e.g., Claude Desktop) to use the plugin endpoint, as shown below

= Configuring MCP Client =

Add this to your Claude Desktop configuration:

`{
  "mcpServers": {
    "wordpress-marketing": {
      "transport": {
        "type": "http",
        "url": "https://your-site.com/wp-json/mcp/mcp-adapter-default-server",
        "headers": {
          "Authorization": "Basic base64(username:application-password)"
        }
      }
    }
  }
}`

== Frequently Asked Questions ==

= How does the AI chat work? =

Open Marketing Analytics > AI Assistant and type a question like "What are my top traffic sources this month?". The assistant runs through the AI Client built into WordPress, calls the plugin's analytics abilities to fetch your real GA4, Search Console, and Clarity numbers, and answers from that data. The same abilities are available to external assistants such as Claude Desktop, ChatGPT, or Cursor through the optional MCP Adapter plugin.

= Can the AI change my site? =

No. The free chat only reads data. It can use read-only tools from other plugins (such as SEO plugins), and you can switch those off under Settings. With Specflux Marketing Analytics Chat Pro, the AI can propose a change, but nothing runs until you click the Run button.

= Which AI assistants / MCP clients does it work with? =

Out of the box, you can chat with the built-in AI Chat, which runs through the WordPress AI Client — pick your provider once under Settings > Connectors and this plugin never stores an AI key of its own. If you'd rather use an external client, installing the optional MCP Adapter plugin exposes the same analytics abilities over MCP to Claude Desktop, ChatGPT, Cursor, or any other MCP-compatible client.

= Does this work with Google Analytics 4 (GA4)? =

Yes. Connect your GA4 property from the Connections screen and ask about traffic, user behavior, conversions, and real-time data — through the built-in AI chat or any connected MCP client.

= Do I need a Google Cloud project? =

No. Click "Connect with Google" on the Connections screen and sign in through Specflux's hosted OAuth service to link Google Analytics 4 and Search Console without creating a Google Cloud project or OAuth client. If you prefer to use your own OAuth client, that option is still available under Settings > Google API.

= How do I connect Google Business Profile (Beta)? =

Google gives the Business Profile APIs only to Google Cloud projects it has approved, so this needs your own Google Cloud OAuth client (the one-click Specflux sign-in does not cover it yet). Do this once:

1. Add your own OAuth client under Settings > Google API, and add the scope `https://www.googleapis.com/auth/business.manage` to its consent screen (add yourself as a test user while the app is in Testing).
2. Check that your Business Profile is verified and has been active for 60 days or more, and that it has a website.
3. In Google Cloud Console, copy your project number, then send Google's API access form (https://support.google.com/business/contact/api_default) and choose "Application for Basic API Access". Use an email address that owns or manages the Business Profile. Google replies by email. Your project's Business Profile API quota shows 300 requests a minute once approved (0 means not yet approved).
4. In APIs & Services > Library, enable My Business Account Management API, My Business Business Information API, Business Profile Performance API and Google My Business API.
5. On the Connections screen open Google Business Profile, click "Connect with Google", then choose your account and locations.

Figures arrive a few days after the fact, so the default window ends three days ago. Google hides small keyword counts. Reviews are read as a count and average rating only; reviewer names and text are never read.

= Do I need to pay for API access? =

No. The plugin is free, and the Google Analytics, Search Console, and Microsoft Clarity APIs it uses are free. The built-in chat uses whichever AI provider you configure under Settings > Connectors, so any usage costs from that provider apply.

= Does it work with Yoast SEO, Rank Math, All in One SEO or SEOPress? =

Yes. The plugin detects which of the four is active and reads each post's SEO title, meta description, focus keyword and noindex setting, so you can ask "Which pages get impressions but few clicks, and what are their meta descriptions?" or "Find SEO issues on my site". The free plugin only reads these settings; it never changes them.

= Do I need an AI API key? =

Only for the built-in chat. WordPress 7.0 manages AI provider connections under Settings > Connectors, and this plugin uses that connection without storing a key of its own. Connecting platforms and browsing the dashboard do not need an AI provider.

= Is my data secure? =

Yes. All API credentials are encrypted using libsodium before storage. OAuth tokens are handled securely with CSRF protection. No analytics data is stored permanently - it's fetched on demand.

= What can I ask the AI? =

You can ask questions like:
* "How did my traffic change compared to last week?"
* "What are my top performing pages?"
* "Show me my search console queries"
* "Compare my GA4 and Clarity data"
* "How much traffic do I get from Bing compared with Google?"
* "Why is my pricing page slow on mobile?"
* "Find SEO issues on my site and tell me what to fix first"
* "Which posts haven't been updated in a year but still get search traffic?"

= What WordPress versions are supported? =

WordPress 7.0 and higher is required. The plugin uses the Abilities API and the AI Client, both included in WordPress 7.0 core, so the built-in chat works out of the box. Connecting external AI clients (Claude Desktop, Cursor) over MCP is optional and requires the separate MCP Adapter plugin, available from GitHub.

== Screenshots ==

1. A Store dashboard built from the Store template: revenue, paid orders, sales by source and the store funnel, with the change against the previous period (demo data)
2. A Content & SEO dashboard: SEO issues, search clicks and impressions, top queries and pages, Core Web Vitals and top content (demo data)
3. Pin to dashboard: any tool the AI Assistant used to answer has a Pin button that turns the answer into a tile (the answer shown here is a simulated demo reply)
4. Dashboard overview with connected platforms
5. MCP Abilities Catalog showing available analytics abilities
6. Google Analytics 4 connection setup
7. Settings page with API configuration
8. The weekly email summary: last week against the week before, with top pages, traffic sources, search queries, Bing search and the SEO issues to fix
9. The Dashboard widget shows this week's sessions, search clicks, and Clarity sessions at a glance, plus how many SEO issues to fix
10. Views, search clicks, and average position for every post in the Posts list

== Changelog ==

= 0.6.0 =
* Added: Share totals with an agency (off until you make a link). Under Settings > Agency link, make a link for an agency and choose which dashboards it can see. It gets the saved single-figure totals (revenue, orders, sessions and so on, with the change and when they were saved) and nothing else: no customer details, tables, passwords or API keys, and no report is run to answer. The secret is shown once and only a fingerprint of it is stored. Requests must use HTTPS, are rate limited per link, and you can revoke a link at any time. Reading the totals from an agency's own site is part of Specflux Marketing Analytics Chat Pro
* Added: Google Business Profile (Beta). See how people find and contact your business on Google Search and Maps: views by Search or Maps and mobile or desktop, website clicks, calls, direction requests, bookings and message clicks where your profile has them, compared with the previous period, plus the searches that showed your business and your review count and average rating (counts only, never reviewer names or text). Ask the chat, or add tiles to a dashboard. Beta: it signs in through your own Google Cloud OAuth client only, needs Google's approval for the Business Profile APIs on that project, and has not yet been checked against a live Business Profile
* Added: Dashboard builder. On the Dashboard screen you can create as many dashboards as you like, name, duplicate and delete them, and fill them with as many tiles as you need: figures with a sparkline, trend lines (optionally against the previous period), bar charts, funnels and tables from every connected source. Pick a date range and comparison for the whole dashboard, or override either on a single tile. Add tiles from a picker that shows what is connected and why anything else is missing, drag tiles to reorder them (or use Move up and Move down with the keyboard), and set each tile to small, medium or large.
* Added: Dashboard templates and a first visit. The first time you open the Dashboard on a site with no dashboards, you get an Overview (traffic from Google Analytics, or from your site analytics plugin if Google Analytics is not connected, plus search clicks, Microsoft Clarity sessions and your latest content) and one dashboard for each source your site has: Store (WooCommerce, Easy Digital Downloads or SureCart), Leads (a forms plugin), Donations (GiveWP) and Content & SEO (Search Console connected). This happens once per site, so deleting them leaves the screen empty. "New dashboard" offers a blank dashboard or any template, including ones for sources you have not connected yet, whose tiles show a Connect button. The old fixed overview is gone; the same numbers are tiles in Overview. Cards other plugins add to the Dashboard now show under "More from your plugins"
* Added: Pin to dashboard. Every tool the AI Assistant used to answer you now has a Pin button. It opens a small panel where you choose a dashboard (or make a new one), the tile name and how to show it (only the shapes that answer can be drawn in). The tile keeps the arguments the assistant used. Exact dates, or a last 7, 30 or 90 days period, in the question become the tile's own date range; any other period follows the dashboard's range, and the panel says which
* Added: Ask the assistant to build a dashboard ("a dashboard for my store this month"). It proposes tiles from the data sources you have connected, and shows a Create dashboard button. Nothing is created until you click it, and every tile is checked again when you do. If nothing connected can answer the goal, it says so instead of inventing tiles
* Added: Ask about this tile. Every dashboard tile has an Ask button that opens the AI Assistant with a short question already typed in: the tile's data source, period and the figures it shows now (read from the saved answer, aggregates only, never names, emails, phone numbers or IP addresses). Nothing is sent until you press Send
* Added: SureCart sales tiles (Beta): revenue, paid orders and sales by source
* Added: Targets on dashboard tiles. Give any single-figure tile a target, say whether higher or lower is better, and say whether the figure is a total for the period or an average or rate. The tile shows a bar, how much of the target you have reached, and a status in words. For a total in a period that is still going (This month so far, or a custom range that ends later) it also shows the pace: the target times the days passed divided by the days in the period
* Added: Formula tiles. Work out one figure from other tiles on the same dashboard, for example Revenue ÷ Paid orders, using + − × ÷ and brackets. A formula uses only the numbers its tiles already show, so it never calls Google or any other service. It says plainly when an input has no data, failed or is not connected, refuses to mix currencies, explains a division by zero, and shows the change against the previous period when every input has one. A formula can use another formula; circles are refused
* Added: A filter, specflux_mac_tile_group_labels, so add-ons can name their own tile groups instead of showing a raw slug such as "affiliatewp" in "Connect … to show this tile"
* Changed: The list of what Specflux Marketing Analytics Chat Pro adds now includes TikTok Ads (Beta), Pinterest Ads (Beta) and LinkedIn Ads (Beta)
* Added: Markers on trend tiles. A trend line can now show marked points (a dot on the line with a short label and a severity of low, medium, high or critical), for example where an add-on has spotted an anomaly. Each dot has hover text, tapping it shows the same text under the chart, the marks are also listed for screen readers, and the "Show as table" view gets a Marker column. Add-ons supply markers through the new `specflux_mac_tile_markers` filter, which is told the tile's source and metric; free adds none by itself
* Added: A `specflux_mac_dashboard_top` action fires above the tiles of the open dashboard, so an add-on can show a card there
* Added: A filter, `specflux_mac_warm_skip_groups`, so an add-on can keep tiles that cost money per call out of the hourly background refresh. Those tiles still load when you open the dashboard
* Changed: The Connections card on the Dashboard page now shows your connected platforms and up to three to try, with a See all connections link, instead of every platform
* Fixed: The sales-by-source tile no longer says "the rest show as Not tracked" when every order has a recorded source; it now says whether all, none or some orders have one
* Fixed: Connections screens for the add-on's own platforms (Microsoft Advertising, TikTok Ads, Pinterest Ads, Google Ads, DataForSEO) no longer show an extra generic token card above the add-on's form, and the setup steps there are numbered again
* Fixed: On a phone, a small dashboard tile with no small tile beside it now fills the row instead of leaving half of it empty
* Fixed: Tables in dashboard tiles with more columns than the tile is wide (for example five columns on a phone) lost the last columns with no way to reach them. They now scroll sideways inside the tile (keyboard-focusable and labelled for screen readers), keep their headers whole and keep the first column in view
* Fixed: Long notes on dashboard tiles (currency and attribution explanations) no longer make small tiles tall. A note shows as one line with a More button, and screen readers always read the whole note
* Fixed: A currency figure on a dashboard tile could lose its cents depending on which figure was shown first ($42 instead of $42.11)
* Fixed: WooCommerce sales, Form entries, Site analytics plugin, WordPress Content & SEO, Easy Digital Downloads and SureCart showed "Not connected" on the Dashboard's Connections card, in the header count ("0 of 10 connected") and in the Connections list, even though they need no credentials and their tiles showed real numbers. They now count as connected while their plugin is active
* Fixed: Dashboard tiles no longer cut the period label ("Last 30 days") to a single letter on narrow tiles, and a short tile is no longer stretched to the height of the tallest tile in its row
* Fixed: Deleting the dashboard you have open now opens the next saved dashboard, or shows an empty state with templates when none are left
* Added: Charts are drawn by the plugin itself (no chart library, nothing loaded from another site). Every chart has a text summary for screen readers and a "Show as table" button, and tiles say plainly when a source is not connected, has no data for the period, is not tracked, or failed, with a Retry button
* Added: Tiles load from a short cache (Clarity one hour, Google Analytics 30 minutes, Search Console 24 hours, store and form sources 15 minutes), so opening the Dashboard does not call Google. Tiles that are missing or out of date load three at a time; refresh a tile or the whole dashboard whenever you want (once a minute per tile). An hourly background job keeps dashboards you opened in the last seven days warm within Google's request limits
* Fixed: Multisite: the AI chat history tables, options, capabilities and weekly email schedule were only created on one site after network activation, so chat history failed on every other site (table does not exist). Each site is now set up on its first request, new sites are set up when created, and deleting a site or uninstalling removes its chat tables
* Fixed: Content inventory showed the path "/" for every post when permalinks are set to Plain. Each post now has its own path (for example /?p=123)
* Fixed: The Abilities screen listed five abilities that do not exist, and some built-in prompts told the assistant to call abilities that do not exist (get-gsc-performance, get-gsc-index-status). Names now match the registered abilities
* Fixed: Site analytics (Koko Analytics and other local stats plugins) no longer shows today as zero visitors. Today is marked partial and left out of the daily series until the plugin has recorded it
* Fixed: Compare periods no longer shows zeros for Google Analytics 4. Totals are now requested from the Data API, and a figure the API did not return is left out instead of being shown as 0
* Fixed: Easy Digital Downloads now appears as a platform (Connections screen, header count and the chat's system prompt). The platform list wrongly dropped any platform whose slug contains a hyphen
* Added: Dashboard tile contract for the coming dashboard builder. Every data source the plugin reads (Google Analytics 4, Search Console, Clarity, Bing, Matomo, PageSpeed Insights, WooCommerce, Easy Digital Downloads, GiveWP, form entries, site analytics plugins, content and SEO) can now be turned into a figure, trend, table, bar or funnel with clear "Not connected", "No data for this period", "Not tracked" and error states instead of zeros. Other plugins can add their own sources with the `specflux_mac_tile_sources` filter.
* Added: A short "what Pro adds" card at the bottom of the Connections screen, and a Free and Pro section in this readme. The card is information only, appears nowhere else, locks nothing, and is hidden when Specflux Marketing Analytics Chat Pro is licensed or when the `specflux_mac_show_pro_promos` filter returns false
* Added: A `specflux_mac_widget_headline_rows` filter lets add-ons put extra rows in the Dashboard widget's "This week" stats, in the page and in the refresh. Malformed rows are ignored
* Added: First-party visit source capture. An anonymous cookie records how a visitor arrived and saves it with new Easy Digital Downloads orders, GiveWP donations and form entries (Ninja Forms, Formidable, Contact Form 7 with Flamingo, Fluent Forms, Gravity Forms, WPForms Pro). Respects the WP Consent API; can be turned off under Settings > Advanced
* Added: Ninja Forms support in Form entries. Leads are counted per form and day, and pages, sources and channels appear for submissions the attribution tracker recorded. Names, emails and messages are never read. Formidable Forms entries now also show a channel per source.
* Added: Form entries now show the landing page, source, medium, campaign and channel recorded by the attribution tracker for Formidable Forms, Fluent Forms, WPForms Pro, Gravity Forms and Contact Form 7 with Flamingo, falling back to each plugin's own page data and otherwise "Not tracked"
* Added: Jetpack Stats as a site analytics source. On a WordPress.com-connected site (Jetpack, or the standalone Jetpack Stats plugin) the chat, the dashboard widget and the weekly email can read views, visitors, top posts and referrers from Jetpack Stats when GA4 is not connected, and say which plugin answered. Not connected sites get a clear message instead of an error
* Added: GiveWP donations by source. Ask where completed live-mode donations came from by channel, source, campaign or donation form, with donors (a count only), recurring share and the change against the previous period, per currency. Donations made before source tracking was on show as Not tracked. The weekly email and Dashboard widget get a Donations row
* Added: Easy Digital Downloads sales source. When Easy Digital Downloads 3.x is active the chat can answer "where did my sales come from?" and "which downloads sell best?" with paid live-mode orders and revenue (refunds subtracted, each currency kept separate) by channel, source, campaign or landing page, compared with the previous period. The weekly email and Dashboard widget show a "Sales:" row on sites without WooCommerce. Totals only, never customer details
* Added: SureCart sales source (Beta). When SureCart 4.11 or newer is connected, the chat can answer "where did my sales come from?" with paid live-mode orders and revenue (refunds subtracted, each currency kept separate) by channel, source, campaign or landing page, compared with the previous period. Orders are read through SureCart on your site using the connection SureCart already has, so no key is needed. The source cookie now also saves the visit source on new SureCart checkouts (kept on the checkout in your SureCart account), so earlier orders show as Not tracked. Subscription renewals are reported apart. The weekly email and Dashboard widget show a "Sales:" row on sites without WooCommerce or Easy Digital Downloads. Totals only, never customer details. Beta: not yet checked against a live SureCart store

= 0.5.0 - 2026-10-06 =
* Added: Matomo connection (self-hosted or Matomo Cloud) with visits and change against the previous period, top pages, traffic sources and goal conversions
* Added: Site analytics plugin source. Sites without GA4 can ask about traffic, top pages and referrers answered from Burst Statistics, Independent Analytics or Koko Analytics (whichever is active and has data), with the plugin named in every answer. Jetpack Stats is detected but not supported yet
* Fixed: The chat only runs tools that read data; it can also use read-only tools from other plugins such as SEO plugins, which you can switch off under Settings
* Added: Bing Webmaster Tools connection with Bing and Microsoft Copilot search clicks, impressions, top queries, top pages and crawl stats
* Added: PageSpeed Insights connection with speed scores, real-visitor Core Web Vitals and top fixes for any page on your site, plus a speed check of your most-visited pages
* Added: WordPress Content & SEO source. The chat reads your published posts and the SEO settings from Yoast SEO, Rank Math, All in One SEO or SEOPress, joins them with GA4 and Search Console numbers, and finds SEO issues such as low click-through pages, missing meta descriptions and traffic pages set to noindex
* Added: Form entries source. The chat counts form submissions per form, day, page and UTM source from Contact Form 7 (with Flamingo), Fluent Forms, Gravity Forms, Formidable Forms, Ninja Forms and WPForms, and joins them with GA4 page views to show which pages bring leads and their conversion rate. Only counts, form titles and page paths are read, never names, emails or messages
* Added: WooCommerce sales source. When WooCommerce is active the chat can answer "where did my sales come from?" with paid orders and revenue (refunds subtracted) by channel, source, campaign, device or landing page, compared with the previous period, and show your store funnel from GA4 shop events, GA4 sessions to orders, or orders alone. The weekly email gets a "Sales by channel" section and the Dashboard widget a "Sales:" row. Totals only, never customer or order details
* Improved: Chat answers. The assistant now knows today's date, your site and which sources are connected; can look up data in several steps within one answer; accepts exact start and end dates; states the period behind every number; and is told never to invent figures. Tool errors are reported instead of being answered around, and long conversations stay within limits
* Fixed: Chat tool results reached the AI encoded twice, which wasted tokens and hid errors
* Added: Weekly email summary. Every Monday at 08:00 site time the site admin gets last week's numbers from each connected platform compared with the week before, with top pages, traffic sources, and search queries. Recipients, on/off, and a "Send a test summary now" button are under Settings > Email. New installs have it on; sites updating from an earlier version can turn it on under Settings > Email
* Added: An "Analytics (28d)" column in the Posts and Pages lists with each post's views, search clicks, and average position. Numbers are fetched once and cached for 12 hours, and each one links to the AI Assistant with a question about that post
* Added: An "Analytics (28 days)" panel in the block editor sidebar with the post's views, search clicks, impressions, and average position, and a link to ask the AI how to improve it
* Added: The Dashboard widget loads on its own and shows this week's GA4 sessions, Search Console clicks, and Clarity sessions with the change from last week
* Added: The weekly email, the Dashboard widget, and the empty chat screen now offer questions built from your own numbers, and links into the AI Assistant arrive with the question already typed in
* Added: "Preview this week's email" under Settings > Email
* Added: SEO and Bing in your weekly view. The Dashboard widget shows "SEO: N issues to fix" with the top issue and an "Ask AI what to fix first" button, and the weekly email gets a "Bing search" section and an "SEO to fix" section with the top three issues
* Added: A "Get started" link in the plugin's row on the Plugins screen
* Added: The Live Preview on WordPress.org now opens with demo data
* Fixed: The Dashboard widget's styles never loaded on the WordPress Dashboard
* Fixed: On a server running PHP older than 8.1 the plugin stopped the whole site with an error; it now stays inactive and shows a notice asking for a PHP upgrade
* Fixed: The plugin looked up the logged-in user before WordPress had set it up, which could break login or API token plugins and crashed one site running another MCP connector
* Changed: Top pages and traffic sources are now explicitly sorted by their metric
* Changed: AI Assistant now sits right under Dashboard in the Marketing Analytics menu, with Settings last
* Readme: installation steps and the chat FAQ now describe one-click Google sign-in and the WordPress AI Client

= 0.4.0 - 2026-10-06 =
* Added: After you connect Google, the Connections screen picks the Search Console site and Google Analytics 4 property for this site on its own when there is exactly one clear match. When there is no clear match it opens the list with the closest match selected, and you can switch at any time with "Change Site" / "Change Property"
* Fixed: Disconnecting Google Analytics 4 or Search Console now also clears the saved property or site, so reconnecting starts fresh
* Fixed: The "traffic sources" ability returned an error from Google Analytics on every call
* Fixed: The Google Analytics 4 and Search Console overview abilities failed when called, and the Google Analytics 4 overview now includes its key metrics
* Fixed: The Custom Prompts screen and several Connections and Settings styles that had stopped applying
* Changed: Microsoft Clarity data is cached for up to an hour, including on dashboard refresh, to stay within Clarity's 10 requests a day
* Readme: corrected the terms and privacy policy links

= 0.3.0 - 2026-08-18 =
* Added: One-click "Connect with Google" for Google Analytics 4 and Search Console through the Specflux sign-in service, so a Google Cloud project and OAuth client are no longer required. Sites that have already configured their own OAuth client keep using it, and the wizard remains available under Settings > Google API as an advanced option
* Changed: Documented the Specflux Google sign-in service under External Services
* Added: Command Palette commands (Cmd/Ctrl+K) to open the dashboard, refresh analytics data, and ask the AI
* Readme: clearer platform names and FAQ.
* Fixed: activation no longer requires ext-sodium when WordPress's bundled sodium_compat polyfill is available (fixes activation on WordPress Playground and hosts without ext-sodium)
* Fixed: removed legacy connection scripts that fired two failing admin-ajax calls on the Connections screen
* Fixed: reloading the Connections screen after Google sign-in no longer shows a "possible CSRF" error — the single-use callback parameters are cleared from the address bar
* Added: a dismissible, non-incentivized review prompt after the plugin has fetched analytics data a few times over at least a week (Maybe later / Don't ask again)

= 0.2.2 - 2026-07-25 =
* Fixed: The "documentation" links on the dashboard and the abilities catalog led to a page that does not exist; they now open the plugin's setup documentation

= 0.2.1 - 2026-07-25 =
* Changed: Removed the direct Claude, OpenAI, and Google Gemini chat integrations. Chat now runs solely through the WordPress AI Client, so the provider and its credentials are managed by WordPress at the site level and this plugin stores no AI keys of its own
* Changed: Documented every external service the plugin contacts, including the exact domains, the data sent, when it is sent, and links to each provider's terms of service and privacy policy
* Security: The Connections screen checks the plugin capability directly before handling the Google OAuth redirect, in addition to the existing OAuth state validation
* Changed: Refreshed all bundled libraries to their current stable releases

= 0.2.0 - 2026-07-02 =
* Added: Chat can be powered by the WordPress AI Client in core, with the AI provider configured once under Settings > Connectors
* Added: Behavior annotations (read-only, non-destructive, idempotent) on all registered abilities for better AI agent safety hints
* Security: Settings page (role permissions, Google OAuth client, debug mode) now requires the manage_options capability instead of plugin access alone
* Security: The chat view now verifies conversation ownership, preventing users from reading another user's chat history by ID
* Security: Credential values (API tokens and keys) are redacted before any debug logging, and error logging is gated behind debug mode
* Security: New conversations are always owned by the current user; a client-supplied user ID is ignored
* Fixed: Dashboard widget refresh no longer triggers a fatal error caused by mismatched analytics client arguments
* Fixed: AI chat tool-category filtering now matches abilities correctly instead of disabling all tools
* Fixed: Chat history now sends the most recent messages to the AI instead of the oldest, keeping long conversations coherent
* Fixed: The debug-mode toggle now takes effect
* Changed: Minimum required WordPress version is now 7.0 (Abilities API and AI Client in core)
* Changed: Admin notices now use the wp_admin_notice() core function
* Changed: Trimmed unused Google API service classes and refreshed bundled libraries to reduce package size

= 0.1.6 - 2026-05-09 =
* Fixed: Downgraded PHPUnit to ^10.5 for PHP 8.1 compatibility in CI
* Fixed: Updated menu slugs to use full specflux-marketing-analytics-chat prefix

= 0.1.5 - 2026-05-09 =
* Fixed: Upgraded jetpack-autoloader (5.0.16 → 5.0.17) and google/apiclient (2.19.0 → 2.19.3)
* Fixed: Removed inline &lt;style&gt; tag, replaced with wp_add_inline_style()
* Fixed: Sanitized $_COOKIE name/value before passing to WP_Http_Cookie
* Fixed: Added sanitize_text_field() before json_decode() in AJAX handler and prompts view
* Fixed: Prefixed all JS globals with specfluxMac to prevent naming conflicts

= 0.1.4 - 2026-04-20 =
* Fixed WordPress.org review issues
* Removed mcp-adapter from Requires Plugins (now optional recommendation)
* Fixed Plugin URI to correct repository URL
* Included composer.json in distribution
* Improved function prefixing for consistency

= 0.1.2 - 2025-12-13 =
* Added interactive onboarding wizard with guided setup
* Added Analytics at a Glance dashboard widget with sparkline trends
* Added admin bar analytics pulse indicator
* Added auto-installed smart prompt templates
* Added MCP Abilities Catalog page
* Added connection depth prompts for contextual suggestions
* Improved cross-platform summary abilities

= 0.1.1 - 2025-12-13 =
* Release version 0.1.1

= 0.1.0 - 2025-12-06 =
* Initial release
* MCP-native analytics abilities for AI assistants
* Google Analytics 4 integration
* Google Search Console integration
* Microsoft Clarity integration
* Secure OAuth and credential management
* Cross-platform comparison tools
* Smart caching system

== Upgrade Notice ==

= 0.5.0 =
Adds Bing Webmaster Tools, PageSpeed Insights and SEO plugin data, much better chat answers, a weekly email summary and stats on every post. Updating sites can turn the weekly email on under Settings > Email.

= 0.4.0 =
Connecting Google now picks the right Search Console site and Google Analytics 4 property automatically when there is one clear match, and fixes three analytics abilities that returned errors.

= 0.3.0 =
Connecting Google Analytics 4 and Search Console no longer needs your own Google Cloud project — use the new "Connect with Google" button. Existing connections and custom OAuth clients keep working unchanged.

= 0.2.2 =
Repairs the broken documentation links on the dashboard and abilities catalog. No functional changes otherwise.

= 0.2.1 =
Chat now runs entirely through the WordPress AI Client, so no AI provider keys are stored by this plugin. Every external service the plugin contacts is documented in the readme. Requires WordPress 7.0+.

= 0.2.0 =
Important security and reliability update: sensitive settings now require admin capability, chat history is private per user, and several chat and dashboard bugs are fixed. Requires WordPress 7.0+. Recommended for all users.

= 0.1.2 =
New onboarding wizard, dashboard widget, and abilities catalog. Recommended update for all users.

= 0.1.0 =
Initial release. Please backup your site before installing.

== Privacy Policy ==

This plugin:
* Stores encrypted API credentials for the analytics platforms you connect in your WordPress database
* Connects only to the analytics services you configure, as detailed under External Services above
* Reads your published posts and SEO plugin settings to answer content questions, without changing them
* Counts form submissions from your form plugin's database tables to show which pages and sources bring leads. Submissions are counted, never read or sent: names, emails, phone numbers, messages and IP addresses are not accessed, and only counts, form titles and page paths reach the chat
* Sets one first-party cookie, specflux_mac_src, on front-end pages (unless you turn it off under Settings > Advanced, or a WP Consent API plugin reports no statistics consent). It holds how the visitor arrived (source type, source, medium, campaign) and the landing page path. It contains no identifier, name, email or IP address and expires 30 minutes after the last page view. When an order, donation or form entry is created, those same fields are saved with it as `_specflux_mac_attribution`
* Does not track individual visitors and sends no data to the plugin author
* Does not store analytics data permanently; results are fetched on demand and cached temporarily
* Stores no AI provider credentials; chat is handled by the WordPress AI Client using the provider configured for your site
