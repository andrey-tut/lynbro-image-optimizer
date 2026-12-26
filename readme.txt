=== Lynbro Image Optimizer ===
Contributors: lynbro
Tags: image optimization, webp, avif, lazy load, alt text
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.8.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

100% local image optimizer: free WebP/AVIF, see where each image is used and how oversized, and right-size in one click. No credits, no cloud.

== Description ==

**Lynbro Image Optimizer compresses and converts your images entirely on your own server — no cloud processing, no credits, no monthly image limits.** WebP **and AVIF** are both free and unlimited, and your images are never uploaded anywhere to be optimized.

Next to local optimization it includes a **where-used + display-size report**. It scans where each image is actually used across your site — the block editor, classic content, featured images and major page builders (Elementor, Divi, WPBakery) plus custom fields — and flags images far larger than the space they display in (the classic "serving a 4000px file in a 300px slot" problem behind Lighthouse's "Properly size images"). Then it lets you **right-size each one to the size visitors actually see, in one click**.

= Free features (all local, no credits, no paywall) =

* **Local compression** of JPEG and PNG via your server's GD or Imagick — glossy, lossy, or lossless (a JPEG keeps every byte; only its WebP/AVIF copies are made).
* **WebP and AVIF generation** alongside your originals, with no paywall (AVIF when your server supports it; WebP otherwise).
* **Next-gen delivery** through `<picture>` rewriting — server-agnostic and cache-safe, with automatic fallback for older browsers. No `.htaccess` edits.
* **Smart resize on upload** — cap new uploads to a maximum dimension and never upscale.
* **Lazy-load with zero layout shift** — WordPress's native lazy loading with guaranteed width/height and a priority hint for the featured image.
* **Bulk optimization** of your whole library in background batches, with live progress and **no per-image limits**. Never a single blocking request.
* **Where-used scanner** — featured images, block editor images (`core/image`, gallery, cover, media-text) and classic content, cached in a dedicated table.
* **Display-size report** — flags oversized images (retina-aware) and lists images that appear to be unused.
* **Optional, opt-in front-end sampler** to refine display sizes (admin-only, non-blocking).
* Optional **backup of originals** so you can restore them at any time.
* **A clean, friendly admin** on its own top-level menu — a work-first **Dashboard** (status, one-click "Optimize all" and "Run device scan", a 3-step getting-started checklist), an **Images worklist** (pick images and act in bulk — one at a time — with a clear before → after of every change and one-click rollback), plus Statistics, the usage Report, settings and Tools.

= Optional AI module (WordPress 7.0+, the AI provider you connect) =

An **opt-in AI module** runs on the AI provider you connect in WordPress itself under **Settings → Connectors** (WordPress 7.0+): OpenAI, Google, Anthropic or any provider plugin. The plugin stores no API key and nothing goes through Lynbro. It is off by default and only ever acts when you click an AI action. It can:

* **Generate accurate alt text, title, caption, description and an SEO meta description** for an image, grounded in BOTH a vision analysis of the image AND its on-page context (where it is used, the nearby heading/caption/paragraph, the block type and the page topic), written in the page's language — plus a **"does the image match its context?"** check that flags when an image does not fit where it is used.
* **Generate or edit images** from a reference: make a variant of an existing image, edit it, or generate one from scratch from your own brief. Results are saved as new media library items — the original is never overwritten.

Every AI action shows an **estimated cost** and asks you to confirm before spending anything, because your AI provider bills you for it. The AI module runs on demand with no per-action or per-day limits.

== External Services ==

**Image optimization is 100% local.** All compression, conversion, scanning, lazy-load and next-gen delivery happen on your own server, and no service is contacted to optimize an image. There are no credits and no cloud processing. The requests the plugin can make are all listed below.

The plugin can contact an external service in the three cases below, and in no other case:

1. **The AI provider you connected in WordPress — only if you enable the AI module and click an AI action.** The optional AI module is off by default and needs WordPress 7.0 or newer. It uses the WordPress AI Client: you choose and connect a provider (for example OpenAI, Google or Anthropic) under Settings → Connectors, and WordPress sends the request to that provider. Nothing is sent in the background or automatically. What is sent, and only at the moment you click: the selected image, the surrounding on-page text context (page title, nearby heading/caption/paragraph and page topic) and your prompt — for image generation/editing, the source image and your prompt. This plugin stores no API key; the key you enter under Settings → Connectors is kept by WordPress. Charges are billed to your account with that provider, and its own terms and privacy policy apply (for OpenAI: https://openai.com/policies/terms-of-use and https://openai.com/policies/privacy-policy; for Google: https://ai.google.dev/gemini-api/terms and https://policies.google.com/privacy; for Anthropic: https://www.anthropic.com/legal/commercial-terms and https://www.anthropic.com/legal/privacy). The free plugin is fully functional without this module.

2. **Feedback form (opt-in, only when you click "Send").** The Feedback tab lets you send us an idea, a bug report or a request. Nothing is sent automatically or in the background — a request is made to the Lynbro portal (https://plugins.lynbro.dk, endpoint `/v1/feedback`) only at the moment you press the Send button. What is sent: your message, the plugin version, your site domain, and — only if you choose to type it — your email address for a reply. Service provided by Lynbro; see the Privacy Policy and Terms at https://plugins.lynbro.dk.

3. **WordPress.org plugin directory (the shared Lynbro "Our plugins" screen).**
The same request is made by every Lynbro plugin: when an administrator who may install plugins opens Lynbro → Our plugins,
the screen asks the WordPress.org Plugin Directory API
(https://api.wordpress.org/plugins/info/1.2/) which Lynbro plugins are listed,
through WordPress core's own `plugins_api()` — the same call the Plugins → Add New
screen makes.

* **What is sent:** the query (plugins by the author "lynbro"), plus what WordPress
  core adds to every request to WordPress.org: your WordPress version, the admin
  language and, in the User-Agent, your site address. Nothing about your visitors,
  users or content.
* **When:** only on that screen, at most once a day (the answer is cached for a day;
  after a failed request, an hour). No other screen and no visitor request triggers it.
* Installing a suggested plugin uses WordPress core's own installer, which downloads
  the plugin from downloads.wordpress.org — only when you click "Install now".
* WordPress.org [Terms of Service](https://wordpress.org/about/terms-of-service/) ·
  [Privacy Policy](https://wordpress.org/about/privacy/)

The plugin is fully functional with none of the three.

== Installation ==

1. Upload to `/wp-content/plugins/lynbro-image-optimizer` or install via the Plugins screen.
2. Activate through the 'Plugins' menu in WordPress.
3. Open the new **Image Optimizer** menu — the Dashboard shows your status and a 3-step getting-started checklist.
4. Click **Optimize all images** and **Run device scan** on the Dashboard, then open **Images** to review the worklist (oversized images, missing alt) and act on them.

== Frequently Asked Questions ==

= Is it really credit-free? =
Yes. There are no credits, quotas or per-image limits anywhere. Everything runs on your server.

= Do I need a cloud account? =
No. There is no account to create anywhere, and optimizing an image never contacts an external service. The few optional requests the plugin can make (the optional AI module, the feedback form, the Our plugins screen) are listed under External Services.

= Does it also serve WebP/AVIF for images my theme prints? =
Yes. Images in the post content, featured images and images a theme, widget or block prints with WordPress's own image function get the `<picture>` with AVIF/WebP sources on the front end. The site logo is left as a plain image, because themes often style it in a way a wrapper would break. To keep a particular image out, use the filter `lynbro_image_optimizer_wrap_attachment_image` (return false).

= Are animated GIFs and transparent PNGs safe? =
Yes. GIFs are not touched at all, so animations keep every frame. Transparent and half-transparent areas of a PNG stay transparent in the compressed PNG and in its WebP/AVIF copies.

= Can I optimize a big library from the command line? =
Yes, with WP-CLI: `wp lynbro-image-optimizer optimize --all` works through every JPEG and PNG with a progress bar, `wp lynbro-image-optimizer status` shows what is done and saved, and `wp lynbro-image-optimizer restore <id>` puts an original back. Run `wp help lynbro-image-optimizer` for all options.

= What happens to my images if I delete the plugin? =
Your images stay as they are now: optimized files remain optimized, nothing in the media library is removed. Settings, per-image records and the plugin's tables are deleted. The saved originals in uploads/lynbro-io-originals are deleted too, unless you tick Settings → "When the plugin is deleted: keep the saved originals". To put every original back before you go, use Tools → Restore all originals.

= What if my server can't make AVIF? =
The plugin detects this and gracefully falls back to WebP (or skips next-gen entirely) without breaking anything.

= Will the where-used scan slow down my site? =
No. Scanning runs in background batches, and results are cached in a dedicated table. The front end is never scanned synchronously.

= Does it cover page builders like Elementor or Divi? =
Yes. The where-used scanner detects images placed with Elementor, Divi and WPBakery, and image attachments referenced in custom fields (ACF and other postmeta), in addition to the block editor, classic content and featured images.

= How do I use the AI alt-text feature? Do I need an account? =
The AI module is optional, off by default and needs WordPress 7.0 or newer. Connect an AI provider once under Settings → Connectors (OpenAI and Google can both read images and create them), then turn the module on under Image Optimizer → AI and click "Check connection". You pay your provider directly, typically a fraction of a cent per alt text, and a cost preview is shown before anything runs. A step-by-step guide is at https://plugins.lynbro.dk/lynbro-image-optimizer.

= Does the plugin send anything to your servers? =
Only if you ask it to. Optimization is entirely local. The optional Feedback form sends only at the moment you click "Send", the optional AI module sends a request to the AI provider you connected in WordPress only when you click an AI action, and the Lynbro → Our plugins screen asks WordPress.org which Lynbro plugins are listed when an administrator opens it. See the "External Services" section for exactly what is sent.

= Do I have to use the AI module? =
No. It is off by default. Core optimization, WebP/AVIF, resize, lazy-load and the where-used report are all fully local and need no key. The AI module is a separate opt-in that uses the AI provider you connect in WordPress.

= Whose API key does the AI module use? =
Yours, kept by WordPress. Since WordPress 7.0 you connect AI providers once under Settings → Connectors, and every plugin that supports it uses that connection. This plugin stores no key of its own and never routes anything through Lynbro. Charges go to your account with the provider, and each action shows an estimated cost before it runs.

= I am on WordPress 6.x. Can I use the AI tools? =
Not yet: they need the AI Client that came with WordPress 7.0. Everything else (compression, WebP/AVIF, resizing, lazy-load, the where-used report, WP-CLI) works from WordPress 6.0.

= What does the "matches context" check do? =
When generating metadata, the AI also judges whether the image genuinely fits the page it is used on (its nearby text and topic). If it does not — for example a stock photo that has nothing to do with the article — it flags a warning with a short reason, so you can replace or re-caption it.

== Screenshots ==

1. The Dashboard — status hero, one-click "Optimize all" and "Run device scan", and "needs attention" cards.
2. The Images worklist — per-device sizes, oversized flags and one-click right-sizing.
3. The optional AI module (the AI provider you connect in WordPress) — accurate alt text, metadata and image generation.
4. Settings — every option with a plain-language hint and a "Default" badge.
5. Tools — settings import/export, maintenance actions and diagnostics.
6. The "Missing alt" worklist — every image without alt text in one list, ready for the AI tools or a manual fix.

== Changelog ==

= 0.8.4 =
* Fix: deleting the plugin stopped with a fatal error on servers where PHP runs as another user than the owner of the WordPress files, and the folder with saved originals stayed behind.

= 0.8.3 =
* Fix: cropped galleries (and other layouts that style the image inside its figure) keep their look when WebP/AVIF is served. The `<picture>` element took part in the layout, so photos of different shapes no longer filled their gallery cells.
* Fix: after an image is resized, WordPress gets its real width, height and file size. Before, a 4000 px upload reduced to 2560 px was still announced to browsers as 4000 px wide. Images resized by earlier versions are corrected once in the background after the update; no image file is touched.
* Fix: "Lossless" no longer re-encodes a JPEG (it was saved at quality 95). The file stays byte for byte as uploaded and only the WebP/AVIF copies are made.
* Fix: thumbnails rebuilt after a theme change or with a regenerate tool are compressed and get their WebP/AVIF copies too. The full-size file is not compressed a second time.
* Fix: WebP/AVIF is served for file names with letters such as æ, ø, å when the address is percent-encoded.
* Fix: an image already inside a `<picture>` from the theme or another plugin is left alone.
* Fix: `loading="lazy"` is no longer added to images WordPress leaves eager at the top of the page, and lazy loading a site has switched off stays off.
* Old photos that rely on their EXIF orientation are turned upright before they are re-encoded, so they no longer end up on their side on servers with GD.
* Right-sizing keeps the link to WordPress's own full-size original of large ("-scaled") uploads.
* Removed the "Placeholder" setting: it had no effect.

= 0.8.2 =
* Better Ukrainian and Russian translation: every string was checked a second time by a native-language review against the WordPress.org glossary for the language — Russian loan-words and literal phrasing replaced, plural forms checked, the same terms used throughout.
* On a phone, wide lists in the plugin screens show each row as a card with labels, so nothing hides past the edge of the screen.

= 0.8.1 =
* Security: the AI alt-text and image-edit actions check that you may edit that particular image, and image edits accept only image attachments. The page context sent with an alt-text request leaves out posts you cannot read (private posts of other users).
* One review request only: the plugin's own dashboard notice is gone; the shared Lynbro prompt is the only one, and a "don't show again" given to the old notice is kept.
* The AI image save no longer loads WordPress admin files it does not use.
* Readme: External Services lists all three possible requests in one place, and the description no longer compares the plugin with others.

= 0.8.0 =
* The optional AI module now runs on the WordPress AI Client (WordPress 7.0+): connect OpenAI, Google, Anthropic or any provider plugin once under Settings → Connectors, and the plugin uses it. The plugin no longer stores an API key or calls a provider itself; a key saved by an earlier version is removed from the database. The model and quality settings are gone (your provider chooses), "Image size" is now "Image shape", and "Check connection" says whether the connected provider can write alt text, generate images or both, without a paid call.
* Image editing sends the source image with your instruction to the provider; the unused inpainting-mask parameter was removed from the REST route.
* Fix: an image file the server cannot read (a damaged upload) was listed as optimized with nothing done. It now gets an error and the failed mark, so "Optimize all" passes over it, and the file stays as uploaded.
* Readme: the Privacy section no longer mentions a cloud add-on subscription the plugin does not have.

= 0.7.11 =
* WebP/AVIF delivery also covers images a theme, widget or block prints with `wp_get_attachment_image()` (archive cards, sliders, image widgets), not only post content and featured images. Only while a front-end page is rendered, so markup that an import or WP-CLI saves into a post never stores a `<picture>`; the site logo stays a plain image; filter `lynbro_image_optimizer_wrap_attachment_image` to keep an image out.
* WP-CLI for big libraries: `wp lynbro-image-optimizer status`, `optimize --all` (or IDs, `--force` to redo from the saved original) and `restore <ids>` / `restore --all`, with a progress bar and no web request time limit.
* Bulk optimization no longer stalls on an image that makes PHP stop (memory or time limit): the image in work is saved first, retried once at the end of the queue, and after a second stop skipped, marked and named in the progress note while the rest of the library is done. "Re-optimize all" tries skipped images again. A batch also stops taking new images after 15 seconds, and a job left without its background run gets it back.
* The dashboard shows how much disk the saved originals and the WebP/AVIF copies take, next to the space saved.
* With a media offload plugin active (WP Offload Media, Media Cloud, WP-Stateless, Advanced Media Offloader) our screens say what it means for WebP/AVIF delivery; Tools → Diagnostics names it.
* New setting "When the plugin is deleted: keep the saved originals". Off by default (deleting the plugin removes uploads/lynbro-io-originals, as before); on, the folder stays.
* Fix: Restore also removes the WebP/AVIF copies made from the optimized image. They were left in place, so visitors kept getting the compressed copy after a restore.
* Tested: transparent and half-transparent PNG areas stay transparent in the compressed PNG and its WebP copy; animated GIFs are left byte for byte as uploaded.
* Readme: removed the description of a paid cloud add-on and its licence check — the plugin has neither. External Services no longer says that nothing ever leaves the site above the requests it lists.

= 0.7.10 =
* "Re-optimize all" (and Optimize on the Images worklist) now encodes from the saved original instead of compressing an already compressed JPEG again, which lost quality on every run. Two re-runs in a row give byte-identical files, equal to the first optimization. An image without a saved original is left exactly as it is; the bulk run says how many were skipped and why.
* Restore keeps the link to WordPress's own full-size original of large ("-scaled") uploads.

= 0.7.9 =
* The AVIF/WebP `<source>` elements now carry the image's `sizes`. Without it a browser sized every candidate at the full viewport width and fetched the largest file, even for an image shown at a third of the screen.

= 0.7.8 =
* Only the featured image of the page being viewed is fetched first (fetchpriority high, not lazy). It used to be the first image the page asked for, which on a page with a text hero is a photo far below the fold — fetched ahead of what the visitor sees first (+0.3–0.7 s LCP on slow 4G). Filter `lynbro_image_optimizer_prioritize_lcp` to choose another image or none.
* An image WordPress itself marks as the main one (fetchpriority high) no longer also gets loading="lazy".

= 0.7.7 =
* Multisite: network activation sets up every site (settings, where-used table), and a new site on the network gets the same setup. Before, only the main site was set up.

= 0.7.6 =
* Fix: Tools → Import settings always answered "Please upload a .json settings file" — WordPress does not list .json as an upload type, so every exported file was refused. The file is now checked by its .json name and its content.

= 0.7.5 =
* Plugin Check: the atomic same-folder rename that swaps in a smaller image is annotated on its own line, so the check no longer reports it as an error. No change in behaviour.

= 0.7.4 =
* The dashboard card for the optional AI tools is a plain card ("AI tools (optional)", "Add your API key") instead of a highlighted "Unlock AI" call to action: nothing in the plugin is locked, the AI tools only need your own OpenAI key.

= 0.7.3 =
* Readme: External Services now names the one WordPress.org request the shared "Our plugins" screen makes — what is sent, when, and the WordPress.org terms and privacy policy.
* The plugin names and descriptions on "Our plugins" and in the suggestions are translatable.
* Links on Lynbro screens use the darker brand green, which meets WCAG AA contrast on the admin background.

= 0.7.2 =
* Fix: recompression never makes an image bigger. The re-encoded copy replaces the original only when it is smaller (a well-compressed PNG had grown 43 %), and WebP/AVIF copies that are not smaller than their source are dropped.

= 0.7.1 =
* Shared Lynbro admin 1.1.0: after two weeks of use and a first success (for example settings saved), this plugin's own screen asks once, politely and without stars, whether it is doing its job. Answers are per user: "Maybe later" or "Don't ask again", and only one Lynbro plugin asks in any 30 days.
* A small "Suggested for this site" block under the plugin's main screen lists Lynbro plugins that fit what the site already uses (WooCommerce, forms, a Danish setup …), with the reason. It can be hidden; nothing installs on its own, and the block makes no request of its own.
* Tab labels on Lynbro screens meet WCAG AA contrast.
* Lynbro admin screens now read the plugin's bundled translations (languages/) when WordPress has no language pack for it, so a Danish admin sees Danish instead of English.

= 0.7.0 =
* New: **page-builder where-used** — the scanner now finds images placed with **Elementor, Divi and WPBakery**, and image attachments referenced in **custom fields (ACF / postmeta)**, so the usage report and "possibly unused" detection are accurate on real sites.
* New: a **3-step getting-started checklist** on the Dashboard (optimize → device scan → optional AI key) that checks off automatically and then hides.
* Improved: clearer empty/positive states ("all your images are the right size"), inline help tips on key terms, a **"Done · Undo"** toast after every worklist action, plain-language sublabels, accessible worklist checkboxes, and the AI model fields are now dropdowns with recommended defaults.

= 0.6.0 =
* New: the **Images** page is now a full **worklist** — see every image with status badges (optimized, oversized, missing alt), tick one, several or all, then run a bulk action that processes them **one at a time, in turn** with live progress.
* New: a **Before → After** column shows exactly what each action changed (file size, dimensions or alt text), with a highlight on the changed row.
* New: **roll back any change** — restore the original image or revert AI-generated alt text, per row or for a selection.
* Improved: AI alt/metadata, optimization and right-size can all be run on a selection from the worklist; AI runs show a cost preview first (still your own key).

= 0.5.0 =
* New: redesigned admin as a dedicated, top-level **Image Optimizer** menu with a work-first **Dashboard** (status hero, one-click "Optimize all" and "Run device scan", "needs attention" cards and an AI unlock prompt).
* New: a single **Images** worklist that merges the device-size and where-used reports with filters (All / Oversized / Missing alt / Possibly unused) and per-row actions.
* Improved: **Settings** moved to its own page with a short hint and a "Default" badge under every option, so it is obvious it already works out of the box.
* No change to features, security or privacy — this is a navigation/UX overhaul; optimization stays 100% local.

= 0.4.1 =
* Clarity: reworded admin and readme copy so the optional cloud add-on reads clearly as a separate external service. No local feature is limited or gated — bulk optimization, scanning, the where-used/display-size report and the on-demand AI module (your own key) remain fully functional with no caps.

= 0.4.0 =
* New: optional **AI module** (off by default) that runs on **your own OpenAI API key** — never through Lynbro.
* New: **AI metadata + context audit** — generate accurate alt text, title, caption, description and an SEO meta description grounded in a vision analysis of the image AND its on-page context (where it is used, nearby heading/caption/paragraph, block type, page topic), written in the page's language; plus a "does the image match its context?" check that flags mismatched images.
* New: **AI generate / edit image** — make a variant of an existing image, edit/inpaint it, or generate from scratch from your own brief. Results are saved as new media items; the original is never overwritten; option to set as a post's featured image.
* New: every AI action shows an **estimated cost** and asks for confirmation before spending on your OpenAI account.
* New: AI actions surfaced in the Reports tab (per image), the AI settings tab and a Media library row action.
* Security: the API key is stored securely and never echoed, returned in a REST response, logged or exposed to the front end; server-side image fetches use an HTTPS host whitelist (SSRF guard); every AI endpoint checks capabilities and a nonce.
* No change to the core promise: image optimization stays 100% local, with no credits and no cloud. The AI module is entirely optional.

= 0.2.0 =
* New: polished single-screen tabbed admin (Settings, Statistics, Reports, Tools, Feedback, About, Our Modules) matching the Lynbro UX standard.
* New: local optimization dashboard (Statistics) — images optimized, original vs optimized size, space saved (MB/%), WebP/AVIF counts and oversized/unused images — all read from your own database, no external calls.
* New: Tools tab — settings import/export (JSON), restore all originals, regenerate WebP/AVIF, clear optimization data, and a diagnostics block (PHP, GD/Imagick, max upload, memory).
* New: opt-in Feedback form (sent only when you click Send) and an About tab.
* New: gentle onboarding — a "Settings" link in the plugins list, a one-time redirect after activation, and a single dismiss-forever review notice after ~1 week.
* New: full internationalization (.pot + en_US) with every user-facing string translatable; first target locale da_DK.
* No change to the core promise: image optimization stays 100% local, with no credits and no cloud.

= 0.1.0 =
* Initial release: local JPEG/PNG compression, WebP/AVIF generation and delivery, smart resize, CLS-safe lazy-load, batched bulk optimization, and the where-used + display-size report.

== Upgrade Notice ==

= 0.8.3 =
Fixes cropped galleries with WebP on, wrong image widths after a resize, "Lossless" for JPEG and missing WebP on rebuilt thumbnails.

= 0.8.1 =
Security: AI actions check access to each image and leave private posts of other users out of the AI context.

= 0.8.0 =
The optional AI module now uses the AI provider you connect in WordPress 7.0+ (Settings → Connectors). The plugin no longer stores an API key; image optimization is unchanged and stays local.

== Privacy ==

The plugin stores data only in your WordPress database (settings, per-image optimization state, and a where-used cache table) and writes optimized images and optional backups to your uploads directory. Optimization never sends anything anywhere.

If you enable the optional AI module and click an AI action, the selected image, the surrounding on-page text context and your prompt are sent by WordPress to the AI provider you connected under Settings → Connectors (see "External Services"); this plugin stores no API key and sends nothing to Lynbro. If you use the optional Feedback form, the data you type plus the plugin version and your site domain are sent to the Lynbro portal at the moment you click Send. See our Privacy Policy and Terms at https://plugins.lynbro.dk.
