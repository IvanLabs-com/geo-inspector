<p align="center"><img src="docs/images/icon-256.png" width="96" height="96" alt="GEO Inspector icon: a magnifier with a quotation mark in the lens"></p>

<h1 align="center">GEO Inspector</h1>

<p align="center">
  <a href="LICENSE"><img alt="License: GPL v2 or later" src="https://img.shields.io/badge/license-GPL--2.0--or--later-blue"></a>
  <img alt="Requires PHP 8.2+" src="https://img.shields.io/badge/PHP-8.2%2B-777bb4">
  <img alt="Requires WordPress 6.6+" src="https://img.shields.io/badge/WordPress-6.6%2B-21759b">
  <a href="https://github.com/IvanLabs-com/geo-inspector/actions/workflows/ci.yml"><img alt="CI" src="https://github.com/IvanLabs-com/geo-inspector/actions/workflows/ci.yml/badge.svg?branch=main"></a>
</p>

<p align="center"><a href="https://ivanlabs.com/wordpress/geo-inspector/">Website and guide</a> · <a href="#how-to-use-it-step-by-step">How to use</a> · <a href="#development">Development</a> · <a href="SECURITY.md">Security</a> · <a href="CONTRIBUTING.md">Contributing</a></p>

**See how easy your article is for AI answer engines to understand, quote and cite, before you publish.**

GEO Inspector is a free WordPress plugin that reviews one article at a time. It tells you, with quoted evidence from your own text, what makes the article easier or harder for AI answer engines (ChatGPT, Perplexity, Google AI Overviews and similar) to extract, attribute and cite.

- **Free structural checks** that run on your own server. Nothing is sent anywhere.
- **Optional AI audit** with your own API key. You pay the AI provider directly, usually a fraction of a cent per article.
- **Evidence you can check.** Every quoted excerpt is verified against your article, and one click selects the paragraph it refers to.
- **Honest scoring.** The overall score is calculated by the plugin from published weights, not made up by the AI, and it is hidden when too little could be assessed.
- **Never changes your content.** No rewrites, no SEO metadata, no schema, nothing on your public site.

> GEO Inspector estimates *citation readiness*: how extractable and well-attributed your text is. It does not predict or guarantee that any AI engine will cite you. Real citations also depend on retrieval, authority and many factors no plugin can see.

---

## What GEO Inspector checks

### 1. Structural checks (free, local)

These run instantly in the editor, need no API key and send nothing anywhere.

| Check | Why it matters |
|---|---|
| H1 inside the article body | Themes already show the post title as H1, so a second H1 creates two top-level headings. |
| Skipped heading levels (e.g. H2 → H4) | A clean outline makes each section easier to extract. |
| Long headings | Short, descriptive headings work better as section labels. |
| Long opening paragraph | A concise lead that states the main point helps answer extraction. |
| Paragraphs over 150 words | Shorter passages can each answer one thing. |
| No subheadings in a long article | Sections make individual passages addressable. |
| Vague link text ("click here", "learn more") | Descriptive anchor text tells readers and machines what the source is. |
| Images without alt text | Image content is invisible to text-based extraction. |
| No outbound links | Linking primary sources makes attribution visible. |
| No manual excerpt | A one-or-two sentence summary is useful context (optional). |
| Very short article | Most semantic categories may not be assessable. |
| Omitted blocks (embeds, shortcodes, dynamic blocks) | Listed so you know what the audit could not see. |

### 2. AI audit (optional, your API key)

The AI model scores seven categories from 0 to 100, or marks them "not assessable". The plugin then calculates the overall score from these published weights:

| Category | Weight | What is evaluated |
|---|---|---|
| Answerability | 20 | Direct, self-contained answers appropriate to the article's intent. |
| Source credibility signals | 20 | Attribution, references, and a visible distinction between claims and opinions. Observed signals only; credibility itself is not verified. |
| Information density | 15 | Specific, useful information with minimal redundancy or filler. |
| Content structure | 15 | Logical organization and extractable, well-labelled sections. |
| Entity clarity | 10 | Explicit names, definitions and unambiguous references. |
| Topical completeness | 10 | Coverage of the relevant questions within the article's declared scope. |
| Original contribution signals | 10 | Explicit original examples, data, experience or methodology. Observed signals only; novelty is not verified. |

If less than 70% of the weighted categories could be assessed, the overall score is hidden rather than guessed. The weights and the 70% threshold are a starting hypothesis, not validated ranking factors of any search or answer engine.

Every audit also gives you:

- **Findings**, ranked by severity, each with the exact excerpt, the problem and a concrete suggestion.
- **Questions readers may ask** that the article does not answer.
- **Limitations**: what the audit could not see or verify.

---

## Requirements

- WordPress 6.6 or newer (tested up to 7.2)
- PHP 8.2 or newer
- For the AI audit only: an API key from **OpenRouter**, **OpenAI**, or any **OpenAI-compatible endpoint** (including a model server on your own network)

Works in both the block editor (sidebar) and the classic editor (meta box).

---

## How to use it, step by step

### Step 1: Install and activate

Download the latest release zip from [Releases](https://github.com/IvanLabs-com/geo-inspector/releases) (or build one with `.dev/build`), upload it under **Plugins → Add New → Upload Plugin**, and activate it. WordPress.org listing: pending review. Nothing changes on your public site, and nothing is sent anywhere until you ask for an AI audit.

### Step 2: Open GEO Inspector and run the free structural checks

Open any post or page in the editor, then open the GEO Inspector panel:

- **Block editor:** click the **GEO Inspector** icon (a magnifier with a quotation mark) in the top toolbar, next to **Save**.
- **Don't see the icon?** Open the **Options** menu (**⋮**, top right) → **Panels** → **GEO Inspector**. To keep the icon in the toolbar, click the **star** at the top of the GEO Inspector panel.
- **Classic editor:** find the **GEO Inspector** box in the right-hand column, below **Publish**. If it's missing, open **Screen Options** at the top of the page and tick **GEO Inspector**.

![The block editor's Options menu (three dots) open at Panels, showing the GEO Inspector entry; the GEO Inspector icon is also visible in the top toolbar](docs/images/01a-open-panel.png)

In the panel, click **Run structural checks**.

You get word and heading counts plus a list of notices. Click **Show bXXXX** next to a notice to jump to the block it refers to.

![Structural checks in the block editor sidebar, listing a vague link, a skipped heading level and an image without alt text, each with a Show link](docs/images/01-structural-checks.png)

This is all free, and for many articles it is already enough to tidy up the structure.

### Step 3: Get an API key (only for the AI audit)

The AI audit uses your own account with an AI provider; GEO Inspector never sees your bill. **OpenRouter** is the easiest start: one account gives you access to models from Mistral, Meta, Google, Anthropic, OpenAI and others, with prices shown per model.

1. Create an account at [openrouter.ai](https://openrouter.ai/) and add a small amount of credit (a few dollars lasts for thousands of Lite audits).
2. Create an API key at [openrouter.ai/settings/keys](https://openrouter.ai/settings/keys).

You can also use an OpenAI key, or the base URL and key of any OpenAI-compatible service.

### Step 4: Add the key and test it

Go to **Settings → GEO Inspector**, choose your provider, paste the key and click **Test connection**. The test is free. It tells you whether the key works and, for OpenRouter, how much credit is left. Then click **Save Changes**.

![Settings page: the header shows provider, model and key status; the OpenRouter card shows a saved, encrypted key and a successful connection test](docs/images/02-settings-provider.png)

The key is stored encrypted and is never sent to the browser. For the most secure setup, put it in `wp-config.php` instead:

```php
define( 'GEO_INSPECTOR_OPENROUTER_KEY', 'sk-or-…' );
```

### Step 5: Pick a model

Under **Model**, choose a quality level. The plugin loads the provider's current model list with prices and picks a suitable model for each level, one that supports structured JSON output and enough context:

- **Lite**: small open-weight models (e.g. Mistral). Cheapest; fine for structure and obvious gaps.
- **Balanced**: fast commercial models (e.g. Claude Haiku, GPT mini, Gemini Flash). Good quality per cent; the sensible default.
- **Pro**: frontier models (e.g. Claude Sonnet, GPT, Gemini Pro). Best judgement and evidence quoting; noticeably more expensive.

![Model presets Lite, Balanced and Pro, each with the resolved model, its per-token price and a rough cost per audit](docs/images/03-model-presets.png)

Your choice is saved as a fixed model ID: the plugin never switches models on its own. You can also open **All models, cheapest first** and pick any model from the list.

### Step 6: Set cost controls (optional)

Under **Cost controls** you can decide:

- who may run AI audits (default: editors and administrators; anyone who can edit a post can still run the free checks),
- how many AI audits each user may run per 24 hours (default: 20),
- the maximum output length and article size (longer articles are refused with a clear message, never silently cut),
- whether a malformed AI answer may be retried once (off by default, because it is a second billed request).

### Step 7: Run an AI audit

Save your post first. The audit always analyses the **saved** version. Then click **Analyze saved content…** in the sidebar.

Before anything leaves your site, GEO Inspector shows you exactly what will be sent, to which provider and model, what is *not* sent, and the estimated cost. Tick **I understand and want to send this article to the provider** and click **Send and analyze**.

![Confirmation panel listing what is sent (title, excerpt, block text, headings, links, dates, local check results), what is not sent (API key, author names, emails, comments, site URL) and the estimated cost](docs/images/04-confirm-before-sending.png)

If the post is a draft or private, the panel warns you that its content will leave the site. The audit runs in the background; you can keep editing or close the page. If the audit hasn't started yet, cancelling costs nothing. A request already sent to the provider cannot be recalled and may still be billed.

### Step 8: Read the result

You get:

- **Estimated citation readiness** (0–100), calculated by the plugin, with the coverage and rubric version,
- a score for each of the seven categories,
- the tokens used and the **actual cost reported by the provider**.

![Audit result: estimated citation readiness 42, coverage 100%, and seven category scores from Answerability to Original contribution signals](docs/images/05-audit-result.png)

Below that are the **findings**. Each one quotes the exact passage and says whether the excerpt was found verbatim in your article. Click **Show bXXXX** to select that block in the editor.

![A high-severity finding about an unanswered question, with the verified excerpt and suggestion; clicking Show selected the matching heading in the editor](docs/images/06-findings-show-block.png)

Under the findings you'll see **Questions readers may ask** that the article does not answer, and the audit's **Limitations**.

### Step 9: Fix, save, and run again

Edit the article and save it. Older audits are then marked **Outdated**, and their block links are disabled so they can't point at the wrong paragraph. Run a new audit when you're ready. Running the same content with the same model again needs an explicit "re-run" tick, so you never pay twice by accident.

---

## What an audit costs (real example)

Measured on 10 December 2026 on a short (about 175-word) test article, using OpenRouter:

| Level | Model | Time | Actual cost |
|---|---|---|---|
| Lite | Mistral Ministral 8B | about 60 s | $0.00057 |
| Balanced | Claude Haiku 5.5 | about 12 s | $0.00142 |
| Pro | Claude Sonnet 5.5 | not measured | about $0.04 estimated for a typical 1,500-word article |

In that test, Balanced found nine specific issues, including a heading that asks "Is a heat pump worth it?" without answering it. Lite found six, less precisely.

Longer articles cost more. The plugin always shows an estimate before you confirm, and the real cost afterwards when the provider reports it. When no price is known, it says "unknown", never "free". Model prices change; the settings page shows current list prices.

---

## Privacy and security

- **Nothing is sent until you confirm.** The free checks run entirely on your server.
- **What is sent:** the saved article (title, excerpt, block text, headings, link URLs, post type, language, dates) and the local check results, only to the provider you selected.
- **What is never sent:** your API key as article data, author names, emails, comments, visitor data, your site URL.
- **No telemetry.** IvanLabs receives nothing. Prompts, article text and keys are never written to logs.
- **Keys** live in `wp-config.php`, an environment variable, or the database, encrypted with a key derived from your WordPress secrets.
- **Custom endpoints** are checked against internal-network addresses. Local model servers only work if you explicitly allow-list them.
- **Retention:** audit results are deleted after 90 days by default (configurable). On uninstall you can choose to delete all audits, settings and keys.

---

## For developers and agencies

GEO Inspector includes WP-CLI commands:

```bash
# Process queued audits (recommended from a system cron on low-traffic sites,
# where WP-Cron can be delayed)
wp geo-inspector run-queue

# Show the free structural checks for a post (sends nothing)
wp geo-inspector local 123 --format=json

# Delete audits older than the retention period and recover stuck jobs
wp geo-inspector prune
```

The plugin is translation-ready, works on multisite (separate settings and audits per site), and supports any OpenAI-compatible endpoint, including a model server on your own network.

---

## Frequently asked questions

**Does a high score mean AI engines will cite my article?**
No. The score estimates extractability and attribution signals in your text. Real citation depends on retrieval, authority and many factors the plugin cannot see.

**Do I need an API key?**
Only for the AI audit. The structural checks are free and work without one.

**How much does it cost?**
The plugin is free. AI audits are billed by your provider, typically well under one cent per article with Lite or Balanced. See the real example above.

**Which model should I choose?**
Start with **Balanced**: it was both faster and more precise than Lite in our test, for less than a tenth of a cent more.

**Does it change my content or SEO settings?**
Never. It does not rewrite text, add schema, or touch meta tags or canonical URLs.

**Can I use it with a local AI model?**
Yes, through the OpenAI-compatible endpoint option. Local addresses must be allow-listed explicitly under Advanced settings.

**Does it work with the classic editor?**
Yes. The same checks and audits appear in the GEO Inspector box in the right-hand column of the classic editor. If it is hidden, turn it on under Screen Options.

**Where are my API keys stored?**
In `wp-config.php` constants or environment variables if you define them; otherwise encrypted in the database. Keys are never sent to the browser.

---

## Development

No JS build step: `assets/js/*.js` use WordPress script globals (`wp.element`, `wp.apiFetch`, `wp.i18n`) directly. PHP 8.2+, PSR-4 autoload under `src/`.

### Layout

| Path | What it holds |
|---|---|
| `geo-inspector.php`, `uninstall.php` | Plugin bootstrap and clean uninstall |
| `src/Admin/` | Settings page, block editor and classic editor integration |
| `src/Analysis/` | Local structural checks, rubric, scorer, schema and response validation |
| `src/Content/` | Block extraction and text normalisation |
| `src/Jobs/` | Queue coordinator and runner (WP-Cron or system cron) |
| `src/Providers/` | OpenRouter, OpenAI and OpenAI-compatible providers, model catalogue |
| `src/Rest/` | REST API (`geo-inspector/v1`, cookie auth + nonce) |
| `src/Security/` | Encrypted key storage (libsodium) and outbound endpoint policy (SSRF guard) |
| `resources/` | Audit prompt, JSON schema and rubric |
| `tests/` | PHPUnit unit and integration tests |
| `.dev/` | Local environment, test runner and release build |
| `.wordpress-org/` | WordPress.org icon and screenshots |

### Local environment (Incus)

```bash
.dev/provision.sh               # Debian container "geoinspector": nginx, PHP 8.4, MariaDB, mkcert TLS
echo '10.10.10.236 geoinspector.test' | sudo tee -a /etc/hosts
.dev/seed.sh                    # fixture posts (Gutenberg and classic)
.dev/test                       # PHPUnit inside the container (unit + integration)
.dev/wp geo-inspector local 4   # WP-CLI passthrough
.dev/build                      # release zip in dist/, fails on referral links and on utm_* tags outside ivanlabs.com
```

The repo is bind-mounted as `wp-content/plugins/geo-inspector`. `.dev/mu-plugins/geo-inspector-dev.php` (copied into the container only) fakes provider responses for model `dev/fake`, so tests and demos cost nothing. The local admin login set by `provision.sh` is for the `.test` site only.

### Branches

- `main`: released code. Changes arrive by pull request only, with CI passing.
- `dev`: integration branch. Work happens on feature branches off `dev`; release by opening a PR from `dev` into `main`.

See [CONTRIBUTING.md](CONTRIBUTING.md).

## Security

Please report vulnerabilities privately through [GitHub security advisories](https://github.com/IvanLabs-com/geo-inspector/security/advisories/new), not in public issues. See [SECURITY.md](SECURITY.md).

## License

GPL-2.0-or-later. See [LICENSE](LICENSE). Made by [IvanLabs](https://ivanlabs.com/).
