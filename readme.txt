=== Graphso – Creating a Shareable Graphics Card ===
Contributors: seonema
Tags: social cards, social sharing, instagram story, image generator, ai summary
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.4.8
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Turn WordPress posts into shareable graphics cards with AI, templates, PNG export, Instagram Story support, and one-click sharing.

== Description ==

**Graphso** transforms WordPress posts into shareable visual social and news cards that readers can view, save as PNG images, add to Instagram Story, and share across social networks.

Graphso formats AI-generated summaries into deterministic templates using the post's Featured Image. Administrators can generate or edit cards, preview layouts, and show a compact sharing widget below articles.

= Free (Lite) Edition Features =

* **Dual-Mode AI Summarization:** Generates an editorial headline and summary via the native **WordPress 7.0+ AI Client** (recommended) or an alternative direct API connection (Google Gemini, OpenAI, or OpenRouter).
* **2 Built-in Templates:** *Editorial Press* and *Clean Minimal* layouts.
* **Square (1:1) Cards:** 1080×1080 layout with automatic WordPress Featured Image cropping.
* **Reader Share Widget:** Compact post-footer button opening a card preview, PNG download, and social share links.
* **Dashboard Management:** Inspect cards, toggle visibility below posts, and edit copy in a modal.
* **Optional Editor Panel:** Meta box in the post editor for manual generation and previewing.
* **Social Sharing:** Outbound share links for X (Twitter), Facebook, LinkedIn, WhatsApp, Telegram, Pinterest, and Reddit.
* **RTL & LTR Support:** Bidirectional typography for English, Persian, Arabic, and multilingual sites.

= Graphso Pro =

Optional commercial upgrade adding 4 templates (*Breaking News*, *Dark Magazine*, *Cyber Gradient*, *Broadsheet Classic Paper*), 9:16 vertical story format, automatic publish-time generation queue with review workflow, custom brand logos/handles/QR codes, and AI fallback visuals.

Official website: [https://graphsopro.seonema.workers.dev/](https://graphsopro.seonema.workers.dev/)
Support email: `seonemasupport@gmail.com`

= External Services Disclosure =

Graphso Lite sends AI requests only when an administrator triggers an action (such as "Generate AI News Card" or testing the connection). No automatic background AI requests run in Lite.

* **WordPress Core AI Client (Recommended — WordPress 7.0+):** When selected, Graphso routes post title, cleaned content, and instructions through WordPress's built-in `wp_ai_client_prompt()` API and whatever connector is configured in **Settings → Connectors**. External requests and privacy policies are governed by the connector you choose.
* **Direct API Fallback (Alternative — WordPress 6.0+):** When selected, Graphso sends server-side requests (`wp_remote_post`) directly to the chosen provider below:
  * **Google Gemini API** (`generativelanguage.googleapis.com`): Used when Gemini is active and tested or triggered by an admin. Sends post title, cleaned content, instructions, and parameters via your API key. [Terms](https://policies.google.com/terms) | [Privacy](https://policies.google.com/privacy)
  * **OpenAI API** (`api.openai.com`): Used when OpenAI is active and tested or triggered by an admin. Sends post title, cleaned content, instructions, model name, and parameters via Bearer API key. [Terms](https://openai.com/policies/terms-of-use) | [Privacy](https://openai.com/policies/privacy-policy)
  * **OpenRouter API** (`openrouter.ai`): Used when OpenRouter is active and tested or triggered by an admin. Sends post title, cleaned content, instructions, model name, and attribution headers (`HTTP-Referer`, `X-Title`). [Terms](https://openrouter.ai/terms) | [Privacy](https://openrouter.ai/privacy)
* **External Image Proxy (`graphso_proxy_image`):** Used when a card displays an externally hosted Featured Image during preview or HTML5 canvas PNG export. Sends a server-side `wp_safe_remote_get` request for image bytes only (no user personal data, IP, or credentials). Enforces HMAC-SHA256 signing (`wp_salt('auth')`), SSRF/DNS-rebinding protections (blocking loopback, private, CGNAT, and metadata IPs), max 2 redirects with per-hop IP validation, 1.5 MB size limit, per-IP rate limiting (30/min) and concurrency limits, and 6-hour Base64-encoded transient caching. Subject to the third-party image host's terms and privacy policy.

= Social Sharing & Client-Side Actions =

* **Social Share Links:** Visitor share buttons open standard client-side share links (`x.com/intent/tweet`, `facebook.com/sharer/sharer.php`, `linkedin.com/sharing/share-offsite`, `api.whatsapp.com/send`, `t.me/share/url`, `pinterest.com/pin/create/button`, `reddit.com/submit`) only when clicked.
* **Instagram Story Image Sharing:** Clicking **Instagram Story** renders the card PNG client-side and opens the native Web Share API file sheet on supported mobile browsers (or downloads the PNG and copies the caption on desktop) so readers can add it to their Instagram Story manually. No Instagram API credentials or direct posting are used.
* **PNG Export:** Rendered client-side via HTML5 canvas. Local images draw directly; external featured images load through the signed `admin-ajax.php?action=graphso_proxy_image` endpoint to avoid cross-origin tainting.

== Installation ==

1. Upload the `graphso` folder to `/wp-content/plugins/`.
2. Activate the plugin from the **Plugins** menu in WordPress.
3. Go to **Graphso > Settings & Templates** in the WordPress admin menu.
4. On WordPress 7.0+, select **WordPress AI Client** (recommended) and click **Test & Activate WordPress AI** after configuring a connector under **Settings → Connectors** — or choose **Direct API Connection**, enter your Gemini, OpenAI, or OpenRouter key, and click **Test & Validate Key**.
5. Open a post and click **Generate AI News Card**, or manage cards from **Graphso > Dashboard**.

== Frequently Asked Questions ==

= Does Graphso automatically generate cards for all existing posts? =

No. In Graphso Lite, generation is manual and opt-in per post from the editor or dashboard.

= How does the card appear to visitors? =

When enabled for a post, Graphso adds a compact "Share Visual News Card" button below the article that opens the preview, PNG download, Instagram Story share, and social share links.

= Does it support Persian and Arabic typography? =

Yes. Graphso includes RTL styling and typography support for Persian and Arabic text.

= What image is used for the visual card? =

Graphso Lite uses the post's WordPress Featured Image, cropped to the 1:1 card layout.

== Screenshots ==

1. Card preview and visitor sharing widget displayed below an article.
2. Graphso management dashboard with recent cards and quick edit modal.
3. Settings page with AI provider configuration and template options.

== Changelog ==

= 1.4.8 =
* Separated Lite codebase for standalone distribution with free templates and settings.
* Improved security verification and boundary checks for image handling and proxy endpoints.

= 1.4.7 =
* Added compact card previews, quick-edit/regeneration modal in Dashboard, and meta box visibility toggle.

= 1.4.6 =
* Refined post type filtering and background queue handling.

= 1.4.5 =
* Enhanced external image URL/IP validation (IPv4/IPv6 private ranges) and UTF-8 string fallbacks without mbstring.

= 1.4.4 =
* Made footer credit optional, added proxy rate/size limits, and tightened settings sanitization.

= 1.4.3 =
* Standardized 1:1 square geometry and dedicated image crop sizes.

= 1.4.2 =
* Added generation concurrency lock and per-post capability checks on admin AJAX endpoints.

= 1.4.1 =
* Aligned HTML preview with PNG export and added signed local image proxy routing.

= 1.4.0 =
* Added Dashboard, compact visitor drawer, and news content detection.

= 1.0.0 =
* Initial release.
