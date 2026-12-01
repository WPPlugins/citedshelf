=== CitedShelf ===
Contributors: citedshelf
Tags: woocommerce, chatgpt, ai shopping, product data, gemini
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See whether ChatGPT, Gemini and Perplexity recommend your products, score your catalog for AI shopping, and fix weak product data in one click.

== Description ==

Shoppers now ask AI assistants what to buy. ChatGPT, Gemini and Perplexity answer with product picks, and they pick the products whose data they can trust: a clear title, a brand, an identifier, a real description, a price and an image.

**CitedShelf shows you where your store stands and what to fix.**

= Free AI shopping readiness scan =

* Scores every product from 0 to 100 against what AI shopping channels need.
* Lists the issues that cost you most, store-wide, with plain how-to-fix advice.
* Checks store-level basics: HTTPS, returns and privacy pages, store address, shipping zones, indexing.
* Adds an "AI ready" score column to your Products list.
* Runs entirely on your site. Nothing is sent anywhere.

= Track whether AI assistants recommend you =

* Add the questions your customers ask, such as "best waterproof hiking boots under 150 euros", or let CitedShelf suggest them from your categories.
* CitedShelf asks ChatGPT, Gemini and Perplexity (with web search on) and shows whether your store, brand or products appear, at what position, and which sites were cited instead.
* Runs automatically every Monday and emails you a short report with the trend.

= Improve products with one click =

* AI rewrites weak titles and descriptions, finds the brand and adds useful attributes, using only facts already in your product data.
* You see the current and suggested text side by side, choose what to keep, and can undo the last change.
* Lists the facts you should add yourself, such as a missing barcode.

= Uses the AI providers you connect =

On WordPress 7.0 and later, CitedShelf uses the WordPress AI Client: connect OpenAI or Google once under Settings → Connectors and CitedShelf uses that connection. For Perplexity, which WordPress cannot connect to, or on older WordPress versions, you can add your own key in CitedShelf instead. Keys added in CitedShelf are stored encrypted. You pay the providers directly, usually a few cents per week for a small store, and your data goes straight from your site to the provider you chose.

Works alongside any product feed plugin. CitedShelf improves the data those feeds send.

== Installation ==

1. Install and activate WooCommerce.
2. Install CitedShelf from Plugins → Add New, or upload the zip, and activate it.
3. Open **CitedShelf** in the admin menu and click **Scan my products**.
4. Optional: connect an AI provider under **Settings → Connectors** (WordPress 7.0+), or add a key under **CitedShelf → Settings**. Then tick the consent box in CitedShelf → Settings to turn on visibility tracking and one-click improvements.

== Frequently Asked Questions ==

= Do I need API keys for the readiness scan? =

No. The scan and the fix list are free and run on your own server.

= How much do the API calls cost? =

Each visibility answer is one request with web search to the provider you chose. Prices are set by the providers and change over time; check their pricing pages. A typical small store tracking 10 questions on two assistants makes 20 requests a week.

= Are the visibility results exactly what shoppers see? =

No tool can promise that. CitedShelf asks each provider's API with web search turned on, which is close to what shoppers see, but answers vary between runs and between the API and the app. Watch the trend over several weeks rather than a single result.

= Will AI rewrite my products without asking? =

Never. Suggestions are shown first. Only the fields you tick are saved, existing attributes are never overwritten, and you can undo the last change.

= Does CitedShelf submit my products to ChatGPT shopping? =

No. Submitting a product feed is done through OpenAI's merchant program or a feed plugin. CitedShelf makes sure the data in that feed is strong, and measures whether it works.

= Does it work with variable products and brand plugins? =

Yes. It reads WooCommerce brands (WooCommerce 9.6+), Perfect Brands, YITH Brands, BeRocket Brands, brand attributes, or a default brand you set.

== External services ==

CitedShelf connects to outside services only after you tick the consent box under CitedShelf → Settings (it is off by default) and the service is connected, either through the WordPress AI Client (Settings → Connectors) or with a key added in CitedShelf. When the WordPress AI Client is used, CitedShelf always names the provider explicitly, so the request goes only to OpenAI or Google. CitedShelf only ever sends data to the three services listed below. It never uses any other AI provider, even if one is connected in Settings → Connectors. The readiness scan never contacts any outside service.

**OpenAI API** (https://api.openai.com) is used when you run a visibility check, test your key, or click "Improve with AI" with OpenAI selected. For visibility checks it sends your tracked question and, if set, your shoppers' country. For improvements it sends the product's title, descriptions, categories, attributes, brand, price, currency and your store language. Terms: https://openai.com/policies/terms-of-use – Privacy: https://openai.com/policies/privacy-policy

**Google Gemini API** (https://generativelanguage.googleapis.com) is used in the same situations and with the same data as above, when Google is connected in Settings → Connectors or you add a Gemini key. Terms and data use (including privacy): https://ai.google.dev/gemini-api/terms

**Perplexity API** (https://api.perplexity.ai) is used only for visibility checks and key tests, and receives your tracked question and, if set, your shoppers' country. Terms: https://www.perplexity.ai/hub/legal/terms-of-service – Privacy: https://www.perplexity.ai/hub/legal/privacy-policy

No customer or order data is ever sent. CitedShelf itself does not run any server and receives no data.

== Screenshots ==

1. Dashboard with the readiness score, the issues to fix first and store-level checks.
2. Products sorted by score, with an AI suggestion shown side by side before saving.
3. AI visibility: which assistants mentioned your store, at what position, and which sites they cited.
4. Settings: AI connections and optional keys, stored encrypted.

== Changelog ==

= 1.0.2 =
* The weekly visibility check makes one AI request per scheduled event and saves progress before and after it, so a server timeout never loses results.
* Shorter request timeout for AI services.

= 1.0.1 =
* Product improvement only uses OpenAI or Google, as stated in the consent text, even when other AI providers are connected.
* The weekly visibility check now runs in small batches and no longer changes PHP time limits.

= 1.0.0 =
* First release: readiness scan, AI visibility tracking for ChatGPT, Gemini and Perplexity, one-click product improvement with undo, weekly email report.
