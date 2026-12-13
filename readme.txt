=== GEO Inspector ===
Contributors: aimagician
Tags: ai, seo, content audit, generative engine optimization, citations
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Evidence-based audits of how extractable and citable an article is for AI answer engines. Free, bring your own API key.

== Description ==

GEO Inspector reviews one article at a time and tells you, with quoted evidence, what makes it easier or harder for AI answer engines to extract, attribute and cite.

Full guide with screenshots: https://ivanlabs.com/wordpress/geo-inspector/

* **Structural checks (free, local):** heading outline, long passages, vague link text, images without alt text, outbound sources, omitted dynamic blocks. Nothing is sent anywhere.
* **Semantic audit (optional, your API key):** seven rubric categories, severity-ranked findings, exact excerpts checked against your text, missing questions and limitations.
* **Lite / Balanced / Pro presets with prices:** the settings screen loads the provider's model list with per-token prices and a rough cost per audit (e.g. Lite ≈ $0.001, Pro ≈ $0.04 per typical article at current list prices). Presets are resolved from the live catalogue and saved as a fixed model ID.
* **Transparent scoring:** the model scores categories; the plugin computes the overall score with published weights and hides it when too little could be assessed.
* **Never changes your content,** schema markup, canonical URLs or SEO metadata. Works alongside any SEO plugin.

What it does not do: it does not predict or monitor real AI citations, guarantee visibility, or claim that its rubric reflects any engine's ranking factors.

= External services =

This plugin connects to a third-party AI service **only** when an editor clicks "Analyze saved content" and confirms. The administrator chooses the service:

* **OpenRouter** (openrouter.ai) – sends the article text and metadata listed below to generate the audit. The settings screen also loads OpenRouter's public model list (no article data). Terms: https://openrouter.ai/terms · Privacy: https://openrouter.ai/privacy
* **OpenAI** (api.openai.com) – same data. Terms: https://openai.com/policies/terms-of-use/ · Privacy: https://openai.com/policies/privacy-policy/
* **A custom OpenAI-compatible endpoint** configured by the administrator.

Data sent per audit: post title, excerpt, text of analyzed blocks, headings, link URLs and anchor text, post type, site language, publish/modified dates, and local check results. Not sent: author or visitor data, comments, the site URL, or your API key to anyone other than the provider.

= No ads, no referral links =

The plugin is free with no paid tier. It shows no ads or dashboard notices and contains no affiliate or referral links. The only external links in the settings screen are to your AI provider (to get an API key and read its privacy policy) and to the plugin's documentation.

== Installation ==

1. Install and activate.
2. Open any post. In the block editor, click the GEO Inspector icon in the top toolbar, or open Options (⋮) → Panels → GEO Inspector. In the classic editor, use the GEO Inspector box in the right-hand column (enable it in Screen Options if it's hidden). Structural checks run without a key.
3. For semantic audits, go to Settings → GEO Inspector, choose a provider, add your API key (preferably as a constant in wp-config.php, e.g. `define( 'GEO_INSPECTOR_OPENROUTER_KEY', '…' );`) and pick a model that supports JSON-schema output.

On low-traffic sites WP-Cron can be delayed; run `wp geo-inspector run-queue` from a system cron for reliable processing.

== Frequently Asked Questions ==

= Does a high score mean AI engines will cite my article? =
No. The score estimates extractability and attribution signals in the text. Real citation depends on retrieval, authority and many factors the plugin cannot see.

= How much does an audit cost? =
It depends on your provider and model. The plugin shows an estimate before you confirm (or "unknown" if no price is available) and the actual cost afterwards when the provider reports it.

= Where are API keys stored? =
In wp-config.php constants or environment variables if you define them; otherwise encrypted in the database with a key derived from your wp-config secrets. Keys are never sent to the browser.

== Screenshots ==

1. Structural checks in the block editor sidebar: free, local, with links that select the affected block.
2. Model presets in Settings: Lite, Balanced and Pro, resolved from the provider's live catalogue, with a rough cost per audit.
3. AI audit result: overall score computed by the plugin, coverage and seven category scores.
4. Findings with excerpts verified against the article; "Show" selects the affected block in the editor.

== Changelog ==

= 0.1.0 =
* Initial release.
* Block editor sidebar and classic editor meta box.
* Free local structural checks.
* Optional AI audit with your own key: OpenRouter, OpenAI or any OpenAI-compatible endpoint, with JSON-schema output.
* Seven-category rubric; the overall score is computed by the plugin and hidden when coverage is too low.
* Evidence excerpts checked against your text; stale results marked when the article changes.
* Lite / Balanced / Pro model presets with list prices and per-audit cost estimates.
* Cost controls: role setting, per-user daily limit, output-token and article-size limits.
* WP-CLI commands: run-queue, local, prune.

== Upgrade Notice ==

= 0.1.0 =
First release.
