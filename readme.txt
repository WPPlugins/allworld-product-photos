=== AllWorld Product Photos for WooCommerce ===
Contributors: socialshotai
Tags: product photos, ai, product images, woocommerce, photography
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Turn product images into clean studio photos with the SocialShot AI service, added straight to your WooCommerce product galleries.

== Description ==

AllWorld Product Photos generates new studio-style product photos from the main image of your WooCommerce products and adds them to each product's gallery.

* **Bulk generation**: select products under Products > All Products and choose "Generate photos with SocialShot" from the bulk actions menu. Each run queues up to 100 products; run it again on the same selection for the rest. The notice after a run says why any product was skipped.
* **Per-product control**: an "AllWorld product photos" box on the product edit screen lets you pick the quality tier, backdrop and aspect ratio for one product and shows the result.
* **Safe by default**: generated photos are added to the gallery. Your main product image is never replaced unless you turn that on in the settings.
* **Runs in the background**: jobs are sent and checked with WooCommerce's built-in Action Scheduler, so you can keep working while photos are generated.

This plugin is a client for the SocialShot AI service at https://socialshot.ai. The plugin itself is free and has no locked features, but generating photos needs a SocialShot account and an API key, and uses credits from that account at the same rates as on socialshot.ai. API keys can be created after your first purchase on socialshot.ai (any plan or credit pack). You manage your plan, credits and billing on socialshot.ai, not in WordPress.

== External services ==

This plugin connects to the SocialShot AI API (https://api.socialshot.ai), operated by SocialShot AI, to generate product photos. It does not work without this service.

It sends data only when a store manager clicks "Test connection", runs the bulk action, or clicks "Generate photos":

* **Test connection**: your SocialShot API key, to fetch your shop name, plan, credit balance, today's API credit usage and the available quality tiers.
* **Before a bulk run**: your API key, to read your credit balance and remaining daily API limit so the plugin can warn you before you start.
* **Generating photos**, for each selected product: your API key, the public URL of the product's main image, the name of the product's first category, and the options you chose (quality tier, backdrop, aspect ratio, whether to show a human model, whether to add your brand logo). SocialShot downloads the image from that URL to generate the new photos.
* **Checking job status**: your API key and the job ID. The finished images are then downloaded from SocialShot's storage into your Media Library.

Every request also identifies the plugin and its version (for example `woocommerce/1.0.2`). No customer, order or personal data from your store is sent.

* Terms of Service: https://socialshot.ai/legal/terms
* Privacy Policy: https://socialshot.ai/legal/privacy

== Installation ==

1. Install and activate WooCommerce.
2. In WordPress, go to Plugins > Add New, search for "AllWorld Product Photos for WooCommerce", then click Install Now and Activate. If you already use the old private SocialShot AI plugin, follow the upgrade notes below before activating.
3. Sign in at https://socialshot.ai/settings/api-keys and create an API key (it starts with `sk_ss_`). API keys are available after your first purchase on socialshot.ai.
4. Go to WooCommerce > AllWorld Product Photos, paste the key, save, and click "Test connection".
5. Choose your default quality tier, backdrop and aspect ratio.

Your store's product images must be publicly reachable on the internet so SocialShot can download them. Sites on localhost or a private network will not work.

== Upgrading the old private SocialShot AI plugin ==

This plugin uses a different plugin folder, so WordPress treats it as a separate plugin. Both copies share the same API key, settings and saved job state.

1. Let running jobs finish and back up your WordPress database and the old plugin files. Stop starting new generations during the switch.
2. Deactivate the old SocialShot AI plugin. On multisite, check every site and Network Admin. Do not use Delete or Uninstall on the old copy: that clears the shared data, even after you switch.
3. Use your host's file manager or SFTP to move the inactive `socialshot-ai` plugin folder outside `wp-content/plugins`. Keep it in a private backup for rollback. If you cannot do this safely, ask your host to help rather than using WordPress Delete.
4. Install and activate only AllWorld Product Photos. Open WooCommerce > AllWorld Product Photos and confirm your saved settings and API key still work. Test connection checks your account without generating photos.
5. To roll back, deactivate AllWorld Product Photos without deleting it, archive its files outside the plugin directory, and restore and reactivate the old folder. Never activate both copies.

== Frequently Asked Questions ==

= Do I need a SocialShot account? Does it cost money? =

Yes, you need a SocialShot account. The plugin is free, but each generated photo uses credits from your SocialShot account, and API keys are available after your first purchase on socialshot.ai (any plan or credit pack). See https://socialshot.ai/pricing for current prices.

= Does it replace my product images? =

No. Generated photos are added to the product gallery. You can opt in to replacing the main image in the settings; the previous main image then moves into the gallery.

= Does it put a logo on my photos? =

Not unless you ask for it. Turn on "Add my brand logo" in the settings to add the logo saved in your SocialShot brand profile. It is off by default.

= How long does it take? =

Usually a few minutes per product. Products are sent about 15 seconds apart to stay within the API rate limit, so large selections take longer. Refresh the product edit screen to see the status.

= Is there a daily limit? =

Yes. To protect you from runaway spend if a key leaks, each shop has a daily API credit limit over a rolling 24 hours ("Test connection" shows today's usage and when it resets). Before a bulk run, the plugin warns you if the selection needs more credits than your balance or the remaining daily limit, and you can cancel. Products over the limit fail without being charged, and the reason is shown on the product.

= What if my key is revoked or API access is turned off? =

The plugin stops all pending generations and shows a notice. Save a new key from the same SocialShot account (create one at https://socialshot.ai/settings/api-keys) or wait for access to be restored, then click "Generate photos" or re-run the bulk action to resume. Resuming reuses the original request, so you are not charged twice.

= What happens when I deactivate the plugin? =

Pending generations are stopped. After you reactivate, click "Generate photos" (or re-run the bulk action) to resume them without being charged twice.

= What happens when I uninstall? =

A full uninstall removes the API key, settings, job status and pending background jobs. This renamed copy keeps shared data if the old copy is still present. The old copy's uninstall has no such protection. Photos already added to your Media Library and galleries are kept.

== Screenshots ==

1. The AllWorld product photos box on the product edit screen.
2. The bulk action on the Products screen.
3. The settings page with the API key and default options.

== Changelog ==

= 1.0.2 =
* New setting to add your own brand logo to generated photos. It is off by default; earlier versions added a saved logo automatically.

= 1.0.1 =
* AllWorld Product Photos branding and a safe upgrade path from the private SocialShot AI plugin.

= 1.0.0 =
* First release.
